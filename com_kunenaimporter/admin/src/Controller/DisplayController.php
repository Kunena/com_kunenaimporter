<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Component\Importer\Administrator\Controller;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseInterface;
use Kunena\Component\Importer\Administrator\Exporter\Exporter;
use Kunena\Component\Importer\Administrator\Exporter\ExporterFactory;
use Kunena\Component\Importer\Administrator\Helper\ImportCheck;
use Kunena\Component\Importer\Administrator\Helper\ImporterState;
use Kunena\Component\Importer\Administrator\Model\ImportModel;
use Kunena\Component\Importer\Administrator\Table\ExtUser;
use Kunena\Forum\Libraries\Forum\KunenaForum;

/**
 * The tasks of the importer.
 *
 * @since  8.0.0
 */
class DisplayController extends BaseController
{
    /** The rows of one batch of the import. */
    private const int IMPORT_LIMIT = 500;

    /** The users of one batch of the mapping. */
    private const int MAP_LIMIT = 100;

    /** Seconds of work in one request; the page continues with the next request. */
    private const int TIME_SLICE = 5;

    protected $default_view = 'start';

    private ?float $started = null;

    public function __construct($config = [], $factory = null, $app = null, $input = null)
    {
        parent::__construct($config, $factory, $app, $input);

        $now = Factory::getDate();
        Log::addLogger(['text_file' => "kunenaimport-{$now->format('Ymd')}.php"], JDEBUG ? Log::ALL : Log::ALL & ~Log::DEBUG, ['kunena-import']);
    }

    public function display($cachable = false, $urlparams = [])
    {
        $view = $this->input->getCmd('view', '');

        // Without a forum chosen the importer starts with the choice.
        if (!ImporterState::getInstance()->getParam('extforum') || $view === '') {
            $view = ImporterState::getInstance()->getParam('extforum') ? 'options' : 'start';
        }

        $this->input->set('view', $view);

        return parent::display($cachable, $urlparams);
    }

    /**
     * Choose the forum to import.
     */
    public function start(): void
    {
        $this->checkToken('request');
        $this->requireAdmin();

        $state = ImporterState::getInstance();
        $forum = $this->input->getCmd('select', '');

        if (!ExporterFactory::exists($forum)) {
            $this->setRedirect($this->url(), Text::_('COM_KUNENAIMPORTER_ERROR_NO_FORUM'), 'error');

            return;
        }

        if ($state->getParam('extforum') !== $forum) {
            // Another forum: the path of the previous one is not its path, and nothing of the previous import is done.
            $state->setParam('extforum', $forum);
            $state->setParam('path', '');
            $state->setParam('usermode', 'joomla');
            $state->setParam('useradd', 'no');
            $state->set('state', null);
            $state->set('Users', null);

            foreach ((new ImportModel())->getImportOptions() as $option) {
                $state->set($option, -1);
            }
        }

        $exporter = ExporterFactory::create($forum);

        if (!$exporter->detectComponent()) {
            $this->app->enqueueMessage(Text::sprintf('COM_KUNENAIMPORTER_ERROR_NOT_DETECTED', $exporter->exttitle), 'warning');
        }

        $state->save();
        $this->setRedirect($this->url('&view=options'));
    }

    /**
     * Save the settings of the import (path, users).
     */
    public function save(): void
    {
        $this->checkToken();
        $this->requireAdmin();

        $this->saveSettings();
        ImporterState::getInstance()->save();

        $this->setRedirect($this->url('&view=options'), Text::_('COM_KUNENAIMPORTER_SETTINGS_SAVED'));
    }

    /**
     * Check the forum before the import, without writing to Kunena: the findings are shown on the options page.
     */
    public function check(): void
    {
        $this->checkToken();

        if (!$this->kunenaReady()) {
            return;
        }

        $state    = ImporterState::getInstance();
        $exporter = ExporterFactory::create((string) $state->getParam('extforum'));

        if (!$exporter->detect() || $exporter->getError()) {
            $this->setRedirect($this->url('&view=options'), $exporter->getError(), 'error');

            return;
        }

        @set_time_limit(300);

        $state->set('check', json_encode(['time' => Factory::getDate()->toSql(), 'findings' => (new ImportCheck($exporter))->run()]));
        $state->save();

        $this->setRedirect($this->url('&view=options') . '#kunenaimporter-check');
    }

    /**
     * Import the chosen options, for TIME_SLICE seconds; the progress page asks for the next batch.
     */
    public function import(): void
    {
        $this->checkToken('request');

        if (!$this->kunenaReady()) {
            return;
        }

        $state = ImporterState::getInstance();

        if ($this->settingsChanged()) {
            $this->requireAdmin();
            $this->saveSettings();
            $state->save();
            $this->setRedirect($this->url('&view=options'), Text::_('COM_KUNENAIMPORTER_SETTINGS_SAVED_TRY_AGAIN'), 'notice');

            return;
        }

        $exporter = ExporterFactory::create((string) $state->getParam('extforum'));
        $importer = new ImportModel();

        if (!$exporter->detect() || $exporter->getError()) {
            $this->setRedirect($this->url('&view=options'), $exporter->getError(), 'error');

            return;
        }

        $params  = $this->getSelected();
        $timeout = false;

        try {
            foreach ($importer->getImportOptions() as $option) {
                if (!isset($params[$option])) {
                    continue;
                }

                $start   = (int) $state->get($option);
                $lastkey = $start > 0 ? $state->get('lastkey' . $option, 0) : 0;

                // Whether the users of Joomla are deleted with the users of the forum.
                $truncatejoomla = $exporter->external && $state->getParam('usermode') === 'external';

                do {
                    if ($start < 0 || $params[$option]) {
                        $importer->truncateData($option, $truncatejoomla);
                        $params[$option] = $start = 0;
                        $lastkey         = 0;
                    }

                    $data   = $exporter->exportData($option, $start, self::IMPORT_LIMIT, $lastkey);
                    $icount = $importer->importData($option, $data);
                    $count  = \count($data);
                    $start += $count;

                    // The last key of the batch: the next batch starts after it (much faster than an offset).
                    if (end($data) !== false) {
                        $lastkey = key($data);
                    }

                    if ($option === 'createusers') {
                        $state->set('MapUsers', (int) $state->get('MapUsers') + $icount);
                    }

                    $state->set($option, $start);
                    $state->set('lastkey' . $option, $lastkey);
                    $timeout = $this->checkTimeout();

                    unset($data);
                } while ($count && !$timeout);

                // The option is done: it is not imported again by the next batch.
                if (!$timeout) {
                    unset($params[$option]);
                }

                if ($timeout) {
                    break;
                }
            }
        } catch (\RuntimeException $e) {
            Log::add('Kunena Importer: ' . $e->getMessage(), Log::ERROR, 'kunena-import');
            $state->set('state', $params);
            $state->save();
            $this->setRedirect($this->url('&view=options'), Text::sprintf('COM_KUNENAIMPORTER_ERROR_IMPORT', $e->getMessage()), 'error');

            return;
        }

        $state->set('state', $params);
        $state->save();

        if ($timeout) {
            $this->setRedirect($this->url('&view=progress'));

            return;
        }

        $this->setRedirect($this->url('&view=options'), Text::_('COM_KUNENAIMPORTER_IMPORT_DONE'));
    }

    /**
     * Empty the tables of the chosen options.
     */
    public function truncate(): void
    {
        $this->checkToken();

        if (!$this->kunenaReady()) {
            return;
        }

        $state    = ImporterState::getInstance();
        $importer = new ImportModel();
        $selected = $this->getSelected();
        $done     = [];

        foreach ($importer->getImportOptions() as $option) {
            if (isset($selected[$option])) {
                $state->set($option, -1);
                $importer->truncateData($option);
                $done[] = Text::_('COM_KUNENAIMPORTER_TASK_' . strtoupper($option));
            }
        }

        $state->save();
        $this->setRedirect($this->url('&view=options'), $done ? Text::sprintf('COM_KUNENAIMPORTER_TRUNCATED', implode(', ', $done)) : Text::_('COM_KUNENAIMPORTER_NOTHING_SELECTED'), $done ? 'message' : 'warning');
    }

    public function stopimport(): void
    {
        $this->setRedirect($this->url('&view=options'));
    }

    public function stopmapping(): void
    {
        $this->setRedirect($this->url('&view=users'));
    }

    /**
     * Forget the mapping of all the users.
     */
    public function truncatemap(): void
    {
        $this->checkToken();

        if (!$this->kunenaReady()) {
            return;
        }

        (new ImportModel())->truncateData('users');

        $state = ImporterState::getInstance();
        $state->set('users', -1);
        $state->set('mapusers', -1);
        $state->set('createusers', -1);
        $state->save();

        $this->setRedirect($this->url('&view=users'), Text::_('COM_KUNENAIMPORTER_MAPPING_DELETED'));
    }

    /**
     * Map the users which are not mapped yet, for TIME_SLICE seconds.
     */
    public function mapusers(): void
    {
        $this->checkToken('request');

        if (!$this->kunenaReady()) {
            return;
        }

        $state    = ImporterState::getInstance();
        $exporter = ExporterFactory::create((string) $state->getParam('extforum'));

        if (!$exporter->detect() || $exporter->getError()) {
            $this->setRedirect($this->url('&view=users'), $exporter->getError(), 'error');

            return;
        }

        $importer = new ImportModel();
        $empty    = ['start' => 0, 'all' => 0, 'new' => 0, 'conflict' => 0, 'failed' => 0, 'total' => 0, 'now' => 0];
        $result   = (array) $state->get('MapUsersRes', $empty) + $empty;

        do {
            $result = $importer->mapUsers($result, self::MAP_LIMIT);
            $state->set('MapUsersRes', $result);
            $timeout = $this->checkTimeout();
        } while ($result['now'] && !$timeout);

        if ($timeout) {
            $state->save();
            $this->setRedirect($this->url('&view=mapusers'));

            return;
        }

        $state->set('MapUsersRes', $empty);
        $state->save();
        $this->setRedirect(
            $this->url('&view=users'),
            Text::sprintf('COM_KUNENAIMPORTER_MAPPED', $result['new'], $result['total'], $result['conflict'], $result['failed'])
        );
    }

    /**
     * Map one external user: to a Joomla user, to a new user, or to an id typed in.
     */
    public function select(): void
    {
        $this->checkToken();

        if (!$this->kunenaReady()) {
            return;
        }

        $extid  = $this->input->getInt('extid', 0);
        $choice = (string) $this->input->post->getString('choice', '');
        $db     = Factory::getContainer()->get(DatabaseInterface::class);

        $extuser = new ExtUser($db);

        if (!$extid || !$extuser->load($extid)) {
            $this->setRedirect($this->url('&view=users'), Text::_('COM_KUNENAIMPORTER_ERROR_NO_USER'), 'error');

            return;
        }

        if ($choice === 'new') {
            $userid = 0;
        } elseif ($choice === 'id') {
            $userid = $this->input->getInt('userid', 0);
        } else {
            $userid = (int) $choice;
        }

        if ($choice !== 'new' && $userid <= 0) {
            $this->setRedirect($this->url('&view=user&extid=' . $extid), Text::_('COM_KUNENAIMPORTER_ERROR_CHOOSE_USER'), 'warning');

            return;
        }

        $replace  = (bool) $this->input->getInt('replace', 0);
        $importer = new ImportModel();
        $oldid    = (int) $extuser->id;

        // What was moved to the previous user goes back to the placeholder of the external user.
        if ($oldid > 0) {
            $importer->updateUserData($oldid, -$extid);
        }

        if ($userid === 0) {
            $extuser->id = null;
            $created     = $importer->createUser($extuser);

            if (!\is_int($created) || $created <= 0) {
                $this->setRedirect($this->url('&view=users'), (string) $created, 'warning');

                return;
            }

            $this->setRedirect($this->url('&view=users'), Text::_('COM_KUNENAIMPORTER_USER_CREATED'));

            return;
        }

        if (!$importer->updateUserData(-$extid, $userid, $replace)) {
            // The user id is taken: back to the previous mapping.
            $importer->updateUserData(-$extid, $oldid);
            $this->setRedirect($this->url('&view=users'));

            return;
        }

        $extuser->save(['id' => $userid, 'conflict' => null]);
        $this->setRedirect($this->url('&view=users'), Text::_('COM_KUNENAIMPORTER_USER_MAPPED'));
    }

    /**
     * The options which the administrator selected (on the form), or the selection kept from the previous batch.
     *
     * @return  array<string, int>  1 when the option is done and imported again (emptied first).
     */
    private function getSelected(): array
    {
        $state = ImporterState::getInstance();

        if ($this->input->getBool('form')) {
            $values = [];

            foreach ((array) $this->input->post->get('cid', [], 'array') as $option => $value) {
                $values[(string) $option] = (int) $value;
            }

            $state->set('state', $values);

            return $values;
        }

        return (array) $state->get('state', []);
    }

    private function settingsChanged(): bool
    {
        $settings = (array) $this->input->post->get('jform', [], 'array');
        $state    = ImporterState::getInstance();

        foreach (['path', 'usermode', 'useradd'] as $name) {
            if (\array_key_exists($name, $settings) && (string) $state->getParam($name) !== (string) $settings[$name]) {
                return true;
            }
        }

        return false;
    }

    private function saveSettings(): void
    {
        $settings = (array) $this->input->post->get('jform', [], 'array');
        $state    = ImporterState::getInstance();

        if (\array_key_exists('path', $settings)) {
            // A path relative to the Joomla folder, without the parts which would leave the server's folders of sites.
            $path = trim(str_replace('\\', '/', (string) $settings['path']), '/');
            $state->setParam('path', preg_replace('#[^A-Za-z0-9_\-./]#', '', $path));
        }

        if (\in_array($settings['usermode'] ?? null, ['joomla', 'external'], true)) {
            $state->setParam('usermode', $settings['usermode']);
        }

        if (\in_array($settings['useradd'] ?? null, ['no', 'yes'], true)) {
            $state->setParam('useradd', $settings['useradd']);
        }
    }

    /**
     * Settings (the path of the forum is read as PHP) need the right to configure the component.
     */
    private function requireAdmin(): void
    {
        if (!$this->app->getIdentity()->authorise('core.admin', 'com_kunenaimporter')) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }
    }

    private function kunenaReady(): bool
    {
        if (!class_exists(KunenaForum::class) || !KunenaForum::installed() || !KunenaForum::isCompatible('8.0')) {
            $this->setRedirect($this->url(), Text::sprintf('COM_KUNENAIMPORTER_ERROR_KUNENA', '8.0'), 'error');

            return false;
        }

        KunenaForum::setup();

        return true;
    }

    private function checkTimeout(): bool
    {
        $this->started ??= microtime(true);

        return microtime(true) - $this->started >= self::TIME_SLICE;
    }

    private function url(string $query = ''): string
    {
        return Route::_('index.php?option=com_kunenaimporter' . $query, false);
    }
}
