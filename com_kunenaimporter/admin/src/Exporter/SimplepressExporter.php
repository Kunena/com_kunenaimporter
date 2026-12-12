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
use DOMText;
use Joomla\CMS\Factory;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\CMS\Language\Text;

/**
 * Simple:Press Exporter Class
 *
 * Simple:Press is a forum plugin of WordPress with tables of its own ({prefix}sfgroups, sfforums, sftopics, sfposts,
 * sfmembers...); its users are the users of WordPress. The groups are the top categories of Kunena: their ids follow the
 * highest forum id (a forum keeps its id). The posts are HTML whose new lines are line breaks.
 *
 * @todo Polls (the premium plugin Polls, tables sfpolls*), private messages and the user groups are not exported
 * @todo Multisite: only the tables of the prefix of wp-config.php are read
 */
class SimplepressExporter extends Exporter
{
	/**
	 * Extension name
	 *
	 * @var string
	 */
	public $extname = 'simplepress';

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = 'Simple:Press';

	/**
	 * External application
	 *
	 * @var bool
	 */
	public $external = true;

	/**
	 * Minimum required version: Simple:Press 6.0 (a site of 5.x upgrades to 6 first: 6.0 added sfuseractivitytype).
	 *
	 * @var string or null
	 */
	protected $versionmin = '6.0';

	/**
	 * Maximum accepted version: 6.11 was tested; a 7.0 is refused until it is tested.
	 *
	 * @var string or null
	 */
	protected $versionmax = '6.99.999';

	/**
	 * The most attachments of one post: the id of an attachment is the id of its post * 100 + its number in the post.
	 */
	protected const MAX_FILES = 99;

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
	protected $options = array();

	/**
	 * The options of Simple:Press (sfoptions) which were read, by name, unserialized.
	 *
	 * @var array
	 */
	protected $spoptions = array();

	/**
	 * The tables of the forum which were checked, by name.
	 *
	 * @var array
	 */
	protected $tables = array();

	/**
	 * The highest forum id: the groups follow it (null until read).
	 *
	 * @var int|null
	 */
	protected $maxForum = null;

	/**
	 * The roles of WordPress of the users, by user id (null until read).
	 *
	 * @var array|null
	 */
	protected $roles = null;

	/**
	 * The moderators (user_id, category_id, role), null until read.
	 *
	 * @var array|null
	 */
	protected $moderators = null;

	/**
	 * The code of the smileys of Simple:Press, by file name (null until read).
	 *
	 * @var array|null
	 */
	protected $smileys = null;

	/**
	 * The user ids by display name (for the author of an edit; 0 for a name of more users), null until read.
	 *
	 * @var array|null
	 */
	protected $memberNames = null;

	/**
	 * The posts of the topic of the last quote: topic id, and the names of the authors by post id.
	 *
	 * @var array
	 */
	protected $quoteTopic = array(0, array());

	/**
	 * The files of the post which is being converted (local path => attachment row).
	 *
	 * @var array
	 */
	protected $postFiles = array();

	/**
	 * The addresses of Simple:Press, for the redirect of its old links. The forum is a page of WordPress: its slug
	 * (/forum/ by default) can be anything, so the last part of the path is the slug of a topic or of a forum.
	 *
	 * - /forum/profile/12/ (and /edit/): the profile of user 12; /forum/profile/name/ by the login name.
	 * - /forum/?group=3: a group (looked up by the slug "group=3").
	 * - /?page_id=5/forum-slug/topic-slug/page-2 (WordPress without permalinks).
	 * - /forum/forum-slug/topic-slug/page-2/#p123, /forum/parent-slug/forum-slug/: the last slug before page-N (or rss)
	 *   is a topic, else a forum. As a forum only when a slash follows it: a link of Kunena itself (/forum/category,
	 *   without the slash) is never taken for an old forum of the same slug. The fragment (#p123) is not sent by browsers.
	 *
	 * @return  string[]
	 */
	public static function getRedirects(): array
	{
		return array(
			'#/profile/(?<user>\d+)(?:/edit)?/?(?:\?|$)#',
			'#/profile/(?<username>[^/?]+)(?:/edit)?/?(?:\?|$)#',
			'#[?&](?<categoryslug>group=\d+)(?:&|$)#',
			'#[?&]page_id=\d+/profile/(?<user>\d+)#',
			'#[?&]page_id=\d+/(?:[^/&]+/)*?(?=(?<categoryslug>[^/&]+))(?<topicslug>[^/&]+)(?:/(?:page-\d+|rss))?/?(?:&|$)#',
			'#^(?:/[^/?]+)*?/(?:(?=(?<categoryslug>[^/?]+)/)|)(?<topicslug>[^/?]+)(?:/(?:page-\d+|rss))?/?(?:\?|$)#',
		);
	}

	/**
	 * Whether a table of the forum is there.
	 */
	protected function hasTable(string $table): bool
	{
		if (!isset($this->tables[$table]))
		{
			try
			{
				$this->tables[$table] = (bool) $this->ext_database->getTableColumns($table);
			}
			catch (\RuntimeException $e)
			{
				$this->tables[$table] = false;
			}
		}

		return $this->tables[$table];
	}

	/**
	 * The folder of WordPress has wp-config.php (or its parent, where WordPress looks for it too), WordPress and the plugin
	 * Simple:Press.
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
	 * The main file of the plugin: sp-control.php in wp-content/plugins/simple-press (wordpress.org: simplepress), or in
	 * another plugin folder with the header of Simple:Press.
	 */
	protected function getPluginFile(string $path): ?string
	{
		$plugins = "{$path}/wp-content/plugins";

		foreach (array('simple-press', 'simplepress') as $folder)
		{
			if (is_file("{$plugins}/{$folder}/sp-control.php"))
			{
				return "{$plugins}/{$folder}/sp-control.php";
			}
		}

		foreach ($this->folders($plugins) as $folder)
		{
			$file = "{$plugins}/{$folder}/sp-control.php";

			if (is_file($file) && preg_match('#Plugin Name:\s*Simple:Press\s*$#mi', (string) file_get_contents($file, false, null, 0, 8192)))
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
			// The host of WordPress can name a port or a socket (localhost:3307): the driver of Joomla reads them from the host.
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
			$this->dbconfig = $file ? $this->readDefines($file) : array();
			$vars           = $file ? $this->readPhpConfig($file) : array();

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
			return array();
		}

		$tokens = array_values(array_filter(
			token_get_all($code),
			static fn ($token) => !\is_array($token) || !\in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
		));
		$names  = array(T_STRING, T_NAME_FULLY_QUALIFIED);
		$values = array();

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
	 * Full detection: the database has the tables of Simple:Press.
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
			$this->ext_database->setQuery('SELECT COUNT(*) FROM #__sfforums')->loadResult();
		}
		catch (\RuntimeException $e)
		{
			$this->setError(Text::sprintf('COM_KUNENAIMPORTER_ERROR_NOT_FOUND', $this->exttitle));
			$this->addMessage(Text::sprintf('COM_KUNENAIMPORTER_DETECT_FORUM', $this->exttitle), $e->getMessage(), false);

			return false;
		}

		return true;
	}

	/**
	 * The version of Simple:Press: the header of the plugin, or else the option sfversion.
	 */
	public function getVersion()
	{
		$file = $this->basepath ? $this->getPluginFile((string) $this->basepath) : null;

		if ($file && preg_match('#^[ \t/*\#@]*Version:\s*(\S+)#mi', (string) file_get_contents($file, false, null, 0, 8192), $match))
		{
			return $match[1];
		}

		return (string) $this->getSpOption('sfversion');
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
		return $this->readOptions('#__options', $this->options, $names);
	}

	/**
	 * Options of Simple:Press (sfoptions), read once and unserialized.
	 *
	 * @param string|string[] $names
	 *
	 * @return mixed
	 */
	protected function getSpOption(string|array $names)
	{
		return $this->readOptions('#__sfoptions', $this->spoptions, $names);
	}

	protected function readOptions(string $table, array &$cache, string|array $names)
	{
		$missing = array_diff((array) $names, array_keys($cache));

		if ($missing)
		{
			$db    = $this->ext_database;
			$query = "SELECT option_name, option_value FROM {$table} WHERE option_name IN ("
				. implode(',', array_map(array($db, 'quote'), $missing)) . ')';

			foreach ($missing as $name)
			{
				$cache[$name] = null;
			}

			try
			{
				foreach ($db->setQuery($query)->loadObjectList() as $row)
				{
					$cache[$row->option_name] = self::unserialize($row->option_value);
				}
			}
			catch (\RuntimeException $e)
			{
				$this->setError($e->getMessage());
			}
		}

		if (\is_string($names))
		{
			return $cache[$names];
		}

		return array_intersect_key($cache, array_flip($names));
	}

	/**
	 * A value of the meta of Simple:Press (sfmeta), unserialized.
	 */
	protected function getMeta(string $type, string $key)
	{
		$db    = $this->ext_database;
		$query = "SELECT meta_value FROM #__sfmeta WHERE meta_type = {$db->quote($type)} AND meta_key = {$db->quote($key)}";

		try
		{
			return self::unserialize($db->setQuery($query)->loadResult());
		}
		catch (\RuntimeException $e)
		{
			return null;
		}
	}

	/**
	 * A value which WordPress serialized: no objects.
	 */
	protected static function unserialize($value): mixed
	{
		if (!\is_string($value) || !preg_match('#^(a|s|i|b|d):#', $value))
		{
			return $value;
		}

		$result = @unserialize($value, array('allowed_classes' => false));

		return $result === false && $value !== 'b:0;' ? null : $result;
	}

	/**
	 * The offset of the time of the site from GMT in seconds: Simple:Press writes the dates in the time of the site.
	 */
	protected function getGmtOffset(): int
	{
		$options = $this->getOption(array('gmt_offset', 'timezone_string'));

		if (!empty($options['timezone_string']))
		{
			try
			{
				return (new \DateTimeZone((string) $options['timezone_string']))->getOffset(new \DateTime('now', new \DateTimeZone('UTC')));
			}
			catch (\Exception $e)
			{
			}
		}

		return (int) round((float) ($options['gmt_offset'] ?? 0) * 3600);
	}

	/**
	 * A date of the site as a Unix time (0 for none).
	 */
	protected function timeColumn(string $column): string
	{
		$offset = $this->getGmtOffset();

		return "IF({$column} > '1970-01-02', TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', {$column}) - {$offset}, 0)";
	}

	/**
	 * The name of the author of a post: the display name of Simple:Press, of WordPress, or the name of the guest.
	 */
	protected static function nameColumn(string $post = 'p', string $member = 'm', string $user = 'u'): string
	{
		return "IF({$post}.user_id > 0, IFNULL(NULLIF({$member}.display_name, ''), {$user}.display_name), {$post}.guest_name)";
	}

	/**
	 * The first post of a topic (the one Kunena shows first).
	 */
	protected static function firstPostColumn(string $topic): string
	{
		return "(SELECT fp.post_id FROM #__sfposts AS fp WHERE fp.topic_id = {$topic} ORDER BY fp.post_index, fp.post_date, fp.post_id LIMIT 1)";
	}

	/**
	 * The highest forum id: the ids of the groups follow it.
	 */
	protected function getMaxForum(): int
	{
		if ($this->maxForum === null)
		{
			$this->maxForum = (int) $this->getCount('SELECT MAX(forum_id) FROM #__sfforums');
		}

		return $this->maxForum;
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
	 * The HTML of a post, a description or a signature into BBCode: the quotes, the code, the smileys and the files of
	 * Simple:Press into the BBCode of Kunena or plain HTML, the new lines into line breaks, then the shared converter.
	 *
	 * @param string $s String
	 */
	protected function parseBBCode(&$s, int $postid = 0, int $topicid = 0)
	{
		$s = str_replace(array("\r\n", "\r"), "\n", (string) $s);

		if (trim($s) === '')
		{
			$s = '';

			return;
		}

		$doc = new DOMDocument();
		$old = libxml_use_internal_errors(true);
		$doc->loadHTML('<?xml encoding="UTF-8"><html><body><div>' . $s . '</div></body></html>', LIBXML_NONET);
		$root = $doc->getElementsByTagName('div')->item(0);

		if ($root instanceof DOMElement)
		{
			$this->convertQuotes($root, $postid, $topicid);
			$this->convertElements($root);
			$this->convertNewlines($root, false);

			$html = '';

			foreach ($root->childNodes as $child)
			{
				$html .= $doc->saveHTML($child);
			}

			$s = $html;
		}

		libxml_clear_errors();
		libxml_use_internal_errors($old);

		$this->parseHTML($s);

		// The quotes are blocks of Kunena: no empty lines inside them or after them, and an empty line at most anywhere.
		$s = preg_replace('#(\[quote(?:=[^\]]*)?\])\s+#u', '$1', $s);
		$s = preg_replace('#\s+(\[/quote\])#u', '$1', $s);
		$s = preg_replace('#(\[/quote\])[ \t]*\n\s*#u', "$1\n", $s);
		$s = preg_replace("#[ \t]+\n#", "\n", $s);
		$s = trim(preg_replace("#\n{3,}#", "\n\n", $s));
	}

	/**
	 * The elements which are blocks: a new line next to them is not a line break.
	 */
	protected const BLOCKS = array('p', 'div', 'blockquote', 'pre', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr',
		'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'br', 'dl', 'dt', 'dd');

	protected static function isBlock(?DOMNode $node): bool
	{
		return $node instanceof DOMElement && \in_array(strtolower($node->tagName), self::BLOCKS, true);
	}

	/**
	 * A quote of Simple:Press: <blockquote class="spPostEmbedQuote"><strong>Name said </strong>text&nbsp;&nbsp;</blockquote>
	 * (the word "said" in the language of the forum). It has no id of the quoted post: the post is the last one of that
	 * author before this one in the topic. The BBCode of the editor makes <blockquote>Name said:<br />text</blockquote>.
	 * Both become [quote="Name post=12"]text[/quote].
	 */
	protected function convertQuotes(DOMElement $root, int $postid, int $topicid): void
	{
		$quotes = array();

		foreach ($root->getElementsByTagName('blockquote') as $quote)
		{
			$quotes[] = $quote;
		}

		// The innermost first: the quote of a quote is converted inside its quote.
		foreach (array_reverse($quotes) as $quote)
		{
			$name  = '';
			$first = $quote->firstChild;

			while ($first instanceof DOMText && trim($first->data, " \t\n\u{a0}") === '')
			{
				$first = $first->nextSibling;
			}

			// TinyMCE puts the intro in a paragraph.
			$intro = $first;

			if ($intro instanceof DOMElement && strtolower($intro->tagName) === 'p' && $intro->firstChild instanceof DOMElement)
			{
				$intro = $intro->firstChild;
			}

			if ($intro instanceof DOMElement && \in_array(strtolower($intro->tagName), array('strong', 'b'), true)
				&& str_contains(' ' . $quote->getAttribute('class') . ' ', ' spPostEmbedQuote '))
			{
				$name = trim(preg_replace('#\s+#u', ' ', (string) $intro->textContent), " :\u{a0}");

				// "Name said": the name without the verb.
				$name   = preg_replace('#^(.+?)\s+\S+$#u', '$1', $name);
				$parent = $intro->parentNode;
				$parent->removeChild($intro);

				if ($parent !== $quote && trim((string) $parent->textContent, " \t\n\u{a0}") === '' && !$parent->getElementsByTagName('img')->length)
				{
					$quote->removeChild($parent);
				}
			}
			elseif ($first instanceof DOMText && preg_match('#^\s*(.+?)\s+said:\s*$#u', $first->data, $match)
				&& $first->nextSibling instanceof DOMElement && strtolower($first->nextSibling->tagName) === 'br')
			{
				$name = trim($match[1]);
				$quote->removeChild($first->nextSibling);
				$quote->removeChild($first);
			}

			$name = str_replace(array('"', ']', '['), '', $name);
			$post = $name !== '' ? $this->getQuotedPost($topicid, $postid, $name) : 0;
			$tag  = $name !== '' ? '[quote="' . $name . ($post ? " post={$post}" : '') . '"]' : '[quote]';
			$doc  = $quote->ownerDocument;

			// Without the spaces of the end of the quote (Simple:Press ends it with two no-break spaces).
			$last = $quote->lastChild;

			while ($last instanceof DOMText && rtrim($last->data, " \t\n\u{a0}") !== $last->data)
			{
				$last->data = rtrim($last->data, " \t\n\u{a0}");

				if ($last->data !== '')
				{
					break;
				}

				$previous = $last->previousSibling;
				$quote->removeChild($last);
				$last = $previous;
			}

			$parent = $quote->parentNode;
			$parent->insertBefore($doc->createTextNode($tag), $quote);

			while ($quote->firstChild)
			{
				$parent->insertBefore($quote->firstChild, $quote);
			}

			$parent->insertBefore($doc->createTextNode('[/quote]'), $quote);
			$parent->removeChild($quote);
		}
	}

	/**
	 * The quoted post: the last post of the author before this post in the topic (0 when there is none).
	 */
	protected function getQuotedPost(int $topicid, int $postid, string $name): int
	{
		if (!$topicid || !$postid)
		{
			return 0;
		}

		if ($this->quoteTopic[0] !== $topicid)
		{
			$names = array();
			$query = "SELECT p.post_id, " . self::nameColumn() . " AS name
				FROM #__sfposts AS p
				LEFT JOIN #__sfmembers AS m ON m.user_id = p.user_id
				LEFT JOIN #__users AS u ON u.ID = p.user_id
				WHERE p.topic_id = {$topicid}
				ORDER BY p.post_id";

			foreach ($this->getExportData($query) as $row)
			{
				$names[(int) $row->post_id] = mb_strtolower(trim(html_entity_decode((string) $row->name, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
			}

			$this->quoteTopic = array($topicid, $names);
		}

		$name  = mb_strtolower($name);
		$found = 0;

		foreach ($this->quoteTopic[1] as $id => $author)
		{
			if ($id >= $postid)
			{
				break;
			}

			if ($author === $name)
			{
				$found = $id;
			}
		}

		return $found;
	}

	/**
	 * The code of Simple:Press (<div class="sfcode">) into <pre>, its smileys into their code, the files of the post into
	 * attachments of Kunena.
	 */
	protected function convertElements(DOMElement $root): void
	{
		$doc = $root->ownerDocument;

		foreach (iterator_to_array($root->getElementsByTagName('div')) as $div)
		{
			if (str_contains(' ' . $div->getAttribute('class') . ' ', ' sfcode '))
			{
				$pre = $doc->createElement('pre');

				while ($div->firstChild)
				{
					$pre->appendChild($div->firstChild);
				}

				$div->parentNode->replaceChild($pre, $div);
			}
		}

		// A link to a file of the post (often around its thumbnail) is the attachment.
		foreach (iterator_to_array($root->getElementsByTagName('a')) as $link)
		{
			$file = $this->postFiles[$this->urlToFile($link->getAttribute('href')) ?? ''] ?? null;

			if ($file && $link->parentNode)
			{
				$link->parentNode->replaceChild($doc->createTextNode($this->attachmentTag($file)), $link);
			}
		}

		foreach (iterator_to_array($root->getElementsByTagName('img')) as $img)
		{
			if (!$img->parentNode)
			{
				continue;
			}

			$src  = $img->getAttribute('src');
			$file = $this->postFiles[$this->urlToFile($src) ?? ''] ?? null;

			if ($file)
			{
				$img->parentNode->replaceChild($doc->createTextNode($this->attachmentTag($file)), $img);

				continue;
			}

			$class = ' ' . $img->getAttribute('class') . ' ';

			if (str_contains($src, '/forum-smileys/') || str_contains($src, 'plugins/emotions') || str_contains($class, ' spSmiley ')
				|| str_contains($class, ' wp-smiley ') || str_contains($src, '/smilies/'))
			{
				$code = $this->getSmileys()[basename((string) parse_url($src, PHP_URL_PATH))] ?? $img->getAttribute('alt');
				$img->parentNode->replaceChild($doc->createTextNode((string) $code), $img);
			}
		}
	}

	protected function attachmentTag(object $file): string
	{
		return "[attachment={$file->id}]{$file->filename_real}[/attachment]";
	}

	/**
	 * The new lines of the text are line breaks (Simple:Press saves the paragraphs and the line breaks as new lines), except
	 * the new lines next to a block.
	 */
	protected function convertNewlines(DOMNode $node, bool $pre): void
	{
		foreach (iterator_to_array($node->childNodes) as $child)
		{
			if ($child instanceof DOMElement)
			{
				$tag = strtolower($child->tagName);
				$this->convertNewlines($child, $pre || \in_array($tag, array('pre', 'code', 'textarea'), true));

				continue;
			}

			if (!$child instanceof DOMText || !str_contains($child->data, "\n"))
			{
				continue;
			}

			$text = $child->data;

			if (!$pre)
			{
				if (self::isBlock($child->previousSibling) || (!$child->previousSibling && self::isBlock($node)))
				{
					$text = preg_replace('#^[ \t]*\n\s*#', '', $text);
				}

				if (self::isBlock($child->nextSibling) || (!$child->nextSibling && self::isBlock($node)))
				{
					$text = preg_replace('#\s*\n[ \t]*$#', '', $text);
				}
			}

			$doc   = $child->ownerDocument;
			$lines = explode("\n", $text);

			foreach ($lines as $i => $line)
			{
				if ($i)
				{
					$node->insertBefore($doc->createElement('br'), $child);
				}

				if ($line !== '')
				{
					$node->insertBefore($doc->createTextNode($line), $child);
				}
			}

			$node->removeChild($child);
		}
	}

	/**
	 * The codes of the smileys of Simple:Press by file (sfmeta smileys: name => [file, code, ...]).
	 *
	 * @return array<string, string>
	 */
	protected function getSmileys(): array
	{
		if ($this->smileys === null)
		{
			$this->smileys = array();
			$smileys       = $this->getMeta('smileys', 'smileys');

			foreach (\is_array($smileys) ? $smileys : array() as $smiley)
			{
				if (\is_array($smiley) && isset($smiley[0], $smiley[1]) && $smiley[1] !== '')
				{
					$this->smileys[(string) $smiley[0]] = (string) $smiley[1];
				}
			}
		}

		return $this->smileys;
	}

	/**
	 * The file of an address of an upload of Simple:Press (wp-content/sp-resources/forum-image-uploads/..., forum-media-uploads,
	 * forum-file-uploads, of the plugin of uploads), when it is there. A thumbnail (_thumbs/) is its image.
	 */
	protected function urlToFile(string $url): ?string
	{
		$url = html_entity_decode(trim($url), ENT_QUOTES | ENT_HTML5, 'UTF-8');

		if (!preg_match('#/wp-content/((?:uploads/(?:sites/\d+/)?)?sp-resources/forum-[a-z]+-uploads/[^?\#]+)#i', $url, $match))
		{
			return null;
		}

		$relative = rawurldecode($match[1]);

		if (str_contains($relative, '..') || str_contains($relative, "\0"))
		{
			return null;
		}

		$candidates = array($relative);

		if (str_contains($relative, '/_thumbs/'))
		{
			$full         = str_replace('/_thumbs/', '/', $relative);
			$candidates   = array($full, preg_replace('#/_([^/]+)$#', '/$1', $full), $relative);
		}

		foreach ($candidates as $candidate)
		{
			$path = "{$this->basepath}/wp-content/{$candidate}";

			if (is_file($path))
			{
				return $path;
			}
		}

		return null;
	}

	/**
	 * The files of the uploads which a post links, in their order: the attachments of the post, with the id
	 * post id * 100 + number.
	 *
	 * @return array<string, object> The attachment rows by local path.
	 */
	protected function getPostFiles(int $postid, int $userid, string $html): array
	{
		$files = array();

		if (!str_contains($html, '-uploads/') || !preg_match_all('#(?:src|href)\s*=\s*(["\'])(.*?)\1#is', $html, $matches))
		{
			return $files;
		}

		foreach ($matches[2] as $url)
		{
			$path = $this->urlToFile($url);

			if ($path === null || isset($files[$path]) || \count($files) >= self::MAX_FILES)
			{
				continue;
			}

			$id           = $postid * 100 + \count($files) + 1;
			$name         = basename($path);
			$files[$path] = (object) array(
				'id'            => $id,
				'mesid'         => $postid,
				'userid'        => $userid,
				'hash'          => null,
				'size'          => (int) filesize($path),
				'folder'        => 'simplepress',
				'filetype'      => self::mimeType($name),
				'filename'      => $id . '_' . preg_replace('/[^\w.\-]+/u', '_', $name),
				'filename_real' => $name,
				'caption'       => '',
				'copypath'      => $path,
			);
		}

		return $files;
	}

	protected static function mimeType(string $name): string
	{
		$types = array('jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
			'bmp' => 'image/bmp', 'svg' => 'image/svg+xml', 'pdf' => 'application/pdf', 'zip' => 'application/zip', 'txt' => 'text/plain',
			'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4', 'webm' => 'video/webm', 'doc' => 'application/msword',
			'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'xls' => 'application/vnd.ms-excel',
			'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

		return $types[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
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
	 * The roles of WordPress of the users ({prefix}capabilities).
	 *
	 * @return array<int, string[]> The roles by user id.
	 */
	protected function getRoles(): array
	{
		if ($this->roles === null)
		{
			$this->roles = array();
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
		$columns = $this->ext_database->getTableColumns('#__users');

		// A multisite marks the users of spam and the deleted users.
		$spam    = isset($columns['spam']) ? ' OR u.spam > 0' : '';
		$deleted = isset($columns['deleted']) ? ' OR u.deleted > 0' : '';
		$query   = "SELECT
			u.ID AS extid,
			u.user_login AS extusername,
			IFNULL(NULLIF(m.display_name, ''), u.display_name) AS name,
			u.user_login AS username,
			u.user_email AS email,
			u.user_pass AS password,
			IF(m.admin > 0, 'Administrator', 'Registered') AS usertype,
			IF(u.user_status > 0{$spam}{$deleted}, 1, 0) AS block,
			u.user_registered AS registerDate,
			{$this->timeColumn('m.lastvisit')} AS lastvisit,
			NULL AS params
		FROM #__users AS u
		LEFT JOIN #__sfmembers AS m ON m.user_id = u.ID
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

			if (\in_array('administrator', $roles[(int) $row->extid] ?? array(), true))
			{
				$row->usertype = 'Administrator';
			}

			// The users are the users of WordPress: the verifier of bbPress checks their passwords ($wp$2y$, $P$, md5).
			$row->password      = $row->password !== '' ? 'bbpress::' . $row->password : '';
			$row->lastvisitDate = (int) $row->lastvisit > 0 ? gmdate('Y-m-d H:i:s', (int) $row->lastvisit) : '0000-00-00 00:00:00';
			unset($row->lastvisit);
		}

		return $result;
	}

	/**
	 * Count total number of user profiles to be exported
	 */
	public function countUserProfile()
	{
		return $this->getCount('SELECT COUNT(*) FROM #__users');
	}

	/**
	 * The folder of a storage of Simple:Press in wp-content (the option sfconfig: avatars, avatar-pool...).
	 */
	protected function getStoragePath(string $name, string $default): string
	{
		$config = $this->getSpOption('sfconfig');
		$path   = \is_array($config) && !empty($config[$name]) ? (string) $config[$name] : $default;

		return "{$this->basepath}/wp-content/" . trim(str_replace('\\', '/', $path), '/');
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
			m.signature AS signature,
			0 AS moderator,
			NULL AS banned,
			0 AS ordering,
			GREATEST(IFNULL(m.posts, 0), 0) AS posts,
			m.avatar AS avatar,
			0 AS karma,
			0 AS karma_time,
			0 AS uhits,
			0 AS gender,
			(SELECT um.meta_value FROM #__usermeta AS um WHERE um.user_id = u.ID AND um.meta_key = 'description' LIMIT 1) AS personalText,
			u.user_url AS websiteurl,
			u.user_url AS websitename,
			0 AS `rank`,
			1 AS hideEmail,
			1 AS showOnline
		FROM #__users AS u
		LEFT JOIN #__sfmembers AS m ON m.user_id = u.ID
		WHERE u.ID > {$lastkey}
		ORDER BY u.ID ASC";
		$result  = $this->getExportData($query, 0, $limit, 'userid');
		$mods    = array();
		$avatars = $this->getStoragePath('avatars', 'sp-resources/forum-avatars');

		foreach ($this->getModerators() as $mod)
		{
			$mods[$mod->user_id] = 1;
		}

		foreach ($result as &$row)
		{
			$row->moderator = (int) isset($mods[$row->userid]);
			$avatar         = self::unserialize($row->avatar);
			$row->avatar    = '';

			// An uploaded avatar is copied (with the user id: two users can upload a file of the same name), an avatar of
			// the pool is in the gallery of Simple:Press, a remote one is not supported.
			if (\is_array($avatar) && !empty($avatar['uploaded']) && basename((string) $avatar['uploaded']) !== '')
			{
				$file          = basename(str_replace('\\', '/', (string) $avatar['uploaded']));
				$row->avatar   = "users/{$row->userid}_" . preg_replace('/[^\w.\-]+/u', '_', $file);
				$row->copypath = "{$avatars}/{$file}";
			}
			elseif (\is_array($avatar) && !empty($avatar['pool']))
			{
				$row->avatar = 'gallery/simplepress/' . basename(str_replace('\\', '/', (string) $avatar['pool']));
			}

			$this->parseBBCode($row->signature);
			$this->parseText($row->personalText);
			$this->parseText($row->websiteurl);
			$row->websitename = preg_replace('#^https?://(www\.)?|/$#i', '', (string) $row->websiteurl);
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
	 * Export avatar galleries: the pool of avatars of Simple:Press, as the gallery simplepress.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array (folder => full path)
	 */
	public function &exportAvatarGalleries($start = 0, $limit = 0)
	{
		$galleries = \array_slice($this->getAvatarGalleries(), (int) $start, $limit ? (int) $limit : null, true);

		return $galleries;
	}

	/**
	 * @return array<string, string>
	 */
	protected function getAvatarGalleries(): array
	{
		$path = $this->getStoragePath('avatar-pool', 'sp-resources/forum-avatar-pool');

		return is_dir($path) ? array('simplepress' => $path) : array();
	}

	/**
	 * Count total number of sessions to be exported
	 */
	public function countSessions()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__sfmembers AS m INNER JOIN #__users AS u ON u.ID = m.user_id WHERE m.lastvisit > '1970-01-02'");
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
			m.user_id AS userid,
			NULL AS allowed,
			{$this->timeColumn('m.lastvisit')} AS lasttime,
			'na' AS readtopics,
			{$this->timeColumn('m.lastvisit')} AS currvisit
		FROM #__sfmembers AS m
		INNER JOIN #__users AS u ON u.ID = m.user_id
		WHERE m.lastvisit > '1970-01-02'
		ORDER BY m.user_id";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total number of categories to be exported
	 */
	public function countCategories()
	{
		return $this->getCount('SELECT (SELECT COUNT(*) FROM #__sfgroups) + (SELECT COUNT(*) FROM #__sfforums)');
	}

	/**
	 * The access of the forums: public (1) when the user group of the guests can view the forum, else registered (2).
	 *
	 * @return array<int, int> By forum id.
	 */
	protected function getForumAccess(): array
	{
		$guests = (int) $this->getMeta('default usergroup', 'sfguests');
		$view   = (int) $this->getCount("SELECT auth_id FROM #__sfauths WHERE auth_name = 'view_forum'");
		$access = array();

		if (!$view)
		{
			return $access;
		}

		$query = 'SELECT p.forum_id, p.usergroup_id, r.role_auths
			FROM #__sfpermissions AS p
			INNER JOIN #__sfroles AS r ON r.role_id = p.permission_role';

		foreach ($this->getExportData($query) as $row)
		{
			$forum          = (int) $row->forum_id;
			$auths          = self::unserialize($row->role_auths);
			$access[$forum] = $access[$forum] ?? 2;

			if ((int) $row->usergroup_id === $guests && \is_array($auths) && !empty($auths[$view]))
			{
				$access[$forum] = 1;
			}
		}

		return $access;
	}

	/**
	 * Export sections and categories
	 *
	 * Returns list of category objects containing database fields
	 * to #__kunena_categories.
	 *
	 * The groups are the top categories (id: the highest forum id + group id), the forums their categories, a subforum
	 * is in its parent forum.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportCategories($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$max     = $this->getMaxForum();
		$query   = "SELECT c.* FROM (
			SELECT
				g.group_id + {$max} AS id,
				0 AS parent_id,
				g.group_name AS name,
				'' AS alias,
				0 AS locked,
				IFNULL(g.group_seq, 0) AS ordering,
				1 AS published,
				g.group_desc AS description,
				g.group_message AS headerdesc,
				0 AS forum_id
			FROM #__sfgroups AS g
			UNION ALL
			SELECT
				f.forum_id AS id,
				IF(f.parent > 0, f.parent, f.group_id + {$max}) AS parent_id,
				f.forum_name AS name,
				f.forum_slug AS alias,
				IF(f.forum_status > 0, 1, 0) AS locked,
				IFNULL(f.forum_seq, 0) AS ordering,
				IF(f.forum_disabled > 0, 0, 1) AS published,
				f.forum_desc AS description,
				f.forum_message AS headerdesc,
				f.forum_id AS forum_id
			FROM #__sfforums AS f
		) AS c
		WHERE c.id > {$lastkey}
		ORDER BY c.id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');
		$access  = $this->getForumAccess();

		foreach ($result as &$row)
		{
			$forum = (int) $row->forum_id;
			$this->parseText($row->name);
			$row->alias = OutputFilter::stringURLSafe(rawurldecode((string) $row->alias) ?: $row->name);
			$this->parseBBCode($row->description);
			$this->parseBBCode($row->headerdesc);

			$row->icon_id          = 0;
			$row->accesstype       = 'joomla.level';
			// A forum without a permission is not seen by the guests (public when the forum has no permissions at all).
			$row->access           = $forum ? ($access[$forum] ?? ($access ? 2 : 1)) : 1;
			$row->pub_access       = 0;
			$row->pub_recurse      = 1;
			$row->admin_access     = 0;
			$row->admin_recurse    = 1;
			$row->channels         = null;
			$row->checked_out      = 0;
			$row->checked_out_time = '0000-00-00 00:00:00';
			$row->review           = 0;
			$row->allow_anonymous  = 0;
			$row->post_anonymous   = 0;
			$row->hits             = 0;
			$row->class_sfx        = '';
			$row->allow_polls      = 0;
			$row->topic_ordering   = '';
			$row->last_topic_id    = 0;
			$row->last_post_id     = 0;
			$row->last_post_time   = 0;
			$row->params           = '';
			unset($row->forum_id);
		}

		return $result;
	}

	/**
	 * The moderators: the members of a user group of moderators moderate the forums where their group has a permission;
	 * a member marked as moderator (sfmembers) without such a forum moderates every forum (category 0).
	 *
	 * @return object[] (user_id, category_id, role)
	 */
	protected function getModerators(): array
	{
		if ($this->moderators === null)
		{
			$this->moderators = array();
			$query            = 'SELECT DISTINCT ms.user_id, p.forum_id
				FROM #__sfmemberships AS ms
				INNER JOIN #__sfusergroups AS g ON g.usergroup_id = ms.usergroup_id AND g.usergroup_is_moderator > 0
				INNER JOIN #__sfpermissions AS p ON p.usergroup_id = ms.usergroup_id
				INNER JOIN #__sfforums AS f ON f.forum_id = p.forum_id
				INNER JOIN #__users AS u ON u.ID = ms.user_id
				ORDER BY ms.user_id, p.forum_id';

			foreach ($this->getExportData($query) as $row)
			{
				$this->moderators["{$row->user_id}:{$row->forum_id}"] = (object) array('user_id' => (int) $row->user_id, 'category_id' => (int) $row->forum_id, 'role' => 1);
			}

			$query = 'SELECT m.user_id FROM #__sfmembers AS m INNER JOIN #__users AS u ON u.ID = m.user_id WHERE m.moderator > 0 ORDER BY m.user_id';

			foreach ($this->getExportData($query) as $row)
			{
				$userid = (int) $row->user_id;

				if (!array_filter($this->moderators, static fn ($mod) => $mod->user_id === $userid))
				{
					$this->moderators["{$userid}:0"] = (object) array('user_id' => $userid, 'category_id' => 0, 'role' => 1);
				}
			}

			$this->moderators = array_values($this->moderators);
		}

		return $this->moderators;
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
	 * The activities of the users (sfuseractivity): the subscriptions of the plugin Subscriptions, the watches of the
	 * plugin Watches. The id of a type is in sfuseractivitytype (the ids of the upgrade to 6.0 when it is missing).
	 */
	protected function activityQuery(string $type, string $table, string $column, string $select): string
	{
		$ids = array('watches' => 1, 'topic subscriptions' => 6, 'forum subscriptions' => 7);
		$db  = $this->ext_database;

		$typeId = $this->hasTable('#__sfuseractivitytype')
			? "(SELECT t.activity_id FROM #__sfuseractivitytype AS t WHERE t.activity_name = {$db->quote($type)} LIMIT 1)"
			: (string) $ids[$type];

		return "SELECT {$select}
			FROM (SELECT DISTINCT a.user_id, a.item_id FROM #__sfuseractivity AS a WHERE a.type_id = {$typeId}) AS a
			INNER JOIN #__users AS u ON u.ID = a.user_id
			INNER JOIN {$table} AS x ON x.{$column} = a.item_id";
	}

	/**
	 * Count total number of category subscription columns to be exported
	 */
	public function countUserCategories_Subscribed()
	{
		return $this->getCount($this->activityQuery('forum subscriptions', '#__sfforums', 'forum_id', 'COUNT(*)'));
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
		$query  = $this->activityQuery('forum subscriptions', '#__sfforums', 'forum_id', 'a.user_id AS user_id, a.item_id AS category_id, 1 AS subscribed')
			. ' ORDER BY a.user_id, a.item_id';
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total number of topic subscriptions to be exported
	 */
	public function countUserTopics_Subscribed()
	{
		return $this->getCount($this->activityQuery('topic subscriptions', '#__sftopics', 'topic_id', 'COUNT(*)'));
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
		$query  = $this->activityQuery('topic subscriptions', '#__sftopics', 'topic_id', 'a.user_id AS user_id, a.item_id AS topic_id, 1 AS subscribed')
			. ' ORDER BY a.user_id, a.item_id';
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total number of favorites to be exported
	 */
	public function countFavorites()
	{
		return $this->getCount($this->activityQuery('watches', '#__sftopics', 'topic_id', 'COUNT(*)'));
	}

	/**
	 * Export favorites: the watched topics (the plugin Watches lists them, without email).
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
		$query  = $this->activityQuery('watches', '#__sftopics', 'topic_id', 'a.user_id AS userid, a.item_id AS thread') . ' ORDER BY a.user_id, a.item_id';
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total number of topics to be exported
	 */
	public function countTopics()
	{
		return $this->getCount('SELECT COUNT(*) FROM #__sftopics AS t WHERE EXISTS (SELECT 1 FROM #__sfposts AS p WHERE p.topic_id = t.topic_id)');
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
			t.topic_id AS id,
			t.forum_id AS category_id,
			t.topic_name AS subject,
			0 AS icon_id,
			IF(t.topic_status > 0, 1, 0) AS locked,
			0 AS hold,
			t.topic_pinned AS ordering,
			(SELECT COUNT(*) FROM #__sfposts AS c WHERE c.topic_id = t.topic_id AND c.post_status = 0) AS posts,
			t.topic_opened AS hits,
			0 AS attachments,
			0 AS poll_id,
			0 AS moved_id,
			" . self::firstPostColumn('t.topic_id') . " AS first_post_id,
			0 AS first_post_time,
			0 AS first_post_userid,
			'' AS first_post_message,
			'' AS first_post_guest_name,
			(SELECT lp.post_id FROM #__sfposts AS lp WHERE lp.topic_id = t.topic_id AND lp.post_status = 0
				ORDER BY lp.post_date DESC, lp.post_id DESC LIMIT 1) AS last_post_id,
			0 AS last_post_time,
			0 AS last_post_userid,
			'' AS last_post_message,
			'' AS last_post_guest_name,
			'' AS params
		FROM #__sftopics AS t
		WHERE t.topic_id > {$lastkey} AND EXISTS (SELECT 1 FROM #__sfposts AS p WHERE p.topic_id = t.topic_id)
		ORDER BY t.topic_id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');
		$ids     = array();

		foreach ($result as $row)
		{
			$ids[] = (int) $row->first_post_id;
			$ids[] = (int) $row->last_post_id;
		}

		$posts = array();
		$ids   = array_filter(array_unique($ids));

		if ($ids)
		{
			$query = "SELECT
				p.post_id AS id,
				p.topic_id,
				{$this->timeColumn('p.post_date')} AS time,
				IFNULL(p.user_id, 0) AS userid,
				p.post_status,
				p.post_content AS message,
				IF(p.user_id > 0, '', p.guest_name) AS guest_name
			FROM #__sfposts AS p
			WHERE p.post_id IN (" . implode(',', $ids) . ')';
			$posts = $this->getExportData($query, 0, 0, 'id');

			foreach ($posts as $post)
			{
				$this->parseText($post->guest_name);
				$this->postFiles = $this->getPostFiles((int) $post->id, (int) $post->userid, (string) $post->message);
				$this->parseBBCode($post->message, (int) $post->id, (int) $post->topic_id);
				$this->postFiles = array();
			}
		}

		foreach ($result as &$row)
		{
			$this->parseText($row->subject);
			$row->ordering = (int) $row->ordering;
			$first         = $posts[(int) $row->first_post_id] ?? null;

			if ($first)
			{
				$row->hold                  = (int) $first->post_status > 0 ? 1 : 0;
				$row->first_post_time       = $first->time;
				$row->first_post_userid     = $first->userid;
				$row->first_post_message    = $first->message;
				$row->first_post_guest_name = (string) $first->guest_name;
			}

			$last = $posts[(int) $row->last_post_id] ?? $first;

			if ($last)
			{
				$row->last_post_id         = $last->id;
				$row->last_post_time       = $last->time;
				$row->last_post_userid     = $last->userid;
				$row->last_post_message    = $last->message;
				$row->last_post_guest_name = (string) $last->guest_name;
			}
		}

		return $result;
	}

	/**
	 * The user ids by display name (the author of an edit is saved by name), 0 for a name of more users.
	 */
	protected function getUserByName(string $name): int
	{
		if ($this->memberNames === null)
		{
			$this->memberNames = array();
			$query             = "SELECT u.ID, IFNULL(NULLIF(m.display_name, ''), u.display_name) AS name
				FROM #__users AS u
				LEFT JOIN #__sfmembers AS m ON m.user_id = u.ID";

			foreach ($this->getExportData($query) as $row)
			{
				$key                     = mb_strtolower(trim(html_entity_decode((string) $row->name, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
				$this->memberNames[$key] = isset($this->memberNames[$key]) ? 0 : (int) $row->ID;
			}
		}

		return $this->memberNames[mb_strtolower(trim($name))] ?? 0;
	}

	/**
	 * Count total number of messages to be exported
	 */
	public function countMessages()
	{
		return $this->getCount('SELECT COUNT(*) FROM #__sfposts AS p INNER JOIN #__sftopics AS t ON t.topic_id = p.topic_id');
	}

	/**
	 * Export messages
	 *
	 * Returns list of message objects containing database fields
	 * to #__kunena_messages (and #__kunena_messages_text.message).
	 *
	 * The topics of Simple:Press are flat: a reply answers the first post. A post waiting for approval (post_status 1)
	 * waits in Kunena too.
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
			" . self::firstPostColumn('p.topic_id') . " AS first,
			p.topic_id AS thread,
			p.forum_id AS catid,
			" . self::nameColumn() . " AS name,
			IFNULL(p.user_id, 0) AS userid,
			IF(p.user_id > 0, u.user_email, p.guest_email) AS email,
			t.topic_name AS subject,
			{$this->timeColumn('p.post_date')} AS time,
			p.poster_ip AS ip,
			0 AS topic_emoticon,
			IF(t.topic_status > 0, 1, 0) AS locked,
			IF(p.post_status > 0, 1, 0) AS hold,
			t.topic_pinned AS ordering,
			0 AS hits,
			0 AS moved,
			0 AS modified_by,
			0 AS modified_time,
			'' AS modified_reason,
			p.post_edit AS edits,
			p.post_content AS message
		FROM #__sfposts AS p
		INNER JOIN #__sftopics AS t ON t.topic_id = p.topic_id
		LEFT JOIN #__users AS u ON u.ID = p.user_id
		LEFT JOIN #__sfmembers AS m ON m.user_id = p.user_id
		WHERE p.post_id > {$lastkey}
		ORDER BY p.post_id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');
		$offset  = $this->getGmtOffset();

		foreach ($result as &$row)
		{
			$first       = (int) $row->id === (int) $row->first;
			$row->parent = $first ? 0 : (int) $row->first;

			// The lock and the pin of the topic are on its first message.
			if (!$first)
			{
				$row->locked   = 0;
				$row->ordering = 0;
			}

			$row->ordering = (int) $row->ordering;
			$this->parseText($row->name);
			$this->parseText($row->email);
			$this->parseText($row->subject);

			$row->ip = $row->ip === '0.0.0.0' ? '' : (string) $row->ip;

			// The edits: [by => display name, at => time of the site].
			$edits = self::unserialize($row->edits);

			if (\is_array($edits) && $edits)
			{
				$edit = end($edits);

				if (\is_array($edit) && !empty($edit['at']))
				{
					$row->modified_time = max(0, (int) $edit['at'] - $offset);
					$row->modified_by   = $this->getUserByName(html_entity_decode((string) ($edit['by'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
				}
			}

			$this->postFiles = $this->getPostFiles((int) $row->id, (int) $row->userid, (string) $row->message);
			$this->parseBBCode($row->message, (int) $row->id, (int) $row->thread);
			$this->postFiles = array();
			unset($row->first, $row->edits);
		}

		return $result;
	}

	/**
	 * The posts which can link uploads (their text names a folder of uploads), with the id of the topic.
	 */
	protected function uploadPostsQuery(int $from): string
	{
		return "SELECT p.post_id, IFNULL(p.user_id, 0) AS user_id, p.post_content
			FROM #__sfposts AS p
			INNER JOIN #__sftopics AS t ON t.topic_id = p.topic_id
			WHERE p.post_id >= {$from} AND p.post_content LIKE '%sp-resources/forum-%-uploads/%'
			ORDER BY p.post_id ASC";
	}

	/**
	 * Count total number of attachments to be exported
	 */
	public function countAttachments()
	{
		$count = 0;
		$from  = 0;

		do
		{
			$rows = $this->getExportData($this->uploadPostsQuery($from), 0, 500);

			foreach ($rows as $row)
			{
				$count += \count($this->getPostFiles((int) $row->post_id, (int) $row->user_id, (string) $row->post_content));
				$from   = (int) $row->post_id + 1;
			}
		}
		while (\count($rows) === 500);

		return $count;
	}

	/**
	 * Export attachments in messages
	 *
	 * Simple:Press has no table of attachments: the plugin of uploads saves the files in wp-content/sp-resources/forum-*-uploads
	 * and links them in the post (an image, or a link). Each file which a post links and which is there is an attachment:
	 * its id is the post id * 100 + its number in the post, and the post shows it as [attachment=id].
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
		$result  = array();
		$from    = intdiv($lastkey, 100);

		do
		{
			$rows = $this->getExportData($this->uploadPostsQuery($from), 0, 200);

			foreach ($rows as $row)
			{
				foreach ($this->getPostFiles((int) $row->post_id, (int) $row->user_id, (string) $row->post_content) as $file)
				{
					if ($file->id > $lastkey)
					{
						$result[$file->id] = $file;

						// The next part starts after this file (the rest of the post too).
						if ($limit && \count($result) >= $limit)
						{
							break 3;
						}
					}
				}

				$from = (int) $row->post_id + 1;
			}
		}
		while (\count($rows) === 200);

		return $result;
	}

	/**
	 * The slugs of the old links: the topics and the forums by their slug (as in the address, decoded), the groups by
	 * "group=<id>".
	 */
	protected function redirectsQuery(): string
	{
		$max = $this->getMaxForum();

		return "SELECT 'topic' AS type, t.topic_slug AS slug, t.topic_id AS id FROM #__sftopics AS t
				WHERE t.topic_slug <> '' AND CHAR_LENGTH(t.topic_slug) <= 190
			UNION ALL
			SELECT 'category' AS type, f.forum_slug AS slug, f.forum_id AS id FROM #__sfforums AS f
				WHERE f.forum_slug <> '' AND CHAR_LENGTH(f.forum_slug) <= 190
			UNION ALL
			SELECT 'category' AS type, CONCAT('group=', g.group_id) AS slug, g.group_id + {$max} AS id FROM #__sfgroups AS g";
	}

	/**
	 * Count total number of the slugs of the old links
	 */
	public function countRedirects()
	{
		return $this->getCount("SELECT COUNT(*) FROM ({$this->redirectsQuery()}) AS r");
	}

	/**
	 * Export the slugs of the old links: rows (type, slug, id), keyed by a running key.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportRedirects($start = 0, $limit = 0)
	{
		$rows   = $this->getExportData("SELECT r.* FROM ({$this->redirectsQuery()}) AS r ORDER BY r.type DESC, r.id ASC", $start, $limit);
		$result = array();
		$key    = (int) $start;

		foreach ($rows as $row)
		{
			$result[++$key] = (object) array('type' => $row->type, 'slug' => rawurldecode((string) $row->slug), 'id' => (int) $row->id);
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

		$options = $this->getOption(array('blogname', 'admin_email'));
		$display = $this->getSpOption('sfdisplay');
		$display = \is_array($display) ? $display : array();

		// The times of the export are in UTC.
		$config['timedelta'] = 0;

		$config['id']                = 1;
		$config['board_title']       = isset($options['blogname']) && $options['blogname'] !== ''
			? html_entity_decode((string) $options['blogname'], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
		$config['email']             = !empty($options['admin_email']) ? $options['admin_email'] : null;
		$config['threads_per_page']  = !empty($display['topics']['perpage']) ? (int) $display['topics']['perpage'] : null;
		$config['messages_per_page'] = !empty($display['posts']['perpage']) ? (int) $display['posts']['perpage'] : null;

		$result = array('1' => $config);

		return $result;
	}
}
