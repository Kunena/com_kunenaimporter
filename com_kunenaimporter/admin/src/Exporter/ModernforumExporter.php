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

/**
 * Modern Forum (com_modernforum, Mertsch-Web) Exporter Class
 *
 * A Joomla component: its tables are in the database of the site and its users are the Joomla users (their ids are kept).
 *
 * Modern Forum has categories, which hold subforums, which hold the topics. The categories become the sections of Kunena
 * (their id moved after the ids of the subforums, which keep theirs: the topics name them). The text of a topic is its
 * first message: it has no id of its own in Modern Forum, so it gets the id of the topic after the ids of the replies,
 * which keep theirs. The text is the HTML of the editor of Joomla.
 *
 * @todo The thanks of Modern Forum are not exported: the importer has no option for them.
 */
class ModernforumExporter extends Exporter
{
	/**
	 * Extension name ([a-z0-9_], without 'com_' prefix)
	 *
	 * @var string
	 */
	public $extname = 'modernforum';

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = 'Modern Forum';

	/**
	 * Minimum required version: 1.0.2 removed the copies of the first message of a topic from the replies.
	 *
	 * @var string or null
	 */
	protected $versionmin = '1.0.2';

	/**
	 * Maximum accepted version: the 1.x releases (1.5.0 tested). A 2.0 can change the tables.
	 *
	 * @var string or null
	 */
	protected $versionmax = '1.999.999';

	/** The row of the component in #__extensions (manifest_cache, params), read once. */
	protected $extension = false;

	/** The tables of the forum which are there, by their name with the prefix #__. */
	protected $tables = null;

	/** The highest id of a reply: the first message of a topic gets the id of the topic after it. */
	protected $postOffset = null;

	/** The highest id of a subforum: a category gets its id after it. */
	protected $categoryOffset = null;

	/**
	 * The row of com_modernforum in #__extensions.
	 */
	protected function getExtension()
	{
		if ($this->extension === false)
		{
			$query = "SELECT manifest_cache, params FROM #__extensions
				WHERE type='component' AND element=" . $this->ext_database->quote("com_{$this->extname}");

			try
			{
				$this->extension = $this->ext_database->setQuery($query, 0, 1)->loadObject();
			}
			catch (\RuntimeException $e)
			{
				$this->extension = null;
			}
		}

		return $this->extension;
	}

	/**
	 * Get component version: the manifest cache of Joomla, else the manifest file.
	 */
	public function getVersion()
	{
		$extension = $this->getExtension();
		$manifest  = $extension ? json_decode((string) $extension->manifest_cache) : null;

		if (\is_object($manifest) && !empty($manifest->version))
		{
			return (string) $manifest->version;
		}

		return parent::getVersion();
	}

	/**
	 * The settings of Modern Forum (the params of the component).
	 */
	public function &getConfig()
	{
		if (empty($this->config))
		{
			$extension    = $this->getExtension();
			$params       = $extension ? json_decode((string) $extension->params, true) : null;
			$this->config = \is_array($params) ? $params : array();
		}

		return $this->config;
	}

	/**
	 * Whether a table of the forum is there: older versions do not have all of them.
	 */
	protected function hasTable(string $table): bool
	{
		if ($this->tables === null)
		{
			try
			{
				$this->tables = array_flip($this->ext_database->getTableList());
			}
			catch (\RuntimeException $e)
			{
				$this->tables = array();
			}
		}

		return isset($this->tables[$this->ext_database->replacePrefix($table)]);
	}

	/**
	 * The folder of the site, where the files of the forum are (media/com_modernforum).
	 */
	protected function getRoot(): string
	{
		return rtrim((string) ($this->basepath ?: JPATH_ROOT), '/\\');
	}

	protected function getPostOffset(): int
	{
		if ($this->postOffset === null)
		{
			$this->postOffset = $this->getCount("SELECT MAX(id) FROM #__modernforum_posts");
		}

		return $this->postOffset;
	}

	protected function getCategoryOffset(): int
	{
		if ($this->categoryOffset === null)
		{
			$this->categoryOffset = $this->getCount("SELECT MAX(id) FROM #__modernforum_subforums");
		}

		return $this->categoryOffset;
	}

	/**
	 * A date of the forum (UTC, as Joomla stores it) in seconds, whatever the time zone of the connection is.
	 */
	protected static function time(string $column): string
	{
		return "TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', {$column})";
	}

	/**
	 * A text without HTML (a title, a name, a signature): the forum stores it as it was written.
	 */
	protected function parseText(&$s)
	{
		$s = trim(html_entity_decode((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	}

	/**
	 * The HTML of a topic or a reply into BBCode. A text written without an editor (no tags) keeps its lines.
	 */
	protected function parseHTML(&$html)
	{
		$html = (string) $html;

		if (trim($html) === '')
		{
			$html = '';

			return;
		}

		if (!preg_match('#<(?:[a-z][a-z0-9]*|/[a-z][a-z0-9]*)(?:\s[^>]*)?/?>#i', $html))
		{
			$html = trim(str_replace(array("\r\n", "\r", "\xC2\xA0"), array("\n", "\n", ' '), html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

			return;
		}

		$doc = new DOMDocument();
		libxml_use_internal_errors(true);
		$doc->loadHTML('<?xml encoding="UTF-8"><html><body><div>' . $html . '</div></body></html>', LIBXML_NONET);
		libxml_clear_errors();

		$root  = $doc->getElementsByTagName('div')->item(0);
		$codes = array();
		$text  = $root instanceof DOMElement ? $this->convertChildren($root, $codes) : '';

		// The white space of the HTML: no spaces around the lines, at most one empty line.
		$text = str_replace("\xC2\xA0", ' ', $text);
		$text = preg_replace('/[ \t]+/', ' ', $text);
		$text = preg_replace('/ *\n */', "\n", $text);
		$text = preg_replace('/\n{3,}/', "\n\n", $text);
		$text = trim($text);

		// The code blocks keep their white space.
		$html = preg_replace_callback(
			'/\x00(\d+)\x00/',
			static fn (array $m): string => $codes[(int) $m[1]] ?? '',
			$text
		);
	}

	/**
	 * The BBCode of the children of an element.
	 */
	protected function convertChildren(DOMNode $node, array &$codes): string
	{
		$output = '';

		foreach ($node->childNodes as $child)
		{
			if ($child instanceof DOMElement)
			{
				$output .= $this->convertElement($child, $codes);
			}
			elseif ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE)
			{
				$output .= preg_replace('/[\r\n\t ]+/', ' ', $child->nodeValue);
			}
		}

		return $output;
	}

	/**
	 * The BBCode of an element of the HTML.
	 */
	protected function convertElement(DOMElement $node, array &$codes): string
	{
		$tag = strtolower($node->tagName);

		switch ($tag)
		{
			case 'script':
			case 'style':
			case 'head':
			case 'title':
				return '';

			case 'br':
				return "\n";

			case 'hr':
				return "\n[hr]\n";

			case 'pre':
				// The text of the block as it is (a <code> in it too).
				$codes[] = '[code]' . rtrim(str_replace(array("\r\n", "\r"), "\n", $node->textContent)) . '[/code]';

				return "\n\x00" . (\count($codes) - 1) . "\x00\n";

			case 'img':
				$src = trim($node->getAttribute('src'));

				return $src !== '' ? "[img]{$src}[/img]" : '';
		}

		$inner = $this->convertChildren($node, $codes);

		switch ($tag)
		{
			case 'b':
			case 'strong':
				return $this->wrap('b', $inner);

			case 'i':
			case 'em':
			case 'cite':
				return $this->wrap('i', $inner);

			case 'u':
			case 'ins':
				return $this->wrap('u', $inner);

			case 's':
			case 'strike':
			case 'del':
				return $this->wrap('strike', $inner);

			case 'sub':
			case 'sup':
				return $this->wrap($tag, $inner);

			case 'code':
			case 'kbd':
			case 'samp':
				$codes[] = '[code]' . $node->textContent . '[/code]';

				return "\x00" . (\count($codes) - 1) . "\x00";

			case 'a':
				$href = trim($node->getAttribute('href'));

				if ($href === '' || $href[0] === '#' || preg_match('#^\s*javascript:#i', $href))
				{
					return $inner;
				}

				if (stripos($href, 'mailto:') === 0)
				{
					$email = substr($href, 7);

					return trim($inner) === '' || trim($inner) === $email ? "[email]{$email}[/email]" : "[email={$email}]{$inner}[/email]";
				}

				return trim($inner) === '' || trim($inner) === $href ? "[url]{$href}[/url]" : "[url={$href}]{$inner}[/url]";

			case 'font':
				if ($node->getAttribute('color') !== '')
				{
					$inner = $this->wrap('color', $inner, $node->getAttribute('color'));
				}

				return $inner;

			case 'span':
				return $this->applyStyle($node, $inner);

			case 'h1':
			case 'h2':
			case 'h3':
			case 'h4':
			case 'h5':
			case 'h6':
				$size = 7 - (int) $tag[1];

				return "\n" . $this->wrap('size', $this->wrap('b', trim($inner)), (string) $size) . "\n";

			case 'blockquote':
				return "\n" . $this->wrap('quote', trim($inner)) . "\n";

			case 'ul':
			case 'ol':
				return "\n[{$tag}]" . trim($inner) . "[/{$tag}]\n";

			case 'li':
				return '[li]' . trim($inner) . '[/li]';

			case 'table':
				return "\n[table]" . trim($inner) . "[/table]\n";

			case 'tr':
				return '[tr]' . trim($inner) . '[/tr]';

			case 'th':
				return '[td]' . $this->wrap('b', trim($inner)) . '[/td]';

			case 'td':
				return '[td]' . trim($inner) . '[/td]';

			case 'p':
			case 'div':
			case 'address':
			case 'section':
			case 'article':
			case 'figure':
			case 'figcaption':
				$inner = $this->applyStyle($node, trim($inner));

				if (preg_match('/text-align\s*:\s*(center|right|left)/i', $node->getAttribute('style'), $align))
				{
					$inner = $this->wrap(strtolower($align[1]), $inner);
				}

				return "\n{$inner}\n";

			default:
				// thead, tbody, caption, label... : their text only.
				return $inner;
		}
	}

	/**
	 * The inline style of an element (the editor writes underline and colours as styles).
	 */
	protected function applyStyle(DOMElement $node, string $inner): string
	{
		$style = strtolower($node->getAttribute('style'));

		if ($style === '' || trim($inner) === '')
		{
			return $inner;
		}

		if (preg_match('/(?:^|;)\s*color\s*:\s*([#a-z0-9(),.%\s]+?)\s*(?:;|$)/', $style, $color))
		{
			$inner = $this->wrap('color', $inner, $color[1]);
		}

		if (preg_match('/font-weight\s*:\s*(bold|[6-9]00)/', $style))
		{
			$inner = $this->wrap('b', $inner);
		}

		if (preg_match('/font-style\s*:\s*italic/', $style))
		{
			$inner = $this->wrap('i', $inner);
		}

		if (preg_match('/text-decoration[a-z-]*\s*:[^;]*underline/', $style))
		{
			$inner = $this->wrap('u', $inner);
		}

		if (preg_match('/text-decoration[a-z-]*\s*:[^;]*line-through/', $style))
		{
			$inner = $this->wrap('strike', $inner);
		}

		return $inner;
	}

	/**
	 * A BBCode tag around a text, none around an empty text.
	 */
	protected function wrap(string $tag, string $inner, ?string $value = null): string
	{
		if (trim($inner) === '')
		{
			return $inner;
		}

		$open = $value === null ? "[{$tag}]" : "[{$tag}=" . str_replace(array('[', ']'), '', $value) . ']';

		return "{$open}{$inner}[/{$tag}]";
	}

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

		$params  = $this->getConfig();
		$premium = !empty($params['premium_activated']);

		// The dates of the forum are in UTC, as the times of Kunena.
		$config['timedelta']         = 0;
		$config['id']                = 1;
		$config['board_title']       = $premium && trim((string) ($params['custom_forum_name'] ?? '')) !== '' ? trim($params['custom_forum_name']) : null;
		$config['threads_per_page']  = isset($params['topics_per_page']) ? (int) $params['topics_per_page'] : null;
		$config['messages_per_page'] = isset($params['posts_per_page']) ? (int) $params['posts_per_page'] : null;
		$config['showstats']         = isset($params['show_statistics']) ? (int) $params['show_statistics'] : null;
		$config['allowsubscriptions'] = $premium && !empty($params['enable_subscriptions']) ? 1 : null;

		$result = array('1' => $config);

		return $result;
	}

	/**
	 * Count total number of user profiles to be exported
	 */
	public function countUserProfile()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__modernforum_user_profiles");
	}

	/**
	 * Export user profiles
	 *
	 * Returns list of user profile objects containing database fields to #__kunena_users. The avatar is copied.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported user id
	 *
	 * @return array
	 */
	public function &exportUserProfile($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$query   = "SELECT
			p.user_id AS userid,
			'flat' AS view,
			p.signature AS signature,
			0 AS moderator,
			0 AS ordering,
			(SELECT COUNT(*) FROM #__modernforum_topics AS t WHERE t.created_by = p.user_id AND t.published = 1)
				+ (SELECT COUNT(*) FROM #__modernforum_posts AS r WHERE r.created_by = p.user_id AND r.published = 1) AS posts,
			p.avatar AS avatar,
			0 AS karma,
			0 AS karma_time,
			0 AS uhits,
			'' AS personalText,
			0 AS gender,
			p.location AS location,
			NULL AS websitename,
			p.website AS websiteurl,
			0 AS `rank`,
			1 AS hideEmail,
			1 AS showOnline
		FROM #__modernforum_user_profiles AS p
		WHERE p.user_id > {$lastkey}
		ORDER BY p.user_id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'userid');
		$path    = $this->getRoot() . '/media/com_modernforum/avatars';

		foreach ($result as $row)
		{
			$this->parseText($row->signature);
			$this->parseText($row->location);
			$row->location = mb_substr($row->location, 0, 50);

			// Kunena keeps 50 characters of the website: without its scheme, or not at all.
			$website = trim((string) $row->websiteurl);

			if (mb_strlen($website) > 50)
			{
				$website = preg_replace('#^https?://#i', '', $website);
			}

			$row->websiteurl = mb_strlen($website) > 50 ? '' : $website;

			// The file of the avatar is in the folder of the avatars of the forum (never outside it).
			$avatar = (string) $row->avatar;

			if ($avatar !== '' && $avatar === basename($avatar) && !str_contains($avatar, '..') && is_file("{$path}/{$avatar}"))
			{
				$row->copypath = "{$path}/{$avatar}";
				$row->avatar   = "users/{$avatar}";
			}
			else
			{
				$row->avatar = '';
			}
		}

		return $result;
	}

	/**
	 * Count total number of sessions to be exported
	 */
	public function countSessions()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__modernforum_user_profiles WHERE last_visit IS NOT NULL");
	}

	/**
	 * Export the last visits: what is older than the last visit is read.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportSessions($start = 0, $limit = 0)
	{
		$time   = self::time('last_visit');
		$query  = "SELECT
			user_id AS userid,
			NULL AS allowed,
			{$time} AS lasttime,
			'' AS readtopics,
			{$time} AS currvisit
		FROM #__modernforum_user_profiles
		WHERE last_visit IS NOT NULL
		ORDER BY user_id";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	/**
	 * Count total number of categories to be exported: the categories and the subforums.
	 */
	public function countCategories()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__modernforum_categories")
			+ $this->getCount("SELECT COUNT(*) FROM #__modernforum_subforums");
	}

	/**
	 * Export sections and categories
	 *
	 * The categories of Modern Forum are the sections of Kunena (id after the ids of the subforums), its subforums the
	 * categories of Kunena (they keep their id). Every category has the access level of the forum.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported category id
	 *
	 * @return array
	 */
	public function &exportCategories($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$offset  = $this->getCategoryOffset();
		$params  = $this->getConfig();
		$access  = max(1, (int) ($params['access_level'] ?? 1));
		$common  = "'joomla.level' AS accesstype,
				{$access} AS access,
				0 AS pub_access,
				1 AS pub_recurse,
				0 AS admin_access,
				1 AS admin_recurse,
				0 AS locked,
				0 AS review,
				0 AS allow_anonymous,
				0 AS post_anonymous,
				0 AS hits,
				'' AS headerdesc,
				'' AS class_sfx,
				0 AS allow_polls,
				'' AS params";
		$query   = "SELECT * FROM (
			(SELECT
				s.id AS id,
				s.category_id + {$offset} AS parent_id,
				s.title AS name,
				s.alias AS alias,
				s.description AS description,
				s.published AS published,
				s.ordering AS ordering,
				{$common},
				(SELECT COUNT(*) FROM #__modernforum_topics AS t WHERE t.subforum_id = s.id AND t.published = 1) AS numTopics,
				(SELECT COUNT(*) FROM #__modernforum_topics AS t WHERE t.subforum_id = s.id AND t.published = 1)
					+ (SELECT COUNT(*) FROM #__modernforum_posts AS p INNER JOIN #__modernforum_topics AS t ON t.id = p.topic_id
						WHERE t.subforum_id = s.id AND t.published = 1 AND p.published = 1) AS numPosts
			FROM #__modernforum_subforums AS s)
			UNION ALL
			(SELECT
				c.id + {$offset} AS id,
				0 AS parent_id,
				c.title AS name,
				c.alias AS alias,
				c.description AS description,
				c.published AS published,
				c.ordering AS ordering,
				{$common},
				0 AS numTopics,
				0 AS numPosts
			FROM #__modernforum_categories AS c)
		) AS cat
		WHERE cat.id > {$lastkey}
		ORDER BY cat.id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as $row)
		{
			$this->parseText($row->name);
			$this->parseText($row->description);
			$row->last_topic_id  = 0;
			$row->last_post_id   = 0;
			$row->last_post_time = 0;

			if ($row->parent_id && $row->numTopics)
			{
				$last = $this->getLastMessage('t.subforum_id = ' . (int) $row->id);

				if ($last)
				{
					$row->last_topic_id  = (int) $last->topic_id;
					$row->last_post_id   = (int) $last->id;
					$row->last_post_time = (int) $last->time;
				}
			}
		}

		return $result;
	}

	/**
	 * The last published message (a topic or a reply) of the topics which match a condition.
	 *
	 * @return  object|null  (id, topic_id, time, userid, guest, message)
	 */
	protected function getLastMessage(string $where)
	{
		$offset = $this->getPostOffset();
		$query  = "SELECT * FROM (
			(SELECT t.id + {$offset} AS id, t.id AS topic_id, t.created AS created, " . self::time('t.created') . " AS time,
				t.created_by AS userid, t.created_by_alias AS guest, t.content AS message
			FROM #__modernforum_topics AS t
			WHERE t.published = 1 AND {$where})
			UNION ALL
			(SELECT p.id AS id, p.topic_id AS topic_id, p.created AS created, " . self::time('p.created') . " AS time,
				p.created_by AS userid, p.created_by_alias AS guest, p.content AS message
			FROM #__modernforum_posts AS p
			INNER JOIN #__modernforum_topics AS t ON t.id = p.topic_id
			WHERE p.published = 1 AND t.published = 1 AND {$where})
		) AS m
		ORDER BY m.created DESC, m.id DESC";

		$result = $this->getExportData($query, 0, 1);

		return $result ? reset($result) : null;
	}

	/**
	 * Count total number of category subscriptions to be exported
	 */
	public function countUserCategories_Subscribed()
	{
		if (!$this->hasTable('#__modernforum_subscriptions'))
		{
			return false;
		}

		return $this->getCount("SELECT COUNT(*) FROM #__modernforum_subscriptions
			WHERE (subscription_type = 'subforum' AND subforum_id > 0) OR (subscription_type = 'category' AND category_id > 0)");
	}

	/**
	 * Export the subscriptions of the subforums and the categories
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserCategories_Subscribed($start = 0, $limit = 0)
	{
		$offset = $this->getCategoryOffset();
		$query  = "SELECT
			user_id AS user_id,
			IF(subscription_type = 'category', category_id + {$offset}, subforum_id) AS category_id,
			1 AS subscribed
		FROM #__modernforum_subscriptions
		WHERE (subscription_type = 'subforum' AND subforum_id > 0) OR (subscription_type = 'category' AND category_id > 0)
		ORDER BY id";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of topics to be exported
	 */
	public function countTopics()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__modernforum_topics");
	}

	/**
	 * Export topics
	 *
	 * Returns list of topic objects containing database fields to #__kunena_topics.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported topic id
	 *
	 * @return array
	 */
	public function &exportTopics($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey     = (int) $lastkey;
		$offset      = $this->getPostOffset();
		$attachments = $this->hasTable('#__modernforum_attachments')
			? "(SELECT COUNT(*) FROM #__modernforum_attachments AS a LEFT JOIN #__modernforum_posts AS ap ON ap.id = a.post_id
				WHERE (a.post_id IS NULL AND a.topic_id = t.id) OR ap.topic_id = t.id)"
			: '0';
		$query       = "SELECT
			t.id AS id,
			t.subforum_id AS category_id,
			t.title AS subject,
			0 AS icon_id,
			t.locked AS locked,
			IF(t.published = 1, 0, 1) AS hold,
			t.sticky AS ordering,
			1 + (SELECT COUNT(*) FROM #__modernforum_posts AS c WHERE c.topic_id = t.id AND c.published = 1) AS posts,
			t.views AS hits,
			{$attachments} AS attachments,
			0 AS poll_id,
			0 AS moved_id,
			t.id + {$offset} AS first_post_id,
			" . self::time('t.created') . " AS first_post_time,
			t.created_by AS first_post_userid,
			t.content AS first_post_message,
			IF(t.created_by = 0, t.created_by_alias, '') AS first_post_guest_name,
			l.id AS last_post_id,
			" . self::time('l.created') . " AS last_post_time,
			l.created_by AS last_post_userid,
			l.content AS last_post_message,
			IF(l.created_by = 0, l.created_by_alias, '') AS last_post_guest_name,
			'' AS params
		FROM #__modernforum_topics AS t
		LEFT JOIN #__modernforum_posts AS l ON l.id = (
			SELECT r.id FROM #__modernforum_posts AS r WHERE r.topic_id = t.id AND r.published = 1 ORDER BY r.created DESC, r.id DESC LIMIT 1
		)
		WHERE t.id > {$lastkey}
		ORDER BY t.id ASC";
		$result      = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as $row)
		{
			$this->parseText($row->subject);
			$this->parseText($row->first_post_guest_name);
			$this->parseHTML($row->first_post_message);

			// A topic without a reply: its first message is the last one.
			if (!$row->last_post_id)
			{
				$row->last_post_id         = $row->first_post_id;
				$row->last_post_time       = $row->first_post_time;
				$row->last_post_userid     = $row->first_post_userid;
				$row->last_post_message    = $row->first_post_message;
				$row->last_post_guest_name = $row->first_post_guest_name;
			}
			else
			{
				$this->parseText($row->last_post_guest_name);
				$this->parseHTML($row->last_post_message);
			}
		}

		return $result;
	}

	/**
	 * Count total number of messages to be exported: the topics (their first message) and the replies.
	 */
	public function countMessages()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__modernforum_topics")
			+ $this->getCount("SELECT COUNT(*) FROM #__modernforum_posts");
	}

	/**
	 * Export messages
	 *
	 * Returns list of message objects containing database fields to #__kunena_messages (and #__kunena_messages_text.message).
	 * The replies keep their id, the first message of a topic has the id of the topic after the ids of the replies.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported message id
	 *
	 * @return array
	 */
	public function &exportMessages($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$offset  = $this->getPostOffset();
		$query   = "SELECT * FROM (
			(SELECT
				t.id + {$offset} AS id,
				0 AS parent,
				t.id AS thread,
				t.subforum_id AS catid,
				IF(t.created_by_alias != '', t.created_by_alias, u.username) AS name,
				t.created_by AS userid,
				IF(t.created_by > 0, u.email, '') AS email,
				t.title AS subject,
				" . self::time('t.created') . " AS time,
				NULL AS ip,
				0 AS topic_emoticon,
				t.locked AS locked,
				IF(t.published = 1, 0, 1) AS hold,
				t.sticky AS ordering,
				0 AS hits,
				0 AS moved,
				IF(t.modified IS NULL, 0, t.modified_by) AS modified_by,
				IF(t.modified IS NULL, NULL, " . self::time('t.modified') . ") AS modified_time,
				'' AS modified_reason,
				t.content AS message
			FROM #__modernforum_topics AS t
			LEFT JOIN #__users AS u ON u.id = t.created_by)
			UNION ALL
			(SELECT
				p.id AS id,
				IFNULL(t.id, p.topic_id) + {$offset} AS parent,
				p.topic_id AS thread,
				IFNULL(t.subforum_id, 0) AS catid,
				IF(p.created_by_alias != '', p.created_by_alias, u.username) AS name,
				p.created_by AS userid,
				IF(p.created_by > 0, u.email, '') AS email,
				t.title AS subject,
				" . self::time('p.created') . " AS time,
				NULL AS ip,
				0 AS topic_emoticon,
				0 AS locked,
				IF(p.published = 1, 0, 1) AS hold,
				0 AS ordering,
				0 AS hits,
				0 AS moved,
				IF(p.modified IS NULL, 0, p.modified_by) AS modified_by,
				IF(p.modified IS NULL, NULL, " . self::time('p.modified') . ") AS modified_time,
				'' AS modified_reason,
				p.content AS message
			FROM #__modernforum_posts AS p
			LEFT JOIN #__modernforum_topics AS t ON t.id = p.topic_id
			LEFT JOIN #__users AS u ON u.id = p.created_by)
		) AS m
		WHERE m.id > {$lastkey}
		ORDER BY m.id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as $row)
		{
			$this->parseText($row->name);
			$this->parseText($row->subject);
			$this->parseHTML($row->message);
			$row->modified_by = (int) $row->modified_by;
			$row->name        = (string) $row->name;
			$row->email       = (string) $row->email;
		}

		return $result;
	}

	/**
	 * Count total number of attachments to be exported
	 */
	public function countAttachments()
	{
		if (!$this->hasTable('#__modernforum_attachments'))
		{
			return false;
		}

		return $this->getCount("SELECT COUNT(*) FROM #__modernforum_attachments WHERE post_id > 0 OR topic_id > 0");
	}

	/**
	 * Export attachments
	 *
	 * Returns list of attachment objects containing database fields to #__kunena_attachments. The file is copied from
	 * media/com_modernforum/attachments. An attachment of a topic belongs to its first message.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported attachment id
	 *
	 * @return array
	 */
	public function &exportAttachments($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$offset  = $this->getPostOffset();
		$query   = "SELECT
			id AS id,
			IF(post_id > 0, post_id, topic_id + {$offset}) AS mesid,
			created_by AS userid,
			NULL AS hash,
			file_size AS size,
			'modernforum' AS folder,
			file_type AS filetype,
			filename AS filename,
			original_filename AS filename_real,
			'' AS caption,
			0 AS protected
		FROM #__modernforum_attachments
		WHERE (post_id > 0 OR topic_id > 0) AND id > {$lastkey}
		ORDER BY id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');
		$path    = $this->getRoot() . '/media/com_modernforum/attachments';

		foreach ($result as $row)
		{
			$filename = (string) $row->filename;
			$this->parseText($row->filename_real);
			$row->copypath = '';

			// The file is in the folder of the attachments of the forum (never outside it).
			if ($filename !== '' && $filename === basename($filename) && !str_contains($filename, '..') && is_file("{$path}/{$filename}"))
			{
				$row->copypath = "{$path}/{$filename}";
			}

			if (trim((string) $row->filetype) === '')
			{
				$row->filetype = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
			}

			$row->filename = basename(str_replace('\\', '/', $filename));
		}

		return $result;
	}
}
