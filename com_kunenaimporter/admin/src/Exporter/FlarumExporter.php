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

use DOMDocument;
use DOMElement;
use DOMNode;
use Joomla\CMS\Factory;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;

/**
 * Flarum Exporter Class
 *
 * Exports Flarum 1.x and 2.x (MySQL or MariaDB): the tags (flarum/tags) are the categories, the discussions the topics, the
 * comments the messages. Flarum keeps a post as the XML of s9e\TextFormatter (Markdown and BBCode): the elements of the XML
 * become Kunena BBCode.
 *
 * A discussion can have several tags: its category in Kunena is its deepest primary tag (a child tag before its parent), else
 * a primary tag, else a secondary tag. The tags hang under one section (the title of the forum); the discussions without a
 * tag go into a category of their own.
 *
 * Read too: the read times (discussion_user, tag_user), the followed discussions (flarum/subscriptions), the followed tags
 * (fof/follow-tags), the polls (fof/polls) and the local uploads (fof/upload).
 *
 * @todo Permissions of the tags: a restricted tag is imported unpublished.
 * @todo Private discussions (fof/byobu) and the flags, likes and reactions are not exported.
 */
class FlarumExporter extends Exporter
{
	/**
	 * The addresses of the old forum, for the redirect of its links. Flarum: /d/12-slug (a discussion; a number after it is the place of a post in it, not its id), /t/tag-slug (a tag, by its slug), /u/username.
	 *
	 * @return  string[]
	 */
	public static function getRedirects(): array
	{
		return [
			'#/d/(?<topic>\d+)(?:-[^/?]*)?(?:/\d+)?/?(?:\?|$)#',
			'#/t/(?<categoryslug>[^/?]+)/?(?:\?|$)#',
			'#/u/(?<username>[^/?]+)(?:/[a-z]+)?/?(?:\?|$)#',
		];
	}

	/**
	 * The slugs of the tags (the categories), for the redirect of the old links /t/<slug>.
	 */
	public function countRedirects()
	{
		if (!$this->hasTable('#__tags'))
		{
			return false;
		}

		return $this->getCount("SELECT COUNT(*) FROM #__tags WHERE slug <> ''");
	}

	public function &exportRedirects($start = 0, $limit = 0)
	{
		$result = $this->getExportData("SELECT 'category' AS type, slug, id FROM #__tags WHERE slug <> '' ORDER BY id", $start, $limit);

		return $result;
	}

	/**
	 * Extension name
	 *
	 * @var string
	 */
	public $extname = 'flarum';

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = 'Flarum';

	/**
	 * External application
	 *
	 * @var bool
	 */
	public $external = true;

	/**
	 * Minimum required version: 1.0 (the schema of the betas before it differs).
	 *
	 * @var string or null
	 */
	protected $versionmin = '1.0.0';

	/**
	 * Maximum accepted version: 2.x ('3.0.0-beta.1' is greater than this).
	 *
	 * @var string or null
	 */
	protected $versionmax = '2.999.999';

	/** The settings of config.php. */
	protected $dbconfig = null;

	/**
	 * The columns of the tables of the forum which were read, by table (an empty array: no such table).
	 *
	 * @var array
	 */
	protected $columns = array();

	/**
	 * The local uploads (fof/upload) of the messages of the current batch: post id => uuid or url => (id, name).
	 *
	 * @var array
	 */
	protected $uploads = array();

	/**
	 * Detect if Flarum is in the folder: its config.php and its console script (or its core in vendor).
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

		if (!is_file("{$path}/config.php"))
		{
			return false;
		}

		return is_file("{$path}/flarum") || is_dir("{$path}/vendor/flarum/core");
	}

	/**
	 * Get database object
	 */
	public function getDatabase()
	{
		$config   = $this->getDBConfig();
		$database = null;
		$db       = $config['database'] ?? null;

		if (\is_array($db))
		{
			$driver = strtolower((string) ($db['driver'] ?? 'mysql'));

			if (!\in_array($driver, array('mysql', 'mariadb'), true))
			{
				throw new \RuntimeException(Text::sprintf('COM_KUNENAIMPORTER_FLARUM_ERROR_DRIVER', $driver));
			}

			$app                = Factory::getApplication();
			$option['driver']   = $app->get('dbtype');
			$option['host']     = (string) ($db['host'] ?? 'localhost');
			$option['port']     = !empty($db['port']) ? (int) $db['port'] : null;
			$option['user']     = (string) ($db['username'] ?? '');
			$option['password'] = (string) ($db['password'] ?? '');
			$option['database'] = (string) ($db['database'] ?? '');
			$option['prefix']   = (string) ($db['prefix'] ?? '');
			$database           = $this->connect($option);
		}

		return $database;
	}

	/**
	 * The settings of config.php, read without running it.
	 */
	protected function &getDBConfig()
	{
		if (!$this->dbconfig)
		{
			$this->dbconfig = $this->readReturnArray("{$this->basepath}/config.php");
		}

		return $this->dbconfig;
	}

	/**
	 * The array which a PHP file returns (return array (...); or return [...];), read with the tokenizer: only literals
	 * (strings, numbers, true, false, null) and arrays of them. Anything else (a constant, a function call) gives no settings.
	 *
	 * @return array
	 */
	protected function readReturnArray(string $file): array
	{
		if (!is_file($file) || !\is_string($code = file_get_contents($file)))
		{
			return array();
		}

		$tokens = array_values(array_filter(
			token_get_all($code),
			static fn ($token) => !\is_array($token) || !\in_array($token[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG), true)
		));

		foreach ($tokens as $i => $token)
		{
			if (!\is_array($token) || $token[0] !== T_RETURN)
			{
				continue;
			}

			$pos = $i + 1;

			try
			{
				$value = $this->parseLiteral($tokens, $pos);
			}
			catch (\UnexpectedValueException $e)
			{
				return array();
			}

			return \is_array($value) && ($tokens[$pos] ?? null) === ';' ? $value : array();
		}

		return array();
	}

	/**
	 * One literal of the tokens at $pos, which moves after it.
	 *
	 * @throws \UnexpectedValueException  Not a literal.
	 */
	protected function parseLiteral(array $tokens, int &$pos)
	{
		$token = $tokens[$pos] ?? null;
		$pos++;

		if ($token === '[')
		{
			return $this->parseArrayLiteral($tokens, $pos, ']');
		}

		if ($token === '-' || $token === '+')
		{
			$value = $this->parseLiteral($tokens, $pos);

			if (!\is_int($value) && !\is_float($value))
			{
				throw new \UnexpectedValueException('Not a number');
			}

			return $token === '-' ? -$value : $value;
		}

		if (!\is_array($token))
		{
			throw new \UnexpectedValueException('Not a literal');
		}

		switch ($token[0])
		{
			case T_ARRAY:
				if (($tokens[$pos] ?? null) !== '(')
				{
					throw new \UnexpectedValueException('Not an array');
				}

				$pos++;

				return $this->parseArrayLiteral($tokens, $pos, ')');

			case T_CONSTANT_ENCAPSED_STRING:
				$string = substr($token[1], 1, -1);

				return $token[1][0] === "'" ? strtr($string, array("\\'" => "'", '\\\\' => '\\')) : stripcslashes($string);

			case T_LNUMBER:
				return (int) $token[1];

			case T_DNUMBER:
				return (float) $token[1];

			case T_STRING:
				$constants = array('true' => true, 'false' => false, 'null' => null);
				$name      = strtolower($token[1]);

				if (\array_key_exists($name, $constants))
				{
					return $constants[$name];
				}
		}

		throw new \UnexpectedValueException('Not a literal');
	}

	/**
	 * The items of an array literal up to its end ($close), after which $pos moves.
	 *
	 * @throws \UnexpectedValueException  Not a literal.
	 */
	protected function parseArrayLiteral(array $tokens, int &$pos, string $close): array
	{
		$array = array();

		while (($tokens[$pos] ?? null) !== $close)
		{
			if (!isset($tokens[$pos]))
			{
				throw new \UnexpectedValueException('Unterminated array');
			}

			$value = $this->parseLiteral($tokens, $pos);
			$next  = $tokens[$pos] ?? null;

			if (\is_array($next) && $next[0] === T_DOUBLE_ARROW)
			{
				if (!\is_string($value) && !\is_int($value))
				{
					throw new \UnexpectedValueException('Not a key');
				}

				$pos++;
				$array[$value] = $this->parseLiteral($tokens, $pos);
			}
			else
			{
				$array[] = $value;
			}

			if (($tokens[$pos] ?? null) === ',')
			{
				$pos++;
			}
			elseif (($tokens[$pos] ?? null) !== $close)
			{
				throw new \UnexpectedValueException('Not an array');
			}
		}

		$pos++;

		return $array;
	}

	public function &getConfig()
	{
		if (empty($this->config))
		{
			$query = "SELECT `key`, value FROM #__settings";
			$this->ext_database->setQuery($query);
			$this->config = $this->ext_database->loadObjectList('key');
		}

		return $this->config;
	}

	/**
	 * Get component version
	 */
	public function getVersion()
	{
		$query = "SELECT value FROM #__settings WHERE `key`='version'";
		$this->ext_database->setQuery($query);
		$version = (string) $this->ext_database->loadResult();

		// Every installed Flarum has its version in its settings: without it the database is not the one of a forum.
		if ($version === '')
		{
			throw new \RuntimeException(Text::sprintf('COM_KUNENAIMPORTER_ERROR_NOT_FOUND', $this->exttitle));
		}

		return $version;
	}

	/**
	 * Whether a column is in a table of the forum: the extensions add some, Flarum 2 changed others.
	 */
	protected function hasColumn(string $table, string $column): bool
	{
		return isset($this->getColumns($table)[$column]);
	}

	/**
	 * Whether a table of the forum is there (the table of an extension which was never enabled is not).
	 */
	protected function hasTable(string $table): bool
	{
		return (bool) $this->getColumns($table);
	}

	protected function getColumns(string $table): array
	{
		if (!isset($this->columns[$table]))
		{
			try
			{
				$this->columns[$table] = (array) $this->ext_database->getTableColumns($table);
			}
			catch (\RuntimeException $e)
			{
				$this->columns[$table] = array();
			}
		}

		return $this->columns[$table];
	}

	/**
	 * Seconds since 1970 of a DATETIME of Flarum, which is in UTC: UNIX_TIMESTAMP() would read it in the time zone of the
	 * session.
	 */
	protected static function unixTime(string $column): string
	{
		return "IFNULL(TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', {$column}), 0)";
	}

	/**
	 * The discussions which are exported: not the private discussions (fof/byobu). Flarum marks a discussion which waits for
	 * approval private too: that one is exported, held for approval.
	 */
	protected function discussionWhere(string $alias = 'd'): string
	{
		$unapproved = $this->hasColumn('#__discussions', 'is_approved') ? " OR {$alias}.is_approved = 0" : '';

		return "({$alias}.is_private = 0{$unapproved})";
	}

	/**
	 * The posts which are exported: the comments (the other types are events: renamed, tagged, stickied...), not the
	 * private ones except a comment which waits for approval.
	 */
	protected function postWhere(string $alias = 'p'): string
	{
		$unapproved = $this->hasColumn('#__posts', 'is_approved') ? " OR {$alias}.is_approved = 0" : '';

		return "{$alias}.type = 'comment' AND ({$alias}.is_private = 0{$unapproved})";
	}

	/**
	 * The hold of Kunena: 2 for hidden (deleted), 1 for waiting for approval, else 0.
	 */
	protected function holdExpr(string $table, string $alias): string
	{
		$approval = $this->hasColumn($table, 'is_approved') ? "WHEN {$alias}.is_approved = 0 THEN 1 " : '';

		return "CASE WHEN {$alias}.hidden_at IS NOT NULL THEN 2 {$approval}ELSE 0 END";
	}

	/**
	 * The highest id of the tags: the section and the category of the discussions without a tag come after it.
	 */
	protected function getMaxTagId(): int
	{
		static $max = null;

		if ($max === null)
		{
			$max = 0;

			if ($this->hasTable('#__tags'))
			{
				$this->ext_database->setQuery("SELECT MAX(id) FROM #__tags");
				$max = (int) $this->ext_database->loadResult();
			}
		}

		return $max;
	}

	protected function getSectionId(): int
	{
		return $this->getMaxTagId() + 1;
	}

	protected function getUntaggedId(): int
	{
		return $this->getMaxTagId() + 2;
	}

	/**
	 * The category of a discussion: its deepest primary tag, else a primary tag, else a secondary tag, else the category of
	 * the discussions without a tag.
	 */
	protected function categoryExpr(string $alias = 'd'): string
	{
		$untagged = $this->getUntaggedId();

		if (!$this->hasTable('#__tags') || !$this->hasTable('#__discussion_tag'))
		{
			return (string) $untagged;
		}

		// Flarum 2 marks a primary tag; Flarum 1 gives it a position.
		$primary = $this->hasColumn('#__tags', 'is_primary') ? 'tg.is_primary' : '(tg.position IS NOT NULL)';

		return "IFNULL((SELECT dt.tag_id FROM #__discussion_tag AS dt
				INNER JOIN #__tags AS tg ON tg.id = dt.tag_id
				WHERE dt.discussion_id = {$alias}.id
				ORDER BY {$primary} DESC, (tg.parent_id IS NOT NULL) DESC, tg.id ASC
				LIMIT 1), {$untagged})";
	}

	/**
	 * The number of exported discussions without a tag.
	 */
	protected function countUntagged(): int
	{
		static $count = null;

		if ($count === null)
		{
			$where = $this->discussionWhere('d');

			if ($this->hasTable('#__tags') && $this->hasTable('#__discussion_tag'))
			{
				$where .= " AND NOT EXISTS (SELECT 1 FROM #__discussion_tag AS dt INNER JOIN #__tags AS tg ON tg.id = dt.tag_id
					WHERE dt.discussion_id = d.id)";
			}

			$count = $this->getCount("SELECT COUNT(*) FROM #__discussions AS d WHERE {$where}");
		}

		return $count;
	}

	/**
	 * Count total number of user groups to be exported
	 */
	public function countUserGroups()
	{
		// Guests (2) and Members (3) are the groups Guest and Registered of Joomla.
		$query = "SELECT COUNT(*) FROM #__groups WHERE id NOT IN (2, 3)";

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
				name_plural AS title
			FROM #__groups
			WHERE id NOT IN (2, 3) AND id > {$lastkey}
			ORDER BY id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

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
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id
	 *
	 * @return array
	 */
	public function &exportUsers($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		// flarum/nicknames: the name which the forum shows.
		$name = $this->hasColumn('#__users', 'nickname') ? "IF(u.nickname IS NULL OR u.nickname = '', u.username, u.nickname)" : 'u.username';
		// flarum/suspend: a suspended user cannot log in.
		$suspended = $this->hasColumn('#__users', 'suspended_until') ? ' OR u.suspended_until > UTC_TIMESTAMP()' : '';
		$query     = "SELECT
			u.id AS extid,
			u.username AS extusername,
			{$name} AS name,
			u.username AS username,
			u.email AS email,
			u.password AS password,
			IF(EXISTS (SELECT 1 FROM #__group_user AS g WHERE g.user_id = u.id AND g.group_id = 1), 'Administrator', 'Registered') AS usertype,
			IF(u.is_email_confirmed = 0{$suspended}, 1, 0) AS block,
			IFNULL(u.joined_at, '0000-00-00 00:00:00') AS registerDate,
			IFNULL(u.last_seen_at, '0000-00-00 00:00:00') AS lastvisitDate,
			NULL AS params
		FROM #__users AS u
		WHERE u.id > {$lastkey}
		ORDER BY u.id ASC";
		$result    = $this->getExportData($query, 0, $limit, 'extid');

		foreach ($result as &$row)
		{
			// The bcrypt hash of Laravel ($2y$); a user of a social login has no password.
			$row->password = $row->password ? 'flarum::' . $row->password : '';
		}

		return $result;
	}

	/**
	 * The users of a group of Flarum.
	 *
	 * @return int[]
	 */
	protected function getGroupUsers(int $group): array
	{
		$this->ext_database->setQuery("SELECT user_id FROM #__group_user WHERE group_id = {$group}");

		return array_map('intval', (array) $this->ext_database->loadColumn());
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
		$lastkey = (int) $lastkey;
		// fof/user-bio.
		$bio     = $this->hasColumn('#__users', 'bio') ? 'u.bio' : "''";
		$banned  = $this->hasColumn('#__users', 'suspended_until') ? 'IF(u.suspended_until > UTC_TIMESTAMP(), u.suspended_until, NULL)' : 'NULL';
		$query   = "SELECT
			u.id AS userid,
			'flat' AS view,
			'' AS signature,
			0 AS moderator,
			{$banned} AS banned,
			0 AS ordering,
			u.comment_count AS posts,
			u.avatar_url AS avatar,
			0 AS karma,
			0 AS karma_time,
			0 AS uhits,
			0 AS gender,
			NULL AS birthdate,
			{$bio} AS personalText,
			0 AS `rank`,
			1 AS hideEmail,
			1 AS showOnline,
			u.preferences AS preferences
		FROM #__users AS u
		WHERE u.id > {$lastkey}
		ORDER BY u.id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'userid');
		$mods    = array_flip($this->getGroupUsers(4));
		$avatars = $this->getAssetsPath() . '/avatars';

		foreach ($result as &$row)
		{
			$row->moderator = isset($mods[(int) $row->userid]) ? 1 : 0;

			// The preferences are JSON (a blob in Flarum 1, a JSON column in Flarum 2).
			$preferences     = json_decode((string) $row->preferences, true);
			$row->showOnline = (\is_array($preferences) && isset($preferences['discloseOnline']) && !$preferences['discloseOnline']) ? 0 : 1;
			unset($row->preferences);

			$avatar = (string) $row->avatar;

			// An uploaded avatar is a file name in assets/avatars; an URL (a social login, gravatar) is not copied.
			if ($avatar !== '' && !str_contains($avatar, '/') && !str_contains($avatar, '\\') && $avatar[0] !== '.')
			{
				$row->avatar   = "users/{$avatar}";
				$row->copypath = "{$avatars}/{$avatar}";
			}
			else
			{
				$row->avatar = '';
			}

			$row->personalText = trim((string) $row->personalText);
		}

		return $result;
	}

	/**
	 * The folder assets of Flarum: in public (the default), or in the root of a forum whose public folder was moved there.
	 */
	protected function getAssetsPath(): string
	{
		return is_dir("{$this->basepath}/public/assets") ? "{$this->basepath}/public/assets" : "{$this->basepath}/assets";
	}

	/**
	 * Count total number of sessions to be exported
	 */
	public function countSessions()
	{
		$query = "SELECT COUNT(*) FROM #__users WHERE last_seen_at IS NOT NULL";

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
			" . self::unixTime('IFNULL(marked_all_as_read_at, last_seen_at)') . " AS lasttime,
			'' AS readtopics,
			" . self::unixTime('last_seen_at') . " AS currvisit
		FROM #__users
		WHERE last_seen_at IS NOT NULL
		ORDER BY id";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total number of categories to be exported: the tags, the section, and the category of the discussions without
	 * a tag when there are some.
	 */
	public function countCategories()
	{
		$count = 1 + ($this->countUntagged() ? 1 : 0);

		if ($this->hasTable('#__tags'))
		{
			$count += $this->getCount("SELECT COUNT(*) FROM #__tags");
		}

		return $count;
	}

	/**
	 * Export categories
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id
	 *
	 * @return array
	 */
	public function &exportCategories($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey  = (int) $lastkey;
		$db       = $this->ext_database;
		$section  = $this->getSectionId();
		$untagged = $this->getUntaggedId();
		$config   = $this->getConfig();
		$title    = trim((string) ($config['forum_title']->value ?? '')) ?: $this->exttitle;
		$columns  = "0 AS icon_id,
				'joomla.level' AS accesstype,
				1 AS access,
				0 AS pub_access,
				1 AS pub_recurse,
				0 AS admin_access,
				1 AS admin_recurse,
				null AS channels,
				0 AS checked_out,
				'0000-00-00 00:00:00' AS checked_out_time,
				0 AS review,
				0 AS allow_anonymous,
				0 AS post_anonymous,
				0 AS hits,
				'' AS headerdesc,
				'' AS class_sfx,
				1 AS allow_polls,
				'' AS topic_ordering,
				0 AS last_topic_id,
				0 AS last_post_id,
				0 AS last_post_time,
				'' AS params";
		$parts    = array();

		if ($this->hasTable('#__tags'))
		{
			// A restricted tag has permissions of its own, which are not imported: it is unpublished until they are set.
			$parts[] = "SELECT
				id AS id,
				IFNULL(parent_id, {$section}) AS parent_id,
				name AS name,
				slug AS alias,
				0 AS locked,
				IFNULL(position, 1000 + id) AS ordering,
				IF(is_restricted = 1, 0, 1) AS published,
				IFNULL(description, '') AS description,
				{$columns}
			FROM #__tags";
		}

		$parts[] = "SELECT
				{$section} AS id,
				0 AS parent_id,
				{$db->quote($title)} AS name,
				'' AS alias,
				0 AS locked,
				0 AS ordering,
				1 AS published,
				'' AS description,
				{$columns}";

		if ($this->countUntagged())
		{
			$parts[] = "SELECT
				{$untagged} AS id,
				{$section} AS parent_id,
				{$db->quote(Text::_('COM_KUNENAIMPORTER_FLARUM_UNTAGGED'))} AS name,
				'' AS alias,
				0 AS locked,
				9999 AS ordering,
				1 AS published,
				'' AS description,
				{$columns}";
		}

		$query  = "SELECT * FROM ((" . implode(') UNION ALL (', $parts) . ")) AS c
			WHERE c.id > {$lastkey}
			ORDER BY c.id ASC";
		$result = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$row->alias = OutputFilter::stringURLSafe((string) ($row->alias ?: $row->name));
		}

		return $result;
	}

	/**
	 * Count total number of moderator columns to be exported: the Mods of Flarum are global moderators.
	 */
	public function countUserCategories_Role()
	{
		$query = "SELECT COUNT(*) FROM #__group_user WHERE group_id = 4";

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
			user_id AS user_id,
			0 AS category_id,
			1 AS role
			FROM #__group_user
			WHERE group_id = 4
			ORDER BY user_id";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of all read time columns to be exported
	 */
	public function countUserCategories_Allreadtime()
	{
		if (!$this->hasColumn('#__tag_user', 'marked_as_read_at'))
		{
			return false;
		}

		$query = "SELECT COUNT(*) FROM #__tag_user WHERE marked_as_read_at IS NOT NULL";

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
		if (!$this->hasColumn('#__tag_user', 'marked_as_read_at'))
		{
			$result = array();

			return $result;
		}

		$query = "SELECT
			user_id AS user_id,
			tag_id AS category_id,
			" . self::unixTime('marked_as_read_at') . " AS allreadtime
			FROM #__tag_user
			WHERE marked_as_read_at IS NOT NULL
			ORDER BY user_id, tag_id";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of category subscription columns to be exported (fof/follow-tags)
	 */
	public function countUserCategories_Subscribed()
	{
		if (!$this->hasColumn('#__tag_user', 'subscription'))
		{
			return false;
		}

		$query = "SELECT COUNT(*) FROM #__tag_user WHERE subscription IN ('follow', 'lurk')";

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
		if (!$this->hasColumn('#__tag_user', 'subscription'))
		{
			$result = array();

			return $result;
		}

		$query = "SELECT
			user_id AS user_id,
			tag_id AS category_id,
			1 AS subscribed
			FROM #__tag_user
			WHERE subscription IN ('follow', 'lurk')
			ORDER BY user_id, tag_id";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of topics to be exported
	 */
	public function countTopics()
	{
		$query = "SELECT COUNT(*) FROM #__discussions AS d WHERE {$this->discussionWhere('d')}";

		return $this->getCount($query);
	}

	/**
	 * Export topics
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
		$locked  = $this->hasColumn('#__discussions', 'is_locked') ? 'd.is_locked' : '0';
		$sticky  = $this->hasColumn('#__discussions', 'is_sticky') ? 'd.is_sticky' : '0';
		// fof/discussion-views.
		$hits    = $this->hasColumn('#__discussions', 'view_count') ? 'd.view_count' : '0';
		$query   = "SELECT
			d.id AS id,
			{$this->categoryExpr('d')} AS category_id,
			d.title AS subject,
			0 AS icon_id,
			{$locked} AS locked,
			{$this->holdExpr('#__discussions', 'd')} AS hold,
			{$sticky} AS ordering,
			d.comment_count AS posts,
			{$hits} AS hits,
			0 AS attachments,
			0 AS poll_id,
			0 AS moved_id,
			IFNULL(d.first_post_id, 0) AS first_post_id,
			" . self::unixTime('IFNULL(f.created_at, d.created_at)') . " AS first_post_time,
			IFNULL(f.user_id, 0) AS first_post_userid,
			f.content AS first_post_message,
			'' AS first_post_guest_name,
			IFNULL(d.last_post_id, 0) AS last_post_id,
			" . self::unixTime('IFNULL(l.created_at, d.last_posted_at)') . " AS last_post_time,
			IFNULL(l.user_id, 0) AS last_post_userid,
			l.content AS last_post_message,
			'' AS last_post_guest_name,
			'' AS params
		FROM #__discussions AS d
		LEFT JOIN #__posts AS f ON f.id = d.first_post_id
		LEFT JOIN #__posts AS l ON l.id = d.last_post_id
		WHERE {$this->discussionWhere('d')} AND d.id > {$lastkey}
		ORDER BY d.id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$row->first_post_message = $this->convertContent((string) $row->first_post_message);
			$row->last_post_message  = $this->convertContent((string) $row->last_post_message);
		}

		return $result;
	}

	/**
	 * Count total number of messages to be exported
	 */
	public function countMessages()
	{
		$query = "SELECT COUNT(*)
			FROM #__posts AS p
			INNER JOIN #__discussions AS d ON d.id = p.discussion_id
			WHERE {$this->postWhere('p')} AND {$this->discussionWhere('d')}";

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
		$locked  = $this->hasColumn('#__discussions', 'is_locked') ? 'd.is_locked' : '0';
		$sticky  = $this->hasColumn('#__discussions', 'is_sticky') ? 'd.is_sticky' : '0';
		$hold    = $this->holdExpr('#__posts', 'p');
		$query   = "SELECT
			p.id AS id,
			IF(p.id = d.first_post_id, 0, IFNULL(d.first_post_id, 0)) AS parent,
			p.discussion_id AS thread,
			{$this->categoryExpr('d')} AS catid,
			IFNULL(u.username, '') AS name,
			IFNULL(p.user_id, 0) AS userid,
			IFNULL(u.email, '') AS email,
			d.title AS subject,
			" . self::unixTime('p.created_at') . " AS time,
			p.ip_address AS ip,
			0 AS topic_emoticon,
			IF(p.id = d.first_post_id, {$locked}, 0) AS locked,
			IF(d.hidden_at IS NOT NULL, 2, {$hold}) AS hold,
			IF(p.id = d.first_post_id, {$sticky}, 0) AS ordering,
			0 AS hits,
			0 AS moved,
			IF(p.edited_at IS NOT NULL, IFNULL(p.edited_user_id, 0), 0) AS modified_by,
			IF(p.edited_at IS NOT NULL, " . self::unixTime('p.edited_at') . ", 0) AS modified_time,
			'' AS modified_reason,
			p.content AS message
		FROM #__posts AS p
		INNER JOIN #__discussions AS d ON d.id = p.discussion_id
		LEFT JOIN #__users AS u ON u.id = p.user_id
		WHERE {$this->postWhere('p')} AND {$this->discussionWhere('d')} AND p.id > {$lastkey}
		ORDER BY p.id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		$this->loadUploads(array_keys($result));

		foreach ($result as &$row)
		{
			$row->message = $this->convertContent((string) $row->message, (int) $row->id);
		}

		$this->uploads = array();

		return $result;
	}

	/**
	 * Count total polls to be exported (fof/polls): the first poll of a discussion, Kunena has one poll a topic.
	 */
	public function countPolls()
	{
		if (!$this->hasTable('#__polls'))
		{
			return false;
		}

		return $this->getCount("SELECT COUNT(*) FROM ({$this->pollQuery()}) AS x");
	}

	/**
	 * The polls which are exported, with their discussion: fof/polls 1 links a poll to its discussion, later versions to its
	 * post (a global poll has none).
	 */
	protected function pollQuery(): string
	{
		$discussion = $this->hasColumn('#__polls', 'discussion_id')
			? 'INNER JOIN #__discussions AS d ON d.id = pl.discussion_id'
			: 'INNER JOIN #__posts AS pp ON pp.id = pl.post_id INNER JOIN #__discussions AS d ON d.id = pp.discussion_id';

		return "SELECT MIN(pl.id) AS id, d.id AS threadid
			FROM #__polls AS pl
			{$discussion}
			WHERE {$this->discussionWhere('d')}
			GROUP BY d.id";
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
		if (!$this->hasTable('#__polls'))
		{
			$result = array();

			return $result;
		}

		$lastkey = (int) $lastkey;
		$query   = "SELECT
			pl.id AS id,
			pl.question AS title,
			x.threadid AS threadid,
			IFNULL(pl.end_date, '0000-00-00 00:00:00') AS polltimetolive
		FROM #__polls AS pl
		INNER JOIN ({$this->pollQuery()}) AS x ON x.id = pl.id
		WHERE pl.id > {$lastkey}
		ORDER BY pl.id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		return $result;
	}

	/**
	 * Count total poll options to be exported
	 */
	public function countPollsOptions()
	{
		if (!$this->hasTable('#__poll_options'))
		{
			return false;
		}

		$query = "SELECT COUNT(*) FROM #__poll_options AS o INNER JOIN ({$this->pollQuery()}) AS x ON x.id = o.poll_id";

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
		if (!$this->hasTable('#__poll_options'))
		{
			$result = array();

			return $result;
		}

		$votes  = $this->hasColumn('#__poll_options', 'vote_count')
			? 'o.vote_count'
			: '(SELECT COUNT(*) FROM #__poll_votes AS v WHERE v.option_id = o.id)';
		$query  = "SELECT
			0 AS id,
			o.poll_id AS pollid,
			o.answer AS text,
			{$votes} AS votes
		FROM #__poll_options AS o
		INNER JOIN ({$this->pollQuery()}) AS x ON x.id = o.poll_id
		ORDER BY o.poll_id, o.id";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total poll users to be exported
	 */
	public function countPollsUsers()
	{
		if (!$this->hasTable('#__poll_votes'))
		{
			return false;
		}

		$query = "SELECT COUNT(*) FROM (SELECT 1 FROM #__poll_votes AS v INNER JOIN ({$this->pollQuery()}) AS x ON x.id = v.poll_id
			WHERE v.user_id IS NOT NULL GROUP BY v.poll_id, v.user_id) AS y";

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
		if (!$this->hasTable('#__poll_votes'))
		{
			$result = array();

			return $result;
		}

		$query  = "SELECT
			v.poll_id AS pollid,
			v.user_id AS userid,
			COUNT(*) AS votes,
			IFNULL(MAX(v.created_at), '0000-00-00 00:00:00') AS lasttime,
			MAX(v.option_id) AS lastvote
		FROM #__poll_votes AS v
		INNER JOIN ({$this->pollQuery()}) AS x ON x.id = v.poll_id
		WHERE v.user_id IS NOT NULL
		GROUP BY v.poll_id, v.user_id
		ORDER BY v.poll_id, v.user_id";
		$result = $this->getExportData($query, $start, $limit);

		// The option of Kunena gets a new id: the vote is only counted.
		foreach ($result as $row)
		{
			$row->lastvote = 0;
		}

		return $result;
	}

	/**
	 * Count total number of all read time columns to be exported
	 */
	public function countUserTopics_Allreadtime()
	{
		$query = "SELECT COUNT(*)
			FROM #__discussion_user AS du
			INNER JOIN #__discussions AS d ON d.id = du.discussion_id
			WHERE du.last_read_at IS NOT NULL AND {$this->discussionWhere('d')}";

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
			du.user_id AS user_id,
			du.discussion_id AS topic_id,
			{$this->categoryExpr('d')} AS category_id,
			IFNULL((SELECT p.id FROM #__posts AS p WHERE p.discussion_id = du.discussion_id AND p.number = du.last_read_post_number), 0) AS message_id,
			" . self::unixTime('du.last_read_at') . " AS time
			FROM #__discussion_user AS du
			INNER JOIN #__discussions AS d ON d.id = du.discussion_id
			WHERE du.last_read_at IS NOT NULL AND {$this->discussionWhere('d')}
			ORDER BY du.user_id, du.discussion_id";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of topic subscriptions to be exported (flarum/subscriptions: the followed discussions)
	 */
	public function countUserTopics_Subscribed()
	{
		if (!$this->hasColumn('#__discussion_user', 'subscription'))
		{
			return false;
		}

		$query = "SELECT COUNT(*)
			FROM #__discussion_user AS du
			INNER JOIN #__discussions AS d ON d.id = du.discussion_id
			WHERE du.subscription = 'follow' AND {$this->discussionWhere('d')}";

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
		if (!$this->hasColumn('#__discussion_user', 'subscription'))
		{
			$result = array();

			return $result;
		}

		$query = "SELECT
			du.user_id AS user_id,
			du.discussion_id AS topic_id,
			1 AS subscribed
			FROM #__discussion_user AS du
			INNER JOIN #__discussions AS d ON d.id = du.discussion_id
			WHERE du.subscription = 'follow' AND {$this->discussionWhere('d')}
			ORDER BY du.user_id, du.discussion_id";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * The local uploads of fof/upload with their message: fof/upload 1.2 and later link a file to its posts
	 * (fof_upload_file_posts, an attachment for each post), the versions before to one post. Null without fof/upload.
	 *
	 * @return array{0: string, 1: string, 2: string}|null  The FROM, the id and the post id.
	 */
	protected function uploadSource(): ?array
	{
		if (!$this->hasTable('#__fof_upload_files'))
		{
			return null;
		}

		if ($this->hasTable('#__fof_upload_file_posts'))
		{
			return array('#__fof_upload_file_posts AS fp INNER JOIN #__fof_upload_files AS f ON f.id = fp.file_id', 'fp.id', 'fp.post_id');
		}

		if ($this->hasColumn('#__fof_upload_files', 'post_id'))
		{
			return array('#__fof_upload_files AS f', 'f.id', 'f.post_id');
		}

		return null;
	}

	/**
	 * The uploads of the messages of a batch, for their BBCode.
	 *
	 * @param int[] $ids The ids of the posts.
	 */
	protected function loadUploads(array $ids): void
	{
		$this->uploads = array();
		$source        = $this->uploadSource();
		$ids           = array_map('intval', $ids);

		if (!$source || !$ids)
		{
			return;
		}

		[$from, $id, $post] = $source;
		$query = "SELECT {$id} AS id, {$post} AS post_id, f.uuid, f.url, f.base_name, (f.upload_method = 'local') AS local
			FROM {$from}
			WHERE {$post} IN (" . implode(',', $ids) . ")";
		$this->ext_database->setQuery($query);

		foreach ((array) $this->ext_database->loadObjectList() as $upload)
		{
			foreach (array((string) $upload->uuid, (string) $upload->url) as $key)
			{
				if ($key !== '')
				{
					$this->uploads[(int) $upload->post_id][$key] = $upload;
				}
			}
		}
	}

	/**
	 * Count total number of attachments to be exported (the local uploads of fof/upload)
	 */
	public function countAttachments()
	{
		$source = $this->uploadSource();

		if (!$source)
		{
			return false;
		}

		[$from, , $post] = $source;
		$query = "SELECT COUNT(*)
			FROM {$from}
			INNER JOIN #__posts AS p ON p.id = {$post}
			INNER JOIN #__discussions AS d ON d.id = p.discussion_id
			WHERE f.upload_method = 'local' AND {$this->postWhere('p')} AND {$this->discussionWhere('d')}";

		return $this->getCount($query);
	}

	/**
	 * Export attachments in messages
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
		$result  = array();
		$source  = $this->uploadSource();

		if (!$source)
		{
			return $result;
		}

		[$from, $id, $post] = $source;
		$query  = "SELECT
			{$id} AS id,
			{$post} AS mesid,
			IFNULL(f.actor_id, p.user_id) AS userid,
			NULL AS hash,
			f.size AS size,
			'flarum' AS folder,
			f.type AS filetype,
			f.path AS path,
			f.base_name AS filename_real,
			'' AS caption
		FROM {$from}
		INNER JOIN #__posts AS p ON p.id = {$post}
		INNER JOIN #__discussions AS d ON d.id = p.discussion_id
		WHERE f.upload_method = 'local' AND {$this->postWhere('p')} AND {$this->discussionWhere('d')} AND {$id} > {$lastkey}
		ORDER BY {$id} ASC";
		$result = $this->getExportData($query, 0, $limit, 'id');
		$files  = $this->getAssetsPath() . '/files';

		foreach ($result as $row)
		{
			$path = str_replace('\\', '/', (string) $row->path);

			// The name in Kunena is unique in the folder: two uploads can have the same name.
			$row->filename = $row->id . '_' . preg_replace('/[^\w.\-]+/u', '_', (string) $row->filename_real);
			$row->copypath = ($path !== '' && !str_contains("/{$path}/", '/../')) ? "{$files}/{$path}" : '';
			unset($row->path);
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

		$result   = $this->getConfig();
		$dbconfig = $this->getDBConfig();
		// Flarum 1 has 'offline' => true, Flarum 2 the maintenance mode ('none', 'high', 'low', 'safe').
		$offline  = $dbconfig['offline'] ?? false;

		$config['id']            = 1;
		$config['timedelta']     = 0;
		$config['board_title']   = $result['forum_title']->value ?? null;
		$config['email']         = $result['mail_from']->value ?? null;
		$config['board_offline'] = ($offline === true || \in_array($offline, array('high', 'low'), true)) ? 1 : 0;

		$result = array('1' => $config);

		return $result;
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
		$query = "SELECT id FROM #__users WHERE username={$this->ext_database->quote($joomlauser->username)}";
		$this->ext_database->setQuery($query);

		return (int) $this->ext_database->loadResult();
	}

	/**
	 * The text of a post of Flarum in Kunena BBCode.
	 *
	 * Flarum keeps the XML of s9e\TextFormatter: <t>text</t> without formatting, <r>...</r> with it. The elements say what
	 * the user formatted (**bold** as well as [b]bold[/b] is <STRONG>), the <s> and <e> elements hold the markup which the
	 * user wrote, <i> the characters which the parser ignored: without these the text is converted element by element. A text
	 * which is not XML (an imported forum) is Markdown.
	 *
	 * @param int $postId The post, for its uploads.
	 */
	public function convertContent(string $content, int $postId = 0): string
	{
		if (!preg_match('#^<([rt])\b[^>]*>.*</\1>$#s', $content))
		{
			return self::convertMarkdown($content);
		}

		$doc = new DOMDocument();

		if (!@$doc->loadXML($content, LIBXML_NONET) || !$doc->documentElement)
		{
			return self::convertMarkdown(html_entity_decode(strip_tags(str_replace(array('<br/>', '<br />'), '', $content)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		}

		ob_start();

		$s = $this->xmlChildren($doc->documentElement, $postId);

		// A post mention which does not start a quote is the name of the user.
		$s = preg_replace('#\x01(\d+)\x02([^\x01]*)\x01#u', '@$2', $s);
		$s = trim((string) $s);

		$output = ob_get_clean();

		if ($output)
		{
			Log::add("Kunena Importer: BBCode conversion of post {$postId}: " . strip_tags($output), Log::WARNING, 'kunena-import');
		}

		return $s;
	}

	protected function xmlChildren(DOMNode $node, int $postId): string
	{
		$output = '';

		foreach ($node->childNodes as $child)
		{
			if ($child instanceof DOMElement)
			{
				$output .= $this->xmlElement($child, $postId);
			}
			elseif ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE)
			{
				$output .= $child->nodeValue;
			}
		}

		return $output;
	}

	/**
	 * One element of s9e\TextFormatter in Kunena BBCode. Unknown elements keep their text.
	 */
	protected function xmlElement(DOMElement $node, int $postId): string
	{
		$tag = $node->tagName;

		// The markup of the user, the ignored characters, and the <br/> before its line break.
		if (\in_array($tag, array('s', 'e', 'i', 'br'), true))
		{
			return '';
		}

		$attr = static fn (string $name): string => (string) $node->getAttribute($name);

		switch ($tag)
		{
			case 'STRONG':
			case 'B':
				return '[b]' . $this->xmlChildren($node, $postId) . '[/b]';

			case 'EM':
			case 'I':
				return '[i]' . $this->xmlChildren($node, $postId) . '[/i]';

			case 'U':
			case 'INS':
				return '[u]' . $this->xmlChildren($node, $postId) . '[/u]';

			case 'DEL':
			case 'S':
				return '[s]' . $this->xmlChildren($node, $postId) . '[/s]';

			case 'SUP':
			case 'SUB':
				$name = strtolower($tag);

				return "[{$name}]" . $this->xmlChildren($node, $postId) . "[/{$name}]";

			case 'C':
				// Inline code: Kunena has no inline code BBCode.
				return '[font=monospace]' . $this->xmlChildren($node, $postId) . '[/font]';

			case 'CODE':
				$lang = preg_replace('/[^\w+#.-]/', '', $attr('lang'));
				$code = trim($this->xmlChildren($node, $postId), "\r\n");

				return ($lang !== '' ? "[code type={$lang}]" : '[code]') . $code . '[/code]';

			case 'QUOTE':
				return $this->xmlQuote($node, $postId);

			case 'POSTMENTION':
				$name = $attr('displayname') ?: $attr('username') ?: ltrim(trim((string) $node->textContent), '@');

				return "\x01" . (int) $attr('id') . "\x02" . str_replace("\x01", '', trim($name, '"')) . "\x01";

			case 'USERMENTION':
			case 'GROUPMENTION':
				$name = $attr('displayname') ?: $attr('username') ?: $attr('groupname');

				return $name !== '' ? '@' . $name : $this->xmlChildren($node, $postId);

			case 'TAGMENTION':
				$name = $attr('tagname');

				return $name !== '' ? '#' . $name : $this->xmlChildren($node, $postId);

			case 'URL':
				$url  = $attr('url');
				$text = $this->xmlChildren($node, $postId);

				if ($url === '')
				{
					return $text;
				}

				return ($text === '' || $text === $url) ? "[url]{$url}[/url]" : "[url={$url}]{$text}[/url]";

			case 'EMAIL':
				$email = $attr('email');
				$text  = $this->xmlChildren($node, $postId);

				return ($email === '' || $text === $email) ? "[email]{$text}[/email]" : "[email={$email}]{$text}[/email]";

			case 'IMG':
				$src = $attr('src') ?: $attr('url');

				return $src !== '' ? "[img]{$src}[/img]" : '';

			case 'LIST':
				$ordered = $attr('type') !== '' && !\in_array($attr('type'), array('disc', 'circle', 'square'), true) || $attr('start') !== '';
				$name    = $ordered ? 'ol' : 'ul';

				return "[{$name}]" . trim($this->xmlChildren($node, $postId), "\r\n") . "[/{$name}]";

			case 'LI':
				return '[li]' . trim($this->xmlChildren($node, $postId)) . '[/li]';

			case 'H1':
			case 'H2':
			case 'H3':
			case 'H4':
			case 'H5':
			case 'H6':
				$size = 7 - (int) $tag[1];

				return "[size={$size}][b]" . trim($this->xmlChildren($node, $postId)) . '[/b][/size]';

			case 'HR':
				return '[hr]';

			case 'SPOILER':
			case 'ISPOILER':
			case 'DETAILS':
				return '[spoiler]' . $this->xmlChildren($node, $postId) . '[/spoiler]';

			case 'CENTER':
			case 'LEFT':
			case 'RIGHT':
				$name = strtolower($tag);

				return "[{$name}]" . $this->xmlChildren($node, $postId) . "[/{$name}]";

			case 'COLOR':
				$color = $attr('color');

				return preg_match('/^(#[0-9a-f]{3,6}|[a-z]+)$/i', $color)
					? "[color={$color}]" . $this->xmlChildren($node, $postId) . '[/color]'
					: $this->xmlChildren($node, $postId);

			case 'TABLE':
			case 'TR':
			case 'TD':
			case 'TH':
				$name = strtolower($tag);

				return "[{$name}]" . trim($this->xmlChildren($node, $postId)) . "[/{$name}]";

			case 'UPL-FILE':
			case 'UPL-IMAGE':
			case 'UPL-IMAGE-PREVIEW':
				return $this->xmlUpload($node, $postId);
		}

		// p, THEAD, TBODY, EMOJI, SIZE, the elements of other extensions: their text.
		return $this->xmlChildren($node, $postId);
	}

	/**
	 * A quote. The quote of a post, which Flarum writes "> @"Name"#p123 text", is the quote of Kunena with the message:
	 * [quote="Name post=123"]text[/quote].
	 */
	protected function xmlQuote(DOMElement $node, int $postId): string
	{
		$text   = $this->xmlChildren($node, $postId);
		$author = (string) $node->getAttribute('author');

		if ($author === '' && preg_match('#^\s*\x01(\d+)\x02([^\x01]*)\x01[ \t]*#u', $text, $mention))
		{
			$text = substr($text, \strlen($mention[0]));
			$name = str_replace(array('"', '[', ']'), '', $mention[2]);

			return "[quote=\"{$name} post={$mention[1]}\"]" . trim($text) . '[/quote]';
		}

		$author = str_replace(array('"', '[', ']'), '', $author);

		return ($author !== '' ? "[quote=\"{$author}\"]" : '[quote]') . trim($text) . '[/quote]';
	}

	/**
	 * An upload of fof/upload: the attachment of the message when it is a local file, else a link to the file (a file on
	 * a cloud storage stays there).
	 */
	protected function xmlUpload(DOMElement $node, int $postId): string
	{
		$uuid = (string) $node->getAttribute('uuid');
		$url  = (string) $node->getAttribute('url');
		$name = trim($this->xmlChildren($node, $postId));
		$file = $this->uploads[$postId][$uuid] ?? $this->uploads[$postId][$url] ?? null;

		if ($file && $file->local)
		{
			return "[attachment={$file->id}]{$file->base_name}[/attachment]";
		}

		if ($file)
		{
			$url  = $url !== '' ? $url : (string) $file->url;
			$name = $name !== '' ? $name : (string) $file->base_name;
		}

		if ($node->tagName !== 'UPL-FILE' && $url !== '')
		{
			return "[img]{$url}[/img]";
		}

		return $url !== '' ? "[url={$url}]" . ($name !== '' ? $name : $url) . '[/url]' : $name;
	}

	/**
	 * Markdown in Kunena BBCode, for a text which is not XML: the code blocks, inline code, quotes, lists, headings, rules,
	 * bold, italic, strikethrough, images and links. Mentions (@"Name"#p123) become the name.
	 */
	public static function convertMarkdown(string $s): string
	{
		$s      = str_replace(array("\r\n", "\r"), "\n", $s);
		$blocks = array();

		// The code is kept aside: nothing in it is converted.
		$keep = static function (string $bbcode) use (&$blocks): string {
			$blocks[] = $bbcode;

			return "\x03" . (\count($blocks) - 1) . "\x03";
		};

		$s = preg_replace_callback(
			'#^```[ \t]*([\w+\#.-]*)[^\n]*\n(.*?)\n```[ \t]*$#ms',
			static fn (array $m): string => $keep(($m[1] !== '' ? "[code type={$m[1]}]" : '[code]') . $m[2] . '[/code]'),
			$s
		);
		$s = preg_replace_callback('#`([^`\n]+)`#', static fn (array $m): string => $keep("[font=monospace]{$m[1]}[/font]"), $s);

		$lines  = explode("\n", $s);
		$output = array();
		$list   = null;
		$quote  = null;

		$closeList = static function () use (&$list, &$output): void {
			if ($list !== null)
			{
				$output[] = "[/{$list}]";
				$list     = null;
			}
		};

		foreach ($lines as $line)
		{
			// Quotes: the lines of a quote are gathered, and converted on their own.
			if (preg_match('#^\s{0,3}>\s?(.*)$#', $line, $m))
			{
				$closeList();
				$quote   = $quote ?? array();
				$quote[] = $m[1];
				continue;
			}

			if ($quote !== null)
			{
				$output[] = self::markdownQuote($quote);
				$quote    = null;
			}

			if (preg_match('#^\s{0,3}([-*+]|\d+[.)])\s+(.*)$#', $line, $m) && !preg_match('#^\s{0,3}([-*_])(\s*\1){2,}\s*$#', $line))
			{
				$type = ctype_digit($m[1][0]) ? 'ol' : 'ul';

				if ($list !== $type)
				{
					$closeList();
					$output[] = "[{$type}]";
					$list     = $type;
				}

				$output[] = '[li]' . self::markdownInline($m[2]) . '[/li]';
				continue;
			}

			$closeList();

			if (preg_match('#^\s{0,3}(\#{1,6})\s+(.*?)\s*\#*\s*$#', $line, $m))
			{
				$output[] = '[size=' . (7 - \strlen($m[1])) . '][b]' . self::markdownInline($m[2]) . '[/b][/size]';
			}
			elseif (preg_match('#^\s{0,3}([-*_])(\s*\1){2,}\s*$#', $line))
			{
				$output[] = '[hr]';
			}
			else
			{
				$output[] = self::markdownInline($line);
			}
		}

		$closeList();

		if ($quote !== null)
		{
			$output[] = self::markdownQuote($quote);
		}

		$s = implode("\n", $output);

		// The code which was kept aside (twice: a block can hold inline code).
		for ($i = 0; $i < 2; $i++)
		{
			$s = preg_replace_callback('#\x03(\d+)\x03#', static fn (array $m): string => $blocks[(int) $m[1]] ?? '', $s);
		}

		return trim($s);
	}

	/**
	 * The lines of a Markdown quote: a quote of a post (@"Name"#p123 at its start) names the post.
	 */
	protected static function markdownQuote(array $lines): string
	{
		$text = implode("\n", $lines);

		if (preg_match('#^\s*@(?:"([^"]+)"|([\w.-]+))\#p?(\d+)[ \t]*#u', $text, $m))
		{
			$name = str_replace(array('[', ']'), '', $m[1] !== '' ? $m[1] : $m[2]);

			return "[quote=\"{$name} post={$m[3]}\"]" . trim(self::convertMarkdown(substr($text, \strlen($m[0])))) . '[/quote]';
		}

		return '[quote]' . trim(self::convertMarkdown($text)) . '[/quote]';
	}

	/**
	 * The inline Markdown of one line.
	 */
	protected static function markdownInline(string $s): string
	{
		// Mentions: @"Name"#p123 (a post), @"Name"#123 (a user), and @Name#123 of Flarum before 1.0.
		$s = preg_replace('#@"([^"]+)"\#p?\d+#u', '@$1', $s);
		$s = preg_replace('#@([\w.-]+)\#\d+#u', '@$1', $s);
		// Images, then links.
		$s = preg_replace('#!\[([^\]]*)\]\(\s*(\S+?)(?:\s+"[^"]*")?\s*\)#u', '[img]$2[/img]', $s);
		$s = preg_replace('#\[([^\]\[]+)\]\(\s*(\S+?)(?:\s+"[^"]*")?\s*\)#u', '[url=$2]$1[/url]', $s);
		$s = preg_replace('#<(https?://[^\s>]+)>#u', '[url]$1[/url]', $s);
		// Bold, then italic, then strikethrough.
		$s = preg_replace('#(\*\*|__)(?=\S)(.+?)(?<=\S)\1#u', '[b]$2[/b]', $s);
		$s = preg_replace('#(?<![\w*])\*(?=\S)(.+?)(?<=\S)\*(?![\w*])#u', '[i]$1[/i]', $s);
		$s = preg_replace('#(?<![\w_])_(?=\S)(.+?)(?<=\S)_(?![\w_])#u', '[i]$1[/i]', $s);
		$s = preg_replace('#~~(?=\S)(.+?)(?<=\S)~~#u', '[s]$1[/s]', $s);

		return $s;
	}
}
