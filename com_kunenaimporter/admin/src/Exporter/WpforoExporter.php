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

/**
 * wpForo 2 and 3 Exporter Class
 *
 * wpForo is a plugin of WordPress with tables of its own. Its users are the users of WordPress (their profile in the forum is
 * in {prefix}wpforo_profiles). wpForo 2 has boards: the tables of the first board (board 0) are {prefix}wpforo_forums,
 * {prefix}wpforo_topics..., the tables of board N are {prefix}wpforo_N_forums..., its options wpforo_N_* and its uploads
 * wp-content/uploads/wpforo_N. The users, profiles, user groups and bookmarks are shared by the boards
 * ({prefix}wpforo_profiles...). The first board is exported.
 *
 * The posts keep their id as the id of their message, the topics their id. The first post of a topic is its first message.
 *
 * The bodies are HTML (the editor of WordPress); wpForo shows a line break for a new line which is not next to a block. A quote
 * is [quote data-userid="1" data-postid="2"]...[/quote] (wpForo 2), or a blockquote with these data attributes (wpForo 1).
 * An attached file (the default attachments of wpForo) is a link in the body to wp-content/uploads/wpforo/default_attachments.
 *
 * @todo The other boards of a multi-board site (wpforo_N_* tables) are not exported
 * @todo Polls, the Advanced Attachments addon ([attach]id[/attach]), the read marks and the custom profile fields are not exported
 */
class WpforoExporter extends Exporter
{
	/**
	 * Extension name
	 *
	 * @var string
	 */
	public $extname = 'wpforo';

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = 'wpForo';

	/**
	 * External application
	 *
	 * @var bool
	 */
	public $external = true;

	/**
	 * Minimum required version: wpForo 2.0, with the boards (wpForo 1 had the likes and votes in other tables).
	 *
	 * @var string or null
	 */
	protected $versionmin = '2.0';

	/**
	 * Maximum accepted version: wpForo 2.0 to 2.4 and 3.0 to 3.2 were tested, they have the same tables (3.x added columns
	 * and the tables of its AI features).
	 *
	 * @var string or null
	 */
	protected $versionmax = '3.999';

	/**
	 * The tables which the boards share: the others have the prefix of their board.
	 */
	protected const BASE_TABLES = ['boards', 'usergroups', 'profiles', 'logs', 'follows', 'bookmarks', 'accesses', 'email_queue'];

	/**
	 * The group of the administrators, the moderators, the registered users and the guests of wpForo.
	 */
	protected const GROUP_ADMIN = 1;

	protected const GROUP_MODERATOR = 2;

	protected const GROUP_REGISTERED = 3;

	protected const GROUP_GUEST = 4;

	/**
	 * The statuses of a profile which block the user (wpForo 2: banned; wpForo 1: blocked, trashed, spamer).
	 */
	protected const BLOCKED_STATUSES = "'banned','blocked','trashed','spamer'";

	/**
	 * The most attachments without a file of the media library in one post which get an id (see scanAttachments()).
	 */
	protected const SYNTHETIC_PER_POST = 8;

	/**
	 * The board which is exported (0: the first board).
	 *
	 * @var int
	 */
	protected $boardid = 0;

	/**
	 * The settings of wp-config.php: the constants (DB_NAME...) and table_prefix.
	 *
	 * @var array|null
	 */
	protected $dbconfig = null;

	/**
	 * The options of WordPress which were read, by name.
	 *
	 * @var array
	 */
	protected $options = [];

	/**
	 * The roles of the users in the site (the capabilities of WordPress), by user id (null until read).
	 *
	 * @var array|null
	 */
	protected $roles = null;

	/**
	 * The names of the authors of the quoted posts, by post id.
	 *
	 * @var array
	 */
	protected $authors = [];

	/**
	 * The display names of the quoted users, by user id.
	 *
	 * @var array
	 */
	protected $userNames = [];

	/**
	 * The first id of the attachments which are not in the media library of WordPress (null until read).
	 *
	 * @var int|null
	 */
	protected $syntheticBase = null;

	/**
	 * The ids of the exported categories (null until read).
	 *
	 * @var array|null
	 */
	protected $categoryIds = null;

	/**
	 * The addresses of the old forum, for the redirect of its old links: regular expressions matched against the path and
	 * query of a request (as "/community/general/first-topic/"), with named groups.
	 *
	 * The address of a forum is /<board>/<forum slug>/, of a topic /<board>/<forum slug>/<topic slug>/ (the slugs of the forums
	 * and of the topics are unique in a board), of a profile /<board>/participant/<nicename or id>/ (wpForo 1: profile).
	 * The short addresses are /<board>/postid/<id>/ and /<board>/topicid/<id>/. A page of a topic or a forum is
	 * /paged/<n>/ (wpForo 1: /page/<n>/). The anchor of a post (#post-12) is not sent to the server.
	 *
	 * @return  string[]
	 */
	public static function getRedirects(): array
	{
		return [
			'#/postid/(?<message>\d+)/?(?:[?\#]|$)#',
			'#/topicid/(?<topic>\d+)/?(?:[?\#]|$)#',
			'#/(?:participant|profile)/(?<username>[^/?\#]+)#',
			'#/[^/?\#]+/(?!page/|paged/)[^/?\#]+/(?<topicslug>(?!page/|paged/)[^/?\#]+)/?(?:(?:paged|page)/\d+/?)?(?:[?\#]|$)#',
			'#/[^/?\#]+/(?<categoryslug>(?!page/|paged/)[^/?\#]+)/?(?:(?:paged|page)/\d+/?)?(?:[?\#]|$)#',
		];
	}

	/**
	 * A table of the forum: a table which the boards share, or a table of the exported board.
	 */
	protected function table(string $name): string
	{
		if (\in_array($name, self::BASE_TABLES, true))
		{
			return "#__wpforo_{$name}";
		}

		return '#__' . $this->boardPrefix() . $name;
	}

	/**
	 * The prefix of the tables and the options of the exported board: wpforo_, or wpforo_N_ for the board N.
	 */
	protected function boardPrefix(): string
	{
		return 'wpforo_' . ($this->boardid ? $this->boardid . '_' : '');
	}

	/**
	 * Whether a column is in a table of the forum.
	 */
	protected function hasColumn(string $table, string $column): bool
	{
		static $columns = [];

		if (!isset($columns[$table]))
		{
			try
			{
				$columns[$table] = $this->ext_database->getTableColumns($table);
			}
			catch (\RuntimeException $e)
			{
				$columns[$table] = [];
			}
		}

		return isset($columns[$table][$column]);
	}

	/**
	 * The folder of WordPress has wp-config.php (or its parent, where WordPress looks for it too), WordPress and the plugin
	 * wpForo.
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

		if (!$path || !is_file("{$path}/wp-includes/version.php") || !$this->getConfigFile((string) $path))
		{
			return false;
		}

		return $this->getPluginFile((string) $path) !== null;
	}

	/**
	 * The wp-config.php of a WordPress: in its folder, or in the parent folder when that one is not another WordPress.
	 */
	protected function getConfigFile(string $path): ?string
	{
		if (is_file("{$path}/wp-config.php"))
		{
			return "{$path}/wp-config.php";
		}

		$parent = \dirname($path);

		if (is_file("{$parent}/wp-config.php") && !is_file("{$parent}/wp-settings.php"))
		{
			return "{$parent}/wp-config.php";
		}

		return null;
	}

	/**
	 * The main file of the plugin wpForo: wp-content/plugins/wpforo/wpforo.php, or wpforo.php of another plugin folder.
	 */
	protected function getPluginFile(string $path): ?string
	{
		$plugins = "{$path}/wp-content/plugins";

		foreach (array_merge(['wpforo'], $this->folders($plugins)) as $folder)
		{
			$file = "{$plugins}/{$folder}/wpforo.php";

			if (is_file($file) && preg_match('#Plugin Name:\s*wpForo\b#i', (string) file_get_contents($file, false, null, 0, 8192)))
			{
				return $file;
			}
		}

		return null;
	}

	/**
	 * Get database object
	 */
	public function getDatabase()
	{
		$config   = $this->getDBConfig();
		$database = null;

		if (!empty($config['DB_NAME']))
		{
			// The host of WordPress can name a port or a socket (localhost:3307, localhost:/tmp/mysql.sock): the driver of
			// Joomla reads them from the host.
			$app                = Factory::getApplication();
			$option['driver']   = $app->get('dbtype');
			$option['host']     = (string) ($config['DB_HOST'] ?? 'localhost');
			$option['user']     = (string) ($config['DB_USER'] ?? '');
			$option['password'] = (string) ($config['DB_PASSWORD'] ?? '');
			$option['database'] = (string) $config['DB_NAME'];
			$option['prefix']   = (string) ($config['table_prefix'] ?? 'wp_');
			$database           = $this->connect($option);
		}

		return $database;
	}

	/**
	 * The settings of the database in wp-config.php: its constants (define('DB_NAME', 'name');) and $table_prefix.
	 */
	protected function &getDBConfig()
	{
		if (!$this->dbconfig)
		{
			$file           = $this->getConfigFile((string) $this->basepath);
			$this->dbconfig = $file ? $this->readDefines($file) : [];
			$vars           = $file ? $this->readPhpConfig($file) : [];

			if (isset($vars['table_prefix']))
			{
				$this->dbconfig['table_prefix'] = (string) $vars['table_prefix'];
			}
		}

		return $this->dbconfig;
	}

	/**
	 * The constants which a PHP file defines to a literal (define('NAME', 'value');), read without running the file.
	 *
	 * @return  array<string, string|int|float|bool>  By name.
	 */
	protected function readDefines(string $file): array
	{
		if (!is_file($file) || !\is_string($code = file_get_contents($file)))
		{
			return [];
		}

		$tokens = array_values(array_filter(
			token_get_all($code),
			static fn ($token) => !\is_array($token) || !\in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
		));
		$names  = [T_STRING, T_NAME_FULLY_QUALIFIED];
		$values = [];

		foreach ($tokens as $i => $token)
		{
			if (!\is_array($token) || !\in_array($token[0], $names, true) || strtolower(ltrim($token[1], '\\')) !== 'define'
				|| ($tokens[$i + 1] ?? null) !== '(' || ($tokens[$i + 3] ?? null) !== ',' || !\in_array($tokens[$i + 5] ?? null, [')', ','], true))
			{
				continue;
			}

			$name  = $tokens[$i + 2];
			$value = $tokens[$i + 4];

			if (!\is_array($name) || $name[0] !== T_CONSTANT_ENCAPSED_STRING || !\is_array($value))
			{
				continue;
			}

			$literal = $this->literal($value);

			if ($literal !== null)
			{
				$values[(string) $this->literal($name)] = $literal;
			}
		}

		return $values;
	}

	/**
	 * The value of a literal token: a string, a number, true or false (null for anything else).
	 */
	protected function literal(array $token): string|int|float|bool|null
	{
		switch ($token[0])
		{
			case T_CONSTANT_ENCAPSED_STRING:
				$string = substr($token[1], 1, -1);

				return $token[1][0] === "'" ? strtr($string, ["\\'" => "'", '\\\\' => '\\']) : stripcslashes($string);
			case T_LNUMBER:
				return (int) $token[1];
			case T_DNUMBER:
				return (float) $token[1];
			case T_STRING:
				$word = strtolower($token[1]);

				return $word === 'true' ? true : ($word === 'false' ? false : null);
		}

		return null;
	}

	/**
	 * Full detection: the database has the forums of wpForo.
	 *
	 * @return bool
	 */
	public function detect()
	{
		if (!parent::detect())
		{
			return false;
		}

		try
		{
			$forums = (int) $this->ext_database->setQuery('SELECT COUNT(*) FROM ' . $this->table('forums'))->loadResult();
		}
		catch (\RuntimeException $e)
		{
			$this->setError($e->getMessage());
			$this->addMessage('COM_KUNENAIMPORTER_DETECT_DATABASE', $e->getMessage(), false);

			return false;
		}

		if (!$forums)
		{
			$this->setError(Text::sprintf('COM_KUNENAIMPORTER_ERROR_NOT_FOUND', $this->exttitle));
			$this->addMessage(Text::sprintf('COM_KUNENAIMPORTER_DETECT_FORUM', $this->exttitle), '0', false);

			return false;
		}

		return true;
	}

	/**
	 * The version of wpForo: the header of the plugin, or else the option wpforo_version.
	 */
	public function getVersion()
	{
		$file = $this->basepath ? $this->getPluginFile((string) $this->basepath) : null;

		if ($file && preg_match('#^[ \t/*\#@]*Version:\s*(\S+)#mi', (string) file_get_contents($file, false, null, 0, 8192), $match))
		{
			return $match[1];
		}

		return (string) $this->getOption('wpforo_version');
	}

	/**
	 * Options of WordPress (wp_options), read once.
	 *
	 * @param string|string[] $names
	 *
	 * @return mixed The value of one option (null when it is not there), or the values by name.
	 */
	protected function getOption(string|array $names)
	{
		$missing = array_diff((array) $names, array_keys($this->options));

		if ($missing)
		{
			$db    = $this->ext_database;
			$query = 'SELECT option_name, option_value FROM #__options WHERE option_name IN ('
				. implode(',', array_map([$db, 'quote'], $missing)) . ')';

			foreach ($missing as $name)
			{
				$this->options[$name] = null;
			}

			try
			{
				foreach ($db->setQuery($query)->loadObjectList() as $row)
				{
					$this->options[$row->option_name] = $row->option_value;
				}
			}
			catch (\RuntimeException $e)
			{
				$this->setError($e->getMessage());
			}
		}

		if (\is_string($names))
		{
			return $this->options[$names];
		}

		return array_intersect_key($this->options, array_flip($names));
	}

	/**
	 * A group of settings of the exported board (wpforo_topics, wpforo_posting...): an array, empty when it is not there.
	 */
	protected function getSettings(string $group): array
	{
		$value = self::unserialize($this->getOption($this->boardPrefix() . $group));

		return \is_array($value) ? $value : [];
	}

	/**
	 * A value which WordPress serialized (an array of ids, the capabilities of a user): no objects.
	 */
	protected static function unserialize($value): mixed
	{
		if (!\is_string($value) || !preg_match('#^(a|s|i|b|d):#', $value))
		{
			return $value;
		}

		$result = @unserialize($value, ['allowed_classes' => false]);

		return $result === false && $value !== 'b:0;' ? null : $result;
	}

	/**
	 * A date of wpForo (in GMT) as a Unix time: 0 for an empty date.
	 */
	protected static function timeColumn(string $column): string
	{
		return "IF({$column} > '1970-01-01', TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', {$column}), 0)";
	}

	/**
	 * The hold of Kunena of a topic or a post: 1 waits for approval. A private topic of wpForo (seen by its author and the
	 * moderators) is one too: Kunena shows a message which waits for approval to its author and the moderators.
	 */
	protected static function holdColumn(string $alias): string
	{
		return "IF({$alias}.status <> 0 OR {$alias}.private <> 0, 1, 0)";
	}

	/**
	 * Remove htmlentities, addslashes etc
	 *
	 * @param string $s String
	 */
	protected function parseText(&$s)
	{
		$s = html_entity_decode((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	/**
	 * The text of a post, a forum or a signature into BBCode: the markup of wpForo first (the line breaks, the quotes, the
	 * attached files, the spoilers, the smileys), then the shared converter of HTML.
	 *
	 * @param string   $s      The body.
	 * @param int      $postid The post of the body, for its attachments (0: none).
	 */
	protected function parseBBCode(&$s, int $postid = 0)
	{
		$s = str_replace(["\r\n", "\r"], "\n", (string) $s);
		$s = $this->convertAttachments($s, $postid);
		$s = $this->convertQuotes($s);
		$s = $this->convertLineBreaks($s);

		// A spoiler of wpForo: [spoiler title="Title"]...[/spoiler].
		$s = preg_replace('#\[spoiler\s+title\s*=\s*(["\'])(.*?)\1\s*\]#iu', '[spoiler="$2"]', $s);

		// A smiley of WordPress or of wpForo is its text.
		$s = preg_replace_callback(
			'#<img\b[^<>]*\bclass\s*=\s*["\'][^"\']*smil[^"\']*["\'][^<>]*>#iu',
			static fn (array $m): string => preg_match('#\balt\s*=\s*(["\'])(.*?)\1#isu', $m[0], $alt) ? $alt[2] : '',
			$s
		);

		$this->parseHTML($s);

		// No white space at the edges of a quote or a spoiler.
		$s = preg_replace(['#(\[(?:quote|spoiler)(?:=[^\]]*)?\])\s+#u', '#\s+(\[/(?:quote|spoiler)\])#u'], ['$1', '$1'], (string) $s);
		$s = trim($s);
	}

	/**
	 * The line breaks of wpForo (wpautop when it shows a post): a new line which is not next to a block is a line break.
	 */
	protected function convertLineBreaks(string $s): string
	{
		if (!str_contains($s, "\n"))
		{
			return $s;
		}

		$blocks = 'p|div|blockquote|pre|ul|ol|li|h[1-6]|hr|table|thead|tbody|tfoot|tr|td|th|br|dl|dt|dd|figure|figcaption';
		$parts  = preg_split('#(<pre\b.*?</pre>)#isu', $s, -1, PREG_SPLIT_DELIM_CAPTURE);

		foreach ($parts as $i => &$part)
		{
			// The text of <pre> keeps its new lines.
			if ($i % 2)
			{
				continue;
			}

			$part = preg_replace("#\s*\n\s*(</?(?:{$blocks})\b)#iu", '$1', $part);
			$part = preg_replace("#(</?(?:{$blocks})\b[^<>]*>)\s*\n\s*#iu", '$1', $part);
			$part = preg_replace('#(\[/?(?:quote|spoiler)\b[^\]]*\])\s*\n#iu', '$1', $part);
			$part = str_replace("\n", "<br>\n", $part);
		}

		return implode('', $parts);
	}

	/**
	 * The quotes of wpForo into the quotes of Kunena, [quote="Name post=12"] (the messages keep their id): the BBCode of
	 * wpForo 2, [quote data-userid="1" data-postid="12"], and the blockquote of wpForo 1, <blockquote data-userid="1"
	 * data-postid="12"><div class="wpforo-post-quote-author">...</div>. A blockquote without them is left to the converter.
	 */
	protected function convertQuotes(string $s): string
	{
		if (stripos($s, '[quote') === false && stripos($s, 'data-postid') === false && stripos($s, 'data-userid') === false)
		{
			return $s;
		}

		// The title of a quote which wpForo adds when it shows the post (a post copied from a page can have it).
		$s = preg_replace('#<div\b[^<>]*\bclass\s*=\s*["\']wpforo-post-quote-(?:author|link)["\'][^<>]*>.*?</div>#isu', '', $s);
		$s = preg_replace('#<div\b[^<>]*\bclass\s*=\s*["\']wpforo-post-quote-head["\'][^<>]*>\s*</div>#isu', '', $s);

		$s = preg_replace_callback('#\[quote(\s[^\[\]]*)?\]#iu', fn (array $m): string => $this->quoteTag($m[1] ?? ''), $s);

		// The blockquotes with the data of wpForo become [quote], the others stay (their end too).
		$stack = [];

		return preg_replace_callback(
			'#<blockquote\b([^<>]*)>|</blockquote\s*>#iu',
			function (array $m) use (&$stack): string {
				if (!isset($m[1]))
				{
					return array_pop($stack) ? '[/quote]' : $m[0];
				}

				$wpforo  = (bool) preg_match('#\bdata-(?:postid|userid)\s*=#i', $m[1]);
				$stack[] = $wpforo;

				return $wpforo ? $this->quoteTag($m[1]) : $m[0];
			},
			$s
		);
	}

	/**
	 * The opening tag of a quote of Kunena for the attributes of a quote of wpForo (data-userid, data-postid).
	 */
	protected function quoteTag(string $attributes): string
	{
		$userid = preg_match('#\bdata-userid\s*=\s*["\']?(\d+)#i', $attributes, $m) ? (int) $m[1] : 0;
		$postid = preg_match('#\bdata-postid\s*=\s*["\']?(\d+)#i', $attributes, $m) ? (int) $m[1] : 0;
		$name   = $postid ? $this->getAuthorName($postid) : '';

		if ($name === '' && $userid)
		{
			$name = $this->getUserName($userid);
		}

		// A quote of a post which is gone, of a user who is gone.
		if ($name === '')
		{
			return '[quote]';
		}

		// The name is in the HTML which the converter reads: its special characters are entities.
		$name = htmlspecialchars(str_replace(['"', '[', ']'], '', $name), ENT_QUOTES | ENT_HTML5, 'UTF-8');

		return '[quote="' . $name . ($postid ? " post={$postid}" : '') . '"]';
	}

	/**
	 * The name of the author of a post (for a quote): the display name of the user, or the name of the guest.
	 */
	protected function getAuthorName(int $id): string
	{
		if (!isset($this->authors[$id]))
		{
			$query = 'SELECT IF(p.userid > 0, u.display_name, p.name)
				FROM ' . $this->table('posts') . " AS p
				LEFT JOIN #__users AS u ON u.ID = p.userid
				WHERE p.postid = {$id}";

			try
			{
				$name = (string) $this->ext_database->setQuery($query)->loadResult();
			}
			catch (\RuntimeException $e)
			{
				$name = '';
			}

			$this->authors[$id] = html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}

		return $this->authors[$id];
	}

	/**
	 * The display name of a user (for a quote of a post which is gone).
	 */
	protected function getUserName(int $id): string
	{
		if (!isset($this->userNames[$id]))
		{
			try
			{
				$name = (string) $this->ext_database->setQuery("SELECT display_name FROM #__users WHERE ID = {$id}")->loadResult();
			}
			catch (\RuntimeException $e)
			{
				$name = '';
			}

			$this->userNames[$id] = html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}

		return $this->userNames[$id];
	}

	/**
	 * The attached files of a body: the default attachments of wpForo, a link (in a div with the id wpfa-<id of the file in the
	 * media library>) to wp-content/uploads/wpforo/default_attachments. A file in a quote is the file of the quoted post.
	 *
	 * @return array<int, array{match: string, offset: int, own: bool, id: int, url: string, name: string}>
	 */
	protected function scanAttachments(string $body, int $postid): array
	{
		if (stripos($body, 'wpforo-default-attachment') === false)
		{
			return [];
		}

		$pattern = '#\[quote\b[^\[\]]*\]|\[/quote\]|<blockquote\b[^<>]*>|</blockquote\s*>'
			. '|<div\b[^<>]*\bwpfa-(\d+)\b[^<>]*>\s*(<a\b[^<>]*\bwpforo-default-attachment\b[^<>]*>.*?</a>)\s*</div>'
			. '|(<a\b[^<>]*\bwpforo-default-attachment\b[^<>]*>.*?</a>)#isu';

		preg_match_all($pattern, $body, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

		$depth = 0;
		$files = [];
		$seen  = [];
		$index = 0;

		foreach ($matches as $m)
		{
			$tag = $m[0][0];

			if ($m[2][0] === null && $m[3][0] === null)
			{
				$depth = max(0, $depth + ($tag[1] === '/' ? -1 : 1));

				continue;
			}

			$link  = $m[2][0] ?? $m[3][0];
			$media = (int) ($m[1][0] ?? 0);
			$url   = preg_match('#\bhref\s*=\s*(["\'])(.*?)\1#isu', $link, $href) ? html_entity_decode($href[2], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
			$name  = trim(html_entity_decode(strip_tags($link), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\n\u{a0}");

			if ($name === '' && preg_match('#\btitle\s*=\s*(["\'])(.*?)\1#isu', $link, $title))
			{
				$name = html_entity_decode($title[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
			}

			// A file of the post is in the uploads of wpForo: a link elsewhere stays a link.
			$own = $depth === 0 && $postid > 0 && $this->uploadFile($url, 'default_attachments') !== '';
			$id  = 0;

			if ($own)
			{
				// The id of the file in the media library, or one which is made of the id of the post.
				$id = $media > 0 ? $media : ($index < self::SYNTHETIC_PER_POST ? $this->getSyntheticBase() + $postid * self::SYNTHETIC_PER_POST + $index++ : 0);

				if (!$id || isset($seen[$id]))
				{
					$own = false;
					$id  = 0;
				}
				else
				{
					$seen[$id] = true;
				}
			}

			$files[] = ['match' => $m[0][0], 'offset' => (int) $m[0][1], 'own' => $own, 'id' => $id, 'url' => $url,
				'name' => $name !== '' ? $name : basename((string) parse_url($url, PHP_URL_PATH))];
		}

		return $files;
	}

	/**
	 * The first id of the attachments which are not in the media library: after the posts of WordPress (whose ids the files
	 * of the media library have), so that the ids of the two kinds never meet.
	 */
	protected function getSyntheticBase(): int
	{
		if ($this->syntheticBase === null)
		{
			try
			{
				$this->syntheticBase = 1 + (int) $this->ext_database->setQuery('SELECT MAX(ID) FROM #__posts')->loadResult();
			}
			catch (\RuntimeException $e)
			{
				$this->syntheticBase = 1;
			}
		}

		return $this->syntheticBase;
	}

	/**
	 * The attached files of a post into [attachment=<id>]<name>[/attachment] (the attachments keep the id of their file),
	 * the files of a quoted post into a link.
	 */
	protected function convertAttachments(string $body, int $postid): string
	{
		$files = $this->scanAttachments($body, $postid);

		// From the end: the offsets stay right.
		foreach (array_reverse($files) as $file)
		{
			$name = htmlspecialchars(str_replace(['[', ']'], '', $file['name']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$text = $file['own']
				? "<p>[attachment={$file['id']}]{$name}[/attachment]</p>"
				: '<p><a href="' . htmlspecialchars($file['url'], ENT_QUOTES | ENT_HTML5, 'UTF-8') . "\">{$name}</a></p>";
			$body = substr_replace($body, $text, $file['offset'], \strlen($file['match']));
		}

		return $body;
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
		$query = "SELECT ID FROM #__users WHERE user_login={$this->ext_database->quote($joomlauser->username)}";

		$this->ext_database->setQuery($query);

		return (int) $this->ext_database->loadResult();
	}

	/**
	 * The roles of the users in the site: the capabilities of WordPress ({prefix}capabilities).
	 *
	 * @return array<int, string[]> The roles by user id.
	 */
	protected function getRoles(): array
	{
		if ($this->roles === null)
		{
			$this->roles = [];
			$key         = $this->ext_database->getPrefix() . 'capabilities';
			$query       = "SELECT user_id, meta_value FROM #__usermeta WHERE meta_key = {$this->ext_database->quote($key)}";

			foreach ($this->getExportData($query) as $row)
			{
				$caps = self::unserialize($row->meta_value);

				if (\is_array($caps))
				{
					$this->roles[(int) $row->user_id] = array_keys(array_filter($caps));
				}
			}
		}

		return $this->roles;
	}

	/**
	 * Count total number of users to be exported
	 */
	public function countUsers()
	{
		return $this->getCount('SELECT COUNT(*) FROM #__users');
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
		$lastkey = (int) $lastkey;
		$blocked = self::BLOCKED_STATUSES;
		$admin   = self::GROUP_ADMIN;

		// A multisite marks the users of spam and the deleted users.
		$spam    = $this->hasColumn('#__users', 'spam') ? ' OR u.spam > 0' : '';
		$deleted = $this->hasColumn('#__users', 'deleted') ? ' OR u.deleted > 0' : '';
		$query   = "SELECT
			u.ID AS extid,
			u.user_login AS extusername,
			u.display_name AS name,
			u.user_login AS username,
			u.user_email AS email,
			u.user_pass AS password,
			IF(pr.groupid = {$admin}, 'Administrator', 'Registered') AS usertype,
			IF(u.user_status > 0{$spam}{$deleted} OR pr.status IN ({$blocked}), 1, 0) AS block,
			u.user_registered AS registerDate,
			IFNULL(pr.online_time, 0) AS online_time,
			NULL AS params
		FROM #__users AS u
		LEFT JOIN {$this->table('profiles')} AS pr ON pr.userid = u.ID
		WHERE u.ID > {$lastkey}
		ORDER BY u.ID ASC";
		$result  = $this->getExportData($query, 0, $limit, 'extid');
		$roles   = $this->getRoles();

		foreach ($result as &$row)
		{
			$this->parseText($row->name);
			$this->parseText($row->username);
			$this->parseText($row->extusername);
			$this->parseText($row->email);

			if (\in_array('administrator', $roles[(int) $row->extid] ?? [], true))
			{
				$row->usertype = 'Administrator';
			}

			// The users of WordPress: the hash of WordPress (the same as the users of bbPress), which bbPress checks.
			$row->password      = $row->password !== '' ? 'bbpress::' . $row->password : '';
			$row->lastvisitDate = (int) $row->online_time > 0 ? gmdate('Y-m-d H:i:s', (int) $row->online_time) : '0000-00-00 00:00:00';
			unset($row->online_time);
		}

		return $result;
	}

	/**
	 * The folder of the uploads of WordPress: the option upload_path, or wp-content/uploads.
	 */
	protected function getUploadPath(): string
	{
		$path = trim((string) $this->getOption('upload_path'));

		if ($path === '')
		{
			return "{$this->basepath}/wp-content/uploads";
		}

		return preg_match('#^([a-zA-Z]:)?[/\\\\]#', $path) ? rtrim($path, '/\\') : "{$this->basepath}/" . trim($path, '/\\');
	}

	/**
	 * The file of an address in the uploads of wpForo (wp-content/uploads/wpforo/<folder>/..., wpforo_N for the board N), or
	 * '' when the address is elsewhere.
	 */
	protected function uploadFile(string $url, string $folder): string
	{
		$path = rawurldecode((string) parse_url($url, PHP_URL_PATH));

		if (!preg_match('#/(wpforo(?:_\d+)?)/' . preg_quote($folder, '#') . '/(.+)$#', $path, $m) || str_contains($m[2], '..'))
		{
			return '';
		}

		return $this->getUploadPath() . "/{$m[1]}/{$folder}/{$m[2]}";
	}

	/**
	 * Count total number of user profiles to be exported
	 */
	public function countUserProfile()
	{
		return $this->getCount('SELECT COUNT(*) FROM #__users');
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
		$lastkey = (int) $lastkey;
		$query   = "SELECT
			u.ID AS userid,
			'flat' AS view,
			pr.signature,
			0 AS moderator,
			NULL AS banned,
			0 AS ordering,
			(SELECT COUNT(*) FROM {$this->table('posts')} AS p WHERE p.userid = u.ID AND p.status = 0 AND p.private = 0) AS posts,
			pr.avatar,
			0 AS karma,
			0 AS karma_time,
			0 AS uhits,
			0 AS gender,
			pr.about AS personalText,
			pr.location,
			u.user_url AS websiteurl,
			u.user_url AS websitename,
			0 AS `rank`,
			1 AS hideEmail,
			1 AS showOnline,
			pr.groupid,
			pr.secondary_groupids
		FROM #__users AS u
		LEFT JOIN {$this->table('profiles')} AS pr ON pr.userid = u.ID
		WHERE u.ID > {$lastkey}
		ORDER BY u.ID ASC";
		$result  = $this->getExportData($query, 0, $limit, 'userid');

		foreach ($result as &$row)
		{
			$row->moderator = (int) $this->isModerator($row->groupid, $row->secondary_groupids);
			$this->parseBBCode($row->signature);

			// The about of wpForo is a text of the profile: the personal text of Kunena is one line.
			$about = trim(preg_replace('#\s+#u', ' ', html_entity_decode(strip_tags((string) $row->personalText), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
			$row->personalText = mb_substr($about, 0, 255);
			$this->parseText($row->location);
			$this->parseText($row->websiteurl);
			$row->websitename = preg_replace('#^https?://(www\.)?|/$#i', '', (string) $row->websiteurl);

			// An avatar which was uploaded to wpForo is copied, an avatar of another site (Gravatar) is not.
			$avatar      = (string) $row->avatar;
			$file        = $avatar !== '' ? $this->uploadFile($avatar, 'avatars') : '';
			$row->avatar = '';

			if ($file !== '' && is_file($file) && preg_match('#\.(jpe?g|png|gif|webp)$#i', $file, $ext))
			{
				$row->copypath = $file;
				$row->avatar   = 'users/avatar' . $row->userid . '.' . strtolower($ext[1]);
			}

			unset($row->groupid, $row->secondary_groupids);
		}

		return $result;
	}

	/**
	 * Whether the group or a secondary group of a profile is the group of the moderators.
	 */
	protected function isModerator($groupid, $secondary): bool
	{
		$groups = array_map('intval', preg_split('#[\s,]+#', (string) $secondary, -1, PREG_SPLIT_NO_EMPTY));

		return (int) $groupid === self::GROUP_MODERATOR || \in_array(self::GROUP_MODERATOR, $groups, true);
	}

	/**
	 * Count total number of sessions to be exported
	 */
	public function countSessions()
	{
		return $this->getCount("SELECT COUNT(*) FROM {$this->table('profiles')} AS pr INNER JOIN #__users AS u ON u.ID = pr.userid WHERE pr.online_time > 0");
	}

	/**
	 * Export user session information: the last visit of the users.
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
			pr.userid AS userid,
			NULL AS allowed,
			pr.online_time AS lasttime,
			'na' AS readtopics,
			pr.online_time AS currvisit
		FROM {$this->table('profiles')} AS pr
		INNER JOIN #__users AS u ON u.ID = pr.userid
		WHERE pr.online_time > 0
		ORDER BY pr.userid";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total number of categories to be exported
	 */
	public function countCategories()
	{
		return $this->getCount('SELECT COUNT(*) FROM ' . $this->table('forums'));
	}

	/**
	 * Export sections and categories
	 *
	 * Returns list of category objects containing database fields
	 * to #__kunena_categories.
	 *
	 * The access of a forum is in its permissions: the access of each group (no_access, read_only, standard, moderator, full).
	 * A forum which the guests cannot see is for the registered users, a forum which the registered users cannot see either is
	 * special. A forum where the registered users can only read is locked.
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
			f.forumid AS id,
			f.parentid AS parent_id,
			f.title AS name,
			f.slug AS alias,
			0 AS icon_id,
			0 AS locked,
			'joomla.level' AS accesstype,
			1 AS access,
			0 AS pub_access,
			1 AS pub_recurse,
			0 AS admin_access,
			1 AS admin_recurse,
			f.`order` AS ordering,
			IF(f.status = 1, 1, 0) AS published,
			null AS channels,
			0 AS checked_out,
			'0000-00-00 00:00:00' AS checked_out_time,
			0 AS review,
			0 AS allow_anonymous,
			0 AS post_anonymous,
			0 AS hits,
			f.description,
			'' AS headerdesc,
			'' AS class_sfx,
			0 AS allow_polls,
			'' AS topic_ordering,
			0 AS last_topic_id,
			0 AS last_post_id,
			0 AS last_post_time,
			'' AS params,
			f.permissions
		FROM {$this->table('forums')} AS f
		WHERE f.forumid > {$lastkey}
		ORDER BY f.forumid ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$permissions = self::unserialize($row->permissions);
			$permissions = \is_array($permissions) ? $permissions : [];
			$guest       = (string) ($permissions[self::GROUP_GUEST] ?? 'read_only');
			$registered  = (string) ($permissions[self::GROUP_REGISTERED] ?? 'standard');

			if ($guest === 'no_access')
			{
				$row->access = $registered === 'no_access' ? 3 : 2;
			}

			$row->locked = (int) ($registered === 'read_only');

			$this->parseText($row->name);
			$row->alias = OutputFilter::stringURLSafe(urldecode((string) $row->alias) ?: $row->name);
			$this->parseBBCode($row->description);
			unset($row->permissions);
		}

		return $result;
	}

	/**
	 * The ids of the exported categories.
	 *
	 * @return array<int, true>
	 */
	protected function getCategoryIds(): array
	{
		if ($this->categoryIds === null)
		{
			$this->categoryIds = [];

			foreach ($this->getExportData('SELECT forumid FROM ' . $this->table('forums')) as $row)
			{
				$this->categoryIds[(int) $row->forumid] = true;
			}
		}

		return $this->categoryIds;
	}

	/**
	 * The moderators of every forum: the users of the group Moderator (or with it as a secondary group).
	 *
	 * @return object[] (user_id, category_id, role)
	 */
	protected function getModerators(): array
	{
		$moderators = [];
		$query      = "SELECT pr.userid, pr.groupid, pr.secondary_groupids
			FROM {$this->table('profiles')} AS pr
			INNER JOIN #__users AS u ON u.ID = pr.userid
			ORDER BY pr.userid";

		foreach ($this->getExportData($query) as $row)
		{
			if ($this->isModerator($row->groupid, $row->secondary_groupids))
			{
				$moderators[] = (object) ['user_id' => (int) $row->userid, 'category_id' => 0, 'role' => 1];
			}
		}

		return $moderators;
	}

	/**
	 * Count total number of moderator columns to be exported
	 */
	public function countUserCategories_Role()
	{
		return \count($this->getModerators());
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
		$result = \array_slice($this->getModerators(), (int) $start, $limit ? (int) $limit : null);

		return $result;
	}

	/**
	 * The subscriptions of the users to the forums: a forum (forum: its topics, forum-topic: its topics and posts), or every
	 * forum (forums, forums-topics), which is a subscription to each category in Kunena. The subscriptions of the guests (an
	 * email) are not exported.
	 *
	 * @return array<int, array{0: int, 1: int}> The pairs (user id, category id).
	 */
	protected function getCategorySubscriptions(): array
	{
		$categories = $this->getCategoryIds();
		$pairs      = [];
		$query      = "SELECT s.userid, s.itemid, s.type
			FROM {$this->table('subscribes')} AS s
			INNER JOIN #__users AS u ON u.ID = s.userid
			WHERE s.active = 1 AND s.type IN ('forum', 'forum-topic', 'forums', 'forums-topics')
			ORDER BY s.userid, s.subid";

		foreach ($this->getExportData($query) as $row)
		{
			$userid = (int) $row->userid;
			$items  = str_starts_with((string) $row->type, 'forums') ? array_keys($categories) : [(int) $row->itemid];

			foreach ($items as $catid)
			{
				if (isset($categories[$catid]))
				{
					$pairs["{$userid}:{$catid}"] = [$userid, $catid];
				}
			}
		}

		return array_values($pairs);
	}

	/**
	 * Count total number of category subscription columns to be exported
	 */
	public function countUserCategories_Subscribed()
	{
		return \count($this->getCategorySubscriptions());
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
		$result = [];

		foreach (\array_slice($this->getCategorySubscriptions(), (int) $start, $limit ? (int) $limit : null) as [$userid, $catid])
		{
			$result[] = (object) ['user_id' => $userid, 'category_id' => $catid, 'subscribed' => 1];
		}

		return $result;
	}

	/**
	 * The subscriptions of the users to topics.
	 */
	protected function topicSubscriptionsFrom(): string
	{
		return "{$this->table('subscribes')} AS s
			INNER JOIN #__users AS u ON u.ID = s.userid
			INNER JOIN {$this->table('topics')} AS t ON t.topicid = s.itemid
			WHERE s.active = 1 AND s.type = 'topic'";
	}

	/**
	 * Count total number of topic subscriptions to be exported
	 */
	public function countUserTopics_Subscribed()
	{
		return $this->getCount("SELECT COUNT(DISTINCT s.userid, s.itemid) FROM {$this->topicSubscriptionsFrom()}");
	}

	/**
	 * Export topic subscriptions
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
		$query = "SELECT DISTINCT
			s.userid AS user_id,
			s.itemid AS topic_id,
			1 AS subscribed
		FROM {$this->topicSubscriptionsFrom()}
		ORDER BY s.userid, s.itemid";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * The bookmarks of the users (a post of the board) are the favorites of Kunena (its topic).
	 */
	protected function favoritesFrom(): string
	{
		return "{$this->table('bookmarks')} AS b
			INNER JOIN #__users AS u ON u.ID = b.userid
			INNER JOIN {$this->table('posts')} AS p ON p.postid = b.postid
			INNER JOIN {$this->table('topics')} AS t ON t.topicid = p.topicid
			WHERE b.status = 1 AND b.boardid = {$this->boardid}";
	}

	/**
	 * Count total number of favorites to be exported
	 */
	public function countFavorites()
	{
		return $this->getCount("SELECT COUNT(DISTINCT b.userid, p.topicid) FROM {$this->favoritesFrom()}");
	}

	/**
	 * Export favorites
	 *
	 * Returns list of favorites (thread, userid), a column of #__kunena_user_topics.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportFavorites($start = 0, $limit = 0)
	{
		$query = "SELECT DISTINCT
			b.userid AS userid,
			p.topicid AS thread
		FROM {$this->favoritesFrom()}
		ORDER BY b.userid, p.topicid";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of topics to be exported
	 */
	public function countTopics()
	{
		return $this->getCount('SELECT COUNT(*) FROM ' . $this->table('topics'));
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
		$posts   = $this->table('posts');
		$query   = "SELECT
			t.topicid AS id,
			t.forumid AS category_id,
			t.title AS subject,
			0 AS icon_id,
			IF(t.closed > 0, 1, 0) AS locked,
			" . self::holdColumn('t') . " AS hold,
			IF(t.type > 0, 1, 0) AS ordering,
			(SELECT COUNT(*) FROM {$posts} AS c WHERE c.topicid = t.topicid AND c.status = 0) AS posts,
			t.views AS hits,
			0 AS attachments,
			0 AS poll_id,
			0 AS moved_id,
			IFNULL(fp.postid, t.first_postid) AS first_post_id,
			" . self::timeColumn('IFNULL(fp.created, t.created)') . " AS first_post_time,
			t.userid AS first_post_userid,
			fp.body AS first_post_message,
			IF(t.userid = 0, t.name, '') AS first_post_guest_name,
			(SELECT c.postid FROM {$posts} AS c WHERE c.topicid = t.topicid AND c.status = 0
				ORDER BY c.created DESC, c.postid DESC LIMIT 1) AS last_post_id,
			0 AS last_post_time,
			0 AS last_post_userid,
			'' AS last_post_message,
			'' AS last_post_guest_name,
			'' AS params
		FROM {$this->table('topics')} AS t
		LEFT JOIN {$posts} AS fp ON fp.postid = t.first_postid
		WHERE t.topicid > {$lastkey}
		ORDER BY t.topicid ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');
		$last    = array_filter(array_map(static fn ($row) => (int) $row->last_post_id, $result));
		$replies = [];

		if ($last)
		{
			$query   = 'SELECT
				r.postid AS id,
				' . self::timeColumn('r.created') . " AS time,
				r.userid,
				r.body AS message,
				IF(r.userid = 0, r.name, '') AS guest_name
			FROM {$posts} AS r
			WHERE r.postid IN (" . implode(',', $last) . ')';
			$replies = $this->getExportData($query, 0, 0, 'id');
		}

		foreach ($result as &$row)
		{
			$this->parseText($row->subject);
			$this->parseText($row->first_post_guest_name);
			$this->parseBBCode($row->first_post_message, (int) $row->first_post_id);
			$row->first_post_guest_name = (string) $row->first_post_guest_name;

			$reply = $replies[(int) $row->last_post_id] ?? null;

			if ($reply && (int) $reply->id !== (int) $row->first_post_id)
			{
				$row->last_post_time       = $reply->time;
				$row->last_post_userid     = $reply->userid;
				$row->last_post_message    = $reply->message;
				$row->last_post_guest_name = (string) $reply->guest_name;
				$this->parseText($row->last_post_guest_name);
				$this->parseBBCode($row->last_post_message, (int) $reply->id);
			}
			else
			{
				// No reply: the topic is its last message.
				$row->last_post_id         = $row->first_post_id;
				$row->last_post_time       = $row->first_post_time;
				$row->last_post_userid     = $row->first_post_userid;
				$row->last_post_message    = $row->first_post_message;
				$row->last_post_guest_name = $row->first_post_guest_name;
			}
		}

		return $result;
	}

	/**
	 * The posts which are messages: the posts of the topics of the board.
	 */
	protected function messageFrom(): string
	{
		return "{$this->table('posts')} AS p
			INNER JOIN {$this->table('topics')} AS t ON t.topicid = p.topicid";
	}

	/**
	 * Count total number of messages to be exported
	 */
	public function countMessages()
	{
		return $this->getCount("SELECT COUNT(*) FROM {$this->messageFrom()}");
	}

	/**
	 * Export messages
	 *
	 * Returns list of message objects containing database fields
	 * to #__kunena_messages (and #__kunena_messages_text.message).
	 *
	 * The first post is the first message of its topic (parent 0), a post answers its parent (a comment of the Q&A and the
	 * threaded layouts), or else the first post. The last edit is in the activity of wpForo (edit_post, edit_topic for the
	 * first post).
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportMessages($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey  = (int) $lastkey;
		$activity = $this->table('activity');
		$edit     = "(SELECT a.%s FROM {$activity} AS a WHERE (a.type = 'edit_post' AND a.itemid = p.postid)
			OR (a.type = 'edit_topic' AND a.itemid = t.topicid AND p.postid = t.first_postid) ORDER BY a.date DESC, a.id DESC LIMIT 1)";
		$query    = "SELECT
			p.postid AS id,
			IF(p.postid = t.first_postid, 0, IF(p.parentid > 0, p.parentid, t.first_postid)) AS parent,
			p.topicid AS thread,
			t.forumid AS catid,
			IF(p.userid > 0, IFNULL(u.display_name, p.name), p.name) AS name,
			p.userid AS userid,
			IF(p.userid > 0, IFNULL(u.user_email, p.email), p.email) AS email,
			p.title AS subject,
			" . self::timeColumn('p.created') . " AS time,
			'' AS ip,
			0 AS topic_emoticon,
			IF(p.postid = t.first_postid AND t.closed > 0, 1, 0) AS locked,
			" . self::holdColumn('p') . " AS hold,
			IF(p.postid = t.first_postid AND t.type > 0, 1, 0) AS ordering,
			0 AS hits,
			0 AS moved,
			" . \sprintf($edit, 'userid') . ' AS modified_by,
			' . \sprintf($edit, 'date') . " AS modified_time,
			'' AS modified_reason,
			p.body AS message
		FROM {$this->messageFrom()}
		LEFT JOIN #__users AS u ON u.ID = p.userid
		WHERE p.postid > {$lastkey}
		ORDER BY p.postid ASC";
		$result   = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$this->parseText($row->name);
			$this->parseText($row->email);
			$this->parseText($row->subject);
			$row->parent        = (int) $row->parent;
			$row->modified_by   = (int) $row->modified_by;
			$row->modified_time = (int) $row->modified_time;
			$this->parseBBCode($row->message, (int) $row->id);
		}

		return $result;
	}

	/**
	 * The posts which can have attached files, from a post on.
	 *
	 * @return object[] (postid, userid, body)
	 */
	protected function getAttachmentPosts(int $after = 0, int $limit = 0): array
	{
		$query = "SELECT p.postid, p.userid, p.body
			FROM {$this->messageFrom()}
			WHERE p.body LIKE '%wpforo-default-attachment%' AND p.postid > {$after}
			ORDER BY p.postid ASC";

		return $this->getExportData($query, 0, $limit);
	}

	/**
	 * Count total number of attachments to be exported
	 */
	public function countAttachments()
	{
		$count = 0;
		$after = 0;

		do
		{
			$posts = $this->getAttachmentPosts($after, 500);

			foreach ($posts as $post)
			{
				$after  = (int) $post->postid;
				$count += \count(array_filter($this->scanAttachments((string) $post->body, $after), static fn ($file) => $file['own']));
			}
		}
		while (\count($posts) === 500);

		return $count;
	}

	/**
	 * Export attachments in messages
	 *
	 * The default attachments of wpForo are links in the body of the post to wp-content/uploads/wpforo/default_attachments,
	 * whose div has the id of the file in the media library of WordPress (wpfa-<id>). The attachments keep that id (a file
	 * which is not in the media library gets one which is made of the id of its post), so that the message can show it
	 * where it was. The batch is of posts: the key of a row is <post id>:<n>, the next batch starts after the post.
	 *
	 * @param int        $start   Pagination start
	 * @param int        $limit   Pagination limit
	 * @param int|string $lastkey Last migrated key.
	 *
	 * @return array
	 */
	public function &exportAttachments($start = 0, $limit = 0, $lastkey = 0)
	{
		$after  = (int) $lastkey;
		$result = [];

		// A batch of posts whose files are all quotes gives no row: the next batch is read then (no row ends the import).
		do
		{
			$posts = $this->getAttachmentPosts($after, (int) $limit);

			foreach ($posts as $post)
			{
				$after = (int) $post->postid;

				foreach ($this->scanAttachments((string) $post->body, $after) as $n => $file)
				{
					if (!$file['own'])
					{
						continue;
					}

					$file['name'] = str_replace(['/', '\\'], '_', $file['name']);
					$copypath     = $this->uploadFile($file['url'], 'default_attachments');
					$extension    = strtolower(pathinfo($file['name'] ?: $copypath, PATHINFO_EXTENSION));

					$result["{$after}:{$n}"] = (object) [
						'id'            => $file['id'],
						'mesid'         => $after,
						'userid'        => (int) $post->userid,
						'hash'          => null,
						'size'          => $copypath !== '' && is_file($copypath) ? (int) filesize($copypath) : 0,
						'folder'        => 'wpforo',
						'filetype'      => self::mimeType($extension),
						'filename'      => $file['id'] . '_' . preg_replace('/[^\w.\-]+/u', '_', basename($copypath ?: $file['name'])),
						'filename_real' => $file['name'],
						'caption'       => '',
						'copypath'      => $copypath,
					];
				}
			}
		}
		while (!$result && $limit && \count($posts) === (int) $limit);

		return $result;
	}

	/**
	 * The type of a file by its extension (the attachments of wpForo do not keep it).
	 */
	protected static function mimeType(string $extension): string
	{
		return [
			'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
			'bmp' => 'image/bmp', 'svg' => 'image/svg+xml', 'pdf' => 'application/pdf', 'zip' => 'application/zip',
			'txt' => 'text/plain', 'doc' => 'application/msword', 'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4',
			'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		][$extension] ?? 'application/octet-stream';
	}

	/**
	 * The likes of the posts (the positive reactions of wpForo 2: up, and the reactions which a plugin adds) by users, but
	 * not of their own post. The time of a like is the time of its notification when wpForo still has it, else the time
	 * of the post (wpForo does not keep it).
	 */
	protected function thankyouFrom(): string
	{
		return "{$this->table('reactions')} AS r
			INNER JOIN ({$this->messageFrom()}) ON p.postid = r.postid
			INNER JOIN #__users AS u ON u.ID = r.userid
			WHERE r.reaction > 0 AND r.type <> 'down' AND r.userid > 0 AND r.userid <> p.userid";
	}

	/**
	 * Count total number of thank-yous to be exported
	 */
	public function countThankyou()
	{
		return $this->getCount("SELECT COUNT(DISTINCT r.postid, r.userid) FROM {$this->thankyouFrom()}");
	}

	/**
	 * Export thank-yous
	 *
	 * Returns list of thank-yous (postid, userid, targetuserid, time) to #__kunena_thankyou.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportThankyou($start = 0, $limit = 0)
	{
		$activity = $this->table('activity');
		$query    = "SELECT
			r.postid,
			r.userid,
			MIN(p.userid) AS targetuserid,
			IFNULL((SELECT MAX(a.date) FROM {$activity} AS a WHERE a.itemtype = 'alert' AND a.type IN ('new_like', 'new_reaction')
				AND a.itemid = r.postid AND a.itemid_second = r.userid), " . self::timeColumn('MIN(p.created)') . ") AS time
		FROM {$this->thankyouFrom()}
		GROUP BY r.postid, r.userid
		ORDER BY r.postid, r.userid";
		$result   = $this->getExportData($query, $start, $limit);

		foreach ($result as &$row)
		{
			$row->time = gmdate('Y-m-d H:i:s', (int) $row->time);
		}

		return $result;
	}

	/**
	 * The old addresses of the forums, the topics and the profiles: their slug and their id.
	 */
	protected function redirectsQuery(): string
	{
		$profiles = $this->getProfileSettings();
		$user     = ($profiles['url_structure'] ?? 'nicename') === 'id' ? 'CAST(u.ID AS CHAR)' : 'u.user_nicename';

		// The tables of WordPress and of wpForo can have other collations: the slugs are compared as they are.
		$slug = static fn (string $column): string => "CONVERT({$column} USING utf8mb4) COLLATE utf8mb4_bin";

		return "SELECT 'category' AS type, {$slug('f.slug')} AS slug, f.forumid AS id, 1 AS kind FROM {$this->table('forums')} AS f WHERE f.slug <> ''
			UNION ALL SELECT 'topic', {$slug('t.slug')}, t.topicid, 2 FROM {$this->table('topics')} AS t WHERE t.slug <> ''
			UNION ALL SELECT 'user', {$slug($user)}, u.ID, 3 FROM #__users AS u WHERE u.user_nicename <> ''";
	}

	/**
	 * The settings of the profiles (shared by the boards): the address of a profile has the nicename or the id of the user.
	 */
	protected function getProfileSettings(): array
	{
		$value = self::unserialize($this->getOption('wpforo_profiles'));

		return \is_array($value) ? $value : [];
	}

	/**
	 * Count total number of old addresses to be exported
	 */
	public function countRedirects()
	{
		return $this->getCount("SELECT COUNT(*) FROM ({$this->redirectsQuery()}) AS r");
	}

	/**
	 * Export the old addresses: the slugs of the forums, the topics and the users (as in the address: a slug with letters
	 * which are not ASCII is percent-encoded, as WordPress keeps it), with their id.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportRedirects($start = 0, $limit = 0)
	{
		$rows   = $this->getExportData("SELECT r.type, r.slug, r.id FROM ({$this->redirectsQuery()}) AS r ORDER BY r.kind, r.id", $start, $limit);
		$result = [];
		$key    = (int) $start;

		foreach ($rows as $row)
		{
			$result[++$key] = (object) ['type' => (string) $row->type, 'slug' => (string) $row->slug, 'id' => (int) $row->id];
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
		$config = [];

		if ($start)
		{
			return $config;
		}

		$options = $this->getOption(['blogname', 'admin_email']);
		$topics  = $this->getSettings('topics');
		$posting = $this->getSettings('posting');
		$title   = null;

		try
		{
			$title = $this->ext_database->setQuery("SELECT title FROM {$this->table('boards')} WHERE boardid = {$this->boardid}")->loadResult();
		}
		catch (\RuntimeException $e)
		{
		}

		$title = (string) $title !== '' ? $title : ($options['blogname'] ?? null);

		// The times of the export are in UTC.
		$config['timedelta'] = 0;

		$config['id']                = 1;
		$config['board_title']       = $title !== null && $title !== '' ? html_entity_decode((string) $title, ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
		$config['email']             = ($options['admin_email'] ?? '') !== '' ? $options['admin_email'] : null;
		$config['threads_per_page']  = isset($topics['topics_per_page']) ? (int) $topics['topics_per_page'] : null;
		$config['messages_per_page'] = isset($topics['posts_per_page']) ? (int) $topics['posts_per_page'] : null;

		// wpForo and Kunena lock the edit after some seconds.
		$config['useredittime'] = isset($posting['edit_own_post_durr']) ? (int) $posting['edit_own_post_durr'] : null;

		$result = ['1' => $config];

		return $result;
	}
}
