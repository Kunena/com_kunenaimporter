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
 * MyBB 1.8 Exporter Class
 *
 * Exports the users, groups, forums, threads, posts, polls, subscriptions, read marks, moderators and attachments of MyBB 1.8.
 *
 * @todo Forum permissions (forumpermissions) and forum passwords are not exported
 * @todo Remote and Gravatar avatars are not exported (Kunena has no URL avatars)
 * @todo Private messages, reputation details, warnings and custom profile fields other than Location and Gender are not exported
 */
class MybbExporter extends Exporter
{
	/**
	 * The addresses of the old forum, for the redirect of its links. MyBB: showthread.php?pid= (a post, also with tid), ?tid=, forumdisplay.php?fid=, member.php?action=profile&uid=, and the SEO forms post-34.html, thread-12-post-34.html, thread-12.html, forum-3.html, user-5.html.
	 *
	 * @return  string[]
	 */
	public static function getRedirects(): array
	{
		return [
			'#/showthread\.php\?(?:.*&)?pid=(?<message>\d+)#',
			'#/thread-\d+-post-(?<message>\d+)\.html#',
			'#/post-(?<message>\d+)\.html#',
			'#/(?:show|print)thread\.php\?(?:.*&)?tid=(?<topic>\d+)#',
			'#/thread-(?<topic>\d+)(?:-[^/]*)?\.html#',
			'#/forumdisplay\.php\?(?:.*&)?fid=(?<category>\d+)#',
			'#/forum-(?<category>\d+)(?:-[^/]*)?\.html#',
			'#/member\.php\?(?=.*\baction=profile\b)(?:.*&)?uid=(?<user>\d+)#',
			'#/user-(?<user>\d+)(?:-[^/]*)?\.html#',
		];
	}

	/**
	 * Extension name
	 *
	 * @var string
	 */
	public $extname = 'mybb';

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = 'MyBB';

	/**
	 * External application
	 *
	 * @var bool
	 */
	public $external = true;

	/**
	 * Minimum required version: the schema of MyBB 1.8 (binary IP addresses).
	 *
	 * @var string or null
	 */
	protected $versionmin = '1.8.0';

	/**
	 * Maximum accepted version: every MyBB 1.8; MyBB 1.9 (1.9.0-alpha and later) was not tested.
	 *
	 * @var string or null
	 */
	protected $versionmax = '1.8.999';

	/** The database settings of inc/config.php ($config['database']). */
	protected $dbconfig = null;

	/**
	 * The columns of the tables of the forum which were read, by table.
	 *
	 * @var array
	 */
	protected $columns = array();

	/** The moderators: [userid][categoryid] = 1, category 0 for the super moderators. */
	protected $moderators = null;

	/**
	 * The separator of the options and the votes of a poll of MyBB.
	 */
	protected const POLL_SEPARATOR = '||~|~||';

	/**
	 * Detect if component and inc/config.php exist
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
		if (!is_file("{$path}/inc/config.php") || !is_file("{$path}/inc/class_core.php") || !is_file("{$path}/global.php"))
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
			$type = strtolower((string) ($config['type'] ?? 'mysqli'));

			// MyBB also runs on PostgreSQL and SQLite: the export reads MySQL only.
			if ($type !== '' && !\in_array($type, array('mysql', 'mysqli', 'mysql_pdo', 'pdo_mysql'), true))
			{
				throw new \RuntimeException(Text::sprintf('COM_KUNENAIMPORTER_MYBB_ERROR_DBTYPE', $type));
			}

			$host = (string) ($config['hostname'] ?? 'localhost');
			$port = null;

			// MyBB writes a port after the host: localhost:3307.
			if (preg_match('#^([^:]+):(\d+)$#', $host, $matches))
			{
				$host = $matches[1];
				$port = (int) $matches[2];
			}

			$app                = Factory::getApplication();
			$option['driver']   = $app->get('dbtype');
			$option['host']     = $host;
			$option['port']     = $port;
			$option['user']     = (string) ($config['username'] ?? '');
			$option['password'] = (string) ($config['password'] ?? '');
			$option['database'] = (string) ($config['database'] ?? '');
			$option['prefix']   = (string) ($config['table_prefix'] ?? 'mybb_');
			$database           = $this->connect($option);
		}

		return $database;
	}

	/**
	 * The database settings of inc/config.php: one server ($config['database']['hostname']...), or the servers of a
	 * replication ($config['database']['write'] / ['read'], each one server or a list of servers), whose first server to write
	 * is used.
	 *
	 * @return array  type, database, table_prefix, hostname, username, password
	 */
	protected function &getDBConfig()
	{
		if (!$this->dbconfig)
		{
			$config   = $this->readArrayConfig("{$this->basepath}/inc/config.php", 'config');
			$database = isset($config['database']) && \is_array($config['database']) ? $config['database'] : array();

			if (!isset($database['hostname']))
			{
				foreach (array('write', 'read', 0) as $type)
				{
					$server = $database[$type] ?? null;

					if (\is_array($server) && isset($server[0]) && \is_array($server[0]))
					{
						$server = $server[0];
					}

					if (\is_array($server) && isset($server['hostname']))
					{
						$database = $server + $database;
						break;
					}
				}
			}

			$this->dbconfig = $database;
		}

		return $this->dbconfig;
	}

	/**
	 * The settings of a PHP file which fills an array ($config['database']['hostname'] = 'localhost';), read without running
	 * it. Only literals are read: a string, a number, true, false or null, under keys which are literals too.
	 *
	 * @param string $file The file.
	 * @param string $name The name of the array, without the $.
	 *
	 * @return array The array.
	 */
	protected function readArrayConfig(string $file, string $name): array
	{
		if (!is_file($file) || !\is_string($code = file_get_contents($file)))
		{
			return array();
		}

		$tokens = array_values(array_filter(
			token_get_all($code),
			static fn ($token) => !\is_array($token) || !\in_array($token[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)
		));
		$result = array();
		$count  = \count($tokens);

		for ($i = 0; $i < $count; $i++)
		{
			$token = $tokens[$i];

			if (!\is_array($token) || $token[0] !== T_VARIABLE || $token[1] !== '$' . $name)
			{
				continue;
			}

			// The keys: ['database']['hostname']
			$keys = array();
			$j    = $i + 1;

			while (($tokens[$j] ?? null) === '[')
			{
				$key = $this->literal($tokens[$j + 1] ?? null);

				if ($key === null || \is_bool($key) || ($tokens[$j + 2] ?? null) !== ']')
				{
					continue 2;
				}

				$keys[] = $key;
				$j += 3;
			}

			if (!$keys || ($tokens[$j] ?? null) !== '=')
			{
				continue;
			}

			// A negative number is two tokens.
			$negative = ($tokens[$j + 1] ?? null) === '-';
			$next     = $negative ? $j + 2 : $j + 1;
			$value    = $this->literal($tokens[$next] ?? null, true);

			if (($tokens[$next + 1] ?? null) !== ';' || ($value === null && !$this->isNull($tokens[$next] ?? null)))
			{
				continue;
			}

			if ($negative)
			{
				if (!\is_int($value) && !\is_float($value))
				{
					continue;
				}

				$value = -$value;
			}

			$target = &$result;

			foreach ($keys as $key)
			{
				if (!isset($target[$key]) || !\is_array($target[$key]))
				{
					$target[$key] = array();
				}

				$target = &$target[$key];
			}

			$target = $value;
			unset($target);
		}

		return $result;
	}

	/**
	 * The value of a literal token: a string or a number, with $constants also true, false and null.
	 *
	 * @return string|int|float|bool|null  Null when the token is not a literal (or is null).
	 */
	protected function literal($token, bool $constants = false)
	{
		if (!\is_array($token))
		{
			return null;
		}

		switch ($token[0])
		{
			case T_CONSTANT_ENCAPSED_STRING:
				$string = substr($token[1], 1, -1);

				return $token[1][0] === "'" ? strtr($string, array("\\'" => "'", '\\\\' => '\\')) : stripcslashes($string);
			case T_LNUMBER:
				return \intval($token[1], 0);
			case T_DNUMBER:
				return (float) $token[1];
			case T_STRING:
				if ($constants)
				{
					$constant = strtolower($token[1]);

					if ($constant === 'true' || $constant === 'false')
					{
						return $constant === 'true';
					}
				}

				return null;
		}

		return null;
	}

	protected function isNull($token): bool
	{
		return \is_array($token) && $token[0] === T_STRING && strtolower($token[1]) === 'null';
	}

	/**
	 * Get component version: the version cache of MyBB (datacache "version", which the installer and every upgrade write),
	 * else the version of inc/class_core.php.
	 */
	public function getVersion()
	{
		try
		{
			$query = "SELECT cache FROM #__datacache WHERE title='version'";
			$this->ext_database->setQuery($query);
			$cache = (string) $this->ext_database->loadResult();
		}
		catch (\RuntimeException $e)
		{
			$cache = '';
		}

		if ($cache !== '' && str_starts_with($cache, 'a:'))
		{
			$cache = @unserialize($cache, array('allowed_classes' => false));

			if (\is_array($cache) && !empty($cache['version']) && \is_string($cache['version']))
			{
				return $cache['version'];
			}
		}

		$core = $this->readPhpConfig("{$this->basepath}/inc/class_core.php");

		return isset($core['version']) && \is_string($core['version']) ? $core['version'] : false;
	}

	/**
	 * Whether a column is in a table of the forum: a plugin can add columns (password_algorithm), and the merge system of
	 * MyBB adds passwordconvert.
	 */
	protected function hasColumn(string $table, string $column): bool
	{
		return isset($this->getColumns($table)[$column]);
	}

	/**
	 * The columns of a table of the forum, with their type.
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
	 * The text of an IP address: MyBB 1.8 stores it binary (VARBINARY(16)), MyBB 1.6 as text.
	 */
	protected function ipColumn(string $table, string $column, string $alias): string
	{
		$type = strtolower((string) ($this->getColumns($table)[$column] ?? ''));

		return str_contains($type, 'binary') || str_contains($type, 'blob') ? "INET6_NTOA({$alias}.{$column})" : "{$alias}.{$column}";
	}

	public function &getConfig()
	{
		if (empty($this->config))
		{
			$query = "SELECT name, value FROM #__settings";
			$this->ext_database->setQuery($query);
			$this->config = $this->ext_database->loadObjectList('name');
		}

		return $this->config;
	}

	/**
	 * A setting of MyBB.
	 */
	protected function setting(string $name, $default = null)
	{
		$config = $this->getConfig();

		return isset($config[$name]) ? $config[$name]->value : $default;
	}

	/**
	 * A folder of a setting of MyBB (./uploads): relative to the forum, or absolute.
	 */
	protected function getPathSetting(string $name, string $default): string
	{
		$path = rtrim(trim((string) $this->setting($name, $default)), '/\\');
		$path = $path === '' ? $default : $path;

		if (preg_match('#^([a-zA-Z]:)?[/\\\\]#', $path))
		{
			return $path;
		}

		return $this->basepath . '/' . preg_replace('#^\./#', '', $path);
	}

	/**
	 * Remove htmlentities, addslashes etc
	 *
	 * MyBB stores the text which the user wrote (it escapes it on the page): only the names and descriptions of the forums,
	 * which the administrator writes in HTML, have entities.
	 *
	 * @param string $s String
	 */
	protected function parseText(&$s)
	{
		$s = html_entity_decode((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	/**
	 * Convert the MyCode of MyBB to Kunena BBCode
	 *
	 * The tags which Kunena knows as they are ([b], [i], [u], [s], [url], [email], [color], [font], [list], [*], [hr], [code],
	 * [attachment=id]) stay. The text of [code] and [php] is not changed.
	 *
	 * @param string $s String
	 */
	protected function parseBBCode(&$s)
	{
		$s     = str_replace(array("\r\n", "\r"), "\n", (string) $s);
		$parts = preg_split('#(\[(code|php)\].*?\[/\2\])#is', $s, -1, PREG_SPLIT_DELIM_CAPTURE);

		if ($parts === false)
		{
			Log::add('Kunena Importer: MyCode conversion failed: ' . preg_last_error_msg(), Log::WARNING, 'kunena-import');

			return;
		}

		$result = '';

		for ($i = 0, $n = \count($parts); $i < $n; $i++)
		{
			if ($i % 3 === 0)
			{
				$result .= $this->convertMyCode($parts[$i]);
			}
			elseif ($i % 3 === 1)
			{
				// [php] is [code] of PHP in Kunena.
				$result .= preg_replace('#^\[php\](.*)\[/php\]$#is', '[code type=php]$1[/code]', $parts[$i]);
			}
		}

		$s = $result;
	}

	/**
	 * The MyCode of a text without code.
	 */
	protected function convertMyCode(string $s): string
	{
		if (!str_contains($s, '['))
		{
			return $s;
		}

		// [quote='Name' pid='123' dateline='1400000000'] is [quote="Name post=123"]: the messages keep their id.
		$s = preg_replace_callback('#\[quote=([^\]]*)\]#iu', static fn (array $m): string => self::convertQuote($m[1]), $s);

		// [align=center]...[/align]: the innermost first, as they can be nested.
		do
		{
			$s = preg_replace_callback(
				'#\[align=(left|center|right|justify)\]((?:(?!\[align=).)*?)\[/align\]#isu',
				static function (array $m): string
				{
					$align = strtolower($m[1]);

					return $align === 'justify' ? $m[2] : "[{$align}]{$m[2]}[/{$align}]";
				},
				$s,
				-1,
				$count
			);
		}
		while ($count);

		// [size=x-large] or [size=20] (pixels) is [size=1] to [size=6].
		$s = preg_replace_callback(
			'#\[size=(["\']?)([a-z\-]+|\d+)(?:px|pt)?\1\]#iu',
			static fn (array $m): string => '[size=' . self::convertSize($m[2]) . ']',
			$s
		);

		// [font="Times New Roman"]: Kunena has the font without quotes.
		$s = preg_replace('#\[font=(["\']|&quot;)([^\]"\']+)\1\]#iu', '[font=$2]', $s);

		// [img=100x80 align=left]url[/img]
		$s = preg_replace_callback(
			'#\[img(?:=(\d+)x(\d+))?(?:\s+align=(left|right))?\]#iu',
			static fn (array $m): string => '[img' . (!empty($m[1]) ? " size={$m[1]}" : '') . (!empty($m[3]) ? ' float=' . strtolower($m[3]) : '') . ']',
			$s
		);

		// [video=youtube]url[/video]
		$s = preg_replace('#\[video=([a-z0-9_]+)\]#iu', '[video type=$1]', $s);

		return $s;
	}

	/**
	 * The quote of MyBB in the form of Kunena: [quote="Name post=123"].
	 *
	 * @param string $attributes What follows [quote=: 'Name' pid='123' dateline='1400000000'
	 */
	public static function convertQuote(string $attributes): string
	{
		$attributes = str_replace('&quot;', '"', $attributes);
		$post       = preg_match('#\s+pid=["\']?(\d+)["\']?#i', $attributes, $match) ? (int) $match[1] : 0;
		$name       = preg_replace('#\s+(?:pid|dateline)=["\']?\d+["\']?#i', '', $attributes);
		$name       = trim($name);

		if (\strlen($name) > 1 && ($name[0] === '"' || $name[0] === "'") && substr($name, -1) === $name[0])
		{
			$name = substr($name, 1, -1);
		}

		// A " would end the name of Kunena.
		$name = trim(str_replace('"', "'", $name));

		if ($name === '')
		{
			return '[quote]';
		}

		return '[quote="' . $name . ($post ? " post={$post}" : '') . '"]';
	}

	/**
	 * The size of MyBB (a CSS name, or pixels) in the sizes of Kunena, 1 to 6.
	 */
	public static function convertSize(string $size): int
	{
		$names = array('xx-small' => 1, 'x-small' => 1, 'small' => 2, 'medium' => 3, 'large' => 4, 'x-large' => 5, 'xx-large' => 6);

		if (!ctype_digit($size))
		{
			return $names[strtolower($size)] ?? 3;
		}

		$size = (int) $size;

		return match (true)
		{
			$size <= 10 => 1,
			$size <= 12 => 2,
			$size <= 15 => 3,
			$size <= 19 => 4,
			$size <= 26 => 5,
			default     => 6,
		};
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
		$query = "SELECT uid FROM #__users WHERE username={$this->ext_database->quote($joomlauser->username)}";
		$this->ext_database->setQuery($query);

		return (int) $this->ext_database->loadResult();
	}

	/**
	 * Count total number of user groups to be exported: the groups which the administrator made (the default groups of MyBB,
	 * type 1, are the groups of Joomla).
	 */
	public function countUserGroups()
	{
		$query = "SELECT COUNT(*) FROM #__usergroups WHERE type<>1";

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
		$lastkey = (int) $lastkey;
		$query   = "SELECT
				gid AS id,
				2 AS parent_id,
				null AS lft,
				null AS rgt,
				title AS title
			FROM #__usergroups
			WHERE type<>1 AND gid>{$lastkey}
			ORDER BY gid ASC";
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
		$query = "SELECT COUNT(*) FROM #__users";

		return $this->getCount($query);
	}

	/**
	 * Export users
	 *
	 * The password is written as mybb::<salt>:<hash>. MyBB 1.8 hashes md5(md5(salt) . md5(password)); a hashing plugin (or
	 * MyBB 1.9, with its column password_algorithm) writes bcrypt or argon2 into the same column, which the hash shows.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id
	 *
	 * @return array
	 */
	public function &exportUsers($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;

		// The merge system of MyBB keeps the hash of the forum it imported in passwordconvert, until the first login.
		$convert = $this->hasColumn('#__users', 'passwordconvert') ? 'u.passwordconvert' : "''";
		$query   = "SELECT
			u.uid AS extid,
			u.username AS extusername,
			u.username AS name,
			u.username AS username,
			u.email AS email,
			u.password AS password,
			u.salt AS salt,
			{$convert} AS passwordconvert,
			IF(g.cancp=1, 'Administrator', 'Registered') AS usertype,
			IF(u.usergroup=5 OR g.isbannedgroup=1, 1, 0) AS block,
			FROM_UNIXTIME(u.regdate) AS registerDate,
			IF(GREATEST(u.lastvisit, u.lastactive)>0, FROM_UNIXTIME(GREATEST(u.lastvisit, u.lastactive)), '0000-00-00 00:00:00') AS lastvisitDate,
			NULL AS params
		FROM #__users AS u
		LEFT JOIN #__usergroups AS g ON g.gid=u.usergroup
		WHERE u.uid>{$lastkey}
		ORDER BY u.uid ASC";
		$result  = $this->getExportData($query, 0, $limit, 'extid');

		foreach ($result as &$row)
		{
			// A password which the merge system did not convert yet is not the one of MyBB: the user asks a new one.
			$row->password = (string) $row->password !== '' && (string) $row->passwordconvert === '' ? "mybb::{$row->salt}:{$row->password}" : '';

			unset($row->salt, $row->passwordconvert);
		}

		return $result;
	}

	/**
	 * The moderators: the users of the moderators of the forums (a user, or the users of a group) and the super moderators
	 * (category 0: every category).
	 *
	 * @return array [userid][categoryid] = 1
	 */
	protected function getModerators()
	{
		if ($this->moderators === null)
		{
			$this->moderators = array();

			$query  = "SELECT m.id AS userid, m.fid AS catid
				FROM #__moderators AS m
				INNER JOIN #__users AS u ON u.uid=m.id
				WHERE m.isgroup=0
				UNION
				SELECT u.uid AS userid, m.fid AS catid
				FROM #__moderators AS m
				INNER JOIN #__users AS u ON u.usergroup=m.id OR FIND_IN_SET(m.id, u.additionalgroups)
				WHERE m.isgroup=1
				UNION
				SELECT u.uid AS userid, 0 AS catid
				FROM #__usergroups AS g
				INNER JOIN #__users AS u ON u.usergroup=g.gid OR FIND_IN_SET(g.gid, u.additionalgroups)
				WHERE g.issupermod=1
				ORDER BY userid, catid";
			$result = $this->getExportData($query);

			foreach ($result as $item)
			{
				$this->moderators[(int) $item->userid][(int) $item->catid] = 1;
			}
		}

		return $this->moderators;
	}

	/**
	 * Count total number of user profiles to be exported
	 */
	public function countUserProfile()
	{
		$query = "SELECT COUNT(*) FROM #__users";

		return $this->getCount($query);
	}

	/**
	 * The column of a profile field of MyBB, by its name (Location, Gender): the administrator can delete or rename them.
	 */
	protected function getProfileField(array $names): ?string
	{
		try
		{
			$query = "SELECT fid FROM #__profilefields WHERE name IN ("
				. implode(',', array_map(array($this->ext_database, 'quote'), $names)) . ") ORDER BY fid LIMIT 1";
			$this->ext_database->setQuery($query);
			$fid = (int) $this->ext_database->loadResult();
		}
		catch (\RuntimeException $e)
		{
			return null;
		}

		return $fid && $this->hasColumn('#__userfields', "fid{$fid}") ? "f.fid{$fid}" : null;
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
		$lastkey  = (int) $lastkey;
		$location = $this->getProfileField(array('Location')) ?? 'NULL';
		$gender   = $this->getProfileField(array('Gender', 'Sex')) ?? 'NULL';
		$query    = "SELECT
			u.uid AS userid,
			'flat' AS view,
			u.signature AS signature,
			0 AS moderator,
			NULL AS banned,
			0 AS ordering,
			u.postnum AS posts,
			u.avatar AS avatar,
			u.reputation AS karma,
			0 AS karma_time,
			0 AS uhits,
			{$gender} AS gender,
			u.birthday AS birthdate,
			{$location} AS location,
			u.usertitle AS personalText,
			u.website AS websiteurl,
			NULL AS websitename,
			NULL AS SKYPE,
			NULL AS TWITTER,
			NULL AS FACEBOOK,
			NULL AS GTALK,
			NULL AS MYSPACE,
			NULL AS LINKEDIN,
			NULL AS DELICIOUS,
			NULL AS FRIENDFEED,
			NULL AS DIGG,
			NULL AS BLOGSPOT,
			NULL AS FLICKR,
			NULL AS BEBO,
			0 AS `rank`,
			u.hideemail AS hideEmail,
			IF(u.invisible=1, 0, 1) AS showOnline,
			u.avatartype AS avatartype
		FROM #__users AS u
		LEFT JOIN #__userfields AS f ON f.ufid=u.uid
		WHERE u.uid>{$lastkey}
		ORDER BY u.uid ASC";
		$result     = $this->getExportData($query, 0, $limit, 'userid');
		$moderators = $this->getModerators();

		foreach ($result as &$row)
		{
			if (!empty($moderators[$row->userid]))
			{
				$row->moderator = 1;
			}

			$this->convertAvatar($row);
			unset($row->avatartype);

			// MyBB: d-m-Y, or d-m without the year (the year is hidden).
			$row->birthdate = preg_match('#^(\d{1,2})-(\d{1,2})-(\d{4})$#', (string) $row->birthdate, $date)
				? sprintf('%04d-%02d-%02d', $date[3], $date[2], $date[1]) : null;

			// The default field of MyBB: Undisclosed, Male, Female, Other. Kunena: 1 male, 2 female.
			$row->gender = match (strtolower(trim((string) $row->gender)))
			{
				'male'   => 1,
				'female' => 2,
				default  => 0,
			};

			$this->parseBBCode($row->signature);
		}

		return $result;
	}

	/**
	 * The avatar of a profile: an uploaded avatar (./uploads/avatars/avatar_1.png?dateline=...) is copied, an avatar of a URL
	 * (remote, gravatar) is not supported.
	 */
	protected function convertAvatar(object $row): void
	{
		$avatar = (string) $row->avatar;

		if ($avatar === '' || preg_match('#^(https?:)?//#i', $avatar) || \in_array($row->avatartype, array('remote', 'gravatar'), true))
		{
			$row->avatar = '';

			return;
		}

		// A local file of the forum: the address of the page has a query to refresh the browser's cache.
		$path = preg_replace('#^\./#', '', preg_replace('#\?.*$#', '', $avatar));
		$ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));

		if ($path === '' || str_contains($path, '..') || !\in_array($ext, array('gif', 'jpg', 'jpeg', 'png', 'webp', 'bmp'), true))
		{
			$row->avatar = '';

			return;
		}

		$row->copypath = preg_match('#^([a-zA-Z]:)?[/\\\\]#', $path) ? $path : "{$this->basepath}/{$path}";
		$row->avatar   = "users/mybb_{$row->userid}.{$ext}";
	}

	/**
	 * Count total number of sessions to be exported
	 */
	public function countSessions()
	{
		$query = "SELECT COUNT(*) FROM #__users WHERE lastvisit>0";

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
			uid AS userid,
			NULL AS allowed,
			lastvisit AS lasttime,
			'' AS readtopics,
			GREATEST(lastvisit, lastactive) AS currvisit
		FROM #__users
		WHERE lastvisit>0
		ORDER BY uid";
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
	 * Export categories: the categories of MyBB (type c) and its forums (type f) keep their id and their parent.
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
		$query   = "SELECT
			fid AS id,
			pid AS parent_id,
			name AS name,
			name AS alias,
			0 AS icon_id,
			IF(open=0, 1, 0) AS locked,
			'joomla.level' AS accesstype,
			1 AS access,
			0 AS pub_access,
			1 AS pub_recurse,
			0 AS admin_access,
			1 AS admin_recurse,
			disporder AS ordering,
			IF(active=1, 1, 0) AS published,
			null AS channels,
			0 AS checked_out,
			'0000-00-00 00:00:00' AS checked_out_time,
			0 AS review,
			0 AS allow_anonymous,
			0 AS post_anonymous,
			0 AS hits,
			description AS description,
			rules AS headerdesc,
			'' AS class_sfx,
			1 AS allow_polls,
			'' AS topic_ordering,
			lastposttid AS last_topic_id,
			0 AS last_post_id,
			lastpost AS last_post_time,
			linkto,
			'' AS params
		FROM #__forums
		WHERE fid>{$lastkey}
		ORDER BY fid ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$this->parseText($row->name);
			$row->alias = OutputFilter::stringURLSafe($row->name);

			// The administrator writes the descriptions and the rules of MyBB in HTML (and MyCode).
			foreach (array('description', 'headerdesc') as $field)
			{
				$text = (string) $row->$field;

				if (str_contains($text, '<'))
				{
					$this->parseHTML($text);
				}
				else
				{
					$this->parseText($text);
				}

				$this->parseBBCode($text);
				$row->$field = $text;
			}

			// A link of MyBB (a forum which leads to a page) is a category with the link.
			if ($row->linkto !== '')
			{
				$row->description = trim($row->description . "\n[url]{$row->linkto}[/url]");
			}

			unset($row->linkto);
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
	 * Count total number of all read time columns to be exported
	 */
	public function countUserCategories_Allreadtime()
	{
		$query = "SELECT COUNT(*) FROM #__forumsread";

		return $this->getCount($query);
	}

	/**
	 * Export the times when the users marked a category read
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserCategories_Allreadtime($start = 0, $limit = 0)
	{
		$query  = "SELECT
			uid AS user_id,
			fid AS category_id,
			dateline AS allreadtime
		FROM #__forumsread
		ORDER BY uid, fid";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total number of category subscription columns to be exported
	 */
	public function countUserCategories_Subscribed()
	{
		$query = "SELECT COUNT(DISTINCT uid, fid) FROM #__forumsubscriptions";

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
			uid AS user_id,
			fid AS category_id,
			1 AS subscribed
		FROM #__forumsubscriptions
		GROUP BY uid, fid
		ORDER BY uid, fid";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total number of topics to be exported
	 */
	public function countTopics()
	{
		$query = "SELECT COUNT(*) FROM #__threads";

		return $this->getCount($query);
	}

	/**
	 * Export topics
	 *
	 * The visibility of MyBB: 1 visible, 0 waits for approval, -1 deleted (soft delete). Kunena: hold 0, 1, 2. A thread which
	 * was moved and left a redirect (closed = moved|<tid>) is a moved topic. The last post is the last visible post (MyBB keeps
	 * only its time), or the last post of a thread without a visible post.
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
			t.tid AS id,
			t.fid AS category_id,
			t.subject AS subject,
			0 AS icon_id,
			IF(t.closed='1', 1, 0) AS locked,
			CASE t.visible WHEN 1 THEN 0 WHEN -1 THEN 2 ELSE 1 END AS hold,
			IF(t.sticky=1, 1, 0) AS ordering,
			t.replies+1 AS posts,
			t.views AS hits,
			t.attachmentcount AS attachments,
			0 AS poll_id,
			IF(t.closed LIKE 'moved|%', SUBSTRING(t.closed, 7), 0) AS moved_id,
			t.firstpost AS first_post_id,
			IFNULL(f.dateline, t.dateline) AS first_post_time,
			t.uid AS first_post_userid,
			f.message AS first_post_message,
			IF(t.uid=0, t.username, '') AS first_post_guest_name,
			IFNULL(l.pid, t.firstpost) AS last_post_id,
			IFNULL(l.dateline, t.lastpost) AS last_post_time,
			IFNULL(l.uid, t.lastposteruid) AS last_post_userid,
			l.message AS last_post_message,
			IF(IFNULL(l.uid, t.lastposteruid)=0, IFNULL(l.username, t.lastposter), '') AS last_post_guest_name,
			'' AS params
		FROM #__threads AS t
		LEFT JOIN #__posts AS f ON f.pid=t.firstpost
		LEFT JOIN #__posts AS l ON l.pid=(SELECT p.pid FROM #__posts AS p WHERE p.tid=t.tid ORDER BY p.visible=1 DESC, p.pid DESC LIMIT 1)
		WHERE t.tid>{$lastkey}
		ORDER BY t.tid ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$row->moved_id = (int) $row->moved_id;

			if ($row->moved_id)
			{
				$row->posts = 0;
			}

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
			p.pid AS id,
			IF(p.pid=t.firstpost, 0, IF(p.replyto>0, p.replyto, t.firstpost)) AS parent,
			p.tid AS thread,
			p.fid AS catid,
			IF(p.username!='', p.username, u.username) AS name,
			p.uid AS userid,
			IFNULL(u.email, '') AS email,
			p.subject AS subject,
			p.dateline AS time,
			{$this->ipColumn('#__posts', 'ipaddress', 'p')} AS ip,
			0 AS topic_emoticon,
			IF(p.pid=t.firstpost AND t.closed='1', 1, 0) AS locked,
			CASE p.visible WHEN 1 THEN 0 WHEN -1 THEN 2 ELSE 1 END AS hold,
			IF(p.pid=t.firstpost AND t.sticky=1, 1, 0) AS ordering,
			IF(p.pid=t.firstpost, t.views, 0) AS hits,
			0 AS moved,
			IF(p.edittime>0, p.edituid, 0) AS modified_by,
			p.edittime AS modified_time,
			p.editreason AS modified_reason,
			p.message AS message
		FROM #__posts AS p
		LEFT JOIN #__threads AS t ON p.tid=t.tid
		LEFT JOIN #__users AS u ON p.uid=u.uid AND p.uid>0
		WHERE p.pid>{$lastkey}
		ORDER BY p.pid ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$row->ip = (string) $row->ip;
			$this->parseBBCode($row->message);
		}

		return $result;
	}

	/**
	 * Count total polls to be exported
	 */
	public function countPolls()
	{
		$query = "SELECT COUNT(*) FROM #__polls";

		return $this->getCount($query);
	}

	/**
	 * Export polls
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id
	 *
	 * @return array
	 */
	public function &exportPolls($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;

		// The timeout of MyBB is in days from the start of the poll.
		$query  = "SELECT
			pid AS id,
			question AS title,
			tid AS threadid,
			IF(timeout>0, FROM_UNIXTIME(dateline+timeout*86400), '0000-00-00 00:00:00') AS polltimetolive
		FROM #__polls
		WHERE pid>{$lastkey}
		ORDER BY pid ASC";
		$result = $this->getExportData($query, 0, $limit, 'id');

		return $result;
	}

	/**
	 * Count total poll options to be exported: the options of a poll are one text, separated by ||~|~||.
	 */
	public function countPollsOptions()
	{
		$separator = $this->ext_database->quote(self::POLL_SEPARATOR);
		$length    = \strlen(self::POLL_SEPARATOR);
		$query     = "SELECT SUM(1 + (LENGTH(options) - LENGTH(REPLACE(options, {$separator}, ''))) / {$length}) FROM #__polls";

		return $this->getCount($query);
	}

	/**
	 * Export poll options
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportPollsOptions($start = 0, $limit = 0)
	{
		$query  = "SELECT pid, options, votes FROM #__polls ORDER BY pid ASC";
		$polls  = $this->getExportData($query);
		$result = array();

		foreach ($polls as $poll)
		{
			$votes = explode(self::POLL_SEPARATOR, (string) $poll->votes);

			foreach (explode(self::POLL_SEPARATOR, (string) $poll->options) as $i => $text)
			{
				$option         = new \stdClass();
				$option->id     = 0;
				$option->pollid = (int) $poll->pid;
				$option->text   = $text;
				$option->votes  = (int) ($votes[$i] ?? 0);
				$result[]       = $option;
			}
		}

		$result = \array_slice($result, $start, $limit ?: null);

		return $result;
	}

	/**
	 * Count total poll users to be exported: the votes of the users (a guest cannot be a user of Kunena).
	 */
	public function countPollsUsers()
	{
		$query = "SELECT COUNT(DISTINCT pid, uid) FROM #__pollvotes WHERE uid>0";

		return $this->getCount($query);
	}

	/**
	 * Export poll users
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportPollsUsers($start = 0, $limit = 0)
	{
		$query  = "SELECT
			pid AS pollid,
			uid AS userid,
			COUNT(*) AS votes,
			FROM_UNIXTIME(MAX(dateline)) AS lasttime,
			0 AS lastvote
		FROM #__pollvotes
		WHERE uid>0
		GROUP BY pid, uid
		ORDER BY pid, uid";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total number of topic read times to be exported
	 */
	public function countUserTopics_Allreadtime()
	{
		$query = "SELECT COUNT(*) FROM #__threadsread AS r INNER JOIN #__threads AS t ON t.tid=r.tid";

		return $this->getCount($query);
	}

	/**
	 * Export mark read information for topics
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserTopics_Allreadtime($start = 0, $limit = 0)
	{
		$query  = "SELECT
			r.uid AS user_id,
			r.tid AS topic_id,
			t.fid AS category_id,
			0 AS message_id,
			r.dateline AS time
		FROM #__threadsread AS r
		INNER JOIN #__threads AS t ON t.tid=r.tid
		ORDER BY r.uid, r.tid";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total number of topic subscriptions to be exported
	 */
	public function countUserTopics_Subscribed()
	{
		$query = "SELECT COUNT(DISTINCT uid, tid) FROM #__threadsubscriptions";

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
			uid AS user_id,
			tid AS topic_id,
			1 AS subscribed
		FROM #__threadsubscriptions
		GROUP BY uid, tid
		ORDER BY uid, tid";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total number of attachments to be exported: the attachments of posts (an attachment of a post which was never
	 * written has no post).
	 */
	public function countAttachments()
	{
		$query = "SELECT COUNT(*) FROM #__attachments WHERE pid>0";

		return $this->getCount($query);
	}

	/**
	 * Export attachments in messages
	 *
	 * NOTE: copies all files found in $row->copypath (full path) to Kunena.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id
	 *
	 * @return array
	 */
	public function &exportAttachments($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$query   = "SELECT
			aid AS id,
			pid AS mesid,
			uid AS userid,
			NULL AS hash,
			filesize AS size,
			'mybb' AS folder,
			filetype AS filetype,
			filename AS filename_real,
			attachname,
			thumbnail,
			'' AS caption
		FROM #__attachments
		WHERE pid>0 AND aid>{$lastkey}
		ORDER BY aid ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');
		$uploads = $this->getPathSetting('uploadspath', './uploads');

		foreach ($result as &$row)
		{
			// The file of MyBB: <uploads>/201401/post_1_1389000000_<hash>.attach, the thumbnail next to it (SMALL: the image is
			// its own thumbnail).
			$attachname         = str_replace('\\', '/', (string) $row->attachname);
			$thumbnail          = str_replace('\\', '/', (string) $row->thumbnail);
			$row->copypath      = $attachname !== '' && !str_contains($attachname, '..') ? "{$uploads}/{$attachname}" : '';
			$row->copypaththumb = $thumbnail !== '' && $thumbnail !== 'SMALL' && !str_contains($thumbnail, '..') ? "{$uploads}/{$thumbnail}" : '';

			// The name in Kunena is unique in the folder: two attachments can have the same name.
			$row->filename = $row->id . '_' . preg_replace('/[^\w.\-]+/u', '_', (string) $row->filename_real);

			unset($row->attachname, $row->thumbnail);
		}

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

		$config['id']                 = 1;
		$config['board_title']        = $value('bbname');
		$config['email']              = $value('adminemail');
		$config['board_offline']      = $bool('boardclosed');
		$config['offline_message']    = $value('boardclosed_reason');
		$config['threads_per_page']   = $value('threadsperpage');
		$config['messages_per_page']  = $value('postsperpage');
		$config['maxsig']             = $value('siglength');
		$config['floodprotection']    = $this->setting('postfloodcheck') ? $value('postfloodsecs') : 0;
		$config['allowfileupload']    = $bool('enableattachments');
		$config['allowimageupload']   = $bool('enableattachments');
		$config['thumbheight']        = $value('attachthumbh');
		$config['thumbwidth']         = $value('attachthumbw');
		$config['avatarsize']         = $value('avatarsize');
		$config['pollnboptions']      = $value('maxpolloptions');
		$config['showwhoisonline']    = $bool('showwol');
		$config['showkarma']          = $bool('enablereputation');
		$config['enableforumjump']    = $bool('enableforumjump');
		$config['fbdefaultpage']      = 'categories';
		$result                       = array('1' => $config);

		return $result;
	}
}
