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
use Joomla\CMS\Filter\OutputFilter;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;

/**
 * phpBB3 Exporter Class
 *
 * Exports almost all data from phpBB3.
 *
 * @todo Configuration import needs some work
 * @todo Forum ACL not exported (except for moderators)
 * @todo URL avatars not exported
 * @todo Ranks not exported
 * @todo Private messages (including attachments) not exported
 * @todo Some emoticons may be missing (images/db are not exported)
 * @todo Assure that category aliases do not conflict (Announcements / Announcements)
 * @todo Sections aren’t sections after migration..
 */
class Phpbb3Exporter extends Exporter
{
	/**
	 * The addresses of the old forum, for the redirect of its links. phpBB 3: viewtopic.php?p= (a post), ?t= (a topic), viewforum.php?f=, memberlist.php?mode=viewprofile&u=.
	 *
	 * @return  string[]
	 */
	public static function getRedirects(): array
	{
		return [
			'#/viewtopic\.php\?(?:.*&)?p=(?<message>\d+)#',
			'#/viewtopic\.php\?(?:.*&)?t=(?<topic>\d+)#',
			'#/viewforum\.php\?(?:.*&)?f=(?<category>\d+)#',
			'#/memberlist\.php\?(?=.*\bmode=viewprofile\b)(?:.*&)?u=(?<user>\d+)#',
		];
	}

	/** The message whose BBCode is converted, for the log and the uid of phpBB. */
	protected $post_id = null;

	protected $bbcode_id = null;

	protected $bbcode_uid = null;

	/**
	 * Extension name
	 *
	 * @var string
	 */
	public $extname = 'phpbb3';

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = 'phpBB3';

	/**
	 * External application
	 *
	 * @var bool
	 */
	public $external = true;

	/**
	 * Minimum required version
	 *
	 * @var string or null
	 */
	protected $versionmin = '3.0.0';

	/**
	 * Maximum accepted version
	 *
	 * @var string or null
	 */
	protected $versionmax = '4.0.999';

	protected $dbconfig = null;
	protected $login_field = null;

	/**
	 * The columns of the tables of the forum which were read, by table.
	 *
	 * @var array
	 */
	protected $columns = array();

	/**
	 * Whether a column is in a table of the forum: phpBB 3.1 and 4.0 dropped some.
	 */
	protected function hasColumn(string $table, string $column): bool
	{
		if (!isset($this->columns[$table]))
		{
			try
			{
				$this->columns[$table] = $this->ext_database->getTableColumns($table);
			}
			catch (\RuntimeException $e)
			{
				$this->columns[$table] = array();
			}
		}

		return isset($this->columns[$table][$column]);
	}

	/**
	 * The folder of the files of a storage of phpBB, relative to the forum: phpBB 4.0 keeps it in
	 * storage\<name>\config\path, phpBB 3 in a setting of its own.
	 *
	 * @param string $storage The storage of phpBB 4.0: attachment or avatar.
	 * @param string $legacy  The setting of phpBB 3: upload_path or avatar_path.
	 * @param string $default The folder of a new forum.
	 */
	protected function getStoragePath(string $storage, string $legacy, string $default): string
	{
		$config = $this->getConfig();
		$path   = $config["storage\\{$storage}\\config\\path"]->value ?? $config[$legacy]->value ?? $default;

		return trim((string) $path, '/') ?: $default;
	}

	/**
	 * The join of the users with their bans which are in force: phpBB 4.0 has the table bans, phpBB 3 banlist (with the
	 * exceptions, ban_exclude).
	 */
	protected function getBanJoin(): string
	{
		$active = '(b.ban_end = 0 OR b.ban_end > UNIX_TIMESTAMP())';

		if ($this->hasColumn('#__bans', 'ban_userid'))
		{
			return "LEFT JOIN #__bans AS b ON u.user_id = b.ban_userid AND {$active}";
		}

		$exclude = $this->hasColumn('#__banlist', 'ban_exclude') ? ' AND b.ban_exclude = 0' : '';

		return "LEFT JOIN #__banlist AS b ON u.user_id = b.ban_userid AND {$active}{$exclude}";
	}

	/**
	 * Detect if component and config.php exists
	 *
	 * @param mixed $path
	 *
	 * @return bool
	 */
	public function detectComponent($path = null)
	{
		if ($path === null)
		{
			$path = $this->basepath;
		}

		// Make sure that configuration file exist, but check also something else
		if (!is_file("{$path}/config.php") || !is_file("{$path}/includes/constants.php") || !is_file("{$path}/viewtopic.php"))
		{
			return false;
		}

		return true;
	}

	/**
	 * Get database object
	 */
	public function getDatabase()
	{
		$config   = $this->getDBConfig();
		$database = null;

		if ($config)
		{
			$app                = Factory::getApplication();
			$option['driver']   = $app->get('dbtype');
			$option['host']     = $config['dbhost'] ?? 'localhost';
			$option['port']     = !empty($config['dbport']) ? (int) $config['dbport'] : null;
			$option['user']     = $config['dbuser'] ?? '';
			$option['password'] = $config['dbpasswd'] ?? '';
			$option['database'] = $config['dbname'] ?? '';
			$option['prefix']   = $config['table_prefix'] ?? 'phpbb_';
			$database           = $this->connect($option);
		}

		return $database;
	}

	/**
	 * Get database settings
	 */
	protected function &getDBConfig()
	{
		if (!$this->dbconfig)
		{
			$this->dbconfig = $this->readPhpConfig("{$this->basepath}/config.php");
		}

		return $this->dbconfig;
	}

	public function initialize()
	{
		global $phpbb_root_path, $phpEx;

		if (!defined('IN_PHPBB'))
		{
			define('IN_PHPBB', true);
		}

		if (!defined('STRIP'))
		{
			define('STRIP', false);
		}

		$phpbb_root_path = $this->basepath . '/';
		$phpEx           = substr(strrchr(__FILE__, '.'), 1);
	}

	public function &getConfig()
	{
		if (empty($this->config))
		{
			// Check if database settings are correct
			$query = "SELECT config_name, config_value AS value FROM #__config";
			$this->ext_database->setQuery($query);
			$this->config = $this->ext_database->loadObjectList('config_name');
		}

		return $this->config;
	}

	/**
	 * Full detection
	 *
	 * Make sure that everything is OK for full import.
	 * Use $this->addMessage($html) to add status messages.
	 * If you return false, remember also to use $this->setError()
	 *
	 * @return bool
	 */
	public function detect()
	{
		// Initialize detection (also calls $this->detectComponent())
		if (!parent::detect())
		{
			return false;
		}

		// Check authentication method
		try
		{
			$query = "SELECT config_value FROM #__config WHERE config_name='auth_method'";
			$this->ext_database->setQuery($query);
			$auth_method = (string) $this->ext_database->loadResult();

			// Find out which field is used as username
			$columns = $this->ext_database->getTableColumns('#__users');
		}
		catch (\RuntimeException $e)
		{
			$this->setError($e->getMessage());
			$this->addMessage('COM_KUNENAIMPORTER_DETECT_DATABASE', $e->getMessage(), false);

			return false;
		}

		$this->addMessage('COM_KUNENAIMPORTER_DETECT_PHPBB_AUTH', $auth_method, true);
		$this->login_field = isset($columns['login_name']) ? 'login_name' : 'username_clean';
		$this->addMessage('COM_KUNENAIMPORTER_DETECT_PHPBB_LOGIN', $this->login_field, true);

		return true;
	}

	/**
	 * Get component version
	 */
	public function getVersion()
	{
		$query = "SELECT config_value FROM #__config WHERE config_name='version'";
		$this->ext_database->setQuery($query);
		$version = $this->ext_database->loadResult();

		// phpBB2 version
		if ($version[0] == '.')
		{
			$version = '2' . $version;
		}

		return $version;
	}

	/**
	 * Remove htmlentities, addslashes etc
	 *
	 * @param string $s String
	 */
	protected function parseText(&$s)
	{
		$s = html_entity_decode(self::unparseXml((string) $s));
	}

	/**
	 * The text of phpBB 3.2 and later: the XML of s9e\TextFormatter (<r>...</r>, or <t>...</t> without BBCode).
	 *
	 * Without its elements the XML is the text which the user wrote, with its BBCode, HTML-escaped as phpBB 3.0 stored it:
	 * the conversion of phpBB 3.0 goes on with it. A text of phpBB 3.0 is returned as it is.
	 */
	/**
	 * The quote of phpBB 3.2 and later, [quote=Name post_id=1 time=2 user_id=3], in the form of Kunena: [quote="Name post=1"].
	 *
	 * The user id of phpBB is not the one of Joomla: Kunena shows the name of the tag. The messages keep their id, so the
	 * link to the quoted message stays.
	 */
	public static function convertQuotes(string $s): string
	{
		return preg_replace_callback(
			'#\[quote=(?:&quot;|")?(.*?)(?:&quot;|")?((?:\s+(?:post_id|time|user_id)=\d+)+)\]#ui',
			static function (array $m): string
			{
				$post = preg_match('#post_id=(\d+)#', $m[2], $p) ? ' post=' . $p[1] : '';

				return '[quote=&quot;' . $m[1] . $post . '&quot;]';
			},
			$s
		);
	}

	public static function unparseXml(string $s): string
	{
		if (!preg_match('#^<([rt])>.*</\1>$#s', $s))
		{
			return $s;
		}

		// <br/> stands next to the line break, which stays.
		return strip_tags(str_replace(['<br/>', '<br />'], '', $s));
	}

	// BBCode patterns can be found from
	// https://github.com/phpbb/phpbb/blob/master/phpBB/includes/message_parser.php#L114-L128
	protected static $bbcodes = array(
		'code'       => array('#\[code(?:=([a-z]+))?\](.+)\[/code\]#uis', array('parseTagCode')),
		'quote'      => array('#\[quote(?:=&quot;(.*?)&quot;)?\](.+)\[/quote\]#uis', false),
		'attachment' => array('#\[attachment(?:=([a-z0-9]+))\](.*?)\[/attachment\]#uis', array('parseTagAttachment')),
		'b'          => array('#\[b\](.*?)\[/b\]#uis', false),
		'i'          => array('#\[i\](.*?)\[/i\]#uis', false),
		'ext'        => array('#\[ext(?:=(.*))?\](.*)\[/ext\]#uiU', array('parseTagUrl')),
		'url'        => array('#\[url(?:=(.*))?\](.*)\[/url\]#uiU', array('parseTagUrl')),
		'img'        => array('#\[img\](.*)\[/img\]#uiU', false),
		'size'       => array('#\[size=([\-\+]?\d+)\](.*?)\[/size\]#uis', array('parseTagSize')),
		'color'      => array('!\[color=(#[0-9a-f]{3}|#[0-9a-f]{6}|[a-z\-]+)\](.*?)\[/color\]!uis', false),
		'u'          => array('#\[u\](.*?)\[/u\]#uis', false),
		'list'       => array('#\[list(?:=(?:[a-z0-9]|disc|circle|square))?].*\[/list]#uis', false),
		'\*'         => array('#\[\*\](.*?)\[/\*\]#uis', '[li]\\1[/li]'),
		'li'         => array('#\[li\](.*?)\[/li\]#uis', false),
		'email'      => array('#\[email=?(.*?)?\](.*?)\[/email\]#uis', false),
		'flash'      => array('#\[flash=([0-9]+),([0-9]+)\](.*?)\[/flash\]#ui', false)
	);

	// HTML patterns can be found from
	// https://github.com/phpbb/phpbb/blob/master/phpBB/includes/functions.php#L3526-L3535
	protected static $bbcode_htm = array(
		array(
			'#<!\-\- e \-\-><a href="mailto:(.*?)">.*?</a><!\-\- e \-\->#u',
			'\\1'
		),
		array(
			'#<!\-\- l \-\-><a (?:class="[\w-]+" )?href="(.*?)(?:(&amp;|\?)sid=[0-9a-f]{32})?">.*?</a><!\-\- l \-\->#u',
			array(self::class, 'convertUrl')
		),
		array(
			'#<!\-\- (?:[mw]) \-\-><a (?:class="[\w-]+" )?href="(.*?)">.*?</a><!\-\- (?:[mw]) \-\->#u',
			array(self::class, 'convertUrl')
		),
		array(
			'#<!\-\- s(.*?) \-\-><img src="\{SMILIES_PATH\}\/.*? \/><!\-\- s\1 \-\->#u',
			' \\1 '
		),
		array(
			'#<!\-\- .*? \-\->#us',
			''
		),
		array(
			'#<.*?>#us',
			''
		)
	);

	public function parseTagCode(array $matches)
	{
		$type = $matches[1];
		$code = $matches[2];

		$code = str_replace('&nbsp; &nbsp;', "    ", $code);
		$code = str_replace('&nbsp;', ' ', $code);

		$code = preg_replace('#</li><li style="" class="li\d">#u', "\n", $code);

		return $type ? "[code={$type}]{$code}[/code]" : "[code]{$code}[/code]";
	}

	public function parseTagAttachment(array $matches)
	{
		if (strpos($matches[0], '<!--%20') !== false)
		{
			$matches[0] = urldecode($matches[0]);
			$matches[2] = urldecode($matches[2]);
		}

		$tag = preg_replace('#<!\-\- .*? \-\->#us', '', html_entity_decode($matches[0], ENT_COMPAT, 'UTF-8'));

		// Use bbcode_uid from the tag if it exists, otherwise assume the current post.
		$bbcode_uid = $matches[1] ? $matches[1] : $this->bbcode_uid;

		// Find out the id of the attachment defaulting on 'NA'.
		$id = preg_replace('#^<!\-\- ia(\d+) \-\->.*?<!\-\- ia\\1 \-\->$#us', '\\1', $matches[2]);

		if ($id == $matches[2])
		{
			$id = 'NA';
		}

		$filename = preg_replace('#<!\-\- .*? \-\->#us', '', $matches[2]);

		$postText = $this->post_id ? "Post {$this->post_id}:{$id} - {$tag}" : "{$tag}:{$id}";

		if (!$bbcode_uid)
		{
			Log::add("{$postText}: No bbcode_uid!", Log::WARNING, 'kunena-import');
			Factory::getApplication()->enqueueMessage("{$postText}: No bbcode_uid!");

			return htmlentities("[attachment]{$filename}[/attachment]", ENT_COMPAT, 'UTF-8');
		}

		$db    = $this->ext_database;
		$query = $db->getQuery(true);
		$query
			->select('a.attach_id AS id, a.real_filename, p.post_id, p.poster_id, p.bbcode_uid')
			->from('#__attachments AS a')
			->innerJoin('#__posts AS p ON p.post_id=a.post_msg_id')
			->order('a.attach_id DESC');

		if ($this->post_id && $bbcode_uid == $this->bbcode_uid)
		{
			// As bbcode_uid matches to the current post, use post_id.
			$query->where("p.post_id={$db->quote($this->post_id)}");
		}
		else
		{
			// External bbcode_uid, try to find it.
			$query->where("p.bbcode_uid={$db->quote($bbcode_uid)}");
		}

		$db->setQuery($query);
		$results = (array) $db->loadObjectList();

		if (isset($results[$id]))
		{
			// Attachment position exists.
			$results = array($results[$id]);
		}
		elseif (count($results) == 1)
		{
			// Post has only 1 attachment -- has to be it.
			$results = array($results[0]);
		}
		else
		{
			// By last resort try to find the attachment by name.
			foreach ($results as $key => $result)
			{
				if ($result->real_filename != $filename)
				{
					unset($results[$key]);
				}
			}
		}

		$count = count($results);

		if ($count == 0)
		{
			Log::add("{$postText}: Attachment not found.", Log::WARNING, 'kunena-import');
			Factory::getApplication()->enqueueMessage("{$postText}: Attachment not found.");
		}
		elseif ($count > 1)
		{
			Log::add("{$postText}: Too many attachments found: " . json_encode($results), Log::WARNING, 'kunena-import');
			Factory::getApplication()->enqueueMessage("{$postText}: Too many attachments found: " . json_encode($results));
		}

		$object = reset($results);
		$id     = $object ? $object->id : 0;

		if ($object && $object->real_filename != $filename)
		{
			Log::add("{$postText}: Attachment filename does not match: {$object->real_filename}", Log::WARNING, 'kunena-import');
			Factory::getApplication()->enqueueMessage("{$postText}: Attachment filename does not match: {$object->real_filename}");
		};

		return htmlentities($id ? "[attachment={$id}]{$filename}[/attachment]" : "[attachment]{$filename}[/attachment]", ENT_COMPAT, 'UTF-8');
	}

	public function parseTagUrl(array $matches)
	{
		$url = $matches[1];
		if (!$url || $url == $matches[2])
		{
			$url  = $matches[2];
			$text = '';
		}
		else
		{
			$text = $matches[2];
		}

		$url = self::convertUrl($url);

		return trim($text) ? "[url={$url}]{$text}[/url]" : "[url]{$url}[/url]";
	}

	public static function convertUrl($url)
	{
		if (is_array($url))
		{
			$url = $url[1];
		}

		return $url;
	}

	public function parseTagSize(array $matches)
	{
		$oldsize = $matches[1];
		$size    = 1;

		if ($oldsize >= 50)
		{
			$size++;
		}

		if ($oldsize >= 80)
		{
			$size++;
		}

		if ($oldsize >= 130)
		{
			$size++;
		}

		if ($oldsize >= 180)
		{
			$size++;
		}

		if ($oldsize >= 230)
		{
			$size++;
		}

		$content = $matches[2];

		return "[size={$size}]{$content}[/size]";
	}

	/**
	 * Convert BBCode to Kunena BBCode
	 *
	 * @param string $s String
	 */
	protected function parseBBCode(&$s, $id = null, $uid = null)
	{
		ob_start();

		$this->post_id    = $id;
		$this->bbcode_uid = $uid;
		$s                = self::convertQuotes(self::unparseXml((string) $s));

		if (strpos($s, '[') !== false && strpos($s, ']') !== false)
		{
			// Handle special case for attachments (we need bbcode_uid).
			$s = preg_replace('#\[attachment(=(?:.*))?:([0-9a-z]{8,8})]#uiU', '[attachment=\\2]', $s);
			$s = preg_replace('#\[\/attachment:([0-9a-z]{8,8})]#uiU', '[/attachment]', $s);

			// Remove BBCode UIDs.
			$list = implode('|', array_keys(self::$bbcodes));
			$s    = preg_replace('#\[(/?(' . $list . ')(=(.*))?):(\w:)?([0-9a-z]{8,8})]#uiU', '[\\1]', $s);

			// Go through all the BBCodes and replace if needed.
			foreach (self::$bbcodes as $array)
			{
				list($regexp, $replace) = $array;

				if ($replace === false)
				{
					continue;
				}

				if (is_array($replace))
				{
					$s = preg_replace_callback($regexp, array($this, $replace[0]), $s);
				}
				else
				{
					$s = preg_replace($regexp, $replace, $s);
				}
			}
		}

		// Go through inline links, email addresses and smileys (must be done before BBCode).
		if (strpos($s, '<') !== false && strpos($s, '>') !== false)
		{
			// Convert newlines.
			$s = str_replace('<br />', "\n", $s);

			// Go through all the HTML and replace or remove it.
			foreach (self::$bbcode_htm as $array)
			{
				list($regexp, $replace) = $array;

				if (is_array($replace))
				{
					$s = preg_replace_callback($regexp, $replace, $s);
				}
				else
				{
					$s = preg_replace($regexp, $replace, $s);
				}
			}
		}

		$s = html_entity_decode(str_replace('&nbsp;', ' ', $s), ENT_COMPAT | ENT_HTML401, 'UTF-8');

		// Output of the conversion (a notice of a regular expression) is logged: the import goes on.
		$output = ob_get_clean();

		if ($output)
		{
			Log::add('Kunena Importer: BBCode conversion: ' . strip_tags($output), Log::WARNING, 'kunena-import');
		}

		$this->bbcode_id = $this->bbcode_uid = null;
	}

	/**
	 * Map Joomla user to external user
	 *
	 * @param object $joomlauser StdClass(id, username, email)
	 *
	 * @return int External user ID
	 */
	public function mapJoomlaUser($joomlauser)
	{
		if ($this->login_field == 'login_name')
		{
			// Use login_name created by SMF to phpBB3 convertor
			$username = $joomlauser->username;
		}
		else
		{
			$username = Phpbb3Utf8::cleanString((string) $joomlauser->username, (string) $this->basepath);
		}

		$query = "SELECT user_id
			FROM #__users WHERE {$this->login_field}={$this->ext_database->Quote($username)}";

		$this->ext_database->setQuery($query);
		$result = intval($this->ext_database->loadResult());

		return $result;
	}

	/**
	 * Count total number of user groups to be exported
	 */
	public function countUserGroups()
	{
		$query = "SELECT COUNT(DISTINCT a.group_id)
			FROM #__acl_groups AS a
			INNER JOIN #__groups AS g ON a.group_id=g.group_id
			WHERE group_type IN ( 0, 1 )";

		return $this->getCount($query);
	}

	/**
	 * Export user groups
	 *
	 * Returns list of user group objects containing database fields
	 * to #__usergroups.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserGroups($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$query   = "SELECT
				a.group_id AS id,
				2 AS parent_id,
				null AS lft,
				null AS rgt,
				g.group_name AS title
			FROM #__acl_groups AS a
			INNER JOIN #__groups AS g ON a.group_id=g.group_id
			WHERE group_type IN ( 0, 1 ) AND a.group_id>{$lastkey}
			GROUP BY a.group_id
			ORDER BY a.group_id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$this->parseText($row->title);
		}

		return $result;
	}

	/**
	 * Count total number of users to be exported
	 */
	public function countUsers()
	{
		$query = "SELECT COUNT(*) FROM #__users AS u WHERE user_id > 0 AND u.user_type != 2";

		return $this->getCount($query);
	}

	/**
	 * Export users
	 *
	 * Returns list of user extuser objects containing database fields
	 * to #__kunenaimporter_users.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUsers($start = 0, $limit = 0, $lastkey = 0)
	{
		// phpbb3 user_type: 0=normal, 1=inactive, 2=ignore, 3=founder (super admin)
		$lastkey = (int) $lastkey;

		// phpBB 3.0 marks a password of phpBB2 with user_pass_convert; phpBB 3.1 dropped the column and writes $CP$ in front.
		$convert = $this->hasColumn('#__users', 'user_pass_convert') ? 'u.user_pass_convert' : '0';
		$bans    = $this->getBanJoin();
		$query   = "SELECT
			u.user_id AS extid,
			u.username_clean AS extusername,
			u.username AS name,
			u.{$this->login_field} AS username,
			u.user_email AS email,
			u.user_password AS password,
			{$convert} AS password_phpbb2,
			IF(u.user_type=3, 'Administrator', 'Registered') AS usertype,
			IF(b.ban_userid>0 OR u.user_type=1, 1, 0) AS block,
			FROM_UNIXTIME(u.user_regdate) AS registerDate,
			IF(u.user_lastvisit>0, FROM_UNIXTIME(u.user_lastvisit), '0000-00-00 00:00:00') AS lastvisitDate,
			NULL AS params
		FROM #__users AS u
		{$bans}
		WHERE u.user_id > 0 AND u.user_type != 2 AND u.user_id>{$lastkey}
		GROUP BY u.user_id
		ORDER BY u.user_id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'extid');

		foreach ($result as &$row)
		{
			$this->parseText($row->name);
			$this->parseText($row->username);
			$this->parseText($row->email);

			// Password hash check is described in phpBB3/includes/functions.php: phpbb_check_hash(),
			// _hash_crypt_private() and _hash_encode64() if we want to add plugin for phpBB3 authentication.
			// It works for all phpBB3 passwords, but phpBB2 passwords may need some extra work, which is
			// described in phpBB3/includes/auth/auth_db.php. Basically phpBB2 passwords are encoded by using
			// md5(utf8_to_cp1252(addslashes($password))).
			if ($row->password)
			{
				if ($row->password_phpbb2)
				{
					$row->password = 'phpbb2::' . $row->password;
				}
				else
				{
					$row->password = 'phpbb3::' . $row->password;
				}
			}

			unset($row->password_phpbb2);
		}

		return $result;
	}

	/**
	 * Count total number of user - group mappings to be exported
	 */
	public function countUserGroupMap()
	{
		// TODO: not used yet
		$query = "SELECT COUNT(*)
			FROM #__user_group AS a
			INNER JOIN #__users AS u ON a.user_id=u.user_id
			INNER JOIN #__groups AS g ON a.group_id=g.group_id
			WHERE a.user_id>0 AND u.user_type!=2 AND a.user_pending=0 AND g.group_type IN (0,1)
			GROUP BY user_id, group_id";

		return $this->getCount($query);
	}

	/**
	 * Export user - group map
	 *
	 * Returns list of user user-group objects containing database fields
	 * to #__user_usergroup_map.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserGroupMap($start = 0, $limit = 0)
	{
		// TODO: not used yet
		$query  = "SELECT a.user_id, a.group_id
			FROM #__user_group AS a
			INNER JOIN #__users AS u ON a.user_id=u.user_id
			INNER JOIN #__groups AS g ON a.group_id=g.group_id
			WHERE a.user_id>0 AND u.user_type!=2 AND a.user_pending=0 AND g.group_type IN (0,1)
			GROUP BY user_id, group_id
			ORDER BY user_id, group_id";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Helper function to get list of all moderators
	 */
	protected function getModerators()
	{
		static $mods = null;

		if ($mods === null)
		{
			// Get users in moderator groups
			$query  = "SELECT
				u.user_id AS userid,
				ag.forum_id AS catid
			FROM #__acl_roles AS ar
			INNER JOIN #__acl_groups AS ag ON ar.role_id=ag.auth_role_id
			INNER JOIN #__user_group AS ug ON ug.group_id=ag.group_id
			INNER JOIN #__users AS u ON u.user_id=ug.user_id AND u.user_id > 0 AND u.user_type != 2
			WHERE role_type='m_'";
			$result = $this->getExportData($query, 0, 10000);
			$mods   = array();

			foreach ($result as $item)
			{
				$mods[$item->userid][$item->catid] = 1;
			}

			// Get individual moderator rights
			$query  = "SELECT
				u.user_id AS userid,
				au.forum_id AS catid
			FROM #__acl_roles AS ar
			INNER JOIN #__acl_users AS au ON ar.role_id=au.auth_role_id
			INNER JOIN #__users AS u ON u.user_id=au.user_id AND u.user_id > 0 AND u.user_type != 2
			WHERE role_type='m_'";
			$result = $this->getExportData($query, 0, 10000);

			foreach ($result as $item)
			{
				$mods[$item->userid][$item->catid] = 1;
			}
		}

		return $mods;
	}

	/**
	 * Count total number of user profiles to be exported
	 */
	public function countUserProfile()
	{
		$query = "SELECT COUNT(*) FROM #__users AS u WHERE user_id > 0 AND u.user_type != 2";

		return $this->getCount($query);
	}

	/**
	 * Export user profiles
	 *
	 * Returns list of user profile objects containing database fields
	 * to #__kunena_users.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserProfile($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey    = (int) $lastkey;
		// phpBB 4.0 dropped Jabber.
		$jabber     = $this->hasColumn('#__users', 'user_jabber') ? 'u.user_jabber' : 'NULL';
		$query      = "SELECT
			u.user_id AS userid,
			'flat' AS view,
			u.user_sig AS signature,
			0 AS moderator,
			NULL AS banned,
			0 AS ordering,
			u.user_posts AS posts,
			u.user_avatar AS avatar,
			0 AS karma,
			0 AS karma_time,
			0 AS uhits,
			0 AS gender,
			STR_TO_DATE(u.user_birthday, '%d-%m-%Y') AS birthdate,
			NULL AS SKYPE,
			NULL AS TWITTER,
			NULL AS FACEBOOK,
			{$jabber} AS GTALK,
			NULL AS MYSPACE,
			NULL AS LINKEDIN,
			NULL AS DELICIOUS,
			NULL AS FRIENDFEED,
			NULL AS DIGG,
			NULL AS BLOGSPOT,
			NULL AS FLICKR,
			NULL AS BEBO,
			0 AS `rank`,
			(u.user_allow_viewemail=0) AS hideEmail,
			u.user_allow_viewonline AS showOnline,
			u.user_avatar_type AS avatartype
		FROM #__users AS u
		WHERE u.user_type != 2 AND u.user_id>{$lastkey}
		ORDER BY u.user_id ASC";
		$result     = $this->getExportData($query, $start, $limit, 'userid');
		$moderators = $this->getModerators();

		$config = $this->getConfig();
		$path   = $this->getStoragePath('avatar', 'avatar_path', 'images/avatars/upload');
		$salt   = ($config['avatar_salt']->value ?? '');

		foreach ($result as &$row)
		{
			// Assign global moderator status
			if (!empty($moderators[$row->userid]))
			{
				$row->moderator = 1;
			}

			// Convert bbcode in signature
			if ($row->avatar)
			{
				// phpBB 3.1 and later name the driver of the avatar.
				$drivers = array('avatar.driver.upload' => 1, 'avatar.driver.remote' => 2, 'avatar.driver.gravatar' => 2, 'avatar.driver.local' => 3);

				switch ($drivers[$row->avatartype] ?? (int) $row->avatartype)
				{
					case 1:
						// Uploaded
						$filename      = (int) $row->avatar;
						$ext           = substr(strrchr($row->avatar, '.'), 1);
						$row->avatar   = "users/{$row->avatar}";
						$row->copypath = "{$this->basepath}/{$path}/{$salt}_{$filename}.{$ext}";
						break;
					case 2:
						// URL not supported
						$row->avatar = '';
						break;
					case 3:
						// Gallery
						$row->avatar = "gallery/{$row->avatar}";
						break;
					default:
						$row->avatar = '';
				}
			}

			$this->parseBBCode($row->signature);
			$this->parseText($row->personalText);
			$this->parseText($row->location);
			$this->parseText($row->AIM);
			$this->parseText($row->YIM);
			$this->parseText($row->MSN);
			$this->parseText($row->GTALK);
			$this->parseText($row->websitename);
			$this->parseText($row->websiteurl);
		}

		return $result;
	}

	/**
	 * Count total number of sessions to be exported
	 */
	public function countSessions()
	{
		$query = "SELECT COUNT(*) FROM #__users AS u WHERE user_lastvisit>0";

		return $this->getCount($query);
	}

	/**
	 * Export user session information
	 *
	 * Returns list of session objects containing database fields
	 * to #__kunena_sessions.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportSessions($start = 0, $limit = 0)
	{
		$query  = "SELECT
			user_id AS userid,
			NULL AS allowed,
			user_lastmark AS lasttime,
			'na' AS readtopics,
			user_lastvisit AS currvisit
		FROM #__users
		WHERE user_lastvisit>0";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total number of categories to be exported
	 */
	public function countCategories()
	{
		$query = "SELECT COUNT(*) FROM #__forums";

		return $this->getCount($query);
	}

	/**
	 * Export sections and categories
	 *
	 * Returns list of category objects containing database fields
	 * to #__kunena_categories.
	 * All categories without parent are sections.
	 *
	 * NOTE: it's very important to keep category IDs (containing topics) the same!
	 * If there are two tables for sections and categories, change IDs on sections..
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportCategories($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$query   = "SELECT
			forum_id AS id,
			parent_id AS parent_id,
			forum_name AS name,
			forum_name AS alias,
			0 AS icon_id,
			(forum_status=1) AS locked,
			'joomla.level' AS accesstype,
			1 AS access,
			0 AS pub_access,
			1 AS pub_recurse,
			0 AS admin_access,
			1 AS admin_recurse,
			left_id AS ordering,
			1 AS published,
			null AS channels,
			0 AS checked_out,
			'0000-00-00 00:00:00' AS checked_out_time,
			0 AS review,
			0 AS allow_anonymous,
			0 AS post_anonymous,
			0 AS hits,
			forum_desc AS description,
			forum_rules AS headerdesc,
			'' AS class_sfx,
			1 AS allow_polls,
			'' AS topic_ordering,
			0 AS last_topic_id,
			forum_last_post_id AS last_post_id,
			forum_last_post_time AS last_post_time,
			(LENGTH(forum_desc_bitfield)>0 OR forum_desc_uid!='') AS bbcode_desc,
			(LENGTH(forum_rules_bitfield)>0 OR forum_rules_uid!='') AS bbcode_header,
			forum_desc_uid,
			forum_rules_uid,
			'' AS params
		FROM #__forums
		WHERE forum_id>{$lastkey}
		ORDER BY forum_id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$this->parseText($row->name);
			// FIXME: joomla level in J2.5
			$row->alias = OutputFilter::stringURLSafe($row->alias);

			if ($row->bbcode_desc)
			{
				$this->parseBBCode($row->description, null, $row->forum_desc_uid);
			}
			else
			{
				$this->parseText($row->description);
			}

			if ($row->bbcode_header)
			{
				$this->parseBBCode($row->headerdesc, null, $row->forum_rules_uid);
			}
			else
			{
				$this->parseText($row->headerdesc);
			}

			unset($row->forum_desc_uid, $row->forum_rules_uid);
		}

		return $result;
	}

	/**
	 * Count total number of user group - category map to be exported
	 */
	public function countCategoryGroups()
	{
		$query = "SELECT COUNT(*)
			FROM #__acl_groups AS a
			INNER JOIN #__groups AS g ON a.group_id=g.group_id
			WHERE g.group_type IN (0,1)
			GROUP BY a.forum_id, a.group_id";

		return $this->getCount($query);
	}

	/**
	 * Export user group mapping for categories
	 *
	 * Returns list of user group - category map objects containing database fields
	 * to #__kunena_xxx (TBD).
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportCategoryGroups($start = 0, $limit = 0)
	{
		// TODO: make sure that user groups do not overlap (1..9 are reserved by Joomla)
		$query  = "SELECT
				a.forum_id AS id,
				g.group_id
			FROM #__acl_groups AS a
			INNER JOIN #__groups AS g ON a.group_id=g.group_id
			WHERE g.group_type IN (0,1)
			GROUP BY a.forum_id, a.group_id
			ORDER BY a.forum_id, a.group_id ASC";
		$result = $this->getExportData($query, $start, $limit, 'id');

		return $result;
	}

	/**
	 * Count total number of moderator columns to be exported
	 */
	public function countUserCategories_Role()
	{
		$mods   = $this->getModerators();
		$result = 0;

		foreach ($mods as $items)
		{
			$result += count($items);
		}

		return $result;
	}

	/**
	 * Export moderator columns
	 *
	 * Returns list of moderator objects containing database fields
	 * to #__kunena_user_categories.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserCategories_Role($start = 0, $limit = 0)
	{
		$mods   = $this->getModerators();
		$result = array();

		foreach ($mods as $userid => $item)
		{
			foreach ($item as $catid => $value)
			{
				$mod              = new \stdClass();
				$mod->user_id     = $userid;
				$mod->category_id = $catid;
				$mod->role        = 1;
				$result[]         = $mod;
			}
		}
		$result = array_slice($result, $start, $limit);

		return $result;
	}

	/**
	 * Count total number of all read time columns to be exported
	 */
	public function countUserCategories_Allreadtime()
	{
		$query = "SELECT COUNT(*) FROM #__forums_track";

		return $this->getCount($query);
	}

	/**
	 * Export all read time columns
	 *
	 * Returns list of all userCategory objects containing database fields
	 * to #__kunena_user_categories.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserCategories_Allreadtime($start = 0, $limit = 0)
	{
		$query = "SELECT
			user_id AS user_id,
			forum_id AS category_id,
			mark_time AS allreadtime
			FROM #__forums_track";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of category subscription columns to be exported
	 */
	public function countUserCategories_Subscribed()
	{
		$query = "SELECT COUNT(*) FROM #__forums_watch";

		return $this->getCount($query);
	}

	/**
	 * Export category subscription columns
	 *
	 * Returns list of userCategory objects containing database fields
	 * to #__kunena_user_categories.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserCategories_Subscribed($start = 0, $limit = 0)
	{
		$query = "SELECT
			user_id AS user_id,
			forum_id AS category_id,
			(notify_status+1) AS subscribed
			FROM #__forums_watch";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of topics to be exported
	 */
	public function countTopics()
	{
		$query = "SELECT COUNT(*) FROM #__topics";
		$count = $this->getCount($query);

		return $count;
	}

	/**
	 * Export topics
	 *
	 * Returns list of message objects containing database fields
	 * to #__kunena_topics.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportTopics($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$query   = "SELECT
		topic_id AS id,
		forum_id AS category_id,
		topic_title AS subject,
		icon_id AS icon_id,
		(topic_status=1) AS locked,
		(topic_type>0) AS ordering,
		topic_views AS hits,
		topic_attachment AS attachments,
		0 AS poll_id,
		IF(topic_status=1,topic_moved_id,0) AS moved_id,
		topic_first_post_id AS first_post_id,
		0 AS first_post_time,
		0 AS first_post_userid,
		'' AS first_post_message,
		topic_first_poster_name AS first_post_guest_name,
		topic_last_post_id AS last_post_id,
		0 AS last_post_time,
		0 AS last_post_userid,
		'' AS last_post_message,
		topic_last_poster_name AS last_post_guest_name,
		'' AS params
		FROM #__topics
		WHERE topic_id>{$lastkey}
		ORDER BY topic_id ASC";
		// TODO: add support for announcements and global topics
		$result = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as $key => &$row)
		{
			$this->parseText($row->subject);
			$this->parseText($row->first_post_guest_name);
			$this->parseText($row->last_post_guest_name);
			$this->parseBBCode($row->first_post_message);
			$this->parseBBCode($row->last_post_message);
		}

		return $result;
	}

	/**
	 * Count total number of messages to be exported
	 */
	public function countMessages()
	{
		$query = "SELECT COUNT(*) FROM #__posts";

		return $this->getCount($query);
	}

	/**
	 * Export messages
	 *
	 * Returns list of message objects containing database fields
	 * to #__kunena_messages (and #__kunena_messages_text.message).
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportMessages($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$query   = "SELECT
			p.post_id AS id,
			IF(p.post_id=t.topic_first_post_id,0,t.topic_first_post_id) AS parent,
			p.topic_id AS thread,
			p.forum_id AS catid,
			IF(p.post_username, p.post_username, u.username) AS name,
			p.poster_id AS userid,
			u.user_email AS email,
			IF(p.post_subject, p.post_subject, t.topic_title) AS subject,
			p.post_time AS time,
			p.poster_ip AS ip,
			0 AS topic_emoticon,
			(t.topic_status=1 AND p.post_id=t.topic_first_post_id) AS locked,
			(t.topic_type>0 AND p.post_id=t.topic_first_post_id) AS ordering,
			IF(p.post_id=t.topic_first_post_id,0,t.topic_views) AS hits,
			t.topic_moved_id AS moved,
			p.post_edit_user AS modified_by,
			p.post_edit_time AS modified_time,
			p.post_edit_reason AS modified_reason,
			p.post_text AS message,
			p.enable_bbcode,
			p.bbcode_uid
		FROM #__posts AS p
		LEFT JOIN #__topics AS t ON p.topic_id = t.topic_id
		LEFT JOIN #__users AS u ON p.poster_id = u.user_id
		WHERE p.post_id>{$lastkey}
		ORDER BY p.post_id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$this->parseText($row->name);
			$this->parseText($row->email);
			$this->parseText($row->subject);

			if (!$row->modified_time)
			{
				$row->modified_by = 0;
			}

			$this->parseText($row->modified_reason);

			if ($row->moved)
			{
				// TODO: support moved messages (no txt)
				$row->message = "id={$row->moved}";
				$row->moved   = 1;
			}
			else
			{
				if ($row->enable_bbcode)
				{
					$this->parseBBcode($row->message, $row->id, $row->bbcode_uid);
				}
				else
				{
					$this->parseText($row->message);
				}
			}
		}

		return $result;
	}

	/**
	 * Count total polls to be exported
	 */
	public function countPolls()
	{
		$query = "SELECT COUNT(*) FROM #__topics WHERE poll_title!=''";

		return $this->getCount($query);
	}

	/**
	 * Export polls
	 *
	 * Returns list of poll objects containing database fields
	 * to #__kunena_polls.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportPolls($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$query   = "SELECT
			topic_id AS id,
			poll_title AS title,
			topic_id AS threadid,
			IF(poll_length>0,FROM_UNIXTIME(poll_start+poll_length),'0000-00-00 00:00:00') AS polltimetolive
		FROM #__topics
		WHERE poll_title!='' AND topic_id>{$lastkey}
		ORDER BY topic_id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		return $result;
	}

	/**
	 * Count total poll options to be exported
	 */
	public function countPollsOptions()
	{
		$query = "SELECT COUNT(*) FROM #__poll_options AS o INNER JOIN #__topics AS t ON o.topic_id=t.topic_id";

		return $this->getCount($query);
	}

	/**
	 * Export poll options
	 *
	 * Returns list of poll options objects containing database fields
	 * to #__kunena_polls_options.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportPollsOptions($start = 0, $limit = 0)
	{
		$query  = "SELECT
			0 AS id,
			t.topic_id AS pollid,
			o.poll_option_text AS text,
			o.poll_option_total AS votes
		FROM #__poll_options AS o
		INNER JOIN #__topics AS t ON o.topic_id=t.topic_id
		ORDER BY pollid, o.poll_option_id";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total poll users to be exported
	 */
	public function countPollsUsers()
	{
		$query = "SELECT COUNT(DISTINCT v.vote_user_id) FROM #__poll_votes AS v INNER JOIN #__topics AS t ON v.topic_id=t.topic_id";

		return $this->getCount($query);
	}

	/**
	 * Export poll users
	 *
	 * Returns list of poll users objects containing database fields
	 * to #__kunena_polls_users.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportPollsUsers($start = 0, $limit = 0)
	{
		// WARNING: from unknown reason pollid = threadid!!!
		$query  = "SELECT
			t.topic_id AS pollid,
			v.vote_user_id AS userid,
			COUNT(*) AS votes,
			'0000-00-00 00:00:00' AS lasttime,
			0 AS lastvote
		FROM #__poll_votes AS v
		INNER JOIN #__topics AS t ON v.topic_id=t.topic_id
		GROUP BY v.vote_user_id";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total number of all read time columns to be exported
	 */
	public function countUserTopics_Allreadtime()
	{
		$query = "SELECT COUNT(*) FROM #__topics_track";

		return $this->getCount($query);
	}

	/**
	 * Export mark read information for topics
	 *
	 * Returns list of items containing database fields
	 * to #__kunena_user_topics.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserTopics_Allreadtime($start = 0, $limit = 0)
	{
		$query = "SELECT
			user_id AS user_id,
			topic_id AS topic_id,
			forum_id AS category_id,
			0 AS message_id,
			mark_time AS time
			FROM #__topics_track";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of category subscription columns to be exported
	 */
	public function countUserTopics_Subscribed()
	{
		$query = "SELECT COUNT(*) FROM #__topics_watch";

		return $this->getCount($query);
	}

	/**
	 * Export category subscriptions
	 *
	 * Returns list of items containing database fields
	 * to #__kunena_user_topics.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserTopics_Subscribed($start = 0, $limit = 0)
	{
		$query = "SELECT
			user_id AS user_id,
			topic_id AS topic_id,
			(notify_status+1) AS subscribed
			FROM #__topics_watch";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of attachments to be exported
	 */
	public function countAttachments()
	{
		$query = "SELECT COUNT(*) FROM #__attachments";

		return $this->getCount($query);
	}

	/**
	 * Export attachments in messages
	 *
	 * Returns list of attachment objects containing database fields
	 * to #__kunena_attachments.
	 * NOTE: copies all files found in $row->copypath (full path) to Kunena.
	 *
	 * @todo Copy also private and unused attachments.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last migrated id.
	 *
	 * @return array
	 */
	public function &exportAttachments($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$query   = "SELECT
			attach_id AS id,
			post_msg_id AS mesid,
			poster_id AS userid,
			NULL AS hash,
			filesize AS size,
			'phpbb3' AS folder,
			IF(LENGTH(mimetype)>0,mimetype,extension) AS filetype,
			physical_filename AS filename,
			real_filename AS filename_real,
			attach_comment AS caption
		FROM `#__attachments`
		WHERE in_message=0 AND is_orphan=0 AND attach_id>{$lastkey}
		ORDER BY attach_id ASC";
		$result  = $this->getExportData($query, $start, $limit, 'id');
		$files   = $this->getStoragePath('attachment', 'upload_path', 'files');

		foreach ($result as &$row)
		{
			if ($row->filename != $row->filename_real)
			{
				$row->protected = 2;
			}

			// Protection = Category ACL
			$row->copypath      = "{$this->basepath}/{$files}/{$row->filename}";
			$row->copypaththumb = "{$this->basepath}/{$files}/thumb_{$row->filename}";
		}

		return $result;
	}

	/**
	 * Count total number of avatar galleries to be exported
	 */
	public function countAvatarGalleries()
	{
		return count($this->getAvatarGalleries());
	}

	/**
	 * Export avatar galleries
	 *
	 * Returns list of folder=>fullpath to be copied, where fullpath points
	 * to the directory in the filesystem.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportAvatarGalleries($start = 0, $limit = 0)
	{
		$galleries = array_slice($this->getAvatarGalleries(), $start, $limit);

		return $galleries;
	}

	/**
	 * Internal function to fetch all avatar galleries
	 *
	 * @return array (folder=>full path, ...)
	 */
	protected function &getAvatarGalleries()
	{
		$config = $this->getConfig();
		static $galleries = false;

		if ($galleries === false)
		{
			$galleries = array();

			if (isset($config['avatar_gallery_path']))
			{
				$path    = $this->basepath . '/' . ($config['avatar_gallery_path']->value ?? '');
				$folders = $this->folders($path);

				foreach ($folders as $folder)
				{
					$galleries[$folder] = "{$path}/{$folder}";
				}
			}
		}

		return $galleries;
	}

	/**
	 * Count global configurations to be exported
	 *
	 * @return int
	 */
	public function countConfig()
	{
		return 1;
	}

	/**
	 * Export global configuration
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array (1=>(array(option=>value, ...)))
	 */
	public function &exportConfig($start = 0, $limit = 0)
	{
		$config = array();

		if ($start)
		{
			return $config;
		}

		$result = $this->getConfig();

		// Time delta in seconds from UTC (=Factory::getDate()->toUnix())
		$config['timedelta'] = Factory::getDate()->toUnix() - time();

		$config['id']            = 1; // ($result['config_id']->value ?? null);
		$config['board_title']   = ($result['sitename']->value ?? null);
		$config['email']         = ($result['board_email']->value ?? null);
		$config['board_offline'] = ($result['board_disable']->value ?? null);
		// $config['offline_message'] = null;
		// $config['enablerss'] = null;
		// $config['enablepdf'] = null;
		$config['threads_per_page']  = ($result['topics_per_page']->value ?? null);
		$config['messages_per_page'] = ($result['posts_per_page']->value ?? null);
		// $config['messages_per_page_search'] = null;
		// $config['showhistory'] = null;
		// $config['historylimit'] = null;
		// $config['shownew'] = null;
		// $config['jmambot'] = null;
		$config['disemoticons'] = ($result['allow_smilies']->value ?? null) ^ 1;
		// $config['template'] = null;
		// $config['showannouncement'] = null;
		// $config['avataroncat'] = null;
		// $config['catimagepath'] = null;
		// $config['showchildcaticon'] = null;
		// $config['annmodid'] = null;
		// $config['rtewidth'] = null;
		// $config['rteheight'] = null;
		// $config['enableforumjump'] = null;
		// $config['reportmsg'] = null;
		// $config['username'] = null;
		// $config['askemail'] = null;
		// $config['showemail'] = null;
		// $config['showuserstats'] = null;
		// $config['showkarma'] = null;
		// $config['useredit'] = null;
		// $config['useredittime'] = null;
		// $config['useredittimegrace'] = null;
		// $config['editmarkup'] = null;
		$config['allowsubscriptions'] = ($result['allow_topic_notify']->value ?? null);
		// $config['subscriptionschecked'] = null;
		// $config['allowfavorites'] = null;
		// $config['maxsubject'] = null;
		$config['maxsig'] = ($result['allow_sig']->value ?? null) ? ($result['max_sig_chars']->value ?? null) : 0;
		// $config['regonly'] = null;
		$config['changename'] = ($result['allow_namechange']->value ?? null);
		// $config['pubwrite'] = null;
		$config['floodprotection'] = ($result['flood_interval']->value ?? null);
		// $config['mailmod'] = null;
		// $config['mailadmin'] = null;
		// $config['captcha'] = null;
		// $config['mailfull'] = null;
		$config['allowavatar']        = ($result['allow_avatar_upload']->value ?? null) || ($result['allow_avatar_local']->value ?? null);
		$config['allowavatarupload']  = ($result['allow_avatar_upload']->value ?? null);
		$config['allowavatargallery'] = ($result['allow_avatar_local']->value ?? null);
		// $config['avatarquality'] = null;
		$config['avatarsize'] = (int) (($result['avatar_filesize']->value ?? null) / 1000);
		// $config['allowimageupload'] = null;
		// $config['allowimageregupload'] = null;
		$config['imageheight'] = ($result['img_max_height']->value ?? null);
		$config['imagewidth']  = ($result['img_max_width']->value ?? null);
		// $config['imagesize'] = null;
		// $config['allowfileupload'] = null;
		// $config['allowfileregupload'] = null;
		// $config['filetypes'] = null;
		$config['filesize'] = (int) (($result['max_filesize']->value ?? null) / 1000);
		// $config['showranking'] = null;
		// $config['rankimages'] = null;
		// $config['avatar_src'] = null;
		// $config['pm_component'] = null;
		// $config['discussbot'] = null;
		// $config['userlist_rows'] = null;
		// $config['userlist_online'] = null;
		// $config['userlist_avatar'] = null;
		// $config['userlist_name'] = null;
		// $config['userlist_username'] = null;
		// $config['userlist_posts'] = null;
		// $config['userlist_karma'] = null;
		// $config['userlist_email'] = null;
		// $config['userlist_usertype'] = null;
		// $config['userlist_joindate'] = null;
		// $config['userlist_lastvisitdate'] = null;
		// $config['userlist_userhits'] = null;
		// $config['latestcategory'] = null;
		// $config['showstats'] = null;
		// $config['showwhoisonline'] = null;
		// $config['showgenstats'] = null;
		// $config['showpopuserstats'] = null;
		// $config['popusercount'] = null;
		// $config['showpopsubjectstats'] = null;
		// $config['popsubjectcount'] = null;
		// $config['usernamechange'] = null;
		// $config['rules_infb'] = null;
		// $config['rules_cid'] = null;
		// $config['help_infb'] = null;
		// $config['help_cid'] = null;
		// $config['showspoilertag'] = null;
		// $config['showvideotag'] = null;
		// $config['showebaytag'] = null;
		// $config['trimlongurls'] = null;
		// $config['trimlongurlsfront'] = null;
		// $config['trimlongurlsback'] = null;
		// $config['autoembedyoutube'] = null;
		// $config['autoembedebay'] = null;
		// $config['ebaylanguagecode'] = null;
		$config['fbsessiontimeout'] = ($result['session_length']->value ?? null);
		// $config['highlightcode'] = null;
		// $config['rss_type'] = null;
		// $config['rss_timelimit'] = null;
		// $config['rss_limit'] = null;
		// $config['rss_included_categories'] = null;
		// $config['rss_excluded_categories'] = null;
		// $config['rss_specification'] = null;
		// $config['rss_allow_html'] = null;
		// $config['rss_author_format'] = null;
		// $config['rss_author_in_title'] = null;
		// $config['rss_word_count'] = null;
		// $config['rss_old_titles'] = null;
		// $config['rss_cache'] = null;
		$config['fbdefaultpage'] = 'categories';
		// $config['default_sort'] = null;
		// $config['alphauserpointsnumchars'] = null;
		// $config['sef'] = null;
		// $config['sefcats'] = null;
		// $config['sefutf8'] = null;
		// $config['showimgforguest'] = null;
		// $config['showfileforguest'] = null;
		// $config['pollnboptions'] = null;
		// $config['pollallowvoteone'] = null;
		// $config['pollenabled'] = null;
		// $config['poppollscount'] = null;
		// $config['showpoppollstats'] = null;
		// $config['polltimebtvotes'] = null;
		// $config['pollnbvotesbyuser'] = null;
		// $config['pollresultsuserslist'] = null;
		// $config['maxpersotext'] = null;
		// $config['ordering_system'] = null;
		// $config['post_dateformat'] = null;
		// $config['post_dateformat_hover'] = null;
		// $config['hide_ip'] = null;
		// $config['js_actstr_integration'] = null;
		// $config['imagetypes'] = null;
		// $config['checkmimetypes'] = null;
		// $config['imagemimetypes'] = null;
		// $config['imagequality'] = null;
		$config['thumbwidth']  = $result['img_max_thumb_width']->value ?? 32;
		$config['thumbheight'] = $result['img_max_thumb_height']->value ?? $config['thumbwidth'];
		// $config['hideuserprofileinfo'] = null;
		// $config['integration_access'] = null;
		// $config['integration_login'] = null;
		// $config['integration_avatar'] = null;
		// $config['integration_profile'] = null;
		// $config['integration_private'] = null;
		// $config['integration_activity'] = null;
		// $config['boxghostmessage'] = null;
		// $config['userdeletetmessage'] = null;
		// $config['latestcategory_in'] = null;
		// $config['topicicons'] = null;
		// $config['onlineusers'] = null;
		// $config['debug'] = null;
		// $config['catsautosubscribed'] = null;
		// $config['showbannedreason'] = null;
		// $config['version_check'] = null;
		// $config['showthankyou'] = null;
		// $config['showpopthankyoustats'] = null;
		// $config['popthankscount'] = null;
		// $config['mod_see_deleted'] = null;
		// $config['bbcode_img_secure'] = null;
		// $config['listcat_show_moderators'] = null;
		// $config['lightbox'] = null;
		// $config['activity_limit'] = null;
		// $config['show_list_time'] = null;
		// $config['show_session_type'] = null;
		// $config['show_session_starttime'] = null;
		// $config['userlist_allowed'] = null;
		// $config['userlist_count_users'] = null;
		// $config['enable_threaded_layouts'] = null;
		// $config['category_subscriptions'] = null;
		// $config['topic_subscriptions'] = null;
		// $config['pubprofile'] = null;
		// $config['thankyou_max'] = null;
		$result = array('1' => $config);

		return $result;
	}
}
