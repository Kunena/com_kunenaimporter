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

use Joomla\CMS\Factory;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;

/**
 * FluxBB / PunBB Exporter Class
 *
 * Exports the users, groups, categories, forums, topics, posts, subscriptions, moderators, ranks and bans of FluxBB 1.4 and 1.5
 * and of PunBB 1.4, the two forks of PunBB 1.2 which share most of their schema. The differences are found by the tables and
 * the columns: PunBB has the salt of the passwords, the avatar type and the social networks in its users, and its topic
 * subscriptions in the table subscriptions (FluxBB: topic_subscriptions); FluxBB 1.5 has no ranks.
 *
 * @todo Forum permissions (forum_perms) are not exported
 * @todo Polls and attachments are extensions or mods of these forums: not exported
 * @todo Bans of an email address or of a part of an IP address (192.168.) are not exported: Kunena bans users and full IPs
 * @todo The read marks of these forums are kept in a cookie: none to export
 */
class FluxbbExporter extends Exporter
{
	/**
	 * Extension name
	 *
	 * @var string
	 */
	public $extname = 'fluxbb';

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = 'FluxBB / PunBB';

	/**
	 * External application
	 *
	 * @var bool
	 */
	public $external = true;

	/**
	 * Minimum required version: FluxBB 1.4.0 and PunBB 1.4.0 (the schema of the 1.4 forks of PunBB 1.2).
	 *
	 * @var string or null
	 */
	protected $versionmin = '1.4.0';

	/**
	 * Maximum accepted version: every FluxBB 1.5 and PunBB 1.4; FluxBB 2.0 (never released) was not tested.
	 *
	 * @var string or null
	 */
	protected $versionmax = '1.5.999';

	/** The database settings of config.php. */
	protected $dbconfig = null;

	/**
	 * The columns of the tables of the forum which were read, by table.
	 *
	 * @var array
	 */
	protected $columns = array();

	/** The moderators: [userid][categoryid] = 1. */
	protected $moderators = null;

	/** The bans which are in force, as rows of Kunena. */
	protected $bans = null;

	/** The id of the first category of the forum in Kunena, less one. */
	protected ?int $categoryOffset = null;

	/**
	 * Detect if component and config.php exist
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

		// FluxBB and PunBB: include/ (phpBB has includes/) with the parser and the database layer.
		if (!is_file("{$path}/config.php") || !is_file("{$path}/include/parser.php") || !is_file("{$path}/include/dblayer/common_db.php")
			|| !is_file("{$path}/viewtopic.php"))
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
			$type = strtolower((string) ($config['db_type'] ?? 'mysqli'));

			// FluxBB and PunBB also run on PostgreSQL and SQLite: the export reads MySQL only.
			if (!\in_array($type, array('mysql', 'mysqli', 'mysql_innodb', 'mysqli_innodb'), true))
			{
				throw new \RuntimeException(Text::sprintf('COM_KUNENAIMPORTER_FLUXBB_ERROR_DBTYPE', $type));
			}

			$host = (string) ($config['db_host'] ?? 'localhost');
			$port = null;

			// The database layer of the forum reads a port after the host: localhost:3307.
			if (preg_match('#^([^:]+):(\d+)$#', $host, $matches))
			{
				$host = $matches[1];
				$port = (int) $matches[2];
			}

			$app                = Factory::getApplication();
			$option['driver']   = $app->get('dbtype');
			$option['host']     = $host;
			$option['port']     = $port;
			$option['user']     = (string) ($config['db_username'] ?? '');
			$option['password'] = (string) ($config['db_password'] ?? '');
			$option['database'] = (string) ($config['db_name'] ?? '');
			$option['prefix']   = (string) ($config['db_prefix'] ?? '');
			$database           = $this->connect($option);
		}

		return $database;
	}

	/**
	 * Get database settings: the variables of config.php ($db_type, $db_host, $db_name, $db_username, $db_password, $db_prefix,
	 * and $base_url of PunBB).
	 */
	protected function &getDBConfig()
	{
		if (!$this->dbconfig)
		{
			$this->dbconfig = $this->readPhpConfig("{$this->basepath}/config.php");
		}

		return $this->dbconfig;
	}

	public function &getConfig()
	{
		if (empty($this->config))
		{
			$query = "SELECT conf_name, conf_value AS value FROM #__config";
			$this->ext_database->setQuery($query);
			$this->config = $this->ext_database->loadObjectList('conf_name');
		}

		return $this->config;
	}

	/**
	 * A setting of the forum.
	 */
	protected function setting(string $name, $default = null)
	{
		$config = $this->getConfig();

		return isset($config[$name]) ? $config[$name]->value : $default;
	}

	/**
	 * Get component version: the version which the installer and every update of the database write (o_cur_version).
	 */
	public function getVersion()
	{
		$version = (string) $this->setting('o_cur_version', '');

		return $version !== '' ? $version : false;
	}

	/**
	 * Whether a column is in a table of the forum.
	 */
	protected function hasColumn(string $table, string $column): bool
	{
		return isset($this->getColumns($table)[$column]);
	}

	/**
	 * Whether a table is in the database of the forum.
	 */
	protected function hasTable(string $table): bool
	{
		return $this->getColumns($table) !== array();
	}

	/**
	 * The columns of a table of the forum, with their type (none when the table is not there).
	 *
	 * @return array<string, string>
	 */
	protected function getColumns(string $table): array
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

		return $this->columns[$table];
	}

	/**
	 * The table of the topic subscriptions: subscriptions in PunBB, topic_subscriptions in FluxBB.
	 */
	protected function getTopicSubscriptionsTable(): string
	{
		return $this->hasTable('#__topic_subscriptions') ? '#__topic_subscriptions' : '#__subscriptions';
	}

	/**
	 * The address of the forum, for its links to topics, posts, forums and users: the setting of FluxBB (o_base_url), or
	 * $base_url of the config.php of PunBB.
	 */
	protected function getBaseUrl(): string
	{
		$config = $this->getDBConfig();
		$url    = (string) ($this->setting('o_base_url') ?: ($config['base_url'] ?? ''));

		return rtrim($url, '/');
	}

	/**
	 * The folder of the avatars (img/avatars): relative to the forum, or absolute.
	 */
	protected function getAvatarPath(): string
	{
		$path = rtrim(trim((string) $this->setting('o_avatars_dir', 'img/avatars')), '/\\');
		$path = $path === '' || str_contains($path, '..') ? 'img/avatars' : $path;

		if (preg_match('#^([a-zA-Z]:)?[/\\\\]#', $path))
		{
			return $path;
		}

		return $this->basepath . '/' . preg_replace('#^\./#', '', $path);
	}

	/**
	 * The addresses of the old forum, for the redirect of its old links: regular expressions matched against the path and
	 * query of a request (as "/forum/viewtopic.php?id=12"), with named groups. topic, message, category and user are ids of
	 * the forum (Kunena keeps them; users go through the user map).
	 *
	 * The addresses of FluxBB and of the Default scheme of PunBB, then the friendly addresses of the URL rewrite of FluxBB and
	 * of the other schemes of PunBB: File based (topic12.html, topic12-subject.html), Folder based (topic/12/,
	 * topic/12/subject/), the pages of a topic or a forum after them (topic/12/subject/page/2/, topic12-subject-p2.html).
	 * The folder addresses end with the slash which the forum writes: Kunena's own addresses (/forum/user/62, /forum/3-name)
	 * do not match them.
	 *
	 * @return  string[]
	 */
	public static function getRedirects(): array
	{
		return array(
			'#/viewtopic\.php\?(?:.*&)?pid=(?<message>\d+)#',
			'#/post(?<message>\d+)\.html?(?:$|[?\#])#i',
			'#/post/(?<message>\d+)/#i',
			'#/viewtopic\.php\?(?:.*&)?id=(?<topic>\d+)#',
			'#/topic(?<topic>\d+)(?:-[^/?\#]*)?\.html?(?:$|[?\#])#i',
			'#/topic/(?<topic>\d+)/#i',
			'#/viewforum\.php\?(?:.*&)?id=(?<category>\d+)#',
			'#/forum(?<category>\d+)(?:-[^/?\#]*)?\.html?(?:$|[?\#])#i',
			'#/forum/(?<category>\d+)/#i',
			'#/profile\.php\?(?:.*&)?id=(?<user>\d+)#',
			'#/user(?<user>\d+)\.html?(?:$|[?\#])#i',
			'#/user/(?<user>\d+)/#i',
		);
	}

	/**
	 * Remove htmlentities, addslashes etc
	 *
	 * FluxBB and PunBB store the text which the user wrote (they escape it on the page): only the descriptions of the forums,
	 * which the administrator writes in HTML, have entities.
	 *
	 * @param string $s String
	 */
	protected function parseText(&$s)
	{
		$s = html_entity_decode((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	/**
	 * Convert the BBCode of FluxBB and PunBB to Kunena BBCode
	 *
	 * Kunena knows [b], [i], [u], [s], [color], [url], [email], [img], [list], [*] and [code] as they are. The text of [code]
	 * is not changed. A quote ([quote=Name], [quote="Name"] or [quote='Name']) has no post id in these forums: the quoted
	 * post is looked for in the topic (see findQuotedPost()).
	 *
	 * @param string $s         String
	 * @param int    $messageId The post of the text (0 for a signature).
	 * @param int    $topicId   The topic of the post.
	 */
	protected function parseBBCode(&$s, int $messageId = 0, int $topicId = 0)
	{
		$s = str_replace(array("\r\n", "\r"), "\n", (string) $s);

		if (!str_contains($s, '['))
		{
			return;
		}

		// The text of [code] is kept aside (FluxBB does not nest [code]).
		$codes = array();
		$text  = preg_replace_callback(
			'#\[code\].*?\[/code\]#is',
			static function (array $m) use (&$codes): string
			{
				$codes[] = $m[0];

				return "\x01" . (\count($codes) - 1) . "\x01";
			},
			$s
		);

		if ($text === null)
		{
			Log::add('Kunena Importer: BBCode conversion failed: ' . preg_last_error_msg(), Log::WARNING, 'kunena-import');

			return;
		}

		$text = $this->convertQuotes($text, $codes, $messageId, $topicId);

		$base    = $this->getBaseUrl();
		$base    = $base === '' ? '' : $base . '/';
		$links   = array(
			'topic' => 'viewtopic.php?id=%d',
			'post'  => 'viewtopic.php?pid=%1$d#p%1$d',
			'forum' => 'viewforum.php?id=%d',
			'user'  => 'profile.php?id=%d',
		);

		// [topic=12]text[/topic] and [topic]12[/topic] (also post, forum and user) of FluxBB 1.4: links to the old forum, which
		// the redirect of its old links leads to Kunena.
		$text = preg_replace_callback(
			'#\[(topic|post|forum|user)=([1-9]\d*)\](.*?)\[/\1\]#is',
			static fn (array $m): string => '[url=' . $base . sprintf($links[strtolower($m[1])], (int) $m[2]) . "]{$m[3]}[/url]",
			$text
		);
		$text = preg_replace_callback(
			'#\[(topic|post|forum|user)\]([1-9]\d*)\[/\1\]#i',
			static fn (array $m): string => '[url]' . $base . sprintf($links[strtolower($m[1])], (int) $m[2]) . '[/url]',
			$text
		);

		$text = preg_replace(
			array(
				'#\[(/?)colou?r(=[^\]]*)?\]#i',
				'#\[(/?)del\]#i',
				'#\[(/?)ins\]#i',
				'#\[(/?)em\]#i',
				'#\[h\]#i',
				'#\[/h\]#i',
				'#\[list=\*\]#i',
			),
			array(
				'[$1color$2]',
				'[$1s]',
				'[$1u]',
				'[$1i]',
				'[size=5]',
				'[/size]',
				'[list]',
			),
			$text
		);

		// [img=An image]url[/img]: the alt text.
		$text = preg_replace_callback(
			'#\[img=([^\[\]]*?)\]#i',
			static fn (array $m): string => trim($m[1]) === '' ? '[img]' : '[img alt="' . str_replace('"', "'", trim($m[1])) . '"]',
			$text
		);

		$s = preg_replace_callback('#\x01(\d+)\x01#', static fn (array $m): string => $codes[(int) $m[1]] ?? '', $text);
	}

	/**
	 * The quotes of FluxBB and PunBB in the form of Kunena: [quote="Name post=123"].
	 *
	 * @param string $text      The text, with its [code] kept aside.
	 * @param array  $codes     The [code] which were kept aside.
	 * @param int    $messageId The post of the text.
	 * @param int    $topicId   The topic of the post.
	 */
	protected function convertQuotes(string $text, array $codes, int $messageId, int $topicId): string
	{
		if (!preg_match_all('#\[quote(?:=(&quot;|&\#039;|"|\'|)([^\r\n]*?)\1)?\]|\[/quote\]#i', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE))
		{
			return $text;
		}

		$stack        = array();
		$replacements = array();

		foreach ($matches as $match)
		{
			[$tag, $offset] = $match[0];

			if (strcasecmp($tag, '[/quote]') !== 0)
			{
				$name    = isset($match[2]) ? html_entity_decode($match[2][0], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
				$stack[] = array($offset, \strlen($tag), $name);

				continue;
			}

			$open = array_pop($stack);

			if ($open === null)
			{
				continue;
			}

			[$start, $length, $name] = $open;

			if ($name === null)
			{
				continue;
			}

			$inner = substr($text, $start + $length, $offset - $start - $length);
			$inner = preg_replace_callback('#\x01(\d+)\x01#', static fn (array $m): string => $codes[(int) $m[1]] ?? '', $inner);
			$post  = $this->findQuotedPost($name, $inner, $messageId, $topicId);

			$replacements[$start] = array($length, self::quoteTag($name, $post));
		}

		// The quotes which were not closed.
		foreach ($stack as [$start, $length, $name])
		{
			if ($name !== null)
			{
				$replacements[$start] = array($length, self::quoteTag($name, 0));
			}
		}

		krsort($replacements);

		foreach ($replacements as $start => [$length, $tag])
		{
			$text = substr_replace($text, $tag, $start, $length);
		}

		return $text;
	}

	/**
	 * The quote of Kunena: [quote="Name post=123"], or [quote="Name"] without the post.
	 */
	public static function quoteTag(string $name, int $post): string
	{
		// A " would end the name of Kunena.
		$name = trim(str_replace('"', "'", $name));

		if ($name === '')
		{
			return '[quote]';
		}

		return '[quote="' . $name . ($post ? " post={$post}" : '') . '"]';
	}

	/**
	 * The post which a quote quotes. FluxBB and PunBB quote a post of the same topic, as [quote=Name]text[/quote], without
	 * its id: the post is an earlier post of the topic by that name whose text has the quoted text (the forum removed the
	 * [img] tags of it). None when no post has it: the user changed the text.
	 */
	protected function findQuotedPost(string $name, string $inner, int $messageId, int $topicId): int
	{
		if (!$messageId || !$topicId)
		{
			return 0;
		}

		$needle = mb_substr(self::plainText($inner), 0, 40);

		if ($needle === '')
		{
			return 0;
		}

		try
		{
			$db    = $this->ext_database;
			$query = "SELECT id, message FROM #__posts WHERE topic_id={$topicId} AND poster={$db->quote($name)} AND id<{$messageId}"
				. " ORDER BY id DESC LIMIT 20";
			$db->setQuery($query);
			$posts = $db->loadObjectList();
		}
		catch (\RuntimeException $e)
		{
			return 0;
		}

		foreach ($posts as $post)
		{
			$message = preg_replace('#\[img(?:=[^\[]*?)?\]((?:ht|f)tps?://)([^\s<"]*?)\[/img\]#i', '$1$2', (string) $post->message);

			if (str_contains(self::plainText($message), $needle))
			{
				return (int) $post->id;
			}
		}

		return 0;
	}

	/**
	 * The words of a text without its BBCode, for the comparison of a quote with a post.
	 */
	protected static function plainText(string $s): string
	{
		$s = preg_replace('#\[/?[a-z*]+(?:=[^\]]*)?\]#i', ' ', $s);

		return trim(preg_replace('#\s+#u', ' ', mb_strtolower((string) $s, 'UTF-8')));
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
		$query = "SELECT id FROM #__users WHERE id>1 AND username={$this->ext_database->quote($joomlauser->username)}";
		$this->ext_database->setQuery($query);

		return (int) $this->ext_database->loadResult();
	}

	/**
	 * Count total number of user groups to be exported: the groups which the administrator made (the groups 1 to 4 of both
	 * forums, administrators, moderators, guests and members, are the groups of Joomla).
	 */
	public function countUserGroups()
	{
		$query = "SELECT COUNT(*) FROM #__groups WHERE g_id>4";

		return $this->getCount($query);
	}

	/**
	 * Export user groups
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id
	 *
	 * @return array
	 */
	public function &exportUserGroups($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = max(4, (int) $lastkey);
		$query   = "SELECT
				g_id AS id,
				2 AS parent_id,
				null AS lft,
				null AS rgt,
				g_title AS title
			FROM #__groups
			WHERE g_id>{$lastkey}
			ORDER BY g_id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		return $result;
	}

	/**
	 * Count total number of users to be exported: every user but the guest (id 1).
	 */
	public function countUsers()
	{
		$query = "SELECT COUNT(*) FROM #__users WHERE id>1";

		return $this->getCount($query);
	}

	/**
	 * Export users
	 *
	 * The password is written as fluxbb::<salt>:<hash>, the salt empty without one: FluxBB 1.4 and 1.5 hash sha1(password)
	 * (a password of FluxBB 1.2 is still md5(password) until the user logs in), PunBB 1.4 and a FluxBB upgraded from
	 * 1.3-legacy sha1(salt . sha1(password)). The salt of PunBB can have any printable character, the hash is hex: the last
	 * colon ends the salt. A user of the group 0 did not verify the email address yet.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id
	 *
	 * @return array
	 */
	public function &exportUsers($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = max(1, (int) $lastkey);
		$salt    = $this->hasColumn('#__users', 'salt') ? 'u.salt' : "''";
		$query   = "SELECT
			u.id AS extid,
			u.username AS extusername,
			IF(u.realname IS NOT NULL AND u.realname!='', u.realname, u.username) AS name,
			u.username AS username,
			u.email AS email,
			u.password AS password,
			{$salt} AS salt,
			IF(u.group_id=1, 'Administrator', 'Registered') AS usertype,
			IF(u.group_id=0, 1, 0) AS block,
			FROM_UNIXTIME(u.registered) AS registerDate,
			IF(u.last_visit>0, FROM_UNIXTIME(u.last_visit), '0000-00-00 00:00:00') AS lastvisitDate,
			NULL AS params
		FROM #__users AS u
		WHERE u.id>{$lastkey}
		ORDER BY u.id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'extid');

		foreach ($result as &$row)
		{
			$row->password = (string) $row->password !== '' ? 'fluxbb::' . (string) $row->salt . ':' . $row->password : '';

			unset($row->salt);
		}

		return $result;
	}

	/**
	 * The moderators: the users of the moderators of each forum (forums.moderators, a serialized array of username => id).
	 *
	 * @return array [userid][categoryid] = 1
	 */
	protected function getModerators()
	{
		if ($this->moderators === null)
		{
			$this->moderators = array();

			$query  = "SELECT id, moderators FROM #__forums WHERE moderators IS NOT NULL AND moderators!='' ORDER BY id";
			$forums = $this->getExportData($query);
			$users  = array();

			foreach ($forums as $forum)
			{
				$list = @unserialize((string) $forum->moderators, array('allowed_classes' => false));

				foreach (\is_array($list) ? $list : array() as $userid)
				{
					if ((int) $userid > 1)
					{
						$users[(int) $userid][(int) $forum->id] = 1;
					}
				}
			}

			// Only the users who are still there.
			if ($users)
			{
				$query = "SELECT id FROM #__users WHERE id IN (" . implode(',', array_keys($users)) . ")";
				$this->ext_database->setQuery($query);

				foreach ($this->ext_database->loadColumn() as $userid)
				{
					$this->moderators[(int) $userid] = $users[(int) $userid];
				}

				ksort($this->moderators);
			}
		}

		return $this->moderators;
	}

	/**
	 * Count total number of user profiles to be exported
	 */
	public function countUserProfile()
	{
		$query = "SELECT COUNT(*) FROM #__users WHERE id>1";

		return $this->getCount($query);
	}

	/**
	 * Export user profiles
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id
	 *
	 * @return array
	 */
	public function &exportUserProfile($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = max(1, (int) $lastkey);

		// PunBB has the social networks and the type of the avatar in its users.
		$column = fn (string $name): string => $this->hasColumn('#__users', $name) ? "u.{$name}" : 'NULL';
		$query  = "SELECT
			u.id AS userid,
			'flat' AS view,
			u.signature AS signature,
			0 AS moderator,
			NULL AS banned,
			0 AS ordering,
			u.num_posts AS posts,
			{$column('avatar')} AS avatar,
			0 AS karma,
			0 AS karma_time,
			0 AS uhits,
			0 AS gender,
			NULL AS birthdate,
			u.location AS location,
			u.title AS personalText,
			u.url AS websiteurl,
			NULL AS websitename,
			{$column('skype')} AS SKYPE,
			{$column('twitter')} AS TWITTER,
			{$column('facebook')} AS FACEBOOK,
			{$column('linkedin')} AS LINKEDIN,
			u.icq AS ICQ,
			u.aim AS AIM,
			u.yahoo AS YIM,
			u.msn AS MSN,
			u.jabber AS GTALK,
			0 AS `rank`,
			IF(u.email_setting=0, 0, 1) AS hideEmail,
			1 AS showOnline
		FROM #__users AS u
		WHERE u.id>{$lastkey}
		ORDER BY u.id ASC";
		$result     = $this->getExportData($query, 0, $limit, 'userid');
		$moderators = $this->getModerators();

		foreach ($result as &$row)
		{
			if (!empty($moderators[$row->userid]))
			{
				$row->moderator = 1;
			}

			$this->convertAvatar($row);
			$this->parseBBCode($row->signature);
		}

		return $result;
	}

	/**
	 * The avatar of a profile, a file of the folder of the avatars named after the user: <id>.gif, .jpg or .png. PunBB knows
	 * its type (users.avatar: 1 gif, 2 jpg, 3 png, 0 none), FluxBB looks for the file.
	 */
	protected function convertAvatar(object $row): void
	{
		$types = array(1 => 'gif', 2 => 'jpg', 3 => 'png');
		$path  = $this->getAvatarPath();

		if ($row->avatar !== null)
		{
			$extensions = isset($types[(int) $row->avatar]) ? array($types[(int) $row->avatar]) : array();
		}
		else
		{
			$extensions = array('jpg', 'gif', 'png');
		}

		$row->avatar = '';

		foreach ($extensions as $ext)
		{
			$file = "{$path}/{$row->userid}.{$ext}";

			if (is_file($file))
			{
				$row->copypath = $file;
				$row->avatar   = "users/fluxbb_{$row->userid}.{$ext}";
				break;
			}
		}
	}

	/**
	 * Count total number of sessions to be exported
	 */
	public function countSessions()
	{
		$query = "SELECT COUNT(*) FROM #__users WHERE id>1 AND last_visit>0";

		return $this->getCount($query);
	}

	/**
	 * Export user session information
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportSessions($start = 0, $limit = 0)
	{
		$query  = "SELECT
			id AS userid,
			NULL AS allowed,
			last_visit AS lasttime,
			'' AS readtopics,
			last_visit AS currvisit
		FROM #__users
		WHERE id>1 AND last_visit>0
		ORDER BY id";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * The id of the first category of the forum in Kunena: the forums keep their id, the categories of the forum (a separate
	 * table) come after the last forum.
	 */
	protected function getCategoryOffset(): int
	{
		if ($this->categoryOffset === null)
		{
			$this->ext_database->setQuery("SELECT MAX(id) FROM #__forums");
			$this->categoryOffset = (int) $this->ext_database->loadResult();
		}

		return $this->categoryOffset;
	}

	/**
	 * Count total number of categories to be exported: the categories and the forums.
	 */
	public function countCategories()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__forums") + $this->getCount("SELECT COUNT(*) FROM #__categories");
	}

	/**
	 * Export categories: the forums keep their id, under their category (a section of Kunena), whose id is after the last
	 * forum.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id
	 *
	 * @return array
	 */
	public function &exportCategories($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$offset  = $this->getCategoryOffset();
		$query   = "SELECT * FROM (
			SELECT
				f.id AS id,
				f.cat_id+{$offset} AS parent_id,
				f.forum_name AS name,
				f.forum_name AS alias,
				0 AS icon_id,
				0 AS locked,
				'joomla.level' AS accesstype,
				1 AS access,
				0 AS pub_access,
				1 AS pub_recurse,
				0 AS admin_access,
				1 AS admin_recurse,
				f.disp_position AS ordering,
				1 AS published,
				null AS channels,
				0 AS checked_out,
				'0000-00-00 00:00:00' AS checked_out_time,
				0 AS review,
				0 AS allow_anonymous,
				0 AS post_anonymous,
				0 AS hits,
				f.forum_desc AS description,
				'' AS headerdesc,
				'' AS class_sfx,
				0 AS allow_polls,
				'' AS topic_ordering,
				IFNULL((SELECT p.topic_id FROM #__posts AS p WHERE p.id=f.last_post_id), 0) AS last_topic_id,
				IFNULL(f.last_post_id, 0) AS last_post_id,
				IFNULL(f.last_post, 0) AS last_post_time,
				f.redirect_url AS redirect_url,
				'' AS params
			FROM #__forums AS f
			UNION ALL
			SELECT
				c.id+{$offset} AS id,
				0 AS parent_id,
				c.cat_name AS name,
				c.cat_name AS alias,
				0 AS icon_id,
				0 AS locked,
				'joomla.level' AS accesstype,
				1 AS access,
				0 AS pub_access,
				1 AS pub_recurse,
				0 AS admin_access,
				1 AS admin_recurse,
				c.disp_position AS ordering,
				1 AS published,
				null AS channels,
				0 AS checked_out,
				'0000-00-00 00:00:00' AS checked_out_time,
				0 AS review,
				0 AS allow_anonymous,
				0 AS post_anonymous,
				0 AS hits,
				'' AS description,
				'' AS headerdesc,
				'' AS class_sfx,
				0 AS allow_polls,
				'' AS topic_ordering,
				0 AS last_topic_id,
				0 AS last_post_id,
				0 AS last_post_time,
				NULL AS redirect_url,
				'' AS params
			FROM #__categories AS c
		) AS c
		WHERE c.id>{$lastkey}
		ORDER BY c.id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$row->alias = OutputFilter::stringURLSafe((string) $row->name);

			// The administrator writes the descriptions of the forums in HTML.
			$text = (string) $row->description;

			if (str_contains($text, '<'))
			{
				$this->parseHTML($text);
			}
			else
			{
				$this->parseText($text);
			}

			$row->description = $text;

			// A forum which leads to a page (a redirect forum) is a category with the link.
			if ((string) $row->redirect_url !== '')
			{
				$row->description = trim($row->description . "\n[url]{$row->redirect_url}[/url]");
			}

			unset($row->redirect_url);
		}

		return $result;
	}

	/**
	 * Count total number of moderator columns to be exported
	 */
	public function countUserCategories_Role()
	{
		$result = 0;

		foreach ($this->getModerators() as $items)
		{
			$result += \count($items);
		}

		return $result;
	}

	/**
	 * Export moderator columns
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserCategories_Role($start = 0, $limit = 0)
	{
		$result = array();

		foreach ($this->getModerators() as $userid => $items)
		{
			foreach ($items as $catid => $value)
			{
				$mod              = new \stdClass();
				$mod->user_id     = $userid;
				$mod->category_id = $catid;
				$mod->role        = 1;
				$result[]         = $mod;
			}
		}

		$result = \array_slice($result, $start, $limit ?: null);

		return $result;
	}

	/**
	 * Count total number of category subscription columns to be exported
	 */
	public function countUserCategories_Subscribed()
	{
		if (!$this->hasTable('#__forum_subscriptions'))
		{
			return false;
		}

		$query = "SELECT COUNT(*) FROM #__forum_subscriptions WHERE user_id>1";

		return $this->getCount($query);
	}

	/**
	 * Export category subscriptions
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserCategories_Subscribed($start = 0, $limit = 0)
	{
		$query  = "SELECT
			user_id AS user_id,
			forum_id AS category_id,
			1 AS subscribed
		FROM #__forum_subscriptions
		WHERE user_id>1
		ORDER BY user_id, forum_id";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total number of topics to be exported
	 */
	public function countTopics()
	{
		$query = "SELECT COUNT(*) FROM #__topics";

		return $this->getCount($query);
	}

	/**
	 * Export topics
	 *
	 * A topic which was moved and left a redirect in its old forum: the redirect is a topic of its own (moved_to), without
	 * posts. The guest (user 1) is user 0 of Kunena, with the name of the post.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id
	 *
	 * @return array
	 */
	public function &exportTopics($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$query   = "SELECT
			t.id AS id,
			t.forum_id AS category_id,
			t.subject AS subject,
			0 AS icon_id,
			IF(t.closed=1, 1, 0) AS locked,
			0 AS hold,
			IF(t.sticky=1, 1, 0) AS ordering,
			IF(t.moved_to IS NULL OR t.moved_to=0, t.num_replies+1, 0) AS posts,
			t.num_views AS hits,
			0 AS attachments,
			0 AS poll_id,
			IFNULL(t.moved_to, 0) AS moved_id,
			t.first_post_id AS first_post_id,
			IFNULL(f.posted, t.posted) AS first_post_time,
			IF(f.poster_id>1, f.poster_id, 0) AS first_post_userid,
			f.message AS first_post_message,
			IF(IFNULL(f.poster_id, 1)>1, '', IFNULL(f.poster, t.poster)) AS first_post_guest_name,
			t.last_post_id AS last_post_id,
			IFNULL(l.posted, t.last_post) AS last_post_time,
			IF(l.poster_id>1, l.poster_id, 0) AS last_post_userid,
			l.message AS last_post_message,
			IF(IFNULL(l.poster_id, 1)>1, '', IFNULL(l.poster, t.last_poster)) AS last_post_guest_name,
			'' AS params
		FROM #__topics AS t
		LEFT JOIN #__posts AS f ON f.id=t.first_post_id
		LEFT JOIN #__posts AS l ON l.id=t.last_post_id
		WHERE t.id>{$lastkey}
		ORDER BY t.id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$row->moved_id = (int) $row->moved_id;

			$this->parseBBCode($row->first_post_message, (int) $row->first_post_id, (int) $row->id);
			$this->parseBBCode($row->last_post_message, (int) $row->last_post_id, (int) $row->id);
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
	 * The posts have no subject: each one has the subject of its topic. The editor of a post is a name: the user of that name.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id
	 *
	 * @return array
	 */
	public function &exportMessages($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$query   = "SELECT
			p.id AS id,
			IF(p.id=t.first_post_id, 0, t.first_post_id) AS parent,
			p.topic_id AS thread,
			t.forum_id AS catid,
			p.poster AS name,
			IF(p.poster_id>1, p.poster_id, 0) AS userid,
			IF(p.poster_id>1, IFNULL(u.email, ''), IFNULL(p.poster_email, '')) AS email,
			t.subject AS subject,
			p.posted AS time,
			IFNULL(p.poster_ip, '') AS ip,
			0 AS topic_emoticon,
			IF(p.id=t.first_post_id AND t.closed=1, 1, 0) AS locked,
			0 AS hold,
			IF(p.id=t.first_post_id AND t.sticky=1, 1, 0) AS ordering,
			IF(p.id=t.first_post_id, t.num_views, 0) AS hits,
			0 AS moved,
			IF(p.edited>0, IFNULL(e.id, 0), 0) AS modified_by,
			IFNULL(p.edited, 0) AS modified_time,
			'' AS modified_reason,
			p.message AS message
		FROM #__posts AS p
		LEFT JOIN #__topics AS t ON t.id=p.topic_id
		LEFT JOIN #__users AS u ON u.id=p.poster_id AND p.poster_id>1
		LEFT JOIN #__users AS e ON e.username=p.edited_by AND e.id>1
		WHERE p.id>{$lastkey}
		ORDER BY p.id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$this->parseBBCode($row->message, (int) $row->id, (int) $row->thread);
		}

		return $result;
	}

	/**
	 * Count total number of topic subscriptions to be exported
	 */
	public function countUserTopics_Subscribed()
	{
		$query = "SELECT COUNT(*) FROM {$this->getTopicSubscriptionsTable()} WHERE user_id>1";

		return $this->getCount($query);
	}

	/**
	 * Export topic subscriptions
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserTopics_Subscribed($start = 0, $limit = 0)
	{
		$query  = "SELECT
			user_id AS user_id,
			topic_id AS topic_id,
			1 AS subscribed
		FROM {$this->getTopicSubscriptionsTable()}
		WHERE user_id>1
		ORDER BY user_id, topic_id";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total number of ranks to be exported: FluxBB 1.4 and PunBB have ranks, FluxBB 1.5 not.
	 */
	public function countRanks()
	{
		if (!$this->hasTable('#__ranks'))
		{
			return false;
		}

		return $this->getCount("SELECT COUNT(*) FROM #__ranks");
	}

	/**
	 * Export ranks: the ranks of the number of posts, without an image. They keep their id.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportRanks($start = 0, $limit = 0)
	{
		$query  = "SELECT
			id AS rank_id,
			`rank` AS rank_title,
			min_posts AS rank_min,
			0 AS rank_special,
			'' AS rank_image
		FROM #__ranks
		ORDER BY id ASC";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * The bans which are in force, as bans of Kunena: one for the user of a username, one for each full IP address of the
	 * ban (a ban of FluxBB can list several addresses, or the start of an address, which Kunena cannot ban). A ban of an
	 * email address only is left out.
	 *
	 * @return array<int, object>  By a running key.
	 */
	protected function getBans(): array
	{
		if ($this->bans === null)
		{
			$this->bans = array();

			$query = "SELECT
				b.id,
				b.ip,
				b.message,
				b.expire,
				b.ban_creator,
				u.id AS userid
			FROM #__bans AS b
			LEFT JOIN #__users AS u ON u.username=b.username AND u.id>1
			WHERE b.expire IS NULL OR b.expire=0 OR b.expire>UNIX_TIMESTAMP()
			ORDER BY b.id";
			$bans  = $this->getExportData($query);
			$key   = 0;
			$now   = gmdate('Y-m-d H:i:s');

			foreach ($bans as $ban)
			{
				$base = array(
					'userid'         => null,
					'ip'             => null,
					'blocked'        => 0,
					'expiration'     => (int) $ban->expire > 0 ? gmdate('Y-m-d H:i:s', (int) $ban->expire) : '9999-12-31 23:59:59',
					'created_by'     => (int) $ban->ban_creator,
					'created_time'   => $now,
					'reason_private' => '',
					'reason_public'  => (string) $ban->message,
					'modified_by'    => null,
					'modified_time'  => null,
					'comments'       => '',
					'params'         => '',
				);

				if ($ban->userid)
				{
					$this->bans[++$key] = (object) (array('userid' => (int) $ban->userid) + $base);
				}

				foreach (preg_split('#\s+#', trim((string) $ban->ip)) as $ip)
				{
					if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP))
					{
						$this->bans[++$key] = (object) (array('ip' => $ip) + $base);
					}
				}
			}
		}

		return $this->bans;
	}

	/**
	 * Count total number of bans to be exported
	 */
	public function countUsersBanned()
	{
		return \count($this->getBans());
	}

	/**
	 * Export bans (of a user or of an IP address)
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUsersBanned($start = 0, $limit = 0)
	{
		$result = \array_slice($this->getBans(), $start, $limit ?: null, true);

		return $result;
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

		$value = fn (string $name) => $this->setting($name);
		$bool  = fn (string $name) => $this->setting($name) === null ? null : (int) (bool) $this->setting($name);

		// Time delta in seconds from UTC (=Factory::getDate()->toUnix())
		$config['timedelta'] = Factory::getDate()->toUnix() - time();

		$config['id']                = 1;
		$config['board_title']       = $value('o_board_title');
		$config['email']             = $value('o_webmaster_email') ?: $value('o_admin_email');
		$config['board_offline']     = $bool('o_maintenance');
		$config['offline_message']   = $value('o_maintenance_message');
		$config['threads_per_page']  = $value('o_disp_topics_default');
		$config['messages_per_page'] = $value('o_disp_posts_default');
		$config['maxsig']            = $value('p_sig_length');
		$config['allowavatarupload'] = $bool('o_avatars');
		$config['showwhoisonline']   = $bool('o_users_online');
		$config['enableforumjump']   = $bool('o_quickjump');
		$config['fbdefaultpage']     = 'categories';
		$result                      = array('1' => $config);

		return $result;
	}
}
