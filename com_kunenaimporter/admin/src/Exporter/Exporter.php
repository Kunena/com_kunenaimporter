<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Component\Importer\Administrator\Exporter;

\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseFactory;
use Joomla\Database\DatabaseInterface;
use Joomla\Filesystem\Path;
use Joomla\Registry\Registry;
use Kunena\Component\Importer\Administrator\Helper\ImporterState;
use Kunena\Component\Importer\Administrator\Model\ImportModel;
use Kunena\Component\Importer\Administrator\Table\ExtUser;
use Kunena\Forum\Libraries\Forum\KunenaForum;

/**
 * The base of the exporters: reads a forum and gives its data in the rows of Kunena.
 *
 * Without a forum chosen this class itself is used: detect() then asks to choose one.
 *
 * @since  8.0.0
 */
class Exporter
{
    /** Extension name ([a-z0-9_], without the com_ prefix). */
    public $extname = null;

    /** Display name. */
    public $exttitle = null;

    /** Whether the forum is an application outside Joomla, with its own folder and database. */
    public $external = false;

    /** Minimum required version, or null. */
    protected $versionmin = null;

    /** Maximum accepted version, or null. */
    protected $versionmax = null;

    /** Current version. */
    protected $version = null;

    /** The configuration of the forum. */
    protected $config = null;

    /** The settings of the importer (shared with ImporterState). */
    public Registry $params;

    protected $relpath = null;

    protected $basepath = null;

    /** The database of the forum. */
    public ?DatabaseInterface $ext_database = null;

    /**
     * A table of a forum which was a Joomla component. Joomla 6 cannot install these components, but a site upgraded from an
     * older Joomla still has their tables: the table is enough to import the forum.
     */
    protected ?string $detectTable = null;

    /** @var array<int, array{0: string, 1: string, 2: ?bool}> The lines of the detection: label, value, success. */
    protected array $messages = [];

    private array $errors = [];

    private ?bool $detected = null;

    public function __construct()
    {
        $this->params = ImporterState::getInstance()->getParams();

        $this->getPath();

        if (!$this->detectComponent()) {
            return;
        }

        try {
            $this->ext_database = $this->getDatabase();
        } catch (\RuntimeException $e) {
            $this->setError($e->getMessage());

            return;
        }

        $this->initialize();
    }

    /**
     * Get the forum path from the settings of the importer, or find it.
     */
    public function getPath($absolute = false)
    {
        if (!$this->external) {
            return '';
        }

        $path = null;

        // No path set: look for the forum in the Joomla root, in its parents and in their folders.
        if (!$this->params->get('path')) {
            if ($this->detectComponent(JPATH_ROOT)) {
                return $absolute ? JPATH_ROOT : '';
            }

            $parents = trim(Uri::root(true), '/');
            $parents = $parents ? \count(explode('/', $parents)) : 0;

            for (; $parents >= 0 && $path === null; $parents--) {
                $ppath = trim(str_repeat('/..', $parents), '/');

                foreach ($this->folders(JPATH_ROOT . "/{$ppath}") as $folder) {
                    if ($this->detectComponent(JPATH_ROOT . "/{$ppath}/{$folder}")) {
                        $path = trim("{$ppath}/{$folder}", '/');

                        break;
                    }
                }
            }
        }

        $this->relpath  = $path ?? (string) $this->params->get('path');
        $this->basepath = JPATH_ROOT . "/{$this->relpath}";
        $this->params->set('path', $this->relpath);

        return $absolute ? $this->basepath : $this->relpath;
    }

    /**
     * Whether the forum is there: a component of this Joomla site (or its tables), or an external forum (each exporter checks
     * its own files).
     */
    public function detectComponent($path = null)
    {
        if ($this->detected !== null) {
            return $this->detected;
        }

        if (!$this->extname || $this->external) {
            return $this->detected = false;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->where($db->quoteName('element') . ' = ' . $db->quote("com_{$this->extname}"));

        if ($db->setQuery($query)->loadResult()) {
            return $this->detected = true;
        }

        if ($this->detectTable) {
            $tables = $db->getTableList();

            return $this->detected = \in_array($db->replacePrefix($this->detectTable), $tables, true);
        }

        return $this->detected = false;
    }

    /**
     * The database of the forum: for a forum in the database of Joomla a connection of its own, so that the export never
     * changes the session of Joomla's connection.
     */
    public function getDatabase()
    {
        $app = Factory::getApplication();

        return $this->connect([
            'driver'   => $app->get('dbtype'),
            'host'     => $app->get('host'),
            'user'     => $app->get('user'),
            'password' => $app->get('password'),
            'database' => $app->get('db'),
            'prefix'   => $app->get('dbprefix'),
        ]);
    }

    /**
     * Open a connection to the database of a forum.
     *
     * The export only reads. Its queries were written for MySQL 5: a strict MySQL refuses some of them (a GROUP BY which
     * does not name every column, a zero date), so the connection of the export is not strict.
     *
     * @param   array  $options  driver, host, user, password, database, prefix
     */
    protected function connect(array $options): DatabaseInterface
    {
        $options['driver'] = $options['driver'] ?: 'mysqli';
        // Without it the driver of Joomla connects with utf8 (3 bytes): an emoji of the forum would come out as ?.
        $options['utf8mb4'] ??= true;

        $db = (new DatabaseFactory())->getDriver($options['driver'], $options);
        $db->connect();
        $db->setQuery("SET SESSION sql_mode = ''")->execute();

        return $db;
    }

    /**
     * The settings of a PHP configuration file of a forum (config.php of phpBB, Settings.php of SMF), read without running it:
     * the file can have code (SMF redirects to its installer while that is there).
     *
     * @return  array<string, string|int>  The variables which the file sets to a literal, by name without the $.
     */
    protected function readPhpConfig(string $file): array
    {
        if (!is_file($file) || !\is_string($code = file_get_contents($file))) {
            return [];
        }

        $tokens = array_values(array_filter(
            token_get_all($code),
            static fn ($token) => !\is_array($token) || !\in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $vars   = [];

        foreach ($tokens as $i => $token) {
            if (!\is_array($token) || $token[0] !== T_VARIABLE || ($tokens[$i + 1] ?? null) !== '=') {
                continue;
            }

            $value = $tokens[$i + 2] ?? null;

            if (!\is_array($value) || ($tokens[$i + 3] ?? null) !== ';') {
                continue;
            }

            $name = substr($token[1], 1);

            if ($value[0] === T_CONSTANT_ENCAPSED_STRING) {
                $quote       = $value[1][0];
                $string      = substr($value[1], 1, -1);
                $vars[$name] = $quote === "'"
                    ? strtr($string, ["\\'" => "'", '\\\\' => '\\'])
                    : stripcslashes($string);
            } elseif ($value[0] === T_LNUMBER) {
                $vars[$name] = (int) $value[1];
            }
        }

        return $vars;
    }

    public function initialize()
    {
    }

    public function &getConfig()
    {
        if (empty($this->config)) {
            $this->config = ComponentHelper::getParams("com_{$this->extname}");
        }

        return $this->config;
    }

    /**
     * The import options which this forum can export, with their progress.
     *
     * @return  array<int, array{name: string, task: string, desc: string, status: int, total: int}>
     */
    /**
     * The addresses of the old forum, for the redirect of its old links by the system plugin: regular expressions
     * matched against the path and query of a request (as "/forum/viewtopic.php?f=2&t=12"), with named groups. topic,
     * message, category and user are ids of the forum (Kunena keeps the ids; the users go through the user map);
     * username, topicslug and categoryslug are looked up (the slugs in the rows of the option redirects).
     * The more specific patterns first: the first which matches decides.
     *
     * @return  string[]
     */
    public static function getRedirects(): array
    {
        return [];
    }

    public function getExportOptions(ImportModel $importer): array
    {
        $exportOpt = [];
        $state     = ImporterState::getInstance();

        foreach ($importer->getImportOptions() as $option) {
            $count = $this->countData($option);

            if ($count !== false) {
                $exportOpt[] = [
                    'name'   => $option,
                    'task'   => 'COM_KUNENAIMPORTER_TASK_' . strtoupper($option),
                    'desc'   => 'COM_KUNENAIMPORTER_DESCRIPTION_' . strtoupper($option),
                    'status' => (int) $state->get($option),
                    'total'  => (int) $count,
                ];
            }
        }

        return $exportOpt;
    }

    public function isCompatible($version)
    {
        // A forum whose version cannot be read (its manifest is gone) is accepted: the detection says so.
        if ($version === null || $version === false || $version === '') {
            return true;
        }

        if ((!empty($this->versionmin) && version_compare($version, $this->versionmin, '<'))
            || (!empty($this->versionmax) && version_compare($version, $this->versionmax, '>'))
        ) {
            return false;
        }

        return true;
    }

    /**
     * Check everything which the import needs, and keep the lines of the detection.
     */
    public function detect()
    {
        if (!class_exists(KunenaForum::class) || !KunenaForum::installed() || !KunenaForum::isCompatible('8.0')) {
            $this->addMessage('COM_KUNENAIMPORTER_DETECT_KUNENA', Text::_('COM_KUNENAIMPORTER_DETECT_FAILED'), false);
            $this->setError(Text::sprintf('COM_KUNENAIMPORTER_ERROR_KUNENA', '8.0'));

            return false;
        }

        $this->addMessage('COM_KUNENAIMPORTER_DETECT_KUNENA', KunenaForum::version(), true);

        if (static::class === self::class) {
            $this->setError(Text::_('COM_KUNENAIMPORTER_ERROR_NO_FORUM'));

            return false;
        }

        if ($this->external) {
            if (!is_dir((string) $this->basepath)) {
                $this->addMessage('COM_KUNENAIMPORTER_DETECT_PATH', (string) $this->relpath, false);
                $this->setError(Text::sprintf('COM_KUNENAIMPORTER_ERROR_PATH', $this->exttitle, $this->basepath));

                return false;
            }

            $this->relpath = Path::clean((string) $this->relpath);
            $this->addMessage('COM_KUNENAIMPORTER_DETECT_PATH', $this->relpath ?: '/', true);
        }

        if (!$this->detectComponent()) {
            $this->addMessage(Text::sprintf('COM_KUNENAIMPORTER_DETECT_FORUM', $this->exttitle), Text::_('COM_KUNENAIMPORTER_DETECT_FAILED'), false);
            $this->setError(Text::sprintf('COM_KUNENAIMPORTER_ERROR_NOT_FOUND', $this->exttitle));

            return false;
        }

        $this->addMessage(Text::sprintf('COM_KUNENAIMPORTER_DETECT_FORUM', $this->exttitle), Text::_('COM_KUNENAIMPORTER_DETECT_OK'), true);

        if (!$this->ext_database) {
            if (!$this->getError()) {
                $this->setError(Text::_('COM_KUNENAIMPORTER_ERROR_DATABASE'));
            }

            $this->addMessage('COM_KUNENAIMPORTER_DETECT_DATABASE', Text::_('COM_KUNENAIMPORTER_DETECT_FAILED'), false);

            return false;
        }

        $this->addMessage('COM_KUNENAIMPORTER_DETECT_DATABASE', Text::_('COM_KUNENAIMPORTER_DETECT_OK'), true);

        try {
            $this->version = $this->getVersion();
        } catch (\RuntimeException $e) {
            $this->setError($e->getMessage());
            $this->addMessage(Text::sprintf('COM_KUNENAIMPORTER_DETECT_VERSION', $this->exttitle), Text::_('COM_KUNENAIMPORTER_DETECT_FAILED'), false);

            return false;
        }

        if (!$this->isCompatible($this->version)) {
            $this->setError(Text::sprintf('COM_KUNENAIMPORTER_ERROR_VERSION', $this->exttitle, $this->version));
            $this->addMessage(Text::sprintf('COM_KUNENAIMPORTER_DETECT_VERSION', $this->exttitle), (string) $this->version, false);

            return false;
        }

        $version = $this->version ?: Text::_('COM_KUNENAIMPORTER_DETECT_VERSION_UNKNOWN');
        $this->addMessage(Text::sprintf('COM_KUNENAIMPORTER_DETECT_VERSION', $this->exttitle), (string) $version, true);

        return true;
    }

    /**
     * The version of the component, from its manifest.
     */
    public function getVersion()
    {
        foreach (["{$this->extname}.xml", "com_{$this->extname}.xml", 'manifest.xml'] as $file) {
            $xml = JPATH_ADMINISTRATOR . "/components/com_{$this->extname}/{$file}";

            if (is_file($xml)) {
                $parser = simplexml_load_file($xml);

                return $parser ? (string) $parser->version[0] : false;
            }
        }

        return false;
    }

    /**
     * Add a line to the detection.
     *
     * @param   string     $label    A language key or a text.
     * @param   string     $value    The value found.
     * @param   bool|null  $success  Whether the value is right (null: only information).
     */
    protected function addMessage($label, $value = '', $success = null)
    {
        $this->messages[] = [Text::_($label), (string) $value, $success];
    }

    /**
     * @return  array<int, array{0: string, 1: string, 2: ?bool}>
     */
    public function getMessages(): array
    {
        return $this->messages;
    }

    public function setError($error)
    {
        $this->errors[] = (string) $error;
    }

    public function getError()
    {
        return $this->errors ? end($this->errors) : '';
    }

    /**
     * Remove htmlentities, addslashes etc.
     */
    protected function parseText(&$s)
    {
    }

    /**
     * Convert BBCode to Kunena BBCode.
     */
    protected function parseBBCode(&$s)
    {
    }

    /**
     * Convert HTML to Kunena BBCode.
     */
    /**
     * HTML of the forum into BBCode, with the shared converter (see htmlConverter() for the options of a forum).
     */
    protected function parseHTML(&$html)
    {
        $html = $this->htmlConverter()->convert((string) $html);
    }

    /**
     * The converter of the HTML of this forum: an exporter changes its options (new lines, addresses, smilies, quotes).
     */
    protected function htmlConverter(): HtmlConverter
    {
        return new HtmlConverter();
    }

    /**
     * Map a Joomla user to an external user.
     *
     * @param   object  $joomlauser  (id, username, email)
     *
     * @return  int  The id of the external user.
     */
    public function mapJoomlaUser($joomlauser)
    {
        return $joomlauser->id;
    }

    public function getCount($query)
    {
        try {
            $this->ext_database->setQuery($query);

            return (int) $this->ext_database->loadResult();
        } catch (\RuntimeException $e) {
            $this->setError($e->getMessage());
            $this->addMessage('COM_KUNENAIMPORTER_DETECT_ERROR', $e->getMessage(), false);

            return 0;
        }
    }

    public function &getExportData($query, $start = 0, $limit = 0, $key = null)
    {
        $result = [];

        try {
            if ($limit > 0) {
                $query .= ' LIMIT ' . max(0, (int) $start) . ', ' . (int) $limit;
            }

            $this->ext_database->setQuery($query);
            $result = $this->ext_database->loadObjectList((string) $key);
        } catch (\RuntimeException $e) {
            $this->setError($e->getMessage());
            Log::add('Kunena Importer export failed: ' . $e->getMessage(), Log::ERROR, 'kunena-import');
            Factory::getApplication()->enqueueMessage(Text::sprintf('COM_KUNENAIMPORTER_ERROR_EXPORT', $e->getMessage()), 'error');
        }

        return $result;
    }

    /**
     * The number of rows of an import option, or false when this forum cannot export it.
     */
    public function countData($operation)
    {
        $func = "count{$operation}";

        if (method_exists($this, $func)) {
            return $this->$func();
        }

        return false;
    }

    public function &exportData($operation, $start = 0, $limit = 0, $lastkey = 0)
    {
        $result = [];
        $func   = "export{$operation}";

        if (method_exists($this, $func)) {
            $result = $this->$func($start, $limit, $lastkey);
        }

        return $result;
    }

    public function countMapUsers()
    {
        if (!$this->external) {
            return false;
        }

        $db = Factory::getContainer()->get(DatabaseInterface::class);

        return (int) $db->setQuery('SELECT COUNT(*) FROM #__users')->loadResult();
    }

    public function &exportMapUsers($start = 0, $limit = 0, $lastkey = 0)
    {
        $db      = Factory::getContainer()->get(DatabaseInterface::class);
        $lastkey = (int) $lastkey;

        if (!$start) {
            // During the first run map all the easy users: the same username and email.
            $db->setQuery(
                'INSERT INTO #__kunenaimporter_users (extid, id)
				(SELECT i.extid, u.id FROM #__kunenaimporter_users AS i
				INNER JOIN #__users AS u ON LOWER(i.username) COLLATE utf8mb4_bin = LOWER(u.username) COLLATE utf8mb4_bin
					AND LOWER(i.email) COLLATE utf8mb4_bin = LOWER(u.email) COLLATE utf8mb4_bin
				WHERE i.id IS NULL)
				ON DUPLICATE KEY UPDATE id=VALUES(id)'
            )->execute();
        }

        $db->setQuery(
            "SELECT u.id, u.username, u.email, i.extid, i.id AS mapped_id
			FROM #__users AS u
			LEFT JOIN #__kunenaimporter_users AS i ON i.id=u.id
			WHERE u.id>{$lastkey}
			ORDER BY u.id",
            0,
            (int) $limit
        );
        $users = $db->loadObjectList('id');

        foreach ($users as $user) {
            $extid = $user->extid ?: $this->mapJoomlaUser($user);

            if ($extid && $user->id != $user->mapped_id) {
                $extuser = new ExtUser($db);

                if ($extuser->load((int) $extid) && !$extuser->id) {
                    // The forum found its user by the username (the collation of a forum can ignore accents: Ádmin is
                    // admin). Only the same email makes it the same person: else the administrator chooses.
                    if (mb_strtolower((string) $extuser->email) === mb_strtolower((string) $user->email)) {
                        $extuser->id = $user->id;
                    } elseif (!$extuser->conflict) {
                        $extuser->conflict = $user->id;
                    }

                    $extuser->store();
                }
            }
        }

        return $users;
    }

    public function countCreateUsers()
    {
        if (!$this->external || $this->params->get('useradd') !== 'yes') {
            return false;
        }

        $db = Factory::getContainer()->get(DatabaseInterface::class);

        return (int) $db->setQuery('SELECT COUNT(*) FROM #__kunenaimporter_users')->loadResult();
    }

    public function &exportCreateUsers($start = 0, $limit = 0, $lastkey = 0)
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $db->setQuery('SELECT * FROM #__kunenaimporter_users ORDER BY extid' . ($limit > 0 ? ' LIMIT ' . max(0, (int) $start) . ', ' . (int) $limit : ''));
        $users = [];

        foreach ($db->loadAssocList('extid') as $extid => $row) {
            $extuser = new ExtUser($db);
            $extuser->bind($row);
            $extuser->exists(true);
            $users[$extid] = $extuser;
        }

        return $users;
    }

    /**
     * The folders of a folder (none when it cannot be read).
     *
     * @return  string[]
     */
    protected function folders(string $path): array
    {
        if (!is_dir($path) || !is_readable($path)) {
            return [];
        }

        $folders = [];

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry[0] !== '.' && is_dir("{$path}/{$entry}")) {
                $folders[] = $entry;
            }
        }

        return $folders;
    }
}
