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

/**
 * bbPress 2 Exporter Class
 *
 * bbPress 2 is a plugin of WordPress: the forums, the topics and the replies are posts of WordPress (post types forum,
 * topic and reply), their details are in the post meta. A topic is the first message of its topic: the topic and the replies
 * keep their post id as the id of their message, the topic its post id as the id of the topic.
 *
 * @todo Multisite: only the tables of the main site (the prefix of wp-config.php) are read
 * @todo Engagements in terms (the strategy "term" of bbPress 2.6) are not exported
 * @todo Avatars (Gravatar, or a plugin) and signatures (a plugin) are not exported
 */
class BbpressExporter extends Exporter
{
	/**
	 * Extension name
	 *
	 * @var string
	 */
	public $extname = 'bbpress';

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = 'bbPress';

	/**
	 * External application
	 *
	 * @var bool
	 */
	public $external = true;

	/**
	 * Minimum required version: bbPress 2.0, the plugin (bbPress 1 was a forum of its own, with other tables).
	 *
	 * @var string or null
	 */
	protected $versionmin = '2.0';

	/**
	 * Maximum accepted version: bbPress 2.5 and 2.6 were tested, 2.7 (trunk) has the same tables.
	 *
	 * @var string or null
	 */
	protected $versionmax = '2.7.999';

	/**
	 * The statuses of the topics and the replies which are exported: the others are drafts and revisions.
	 */
	protected const POST_STATUSES = "'publish','closed','private','hidden','pending','spam','trash'";

	/**
	 * The statuses of a visible topic or reply.
	 */
	protected const PUBLIC_STATUSES = "'publish','closed','private','hidden'";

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
	 * The columns of the tables of the forum which were read, by table.
	 *
	 * @var array
	 */
	protected $columns = array();

	/**
	 * The ids of the sticky topics (null until read).
	 *
	 * @var array|null
	 */
	protected $stickies = null;

	/**
	 * The roles of the users in the forum, by user id (null until read).
	 *
	 * @var array|null
	 */
	protected $roles = null;

	/**
	 * The engagements of the users (favorites, subscriptions of topics and forums), by type (null until read).
	 *
	 * @var array|null
	 */
	protected $engagements = null;

	/**
	 * The moderators (user id, category id; 0 is a moderator of every forum), null until read.
	 *
	 * @var array|null
	 */
	protected $moderators = null;

	/**
	 * The names of the authors of the quoted posts, by post id.
	 *
	 * @var array
	 */
	protected $authors = array();

	/**
	 * Whether a column is in a table of the forum (the users of a multisite have the columns spam and deleted).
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
	 * The folder of WordPress has wp-config.php (or its parent, where WordPress looks for it too), WordPress and the plugin
	 * bbPress.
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
	 * The main file of the plugin bbPress: wp-content/plugins/bbpress/bbpress.php, or bbpress.php of another plugin folder.
	 */
	protected function getPluginFile(string $path): ?string
	{
		$plugins = "{$path}/wp-content/plugins";

		if (is_file("{$plugins}/bbpress/bbpress.php"))
		{
			return "{$plugins}/bbpress/bbpress.php";
		}

		foreach ($this->folders($plugins) as $folder)
		{
			$file = "{$plugins}/{$folder}/bbpress.php";

			if (is_file($file) && preg_match('#Plugin Name:\s*bbPress\s*$#mi', (string) file_get_contents($file, false, null, 0, 8192)))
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
	 * Full detection: the database has the forums of bbPress.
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
			$forums = (int) $this->ext_database->setQuery("SELECT COUNT(*) FROM #__posts WHERE post_type = 'forum'")->loadResult();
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
	 * The version of bbPress: the header of the plugin, or else its database version (_bbp_db_version: 250 is 2.5).
	 */
	public function getVersion()
	{
		$file = $this->basepath ? $this->getPluginFile((string) $this->basepath) : null;

		if ($file && preg_match('#^[ \t/*\#@]*Version:\s*(\S+)#mi', (string) file_get_contents($file, false, null, 0, 8192), $match))
		{
			return $match[1];
		}

		$db = (int) $this->getOption('_bbp_db_version');

		if (!$db)
		{
			return '';
		}

		return $db < 200 ? '2.0' : ($db < 300 ? '2.' . (intdiv($db, 10) - 20) : '3.0');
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
				. implode(',', array_map(array($db, 'quote'), $missing)) . ')';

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
	 * A value which WordPress serialized (an array of ids, the capabilities of a user): no objects.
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
	 * The ids of a list of ids of WordPress: an array, or a text with commas.
	 *
	 * @return int[]
	 */
	protected static function idList($value): array
	{
		$value = self::unserialize($value);
		$value = \is_array($value) ? $value : preg_split('#[\s,]+#', (string) $value);

		return array_values(array_unique(array_filter(array_map('intval', $value), static fn ($id) => $id > 0)));
	}

	/**
	 * The time of a post as a Unix time: the date in GMT, or the local date (a draft has no GMT date) and the offset of the site.
	 */
	protected function timeColumn(string $alias, string $column = 'post_date'): string
	{
		$offset = $this->getGmtOffset();

		return "IF({$alias}.{$column}_gmt > '1970-01-01', TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', {$alias}.{$column}_gmt),"
			. " TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', {$alias}.{$column}) - {$offset})";
	}

	/**
	 * The offset of the time of the site from GMT in seconds: the option gmt_offset (hours), or of the time zone.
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
	 * A value of the meta of a post, as a column.
	 */
	protected function metaColumn(string $id, string $key): string
	{
		return "(SELECT pm.meta_value FROM #__postmeta AS pm WHERE pm.post_id = {$id} AND pm.meta_key = '{$key}' ORDER BY pm.meta_id LIMIT 1)";
	}

	/**
	 * The hold of Kunena of a topic or a reply: 1 waits for approval, 2 is deleted (trash and spam).
	 */
	protected static function holdColumn(string $alias): string
	{
		return "CASE {$alias}.post_status WHEN 'pending' THEN 1 WHEN 'spam' THEN 2 WHEN 'trash' THEN 2 ELSE 0 END";
	}

	/**
	 * The posts which are messages: the exported topics, and their exported replies (a reply of a topic which is not exported
	 * is left out).
	 */
	protected function messageFrom(string $alias = 'p'): string
	{
		$statuses = self::POST_STATUSES;

		return "#__posts AS {$alias}
			INNER JOIN #__posts AS t ON t.ID = IF({$alias}.post_type = 'topic', {$alias}.ID, {$alias}.post_parent)
				AND t.post_type = 'topic' AND t.post_status IN ({$statuses})";
	}

	protected function messageWhere(string $alias = 'p'): string
	{
		$statuses = self::POST_STATUSES;

		return "{$alias}.post_type IN ('topic', 'reply') AND {$alias}.post_status IN ({$statuses})";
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
	 * The text of a topic, a reply or a forum: HTML (bbPress shows a line break for a new line, a paragraph for an empty
	 * line), with the BBCode of an import sometimes.
	 *
	 * @param string $s String
	 */
	protected function parseBBCode(&$s)
	{
		$s = str_replace(array("\r\n", "\r"), "\n", (string) $s);

		if (str_contains($s, '<') || str_contains($s, '&'))
		{
			$this->parseHTML($s);
		}

		$s = $this->convertQuotes($s);
	}

	/**
	 * Convert HTML to Kunena BBCode: the new lines of the text are kept (they are line breaks in bbPress).
	 */
	protected function parseHTML(&$html)
	{
		$doc = new DOMDocument();
		$old = libxml_use_internal_errors(true);
		$doc->loadHTML('<?xml encoding="UTF-8"><html><body><div>' . $html . '</div></body></html>', LIBXML_NONET);
		$root = $doc->getElementsByTagName('div')->item(0);
		$html = $root instanceof DOMElement ? $this->convertChildren($root, false) : strip_tags((string) $html);
		libxml_clear_errors();
		libxml_use_internal_errors($old);

		// No spaces at the end of a line, and an empty line at most between blocks.
		$html = preg_replace("#[ \t]+\n#", "\n", $html);
		$html = trim(preg_replace("#\n{3,}#", "\n\n", $html));
	}

	/**
	 * The elements which are blocks: the white space next to them is not a line break.
	 */
	protected const BLOCKS = array('p', 'div', 'blockquote', 'pre', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr',
		'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'br');

	protected static function isBlock(?DOMNode $node): bool
	{
		return $node instanceof DOMElement && \in_array(strtolower($node->tagName), self::BLOCKS, true);
	}

	protected function convertChildren(DOMNode $node, bool $pre): string
	{
		$output = '';

		foreach ($node->childNodes as $child)
		{
			if ($child instanceof DOMElement)
			{
				$output .= $this->convertElement($child, $pre);
			}
			elseif ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE)
			{
				$text = $child->nodeValue;

				// White space between blocks (the new lines between the items of a list) is not a line break.
				if (!$pre && trim($text) === '' && (self::isBlock($child->previousSibling) || self::isBlock($child->nextSibling)
					|| (!$child->previousSibling && self::isBlock($node)) || (!$child->nextSibling && self::isBlock($node))))
				{
					continue;
				}

				$output .= $text;
			}
		}

		return $output;
	}

	protected function convertElement(DOMElement $node, bool $pre): string
	{
		$tag = strtolower($node->tagName);

		if ($tag === 'pre' || ($tag === 'code' && !$pre))
		{
			// The text of the code as it is: the tags in it are left out.
			$code = rtrim($this->convertChildren($node, true), "\n");
			$code = $tag === 'pre' ? ltrim($code, "\n") : $code;

			return $tag === 'pre' ? "\n[code]{$code}[/code]\n" : "[code]{$code}[/code]";
		}

		if ($pre)
		{
			return $tag === 'br' ? "\n" : $this->convertChildren($node, true);
		}

		if ($tag === 'blockquote')
		{
			return "\n" . $this->convertBlockquote($node) . "\n";
		}

		if (\in_array($tag, array('script', 'style', 'head', 'title'), true))
		{
			return '';
		}

		$output = $this->convertChildren($node, false);

		switch ($tag)
		{
			case 'br':
				return "\n";
			case 'b':
			case 'strong':
				return "[b]{$output}[/b]";
			case 'i':
			case 'em':
			case 'cite':
				return "[i]{$output}[/i]";
			case 'u':
			case 'ins':
				return "[u]{$output}[/u]";
			case 's':
			case 'del':
			case 'strike':
				return "[s]{$output}[/s]";
			case 'sup':
			case 'sub':
				return "[{$tag}]{$output}[/{$tag}]";
			case 'span':
				return $this->convertStyle($node, $output);
			case 'a':
				return $this->convertLink($node, $output);
			case 'img':
				// A smiley of WordPress is its text.
				if (str_contains(' ' . $node->getAttribute('class') . ' ', ' wp-smiley ') || str_contains($node->getAttribute('src'), '/smilies/'))
				{
					return $node->getAttribute('alt');
				}

				$src = trim($node->getAttribute('src'));

				return $src === '' ? '' : "[img]{$src}[/img]";
			case 'h1':
			case 'h2':
			case 'h3':
			case 'h4':
			case 'h5':
			case 'h6':
				$size = 7 - (int) $tag[1];

				return "\n[size={$size}][b]" . trim($output) . "[/b][/size]\n";
			case 'ul':
			case 'ol':
				return "\n[{$tag}]\n{$output}[/{$tag}]\n";
			case 'li':
				return '[li]' . trim($output) . "[/li]\n";
			case 'hr':
				return "\n[hr]\n";
			case 'table':
				return "\n[table]{$output}[/table]\n";
			case 'tr':
			case 'td':
			case 'th':
				return "[{$tag}]" . ($tag === 'tr' ? $output : trim($output)) . "[/{$tag}]";
			case 'p':
				$output = trim($output, "\n");

				if (trim($output) === '')
				{
					return '';
				}

				return "\n" . $this->convertAlign($node, $output) . "\n\n";
			case 'div':
				return "\n" . $this->convertAlign($node, trim($output, "\n")) . "\n";
			default:
				return $output;
		}
	}

	/**
	 * The alignment of a paragraph (the editor of WordPress writes style="text-align: center;").
	 */
	protected function convertAlign(DOMElement $node, string $output): string
	{
		if (preg_match('#text-align:\s*(left|right|center)#i', $node->getAttribute('style'), $align)
			|| preg_match('#\balign(left|right|center)\b#', $node->getAttribute('class'), $align))
		{
			$align = strtolower($align[1]);

			return "[{$align}]{$output}[/{$align}]";
		}

		return $output;
	}

	/**
	 * The underline and the colour of a span of the editor of WordPress.
	 */
	protected function convertStyle(DOMElement $node, string $output): string
	{
		$style = $node->getAttribute('style');

		if (preg_match('#text-decoration:\s*underline#i', $style))
		{
			$output = "[u]{$output}[/u]";
		}

		if (preg_match('#text-decoration:\s*line-through#i', $style))
		{
			$output = "[s]{$output}[/s]";
		}

		if (preg_match('#(?<![-\w])color:\s*(\#[0-9a-f]{3,6}|[a-z]+)#i', $style, $color))
		{
			$output = "[color={$color[1]}]{$output}[/color]";
		}

		return $output;
	}

	protected function convertLink(DOMElement $node, string $output): string
	{
		$href = trim($node->getAttribute('href'));

		if ($href === '')
		{
			return $output;
		}

		if (stripos($href, 'mailto:') === 0)
		{
			$email = substr($href, 7);

			return trim($output) === '' || trim($output) === $email ? "[email]{$email}[/email]" : "[email={$email}]{$output}[/email]";
		}

		// A link of the text to itself (the links which WordPress makes of the addresses in the text).
		if (trim($output) === '' || trim($output) === $href)
		{
			return "[url]{$href}[/url]";
		}

		return "[url={$href}]{$output}[/url]";
	}

	/**
	 * A quote of bbPress is a blockquote. A plugin of quotes (GD bbPress Toolbox...) puts a title in it with the link to the
	 * quoted post: <div class="...quote-title"><a href=".../#post-12">Name wrote:</a></div>. It becomes the quote of Kunena,
	 * [quote="Name post=12"]: the messages keep their id.
	 */
	protected function convertBlockquote(DOMElement $node): string
	{
		$name  = '';
		$post  = 0;
		$title = null;

		foreach ($node->childNodes as $child)
		{
			if ($child instanceof DOMElement)
			{
				$class = $child->getAttribute('class');

				if (str_contains($class, 'quote-title') || str_contains($class, 'quote-author') || strtolower($child->tagName) === 'cite')
				{
					$title = $child;
				}

				break;
			}

			if (trim((string) $child->nodeValue) !== '')
			{
				break;
			}
		}

		if ($title)
		{
			foreach ($title->getElementsByTagName('a') as $link)
			{
				if (preg_match('#[\#?&](?:post-|p=|reply_id=)(\d+)#', $link->getAttribute('href'), $match))
				{
					$post = (int) $match[1];
				}
			}

			$name = trim(preg_replace('#\s+#u', ' ', (string) $title->textContent));

			// "Name wrote:", "Name said:": the name without the verb.
			$name = preg_replace('#^(.+?)\s+\S+:$#u', '$1', $name);
			$name = trim($name, " :\"\u{a0}");
			$title->parentNode->removeChild($title);
		}

		$text  = trim($this->convertChildren($node, false), "\n");
		$quote = $name !== '' || $post ? '[quote="' . str_replace(array('"', ']'), '', $name) . ($post ? " post={$post}" : '') . '"]' : '[quote]';

		return "{$quote}{$text}[/quote]";
	}

	/**
	 * The quotes of the BBCode of a plugin or an import: [quote quote=12] or [quote post=12] (the id of the quoted post) into
	 * the quote of Kunena, [quote="Name post=12"].
	 */
	protected function convertQuotes(string $s): string
	{
		if (stripos($s, '[quote ') === false)
		{
			return $s;
		}

		return preg_replace_callback(
			'#\[quote\s+(?:quote|post|post_id|id)=["\']?(\d+)["\']?\s*\]#i',
			fn (array $m): string => '[quote="' . str_replace(array('"', ']'), '', $this->getAuthorName((int) $m[1])) . ' post=' . $m[1] . '"]',
			$s
		);
	}

	/**
	 * The name of the author of a topic or a reply (for a quote).
	 */
	protected function getAuthorName(int $id): string
	{
		if (!isset($this->authors[$id]))
		{
			$query = "SELECT IF(p.post_author > 0, u.display_name, {$this->metaColumn('p.ID', '_bbp_anonymous_name')})
				FROM #__posts AS p
				LEFT JOIN #__users AS u ON u.ID = p.post_author
				WHERE p.ID = {$id}";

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
	 * The roles of the users in the site: the capabilities of WordPress ({prefix}capabilities), which have the role of
	 * bbPress too (bbp_keymaster, bbp_moderator, bbp_participant, bbp_spectator, bbp_blocked).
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
		$prefix  = $this->ext_database->getPrefix();

		// A multisite marks the users of spam and the deleted users.
		$spam    = $this->hasColumn('#__users', 'spam') ? ' OR u.spam > 0' : '';
		$deleted = $this->hasColumn('#__users', 'deleted') ? ' OR u.deleted > 0' : '';
		$posted  = $this->ext_database->quote("{$prefix}_bbp_last_posted");
		$query   = "SELECT
			u.ID AS extid,
			u.user_login AS extusername,
			u.display_name AS name,
			u.user_login AS username,
			u.user_email AS email,
			u.user_pass AS password,
			'Registered' AS usertype,
			IF(u.user_status > 0{$spam}{$deleted}, 1, 0) AS block,
			u.user_registered AS registerDate,
			(SELECT MAX(CAST(m.meta_value AS UNSIGNED)) FROM #__usermeta AS m WHERE m.user_id = u.ID AND m.meta_key IN ({$posted}, '_bbp_last_posted')) AS last_posted,
			(SELECT m.meta_value FROM #__usermeta AS m WHERE m.user_id = u.ID AND m.meta_key = 'session_tokens' LIMIT 1) AS sessions,
			NULL AS params
		FROM #__users AS u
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

			$userRoles = $roles[(int) $row->extid] ?? array();

			if (\in_array('administrator', $userRoles, true))
			{
				$row->usertype = 'Administrator';
			}

			if (\in_array('bbp_blocked', $userRoles, true))
			{
				$row->block = 1;
			}

			// WordPress 6.8 and later: $wp$2y$ (bcrypt of a HMAC of the password), phpass $P$ before, md5 in old sites.
			$row->password = $row->password !== '' ? 'bbpress::' . $row->password : '';

			// The last visit: the last login of a session which is still there, or the last post.
			$last = (int) $row->last_posted;

			foreach ((array) self::unserialize($row->sessions) as $session)
			{
				if (\is_array($session) && isset($session['login']))
				{
					$last = max($last, (int) $session['login']);
				}
			}

			$row->lastvisitDate = $last > 0 ? gmdate('Y-m-d H:i:s', $last) : '0000-00-00 00:00:00';
			unset($row->last_posted, $row->sessions);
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
		$public  = self::PUBLIC_STATUSES;
		$query   = "SELECT
			u.ID AS userid,
			'flat' AS view,
			'' AS signature,
			0 AS moderator,
			NULL AS banned,
			0 AS ordering,
			(SELECT COUNT(*) FROM #__posts AS p WHERE p.post_author = u.ID AND p.post_type IN ('topic', 'reply')
				AND p.post_status IN ({$public})) AS posts,
			'' AS avatar,
			0 AS karma,
			0 AS karma_time,
			0 AS uhits,
			0 AS gender,
			(SELECT m.meta_value FROM #__usermeta AS m WHERE m.user_id = u.ID AND m.meta_key = 'description' LIMIT 1) AS personalText,
			u.user_url AS websiteurl,
			u.user_url AS websitename,
			0 AS `rank`,
			1 AS hideEmail,
			1 AS showOnline
		FROM #__users AS u
		WHERE u.ID > {$lastkey}
		ORDER BY u.ID ASC";
		$result  = $this->getExportData($query, 0, $limit, 'userid');
		$mods    = array();

		foreach ($this->getModerators() as $mod)
		{
			$mods[$mod->user_id] = 1;
		}

		foreach ($result as &$row)
		{
			$row->moderator = (int) isset($mods[$row->userid]);
			$this->parseText($row->personalText);
			$this->parseText($row->websiteurl);
			$row->websitename = preg_replace('#^https?://(www\.)?|/$#i', '', (string) $row->websiteurl);
		}

		return $result;
	}

	/**
	 * Count total number of categories to be exported
	 */
	public function countCategories()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__posts WHERE post_type = 'forum' AND post_status NOT IN ('auto-draft', 'inherit', 'draft')");
	}

	/**
	 * Export sections and categories
	 *
	 * Returns list of category objects containing database fields
	 * to #__kunena_categories.
	 *
	 * A forum of bbPress is private (only the users who are logged in), hidden (only the moderators) or public. A forum of the
	 * type category has only forums, a closed forum is locked.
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
			f.ID AS id,
			f.post_parent AS parent_id,
			f.post_title AS name,
			f.post_name AS alias,
			0 AS icon_id,
			IFNULL({$this->metaColumn('f.ID', '_bbp_status')} = 'closed', 0) AS locked,
			'joomla.level' AS accesstype,
			CASE f.post_status WHEN 'private' THEN 2 WHEN 'hidden' THEN 3 ELSE 1 END AS access,
			0 AS pub_access,
			1 AS pub_recurse,
			0 AS admin_access,
			1 AS admin_recurse,
			f.menu_order AS ordering,
			IF(f.post_status IN ('publish', 'private', 'hidden'), 1, 0) AS published,
			null AS channels,
			0 AS checked_out,
			'0000-00-00 00:00:00' AS checked_out_time,
			0 AS review,
			0 AS allow_anonymous,
			0 AS post_anonymous,
			0 AS hits,
			f.post_content AS description,
			'' AS headerdesc,
			'' AS class_sfx,
			0 AS allow_polls,
			'' AS topic_ordering,
			0 AS last_topic_id,
			0 AS last_post_id,
			0 AS last_post_time,
			'' AS params
		FROM #__posts AS f
		WHERE f.post_type = 'forum' AND f.post_status NOT IN ('auto-draft', 'inherit', 'draft') AND f.ID > {$lastkey}
		ORDER BY f.ID ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$this->parseText($row->name);
			$row->alias = OutputFilter::stringURLSafe(urldecode((string) $row->alias) ?: $row->name);
			$this->parseBBCode($row->description);
		}

		return $result;
	}

	/**
	 * The moderators: the role bbp_moderator moderates every forum (category 0), a moderator of a forum (bbPress 2.6) is in
	 * the meta _bbp_moderator_id of the forum.
	 *
	 * @return object[] (user_id, category_id, role)
	 */
	protected function getModerators(): array
	{
		if ($this->moderators === null)
		{
			$this->moderators = array();
			$users            = $this->getUserIds();

			foreach ($this->getRoles() as $userid => $roles)
			{
				if (\in_array('bbp_moderator', $roles, true) && isset($users[$userid]))
				{
					$this->moderators["{$userid}:0"] = (object) array('user_id' => $userid, 'category_id' => 0, 'role' => 1);
				}
			}

			$query = "SELECT m.post_id, m.meta_value
				FROM #__postmeta AS m
				INNER JOIN #__posts AS f ON f.ID = m.post_id AND f.post_type = 'forum' AND f.post_status NOT IN ('auto-draft', 'inherit', 'draft')
				WHERE m.meta_key = '_bbp_moderator_id'
				ORDER BY m.meta_id";

			foreach ($this->getExportData($query) as $row)
			{
				$userid = (int) $row->meta_value;

				if (isset($users[$userid]))
				{
					$this->moderators["{$userid}:{$row->post_id}"] = (object) array('user_id' => $userid, 'category_id' => (int) $row->post_id, 'role' => 1);
				}
			}

			$this->moderators = array_values($this->moderators);
		}

		return $this->moderators;
	}

	/**
	 * The ids of the users of the forum.
	 *
	 * @return array<int, true>
	 */
	protected function getUserIds(): array
	{
		$users = array();

		foreach ($this->getExportData('SELECT ID FROM #__users') as $row)
		{
			$users[(int) $row->ID] = true;
		}

		return $users;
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
	 * The favorites and the subscriptions of the users. bbPress 2.6 keeps the user ids in the meta of the topic or the forum
	 * (_bbp_favorite, _bbp_subscription), bbPress 2.5 a list of ids in the user options ({prefix}_bbp_favorites,
	 * {prefix}_bbp_subscriptions for the topics, {prefix}_bbp_forum_subscriptions for the forums), which a site upgraded to
	 * 2.6 can still have: both are read.
	 *
	 * @return array{favorites: array, topics: array, forums: array} The pairs (user id, post id) by type.
	 */
	protected function getEngagements(): array
	{
		if ($this->engagements !== null)
		{
			return $this->engagements;
		}

		$statuses = self::POST_STATUSES;
		$posts    = array();
		$query    = "SELECT ID, post_type FROM #__posts
			WHERE (post_type = 'topic' AND post_status IN ({$statuses}))
				OR (post_type = 'forum' AND post_status NOT IN ('auto-draft', 'inherit', 'draft'))";

		foreach ($this->getExportData($query) as $row)
		{
			$posts[(int) $row->ID] = $row->post_type;
		}

		$users = $this->getUserIds();
		$pairs = array('favorites' => array(), 'topics' => array(), 'forums' => array());
		$add   = static function (string $type, int $userid, int $postid) use (&$pairs, $posts, $users): void
		{
			if (!isset($users[$userid], $posts[$postid]))
			{
				return;
			}

			// A favorite is a topic, a subscription a topic or a forum.
			$kind = $type === 'favorites' ? ($posts[$postid] === 'topic' ? 'favorites' : null) : ($posts[$postid] === 'topic' ? 'topics' : 'forums');

			if ($kind)
			{
				$pairs[$kind]["{$userid}:{$postid}"] = array($userid, $postid);
			}
		};

		// bbPress 2.6: the user ids in the meta of the post.
		$query = "SELECT post_id, meta_key, meta_value FROM #__postmeta WHERE meta_key IN ('_bbp_favorite', '_bbp_subscription') ORDER BY meta_id";

		foreach ($this->getExportData($query) as $row)
		{
			$add($row->meta_key === '_bbp_favorite' ? 'favorites' : 'subscriptions', (int) $row->meta_value, (int) $row->post_id);
		}

		// bbPress 2.5: the post ids in the options of the user (with the prefix of the site, as get_user_option() reads them).
		$prefix = $this->ext_database->getPrefix();
		$keys   = array();

		foreach (array('_bbp_favorites' => 'favorites', '_bbp_subscriptions' => 'subscriptions', '_bbp_forum_subscriptions' => 'subscriptions') as $key => $type)
		{
			$keys[$prefix . $key] = $type;
			$keys[$key]           = $type;
		}

		$db    = $this->ext_database;
		$query = 'SELECT user_id, meta_key, meta_value FROM #__usermeta WHERE meta_key IN (' . implode(',', array_map(array($db, 'quote'), array_keys($keys)))
			. ') ORDER BY umeta_id';

		foreach ($this->getExportData($query) as $row)
		{
			foreach (self::idList($row->meta_value) as $postid)
			{
				$add($keys[$row->meta_key], (int) $row->user_id, $postid);
			}
		}

		foreach ($pairs as &$list)
		{
			$list = array_values($list);
		}

		return $this->engagements = $pairs;
	}

	/**
	 * Count total number of category subscription columns to be exported
	 */
	public function countUserCategories_Subscribed()
	{
		return \count($this->getEngagements()['forums']);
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
		$result = array();

		foreach (\array_slice($this->getEngagements()['forums'], (int) $start, $limit ? (int) $limit : null) as [$userid, $postid])
		{
			$result[] = (object) array('user_id' => $userid, 'category_id' => $postid, 'subscribed' => 1);
		}

		return $result;
	}

	/**
	 * Count total number of topic subscriptions to be exported
	 */
	public function countUserTopics_Subscribed()
	{
		return \count($this->getEngagements()['topics']);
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
		$result = array();

		foreach (\array_slice($this->getEngagements()['topics'], (int) $start, $limit ? (int) $limit : null) as [$userid, $postid])
		{
			$result[] = (object) array('user_id' => $userid, 'topic_id' => $postid, 'subscribed' => 1);
		}

		return $result;
	}

	/**
	 * Count total number of favorites to be exported
	 */
	public function countFavorites()
	{
		return \count($this->getEngagements()['favorites']);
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
		$result = array();

		foreach (\array_slice($this->getEngagements()['favorites'], (int) $start, $limit ? (int) $limit : null) as [$userid, $postid])
		{
			$result[] = (object) array('userid' => $userid, 'thread' => $postid);
		}

		return $result;
	}

	/**
	 * The ids of the sticky topics: the meta _bbp_sticky_topics of the forums, and the option _bbp_super_sticky_topics (the
	 * topics which are sticky in every forum).
	 *
	 * @return array<int, true>
	 */
	protected function getStickies(): array
	{
		if ($this->stickies === null)
		{
			$this->stickies = array_fill_keys(self::idList($this->getOption('_bbp_super_sticky_topics')), true);

			foreach ($this->getExportData("SELECT meta_value FROM #__postmeta WHERE meta_key = '_bbp_sticky_topics'") as $row)
			{
				$this->stickies += array_fill_keys(self::idList($row->meta_value), true);
			}
		}

		return $this->stickies;
	}

	/**
	 * Count total number of topics to be exported
	 */
	public function countTopics()
	{
		$statuses = self::POST_STATUSES;

		return $this->getCount("SELECT COUNT(*) FROM #__posts WHERE post_type = 'topic' AND post_status IN ({$statuses})");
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
		$lastkey  = (int) $lastkey;
		$statuses = self::POST_STATUSES;
		$public   = self::PUBLIC_STATUSES;
		$query    = "SELECT
			t.ID AS id,
			t.post_parent AS category_id,
			t.post_title AS subject,
			0 AS icon_id,
			(t.post_status = 'closed') AS locked,
			" . self::holdColumn('t') . " AS hold,
			0 AS ordering,
			1 + (SELECT COUNT(*) FROM #__posts AS r WHERE r.post_parent = t.ID AND r.post_type = 'reply' AND r.post_status IN ({$public})) AS posts,
			0 AS hits,
			0 AS attachments,
			0 AS poll_id,
			0 AS moved_id,
			t.ID AS first_post_id,
			{$this->timeColumn('t')} AS first_post_time,
			t.post_author AS first_post_userid,
			t.post_content AS first_post_message,
			IF(t.post_author = 0, {$this->metaColumn('t.ID', '_bbp_anonymous_name')}, '') AS first_post_guest_name,
			(SELECT r.ID FROM #__posts AS r WHERE r.post_parent = t.ID AND r.post_type = 'reply' AND r.post_status IN ({$public})
				ORDER BY r.post_date DESC, r.ID DESC LIMIT 1) AS last_post_id,
			0 AS last_post_time,
			0 AS last_post_userid,
			'' AS last_post_message,
			'' AS last_post_guest_name,
			'' AS params
		FROM #__posts AS t
		WHERE t.post_type = 'topic' AND t.post_status IN ({$statuses}) AND t.ID > {$lastkey}
		ORDER BY t.ID ASC";
		$result   = $this->getExportData($query, 0, $limit, 'id');
		$stickies = $this->getStickies();
		$last     = array_filter(array_map(static fn ($row) => (int) $row->last_post_id, $result));
		$replies  = array();

		if ($last)
		{
			$query = "SELECT
				r.ID AS id,
				{$this->timeColumn('r')} AS time,
				r.post_author AS userid,
				r.post_content AS message,
				IF(r.post_author = 0, {$this->metaColumn('r.ID', '_bbp_anonymous_name')}, '') AS guest_name
			FROM #__posts AS r
			WHERE r.ID IN (" . implode(',', $last) . ')';
			$replies = $this->getExportData($query, 0, 0, 'id');
		}

		foreach ($result as &$row)
		{
			$row->ordering = (int) isset($stickies[(int) $row->id]);
			$this->parseText($row->subject);
			$this->parseText($row->first_post_guest_name);
			$this->parseBBCode($row->first_post_message);

			$reply = $replies[(int) $row->last_post_id] ?? null;

			if ($reply)
			{
				$row->last_post_time       = $reply->time;
				$row->last_post_userid     = $reply->userid;
				$row->last_post_message    = $reply->message;
				$row->last_post_guest_name = (string) $reply->guest_name;
				$this->parseText($row->last_post_guest_name);
				$this->parseBBCode($row->last_post_message);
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

			$row->first_post_guest_name = (string) $row->first_post_guest_name;
		}

		return $result;
	}

	/**
	 * Count total number of messages to be exported
	 */
	public function countMessages()
	{
		return $this->getCount("SELECT COUNT(*) FROM {$this->messageFrom()} WHERE {$this->messageWhere()}");
	}

	/**
	 * Export messages
	 *
	 * Returns list of message objects containing database fields
	 * to #__kunena_messages (and #__kunena_messages_text.message).
	 *
	 * The topic is the first message (parent 0), a reply answers the topic, or the reply of its meta _bbp_reply_to (the
	 * threaded replies of bbPress 2.4 and later).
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
			p.ID AS id,
			IF(p.post_type = 'topic', 0, IFNULL(NULLIF(CAST({$this->metaColumn('p.ID', '_bbp_reply_to')} AS UNSIGNED), 0), t.ID)) AS parent,
			t.ID AS thread,
			t.post_parent AS catid,
			IF(p.post_author = 0, {$this->metaColumn('p.ID', '_bbp_anonymous_name')}, u.display_name) AS name,
			p.post_author AS userid,
			IF(p.post_author = 0, {$this->metaColumn('p.ID', '_bbp_anonymous_email')}, u.user_email) AS email,
			p.post_title AS subject,
			t.post_title AS topic_subject,
			{$this->timeColumn('p')} AS time,
			{$this->metaColumn('p.ID', '_bbp_author_ip')} AS ip,
			0 AS topic_emoticon,
			(p.post_type = 'topic' AND p.post_status = 'closed') AS locked,
			" . self::holdColumn('p') . " AS hold,
			0 AS ordering,
			0 AS hits,
			0 AS moved,
			0 AS modified_by,
			{$this->timeColumn('p', 'post_modified')} AS modified_time,
			'' AS modified_reason,
			{$this->metaColumn('p.ID', '_bbp_revision_log')} AS revisions,
			p.post_type,
			p.post_content AS message
		FROM {$this->messageFrom()}
		LEFT JOIN #__users AS u ON u.ID = p.post_author
		WHERE {$this->messageWhere()} AND p.ID > {$lastkey}
		ORDER BY p.ID ASC";
		$result   = $this->getExportData($query, 0, $limit, 'id');
		$stickies = $this->getStickies();

		foreach ($result as &$row)
		{
			$this->parseText($row->name);
			$this->parseText($row->email);
			$this->parseText($row->subject);
			$this->parseText($row->topic_subject);

			// A reply of bbPress has the title "Reply To: <topic>".
			if ($row->post_type === 'reply' && (trim($row->subject) === '' || preg_match('#^\S+(\s+\S+)?:\s+' . preg_quote(trim($row->topic_subject), '#') . '$#u', trim($row->subject))))
			{
				$row->subject = 'Re: ' . $row->topic_subject;
			}

			if ($row->post_type === 'topic')
			{
				$row->ordering = (int) isset($stickies[(int) $row->id]);
			}

			// The last edit of the log of the revisions of bbPress: its author and reason.
			$revisions = self::unserialize($row->revisions);

			if (\is_array($revisions) && $revisions)
			{
				$revision             = end($revisions);
				$row->modified_by     = (int) ($revision['author'] ?? 0);
				$row->modified_reason = (string) ($revision['reason'] ?? '');
				$this->parseText($row->modified_reason);
			}
			else
			{
				$row->modified_time = 0;
			}

			$row->ip     = (string) $row->ip;
			$row->parent = (int) $row->parent;
			$this->parseBBCode($row->message);
			unset($row->topic_subject, $row->revisions, $row->post_type);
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
	 * Count total number of attachments to be exported
	 */
	public function countAttachments()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__posts AS a
			INNER JOIN ({$this->messageFrom()}) ON p.ID = a.post_parent
			WHERE a.post_type = 'attachment' AND {$this->messageWhere()}");
	}

	/**
	 * Export attachments in messages
	 *
	 * bbPress has no attachments of its own: the plugins of attachments (GD bbPress Attachments...) keep them in the media
	 * of WordPress, as attachments of the topic or the reply.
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
			a.ID AS id,
			a.post_parent AS mesid,
			a.post_author AS userid,
			NULL AS hash,
			0 AS size,
			'bbpress' AS folder,
			a.post_mime_type AS filetype,
			{$this->metaColumn('a.ID', '_wp_attached_file')} AS file,
			a.post_title AS caption
		FROM #__posts AS a
		INNER JOIN ({$this->messageFrom()}) ON p.ID = a.post_parent
		WHERE a.post_type = 'attachment' AND {$this->messageWhere()} AND a.ID > {$lastkey}
		ORDER BY a.ID ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');
		$uploads = $this->getUploadPath();

		foreach ($result as &$row)
		{
			$file = str_replace('\\', '/', (string) $row->file);

			// A file outside the uploads is not copied.
			$row->copypath      = $file !== '' && !str_contains($file, '..') ? "{$uploads}/" . ltrim($file, '/') : '';
			$row->filename_real = basename($file);
			$row->filename      = $row->id . '_' . preg_replace('/[^\w.\-]+/u', '_', $row->filename_real);
			$row->size          = $row->copypath && is_file($row->copypath) ? (int) filesize($row->copypath) : 0;
			$this->parseText($row->caption);
			unset($row->file);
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

		$options = $this->getOption(array('blogname', 'admin_email', '_bbp_topics_per_page', '_bbp_replies_per_page', '_bbp_edit_lock',
			'_bbp_throttle_time', '_bbp_enable_favorites', '_bbp_enable_subscriptions', '_bbp_allow_threaded_replies'));
		$value   = static fn (string $name) => isset($options[$name]) && $options[$name] !== '' ? $options[$name] : null;

		// The times of the export are in UTC.
		$config['timedelta'] = 0;

		$config['id']                 = 1;
		$config['board_title']        = $value('blogname') !== null ? html_entity_decode((string) $value('blogname'), ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
		$config['email']              = $value('admin_email');
		$config['threads_per_page']   = $value('_bbp_topics_per_page') !== null ? (int) $value('_bbp_topics_per_page') : null;
		$config['messages_per_page']  = $value('_bbp_replies_per_page') !== null ? (int) $value('_bbp_replies_per_page') : null;
		$config['allowfavorites']     = $value('_bbp_enable_favorites') !== null ? (int) $value('_bbp_enable_favorites') : null;
		$config['allowsubscriptions'] = $value('_bbp_enable_subscriptions') !== null ? (int) $value('_bbp_enable_subscriptions') : null;
		$config['floodprotection']    = $value('_bbp_throttle_time') !== null ? (int) $value('_bbp_throttle_time') : null;

		// bbPress locks the edit after some minutes, Kunena after some seconds.
		$config['useredittime'] = $value('_bbp_edit_lock') !== null ? (int) round((float) $value('_bbp_edit_lock') * 60) : null;

		if ($value('_bbp_allow_threaded_replies') !== null)
		{
			$config['enable_threaded_layouts'] = (int) $value('_bbp_allow_threaded_replies');
		}

		$result = array('1' => $config);

		return $result;
	}
}
