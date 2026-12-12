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
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;

/**
 * vBulletin 3.8 and 4.x Exporter Class
 *
 * vBulletin 5 and 6 keep the forum in another schema (the table node): they are refused by the version.
 *
 * @todo Ranks (images only in vBulletin) not exported
 * @todo Private messages, visitor messages, blogs and social groups not exported
 * @todo The forum permissions of the user groups are not exported (only the moderators)
 * @todo A post with HTML (htmlstate on) is converted as BBCode
 */
class VbulletinExporter extends Exporter
{
	/**
	 * The addresses of the old forum, for the redirect of its links. vBulletin 3 and 4: showpost.php?p=, showthread.php?p= (a post), ?t=, forumdisplay.php?f=, member.php?u=, the friendly forms of vBulletin 4 (showthread.php?12-title, showthread.php/12-title) and its advanced ones (threads/12-title, forums/3-title, members/5-name).
	 *
	 * @return  string[]
	 */
	public static function getRedirects(): array
	{
		return [
			'#/show(?:post|thread)\.php\?(?:.*&)?p=(?<message>\d+)#',
			'#/showthread\.php\?(?:.*&)?t=(?<topic>\d+)#',
			'#/showthread\.php[?/](?<topic>\d+)(?:-|$|&|/)#',
			'#/threads/(?<topic>\d+)(?:-|$|/|\?)#',
			'#/forumdisplay\.php\?(?:.*&)?f=(?<category>\d+)#',
			'#/forumdisplay\.php[?/](?<category>\d+)(?:-|$|&|/)#',
			'#/forums/(?<category>\d+)(?:-|$|/|\?)#',
			'#/member\.php\?(?:.*&)?u=(?<user>\d+)#',
			'#/member\.php[?/](?<user>\d+)(?:-|$|&|/)#',
			'#/members/(?<user>\d+)(?:-|$|/|\?)#',
		];
	}

	/**
	 * Extension name
	 *
	 * @var string
	 */
	public $extname = 'vbulletin';

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = 'vBulletin';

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
	protected $versionmin = '3.8.0';

	/**
	 * Maximum accepted version: vBulletin 5 has another schema.
	 *
	 * @var string or null
	 */
	protected $versionmax = '4.999.999';

	protected $dbconfig = null;

	/**
	 * The columns of the tables of the forum which were read, by table.
	 *
	 * @var array
	 */
	protected $columns = array();

	/**
	 * The character set of the texts when the connection reads them as they are stored (a board whose charset is not the
	 * one of its tables), null when MySQL converts them.
	 *
	 * @var string|null
	 */
	protected $sourceCharset = null;

	/**
	 * The files written for the attachments and the avatars which vBulletin keeps in its database: the import copies them in
	 * the same request, then they are deleted.
	 *
	 * @var string[]
	 */
	protected $tempFiles = array();

	/**
	 * The MIME types of the extensions of the attachments (vBulletin keeps only the extension).
	 */
	protected const MIMETYPES = array(
		'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'jpe' => 'image/jpeg', 'gif' => 'image/gif', 'png' => 'image/png',
		'bmp' => 'image/bmp', 'webp' => 'image/webp', 'tif' => 'image/tiff', 'tiff' => 'image/tiff', 'psd' => 'image/vnd.adobe.photoshop',
		'pdf' => 'application/pdf', 'zip' => 'application/zip', 'gz' => 'application/gzip', 'rar' => 'application/vnd.rar',
		'7z' => 'application/x-7z-compressed', 'txt' => 'text/plain', 'doc' => 'application/msword',
		'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'xls' => 'application/vnd.ms-excel',
		'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4',
	);

	/**
	 * Whether a column is in a table of the forum (false for a table which is not there).
	 */
	protected function hasColumn(string $table, string $column): bool
	{
		if (!isset($this->columns[$table]))
		{
			try
			{
				$this->columns[$table] = $this->ext_database->getTableColumns($table, false);
			}
			catch (\RuntimeException $e)
			{
				$this->columns[$table] = array();
			}
		}

		return isset($this->columns[$table][$column]);
	}

	/**
	 * vBulletin 4 keeps the files of the attachments in the table filedata, vBulletin 3 in the table attachment.
	 */
	protected function isVb4(): bool
	{
		return $this->hasColumn('#__attachment', 'filedataid');
	}

	/**
	 * Detect if the forum is in the folder: includes/config.php of vBulletin 3 and 4 (vBulletin 5 has core/includes).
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

		return is_file("{$path}/includes/config.php") && is_file("{$path}/includes/class_core.php") && is_file("{$path}/showthread.php");
	}

	/**
	 * Get database object
	 */
	public function getDatabase()
	{
		$config   = $this->getDBConfig();
		$database = null;

		if (!empty($config['Database']['dbname']))
		{
			$server             = $config['MasterServer'] ?? array();
			$app                = Factory::getApplication();
			$option['driver']   = $app->get('dbtype');
			$option['host']     = (string) ($server['servername'] ?? 'localhost');
			$option['port']     = !empty($server['port']) ? (int) $server['port'] : null;
			$option['user']     = (string) ($server['username'] ?? '');
			$option['password'] = (string) ($server['password'] ?? '');
			$option['database'] = (string) $config['Database']['dbname'];
			$option['prefix']   = (string) ($config['Database']['tableprefix'] ?? '');
			$database           = $this->connect($option);
		}

		return $database;
	}

	/**
	 * The settings of includes/config.php (an array $config), read without running the file.
	 */
	protected function &getDBConfig()
	{
		if (!$this->dbconfig)
		{
			$this->dbconfig = $this->readArrayConfig("{$this->basepath}/includes/config.php", 'config');
		}

		return $this->dbconfig;
	}

	/**
	 * The values of an array of a PHP file ($config['Database']['dbname'] = 'forum';) which are set to a literal, read with
	 * the tokenizer: the file is never run, and any other statement is ignored.
	 *
	 * @return  array  The nested keys of the array with their value.
	 */
	protected function readArrayConfig(string $file, string $name): array
	{
		if (!is_file($file) || !\is_string($code = file_get_contents($file)))
		{
			return array();
		}

		$tokens = array_values(array_filter(
			token_get_all($code),
			static fn ($token) => !\is_array($token) || !\in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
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

			// The keys: ['Database']['dbname'].
			$keys = array();
			$j    = $i + 1;

			while (($tokens[$j] ?? null) === '[' && \is_array($tokens[$j + 1] ?? null) && ($tokens[$j + 2] ?? null) === ']')
			{
				$key = self::literal($tokens[$j + 1]);

				if ($key === null || \is_bool($key))
				{
					$keys = array();
					break;
				}

				$keys[] = (string) $key;
				$j     += 3;
			}

			if (!$keys || ($tokens[$j] ?? null) !== '=')
			{
				continue;
			}

			// The value: a literal, a negative number, then the end of the statement.
			$negative = ($tokens[$j + 1] ?? null) === '-';
			$value    = $tokens[$j + ($negative ? 2 : 1)] ?? null;
			$end      = $tokens[$j + ($negative ? 3 : 2)] ?? null;

			if (!\is_array($value) || $end !== ';' || ($value = self::literal($value)) === null)
			{
				continue;
			}

			if ($negative)
			{
				if (!\is_int($value))
				{
					continue;
				}

				$value = -$value;
			}

			$node = &$result;

			foreach ($keys as $key)
			{
				if (!isset($node[$key]) || !\is_array($node[$key]))
				{
					$node[$key] = array();
				}

				$node = &$node[$key];
			}

			$node = $value;
			unset($node);
		}

		return $result;
	}

	/**
	 * The value of a literal token: a string, an integer, true, false, or null for anything else.
	 */
	protected static function literal(array $token): string|int|bool|null
	{
		switch ($token[0])
		{
			case T_CONSTANT_ENCAPSED_STRING:
				$quote  = $token[1][0];
				$string = substr($token[1], 1, -1);

				return $quote === "'" ? strtr($string, ["\\'" => "'", '\\\\' => '\\']) : stripcslashes($string);
			case T_LNUMBER:
				return (int) $token[1];
			case T_STRING:
				$word = strtolower($token[1]);

				return $word === 'true' ? true : ($word === 'false' ? false : null);
		}

		return null;
	}

	/**
	 * The connection reads the texts as they are stored when the board writes another charset than the one of its tables (a
	 * board in UTF-8 on tables in latin1, the default of MySQL 5): MySQL would convert them a second time.
	 */
	public function initialize()
	{
		if (!$this->ext_database)
		{
			return;
		}

		try
		{
			$charset = (string) $this->ext_database->setQuery(
				"SELECT l.charset FROM #__language AS l INNER JOIN #__setting AS s ON s.varname = 'languageid' AND l.languageid = s.value"
			)->loadResult();
		}
		catch (\RuntimeException $e)
		{
			return;
		}

		$this->hasColumn('#__post', 'pagetext');
		$collation = (string) ($this->columns['#__post']['pagetext']->Collation ?? '');
		$charset   = strtoupper(trim($charset));

		// ISO-8859-1 in latin1 (cp1252 in MySQL) is converted right by MySQL.
		if ($charset === '' || !str_starts_with($collation, 'latin1_') || \in_array($charset, ['ISO-8859-1', 'WINDOWS-1252', 'LATIN1'], true))
		{
			return;
		}

		if ($charset !== 'UTF-8' && !\in_array($charset, array_map('strtoupper', mb_list_encodings()), true))
		{
			Log::add("Kunena Importer: vBulletin charset {$charset} is not known, the texts are read as latin1.", Log::WARNING, 'kunena-import');

			return;
		}

		$this->ext_database->setQuery('SET NAMES latin1')->execute();
		$this->sourceCharset = $charset === 'UTF-8' ? null : $charset;
	}

	/**
	 * The settings of the forum, by name.
	 */
	public function &getConfig()
	{
		if (empty($this->config))
		{
			$query = "SELECT varname, value FROM #__setting";
			$this->ext_database->setQuery($query);
			$this->config = $this->ext_database->loadObjectList('varname');
		}

		return $this->config;
	}

	protected function setting(string $name, $default = null)
	{
		$config = $this->getConfig();

		return isset($config[$name]) ? $config[$name]->value : $default;
	}

	/**
	 * Get component version
	 */
	public function getVersion()
	{
		$query = "SELECT value FROM #__setting WHERE varname='templateversion'";
		$this->ext_database->setQuery($query);

		return (string) $this->ext_database->loadResult();
	}

	/**
	 * A text of the board in UTF-8.
	 */
	protected function toUtf8(string $s): string
	{
		if ($this->sourceCharset !== null && $s !== '')
		{
			$s = (string) mb_convert_encoding($s, 'UTF-8', $this->sourceCharset);
		}

		return $s;
	}

	/**
	 * A title, a name or a field which vBulletin stores HTML-escaped.
	 *
	 * @param string $s String
	 */
	protected function parseText(&$s)
	{
		if ($s === null)
		{
			return;
		}

		$s = html_entity_decode($this->toUtf8((string) $s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	/**
	 * A text with BBCode (a post, a signature).
	 *
	 * @param string $s           String
	 * @param array  $attachments The names of the attachments of the text, by id.
	 */
	protected function parseBBCode(&$s, array $attachments = array())
	{
		ob_start();
		$s      = self::convertBBCode($this->toUtf8((string) $s), $attachments, (string) $this->setting('bburl', ''));
		$output = ob_get_clean();

		if ($output)
		{
			Log::add('Kunena Importer: BBCode conversion: ' . strip_tags($output), Log::WARNING, 'kunena-import');
		}
	}

	/**
	 * The BBCode of vBulletin 3 and 4 in the BBCode of Kunena.
	 *
	 * vBulletin stores the text as it was typed (escaped only when shown), with the characters which its charset does not have
	 * as numeric entities (&#1234;). Its tags are the ones of Kunena, in capitals in vBulletin 4, but for the quote
	 * ([quote=Name;123]), the attachments ([ATTACH=CONFIG]123[/ATTACH]), [php], [html], [noparse], [thread], [post], [user],
	 * [video=youtube;id] and the parameters in quotes ([URL="..."]).
	 *
	 * @param array  $attachments The names of the attachments, by id.
	 * @param string $bburl       The address of the forum, for the links to its threads and posts.
	 */
	public static function convertBBCode(string $s, array $attachments = array(), string $bburl = ''): string
	{
		$s = str_replace(["\r\n", "\r"], "\n", $s);

		// The characters which the browser sent as entities.
		$s = preg_replace_callback(
			'/&#(x[0-9a-f]{1,6}|[0-9]{1,7});/i',
			static function (array $m): string
			{
				$code = $m[1][0] === 'x' || $m[1][0] === 'X' ? hexdec(substr($m[1], 1)) : (int) $m[1];
				$char = ($code > 0 && $code <= 0x10FFFF) ? mb_chr($code, 'UTF-8') : false;

				return $char === false ? $m[0] : $char;
			},
			$s
		);

		if (!str_contains($s, '['))
		{
			return $s;
		}

		// The content of [code], [php], [html] and [noparse] stays as it is.
		$parts  = preg_split('#(\[(code|php|html|noparse)(?:=[^\]]*)?\].*?\[/\2\])#is', $s, -1, PREG_SPLIT_DELIM_CAPTURE);
		$output = '';
		$count  = \count($parts);

		for ($i = 0; $i < $count; $i++)
		{
			if ($i % 3 === 0)
			{
				$output .= self::convertTags($parts[$i], $attachments, $bburl);
				continue;
			}

			// The captured block, then the name of its tag (skipped).
			$block = $parts[$i];
			$tag   = strtolower($parts[++$i]);
			preg_match('#^\[[a-z]+(?:=([^\]]*))?\](.*)\[/[a-z]+\]$#is', $block, $m);
			$content = $m[2] ?? '';

			$output .= match ($tag)
			{
				'noparse' => $content,
				'php'     => "[code=php]{$content}[/code]",
				'html'    => "[code=html]{$content}[/code]",
				default   => (($type = trim((string) ($m[1] ?? ''), " \"'")) !== '' && preg_match('/^[\w.+#-]+$/', $type)
					? "[code={$type}]{$content}[/code]" : "[code]{$content}[/code]"),
			};
		}

		return $output;
	}

	/**
	 * The tags of a text without code.
	 */
	protected static function convertTags(string $s, array $attachments, string $bburl): string
	{
		if (!str_contains($s, '['))
		{
			return $s;
		}

		$tags = 'b|i|u|s|color|size|font|left|center|right|indent|email|url|img|list|quote|highlight|table|tr|td|th|hr|video|attach'
			. '|thread|post|user|sigpic|strike';

		// The tags in lower case, and their parameter without quotes: [URL="http://..."] is [url=http://...].
		$s = preg_replace_callback(
			'#\[(/?)(' . $tags . ')(=(?:"[^"\]]*"|\'[^\'\]]*\'|[^\]]*))?\]#i',
			static function (array $m): string
			{
				$param = isset($m[3]) && $m[3] !== '' ? '=' . trim(substr($m[3], 1), "\"'") : '';

				return '[' . $m[1] . strtolower($m[2]) . $param . ']';
			},
			$s
		);

		// [quote=Name;123] is [quote="Name post=123"]: the messages keep their id.
		$s = preg_replace_callback(
			'#\[quote=([^\]]*?)\]#',
			static function (array $m): string
			{
				// The name of the quote is the username, which vBulletin stores HTML-escaped.
				$name = static fn (string $name): string => trim(html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

				if (preg_match('#^(.*);\s*(\d+)$#s', $m[1], $p))
				{
					return '[quote="' . $name($p[1]) . ' post=' . $p[2] . '"]';
				}

				return '[quote="' . $name($m[1]) . '"]';
			},
			$s
		);

		// The attachments: [attach]123[/attach], [attach=config]123[/attach], [attach=right]123[/attach].
		$s = preg_replace_callback(
			'#\[attach(?:=[^\]]*)?\]\s*(\d+)\s*\[/attach\]#',
			static fn (array $m): string => '[attachment=' . $m[1] . ']' . ($attachments[(int) $m[1]] ?? '') . '[/attachment]',
			$s
		);

		// [video=youtube;id]address[/video]: Kunena finds the provider in the address.
		$s = preg_replace('#\[video=[^\]]*\](.*?)\[/video\]#s', '[video]\\1[/video]', $s);

		// The links to a thread or a post of the forum.
		$link = static function (string $type, string $id, string $text) use ($bburl): string
		{
			$text = $text !== '' ? $text : ($bburl !== '' ? '' : "#{$id}");

			if ($bburl === '')
			{
				return $text;
			}

			$url = rtrim($bburl, '/') . '/showthread.php?' . ($type === 'thread' ? 't' : 'p') . '=' . $id . ($type === 'post' ? "#post{$id}" : '');

			return $text !== '' ? "[url={$url}]{$text}[/url]" : "[url]{$url}[/url]";
		};
		$s = preg_replace_callback(
			'#\[(thread|post)=(\d+)\](.*?)\[/\1\]#s',
			static fn (array $m): string => $link($m[1], $m[2], $m[3]),
			$s
		);
		$s = preg_replace_callback(
			'#\[(thread|post)\](\d+)\[/\1\]#',
			static fn (array $m): string => $link($m[1], $m[2], ''),
			$s
		);

		// The mention of vBulletin 4.2.
		$s = preg_replace('#\[user(?:=[^\]]*)?\](.*?)\[/user\]#s', '@\\1', $s);

		// The picture of the signature is not exported.
		$s = preg_replace('#\[sigpic\].*?\[/sigpic\]#s', '', $s);

		// Kunena has [s], and its tables, indents and lists take no width or style.
		$s = str_replace(['[strike]', '[/strike]'], ['[s]', '[/s]'], $s);
		$s = preg_replace('#\[(table|tr|td|th|indent)=[^\]]*\]#', '[\\1]', $s);

		return $s;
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
		// vBulletin stores the name HTML-escaped.
		$username = (string) $joomlauser->username;
		$db       = $this->ext_database;
		$query    = "SELECT userid FROM #__user
			WHERE username IN ({$db->quote($username)}, {$db->quote(htmlspecialchars($username, ENT_COMPAT, 'UTF-8'))})";
		$db->setQuery($query);

		return (int) $db->loadResult();
	}

	/**
	 * Count total number of user groups to be exported
	 */
	public function countUserGroups()
	{
		// The groups 1 to 8 are the ones of vBulletin (guests, registered, awaiting moderation, COPPA, moderators,
		// administrators, banned): Joomla has its own.
		$query = "SELECT COUNT(*) FROM #__usergroup WHERE usergroupid > 8";

		return $this->getCount($query);
	}

	/**
	 * Export user groups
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
				usergroupid AS id,
				2 AS parent_id,
				null AS lft,
				null AS rgt,
				title AS title
			FROM #__usergroup
			WHERE usergroupid > 8 AND usergroupid > {$lastkey}
			ORDER BY usergroupid ASC";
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
		$query = "SELECT COUNT(*) FROM #__user";

		return $this->getCount($query);
	}

	/**
	 * Export users
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUsers($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;

		// The primary group gives the type: the control panel (adminpermissions 2) is an administrator. The users awaiting the
		// confirmation of their email or the consent of their parents (groups 3, 4) and the banned users are blocked.
		$query  = "SELECT
			u.userid AS extid,
			u.username AS extusername,
			u.username AS name,
			u.username AS username,
			u.email AS email,
			u.password AS password,
			u.salt AS salt,
			IF(g.adminpermissions & 2, 'Administrator', 'Registered') AS usertype,
			IF(b.userid IS NOT NULL OR u.usergroupid IN (3, 4, 8), 1, 0) AS block,
			u.joindate AS registerDate,
			u.lastactivity AS lastvisitDate,
			NULL AS params
		FROM #__user AS u
		LEFT JOIN #__usergroup AS g ON g.usergroupid = u.usergroupid
		LEFT JOIN #__userban AS b ON b.userid = u.userid
		WHERE u.userid > {$lastkey}
		ORDER BY u.userid ASC";
		$result = $this->getExportData($query, 0, $limit, 'extid');

		foreach ($result as &$row)
		{
			$this->parseText($row->extusername);
			$this->parseText($row->name);
			$this->parseText($row->username);
			$this->parseText($row->email);

			// vBulletin 3 and 4: md5(md5(password) . salt). The salt (printable characters, ':' too) goes first, the hash of 32
			// characters is after the last ':'.
			$row->password      = $row->password ? 'vbulletin::' . $this->toUtf8((string) $row->salt) . ':' . $row->password : '';
			$row->registerDate  = $row->registerDate > 0 ? gmdate('Y-m-d H:i:s', (int) $row->registerDate) : '0000-00-00 00:00:00';
			$row->lastvisitDate = $row->lastvisitDate > 0 ? gmdate('Y-m-d H:i:s', (int) $row->lastvisitDate) : '0000-00-00 00:00:00';
			unset($row->salt);
		}

		return $result;
	}

	/**
	 * The moderators of the forum: the users of the table moderator (forum -1: the super moderators), and the users of a
	 * primary group of moderators (adminpermissions 1).
	 *
	 * @return array (userid => 1)
	 */
	protected function getModerators(): array
	{
		static $mods = null;

		if ($mods === null)
		{
			$mods  = array();
			$query = "SELECT DISTINCT m.userid FROM #__moderator AS m WHERE m.userid > 0
				UNION SELECT u.userid FROM #__user AS u INNER JOIN #__usergroup AS g ON g.usergroupid = u.usergroupid
				WHERE g.adminpermissions & 1";

			foreach ($this->getExportData($query) as $row)
			{
				$mods[(int) $row->userid] = 1;
			}
		}

		return $mods;
	}

	/**
	 * Count total number of user profiles to be exported
	 */
	public function countUserProfile()
	{
		$query = "SELECT COUNT(*) FROM #__user";

		return $this->getCount($query);
	}

	/**
	 * Export user profiles
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserProfile($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;

		// The default profile fields of vBulletin: field2 is the location. Skype came in vBulletin 3.6, the profile visits
		// in 3.7.
		$location = $this->hasColumn('#__userfield', 'field2') ? 'f.field2' : 'NULL';
		$skype    = $this->hasColumn('#__user', 'skype') ? 'u.skype' : 'NULL';
		$visits   = $this->hasColumn('#__user', 'profilevisits') ? 'u.profilevisits' : '0';
		$query    = "SELECT
			u.userid AS userid,
			'flat' AS view,
			t.signature AS signature,
			0 AS moderator,
			NULL AS banned,
			0 AS ordering,
			u.posts AS posts,
			'' AS avatar,
			0 AS karma,
			0 AS karma_time,
			{$visits} AS uhits,
			IF(u.customtitle > 0, u.usertitle, '') AS personalText,
			0 AS gender,
			IF(u.birthday REGEXP '^[0-9]{2}-[0-9]{2}-[0-9]{4}$' AND u.birthday NOT LIKE '%-0000', STR_TO_DATE(u.birthday, '%m-%d-%Y'), NULL) AS birthdate,
			{$location} AS location,
			u.icq AS ICQ,
			u.aim AS AIM,
			u.yahoo AS YIM,
			u.msn AS MSN,
			{$skype} AS SKYPE,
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
			NULL AS websitename,
			u.homepage AS websiteurl,
			0 AS `rank`,
			IF(u.options & 256, 0, 1) AS hideEmail,
			IF(u.options & 512, 0, 1) AS showOnline,
			u.avatarid AS avatarid,
			u.avatarrevision AS avatarrevision,
			a.avatarpath AS avatarpath,
			c.filename AS customavatar
		FROM #__user AS u
		LEFT JOIN #__usertextfield AS t ON t.userid = u.userid
		LEFT JOIN #__userfield AS f ON f.userid = u.userid
		LEFT JOIN #__avatar AS a ON a.avatarid = u.avatarid AND u.avatarid > 0
		LEFT JOIN #__customavatar AS c ON c.userid = u.userid
		WHERE u.userid > {$lastkey}
		ORDER BY u.userid ASC";
		$result     = $this->getExportData($query, 0, $limit, 'userid');
		$moderators = $this->getModerators();

		foreach ($result as &$row)
		{
			if (!empty($moderators[$row->userid]))
			{
				$row->moderator = 1;
			}

			$this->setAvatar($row);
			unset($row->avatarid, $row->avatarrevision, $row->avatarpath, $row->customavatar);

			$this->parseBBCode($row->signature);

			foreach (['personalText', 'location', 'ICQ', 'AIM', 'YIM', 'MSN', 'SKYPE', 'websiteurl'] as $field)
			{
				$this->parseText($row->$field);

				if ($row->$field === '')
				{
					$row->$field = null;
				}
			}

			if ($row->websiteurl === 'http://')
			{
				$row->websiteurl = null;
			}
		}

		return $result;
	}

	/**
	 * The avatar of a profile: one of the gallery (avatarid), or the own avatar of the user (customavatar), in a file
	 * (setting usefileavatar) or in the database.
	 */
	protected function setAvatar(object $row): void
	{
		if ($row->avatarid > 0)
		{
			// An address is not supported.
			if ($row->avatarpath && !preg_match('#^[a-z]+://#i', $row->avatarpath))
			{
				$path        = trim(str_replace('\\', '/', $row->avatarpath), '/');
				$row->avatar = 'gallery/' . basename(\dirname($path)) . '/' . basename($path);
			}

			return;
		}

		if ($row->customavatar === null)
		{
			return;
		}

		$ext = strtolower(pathinfo((string) $row->customavatar, PATHINFO_EXTENSION));
		$ext = \in_array($ext, ['gif', 'jpg', 'jpeg', 'png', 'bmp', 'webp'], true) ? $ext : 'gif';

		if ($this->setting('usefileavatar'))
		{
			// vBulletin names every file of an avatar .gif.
			$copypath = $this->localPath((string) $this->setting('avatarpath', 'customavatars'))
				. "/avatar{$row->userid}_{$row->avatarrevision}.gif";
		}
		else
		{
			$data     = $this->ext_database->setQuery('SELECT filedata FROM #__customavatar WHERE userid = ' . (int) $row->userid)->loadResult();
			$copypath = $this->tempFile("avatar{$row->userid}.{$ext}", $data);
		}

		if ($copypath && is_file($copypath))
		{
			$row->avatar   = "users/vbulletin_{$row->userid}.{$ext}";
			$row->copypath = $copypath;
		}
	}

	/**
	 * A folder of the forum: an absolute path, or a path in the folder of the forum.
	 */
	protected function localPath(string $path): string
	{
		$path = rtrim(str_replace('\\', '/', trim($path)), '/');
		$path = preg_replace('#^(\./)+#', '', $path);

		return preg_match('#^([a-zA-Z]:)?/#', $path) ? $path : "{$this->basepath}/{$path}";
	}

	/**
	 * Write a file which vBulletin keeps in its database into the temporary folder, for the import to copy it.
	 *
	 * @return string The file, or '' without data.
	 */
	protected function tempFile(string $name, $data): string
	{
		if ($data === null || $data === '' || $data === false)
		{
			return '';
		}

		$tmp = '';

		try
		{
			$tmp = (string) Factory::getApplication()->get('tmp_path');
		}
		catch (\Throwable $e)
		{
		}

		$dir = rtrim($tmp !== '' && is_dir($tmp) ? $tmp : sys_get_temp_dir(), '/\\') . '/kunenaimporter_vbulletin';

		if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir))
		{
			return '';
		}

		$file = $dir . '/' . preg_replace('/[^\w.\-]+/', '_', $name);

		if (file_put_contents($file, $data) === false)
		{
			return '';
		}

		if (!$this->tempFiles)
		{
			register_shutdown_function(function (): void
			{
				foreach ($this->tempFiles as $tempFile)
				{
					@unlink($tempFile);
				}
			});
		}

		$this->tempFiles[] = $file;

		return $file;
	}

	/**
	 * Count total number of sessions to be exported
	 */
	public function countSessions()
	{
		$query = "SELECT COUNT(*) FROM #__user WHERE lastactivity > 0";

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
		$query = "SELECT
			userid AS userid,
			NULL AS allowed,
			lastvisit AS lasttime,
			'' AS readtopics,
			lastactivity AS currvisit
		FROM #__user
		WHERE lastactivity > 0
		ORDER BY userid";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of categories to be exported
	 */
	public function countCategories()
	{
		$query = "SELECT COUNT(*) FROM #__forum";

		return $this->getCount($query);
	}

	/**
	 * Export sections and categories
	 *
	 * The forums keep their id; a forum without parent (parentid -1) is a section.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportCategories($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$lastid  = $this->hasColumn('#__forum', 'lastpostid') ? 'lastpostid' : '0';

		// The options of a forum: 1 active, 2 allow posting.
		$query  = "SELECT
			forumid AS id,
			IF(parentid > 0, parentid, 0) AS parent_id,
			title AS name,
			title AS alias,
			0 AS icon_id,
			IF(options & 2, 0, 1) AS locked,
			'joomla.level' AS accesstype,
			1 AS access,
			0 AS pub_access,
			1 AS pub_recurse,
			0 AS admin_access,
			1 AS admin_recurse,
			displayorder AS ordering,
			IF(options & 1 AND link = '', 1, 0) AS published,
			null AS channels,
			0 AS checked_out,
			'0000-00-00 00:00:00' AS checked_out_time,
			0 AS review,
			0 AS allow_anonymous,
			0 AS post_anonymous,
			0 AS hits,
			description AS description,
			'' AS headerdesc,
			'' AS class_sfx,
			1 AS allow_polls,
			'' AS topic_ordering,
			0 AS last_topic_id,
			{$lastid} AS last_post_id,
			lastpost AS last_post_time,
			'' AS params
		FROM #__forum
		WHERE forumid > {$lastkey}
		ORDER BY forumid ASC";
		$result = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$this->parseText($row->name);
			$row->alias = OutputFilter::stringURLSafe($row->name);

			// The description of a forum is HTML, written by an administrator.
			$description = $this->toUtf8((string) $row->description);

			if (preg_match('#<[a-z/][^>]*>#i', $description))
			{
				$this->parseHTML($description);
			}

			$row->description = html_entity_decode($description, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}

		return $result;
	}

	/**
	 * Count total number of moderator columns to be exported
	 */
	public function countUserCategories_Role()
	{
		$query = "SELECT COUNT(DISTINCT m.userid, m.forumid) FROM #__moderator AS m
			INNER JOIN #__forum AS f ON f.forumid = m.forumid
			WHERE m.userid > 0";

		return $this->getCount($query);
	}

	/**
	 * Export the moderators of the forums (the super moderators, forum -1, are moderators of the profile).
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserCategories_Role($start = 0, $limit = 0)
	{
		$query = "SELECT
			m.userid AS user_id,
			m.forumid AS category_id,
			1 AS role
		FROM #__moderator AS m
		INNER JOIN #__forum AS f ON f.forumid = m.forumid
		WHERE m.userid > 0
		GROUP BY m.userid, m.forumid
		ORDER BY m.userid, m.forumid";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of all read time columns to be exported
	 */
	public function countUserCategories_Allreadtime()
	{
		// The read times of the database came in vBulletin 3.7 (option threadmarking).
		if (!$this->hasColumn('#__forumread', 'readtime'))
		{
			return false;
		}

		return $this->getCount("SELECT COUNT(*) FROM #__forumread");
	}

	/**
	 * Export all read time columns
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserCategories_Allreadtime($start = 0, $limit = 0)
	{
		$query = "SELECT
			userid AS user_id,
			forumid AS category_id,
			readtime AS allreadtime
		FROM #__forumread
		ORDER BY userid, forumid";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of category subscription columns to be exported
	 */
	public function countUserCategories_Subscribed()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__subscribeforum");
	}

	/**
	 * Export category subscription columns
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserCategories_Subscribed($start = 0, $limit = 0)
	{
		$query = "SELECT
			userid AS user_id,
			forumid AS category_id,
			1 AS subscribed
		FROM #__subscribeforum
		ORDER BY subscribeforumid";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * The last post of a thread: vBulletin 3.8 and later have thread.lastpostid.
	 */
	protected function lastPostColumn(): string
	{
		return $this->hasColumn('#__thread', 'lastpostid')
			? 't.lastpostid'
			: '(SELECT MAX(x.postid) FROM #__post AS x WHERE x.threadid = t.threadid AND x.visible = 1)';
	}

	/**
	 * Count total number of topics to be exported
	 */
	public function countTopics()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__thread");
	}

	/**
	 * Export topics
	 *
	 * A thread moved with a redirect (open 10) is a moved topic: its pollid is the thread it points to.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportTopics($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$last    = $this->lastPostColumn();
		$query   = "SELECT
			t.threadid AS id,
			t.forumid AS category_id,
			t.title AS subject,
			0 AS icon_id,
			(t.open = 0) AS locked,
			CASE t.visible WHEN 0 THEN 1 WHEN 2 THEN 2 ELSE 0 END AS hold,
			t.sticky AS ordering,
			t.replycount + 1 AS posts,
			t.views AS hits,
			t.attach AS attachments,
			IF(t.open = 10, 0, t.pollid) AS poll_id,
			IF(t.open = 10, t.pollid, 0) AS moved_id,
			t.firstpostid AS first_post_id,
			t.dateline AS first_post_time,
			t.postuserid AS first_post_userid,
			fp.pagetext AS first_post_message,
			IF(t.postuserid = 0, t.postusername, '') AS first_post_guest_name,
			lp.postid AS last_post_id,
			t.lastpost AS last_post_time,
			lp.userid AS last_post_userid,
			lp.pagetext AS last_post_message,
			IF(lp.userid = 0, lp.username, '') AS last_post_guest_name,
			'' AS params
		FROM #__thread AS t
		LEFT JOIN #__post AS fp ON fp.postid = t.firstpostid
		LEFT JOIN #__post AS lp ON lp.postid = {$last}
		WHERE t.threadid > {$lastkey}
		ORDER BY t.threadid ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			if ($row->moved_id)
			{
				// The redirect has no posts of its own.
				$row->posts         = 0;
				$row->first_post_id = $row->last_post_id = 0;
				$row->first_post_message = $row->last_post_message = '';
			}

			$row->last_post_id     = (int) $row->last_post_id ?: (int) $row->first_post_id;
			$row->last_post_userid = (int) $row->last_post_userid;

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
		return $this->getCount("SELECT COUNT(*) FROM #__post AS p INNER JOIN #__thread AS t ON t.threadid = p.threadid");
	}

	/**
	 * Export messages
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportMessages($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;

		// visible: 0 awaits moderation, 1 is shown, 2 is deleted (in a deleted thread too: Kunena's 3).
		$query  = "SELECT
			p.postid AS id,
			p.parentid AS parent,
			p.threadid AS thread,
			t.forumid AS catid,
			IF(u.userid IS NOT NULL, u.username, p.username) AS name,
			p.userid AS userid,
			u.email AS email,
			IF(p.title != '', p.title, t.title) AS subject,
			p.dateline AS time,
			p.ipaddress AS ip,
			0 AS topic_emoticon,
			(t.open = 0 AND p.postid = t.firstpostid) AS locked,
			CASE p.visible WHEN 0 THEN 1 WHEN 2 THEN 2 ELSE IF(t.visible = 2, 3, 0) END AS hold,
			IF(p.postid = t.firstpostid, t.sticky, 0) AS ordering,
			IF(p.postid = t.firstpostid, t.views, 0) AS hits,
			0 AS moved,
			IFNULL(e.userid, 0) AS modified_by,
			IFNULL(e.dateline, 0) AS modified_time,
			IFNULL(e.reason, '') AS modified_reason,
			p.pagetext AS message
		FROM #__post AS p
		INNER JOIN #__thread AS t ON t.threadid = p.threadid
		LEFT JOIN #__user AS u ON u.userid = p.userid AND p.userid > 0
		LEFT JOIN #__editlog AS e ON e.postid = p.postid
		WHERE p.postid > {$lastkey}
		ORDER BY p.postid ASC";
		$result = $this->getExportData($query, 0, $limit, 'id');

		// The names of the attachments of the batch, for their tags.
		$ids = array();

		foreach ($result as $row)
		{
			if (preg_match_all('#\[attach(?:=[^\]]*)?\]\s*(\d+)\s*\[/attach\]#i', (string) $row->message, $m))
			{
				$ids = array_merge($ids, array_map('intval', $m[1]));
			}
		}

		$names = array();

		if ($ids)
		{
			$query = 'SELECT attachmentid, filename FROM #__attachment WHERE attachmentid IN (' . implode(',', array_unique($ids)) . ')';

			foreach ($this->getExportData($query) as $attachment)
			{
				$name = (string) $attachment->filename;
				$this->parseText($name);
				$names[(int) $attachment->attachmentid] = $name;
			}
		}

		foreach ($result as &$row)
		{
			$this->parseText($row->name);
			$this->parseText($row->email);
			$this->parseText($row->subject);
			$this->parseText($row->modified_reason);
			$this->parseBBCode($row->message, $names);

			if (!$row->modified_time)
			{
				$row->modified_by = 0;
			}
		}

		return $result;
	}

	/**
	 * The polls of the threads (a redirect has the id of its thread in pollid).
	 */
	protected function pollJoin(): string
	{
		return "INNER JOIN #__thread AS t ON t.pollid = p.pollid AND t.open != 10";
	}

	/**
	 * Count total polls to be exported
	 */
	public function countPolls()
	{
		return $this->getCount("SELECT COUNT(DISTINCT p.pollid) FROM #__poll AS p {$this->pollJoin()}");
	}

	/**
	 * Export polls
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
			p.pollid AS id,
			p.question AS title,
			MIN(t.threadid) AS threadid,
			p.dateline,
			p.timeout
		FROM #__poll AS p
		{$this->pollJoin()}
		WHERE p.pollid > {$lastkey}
		GROUP BY p.pollid
		ORDER BY p.pollid ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$this->parseText($row->title);

			// The timeout of vBulletin is in days.
			$row->polltimetolive = $row->timeout > 0 ? gmdate('Y-m-d H:i:s', (int) $row->dateline + 86400 * (int) $row->timeout) : '0000-00-00 00:00:00';
			unset($row->dateline, $row->timeout);
		}

		return $result;
	}

	/**
	 * The options of the polls: vBulletin keeps them in a text, separated by |||.
	 *
	 * @return array
	 */
	protected function getPollOptions(): array
	{
		static $options = null;

		if ($options === null)
		{
			$options = array();
			$query   = "SELECT p.pollid, p.options, p.votes FROM #__poll AS p {$this->pollJoin()} GROUP BY p.pollid ORDER BY p.pollid";

			foreach ($this->getExportData($query) as $poll)
			{
				$votes = explode('|||', (string) $poll->votes);

				foreach (explode('|||', (string) $poll->options) as $i => $text)
				{
					$this->parseText($text);

					$option         = new \stdClass();
					$option->id     = 0;
					$option->pollid = (int) $poll->pollid;
					$option->text   = trim($text);
					$option->votes  = (int) ($votes[$i] ?? 0);
					$options[]      = $option;
				}
			}
		}

		return $options;
	}

	/**
	 * Count total poll options to be exported
	 */
	public function countPollsOptions()
	{
		return \count($this->getPollOptions());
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
		$result = \array_slice($this->getPollOptions(), (int) $start, $limit > 0 ? (int) $limit : null);

		return $result;
	}

	/**
	 * Count total poll users to be exported
	 */
	public function countPollsUsers()
	{
		return $this->getCount("SELECT COUNT(DISTINCT v.pollid, v.userid) FROM #__pollvote AS v
			INNER JOIN #__poll AS p ON p.pollid = v.pollid {$this->pollJoin()}
			WHERE v.userid > 0");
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
			v.pollid AS pollid,
			v.userid AS userid,
			COUNT(DISTINCT v.pollvoteid) AS votes,
			MAX(v.votedate) AS lasttime,
			0 AS lastvote
		FROM #__pollvote AS v
		INNER JOIN #__poll AS p ON p.pollid = v.pollid
		{$this->pollJoin()}
		WHERE v.userid > 0
		GROUP BY v.pollid, v.userid
		ORDER BY v.pollid, v.userid";
		$result = $this->getExportData($query, $start, $limit);

		foreach ($result as &$row)
		{
			$row->lasttime = $row->lasttime > 0 ? gmdate('Y-m-d H:i:s', (int) $row->lasttime) : '0000-00-00 00:00:00';
		}

		return $result;
	}

	/**
	 * Count total number of all read time columns to be exported
	 */
	public function countUserTopics_Allreadtime()
	{
		if (!$this->hasColumn('#__threadread', 'readtime'))
		{
			return false;
		}

		return $this->getCount("SELECT COUNT(*) FROM #__threadread AS r INNER JOIN #__thread AS t ON t.threadid = r.threadid");
	}

	/**
	 * Export mark read information for topics: the last message is the last one written before the read time.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserTopics_Allreadtime($start = 0, $limit = 0)
	{
		$query = "SELECT
			r.userid AS user_id,
			r.threadid AS topic_id,
			t.forumid AS category_id,
			IFNULL((SELECT MAX(p.postid) FROM #__post AS p WHERE p.threadid = r.threadid AND p.dateline <= r.readtime), 0) AS message_id,
			r.readtime AS time
		FROM #__threadread AS r
		INNER JOIN #__thread AS t ON t.threadid = r.threadid
		ORDER BY r.userid, r.threadid";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of topic subscription columns to be exported
	 */
	public function countUserTopics_Subscribed()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__subscribethread");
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
		$query = "SELECT
			userid AS user_id,
			threadid AS topic_id,
			1 AS subscribed
		FROM #__subscribethread
		ORDER BY subscribethreadid";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * The attachments of the posts: vBulletin 3 has them in the table attachment, vBulletin 4 has the data in filedata
	 * (shared by several attachments) and the attachments of every content type in attachment.
	 */
	protected function attachmentQuery(bool $count, int $lastkey = 0): string
	{
		if ($this->isVb4())
		{
			$type = (int) $this->ext_database->setQuery(
				"SELECT c.contenttypeid FROM #__contenttype AS c INNER JOIN #__package AS k ON k.packageid = c.packageid
				WHERE c.class = 'Post' AND k.class = 'vBForum'"
			)->loadResult();
			$from = "FROM #__attachment AS a
				INNER JOIN #__filedata AS d ON d.filedataid = a.filedataid
				INNER JOIN #__post AS p ON p.postid = a.contentid
				WHERE a.contenttypeid = {$type}";

			$fields = "a.attachmentid AS id,
				a.contentid AS mesid,
				a.userid AS userid,
				d.filesize AS size,
				a.filename AS filename_real,
				d.extension AS extension,
				a.caption AS caption,
				a.filedataid AS dataid,
				d.userid AS datauserid";
		}
		else
		{
			$from      = "FROM #__attachment AS a
				INNER JOIN #__post AS p ON p.postid = a.postid
				WHERE a.postid > 0";
			$extension = $this->hasColumn('#__attachment', 'extension') ? 'a.extension' : "''";

			$fields = "a.attachmentid AS id,
				a.postid AS mesid,
				a.userid AS userid,
				a.filesize AS size,
				a.filename AS filename_real,
				{$extension} AS extension,
				'' AS caption,
				a.attachmentid AS dataid,
				a.userid AS datauserid";
		}

		if ($count)
		{
			return "SELECT COUNT(*) {$from}";
		}

		return "SELECT {$fields} {$from} AND a.attachmentid > {$lastkey} ORDER BY a.attachmentid ASC";
	}

	/**
	 * Count total number of attachments to be exported
	 */
	public function countAttachments()
	{
		return $this->getCount($this->attachmentQuery(true));
	}

	/**
	 * Export attachments in messages
	 *
	 * The files are in the database (setting attachfile 0: written into the temporary folder for the import), or in
	 * attachpath/<userid>/<id>.attach (attachfile 1) or attachpath/<the digits of the userid>/<id>.attach (attachfile 2).
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last migrated id.
	 *
	 * @return array
	 */
	public function &exportAttachments($start = 0, $limit = 0, $lastkey = 0)
	{
		$result     = $this->getExportData($this->attachmentQuery(false, (int) $lastkey), 0, $limit, 'id');
		$attachfile = (int) $this->setting('attachfile', 0);
		$attachpath = $this->localPath((string) $this->setting('attachpath', 'attachments'));
		$vb4        = $this->isVb4();

		foreach ($result as &$row)
		{
			$this->parseText($row->filename_real);
			$this->parseText($row->caption);

			$extension = strtolower((string) ($row->extension ?: pathinfo((string) $row->filename_real, PATHINFO_EXTENSION)));

			$row->hash          = null;
			$row->folder        = 'vbulletin';
			$row->filetype      = self::MIMETYPES[$extension] ?? ($extension !== '' ? $extension : 'application/octet-stream');
			$row->filename      = $row->id . '_' . preg_replace('/[^\w.\-]+/u', '_', (string) $row->filename_real);
			$row->copypath      = '';
			$row->copypaththumb = '';

			if ($attachfile)
			{
				$folder = $attachfile === 2 ? implode('/', str_split((string) (int) $row->datauserid)) : (string) (int) $row->datauserid;

				$row->copypath      = "{$attachpath}/{$folder}/{$row->dataid}.attach";
				$row->copypaththumb = "{$attachpath}/{$folder}/{$row->dataid}.thumb";
			}
			else
			{
				$query = $vb4
					? 'SELECT filedata, thumbnail FROM #__filedata WHERE filedataid = ' . (int) $row->dataid
					: 'SELECT filedata, thumbnail FROM #__attachment WHERE attachmentid = ' . (int) $row->dataid;
				$data  = $this->ext_database->setQuery($query)->loadObject();

				if ($data)
				{
					$row->copypath      = $this->tempFile("{$row->id}.attach", $data->filedata);
					$row->copypaththumb = $this->tempFile("{$row->id}.thumb", $data->thumbnail);
				}
			}

			unset($row->extension, $row->dataid, $row->datauserid);
		}

		return $result;
	}

	/**
	 * Count total number of avatar galleries to be exported
	 */
	public function countAvatarGalleries()
	{
		return \count($this->getAvatarGalleries());
	}

	/**
	 * Export avatar galleries
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportAvatarGalleries($start = 0, $limit = 0)
	{
		$galleries = \array_slice($this->getAvatarGalleries(), (int) $start, $limit > 0 ? (int) $limit : null);

		return $galleries;
	}

	/**
	 * The folders of the avatars of the gallery (the table avatar), by their name.
	 *
	 * @return array (folder=>full path, ...)
	 */
	protected function &getAvatarGalleries()
	{
		static $galleries = null;

		if ($galleries === null)
		{
			$galleries = array();

			foreach ($this->getExportData("SELECT DISTINCT avatarpath FROM #__avatar ORDER BY avatarpath") as $row)
			{
				$path = trim(str_replace('\\', '/', (string) $row->avatarpath), '/');

				if ($path === '' || preg_match('#^[a-z]+://#i', $path) || \dirname($path) === '.')
				{
					continue;
				}

				$folder = basename(\dirname($path));
				$full   = $this->localPath(\dirname($path));

				if (!isset($galleries[$folder]) && is_dir($full))
				{
					$galleries[$folder] = $full;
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

		// vBulletin stores the times in UTC.
		$config['timedelta'] = 0;
		$config['id']        = 1;

		$title = $this->setting('bbtitle');
		$this->parseText($title);
		$config['board_title']     = $title;
		$config['email']           = $this->setting('webmasteremail');
		$config['board_offline']   = $this->setting('bbactive') === null ? null : (int) !$this->setting('bbactive');
		$config['offline_message'] = $this->setting('bbclosedreason');
		$config['threads_per_page']  = $this->setting('maxthreads');
		$config['messages_per_page'] = $this->setting('maxposts');
		$config['floodprotection']   = $this->setting('floodchecktime');
		$config['maxsig']            = $this->setting('sigmax');
		$config['showwhoisonline']   = $this->setting('WOLenable');
		$config['fbdefaultpage']     = 'categories';

		$result = array('1' => $config);

		return $result;
	}
}
