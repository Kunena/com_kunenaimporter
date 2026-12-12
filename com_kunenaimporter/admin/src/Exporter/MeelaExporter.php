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
use Joomla\CMS\Language\Text;

/**
 * Meela / Kunena 4.0 - 5.x Exporter Class
 *
 * Meela (https://meela.joomlaworks.net/) is the continuation of Kunena 5.2 for Joomla 3: the same component (com_kunena) and
 * the same tables (#__kunena_*) as Kunena 5. Kunena 8 has tables with the same names, so the forum cannot be read in the
 * database of this site: it is read on its own Joomla 3 site (the folder of that site, whose configuration.php gives the
 * database). The installer of Kunena 8 upgrades only Kunena 6.4 and later, so Kunena 4.0 and 5.x come this way too.
 *
 * The Joomla users of the old site become users of this site (the user mapping of the importer), with the hash of their
 * Joomla 3 password (meela::<hash>), which the authentication plugin of the importer checks at their first login.
 *
 * Not exported: the tables of Meela's Baldrick AI assistant (#__kunena_baldrick_*), the ratings (#__kunena_rate), the logs,
 * the aliases of the categories other than their own alias, the view levels of the old site, and thank-yous and bans as long
 * as the importer has no option for them (countThankyou / countUsersBanned are ready for one).
 */
class MeelaExporter extends Exporter
{
	/**
	 * Extension name
	 *
	 * @var string
	 */
	public $extname = 'meela';

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = 'Meela / Kunena 4-5';

	/**
	 * External application: a Joomla 3 site of its own.
	 *
	 * @var bool
	 */
	public $external = true;

	/**
	 * Minimum required version: Kunena 4.0, whose tables are those of Kunena 5 but for a few columns.
	 *
	 * @var string or null
	 */
	protected $versionmin = '4.0.0';

	/**
	 * Maximum accepted version: every Kunena 5 and Meela 5. Kunena 6 and later upgrade in place; a Meela 6 was not tested.
	 *
	 * @var string or null
	 */
	protected $versionmax = '5.99.999';

	/** The settings of the configuration.php of the Joomla 3 site (class JConfig). */
	protected $dbconfig = null;

	/**
	 * The columns of the tables of the forum which were read, by table.
	 *
	 * @var array
	 */
	protected $columns = [];

	/** The manifest of com_kunena of the old site (manifest_cache of #__extensions), decoded. */
	protected $manifest = null;

	/**
	 * The database drivers of Joomla 3 which are MySQL or MariaDB.
	 */
	protected const DBTYPES = ['mysql', 'mysqli', 'pdomysql'];

	/**
	 * The social networks of a profile of Kunena 5 (its columns) and their key in the socials of Kunena 8. The others (Skype,
	 * Google+, ICQ, AIM, Yahoo, Bebo, Delicious, FriendFeed) are not in Kunena 8.
	 */
	protected const SOCIALS = [
		'twitter' => 'x_social', 'facebook' => 'facebook', 'myspace' => 'myspace', 'linkedin' => 'linkedin',
		'linkedin_company' => 'linkedin_company', 'digg' => 'digg', 'microsoft' => 'microsoft', 'blogspot' => 'blogspot',
		'flickr' => 'flickr', 'instagram' => 'instagram', 'qqsocial' => 'qqsocial', 'qq' => 'qqsocial', 'qzone' => 'qzone',
		'weibo' => 'weibo', 'wechat' => 'wechat', 'vk' => 'vk', 'telegram' => 'telegram', 'apple' => 'apple',
		'whatsapp' => 'whatsapp', 'youtube' => 'youtube', 'ok' => 'ok',
	];

	/**
	 * Settings of Kunena 5 which are not imported: the template (Kunena 8 has others), the menu items and the debug mode of the
	 * old site.
	 */
	protected const CONFIG_SKIP = ['id', 'template', 'debug', 'activemenuitem', 'mainmenu_id', 'home_id', 'index_id', 'moderators_id',
		'topiclist_id', 'misc_id', 'profile_id', 'search_id'];

	/**
	 * The folder of a Joomla 3 site with Kunena: its configuration.php, the libraries of Joomla 3 (libraries/cms is not in
	 * Joomla 4 and later, so this site itself is never found) and the component.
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

		if (!$path || !is_file("{$path}/configuration.php") || !is_dir("{$path}/libraries/cms")
			|| !is_dir("{$path}/administrator/components/com_kunena"))
		{
			return false;
		}

		return true;
	}

	/**
	 * Get database object: the database of the Joomla 3 site, with its prefix.
	 */
	public function getDatabase()
	{
		$config = $this->getDBConfig();

		if (!$config || !isset($config['db']))
		{
			return null;
		}

		$type = strtolower((string) ($config['dbtype'] ?? 'mysqli'));

		// Joomla 3 also runs on PostgreSQL and SQL Server, and Meela on PostgreSQL and SQLite: the export reads MySQL only.
		if (!\in_array($type, self::DBTYPES, true))
		{
			throw new \RuntimeException(Text::sprintf('COM_KUNENAIMPORTER_MEELA_ERROR_DBTYPE', $type));
		}

		$options = $this->getConnectOptions($config);

		if ($this->isThisSite($options))
		{
			throw new \RuntimeException(Text::_('COM_KUNENAIMPORTER_MEELA_ERROR_SAME_SITE'));
		}

		return $this->connect($options);
	}

	/**
	 * The options of the connection to the database of the Joomla 3 site. Its host can have a port or a socket
	 * (localhost:3307), which the driver reads.
	 *
	 * @param array $config The settings of configuration.php.
	 */
	protected function getConnectOptions(array $config): array
	{
		$options = [
			// The mysqli driver reads every MySQL database of Joomla 3 (mysql, mysqli and pdomysql).
			'driver'   => \extension_loaded('mysqli') ? 'mysqli' : 'mysql',
			'host'     => (string) ($config['host'] ?? 'localhost'),
			'user'     => (string) ($config['user'] ?? ''),
			'password' => (string) ($config['password'] ?? ''),
			'database' => (string) ($config['db'] ?? ''),
			'prefix'   => (string) ($config['dbprefix'] ?? 'jos_'),
		];

		// Joomla 3.10 can connect with TLS.
		if (!empty($config['dbencryption']))
		{
			$options['ssl'] = [
				'enable'             => true,
				'verify_server_cert' => !empty($config['dbsslverifyservercert']),
			];

			foreach (['dbsslkey' => 'key', 'dbsslcert' => 'cert', 'dbsslca' => 'ca', 'dbsslcipher' => 'cipher'] as $name => $option)
			{
				if (!empty($config[$name]))
				{
					$options['ssl'][$option] = (string) $config[$name];
				}
			}
		}

		return $options;
	}

	/**
	 * Whether the settings name the tables of this site (the same database and prefix): its #__kunena_* tables are those of
	 * Kunena 8.
	 */
	protected function isThisSite(array $options): bool
	{
		try
		{
			$app = Factory::getApplication();
		}
		catch (\Exception $e)
		{
			return false;
		}

		$host = static fn (string $host): string => strtolower(preg_replace('#^(127\.0\.0\.1|::1)$#', 'localhost', trim($host)));

		return $options['database'] === (string) $app->get('db') && $options['prefix'] === (string) $app->get('dbprefix')
			&& $host($options['host']) === $host((string) $app->get('host'));
	}

	/**
	 * Get database settings: the properties of class JConfig in configuration.php.
	 */
	protected function &getDBConfig()
	{
		if (!$this->dbconfig)
		{
			$this->dbconfig = $this->readJConfig("{$this->basepath}/configuration.php");
		}

		return $this->dbconfig;
	}

	/**
	 * The properties of class JConfig of the configuration.php of Joomla, read without running the file: only the properties
	 * whose value is a literal (a string, a number, true, false or null).
	 *
	 * @param string $file The file.
	 *
	 * @return array<string, string|int|float|bool|null>  The values by the name of the property.
	 */
	protected function readJConfig(string $file): array
	{
		if (!is_file($file) || !\is_string($code = file_get_contents($file)))
		{
			return [];
		}

		$tokens = array_values(array_filter(
			token_get_all($code),
			static fn ($token) => !\is_array($token) || !\in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
		));
		$count  = \count($tokens);
		$vars   = [];

		// The body of the class: from the { after "class JConfig" to its closing }.
		for ($i = 0; $i < $count; $i++)
		{
			if (\is_array($tokens[$i]) && $tokens[$i][0] === T_CLASS && \is_array($tokens[$i + 1] ?? null)
				&& $tokens[$i + 1][0] === T_STRING && strcasecmp($tokens[$i + 1][1], 'JConfig') === 0)
			{
				break;
			}
		}

		for (; $i < $count && $tokens[$i] !== '{'; $i++)
		{
		}

		$depth = 0;

		for (; $i < $count; $i++)
		{
			$token = $tokens[$i];

			if ($token === '{' || (\is_array($token) && \in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)))
			{
				$depth++;
			}
			elseif ($token === '}')
			{
				if (--$depth === 0)
				{
					break;
				}
			}

			// A property of the class: public $host = 'localhost';
			if ($depth !== 1 || !\is_array($token) || $token[0] !== T_VARIABLE || ($tokens[$i + 1] ?? null) !== '=')
			{
				continue;
			}

			$previous = $tokens[$i - 1] ?? null;

			if (!\is_array($previous) || !\in_array($previous[0], [T_PUBLIC, T_VAR], true))
			{
				continue;
			}

			$j     = $i + 2;
			$minus = ($tokens[$j] ?? null) === '-';
			$j    += $minus ? 1 : 0;
			$value = $this->literal($tokens[$j] ?? null, $isLiteral);

			if (!$isLiteral || ($tokens[$j + 1] ?? null) !== ';' || ($minus && !\is_int($value) && !\is_float($value)))
			{
				continue;
			}

			$vars[substr($token[1], 1)] = $minus ? -$value : $value;
		}

		return $vars;
	}

	/**
	 * The value of a literal token: a string, a number, true, false or null.
	 *
	 * @param mixed $token     The token.
	 * @param bool  $isLiteral Set to whether the token is a literal.
	 */
	protected function literal($token, &$isLiteral = false)
	{
		$isLiteral = true;

		if (\is_array($token))
		{
			switch ($token[0])
			{
				case T_CONSTANT_ENCAPSED_STRING:
					$string = substr($token[1], 1, -1);

					return $token[1][0] === "'" ? strtr($string, ["\\'" => "'", '\\\\' => '\\']) : stripcslashes($string);
				case T_LNUMBER:
					return \intval($token[1], 0);
				case T_DNUMBER:
					return (float) $token[1];
				case T_STRING:
					$constant = strtolower($token[1]);

					if (\in_array($constant, ['true', 'false', 'null'], true))
					{
						return $constant === 'null' ? null : $constant === 'true';
					}
			}
		}

		$isLiteral = false;

		return null;
	}

	/**
	 * The manifest of com_kunena on the old site (the manifest_cache of #__extensions).
	 */
	protected function getManifest(): array
	{
		if ($this->manifest === null)
		{
			$this->manifest = [];

			try
			{
				$query = "SELECT manifest_cache FROM #__extensions WHERE type='component' AND element='com_kunena' ORDER BY extension_id DESC LIMIT 1";
				$this->ext_database->setQuery($query);
				$manifest = json_decode((string) $this->ext_database->loadResult(), true);

				$this->manifest = \is_array($manifest) ? $manifest : [];
			}
			catch (\RuntimeException $e)
			{
			}
		}

		return $this->manifest;
	}

	/**
	 * Get component version: the manifest of com_kunena (#__extensions), else the version which the installer of Kunena wrote
	 * last (#__kunena_version), else the manifest file of the old site.
	 */
	public function getVersion()
	{
		$version = (string) ($this->getManifest()['version'] ?? '');

		if ($version === '' && $this->hasTable('#__kunena_version'))
		{
			try
			{
				$this->ext_database->setQuery("SELECT version FROM #__kunena_version ORDER BY id DESC LIMIT 1");
				$version = (string) $this->ext_database->loadResult();
			}
			catch (\RuntimeException $e)
			{
				$version = '';
			}
		}

		$file = "{$this->basepath}/administrator/components/com_kunena/kunena.xml";

		if ($version === '' && is_file($file))
		{
			$xml     = @simplexml_load_file($file, 'SimpleXMLElement', LIBXML_NONET);
			$version = $xml ? (string) $xml->version : '';
		}

		// A build of the repository has no version.
		return preg_match('#^\d+\.\d+#', $version) ? $version : false;
	}

	/**
	 * Whether the forum is Meela (Kunena Fork up to 5.4): its author is JoomlaWorks, Kunena itself ended with 5.2.14, and the
	 * tables of its AI assistant Baldrick are only in Meela.
	 */
	public function isMeela(): bool
	{
		$manifest = $this->getManifest();
		$version  = (string) ($manifest['version'] ?? '');

		return stripos((string) ($manifest['author'] ?? ''), 'JoomlaWorks') !== false
			|| ($version !== '' && version_compare($version, '5.3.0', '>='))
			|| $this->hasTable('#__kunena_baldrick_queue');
	}

	/**
	 * Full detection: the tables of the forum are those of Kunena 4 and 5 (Kunena 6 renamed columns of them).
	 *
	 * @return bool
	 */
	public function detect()
	{
		if (!parent::detect())
		{
			return false;
		}

		$this->addMessage('COM_KUNENAIMPORTER_MEELA_DETECT_PRODUCT', ($this->isMeela() ? 'Meela' : 'Kunena') . ' ' . $this->version, true);

		if (!$this->hasColumn('#__kunena_categories', 'parent_id') || !$this->hasColumn('#__kunena_messages', 'thread')
			|| !$this->hasColumn('#__kunena_users', 'userid'))
		{
			$this->setError(Text::_('COM_KUNENAIMPORTER_MEELA_ERROR_SCHEMA'));
			$this->addMessage('COM_KUNENAIMPORTER_DETECT_DATABASE', Text::_('COM_KUNENAIMPORTER_MEELA_ERROR_SCHEMA'), false);

			return false;
		}

		return true;
	}

	/**
	 * Whether a column is in a table of the forum: Kunena 4.0 and 5 differ in a few.
	 */
	protected function hasColumn(string $table, string $column): bool
	{
		return isset($this->getColumns($table)[$column]);
	}

	protected function hasTable(string $table): bool
	{
		return (bool) $this->getColumns($table);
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
				$this->columns[$table] = [];
			}
		}

		return $this->columns[$table];
	}

	/**
	 * The configuration of Kunena 5: the JSON of #__kunena_configuration.
	 *
	 * @return array<string, mixed>
	 */
	public function &getConfig()
	{
		if (empty($this->config))
		{
			$this->config = [];

			try
			{
				$this->ext_database->setQuery("SELECT params FROM #__kunena_configuration WHERE id=1");
				$params = json_decode((string) $this->ext_database->loadResult(), true);

				$this->config = \is_array($params) ? $params : [];
			}
			catch (\RuntimeException $e)
			{
			}
		}

		return $this->config;
	}

	/**
	 * Remove htmlentities, addslashes etc
	 *
	 * Kunena 5 stores the text which the user wrote (it escapes it on the page): nothing to do.
	 *
	 * @param string $s String
	 */
	protected function parseText(&$s)
	{
	}

	/**
	 * Convert BBCode to Kunena BBCode
	 *
	 * The BBCode of Kunena 5 is the one of Kunena 8, but for its quotes.
	 *
	 * @param string $s String
	 */
	protected function parseBBCode(&$s)
	{
		$s = self::convertQuotes((string) $s);
	}

	/**
	 * The quotes of Kunena 4 and 5 in the form of Kunena 8, [quote="Name post=123"]: [quote="Name post=123 userid=45"] (a
	 * quote of a message), [quote="Name" post=123] (a quote of the first message of a topic). The id of the user is the one of
	 * the old site, which is another user here: it is left out (Kunena 8 names the author of the quoted message). The messages
	 * keep their id.
	 */
	public static function convertQuotes(string $s): string
	{
		if (stripos($s, '[quote=') === false)
		{
			return $s;
		}

		return preg_replace_callback(
			'#\[quote=([^\]]*)\]#iu',
			static function (array $m): string
			{
				$attributes = $m[1];

				if (!preg_match('#\b(?:post|userid)=\d+#i', $attributes))
				{
					return $m[0];
				}

				$post = preg_match('#\bpost=(\d+)#i', $attributes, $p) ? (int) $p[1] : 0;
				$name = trim(preg_replace('#\s*\b(?:post|userid)=\d+#i', '', $attributes));

				if (\strlen($name) >= 2 && $name[0] === '"' && str_ends_with($name, '"'))
				{
					$name = substr($name, 1, -1);
				}

				$name = trim(str_replace(['"', '[', ']'], '', $name));

				if ($name === '' && !$post)
				{
					return '[quote]';
				}

				return '[quote="' . $name . ($post ? " post={$post}" : '') . '"]';
			},
			$s
		) ?? $s;
	}

	/**
	 * Map Joomla user to external user: the user of the old site with the same username.
	 *
	 * @param object $joomlauser StdClass(id, username, email)
	 *
	 * @return int External user ID
	 */
	public function mapJoomlaUser($joomlauser)
	{
		$query = "SELECT id FROM #__users WHERE username={$this->ext_database->quote($joomlauser->username)}";
		$this->ext_database->setQuery($query);

		return (int) $this->ext_database->loadResult();
	}

	/**
	 * Count total number of user groups to be exported: the groups of the old site which are not the groups of a new Joomla
	 * (1 to 9).
	 */
	public function countUserGroups()
	{
		$query = "SELECT COUNT(*) FROM #__usergroups WHERE id>9";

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
				id AS id,
				2 AS parent_id,
				null AS lft,
				null AS rgt,
				title AS title
			FROM #__usergroups
			WHERE id>9 AND id>{$lastkey}
			ORDER BY id ASC";

		return $this->getExportData($query, 0, $limit, 'id');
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
	 * Export users: the Joomla users of the old site.
	 *
	 * The password is written as meela::<hash>: the hash of Joomla 3 (bcrypt, argon2, md5:salt, {SHA256} or phpass). The
	 * user type is the highest group of Joomla which the user is in; a Super User of the old site is an Administrator here.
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
		$query   = "SELECT
			u.id AS extid,
			u.username AS extusername,
			u.name AS name,
			u.username AS username,
			u.email AS email,
			u.password AS password,
			(SELECT MAX(CASE m.group_id WHEN 8 THEN 7 WHEN 7 THEN 7 WHEN 6 THEN 6 WHEN 5 THEN 5 WHEN 4 THEN 4 WHEN 3 THEN 3 ELSE 2 END)
				FROM #__user_usergroup_map AS m WHERE m.user_id=u.id) AS grouplevel,
			u.block AS block,
			u.sendEmail AS sendEmail,
			u.registerDate AS registerDate,
			u.lastvisitDate AS lastvisitDate,
			u.activation AS activation,
			u.params AS params
		FROM #__users AS u
		WHERE u.id>{$lastkey}
		ORDER BY u.id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'extid');
		$types   = [7 => 'Administrator', 6 => 'Manager', 5 => 'Publisher', 4 => 'Editor', 3 => 'Author'];

		foreach ($result as &$row)
		{
			$row->password = (string) $row->password !== '' ? 'meela::' . $row->password : '';
			$row->usertype = $types[(int) $row->grouplevel] ?? 'Registered';
			$row->params   = (string) $row->params !== '' ? $row->params : null;

			unset($row->grouplevel);
		}

		return $result;
	}

	/**
	 * Count total number of user profiles to be exported: the profiles of the users who are still on the old site.
	 */
	public function countUserProfile()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_users AS ku INNER JOIN #__users AS u ON u.id=ku.userid";

		return $this->getCount($query);
	}

	/**
	 * Export user profiles: the columns of Kunena 5, the social networks in the socials of Kunena 8.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id
	 *
	 * @return array
	 */
	public function &exportUserProfile($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$query   = "SELECT ku.*
		FROM #__kunena_users AS ku
		INNER JOIN #__users AS u ON u.id=ku.userid
		WHERE ku.userid>{$lastkey}
		ORDER BY ku.userid ASC";
		$rows    = $this->getExportData($query, 0, $limit, 'userid');
		$result  = [];
		$fields  = ['userid', 'status', 'status_text', 'view', 'signature', 'moderator', 'banned', 'ordering', 'posts', 'avatar',
			'timestamp', 'karma', 'group_id', 'uhits', 'personalText', 'gender', 'birthdate', 'location', 'websitename', 'websiteurl',
			'rank', 'hideEmail', 'showOnline', 'canSubscribe', 'userListtime', 'thankyou', 'ip'];

		foreach ($rows as $key => $source)
		{
			$row = new \stdClass();

			foreach ($fields as $field)
			{
				if (property_exists($source, $field))
				{
					$row->$field = $source->$field;
				}
			}

			// The default of status_text in Kunena 5 is "0".
			if (isset($row->status_text) && (string) $row->status_text === '0')
			{
				$row->status_text = '';
			}

			// Kunena 5: no ban (null), banned for ever (the null date of the database) or until a date. Kunena 8 writes the end of
			// a ban for ever as 9999-12-31 23:59:59.
			$banned = (string) ($row->banned ?? '');

			if ($banned === '' || $banned === '1000-01-01 00:00:00')
			{
				$row->banned = null;
			}
			elseif (str_starts_with($banned, '0000-00-00') || str_starts_with($banned, '0001-01-01'))
			{
				$row->banned = '9999-12-31 23:59:59';
			}

			// Kunena 5 has 0001-01-01 for no birthdate, Kunena 8 1000-01-01.
			$birthdate      = (string) ($row->birthdate ?? '');
			$row->birthdate = preg_match('#^\d{4}-\d{2}-\d{2}#', $birthdate) && $birthdate >= '1000-01-02' ? substr($birthdate, 0, 10) : '1000-01-01';

			$socials = [];

			foreach (self::SOCIALS as $column => $social)
			{
				$value = trim((string) ($source->$column ?? ''));

				if ($value !== '' && !isset($socials[$social]))
				{
					$socials[$social] = $value;
				}
			}

			$row->socials = $socials ? json_encode($socials, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;

			$this->convertAvatar($row);
			$this->parseBBCode($row->signature);

			$result[$key] = $row;
		}

		return $result;
	}

	/**
	 * The avatar of a profile: a file of media/kunena/avatars of the old site (users/..., gallery/...), which is copied to the
	 * same place. An address (Kunena 5 has none, an integration may) or a file which is not there is left out.
	 */
	protected function convertAvatar(object $row): void
	{
		$avatar = str_replace('\\', '/', trim((string) ($row->avatar ?? '')));
		$path   = "{$this->basepath}/media/kunena/avatars/{$avatar}";

		if ($avatar === '' || preg_match('#^[a-z][a-z0-9+.-]*:|^/#i', $avatar) || preg_match('#(^|/)\.\.(/|$)#', $avatar) || !is_file($path))
		{
			$row->avatar = '';

			return;
		}

		$row->avatar   = $avatar;
		$row->copypath = $path;
	}

	/**
	 * Count total number of ranks to be exported
	 */
	public function countRanks()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_ranks";

		return $this->getCount($query);
	}

	/**
	 * Export ranks: they keep their id (the rank of a profile).
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportRanks($start = 0, $limit = 0)
	{
		$query    = "SELECT
			rank_id,
			rank_title,
			rank_min,
			rank_special,
			rank_image
		FROM #__kunena_ranks
		ORDER BY rank_id ASC";
		$result   = $this->getExportData($query, $start, $limit);
		$config   = $this->getConfig();
		$template = preg_replace('#[^\w\-]#', '', (string) ($config['template'] ?? ''));

		foreach ($result as $rank)
		{
			$image            = basename(str_replace('\\', '/', (string) $rank->rank_image));
			$rank->rank_image = $image;

			if ($image === '' || $image === '.' || $image === '..')
			{
				continue;
			}

			// The image of a rank is in media/kunena/ranks, or in the template of Kunena 5.
			foreach (["{$this->basepath}/media/kunena/ranks/{$image}", "{$this->basepath}/components/com_kunena/template/{$template}/media/ranks/{$image}"] as $path)
			{
				if (($template !== '' || str_contains($path, '/media/kunena/')) && is_file($path))
				{
					$rank->copypath = $path;
					break;
				}
			}
		}

		return $result;
	}

	/**
	 * Count total number of smilies to be exported
	 */
	public function countSmilies()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_smileys";

		return $this->getCount($query);
	}

	/**
	 * Export smilies (the images of Kunena 5 are in media/kunena/emoticons, as in Kunena 8).
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportSmilies($start = 0, $limit = 0)
	{
		$query  = "SELECT
			id,
			code,
			location,
			emoticonbar
		FROM #__kunena_smileys
		ORDER BY id ASC";
		$result = $this->getExportData($query, $start, $limit);

		foreach ($result as $smiley)
		{
			$file = basename(str_replace('\\', '/', (string) $smiley->location));

			if ($file !== '' && is_file("{$this->basepath}/media/kunena/emoticons/{$file}"))
			{
				$smiley->copypath = "{$this->basepath}/media/kunena/emoticons/{$file}";
			}
		}

		return $result;
	}

	/**
	 * Count total number of sessions to be exported
	 */
	public function countSessions()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_sessions";

		return $this->getCount($query);
	}

	/**
	 * Export user session information. The categories which the user could read (allowed) are those of the old site: Kunena 8
	 * finds them again.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportSessions($start = 0, $limit = 0)
	{
		$query = "SELECT
			userid,
			NULL AS allowed,
			lasttime,
			readtopics,
			currvisit
		FROM #__kunena_sessions
		ORDER BY userid";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of categories to be exported
	 */
	public function countCategories()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_categories";

		return $this->getCount($query);
	}

	/**
	 * Export categories: the columns of Kunena 5 (Kunena 8 renamed some of them, which the importer knows).
	 *
	 * The access of a category names a view level or a group of the old site. The view levels and groups of a new Joomla (levels
	 * 1 to 6, groups 1 to 9) are those of this site; another one (made on the old site) is not, so the category is for the
	 * Super Users until the administrator chooses its access again, as is a category of an access of a plugin (Community
	 * Builder, JomSocial).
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
		$query   = "SELECT c.*
		FROM #__kunena_categories AS c
		WHERE c.id>{$lastkey}
		ORDER BY c.id ASC";
		$rows    = $this->getExportData($query, 0, $limit, 'id');
		$result  = [];
		$fields  = ['id', 'parent_id', 'name', 'alias', 'icon', 'icon_id', 'locked', 'accesstype', 'access', 'pub_access', 'pub_recurse',
			'admin_access', 'admin_recurse', 'ordering', 'published', 'channels', 'review', 'allow_anonymous', 'post_anonymous', 'hits',
			'description', 'headerdesc', 'topictemplate', 'class_sfx', 'allow_polls', 'topic_ordering', 'iconset', 'numTopics', 'numPosts',
			'last_topic_id', 'last_post_id', 'last_post_time', 'params', 'allow_ratings'];

		foreach ($rows as $key => $source)
		{
			$row = new \stdClass();

			foreach ($fields as $field)
			{
				if (property_exists($source, $field))
				{
					$row->$field = $source->$field;
				}
			}

			$row->checked_out      = 0;
			$row->checked_out_time = null;

			switch ((string) $row->accesstype)
			{
				case 'joomla.level':
					// Levels of a new Joomla: 1 Public, 2 Registered, 3 Special, 5 Guest, 6 Super Users.
					if (!\in_array((int) $row->access, [1, 2, 3, 5, 6], true))
					{
						$row->access = 6;
					}
					break;
				case 'joomla.group':
					// The groups of a new Joomla: 1 to 9 (8 Super Users). No group (0) for the moderators stays.
					foreach (['pub_access', 'admin_access'] as $field)
					{
						if ((int) $row->$field > 9)
						{
							$row->$field = 8;
						}
					}
					break;
				default:
					$row->accesstype = 'joomla.level';
					$row->access     = 6;
			}

			$this->parseBBCode($row->description);
			$this->parseBBCode($row->headerdesc);

			$result[$key] = $row;
		}

		return $result;
	}

	/**
	 * Count total number of moderator columns to be exported: the moderators of a category, and the global moderators (category
	 * 0).
	 */
	public function countUserCategories_Role()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_user_categories WHERE role>0";

		return $this->getCount($query);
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
		$query = "SELECT
			user_id,
			category_id,
			role
		FROM #__kunena_user_categories
		WHERE role>0
		ORDER BY user_id, category_id";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of all read time columns to be exported
	 */
	public function countUserCategories_Allreadtime()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_user_categories WHERE allreadtime>0";

		return $this->getCount($query);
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
			user_id,
			category_id,
			allreadtime
		FROM #__kunena_user_categories
		WHERE allreadtime>0
		ORDER BY user_id, category_id";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of category subscription columns to be exported
	 */
	public function countUserCategories_Subscribed()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_user_categories WHERE subscribed>0";

		return $this->getCount($query);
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
			user_id,
			category_id,
			subscribed
		FROM #__kunena_user_categories
		WHERE subscribed>0
		ORDER BY user_id, category_id";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of topics to be exported
	 */
	public function countTopics()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_topics";

		return $this->getCount($query);
	}

	/**
	 * Export topics: every column of Kunena 5, the moved topics (moved_id) and the unapproved and deleted topics (hold) too.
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
		$query   = "SELECT t.*
		FROM #__kunena_topics AS t
		WHERE t.id>{$lastkey}
		ORDER BY t.id ASC";
		$rows    = $this->getExportData($query, 0, $limit, 'id');
		$result  = [];
		$fields  = ['id', 'category_id', 'subject', 'icon_id', 'label_id', 'locked', 'hold', 'ordering', 'posts', 'hits', 'attachments',
			'poll_id', 'moved_id', 'first_post_id', 'first_post_time', 'first_post_userid', 'first_post_message', 'first_post_guest_name',
			'last_post_id', 'last_post_time', 'last_post_userid', 'last_post_message', 'last_post_guest_name', 'rating', 'params'];

		foreach ($rows as $key => $source)
		{
			$row = new \stdClass();

			foreach ($fields as $field)
			{
				if (property_exists($source, $field))
				{
					$row->$field = $source->$field;
				}
			}

			$this->parseBBCode($row->first_post_message);
			$this->parseBBCode($row->last_post_message);

			$result[$key] = $row;
		}

		return $result;
	}

	/**
	 * Count total number of messages to be exported
	 */
	public function countMessages()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_messages";

		return $this->getCount($query);
	}

	/**
	 * Export messages, with their text (#__kunena_messages_text).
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
			m.id,
			m.parent,
			m.thread,
			m.catid,
			m.name,
			m.userid,
			m.email,
			m.subject,
			m.time,
			m.ip,
			m.topic_emoticon,
			m.locked,
			m.hold,
			m.ordering,
			m.hits,
			m.moved,
			m.modified_by,
			m.modified_time,
			m.modified_reason,
			t.message
		FROM #__kunena_messages AS m
		LEFT JOIN #__kunena_messages_text AS t ON t.mesid=m.id
		WHERE m.id>{$lastkey}
		ORDER BY m.id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$row->message = (string) $row->message;
			$this->parseBBCode($row->message);
		}

		return $result;
	}

	/**
	 * Count total polls to be exported
	 */
	public function countPolls()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_polls";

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
		$query   = "SELECT
			id,
			title,
			threadid,
			polltimetolive
		FROM #__kunena_polls
		WHERE id>{$lastkey}
		ORDER BY id ASC";

		return $this->getExportData($query, 0, $limit, 'id');
	}

	/**
	 * Count total poll options to be exported
	 */
	public function countPollsOptions()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_polls_options";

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
		$query = "SELECT
			id,
			pollid,
			text,
			votes
		FROM #__kunena_polls_options
		ORDER BY id ASC";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total poll users to be exported
	 */
	public function countPollsUsers()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_polls_users";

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
		$query = "SELECT
			pollid,
			userid,
			votes,
			lasttime,
			lastvote
		FROM #__kunena_polls_users
		ORDER BY pollid, userid";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of read marks of topics to be exported
	 */
	public function countUserTopics_Allreadtime()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_user_read";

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
		$query = "SELECT
			user_id,
			topic_id,
			category_id,
			message_id,
			time
		FROM #__kunena_user_read
		ORDER BY user_id, topic_id";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of topic subscriptions to be exported
	 */
	public function countUserTopics_Subscribed()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_user_topics WHERE subscribed>0";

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
		$query = "SELECT
			user_id,
			topic_id,
			subscribed
		FROM #__kunena_user_topics
		WHERE subscribed>0
		ORDER BY user_id, topic_id";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of favorites to be exported
	 */
	public function countFavorites()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_user_topics WHERE favorite>0";

		return $this->getCount($query);
	}

	/**
	 * Export favorites: the favorite topics of the users (#__kunena_user_topics.favorite).
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportFavorites($start = 0, $limit = 0)
	{
		$query = "SELECT
			topic_id AS thread,
			user_id AS userid
		FROM #__kunena_user_topics
		WHERE favorite>0
		ORDER BY user_id, topic_id";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of attachments to be exported: the attachments of messages (an upload which was never posted has
	 * no message).
	 */
	public function countAttachments()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_attachments WHERE mesid>0";

		return $this->getCount($query);
	}

	/**
	 * Export attachments in messages
	 *
	 * The files of Kunena 5 are in media/kunena/attachments/<userid> (their thumbnail in thumb/), those of older versions in
	 * another folder of the site: they go to the same folder of Kunena 8 (the others under meela/<folder>). A folder which
	 * leaves the site is not copied.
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
		$inline  = $this->hasColumn('#__kunena_attachments', 'inline') ? 'inline' : '0';
		$query   = "SELECT
			id,
			mesid,
			userid,
			protected,
			hash,
			size,
			folder,
			filetype,
			filename,
			filename_real,
			caption,
			{$inline} AS inline
		FROM #__kunena_attachments
		WHERE mesid>0 AND id>{$lastkey}
		ORDER BY id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$folder   = trim(str_replace('\\', '/', (string) $row->folder), '/');
			$filename = basename(str_replace('\\', '/', (string) $row->filename));
			$safe     = $folder !== '' && !preg_match('#(^|/)\.\.?(/|$)#', $folder) && !preg_match('#^[a-z]:#i', $folder);

			if (str_starts_with($folder, 'media/kunena/attachments/'))
			{
				$row->folder = substr($folder, \strlen('media/kunena/attachments/'));
			}
			else
			{
				$row->folder = 'meela/' . preg_replace('#[^\w\-/]+#', '_', $folder);
			}

			if (!$safe)
			{
				$row->folder = 'meela';
			}

			$row->filename = $filename;

			if ($safe && $filename !== '')
			{
				$row->copypath      = "{$this->basepath}/{$folder}/{$filename}";
				$row->copypaththumb = "{$this->basepath}/{$folder}/thumb/{$filename}";
			}
		}

		return $result;
	}

	/**
	 * Count total number of announcements to be exported
	 */
	public function countAnnouncements()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_announcement";

		return $this->getCount($query);
	}

	/**
	 * Export announcements (Kunena 4.0 has no publish_up and publish_down).
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportAnnouncements($start = 0, $limit = 0)
	{
		$up     = $this->hasColumn('#__kunena_announcement', 'publish_up') ? 'publish_up' : 'NULL';
		$down   = $this->hasColumn('#__kunena_announcement', 'publish_down') ? 'publish_down' : 'NULL';
		$query  = "SELECT
			id,
			title,
			created_by,
			sdescription,
			description,
			created,
			published,
			{$up} AS publish_up,
			{$down} AS publish_down,
			ordering,
			showdate
		FROM #__kunena_announcement
		ORDER BY id ASC";
		$result = $this->getExportData($query, $start, $limit);

		foreach ($result as &$row)
		{
			$this->parseBBCode($row->sdescription);
			$this->parseBBCode($row->description);
		}

		return $result;
	}

	/**
	 * Count total number of thank-yous to be exported. The importer has no option for them yet: this is not used until it has.
	 */
	public function countThankyou()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_thankyou";

		return $this->getCount($query);
	}

	/**
	 * Export thank-yous
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportThankyou($start = 0, $limit = 0)
	{
		$query = "SELECT
			postid,
			userid,
			targetuserid,
			time
		FROM #__kunena_thankyou
		ORDER BY postid, userid";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of bans to be exported. The importer has no option for them yet: this is not used until it has.
	 */
	public function countUsersBanned()
	{
		$query = "SELECT COUNT(*) FROM #__kunena_users_banned";

		return $this->getCount($query);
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
		$query  = "SELECT
			id,
			userid,
			ip,
			blocked,
			expiration,
			created_by,
			created_time,
			reason_private,
			reason_public,
			modified_by,
			modified_time,
			comments,
			params
		FROM #__kunena_users_banned
		ORDER BY id ASC";
		$result = $this->getExportData($query, $start, $limit);

		foreach ($result as &$row)
		{
			// A ban for ever: Kunena 5 writes 9999-12-31 23:59:59 like Kunena 8, an old ban may have the null date.
			if ($row->expiration === null || str_starts_with((string) $row->expiration, '0000-00-00'))
			{
				$row->expiration = '9999-12-31 23:59:59';
			}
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
	 * @return array (folder=>full path, ...)
	 */
	public function &exportAvatarGalleries($start = 0, $limit = 0)
	{
		$galleries = \array_slice($this->getAvatarGalleries(), $start, $limit ?: null, true);

		return $galleries;
	}

	/**
	 * The gallery of Kunena 5 (media/kunena/avatars/gallery): its folders, and its images which are not in a folder.
	 *
	 * @return array (name=>full path, ...)
	 */
	protected function getAvatarGalleries(): array
	{
		$path      = "{$this->basepath}/media/kunena/avatars/gallery";
		$galleries = [];

		foreach ($this->folders($path) as $folder)
		{
			$galleries[$folder] = "{$path}/{$folder}";
		}

		foreach (is_dir($path) ? (scandir($path) ?: []) : [] as $file)
		{
			if ($file[0] !== '.' && is_file("{$path}/{$file}") && preg_match('#\.(gif|jpe?g|png|webp|bmp|svg)$#i', $file))
			{
				$galleries[$file] = "{$path}/{$file}";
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
	 * Export global configuration: the settings of Kunena 5, by their name (the importer finds the settings of Kunena 8 of the
	 * same name), but for the template, the menu items and the debug mode of the old site.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array (1=>(array(option=>value, ...)))
	 */
	public function &exportConfig($start = 0, $limit = 0)
	{
		$config = [];

		if ($start)
		{
			return $config;
		}

		foreach ($this->getConfig() as $name => $value)
		{
			if (!\in_array($name, self::CONFIG_SKIP, true) && (\is_scalar($value) || $value === null))
			{
				$config[$name] = $value;
			}
		}

		// The times of Kunena 5 are UTC already.
		$config['timedelta'] = 0;
		$config['id']        = 1;
		$result              = ['1' => $config];

		return $result;
	}
}
