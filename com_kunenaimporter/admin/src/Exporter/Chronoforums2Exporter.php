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
use Joomla\Filesystem\Path;
use Joomla\Registry\Registry;

/**
 * ChronoForums Exporter Class
 *
 * Exports ChronoForums 2 (com_chronoforums2 of ChronoEngine, Joomla 3), whose tables are #__chronoengine_forums2_*. Its
 * users are the users of Joomla: their ids are kept.
 *
 * ChronoForums 1 (com_chronoforums, tables #__forums_*) is not exported: ChronoForums 2 imports it (Importer in its
 * administration), and then this exporter reads it.
 *
 * @todo The permissions of ChronoForums are rules of the Joomla groups: they are not exported (no moderators either).
 * @todo Tags, featured topics, votes and reports of posts, and private messages are not exported.
 */
class Chronoforums2Exporter extends Exporter
{
	/**
	 * Extension name ([a-z0-9_], without the com_ prefix)
	 *
	 * @var string
	 */
	public $extname = 'chronoforums2';

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = 'ChronoForums';

	/**
	 * Minimum required version
	 *
	 * @var string or null
	 */
	protected $versionmin = '2.0.0';

	/**
	 * Maximum accepted version: the releases of ChronoForums 2 (2.0.11 is the last one).
	 *
	 * @var string or null
	 */
	protected $versionmax = '2.999.999';

	/**
	 * A site upgraded from Joomla 3 can have the tables of ChronoForums without the component (it does not run on Joomla 4
	 * and later).
	 *
	 * @var string|null
	 */
	protected ?string $detectTable = '#__chronoengine_forums2_posts';

	/**
	 * The name of ChronoForums in #__chronoengine_extensions (its settings) and in its paths.
	 */
	protected const CF_NAME = 'chronoforums';

	/**
	 * The topics which have a post: ChronoForums can leave a topic without posts, which Kunena cannot show.
	 */
	protected const TOPIC_HAS_POSTS = 'EXISTS (SELECT 1 FROM #__chronoengine_forums2_posts AS e WHERE e.topic_id=t.id)';

	/**
	 * The attachments whose file has a name of ChronoForums: a file name without a folder.
	 */
	protected const ATTACHMENT_HAS_FILE = "a.vfilename!='' AND LOCATE('/', a.vfilename)=0 AND LOCATE(CHAR(92), a.vfilename)=0 AND LEFT(a.vfilename, 1)!='.'";

	/**
	 * The MIME types of the extensions which ChronoForums allows by default, and of the other common ones.
	 */
	protected const MIME_TYPES = array(
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'gif'  => 'image/gif',
		'webp' => 'image/webp',
		'bmp'  => 'image/bmp',
		'svg'  => 'image/svg+xml',
		'zip'  => 'application/zip',
		'rar'  => 'application/x-rar-compressed',
		'7z'   => 'application/x-7z-compressed',
		'gz'   => 'application/gzip',
		'tar'  => 'application/x-tar',
		'pdf'  => 'application/pdf',
		'doc'  => 'application/msword',
		'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'xls'  => 'application/vnd.ms-excel',
		'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		'ppt'  => 'application/vnd.ms-powerpoint',
		'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
		'odt'  => 'application/vnd.oasis.opendocument.text',
		'txt'  => 'text/plain',
		'csv'  => 'text/csv',
		'rtf'  => 'application/rtf',
		'mp3'  => 'audio/mpeg',
		'mp4'  => 'video/mp4',
	);

	/**
	 * The attachments of the posts of the current batch, by post id: the inline BBCode of ChronoForums names them by
	 * their file name or by their position in the post.
	 *
	 * @var array<int, array<int, object>>
	 */
	protected $postAttachments = array();

	/**
	 * The version of ChronoForums: from the manifest cache of Joomla, or from the manifest file.
	 */
	public function getVersion()
	{
		$query = "SELECT manifest_cache FROM #__extensions WHERE type='component' AND element=" . $this->ext_database->quote("com_{$this->extname}");

		try
		{
			$manifest = json_decode((string) $this->ext_database->setQuery($query)->loadResult(), true);
		}
		catch (\RuntimeException $e)
		{
			$manifest = null;
		}

		if (\is_array($manifest) && !empty($manifest['version']))
		{
			return (string) $manifest['version'];
		}

		return parent::getVersion();
	}

	/**
	 * The settings of ChronoForums: a JSON object in #__chronoengine_extensions.
	 *
	 * @return Registry
	 */
	public function &getConfig()
	{
		if (empty($this->config))
		{
			$query = "SELECT settings FROM #__chronoengine_extensions WHERE name=" . $this->ext_database->quote(self::CF_NAME) . " ORDER BY id DESC LIMIT 1";

			try
			{
				$settings = json_decode((string) $this->ext_database->setQuery($query)->loadResult(), true);
			}
			catch (\RuntimeException $e)
			{
				$settings = null;
			}

			$this->config = new Registry(\is_array($settings) ? $settings : array());
		}

		return $this->config;
	}

	/**
	 * A folder of the files of ChronoForums: the setting (an absolute path) when it is inside the site, else the folder of
	 * the component.
	 *
	 * @param string $setting attachments_path or avatars_path
	 * @param string $folder  The folder of the component: attachments or avatars.
	 */
	protected function getFilesPath(string $setting, string $folder): string
	{
		$default = JPATH_ROOT . '/components/com_chronoforums2/' . self::CF_NAME . "/{$folder}";
		$path    = trim((string) $this->getConfig()->get($setting, ''));

		if ($path === '' || str_contains($path, '..'))
		{
			return $default;
		}

		$path = rtrim(str_replace('\\', '/', Path::clean($path)), '/');
		$root = rtrim(str_replace('\\', '/', Path::clean(JPATH_ROOT)), '/');

		// A folder outside the site is not read.
		if (strncasecmp($path, $root . '/', \strlen($root) + 1) !== 0)
		{
			return $default;
		}

		return $path;
	}

	/**
	 * A file name of ChronoForums (no folder in it), or '' for a name which is not one.
	 */
	protected static function safeFilename(?string $name): string
	{
		$name = (string) $name;

		if ($name === '' || $name !== basename(str_replace('\\', '/', $name)) || str_contains($name, '..') || $name[0] === '.')
		{
			return '';
		}

		return $name;
	}

	/**
	 * The SQL of a date of ChronoForums (UTC) as a Unix time, whatever the time zone of the connection; 0 for no date.
	 */
	protected static function unixTime(string $column): string
	{
		return "IF({$column} > '1970-01-01 00:00:00', TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', {$column}), 0)";
	}

	/**
	 * Remove the HTML entities.
	 *
	 * @param string $s String
	 */
	protected function parseText(&$s)
	{
		if ($s === null)
		{
			return;
		}

		$s = html_entity_decode((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	/**
	 * The BBCode of ChronoForums into the BBCode of Kunena.
	 *
	 * The editor of ChronoForums 2 writes [p], [strong], [em], [ins], [blockquote], [pre], [img=id], [file=id] and
	 * [attachment=file]; its posts can hold the BBCode of ChronoForums 1 too ([b], [i], [quote], [list]).
	 *
	 * @param string $s       The text.
	 * @param int    $post_id The post of the text, for its attachments.
	 */
	protected function parseBBCode(&$s, $post_id = 0)
	{
		if ($s === null)
		{
			return;
		}

		$s           = str_replace(array("\r\n", "\r"), "\n", (string) $s);
		$attachments = $this->postAttachments[(int) $post_id] ?? array();

		// The inline attachments: [attachment=<file name>] or, as ChronoForums 1 wrote it, [attachment=<position in the post>].
		$s = preg_replace_callback(
			'#\[attachment=([^\]]*)\](.*?)\[/attachment\]#is',
			static function (array $m) use ($attachments): string
			{
				$key  = trim($m[1]);
				$file = null;

				if (ctype_digit($key))
				{
					$file = array_values($attachments)[(int) $key] ?? null;
				}
				else
				{
					foreach ($attachments as $attachment)
					{
						if ($attachment->vfilename === $key)
						{
							$file = $attachment;
							break;
						}
					}
				}

				if (!$file)
				{
					return $m[2];
				}

				return "[attachment={$file->id}]{$m[2]}[/attachment]";
			},
			$s
		);

		$s = preg_replace(
			array(
				// The attachments which the editor shows: [img=<id>] for an image, [file=<id>] for another file.
				'#\[(img|file)=(\d+)\](.*?)\[/\1\]#is',
				'#\[img=([^\]\s]+)\](.*?)\[/img\]#is',
				'#\[file=([^\]\s]+)\](.*?)\[/file\]#is',
				'#\[youtube\](.*?)\[/youtube\]#is',
				'#\[private\](.*?)\[/private\]#is',
				'#\[icon\](.*?)\[/icon\]#is',
				'#\[(/?)strong\]#i',
				'#\[(/?)em\]#i',
				'#\[(/?)ins\]#i',
				'#\[(/?)pre\]#i',
				'#\[(/?)blockquote\]#i',
				'#\[list(=[^\]]*)?\]#i',
				'#\[/list\]#i',
				'#\[\*\]#',
				'#\[/\*\]#',
				'#\[/?(span|mark)\]#i',
				'#\[(p|div)\]#i',
				'#\[/(p|div)\]#i',
				'#\[br\s*/?\]#i',
				'#\[/(br|hr)\]#i',
			),
			array(
				'[attachment=$2]$3[/attachment]',
				'[img]$1[/img]',
				'[url=$1]$2[/url]',
				'[video type=youtube]$1[/video]',
				'[confidential]$1[/confidential]',
				'',
				'[$1b]',
				'[$1i]',
				'[$1u]',
				'[$1code]',
				'[$1quote]',
				'[ol]',
				'[/ol]',
				'[li]',
				'[/li]',
				'',
				'',
				"\n",
				"\n",
				'',
			),
			$s
		);

		// [size=<percent>] into the sizes 1 to 6 of Kunena.
		$s = preg_replace_callback(
			'#\[size=(\d+)%?\]#i',
			static function (array $m): string
			{
				$percent = (int) $m[1];
				$size    = 1;

				foreach (array(60, 90, 115, 140, 175) as $step)
				{
					if ($percent >= $step)
					{
						$size++;
					}
				}

				return "[size={$size}]";
			},
			$s
		);

		// [quote=Name] into [quote="Name"]: ChronoForums does not say which post is quoted.
		$s = preg_replace_callback(
			'#\[quote=([^\]]*)\]#i',
			static function (array $m): string
			{
				$name = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\"'");
				$name = str_replace(array('"', '[', ']'), '', $name);

				return $name === '' ? '[quote]' : "[quote=\"{$name}\"]";
			},
			$s
		);

		$s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$s = trim(preg_replace("#\n{3,}#", "\n\n", $s));
	}

	/**
	 * Load the attachments of the posts of a batch.
	 *
	 * @param int[] $ids The ids of the posts.
	 */
	protected function loadPostAttachments(array $ids): void
	{
		$this->postAttachments = array();
		$ids                   = array_filter(array_map('intval', $ids));

		if (!$ids)
		{
			return;
		}

		$query = "SELECT id, post_id, vfilename FROM #__chronoengine_forums2_posts_attachments
			WHERE post_id IN (" . implode(',', $ids) . ")
			ORDER BY id";

		foreach ($this->getExportData($query) as $attachment)
		{
			$this->postAttachments[(int) $attachment->post_id][] = $attachment;
		}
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

		$settings = $this->getConfig();
		$get      = static function (string $name) use ($settings)
		{
			$value = $settings->get($name);

			return ($value === null || $value === '') ? null : $value;
		};
		// A switch of ChronoForums which is off is saved as ''.
		$flag     = static function (string $name) use ($settings): ?int
		{
			return $settings->exists($name) ? (int) (bool) $settings->get($name) : null;
		};
		$list     = static function ($value): ?string
		{
			return $value === null ? null : implode(',', array_filter(array_map('trim', explode('-', strtolower((string) $value)))));
		};

		// The dates of ChronoForums are in UTC.
		$config['timedelta'] = 0;
		$config['id']        = 1;

		$config['board_offline']     = $flag('offline');
		$config['offline_message']   = $get('offline_message');
		$config['threads_per_page']  = $get('topics_limit');
		$config['messages_per_page'] = $get('posts_limit');
		$config['enablerss']         = $flag('enable_rss');
		$config['floodprotection']   = $get('flooding_limit');
		// ChronoForums shows the name of the user instead of the username.
		$config['username']   = $flag('display_user_name') === null ? null : 1 - $flag('display_user_name');
		$config['filetypes']  = $list($get('allowed_extensions'));
		$config['imagetypes'] = $list($get('inline_extensions'));
		$config['filesize']   = $get('attachment_max_size');
		$config['imagesize']  = $get('attachment_max_size');
		$config['avatarsize'] = $get('avatars_max_size');

		if ($config['offline_message'] !== null)
		{
			$this->parseText($config['offline_message']);
		}

		$result = array('1' => $config);

		return $result;
	}

	/**
	 * Count total number of categories to be exported
	 */
	public function countCategories()
	{
		$query = "SELECT COUNT(*) FROM #__chronoengine_forums2_forums";

		return $this->getCount($query);
	}

	/**
	 * Export sections and categories
	 *
	 * The categories of ChronoForums (type category) are the sections of Kunena, its forums are categories.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id.
	 *
	 * @return array
	 */
	public function &exportCategories($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey  = (int) $lastkey;
		$lasttime = self::unixTime('p.created');
		$query    = "SELECT
			f.id AS id,
			f.parent_id AS parent_id,
			f.title AS name,
			f.alias AS alias,
			0 AS icon_id,
			0 AS locked,
			'joomla.level' AS accesstype,
			1 AS access,
			0 AS pub_access,
			1 AS pub_recurse,
			0 AS admin_access,
			1 AS admin_recurse,
			f.ordering AS ordering,
			IF(f.published=1, 1, 0) AS published,
			0 AS review,
			0 AS allow_anonymous,
			0 AS post_anonymous,
			0 AS hits,
			f.description AS description,
			'' AS headerdesc,
			'' AS class_sfx,
			0 AS allow_polls,
			f.topic_count AS numTopics,
			f.post_count AS numPosts,
			IF(p.id IS NULL, 0, f.last_post) AS last_post_id,
			IFNULL({$lasttime}, 0) AS last_post_time,
			'' AS params
		FROM #__chronoengine_forums2_forums AS f
		LEFT JOIN #__chronoengine_forums2_posts AS p ON p.id=f.last_post
		WHERE f.id>{$lastkey}
		ORDER BY f.id ASC";
		$result   = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$this->parseText($row->name);
			$this->parseText($row->alias);

			// The description is the text of a textarea of the administration: HTML or text.
			if (preg_match('#<[a-z][^>]*>#i', (string) $row->description))
			{
				$this->parseHTML($row->description);
			}

			$this->parseText($row->description);
		}

		return $result;
	}

	/**
	 * Count total number of topics to be exported
	 */
	public function countTopics()
	{
		$query = "SELECT COUNT(*) FROM #__chronoengine_forums2_topics AS t WHERE " . self::TOPIC_HAS_POSTS;

		return $this->getCount($query);
	}

	/**
	 * Export topics
	 *
	 * Returns list of topic objects containing database fields to #__kunena_topics.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id.
	 *
	 * @return array
	 */
	public function &exportTopics($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey   = (int) $lastkey;
		$firsttime = self::unixTime('fp.created');
		$lasttime  = self::unixTime('lp.created');
		$query     = "SELECT
			t.id AS id,
			t.forum_id AS category_id,
			t.title AS subject,
			0 AS icon_id,
			IF(t.locked>0, 1, 0) AS locked,
			IF(t.published=1, 0, 1) AS hold,
			0 AS ordering,
			(SELECT COUNT(*) FROM #__chronoengine_forums2_posts AS c WHERE c.topic_id=t.id) AS posts,
			t.hits AS hits,
			(SELECT COUNT(*) FROM #__chronoengine_forums2_posts_attachments AS a
				INNER JOIN #__chronoengine_forums2_posts AS ap ON ap.id=a.post_id
				WHERE ap.topic_id=t.id) AS attachments,
			0 AS poll_id,
			0 AS moved_id,
			IFNULL(fp.id, 0) AS first_post_id,
			IFNULL({$firsttime}, 0) AS first_post_time,
			IFNULL(fp.user_id, t.user_id) AS first_post_userid,
			'' AS first_post_message,
			'' AS first_post_guest_name,
			IFNULL(lp.id, 0) AS last_post_id,
			IFNULL({$lasttime}, 0) AS last_post_time,
			IFNULL(lp.user_id, 0) AS last_post_userid,
			'' AS last_post_message,
			'' AS last_post_guest_name,
			IFNULL((SELECT MIN(an.post_id) FROM #__chronoengine_forums2_posts_answers AS an
				INNER JOIN #__chronoengine_forums2_posts AS anp ON anp.id=an.post_id
				WHERE anp.topic_id=t.id), 0) AS answer_id,
			'' AS params
		FROM #__chronoengine_forums2_topics AS t
		LEFT JOIN #__chronoengine_forums2_posts AS fp ON fp.id=(SELECT MIN(f.id) FROM #__chronoengine_forums2_posts AS f WHERE f.topic_id=t.id)
		LEFT JOIN #__chronoengine_forums2_posts AS lp ON lp.id=(SELECT MAX(l.id) FROM #__chronoengine_forums2_posts AS l WHERE l.topic_id=t.id)
		WHERE t.id>{$lastkey} AND " . self::TOPIC_HAS_POSTS . "
		ORDER BY t.id ASC";
		$result    = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$this->parseText($row->subject);
		}

		return $result;
	}

	/**
	 * Count total number of messages to be exported
	 */
	public function countMessages()
	{
		$query = "SELECT COUNT(*) FROM #__chronoengine_forums2_posts AS p
			INNER JOIN #__chronoengine_forums2_topics AS t ON t.id=p.topic_id";

		return $this->getCount($query);
	}

	/**
	 * Export messages
	 *
	 * Returns list of message objects containing database fields
	 * to #__kunena_messages (and #__kunena_messages_text.message).
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id.
	 *
	 * @return array
	 */
	public function &exportMessages($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey  = (int) $lastkey;
		$time     = self::unixTime('p.created');
		$modified = self::unixTime('p.modified');
		$query    = "SELECT
			p.id AS id,
			0 AS parent,
			p.topic_id AS thread,
			t.forum_id AS catid,
			IFNULL(u.username, '') AS name,
			p.user_id AS userid,
			IFNULL(u.email, '') AS email,
			t.title AS subject,
			{$time} AS time,
			p.remote_address AS ip,
			0 AS topic_emoticon,
			0 AS locked,
			IF(p.published=1, 0, 1) AS hold,
			0 AS ordering,
			0 AS hits,
			0 AS moved,
			IF({$modified}>0, p.user_id, 0) AS modified_by,
			{$modified} AS modified_time,
			'' AS modified_reason,
			p.text AS message,
			(SELECT MIN(f.id) FROM #__chronoengine_forums2_posts AS f WHERE f.topic_id=p.topic_id) AS first_id,
			t.published AS topic_published,
			t.hits AS topic_hits
		FROM #__chronoengine_forums2_posts AS p
		INNER JOIN #__chronoengine_forums2_topics AS t ON t.id=p.topic_id
		LEFT JOIN #__users AS u ON u.id=p.user_id
		WHERE p.id>{$lastkey}
		ORDER BY p.id ASC";
		$result   = $this->getExportData($query, 0, $limit, 'id');

		$this->loadPostAttachments(array_keys($result));

		foreach ($result as &$row)
		{
			// The first post of a topic holds the topic: its hits, and its approval (an unpublished topic is unapproved).
			if ((int) $row->id === (int) $row->first_id)
			{
				$row->hits = (int) $row->topic_hits;

				if ((int) $row->topic_published !== 1)
				{
					$row->hold = 1;
				}
			}
			else
			{
				$row->parent = (int) $row->first_id;
			}

			unset($row->first_id, $row->topic_published, $row->topic_hits);

			$this->parseText($row->name);
			$this->parseText($row->subject);
			$this->parseBBCode($row->message, $row->id);
		}

		$this->postAttachments = array();

		return $result;
	}

	/**
	 * Count total number of attachments to be exported
	 */
	public function countAttachments()
	{
		$query = "SELECT COUNT(*) FROM #__chronoengine_forums2_posts_attachments AS a
			INNER JOIN #__chronoengine_forums2_posts AS p ON p.id=a.post_id
			WHERE " . self::ATTACHMENT_HAS_FILE;

		return $this->getCount($query);
	}

	/**
	 * Export attachments in messages
	 *
	 * Returns list of attachment objects containing database fields to #__kunena_attachments.
	 * NOTE: copies all files found in $row->copypath (full path) to Kunena. An attachment which was uploaded but never
	 * posted (post_id 0) is not exported.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id.
	 *
	 * @return array
	 */
	public function &exportAttachments($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$query   = "SELECT
			a.id AS id,
			a.post_id AS mesid,
			IF(a.user_id>0, a.user_id, p.user_id) AS userid,
			NULL AS hash,
			a.size AS size,
			'chronoforums' AS folder,
			'' AS filetype,
			a.vfilename AS filename,
			a.filename AS filename_real,
			a.comment AS caption
		FROM #__chronoengine_forums2_posts_attachments AS a
		INNER JOIN #__chronoengine_forums2_posts AS p ON p.id=a.post_id
		WHERE a.id>{$lastkey} AND " . self::ATTACHMENT_HAS_FILE . "
		ORDER BY a.id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');
		$path    = $this->getFilesPath('attachments_path', 'attachments');

		foreach ($result as &$row)
		{
			$this->parseText($row->filename_real);
			$this->parseText($row->caption);
			$row->caption       = (string) $row->caption;
			$row->filename      = self::safeFilename($row->filename);
			$row->filename_real = self::safeFilename(str_replace(array('/', '\\'), '_', (string) $row->filename_real)) ?: $row->filename;
			$extension          = strtolower(pathinfo($row->filename_real ?: $row->filename, PATHINFO_EXTENSION));
			$row->filetype      = self::MIME_TYPES[$extension] ?? 'application/octet-stream';

			if ($row->filename !== '')
			{
				$row->copypath = "{$path}/{$row->filename}";
			}
		}

		return $result;
	}

	/**
	 * Count total number of user profiles to be exported
	 */
	public function countUserProfile()
	{
		$query = "SELECT COUNT(*) FROM #__chronoengine_forums2_users_profiles";

		return $this->getCount($query);
	}

	/**
	 * Export user profiles
	 *
	 * Returns list of user profile objects containing database fields to #__kunena_users.
	 * NOTE: copies all files found in $row->copypath (full path) to Kunena.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id.
	 *
	 * @return array
	 */
	public function &exportUserProfile($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$query   = "SELECT
			user_id AS userid,
			'flat' AS view,
			signature AS signature,
			0 AS moderator,
			NULL AS banned,
			0 AS ordering,
			post_count AS posts,
			avatar AS avatar,
			0 AS karma,
			0 AS karma_time,
			0 AS uhits,
			about AS personalText,
			0 AS gender,
			IF(dob > '1000-01-01', dob, NULL) AS birthdate,
			location AS location,
			website AS websitename,
			website AS websiteurl,
			0 AS `rank`,
			1 AS hideEmail,
			1 AS showOnline
		FROM #__chronoengine_forums2_users_profiles
		WHERE user_id>{$lastkey}
		ORDER BY user_id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'userid');
		$path    = $this->getFilesPath('avatars_path', 'avatars');

		foreach ($result as &$row)
		{
			// ChronoForums names the uploaded avatar <user id>.<jpg|png|gif>.
			$avatar      = self::safeFilename($row->avatar);
			$row->avatar = '';

			if ($avatar !== '' && preg_match('#^\d+\.(jpe?g|png|gif)$#i', $avatar, $m))
			{
				$row->avatar   = 'users/avatar' . (int) $row->userid . '.' . strtolower($m[1]);
				$row->copypath = "{$path}/{$avatar}";
			}

			$this->parseBBCode($row->signature);
			$this->parseBBCode($row->personalText);
			$this->parseText($row->location);
			$this->parseText($row->websitename);
			$this->parseText($row->websiteurl);

			$row->websitename = (string) $row->websitename;
			$row->websiteurl  = (string) $row->websiteurl;

			// The name of the site is its address without the scheme (Kunena adds the scheme to an address without one).
			if (preg_match('#^https?://(.*)$#i', $row->websiteurl, $m))
			{
				$row->websitename = rtrim($m[1], '/');
			}
		}

		return $result;
	}

	/**
	 * Count total number of sessions to be exported
	 */
	public function countSessions()
	{
		$query = "SELECT COUNT(*) FROM #__chronoengine_forums2_users_profiles WHERE last_activity > '1970-01-01 00:00:00'";

		return $this->getCount($query);
	}

	/**
	 * Export user session information
	 *
	 * Returns list of session objects containing database fields to #__kunena_sessions.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportSessions($start = 0, $limit = 0)
	{
		$lasttime  = self::unixTime('last_visit');
		$currvisit = self::unixTime('last_activity');
		$query     = "SELECT
			user_id AS userid,
			NULL AS allowed,
			IF({$lasttime}>0, {$lasttime}, {$currvisit}) AS lasttime,
			'' AS readtopics,
			{$currvisit} AS currvisit
		FROM #__chronoengine_forums2_users_profiles
		WHERE last_activity > '1970-01-01 00:00:00'
		ORDER BY user_id";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of read marks of topics to be exported
	 */
	public function countUserTopics_Allreadtime()
	{
		$query = "SELECT COUNT(*) FROM #__chronoengine_forums2_topics_track AS r
			INNER JOIN #__chronoengine_forums2_topics AS t ON t.id=r.topic_id";

		return $this->getCount($query);
	}

	/**
	 * Export the read marks of the topics: the last post which was there at the last visit of the user.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserTopics_Allreadtime($start = 0, $limit = 0)
	{
		$time  = self::unixTime('r.last_visit');
		$query = "SELECT
			r.user_id AS user_id,
			r.topic_id AS topic_id,
			t.forum_id AS category_id,
			IFNULL((SELECT MAX(p.id) FROM #__chronoengine_forums2_posts AS p WHERE p.topic_id=r.topic_id AND p.created<=r.last_visit), 0) AS message_id,
			{$time} AS time
		FROM #__chronoengine_forums2_topics_track AS r
		INNER JOIN #__chronoengine_forums2_topics AS t ON t.id=r.topic_id
		ORDER BY r.topic_id, r.user_id";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of topic subscriptions to be exported
	 */
	public function countUserTopics_Subscribed()
	{
		$query = "SELECT COUNT(*) FROM #__chronoengine_forums2_topics_subscribers";

		return $this->getCount($query);
	}

	/**
	 * Export the subscriptions of the topics
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserTopics_Subscribed($start = 0, $limit = 0)
	{
		$query = "SELECT
			user_id AS user_id,
			topic_id AS topic_id,
			1 AS subscribed
		FROM #__chronoengine_forums2_topics_subscribers
		ORDER BY topic_id, user_id";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of favorite topics to be exported
	 */
	public function countFavorites()
	{
		$query = "SELECT COUNT(*) FROM #__chronoengine_forums2_topics_favorites";

		return $this->getCount($query);
	}

	/**
	 * Export the favorite topics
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
		FROM #__chronoengine_forums2_topics_favorites
		ORDER BY topic_id, user_id";

		return $this->getExportData($query, $start, $limit);
	}
}
