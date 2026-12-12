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

use DOMElement;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\Registry\Registry;

/**
 * TF Forum Exporter Class
 *
 * Exports the data of TF Forum (Joomla Fry), a component of this Joomla site: its users are the Joomla users.
 *
 * TF Forum has no categories. Its topics go into one category under a section; the topics whose Front is off (TF Forum
 * shows them only to their author: a support ticket) go into a category of their own, which only the group of the option
 * Allowed Group of TF Forum (Super Users by default) can read.
 *
 * The first message of a topic is the topic itself (#__tff_topic.description) and keeps the id of the topic. The ids of
 * the replies come after the highest id of the topics.
 *
 * The text is HTML (a textarea, or the editor of Joomla when TF Forum enables it), converted to BBCode.
 * The attachments (TF Forum Pro) are paths relative to the Joomla site, several of them separated by commas.
 *
 * @since  8.0.0
 */
class TfforumExporter extends Exporter
{
	/**
	 * Extension name ([a-z0-9_], without 'com_' prefix)
	 *
	 * @var string
	 */
	public $extname = 'tfforum';

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = 'TF Forum';

	/**
	 * Minimum required version: 1.1.6 named the text of the topics and the replies description and their author created_by.
	 *
	 * @var string or null
	 */
	protected $versionmin = '1.1.6';

	/**
	 * Maximum accepted version: 2.x (2.3.4 tested). A next major release is refused until it is tested.
	 *
	 * @var string or null
	 */
	protected $versionmax = '2.999.999';

	/**
	 * The section of the forum.
	 */
	protected const SECTION = 1;

	/**
	 * The category of the topics which TF Forum lists (Front on).
	 */
	protected const CATEGORY = 2;

	/**
	 * The category of the topics which only their author could see (Front off).
	 */
	protected const CATEGORY_PRIVATE = 3;

	/**
	 * The columns of the tables of the forum, by table.
	 *
	 * @var array
	 */
	protected $columns = array();

	/**
	 * The row of TF Forum in #__extensions (manifest_cache, params), false when it is not there.
	 *
	 * @var object|false|null
	 */
	protected $extension = null;

	/**
	 * The highest id of the topics: the id of a reply is its own id plus this.
	 *
	 * @var int|null
	 */
	protected $replyOffset = null;

	/**
	 * Whether the forum has topics whose Front is off.
	 *
	 * @var bool|null
	 */
	protected $privateTopics = null;

	/**
	 * Whether a column is in a table of the forum: older versions of TF Forum have fewer.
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
	 * The row of TF Forum in #__extensions.
	 */
	protected function getExtension()
	{
		if ($this->extension === null)
		{
			$this->extension = false;

			try
			{
				$query = "SELECT manifest_cache, params FROM #__extensions
					WHERE type='component' AND element=" . $this->ext_database->quote("com_{$this->extname}");
				$this->ext_database->setQuery($query, 0, 1);
				$this->extension = $this->ext_database->loadObject() ?: false;
			}
			catch (\RuntimeException $e)
			{
				$this->setError($e->getMessage());
			}
		}

		return $this->extension;
	}

	/**
	 * The options of TF Forum.
	 */
	public function &getConfig()
	{
		if (empty($this->config))
		{
			$extension    = $this->getExtension();
			$this->config = new Registry($extension ? (string) $extension->params : '');
		}

		return $this->config;
	}

	/**
	 * The version of TF Forum: from the manifest cache, else from the manifest file.
	 */
	public function getVersion()
	{
		$extension = $this->getExtension();

		if ($extension)
		{
			$manifest = json_decode((string) $extension->manifest_cache);

			if (\is_object($manifest) && !empty($manifest->version))
			{
				return (string) $manifest->version;
			}
		}

		return parent::getVersion();
	}

	/**
	 * The highest id of the topics.
	 */
	protected function getReplyOffset(): int
	{
		if ($this->replyOffset === null)
		{
			$this->ext_database->setQuery("SELECT MAX(id) FROM #__tff_topic");
			$this->replyOffset = (int) $this->ext_database->loadResult();
		}

		return $this->replyOffset;
	}

	/**
	 * A DATETIME of the forum (UTC) as a Unix time, whatever the time zone of the connection.
	 */
	protected function unixTime(string $column): string
	{
		return "IFNULL(TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', {$column}), 0)";
	}

	/**
	 * The hold of Kunena for the state of a topic or a reply: published (1) and archived (2) are visible, unpublished (0)
	 * waits for approval, trashed (-2) is deleted.
	 */
	protected function holdColumn(string $column): string
	{
		return "CASE WHEN {$column} IN (1, 2) THEN 0 WHEN {$column} = -2 THEN 2 ELSE 1 END";
	}

	/**
	 * The category of the topics of the alias t.
	 */
	protected function categoryColumn(): string
	{
		if (!$this->hasColumn('#__tff_topic', 'front'))
		{
			return (string) self::CATEGORY;
		}

		return 'IF(IFNULL(t.front, 0) = 1, ' . self::CATEGORY . ', ' . self::CATEGORY_PRIVATE . ')';
	}

	/**
	 * A column of the topics (alias t) when the version of TF Forum has it, else a value.
	 */
	protected function topicColumn(string $column, string $default = '0'): string
	{
		return $this->hasColumn('#__tff_topic', $column) ? "IFNULL(t.{$column}, {$default})" : $default;
	}

	/**
	 * The name of the author: the username, or the name which a guest gave (TF Forum before 1.5.4 kept it).
	 */
	protected function nameColumn(string $table, string $alias): string
	{
		return $this->hasColumn($table, 'name') ? "IF({$alias}.created_by > 0, u.username, {$alias}.name)" : 'u.username';
	}

	protected function emailColumn(string $table, string $alias): string
	{
		return $this->hasColumn($table, 'email') ? "IF({$alias}.created_by > 0, u.email, {$alias}.email)" : 'u.email';
	}

	/**
	 * Remove the HTML entities of a title.
	 */
	protected function parseText(&$s)
	{
		$s = html_entity_decode((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	/**
	 * Convert the text of a topic or a reply (HTML) to BBCode.
	 */
	protected function parseHTML(&$html)
	{
		$html = (string) $html;

		// A text without HTML (TF Forum without the editor nor "New Line to Break"): its lines stay lines.
		if (!preg_match('#<(p|br|div|ul|ol|li|h[1-6]|blockquote|pre|table|tr)\b#i', $html))
		{
			$html = preg_replace('/\r\n|\r|\n/', '<br>', $html);
		}

		parent::parseHTML($html);
	}

	protected function parseHtmlNode(DOMElement $node, $output)
	{
		switch ($node->tagName)
		{
			case 'blockquote':
				return "\n[quote]" . trim($output) . '[/quote]';
			case 'pre':
				return "\n[code]{$output}[/code]";
			case 'code':
				$parent = $node->parentNode;

				return $parent instanceof DOMElement && $parent->tagName === 'pre' ? $output : "[code]{$output}[/code]";
			case 's':
			case 'strike':
			case 'del':
				return "[s]{$output}[/s]";
			case 'sub':
			case 'sup':
				return "[{$node->tagName}]{$output}[/{$node->tagName}]";
			case 'a':
				$href = $this->siteUrl($node->getAttribute('href'));

				return $href === '' ? $output : "[url={$href}]{$output}[/url]";
			case 'img':
				$src = $this->siteUrl($node->getAttribute('src'));

				return $src === '' ? '' : "[img]{$src}[/img]";
			case 'span':
				if (preg_match('/(?:^|;)\s*color\s*:\s*(#[0-9a-f]{3,6}|[a-z]+)\s*(?:;|$)/i', $node->getAttribute('style'), $matches))
				{
					$output = "[color={$matches[1]}]{$output}[/color]";
				}

				return parent::parseHtmlNode($node, $output);
			case 'tr':
				return "{$output}\n";
			case 'td':
			case 'th':
				return "{$output} ";
			default:
				return parent::parseHtmlNode($node, $output);
		}
	}

	/**
	 * An address of the text: one relative to the Joomla site (the editor of Joomla writes images/...) from the root of the
	 * site, so that it works on every page of Kunena.
	 */
	protected function siteUrl(string $url): string
	{
		$url = trim($url);

		if ($url === '' || $url[0] === '/' || $url[0] === '#' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $url))
		{
			return $url;
		}

		return rtrim(Uri::root(true), '/') . '/' . $url;
	}

	/**
	 * Count total number of ranks to be exported
	 */
	public function countRanks()
	{
		return \count($this->getRanks());
	}

	/**
	 * Export user ranks: the ranks of the option Ranks of TF Forum (a title from a number of posts).
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportRanks($start = 0, $limit = 0)
	{
		$result = \array_slice($this->getRanks(), (int) $start, $limit > 0 ? (int) $limit : null, true);

		return $result;
	}

	/**
	 * The ranks of TF Forum, by id, from the lowest number of posts.
	 */
	protected function getRanks(): array
	{
		$ranks = array();

		foreach ((array) $this->getConfig()->get('ranks', array()) as $rank)
		{
			$rank  = (object) $rank;
			$title = (string) ($rank->rank_title ?? '');
			$this->parseText($title);

			if (trim($title) !== '')
			{
				$ranks[] = (object) array('rank_title' => trim($title), 'rank_min' => max(0, (int) ($rank->rank_min ?? 0)));
			}
		}

		usort($ranks, static fn ($a, $b) => $a->rank_min <=> $b->rank_min);
		$result = array();

		foreach ($ranks as $i => $rank)
		{
			$result[$i + 1] = (object) array(
				'rank_id'      => $i + 1,
				'rank_title'   => $rank->rank_title,
				'rank_min'     => $rank->rank_min,
				'rank_special' => 0,
				'rank_image'   => '',
			);
		}

		return $result;
	}

	/**
	 * Whether the forum has topics whose Front is off.
	 */
	protected function hasPrivateTopics(): bool
	{
		if ($this->privateTopics === null)
		{
			$this->privateTopics = $this->hasColumn('#__tff_topic', 'front')
				&& $this->getCount("SELECT COUNT(*) FROM #__tff_topic WHERE IFNULL(front, 0) != 1") > 0;
		}

		return $this->privateTopics;
	}

	/**
	 * Count total number of categories to be exported: the section, the category of the topics, and the category of the
	 * topics whose Front is off when there are some.
	 */
	public function countCategories()
	{
		return 2 + ($this->hasPrivateTopics() ? 1 : 0);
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
		$config = $this->getConfig();
		// Topics wait for approval unless TF Forum publishes them: Kunena reviews the messages of the category.
		$review  = (int) ($config->get('publish_topic', 0) == 0 || $config->get('publish_reply', 1) == 0);
		$access  = (int) $config->get('topics_access') ?: (int) $config->get('topic_access') ?: 1;
		$group   = (int) $config->get('allowed_group') ?: 8;
		$columns = array(
			'icon_id'          => 0,
			'locked'           => 0,
			'accesstype'       => 'joomla.level',
			'access'           => $access,
			'pub_access'       => 1,
			'pub_recurse'      => 1,
			'admin_access'     => 8,
			'admin_recurse'    => 1,
			'published'        => 1,
			'channels'         => null,
			'checked_out'      => 0,
			'checked_out_time' => '0000-00-00 00:00:00',
			'review'           => 0,
			'allow_anonymous'  => 0,
			'post_anonymous'   => 0,
			'hits'             => 0,
			'headerdesc'       => '',
			'class_sfx'        => '',
			'allow_polls'      => 0,
			'topic_ordering'   => 'lastpost',
			'last_topic_id'    => 0,
			'last_post_id'     => 0,
			'last_post_time'   => 0,
			'params'           => '',
		);

		$categories = array(
			self::SECTION  => array(
				'parent_id'   => 0,
				'name'        => Text::_('COM_KUNENAIMPORTER_TFFORUM_SECTION'),
				'ordering'    => 1,
				'description' => '',
			),
			self::CATEGORY => array(
				'parent_id'   => self::SECTION,
				'name'        => Text::_('COM_KUNENAIMPORTER_TFFORUM_TOPICS'),
				'ordering'    => 1,
				'description' => '',
				'review'      => $review,
			),
		);

		if ($this->hasPrivateTopics())
		{
			$categories[self::CATEGORY_PRIVATE] = array(
				'parent_id'   => self::SECTION,
				'name'        => Text::_('COM_KUNENAIMPORTER_TFFORUM_PRIVATE'),
				'ordering'    => 2,
				'description' => Text::_('COM_KUNENAIMPORTER_TFFORUM_PRIVATE_DESC'),
				'review'      => $review,
				'accesstype'  => 'joomla.group',
				'access'      => 0,
				'pub_access'  => $group,
			);
		}

		$result = array();

		foreach ($categories as $id => $category)
		{
			if ($id <= (int) $lastkey)
			{
				continue;
			}

			$row        = (object) array_merge(array('id' => $id), $columns, $category);
			$row->alias = OutputFilter::stringURLSafe($row->name);

			$result[$id] = $row;
		}

		if ($limit > 0)
		{
			$result = \array_slice($result, 0, (int) $limit, true);
		}

		return $result;
	}

	/**
	 * Count total number of topics to be exported
	 */
	public function countTopics()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__tff_topic");
	}

	/**
	 * Export topics
	 *
	 * Returns list of topic objects containing database fields to #__kunena_topics.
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
		$offset  = $this->getReplyOffset();
		$query   = "SELECT
			t.id AS id,
			{$this->categoryColumn()} AS category_id,
			t.title AS subject,
			0 AS icon_id,
			(IFNULL(t.published, 0) = 2) AS locked,
			{$this->holdColumn('IFNULL(t.published, 0)')} AS hold,
			{$this->topicColumn('sticky')} AS ordering,
			1 + IFNULL(s.replies, 0) AS posts,
			{$this->topicColumn('hits')} AS hits,
			0 AS attachments,
			0 AS poll_id,
			0 AS moved_id,
			t.id AS first_post_id,
			{$this->unixTime('t.created')} AS first_post_time,
			IFNULL(t.created_by, 0) AS first_post_userid,
			t.description AS first_post_message,
			IF(IFNULL(t.created_by, 0) > 0, '', {$this->nameColumn('#__tff_topic', 't')}) AS first_post_guest_name,
			IF(l.id IS NULL, t.id, l.id + {$offset}) AS last_post_id,
			IF(l.id IS NULL, {$this->unixTime('t.created')}, {$this->unixTime('l.created')}) AS last_post_time,
			IFNULL(IF(l.id IS NULL, t.created_by, l.created_by), 0) AS last_post_userid,
			IF(l.id IS NULL, t.description, l.description) AS last_post_message,
			'' AS last_post_guest_name,
			'' AS params
		FROM #__tff_topic AS t
		LEFT JOIN (SELECT topic_id, COUNT(*) AS replies, MAX(id) AS last_id
			FROM #__tff_reply WHERE published = 1 GROUP BY topic_id) AS s ON s.topic_id = t.id
		LEFT JOIN #__tff_reply AS l ON l.id = s.last_id
		LEFT JOIN #__users AS u ON u.id = t.created_by
		WHERE t.id > {$lastkey}
		ORDER BY t.id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$this->parseText($row->subject);
			$this->parseText($row->first_post_guest_name);
			$row->first_post_guest_name = (string) $row->first_post_guest_name;
			$this->parseHTML($row->first_post_message);
			$this->parseHTML($row->last_post_message);
		}

		return $result;
	}

	/**
	 * Count total number of messages to be exported: the topics and their replies (a reply without its topic is left out).
	 */
	public function countMessages()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__tff_topic")
			+ $this->getCount("SELECT COUNT(*) FROM #__tff_reply AS r INNER JOIN #__tff_topic AS t ON t.id = r.topic_id");
	}

	/**
	 * Export messages
	 *
	 * Returns list of message objects containing database fields to #__kunena_messages (and #__kunena_messages_text.message).
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id
	 *
	 * @return array
	 */
	public function &exportMessages($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey  = (int) $lastkey;
		$offset   = $this->getReplyOffset();
		$category = $this->categoryColumn();
		$query    = "SELECT * FROM ((SELECT
				t.id AS id,
				0 AS parent,
				t.id AS thread,
				{$category} AS catid,
				{$this->nameColumn('#__tff_topic', 't')} AS name,
				IFNULL(t.created_by, 0) AS userid,
				{$this->emailColumn('#__tff_topic', 't')} AS email,
				t.title AS subject,
				{$this->unixTime('t.created')} AS time,
				'' AS ip,
				0 AS topic_emoticon,
				(IFNULL(t.published, 0) = 2) AS locked,
				{$this->holdColumn('IFNULL(t.published, 0)')} AS hold,
				{$this->topicColumn('sticky')} AS ordering,
				{$this->topicColumn('hits')} AS hits,
				0 AS moved,
				0 AS modified_by,
				0 AS modified_time,
				'' AS modified_reason,
				t.description AS message
			FROM #__tff_topic AS t
			LEFT JOIN #__users AS u ON u.id = t.created_by
			WHERE t.id > {$lastkey})
			UNION ALL
			(SELECT
				r.id + {$offset} AS id,
				t.id AS parent,
				t.id AS thread,
				{$category} AS catid,
				{$this->nameColumn('#__tff_reply', 'r')} AS name,
				IFNULL(r.created_by, 0) AS userid,
				{$this->emailColumn('#__tff_reply', 'r')} AS email,
				t.title AS subject,
				{$this->unixTime('r.created')} AS time,
				'' AS ip,
				0 AS topic_emoticon,
				0 AS locked,
				{$this->holdColumn('IFNULL(r.published, 0)')} AS hold,
				0 AS ordering,
				0 AS hits,
				0 AS moved,
				0 AS modified_by,
				0 AS modified_time,
				'' AS modified_reason,
				r.description AS message
			FROM #__tff_reply AS r
			INNER JOIN #__tff_topic AS t ON t.id = r.topic_id
			LEFT JOIN #__users AS u ON u.id = r.created_by
			WHERE r.id > " . ($lastkey - $offset) . ")) AS m
			ORDER BY m.id ASC";
		$result   = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$this->parseText($row->name);
			$row->name = (string) $row->name;
			$this->parseText($row->subject);
			$this->parseHTML($row->message);
		}

		return $result;
	}

	/**
	 * Count total number of attachments to be exported
	 */
	public function countAttachments()
	{
		if (!$this->hasColumn('#__tff_topic', 'attach') && !$this->hasColumn('#__tff_reply', 'attach'))
		{
			return false;
		}

		$count = 0;

		foreach ($this->getAttachmentRows(0, 0) as $row)
		{
			$count += \count($this->attachmentPaths($row->attach));
		}

		return $count;
	}

	/**
	 * Export attachments in messages
	 *
	 * Returns list of attachment objects containing database fields to #__kunena_attachments.
	 * NOTE: copies all files found in $row->copypath (full path) to Kunena.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit (messages with attachments)
	 * @param int $lastkey Last exported id: the id of the message times 10 plus the number of the file
	 *
	 * @return array
	 */
	public function &exportAttachments($start = 0, $limit = 0, $lastkey = 0)
	{
		$result = array();
		$root   = rtrim(str_replace('\\', '/', (string) ($this->basepath ?: JPATH_ROOT)), '/');

		foreach ($this->getAttachmentRows(intdiv((int) $lastkey, 10), (int) $limit) as $row)
		{
			foreach ($this->attachmentPaths($row->attach) as $i => $path)
			{
				$id       = $row->mesid * 10 + $i;
				$file     = "{$root}/{$path}";
				$basename = basename($path);
				$exists   = is_file($file);

				$result[$id] = (object) array(
					'id'            => $id,
					'mesid'         => (int) $row->mesid,
					'userid'        => (int) $row->userid,
					'protected'     => 0,
					'hash'          => null,
					'size'          => $exists ? (int) filesize($file) : 0,
					'folder'        => 'tfforum',
					'filetype'      => $this->mimeType($basename),
					'filename'      => substr("{$row->mesid}_{$i}_{$basename}", 0, 190),
					'filename_real' => substr($basename, 0, 190),
					'caption'       => '',
					'copypath'      => $file,
				);
			}
		}

		return $result;
	}

	/**
	 * The messages with attachments after a message (mesid, userid, attach).
	 */
	protected function getAttachmentRows(int $lastid, int $limit): array
	{
		$offset = $this->getReplyOffset();
		$parts  = array();

		if ($this->hasColumn('#__tff_topic', 'attach'))
		{
			$parts[] = "SELECT t.id AS mesid, IFNULL(t.created_by, 0) AS userid, t.attach
				FROM #__tff_topic AS t
				WHERE t.attach != '' AND t.id > {$lastid}";
		}

		if ($this->hasColumn('#__tff_reply', 'attach'))
		{
			$parts[] = "SELECT r.id + {$offset} AS mesid, IFNULL(r.created_by, 0) AS userid, r.attach
				FROM #__tff_reply AS r
				INNER JOIN #__tff_topic AS t ON t.id = r.topic_id
				WHERE r.attach != '' AND r.id > " . ($lastid - $offset);
		}

		if (!$parts)
		{
			return array();
		}

		$query = "SELECT * FROM ((" . implode(') UNION ALL (', $parts) . ")) AS a ORDER BY a.mesid ASC";

		return $this->getExportData($query, 0, $limit);
	}

	/**
	 * The files of the column attach: paths relative to the Joomla site, separated by commas (several files in one field).
	 * A path which leaves the site is refused. At most 10 files of a message: the id of an attachment counts on it.
	 *
	 * @return  string[]  By the number of the file.
	 */
	protected function attachmentPaths($attach): array
	{
		$paths = array();

		foreach (explode(',', (string) $attach) as $path)
		{
			$path = trim(str_replace('\\', '/', $path));
			$path = ltrim($path, '/');

			if ($path === '' || str_contains($path, ':') || \in_array('..', explode('/', $path), true) || \count($paths) >= 10)
			{
				continue;
			}

			$paths[\count($paths)] = $path;
		}

		return $paths;
	}

	/**
	 * The MIME type of a file from its extension.
	 */
	protected function mimeType(string $filename): string
	{
		$types = array(
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'gif'  => 'image/gif',
			'webp' => 'image/webp',
			'bmp'  => 'image/bmp',
			'svg'  => 'image/svg+xml',
			'pdf'  => 'application/pdf',
			'zip'  => 'application/zip',
			'txt'  => 'text/plain',
			'csv'  => 'text/csv',
			'doc'  => 'application/msword',
			'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'xls'  => 'application/vnd.ms-excel',
			'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			'mp4'  => 'video/mp4',
			'mp3'  => 'audio/mpeg',
		);

		return $types[strtolower(pathinfo($filename, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
	}
}
