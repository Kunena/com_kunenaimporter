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

/**
 * FireBoard / Kunena 1.x Exporter Class
 *
 * Exports FireBoard 1.0.x (com_fireboard, Joomla 1.0) and Kunena 1.0.x to 1.5.x (com_kunena, Joomla 1.0 and 1.5): both keep
 * their data in the tables #__fb_*. Kunena 1.6 moved them to #__kunena_*, and Kunena 8 upgrades only from Kunena 6.4, so for
 * these forums the importer is the only way. The component itself is usually gone (Joomla 4 and later cannot run it): the
 * tables of a site upgraded from Joomla 1.5 are enough. Its users are the users of Joomla: their ids are kept.
 *
 * What Kunena 1.x itself did to its data is done here too:
 * - the text was saved with addslashes() and shown with stripslashes() (Kunena 1.6 removed the slashes when it migrated);
 * - FireBoard before Kunena 1.0.5 saved HTML entities and <br /> (the upgrade to 1.0.5 replaced them);
 * - the times are the "internal time" of Kunena 1.x, UTC plus the offset of the board (board_ofset, Kunena 1.6 removed it);
 * - a moved topic left a "ghost" message (moved=1) whose text is catid=<category>&id=<message>: it is a topic of Kunena
 *   which points to the topic where the message went;
 * - a category moderator only moderates a category which is moderated, and a moderator without categories moderates all.
 *
 * @todo The smileys are not exported: their images were in the template of the component, and Kunena 8 has its own set
 *       with the same codes.
 * @todo The read marks (readtopics of the sessions) are not turned into the read topics of Kunena 8.
 */
class FireboardExporter extends Exporter
{
	/**
	 * Extension name ([a-z0-9_], without the com_ prefix)
	 *
	 * @var string
	 */
	public $extname = 'fireboard';

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = 'FireBoard / Kunena 1.x';

	/**
	 * Minimum required version: FireBoard 1.0.0.
	 *
	 * @var string or null
	 */
	protected $versionmin = '1.0.0';

	/**
	 * Maximum accepted version: Kunena 1.5.x (Kunena 1.6 moved its tables to #__kunena_*).
	 *
	 * @var string or null
	 */
	protected $versionmax = '1.5.999';

	/**
	 * The tables of FireBoard and Kunena 1.x stay on a site upgraded from Joomla 1.5, without the component.
	 *
	 * @var string|null
	 */
	protected ?string $detectTable = '#__fb_messages';

	/**
	 * The versions of FireBoard before 1.0.5, which had no #__fb_version: found by a column which the version added, as the
	 * installer of Kunena 1.6 found them.
	 */
	protected const FIREBOARD_VERSIONS = array(
		array('1.0.4', '#__fb_sessions', 'currvisit'),
		array('1.0.3', '#__fb_categories', 'headerdesc'),
		array('1.0.2', '#__fb_users', 'rank'),
		array('1.0.1', '#__fb_users', 'uhits'),
		array('1.0.0', '#__fb_messages', 'id'),
	);

	/**
	 * The groups of Joomla 1.5 (gid) and the groups of Joomla 1.6 and later which a migration of Joomla gave them, as Kunena
	 * 2.0 mapped them. A group of Joomla 1.5 which is not here (a group of an ACL extension) becomes Super Users.
	 */
	protected const GROUPS = array(
		17 => 1,
		28 => 1,
		29 => 1,
		18 => 2,
		19 => 3,
		20 => 4,
		21 => 5,
		30 => 6,
		23 => 6,
		24 => 7,
		25 => 8,
	);

	/**
	 * The settings of Kunena 1.x which Kunena 8 has with the same meaning, by the name of Kunena 1.x: the name of Kunena 8
	 * (the import matches it without the underscores and the case) or null for the same name.
	 */
	protected const CONFIG = array(
		'board_title'              => null,
		'email'                    => null,
		'board_offline'            => null,
		'offline_message'          => null,
		'enablerss'                => null,
		'threads_per_page'         => null,
		'messages_per_page'        => null,
		'messages_per_page_search' => null,
		'showhistory'              => null,
		'historylimit'             => null,
		'shownew'                  => null,
		'showannouncement'         => null,
		'avataroncat'              => null,
		'showchildcaticon'         => null,
		'enableforumjump'          => null,
		'reportmsg'                => null,
		'username'                 => null,
		'askemail'                 => null,
		'showemail'                => null,
		'showuserstats'            => null,
		'showkarma'                => null,
		'useredit'                 => null,
		'useredittime'             => null,
		'useredittimegrace'        => null,
		'editmarkup'               => null,
		'allowsubscriptions'       => null,
		'subscriptionschecked'     => null,
		'allowfavorites'           => null,
		'maxsig'                   => null,
		'regonly'                  => null,
		'pubwrite'                 => null,
		'floodprotection'          => null,
		'mailmod'                  => 'mailModerators',
		'mailadmin'                => 'mailAdministrators',
		'mailfull'                 => null,
		'allowavatarupload'        => null,
		'allowavatargallery'       => null,
		'avatarquality'            => null,
		'avatarsize'               => null,
		'imageheight'              => null,
		'imagewidth'               => null,
		'imagesize'                => null,
		'filetypes'                => null,
		'filesize'                 => null,
		'showranking'              => null,
		'rankimages'               => null,
		'userlist_rows'            => null,
		'userlist_online'          => null,
		'userlist_avatar'          => null,
		'userlist_posts'           => null,
		'userlist_karma'           => null,
		'userlist_email'           => null,
		'userlist_joindate'        => null,
		'userlist_lastvisitdate'   => null,
		'userlist_userhits'        => null,
		'showstats'                => null,
		'showwhoisonline'          => null,
		'showgenstats'             => null,
		'showpopuserstats'         => null,
		'popusercount'             => null,
		'showpopsubjectstats'      => null,
		'popsubjectcount'          => null,
		'default_sort'             => null,
		'hide_ip'                  => null,
		'showimgforguest'          => null,
		'showfileforguest'         => null,
		'sef'                      => null,
	);

	/**
	 * The folders of the uploads of FireBoard and Kunena 1.x, from the root of the site: Kunena 1.0.2 and later
	 * (images/fbfiles), FireBoard 1.0.0 and 1.0.1, Kunena after the rename of com_fireboard in 1.0.8, and the folder where
	 * Kunena 1.6 moved the attachments.
	 */
	protected const UPLOAD_FOLDERS = array(
		'images/fbfiles',
		'components/com_fireboard/uploaded',
		'components/com_kunena/uploaded',
		'media/kunena/attachments/legacy',
	);

	/**
	 * The folders of the avatars of FireBoard and Kunena 1.x.
	 */
	protected const AVATAR_FOLDERS = array(
		'images/fbfiles/avatars',
		'components/com_fireboard/avatars',
	);

	/**
	 * The folders of the rank images: the templates of the component (gone with it on most sites).
	 */
	protected const RANK_FOLDERS = array(
		'components/com_kunena/template/default_ex/images/english/ranks',
		'components/com_kunena/template/default/images/english/ranks',
		'components/com_fireboard/template/default_ex/images/english/ranks',
		'components/com_fireboard/template/default/images/english/ranks',
	);

	/**
	 * The rank images of Kunena 1.x which Kunena 8 has as SVG.
	 */
	protected const STOCK_RANKS = array('rank1', 'rank2', 'rank3', 'rank4', 'rank5', 'rank6', 'rankadmin', 'rankmod', 'rankspammer');

	/**
	 * The MIME types of the extensions of the attachments.
	 */
	protected const MIME_TYPES = array(
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'gif'  => 'image/gif',
		'bmp'  => 'image/bmp',
		'zip'  => 'application/zip',
		'rar'  => 'application/x-rar-compressed',
		'gz'   => 'application/gzip',
		'tgz'  => 'application/gzip',
		'tar'  => 'application/x-tar',
		'pdf'  => 'application/pdf',
		'doc'  => 'application/msword',
		'xls'  => 'application/vnd.ms-excel',
		'ppt'  => 'application/vnd.ms-powerpoint',
		'txt'  => 'text/plain',
		'rtf'  => 'application/rtf',
		'mp3'  => 'audio/mpeg',
	);

	/**
	 * The attachments of Kunena 1.x have no id: they are numbered in the order of their message and file. An attachment
	 * whose file is not in a folder images or files of the uploads is not one of Kunena 1.x.
	 */
	protected const ATTACHMENTS = "SELECT ROW_NUMBER() OVER (ORDER BY a.mesid, a.filelocation) AS id, a.mesid, a.filelocation, m.userid
		FROM #__fb_attachments AS a
		INNER JOIN #__fb_messages AS m ON m.id=a.mesid
		WHERE " . self::ATTACHMENT_FILE;

	/**
	 * An attachment whose file is in a folder images or files of the uploads of Kunena 1.x.
	 */
	protected const ATTACHMENT_FILE = "REPLACE(a.filelocation, CHAR(92), '/') REGEXP '/(images|files)/[^/]+$'";

	/**
	 * The first messages of the topics (r), with the topic of a ghost message (tr): a ghost whose topic is gone is left out.
	 */
	protected const TOPICS_FROM = "#__fb_messages AS r
		LEFT JOIN #__fb_messages_text AS gt ON gt.mesid=r.id AND r.moved=1
		LEFT JOIN #__fb_messages AS tm ON r.moved=1 AND tm.id=CAST(SUBSTRING_INDEX(gt.message, 'id=', -1) AS UNSIGNED) AND tm.moved=0
		LEFT JOIN #__fb_messages AS tr ON tr.id=IF(tm.parent=0, tm.id, tm.thread) AND tr.parent=0 AND tr.moved=0
		WHERE r.parent=0 AND (r.moved=0 OR tr.id IS NOT NULL)";

	/**
	 * The messages (m) of a topic (r): a message whose first message is gone, and a ghost message, are left out.
	 */
	protected const MESSAGES_FROM = "#__fb_messages AS m
		INNER JOIN #__fb_messages AS r ON r.id=IF(m.parent=0, m.id, m.thread) AND r.parent=0 AND r.moved=0
		WHERE m.moved=0";

	/**
	 * The columns of the tables of the forum which were read, by table.
	 *
	 * @var array<string, array<string, string>>
	 */
	protected $columns = array();

	/**
	 * The offset of the times of the forum from UTC in seconds (board_ofset), or null before it is read.
	 *
	 * @var int|null
	 */
	protected $timeshift = null;

	/**
	 * The messages of the topics of the current batch, for the quotes: by topic, (id, name, start of the text).
	 *
	 * @var array<int, array<int, object>>
	 */
	protected $topicPosts = array();

	/**
	 * The attachments of the messages of the current batch, by message: (id, folder, file name).
	 *
	 * @var array<int, array<int, object>>
	 */
	protected $postAttachments = array();

	/**
	 * Whether a table of the forum is there.
	 */
	protected function hasTable(string $table): bool
	{
		return $this->getColumns($table) !== array();
	}

	/**
	 * Whether a column is in a table of the forum: FireBoard 1.0.0 to 1.0.4 added many.
	 */
	protected function hasColumn(string $table, string $column): bool
	{
		return isset($this->getColumns($table)[$column]);
	}

	/**
	 * @return array<string, string>
	 */
	protected function getColumns(string $table): array
	{
		if (!isset($this->columns[$table]))
		{
			try
			{
				$tables = $this->ext_database->getTableList();
				$name   = $this->ext_database->replacePrefix($table);

				$this->columns[$table] = \in_array($name, $tables, true) ? $this->ext_database->getTableColumns($table) : array();
			}
			catch (\RuntimeException $e)
			{
				$this->columns[$table] = array();
			}
		}

		return $this->columns[$table];
	}

	/**
	 * A column of a table in the SELECT, or a value when the version of the forum does not have it.
	 */
	protected function column(string $table, string $alias, string $column, string $default = 'NULL'): string
	{
		return $this->hasColumn($table, $column) ? "{$alias}.`{$column}`" : $default;
	}

	/**
	 * The version: the newest row of #__fb_version (Kunena 1.0.5 and later, FireBoard 1.0.5 RC), else the version of
	 * FireBoard which has the columns found. A site whose forum went on to Kunena 1.6 (which copied the tables to
	 * #__kunena_* and left these) gives that version, which is refused.
	 */
	public function getVersion()
	{
		$migrated = $this->getMigratedVersion();

		if ($migrated)
		{
			return $migrated;
		}

		if ($this->hasTable('#__fb_version'))
		{
			try
			{
				$version = (string) $this->ext_database->setQuery("SELECT version FROM #__fb_version ORDER BY id DESC", 0, 1)->loadResult();
			}
			catch (\RuntimeException $e)
			{
				$version = '';
			}

			// The installer of Kunena 1.0.5 wrote 0.0.1 for a FireBoard without the table: then the columns tell.
			if ($version !== '' && version_compare(strtolower($version), '0.1.0', '>='))
			{
				return strtolower($version);
			}
		}

		foreach (self::FIREBOARD_VERSIONS as [$version, $table, $column])
		{
			if ($this->hasColumn($table, $column))
			{
				return $version;
			}
		}

		return false;
	}

	/**
	 * The version of Kunena 1.6 to 5 in #__kunena_version, when the forum was upgraded beyond Kunena 1.5: its #__fb_* tables
	 * are an old copy then.
	 */
	protected function getMigratedVersion(): ?string
	{
		if (!$this->hasTable('#__kunena_version'))
		{
			return null;
		}

		try
		{
			$query   = "SELECT version FROM #__kunena_version WHERE version REGEXP '^(1\\\\.([6-9]|[1-9][0-9])|[2-5]\\\\.)' ORDER BY id";
			$version = $this->ext_database->setQuery($query, 0, 1)->loadResult();
		}
		catch (\RuntimeException $e)
		{
			return null;
		}

		return $version ? strtolower((string) $version) : null;
	}

	/**
	 * The settings of Kunena 1.x: the one row of #__fb_config (FireBoard kept them in a PHP file, gone with it).
	 *
	 * @return array<string, mixed>
	 */
	public function &getConfig()
	{
		if ($this->config === null)
		{
			$this->config = array();

			if ($this->hasTable('#__fb_config'))
			{
				try
				{
					$this->config = (array) $this->ext_database->setQuery("SELECT * FROM #__fb_config", 0, 1)->loadAssoc();
				}
				catch (\RuntimeException $e)
				{
					$this->config = array();
				}
			}
		}

		return $this->config;
	}

	/**
	 * The offset of the board in seconds: Kunena 1.x saved its times as UTC plus this offset.
	 */
	protected function getTimeshift(): int
	{
		if ($this->timeshift === null)
		{
			$config          = $this->getConfig();
			$this->timeshift = (int) round((float) ($config['board_ofset'] ?? 0) * 3600);
		}

		return $this->timeshift;
	}

	/**
	 * The SQL of a time of Kunena 1.x as a Unix time (UTC); 0 stays 0.
	 */
	protected function unixTime(string $column): string
	{
		$shift = $this->getTimeshift();

		return $shift ? "IF({$column}>0, {$column}-({$shift}), 0)" : "IFNULL({$column}, 0)";
	}

	/**
	 * Undo the addslashes() of Kunena 1.x (\\ \' \"), keeping a backslash which was not escaped.
	 */
	protected static function unslash(string $s): string
	{
		return strtr($s, array('\\\\' => '\\', "\\'" => "'", '\\"' => '"'));
	}

	/**
	 * The text as UTF-8: a text which is not UTF-8 was Windows-1252 (Joomla 1.0 in ISO-8859-1), and a text which a Joomla 1.0
	 * site in UTF-8 saved through a latin1 connection is UTF-8 encoded twice. Only a conversion which loses nothing is done.
	 */
	public static function fixEncoding(string $s): string
	{
		if ($s === '' || !preg_match('/[\x80-\xFF]/', $s))
		{
			return $s;
		}

		if (!mb_check_encoding($s, 'UTF-8'))
		{
			return mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
		}

		if (preg_match('/[\xC2\xC3\xC5\xC6\xCB\xE2][\x80-\xBF]/', $s))
		{
			$single = mb_convert_encoding($s, 'Windows-1252', 'UTF-8');

			if ($single !== $s && preg_match('/[\x80-\xFF]/', $single) && mb_check_encoding($single, 'UTF-8')
				&& mb_convert_encoding($single, 'UTF-8', 'Windows-1252') === $s)
			{
				return $single;
			}
		}

		return $s;
	}

	/**
	 * A text of Kunena 1.x (a name, a subject, a setting): slashes, encoding and HTML entities removed.
	 *
	 * @param string $s String
	 */
	protected function parseText(&$s)
	{
		if ($s === null)
		{
			return;
		}

		$s = html_entity_decode(self::fixEncoding(self::unslash((string) $s)), ENT_QUOTES | ENT_HTML401, 'UTF-8');
	}

	/**
	 * A text with BBCode of Kunena 1.x before its BBCode is converted: slashes and encoding removed, and the HTML which
	 * FireBoard saved (entities, <br />) replaced as the upgrade to Kunena 1.0.5 did.
	 */
	public static function cleanBBCode(?string $s): string
	{
		$s = self::fixEncoding(self::unslash((string) $s));
		$s = str_replace(array("\r\n", "\r"), "\n", $s);
		$s = str_ireplace(array('&amp;#039;', '&amp;quot;', '&amp;nbsp;', '&amp;lt;', '&amp;gt;', '&amp;amp;'), array("'", '"', ' ', '&lt;', '&gt;', '&amp;'), $s);
		$s = preg_replace('#(?:&lt;|<)br\s*/?(?:&gt;|>)#i', "\n", $s);

		return str_replace("\xC2\xA0", ' ', html_entity_decode($s, ENT_QUOTES | ENT_HTML401, 'UTF-8'));
	}

	/**
	 * The BBCode of Kunena 1.x into the BBCode of Kunena 8. Kunena 8 kept almost all of it: [code:1] of FireBoard,
	 * [strike], [noparse] and the uploads of Kunena 1.x, which were links to their file, are converted.
	 *
	 * @param string $s       The text, cleaned by cleanBBCode().
	 * @param int    $mesid   The message, for its attachments.
	 */
	protected function parseBBCode(&$s, $mesid = 0)
	{
		if ($s === null)
		{
			return;
		}

		$s = preg_replace(
			array(
				'#\[(/?)code:1\]#i',
				'#\[(/?)strike\]#i',
				'#\[/?noparse\]#i',
			),
			array(
				'[$1code]',
				'[$1s]',
				'',
			),
			(string) $s
		);

		$attachments = $this->postAttachments[(int) $mesid] ?? array();

		if ($attachments)
		{
			// [img]<site>/images/fbfiles/images/<file>[/img] and [file name=<file> size=<size>]<site>/images/fbfiles/files/<file>[/file]
			$folders = implode('|', array_map(static fn ($folder) => preg_quote($folder, '#'), self::UPLOAD_FOLDERS));
			$s       = preg_replace_callback(
				'#\[(img|file)(?:\s[^\]]*)?\]\s*[^\[\]]*?/(?:' . $folders . ')/(images|files)/([^/\[\]]+?)\s*\[/\1\]#i',
				static function (array $m) use ($attachments): string
				{
					$name = rawurldecode($m[3]);

					foreach ($attachments as $attachment)
					{
						if (strcasecmp($attachment->filename, $name) === 0 && $attachment->sub === strtolower($m[2]))
						{
							return "[attachment={$attachment->id}]{$attachment->filename}[/attachment]";
						}
					}

					return $m[0];
				},
				$s
			);
		}

		$s = trim(preg_replace("#\n{3,}#", "\n\n", $s));
	}

	/**
	 * The quotes of Kunena 1.x, "[b]<name> wrote:[/b]" followed by [quote], into [quote="<name> post=<message>"]: the name is
	 * one of a poster of the topic, the quoted message is the one of that poster before which starts with the quoted text.
	 *
	 * @param string $s     The text, cleaned by cleanBBCode().
	 * @param int    $topic The topic of the message.
	 * @param int    $mesid The message.
	 */
	protected function convertQuotes(string $s, int $topic, int $mesid): string
	{
		$posts = array_filter($this->topicPosts[$topic] ?? array(), static fn ($post) => $post->id < $mesid);

		if (!$posts || stripos($s, '[quote]') === false)
		{
			return $s;
		}

		$names = array_unique(array_map(static fn ($post) => $post->name, $posts));
		usort($names, static fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

		return preg_replace_callback(
			'#\[b\]([^\[\]\n]{1,150}?):\s*\[/b\]\s*\[quote\](?=(.{0,200}))#isu',
			static function (array $m) use ($names, $posts): string
			{
				$label = trim($m[1]);
				$name  = null;

				foreach ($names as $candidate)
				{
					if ($candidate !== '' && str_starts_with($label, $candidate . ' '))
					{
						$name = $candidate;
						break;
					}
				}

				if ($name === null)
				{
					return $m[0];
				}

				$quoted = self::head($m[2]);
				$found  = array();

				foreach ($posts as $post)
				{
					if ($post->name === $name)
					{
						$found[] = $post;
					}
				}

				$post = null;

				foreach (array_reverse($found) as $candidate)
				{
					if ($quoted !== '' && $candidate->head !== '' && (str_starts_with($quoted, $candidate->head) || str_starts_with($candidate->head, $quoted)))
					{
						$post = $candidate;
						break;
					}
				}

				if (!$post && \count($found) === 1)
				{
					$post = $found[0];
				}

				$name = str_replace(array('"', '[', ']'), '', $name);

				return $post ? "[quote=\"{$name} post={$post->id}\"]" : "[quote=\"{$name}\"]";
			},
			$s
		);
	}

	/**
	 * The start of a text for the comparison of a quote with its message.
	 */
	protected static function head(string $s): string
	{
		$s = preg_replace('#\[confidential\].*?\[/confidential\]#su', '', $s);
		$s = trim(preg_replace('#\s+#u', ' ', $s));

		return mb_substr($s, 0, 40);
	}

	/**
	 * Load the messages of the topics of a batch (for the quotes) and the attachments of its messages.
	 *
	 * @param int[] $topics The topics.
	 * @param int[] $ids    The messages.
	 */
	protected function loadBatch(array $topics, array $ids): void
	{
		$this->topicPosts      = array();
		$this->postAttachments = array();
		$topics                = array_unique(array_filter(array_map('intval', $topics)));
		$ids                   = array_filter(array_map('intval', $ids));

		if ($topics)
		{
			$list  = implode(',', $topics);
			$query = "SELECT m.id, IF(m.parent=0, m.id, m.thread) AS topic, m.name, LEFT(t.message, 300) AS head
				FROM #__fb_messages AS m
				LEFT JOIN #__fb_messages_text AS t ON t.mesid=m.id
				WHERE m.moved=0 AND (m.id IN ({$list}) OR (m.parent>0 AND m.thread IN ({$list})))
				ORDER BY m.id";

			foreach ($this->getExportData($query) as $post)
			{
				$name = (string) $post->name;
				$this->parseText($name);

				$this->topicPosts[(int) $post->topic][] = (object) array(
					'id'   => (int) $post->id,
					'name' => trim($name),
					'head' => self::head(self::cleanBBCode($post->head)),
				);
			}
		}

		if ($ids)
		{
			$query = "SELECT x.id, x.mesid, x.filelocation FROM (" . self::ATTACHMENTS . ") AS x
				WHERE x.mesid IN (" . implode(',', $ids) . ")
				ORDER BY x.id";

			foreach ($this->getExportData($query) as $attachment)
			{
				$file = $this->parseLocation((string) $attachment->filelocation);

				if ($file)
				{
					$this->postAttachments[(int) $attachment->mesid][] = (object) array(
						'id'       => (int) $attachment->id,
						'sub'      => $file[0],
						'filename' => $file[1],
					);
				}
			}
		}
	}

	/**
	 * The folder (images or files) and the name of an upload of Kunena 1.x, from its filelocation: an absolute path of the
	 * server where it was uploaded, or /images/fbfiles/... after the upgrade of FireBoard 1.0.1.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	protected function parseLocation(string $location): ?array
	{
		$location = str_replace('\\', '/', self::unslash($location));
		$name     = basename($location);
		$sub      = strtolower(basename(\dirname($location)));

		if ($name === '' || $name[0] === '.' || str_contains($name, '..') || !\in_array($sub, array('images', 'files'), true))
		{
			return null;
		}

		return array($sub, $name);
	}

	/**
	 * The root of the site, where the uploads of the forum are.
	 */
	protected function getRoot(): string
	{
		return rtrim(str_replace('\\', '/', (string) ($this->basepath ?: JPATH_ROOT)), '/');
	}

	/**
	 * The first file which is there: a path inside the site, or null.
	 *
	 * @param string[] $folders Folders from the root of the site.
	 */
	protected function findFile(array $folders, string $file): ?string
	{
		if ($file === '' || str_contains($file, '..') || str_contains($file, '\\') || $file[0] === '/' || $file[0] === '.')
		{
			return null;
		}

		foreach ($folders as $folder)
		{
			$path = $this->getRoot() . "/{$folder}/{$file}";

			if (is_file($path))
			{
				return $path;
			}
		}

		return null;
	}

	/**
	 * A group of Joomla 1.5 as a group of Joomla 1.6 and later.
	 */
	protected static function mapGroup(int $gid): int
	{
		return self::GROUPS[$gid] ?? 8;
	}

	/**
	 * Count global configurations to be exported
	 *
	 * @return int|false
	 */
	public function countConfig()
	{
		return $this->getConfig() ? 1 : false;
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

		// The times are exported in UTC.
		$config['timedelta'] = 0;
		$config['id']        = 1;

		foreach (self::CONFIG as $name => $target)
		{
			if (!\array_key_exists($name, $settings) || $settings[$name] === null)
			{
				continue;
			}

			$value = $settings[$name];

			if (\is_string($value))
			{
				$this->parseText($value);
			}

			$config[$target ?? $name] = $value;
		}

		// Uploads: allow*upload is for everybody, allow*regupload for the registered users.
		foreach (array('image', 'file') as $type)
		{
			if (isset($settings["allow{$type}upload"]) || isset($settings["allow{$type}regupload"]))
			{
				$config["{$type}Upload"] = !empty($settings["allow{$type}upload"]) ? 'everybody'
					: (!empty($settings["allow{$type}regupload"]) ? 'registered' : '');
			}
		}

		$result = array('1' => $config);

		return $result;
	}

	/**
	 * Count total number of categories to be exported
	 */
	public function countCategories()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__fb_categories");
	}

	/**
	 * Export sections and categories
	 *
	 * The categories without a parent are the sections, as in Kunena 8. The access of Kunena 1.x is a group of Joomla 1.5
	 * (0 everybody, -1 all registered, 1 nobody), converted as Kunena 2.0 converted it.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id.
	 *
	 * @return array
	 */
	public function &exportCategories($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$table   = '#__fb_categories';
		$query   = "SELECT
			c.id AS id,
			c.parent AS parent_id,
			c.name AS name,
			c.name AS alias,
			c.cat_emoticon AS icon_id,
			c.locked AS locked,
			'joomla.group' AS accesstype,
			1 AS access,
			IFNULL(c.pub_access, 0) AS pub_access,
			IFNULL(c.pub_recurse, 1) AS pub_recurse,
			IFNULL(c.admin_access, 0) AS admin_access,
			IFNULL(c.admin_recurse, 1) AS admin_recurse,
			c.ordering AS ordering,
			c.published AS published,
			c.review AS review,
			" . $this->column($table, 'c', 'allow_anonymous', '0') . " AS allow_anonymous,
			" . $this->column($table, 'c', 'post_anonymous', '0') . " AS post_anonymous,
			c.hits AS hits,
			c.description AS description,
			" . $this->column($table, 'c', 'headerdesc', "''") . " AS headerdesc,
			" . $this->column($table, 'c', 'class_sfx', "''") . " AS class_sfx,
			0 AS allow_polls,
			" . $this->column($table, 'c', 'numTopics', '0') . " AS numTopics,
			" . $this->column($table, 'c', 'numPosts', '0') . " AS numPosts,
			" . $this->column($table, 'c', 'id_last_msg', '0') . " AS last_post_id,
			" . ($this->hasColumn($table, 'time_last_msg') ? $this->unixTime('c.time_last_msg') : '0') . " AS last_post_time,
			'' AS params
		FROM #__fb_categories AS c
		WHERE c.id>{$lastkey}
		ORDER BY c.id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$this->parseText($row->name);
			$this->parseText($row->alias);
			$this->parseText($row->class_sfx);

			foreach (array('description', 'headerdesc') as $field)
			{
				$row->$field = self::cleanBBCode($row->$field);
				$this->parseBBCode($row->$field);
			}

			$pub = (int) $row->pub_access;

			if ($pub === 0)
			{
				// Everybody
				$row->pub_access  = 1;
				$row->pub_recurse = 1;
			}
			elseif ($pub === -1)
			{
				// All registered users
				$row->pub_access  = 2;
				$row->pub_recurse = 1;
			}
			elseif ($pub === 1)
			{
				// Nobody
				$row->pub_access = 8;
			}
			else
			{
				$row->pub_access = self::mapGroup($pub);
			}

			$row->admin_access = (int) $row->admin_access ? self::mapGroup((int) $row->admin_access) : 8;
		}

		return $result;
	}

	/**
	 * Count total number of moderators to be exported
	 */
	public function countUserCategories_Role()
	{
		return $this->getCount("SELECT COUNT(*) FROM (" . $this->getModeratorsQuery() . ") AS x");
	}

	/**
	 * The moderators: a moderator of a category moderates it when it is moderated; a user marked as moderator without
	 * categories moderates the whole forum (category 0 in Kunena 8).
	 */
	protected function getModeratorsQuery(): string
	{
		$moderated = $this->hasColumn('#__fb_categories', 'moderated') ? ' AND c.moderated=1' : '';

		return "SELECT m.userid AS user_id, m.catid AS category_id, 1 AS role
			FROM #__fb_moderation AS m
			INNER JOIN #__fb_categories AS c ON c.id=m.catid{$moderated}
			WHERE m.userid>0
			UNION ALL
			SELECT u.userid AS user_id, 0 AS category_id, 1 AS role
			FROM #__fb_users AS u
			WHERE u.userid>0 AND u.moderator=1 AND NOT EXISTS (SELECT 1 FROM #__fb_moderation AS x WHERE x.userid=u.userid)";
	}

	/**
	 * Export moderators
	 *
	 * Returns list of moderator objects containing database fields to #__kunena_user_categories.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportUserCategories_Role($start = 0, $limit = 0)
	{
		$query = "SELECT * FROM (" . $this->getModeratorsQuery() . ") AS x ORDER BY x.user_id, x.category_id";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of topics to be exported
	 */
	public function countTopics()
	{
		return $this->getCount("SELECT COUNT(*) FROM " . self::TOPICS_FROM);
	}

	/**
	 * Export topics
	 *
	 * A topic of Kunena 1.x is its first message (parent 0). A ghost message of a moved topic is a topic of Kunena 8 which
	 * points to the topic where the messages are (moved_id).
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
		$firsttime = $this->unixTime('r.time');
		$lasttime  = $this->unixTime('IFNULL(lp.time, r.time)');
		$query     = "SELECT
			r.id AS id,
			r.catid AS category_id,
			r.subject AS subject,
			r.topic_emoticon AS icon_id,
			r.locked AS locked,
			IF(r.moved=1, 0, r.hold) AS hold,
			IF(r.ordering>0, 1, 0) AS ordering,
			IF(r.moved=1, 0, 1 + (SELECT COUNT(*) FROM #__fb_messages AS c WHERE c.thread=r.id AND c.parent>0 AND c.moved=0)) AS posts,
			IFNULL(r.hits, 0) AS hits,
			IF(r.moved=1, 0, (SELECT COUNT(*) FROM #__fb_attachments AS a INNER JOIN #__fb_messages AS am ON am.id=a.mesid
				WHERE (am.id=r.id OR (am.thread=r.id AND am.parent>0)) AND " . self::ATTACHMENT_FILE . ")) AS attachments,
			0 AS poll_id,
			IFNULL(tr.id, 0) AS moved_id,
			r.id AS first_post_id,
			{$firsttime} AS first_post_time,
			r.userid AS first_post_userid,
			'' AS first_post_message,
			IF(r.userid=0, r.name, '') AS first_post_guest_name,
			IFNULL(lp.id, r.id) AS last_post_id,
			{$lasttime} AS last_post_time,
			IFNULL(lp.userid, r.userid) AS last_post_userid,
			'' AS last_post_message,
			IF(IFNULL(lp.userid, r.userid)=0, IFNULL(lp.name, r.name), '') AS last_post_guest_name,
			'' AS params
		FROM " . str_replace(
				'WHERE r.parent=0',
				"LEFT JOIN #__fb_messages AS lp ON r.moved=0 AND lp.id=(SELECT MAX(l.id) FROM #__fb_messages AS l WHERE l.thread=r.id AND l.parent>0 AND l.moved=0)
		WHERE r.parent=0",
				self::TOPICS_FROM
			) . " AND r.id>{$lastkey}
		ORDER BY r.id ASC";
		$result    = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$this->parseText($row->subject);
			$this->parseText($row->first_post_guest_name);
			$this->parseText($row->last_post_guest_name);
		}

		return $result;
	}

	/**
	 * Count total number of messages to be exported
	 */
	public function countMessages()
	{
		return $this->getCount("SELECT COUNT(*) FROM " . self::MESSAGES_FROM);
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
		$table    = '#__fb_messages';
		$modified = $this->hasColumn($table, 'modified_time') ? $this->unixTime('m.modified_time') : 'NULL';
		$query    = "SELECT
			m.id AS id,
			m.parent AS parent,
			r.id AS thread,
			r.catid AS catid,
			m.name AS name,
			m.userid AS userid,
			m.email AS email,
			m.subject AS subject,
			" . $this->unixTime('m.time') . " AS time,
			m.ip AS ip,
			m.topic_emoticon AS topic_emoticon,
			m.locked AS locked,
			m.hold AS hold,
			m.ordering AS ordering,
			m.hits AS hits,
			0 AS moved,
			" . $this->column($table, 'm', 'modified_by') . " AS modified_by,
			{$modified} AS modified_time,
			" . $this->column($table, 'm', 'modified_reason') . " AS modified_reason,
			t.message AS message
		FROM " . str_replace('WHERE m.moved=0', "LEFT JOIN #__fb_messages_text AS t ON t.mesid=m.id
		WHERE m.moved=0", self::MESSAGES_FROM) . " AND m.id>{$lastkey}
		ORDER BY m.id ASC";
		$result   = $this->getExportData($query, 0, $limit, 'id');

		$this->loadBatch(array_map(static fn ($row) => (int) $row->thread, $result), array_keys($result));

		foreach ($result as &$row)
		{
			$this->parseText($row->name);
			$this->parseText($row->email);
			$this->parseText($row->subject);
			$this->parseText($row->modified_reason);

			if (empty($row->modified_time))
			{
				$row->modified_by   = null;
				$row->modified_time = null;
			}

			$row->message = $this->convertQuotes(self::cleanBBCode($row->message), (int) $row->thread, (int) $row->id);
			$this->parseBBCode($row->message, $row->id);
		}

		$this->topicPosts = $this->postAttachments = array();

		return $result;
	}

	/**
	 * Count total number of attachments to be exported
	 */
	public function countAttachments()
	{
		return $this->getCount("SELECT COUNT(*) FROM (" . self::ATTACHMENTS . ") AS x");
	}

	/**
	 * Export attachments in messages
	 *
	 * Returns list of attachment objects containing database fields to #__kunena_attachments. The files go to the folder of
	 * Kunena 1.6, media/kunena/attachments/legacy/<images|files>: the same name can be in both.
	 * NOTE: copies all files found in $row->copypath (full path) to Kunena.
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
		$query   = "SELECT x.id, x.mesid, x.userid, x.filelocation FROM (" . self::ATTACHMENTS . ") AS x
			WHERE x.id>{$lastkey}
			ORDER BY x.id ASC";
		$rows    = $this->getExportData($query, 0, $limit, 'id');
		$result  = array();

		foreach ($rows as $id => $row)
		{
			$file = $this->parseLocation((string) $row->filelocation);
			[$sub, $name] = $file ?? array('files', '');
			$path      = $name !== '' ? $this->findFile(array_map(static fn ($folder) => "{$folder}/{$sub}", self::UPLOAD_FOLDERS), $name) : null;
			$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

			$attachment = (object) array(
				'id'            => (int) $id,
				'mesid'         => (int) $row->mesid,
				'userid'        => (int) $row->userid,
				'protected'     => 0,
				'hash'          => null,
				'size'          => $path ? (int) filesize($path) : null,
				'folder'        => "legacy/{$sub}",
				'filetype'      => self::MIME_TYPES[$extension] ?? 'application/octet-stream',
				'filename'      => $name,
				'filename_real' => $name,
				'caption'       => '',
			);

			if ($path)
			{
				$attachment->copypath = $path;
			}

			$result[$id] = $attachment;
		}

		return $result;
	}

	/**
	 * Count total number of user profiles to be exported
	 */
	public function countUserProfile()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__fb_users WHERE userid>0");
	}

	/**
	 * Export user profiles
	 *
	 * Returns list of user profile objects containing database fields to #__kunena_users. An uploaded avatar (<id>.<ext> in
	 * images/fbfiles/avatars) becomes users/avatar<id>.<ext>, as Kunena 1.6 did; an avatar of the gallery stays gallery/...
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
		$table   = '#__fb_users';
		$fields  = array(
			'view'         => 'view',
			'signature'    => 'signature',
			'moderator'    => 'moderator',
			'posts'        => 'posts',
			'avatar'       => 'avatar',
			'karma'        => 'karma',
			'karma_time'   => 'karma_time',
			'group_id'     => 'group_id',
			'uhits'        => 'uhits',
			'personalText' => 'personalText',
			'gender'       => 'gender',
			'location'     => 'location',
			'ICQ'          => 'ICQ',
			'AIM'          => 'AIM',
			'YIM'          => 'YIM',
			'MSN'          => 'MSN',
			'SKYPE'        => 'SKYPE',
			'GTALK'        => 'GTALK',
			'websitename'  => 'websitename',
			'websiteurl'   => 'websiteurl',
			'rank'         => 'rank',
			'hideEmail'    => 'hideEmail',
			'showOnline'   => 'showOnline',
		);
		$select  = array();

		foreach ($fields as $column => $alias)
		{
			$select[] = $this->column($table, 'u', $column) . " AS `{$alias}`";
		}

		$birthdate = $this->hasColumn($table, 'birthdate') ? "IF(u.birthdate > '1000-01-01', u.birthdate, NULL)" : 'NULL';
		$query     = "SELECT
			u.userid AS userid,
			" . implode(",\n\t\t\t", $select) . ",
			{$birthdate} AS birthdate,
			NULL AS banned,
			0 AS ordering
		FROM #__fb_users AS u
		WHERE u.userid>0 AND u.userid>{$lastkey}
		ORDER BY u.userid ASC";
		$result    = $this->getExportData($query, 0, $limit, 'userid');

		foreach ($result as &$row)
		{
			$avatar      = self::unslash((string) $row->avatar);
			$row->avatar = '';

			if (preg_match('#^gallery/([^\\\\]+)$#', $avatar) && !str_contains($avatar, '..'))
			{
				$row->avatar = $avatar;
			}
			elseif ($avatar !== '' && preg_match('#\.(gif|jpe?g|png)$#i', $avatar, $m))
			{
				$path = $this->findFile(self::AVATAR_FOLDERS, $avatar);

				if ($path)
				{
					$row->avatar   = 'users/avatar' . (int) $row->userid . '.' . strtolower($m[1]);
					$row->copypath = $path;
				}
			}

			$row->view      = \in_array($row->view, array('flat', 'threaded'), true) ? $row->view : 'flat';
			$row->moderator = (int) $row->moderator ? 1 : 0;
			$row->signature = self::cleanBBCode($row->signature);
			$this->parseBBCode($row->signature);

			foreach (array('personalText', 'location', 'ICQ', 'AIM', 'YIM', 'MSN', 'SKYPE', 'GTALK', 'websitename', 'websiteurl') as $field)
			{
				$this->parseText($row->$field);
			}

			foreach (array('posts', 'karma', 'karma_time', 'uhits', 'gender', 'rank') as $field)
			{
				$row->$field = (int) $row->$field;
			}

			$row->group_id   = $row->group_id === null ? 1 : (int) $row->group_id;
			$row->hideEmail  = $row->hideEmail === null ? 1 : (int) $row->hideEmail;
			$row->showOnline = $row->showOnline === null ? 1 : (int) $row->showOnline;
		}

		return $result;
	}

	/**
	 * Count total number of sessions to be exported
	 */
	public function countSessions()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__fb_sessions WHERE userid>0");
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
		$currvisit = $this->hasColumn('#__fb_sessions', 'currvisit') ? $this->unixTime('s.currvisit') : $this->unixTime('s.lasttime');
		$query     = "SELECT
			s.userid AS userid,
			NULL AS allowed,
			" . $this->unixTime('s.lasttime') . " AS lasttime,
			s.readtopics AS readtopics,
			{$currvisit} AS currvisit
		FROM #__fb_sessions AS s
		WHERE s.userid>0
		ORDER BY s.userid";
		$result    = $this->getExportData($query, $start, $limit);

		foreach ($result as $row)
		{
			// A list of topic ids, read since the last visit.
			$row->readtopics = implode(',', array_filter(array_map('intval', explode(',', (string) $row->readtopics))));
		}

		return $result;
	}

	/**
	 * Count total number of topic subscriptions to be exported
	 */
	public function countUserTopics_Subscribed()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__fb_subscriptions WHERE userid>0");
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
			userid AS user_id,
			thread AS topic_id,
			1 AS subscribed
		FROM #__fb_subscriptions
		WHERE userid>0
		ORDER BY thread, userid";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of favorite topics to be exported
	 */
	public function countFavorites()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__fb_favorites WHERE userid>0");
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
			thread AS thread,
			userid AS userid
		FROM #__fb_favorites
		WHERE userid>0
		ORDER BY thread, userid";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of ranks to be exported (FireBoard 1.0.3 and later)
	 *
	 * @return int|false
	 */
	public function countRanks()
	{
		return $this->hasTable('#__fb_ranks') ? $this->getCount("SELECT COUNT(*) FROM #__fb_ranks") : false;
	}

	/**
	 * Export user ranks
	 *
	 * Returns list of rank objects containing database fields to #__kunena_ranks. The image is copied when the template of
	 * the component is still there; else an image of Kunena 1.x which Kunena 8 has (rank1.gif) becomes its SVG.
	 * NOTE: copies all files found in $row->copypath (full path) to Kunena.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id.
	 *
	 * @return array
	 */
	public function &exportRanks($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$query   = "SELECT
			rank_id AS rank_id,
			rank_title AS rank_title,
			rank_min AS rank_min,
			rank_special AS rank_special,
			rank_image AS rank_image
		FROM #__fb_ranks
		WHERE rank_id>{$lastkey}
		ORDER BY rank_id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'rank_id');

		foreach ($result as &$row)
		{
			$this->parseText($row->rank_title);
			$image           = basename(str_replace('\\', '/', self::unslash((string) $row->rank_image)));
			$row->rank_image = $image;
			$path            = $this->findFile(self::RANK_FOLDERS, $image);

			if ($path)
			{
				$row->copypath = $path;
			}
			elseif (\in_array(strtolower(pathinfo($image, PATHINFO_FILENAME)), self::STOCK_RANKS, true))
			{
				$row->rank_image = strtolower(pathinfo($image, PATHINFO_FILENAME)) . '.svg';
			}
		}

		return $result;
	}

	/**
	 * Count total number of announcements to be exported
	 */
	public function countAnnouncements()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__fb_announcement");
	}

	/**
	 * Export the announcements
	 *
	 * Returns list of announcement objects containing database fields to #__kunena_announcement.
	 *
	 * @param int $start   Pagination start
	 * @param int $limit   Pagination limit
	 * @param int $lastkey Last exported id.
	 *
	 * @return array
	 */
	public function &exportAnnouncements($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$query   = "SELECT
			id AS id,
			title AS title,
			0 AS created_by,
			sdescription AS sdescription,
			description AS description,
			IF(created > '1000-01-01', created, NULL) AS created,
			published AS published,
			ordering AS ordering,
			showdate AS showdate
		FROM #__fb_announcement
		WHERE id>{$lastkey}
		ORDER BY id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$this->parseText($row->title);

			foreach (array('sdescription', 'description') as $field)
			{
				$row->$field = self::cleanBBCode($row->$field);
				$this->parseBBCode($row->$field);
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
	 * Returns list of folder=>fullpath to be copied, where fullpath points to the directory in the filesystem.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportAvatarGalleries($start = 0, $limit = 0)
	{
		$galleries = \array_slice($this->getAvatarGalleries(), $start, $limit ?: null, true);

		return $galleries;
	}

	/**
	 * The folders and the images of the avatar gallery (gallery/<folder>/<image> or gallery/<image>).
	 *
	 * @return array<string, string> (name => full path)
	 */
	protected function getAvatarGalleries(): array
	{
		$galleries = array();

		foreach (self::AVATAR_FOLDERS as $folder)
		{
			$path = $this->getRoot() . "/{$folder}/gallery";

			if (!is_dir($path))
			{
				continue;
			}

			foreach (scandir($path) ?: array() as $entry)
			{
				if ($entry[0] === '.' || isset($galleries[$entry]))
				{
					continue;
				}

				if (is_dir("{$path}/{$entry}") || preg_match('#\.(gif|jpe?g|png)$#i', $entry))
				{
					$galleries[$entry] = "{$path}/{$entry}";
				}
			}
		}

		ksort($galleries);

		return $galleries;
	}
}
