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

use Joomla\Filesystem\Path;

/**
 * JoomlaBoard / SimpleBoard Exporter Class
 *
 * Exports SimpleBoard (com_simpleboard, Mambo 4.5) and JoomlaBoard (com_joomlaboard, Joomla 1.0), the forum which FireBoard
 * and Kunena come from. Its tables are #__sb_*; the component itself cannot run on a Joomla of today, but a site upgraded over
 * the years can still have its tables. Its users are the users of Joomla: their ids are kept.
 *
 * The schema is the one of the installers of SimpleBoard 1.0 and 1.1 and of the JoomlaBoard schemas 1.1.1 to 1.1.5 kept by
 * Kunena for its own migration. Its differences are found by the columns: SimpleBoard 1.0 has no moved topics
 * (#__sb_messages.moved) and no karma (#__sb_users.karma).
 *
 * The texts are stored as the forum wrote them: escaped with addslashes() and htmlspecialchars() / htmlentities(), in the
 * charset of the site (often in latin1 tables, also UTF-8 bytes in latin1 tables). The times are the time of the server plus
 * the offset of the board (board_ofset, hours).
 *
 * @todo Smileys and ranks are not exported: their images were in the folder of the component, Kunena keeps its own.
 * @todo The read topics of the current visit (#__sb_sessions.readtopics) are not exported as read marks.
 */
class JoomlaboardExporter extends Exporter
{
	/**
	 * Extension name ([a-z0-9_], without the com_ prefix)
	 *
	 * @var string
	 */
	public $extname = 'joomlaboard';

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = 'JoomlaBoard';

	/**
	 * Minimum required version: SimpleBoard 1.0.
	 *
	 * @var string or null
	 */
	protected $versionmin = '1.0';

	/**
	 * Maximum accepted version: JoomlaBoard 1.1.5.x was the last release (FireBoard followed it).
	 *
	 * @var string or null
	 */
	protected $versionmax = '1.1.999';

	/**
	 * No Joomla of today has the component: its tables are enough.
	 *
	 * @var string|null
	 */
	protected ?string $detectTable = '#__sb_messages';

	/**
	 * The folders of the component, by the names it had: JoomlaBoard, then SimpleBoard.
	 */
	protected const COMPONENTS = array('com_joomlaboard', 'com_simpleboard');

	/**
	 * The settings of the forum which have the same meaning in Kunena: name of SimpleBoard => name of Kunena.
	 */
	protected const CONFIG = array(
		'board_title'        => 'board_title',
		'email'              => 'email',
		'board_offline'      => 'board_offline',
		'offline_message'    => 'offline_message',
		'threads_per_page'   => 'threads_per_page',
		'messages_per_page'  => 'messages_per_page',
		'enableRSS'          => 'enable_rss',
		'showHistory'        => 'show_history',
		'historyLimit'       => 'history_limit',
		'showNew'            => 'show_new',
		'enableForumJump'    => 'enable_forum_jump',
		'username'           => 'username',
		'askemail'           => 'ask_email',
		'showemail'          => 'show_email',
		'showstats'          => 'show_stats',
		'showkarma'          => 'show_karma',
		'useredit'           => 'user_edit',
		'editMarkUp'         => 'edit_markup',
		'allowsubscriptions' => 'allow_subscriptions',
		'maxSig'             => 'max_sig',
		'regonly'            => 'reg_only',
		'pubwrite'           => 'pub_write',
		'floodprotection'    => 'flood_protection',
		'mailmod'            => 'mail_moderators',
		'allowAvatarUpload'  => 'allow_avatar_upload',
		'allowAvatarGallery' => 'allow_avatar_gallery',
		'avatarSize'         => 'avatar_size',
		'imageHeight'        => 'image_height',
		'imageWidth'         => 'image_width',
		'imageSize'          => 'image_size',
		'fileTypes'          => 'file_types',
		'fileSize'           => 'file_size',
		'showranking'        => 'show_ranking',
		'rankimages'         => 'rank_images',
	);

	/**
	 * The groups of Joomla 1.0 (gid) and the groups of the same name in Joomla 4 and later.
	 */
	protected const GROUPS = array(18 => 2, 19 => 3, 20 => 4, 21 => 5, 23 => 6, 24 => 7, 25 => 8, 29 => 1, 30 => 1);

	/**
	 * The characters of Windows-1252 (latin1 of MySQL) at the bytes 0x80 to 0x9F.
	 */
	protected const CP1252 = array(
		"\u{0080}" => "\u{20AC}", "\u{0082}" => "\u{201A}", "\u{0083}" => "\u{0192}", "\u{0084}" => "\u{201E}",
		"\u{0085}" => "\u{2026}", "\u{0086}" => "\u{2020}", "\u{0087}" => "\u{2021}", "\u{0088}" => "\u{02C6}",
		"\u{0089}" => "\u{2030}", "\u{008A}" => "\u{0160}", "\u{008B}" => "\u{2039}", "\u{008C}" => "\u{0152}",
		"\u{008E}" => "\u{017D}", "\u{0091}" => "\u{2018}", "\u{0092}" => "\u{2019}", "\u{0093}" => "\u{201C}",
		"\u{0094}" => "\u{201D}", "\u{0095}" => "\u{2022}", "\u{0096}" => "\u{2013}", "\u{0097}" => "\u{2014}",
		"\u{0098}" => "\u{02DC}", "\u{0099}" => "\u{2122}", "\u{009A}" => "\u{0161}", "\u{009B}" => "\u{203A}",
		"\u{009C}" => "\u{0153}", "\u{009E}" => "\u{017E}", "\u{009F}" => "\u{0178}",
	);

	/**
	 * The MIME types of the files which the forum allowed by default, and of the other common ones.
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
	 * The columns of the tables of the forum, by table: (column => collation), or null for a missing table.
	 *
	 * @var array<string, array<string, string>|null>
	 */
	protected $columns = array();

	/**
	 * The settings of the forum, by name.
	 *
	 * @var array<string, string>|null
	 */
	protected $sbConfig = null;

	/**
	 * The columns of a table of the forum (column => collation), or null when the table is not there.
	 */
	protected function getColumns(string $table): ?array
	{
		if (!\array_key_exists($table, $this->columns))
		{
			try
			{
				$columns = array();

				foreach ($this->ext_database->getTableColumns($table, false) as $name => $column)
				{
					$columns[$name] = (string) ($column->Collation ?? '');
				}

				$this->columns[$table] = $columns ?: null;
			}
			catch (\RuntimeException $e)
			{
				$this->columns[$table] = null;
			}
		}

		return $this->columns[$table];
	}

	protected function hasColumn(string $table, string $column): bool
	{
		return isset($this->getColumns($table)[$column]);
	}

	/**
	 * The SQL of a text column: its bytes when the column is not in UTF-8 (fixText() reads them), else the column.
	 */
	protected function text(string $table, string $alias, string $column): string
	{
		$collation = $this->getColumns($table)[$column] ?? '';
		$sql       = "{$alias}.{$column}";

		return ($collation === '' || str_starts_with($collation, 'utf8')) ? $sql : "CAST({$sql} AS BINARY)";
	}

	/**
	 * The SQL of a column which an older version does not have, or its default.
	 */
	protected function optional(string $table, string $alias, string $column, string $default = '0'): string
	{
		return $this->hasColumn($table, $column) ? "{$alias}.{$column}" : $default;
	}

	/**
	 * The folder of the Joomla site: the files of the forum are in it.
	 */
	protected function siteRoot(): string
	{
		return rtrim(str_replace('\\', '/', (string) ($this->basepath ?: JPATH_ROOT)), '/');
	}

	/**
	 * The offset of the board in seconds: the forum stored its times with it.
	 */
	protected function getOffset(): int
	{
		$config = $this->getConfig();

		return (int) round(((float) ($config['board_ofset'] ?? 0)) * 3600);
	}

	/**
	 * The SQL of a time of the forum as a Unix time (UTC).
	 */
	protected function unixTime(string $column): string
	{
		$offset = $this->getOffset();

		return "IF({$column}>0, CAST({$column} AS SIGNED)-({$offset}), 0)";
	}

	/**
	 * The settings of the forum: #__sb_config (JoomlaBoard 1.1.5) or the PHP file of the component (SimpleBoard).
	 *
	 * @return array<string, string>
	 */
	public function &getConfig()
	{
		if ($this->sbConfig === null)
		{
			$this->sbConfig = array();

			if ($this->ext_database && $this->hasColumn('#__sb_config', 'jbkey'))
			{
				$query = "SELECT " . $this->text('#__sb_config', 'c', 'jbkey') . " AS name, " . $this->text('#__sb_config', 'c', 'jbvalue') . " AS value
					FROM #__sb_config AS c";

				foreach ($this->getExportData($query) as $row)
				{
					$this->sbConfig[self::fixText($row->name)] = self::fixText($row->value);
				}
			}

			if (!$this->sbConfig)
			{
				foreach (self::COMPONENTS as $component)
				{
					$name = substr($component, 4);
					$file = $this->siteRoot() . "/administrator/components/{$component}/{$name}_config.php";

					if ($this->sbConfig = $this->readSbConfig($file))
					{
						break;
					}
				}
			}
		}

		return $this->sbConfig;
	}

	/**
	 * The settings of the PHP file of the forum ($sbConfig['name']='value';), read without running it.
	 *
	 * @return array<string, string>
	 */
	protected function readSbConfig(string $file): array
	{
		if (!is_file($file) || !\is_string($code = file_get_contents($file)))
		{
			return array();
		}

		$tokens = array_values(array_filter(
			token_get_all($code),
			static fn ($token) => !\is_array($token) || !\in_array($token[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)
		));
		$string = static function ($token): ?string
		{
			if (\is_array($token) && $token[0] === T_LNUMBER)
			{
				return $token[1];
			}

			if (!\is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING)
			{
				return null;
			}

			$value = substr($token[1], 1, -1);

			return $token[1][0] === "'" ? strtr($value, array("\\'" => "'", '\\\\' => '\\')) : stripcslashes($value);
		};
		$config = array();

		foreach ($tokens as $i => $token)
		{
			if (!\is_array($token) || $token[0] !== T_VARIABLE || $token[1] !== '$sbConfig' || ($tokens[$i + 1] ?? null) !== '['
				|| ($tokens[$i + 3] ?? null) !== ']' || ($tokens[$i + 4] ?? null) !== '=' || ($tokens[$i + 6] ?? null) !== ';')
			{
				continue;
			}

			$name  = $string($tokens[$i + 2] ?? null);
			$value = $string($tokens[$i + 5] ?? null);

			if ($name !== null && $value !== null)
			{
				$config[self::fixText($name)] = self::fixText($value);
			}
		}

		return $config;
	}

	/**
	 * The version of the forum: its settings keep it (1.1.0 Stable). Without them (the component is gone) the version is
	 * not known: every schema which this exporter reads is accepted.
	 */
	public function getVersion()
	{
		$version = (string) ($this->getConfig()['version'] ?? '');

		if (preg_match('/\d+(?:\.\d+)+/', $version, $matches))
		{
			return $matches[0];
		}

		return null;
	}

	/**
	 * Text of the forum into UTF-8: the bytes of a latin1 column are UTF-8 (a site in UTF-8) or Windows-1252, and a text
	 * converted to UTF-8 twice (UTF-8 read as latin1) is repaired.
	 */
	protected static function fixText(?string $s): string
	{
		$s = (string) $s;

		if (!mb_check_encoding($s, 'UTF-8'))
		{
			$s = strtr(mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1'), self::CP1252);
		}

		return self::repairDoubleUtf8($s);
	}

	/**
	 * A text whose UTF-8 was read as latin1 and converted to UTF-8 again (Ã© for é) back into its UTF-8.
	 */
	protected static function repairDoubleUtf8(string $s): string
	{
		for ($i = 0; $i < 2; $i++)
		{
			if (!preg_match('/[\x{00C2}-\x{00F4}][\x{0080}-\x{00BF}\x{0152}\x{0153}\x{0160}\x{0161}\x{0178}\x{017D}\x{017E}\x{0192}\x{02C6}\x{02DC}\x{2013}\x{2014}\x{2018}-\x{201E}\x{2020}-\x{2022}\x{2026}\x{2030}\x{2039}\x{203A}\x{20AC}\x{2122}]/u', $s))
			{
				break;
			}

			$latin1 = strtr($s, array_flip(self::CP1252));

			// A character which latin1 does not have: the text is not a converted UTF-8.
			if (preg_match('/[^\x{0000}-\x{00FF}]/u', $latin1))
			{
				break;
			}

			$bytes = mb_convert_encoding($latin1, 'ISO-8859-1', 'UTF-8');

			if (!mb_check_encoding($bytes, 'UTF-8'))
			{
				break;
			}

			$s = $bytes;
		}

		return $s;
	}

	/**
	 * A subject or a name: the forum stored it with addslashes() and htmlspecialchars().
	 *
	 * @param string $s String
	 */
	protected function parseText(&$s)
	{
		if ($s === null)
		{
			return;
		}

		$s = self::fixText($s);
		$s = html_entity_decode($s, ENT_QUOTES | ENT_HTML401, 'UTF-8');
		$s = self::repairDoubleUtf8(stripslashes($s));
		$s = trim($s);
	}

	/**
	 * A message or a signature into the BBCode of Kunena, as the forum showed it (smile::smileReplace() of SimpleBoard).
	 *
	 * @param string $s The text.
	 */
	protected function parseBBCode(&$s)
	{
		if ($s === null)
		{
			return;
		}

		$s = str_replace(array("\r\n", "\r"), "\n", self::fixText($s));

		// The posts of the first versions could hold HTML: the forum changed the known tags into BBCode and removed the others.
		if (str_contains($s, '<') || str_contains($s, '>'))
		{
			$s = preg_replace(
				array(
					'#<p>#i', '#</p>#i', '#<br\s*/?>#i', '#&nbsp;#i', '#<(/?)ol>#i', '#<(/?)ul>#i', '#<(/?)li>#i',
					'#<div class=\\\\?"sb_quote\\\\?">#i', '#</div>#i', '#<(/?)(b|strong)>#i', '#<(/?)(i|em)>#i', '#<(/?)u>#i',
				),
				array('', "\n", "\n", ' ', '[$1ol]', '[$1ul]', '[$1li]', '[quote]', '[/quote]', '[$1b]', '[$1i]', '[$1u]'),
				$s
			);
			$s = strip_tags($s);
		}

		$s = html_entity_decode($s, ENT_QUOTES | ENT_HTML401, 'UTF-8');
		$s = self::repairDoubleUtf8(stripslashes($s));

		$s = preg_replace(
			array(
				// The code of the first level was marked [code:1] (with the uid of phpBB in older posts).
				'#\[code:\d+(?::[a-z0-9]+)?\]#i',
				'#\[/code:\d+(?::[a-z0-9]+)?\]#i',
				// The forum had the sizes 1 to 7, Kunena 1 to 6.
				'#\[size=7\]#i',
				// The uploaded files of the forum are the legacy attachments of Kunena (as its own migration did).
				'#/components/com_(?:joomlaboard|simpleboard|fireboard)/uploaded/(images|files)/#i',
			),
			array('[code]', '[/code]', '[size=6]', '/media/kunena/attachments/legacy/$1/'),
			$s
		);

		// A quote of the forum: [b]Name wrote:[/b] and [quote]: the quoted post is not known.
		$s = preg_replace_callback(
			'#\[b\]([^\[\]\n]{1,100}?) wrote:\[/b\]\s*\[quote\]#i',
			static function (array $m): string
			{
				$name = trim(str_replace(array('"', '[', ']'), '', $m[1]));

				return $name === '' ? '[quote]' : "[quote=\"{$name}\"]";
			},
			$s
		);

		$s = trim(preg_replace("#\n{3,}#", "\n\n", $s));
	}

	/**
	 * A text of the administration of the forum (the description of a category): HTML or text.
	 */
	protected function parseAdminText(&$s): void
	{
		$s = self::fixText($s);

		if (preg_match('#<[a-z][^>]*>#i', $s))
		{
			$this->parseHTML($s);
		}

		$s = trim(html_entity_decode((string) $s, ENT_QUOTES | ENT_HTML401, 'UTF-8'));
	}

	/**
	 * A relative path of the forum (a file name, gallery/x.gif), or '' for a path which is not one.
	 */
	protected static function safePath(?string $path): string
	{
		$path = trim(str_replace('\\', '/', (string) $path));

		if ($path === '' || $path[0] === '/' || str_contains($path, ':') || \in_array('..', explode('/', $path), true)
			|| preg_match('#(^|/)\.#', $path))
		{
			return '';
		}

		return $path;
	}

	/**
	 * The first file which is there, or null.
	 *
	 * @param string[] $candidates Paths under the site.
	 */
	protected function findFile(array $candidates): ?string
	{
		$root = $this->siteRoot();

		foreach ($candidates as $candidate)
		{
			$file = $root . '/' . $candidate;

			if (is_file($file))
			{
				return Path::clean($file, '/');
			}
		}

		return null;
	}

	/**
	 * The messages which are exported: the posts of a topic (not the notice of a moved topic).
	 */
	protected function messageCondition(string $alias): string
	{
		$moved = $this->optional('#__sb_messages', $alias, 'moved');

		return "{$moved}=0 AND EXISTS (SELECT 1 FROM #__sb_messages AS tt WHERE tt.id={$alias}.thread AND tt.parent=0 AND "
			. $this->optional('#__sb_messages', 'tt', 'moved') . "=0)";
	}

	/**
	 * Count global configurations to be exported
	 *
	 * @return int
	 */
	public function countConfig()
	{
		return $this->getConfig() ? 1 : 0;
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
		$result = array();
		$config = $this->getConfig();

		if ($start || !$config)
		{
			return $result;
		}

		// The times are exported in UTC: the offset of the board is taken away by the exporter.
		$kconfig = array('id' => 1, 'timedelta' => 0);

		foreach (self::CONFIG as $name => $kname)
		{
			if (isset($config[$name]) && $config[$name] !== '')
			{
				$kconfig[$kname] = $config[$name];
			}
		}

		if (isset($kconfig['offline_message']))
		{
			$this->parseAdminText($kconfig['offline_message']);
		}

		if (isset($kconfig['file_types']))
		{
			$kconfig['file_types'] = implode(',', array_filter(array_map('trim', explode(',', strtolower($kconfig['file_types'])))));
		}

		$result = array('1' => $kconfig);

		return $result;
	}

	/**
	 * Count total number of categories to be exported
	 */
	public function countCategories()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__sb_categories");
	}

	/**
	 * Export sections and categories
	 *
	 * The categories without a parent are the sections of Kunena. Their access is the group of Joomla 1.0 (gid) which may
	 * read them: everybody (0) and the registered users (-1) are view levels of Joomla, a group is a group of Joomla 4 and
	 * later with the same name.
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
		$cond     = $this->messageCondition('m');
		$lasttime = $this->unixTime('lp.time');
		$query    = "SELECT
			c.id AS id,
			c.parent AS parent_id,
			" . $this->text('#__sb_categories', 'c', 'name') . " AS name,
			'' AS alias,
			0 AS icon_id,
			c.locked AS locked,
			c.moderated AS moderated,
			c.pub_access AS pub_access,
			c.pub_recurse AS pub_recurse,
			c.admin_access AS admin_access,
			c.admin_recurse AS admin_recurse,
			c.ordering AS ordering,
			IF(c.published=1, 1, 0) AS published,
			c.review AS review,
			0 AS allow_anonymous,
			0 AS post_anonymous,
			c.hits AS hits,
			" . $this->text('#__sb_categories', 'c', 'description') . " AS description,
			'' AS headerdesc,
			'' AS class_sfx,
			0 AS allow_polls,
			(SELECT COUNT(*) FROM #__sb_messages AS m WHERE m.catid=c.id AND m.parent=0 AND m.hold=0 AND {$cond}) AS numTopics,
			(SELECT COUNT(*) FROM #__sb_messages AS m WHERE m.catid=c.id AND m.hold=0 AND {$cond}) AS numPosts,
			IFNULL(lp.id, 0) AS last_post_id,
			IFNULL({$lasttime}, 0) AS last_post_time,
			'' AS params
		FROM #__sb_categories AS c
		LEFT JOIN #__sb_messages AS lp ON lp.id=(SELECT MAX(m.id) FROM #__sb_messages AS m WHERE m.catid=c.id AND m.hold=0 AND {$cond})
		WHERE c.id>{$lastkey}
		ORDER BY c.id ASC";
		$result   = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$row->name = self::fixText($row->name);
			$row->name = trim(html_entity_decode($row->name, ENT_QUOTES | ENT_HTML401, 'UTF-8'));
			$this->parseAdminText($row->description);

			$pubAccess          = (int) $row->pub_access;
			$row->pub_recurse   = (int) $row->pub_recurse ? 1 : 0;
			$row->admin_access  = self::GROUPS[(int) $row->admin_access] ?? 0;
			$row->admin_recurse = (int) $row->admin_recurse ? 1 : 0;

			if ($pubAccess === 0 || $pubAccess === 29)
			{
				// Everybody: the public view level.
				$row->accesstype = 'joomla.level';
				$row->access     = 1;
				$row->pub_access = 1;
			}
			elseif ($pubAccess === -1)
			{
				// All the registered users: the registered view level.
				$row->accesstype = 'joomla.level';
				$row->access     = 2;
				$row->pub_access = 2;
			}
			else
			{
				// A group, or the group of the super users for a gid which Joomla 1.0 did not have.
				$row->accesstype = 'joomla.group';
				$row->access     = 0;
				$row->pub_access = self::GROUPS[$pubAccess] ?? 8;
			}
		}

		return $result;
	}

	/**
	 * Count total number of moderator columns to be exported
	 */
	public function countUserCategories_Role()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__sb_moderation AS m
			INNER JOIN #__sb_categories AS c ON c.id=m.catid
			WHERE m.userid>0");
	}

	/**
	 * Export the moderators of the categories (#__sb_moderation: the forum had no other moderators but the administrators).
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
			m.catid AS category_id,
			1 AS role
		FROM #__sb_moderation AS m
		INNER JOIN #__sb_categories AS c ON c.id=m.catid
		WHERE m.userid>0
		ORDER BY m.catid, m.userid";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * The topics: the first posts (parent 0, thread = id), and the notices of the moved topics whose topic is there.
	 */
	protected function topicFrom(string $joins = ''): string
	{
		$moved  = $this->optional('#__sb_messages', 't', 'moved');
		$tmoved = $this->optional('#__sb_messages', 'mt', 'moved');

		if ($moved === '0')
		{
			return "FROM #__sb_messages AS t
			LEFT JOIN #__sb_messages AS mt ON 0=1
			{$joins}
			WHERE t.parent=0 AND t.thread=t.id";
		}

		// The notice of a moved topic has the text catid=<category>&id=<topic>.
		return "FROM #__sb_messages AS t
			LEFT JOIN #__sb_messages_text AS st ON st.mesid=t.id AND {$moved}=1
			LEFT JOIN #__sb_messages AS mt ON {$moved}=1 AND st.message LIKE '%&id=%'
				AND mt.id=CAST(SUBSTRING_INDEX(st.message, '&id=', -1) AS UNSIGNED) AND mt.parent=0 AND {$tmoved}=0
			{$joins}
			WHERE t.parent=0 AND t.thread=t.id AND ({$moved}=0 OR mt.id IS NOT NULL)";
	}

	/**
	 * Count total number of topics to be exported
	 */
	public function countTopics()
	{
		return $this->getCount("SELECT COUNT(*) " . $this->topicFrom());
	}

	/**
	 * Export topics
	 *
	 * Returns list of topic objects containing database fields to #__kunena_topics. The notice of a moved topic is the
	 * shadow of the topic (moved_id): it has no post of its own.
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
		$firsttime = $this->unixTime('t.time');
		$lasttime  = $this->unixTime('lp.time');
		// The last post is the last one which is shown (not held for review).
		$lastpost  = "LEFT JOIN #__sb_messages AS lp ON lp.id=(SELECT MAX(l.id) FROM #__sb_messages AS l WHERE l.thread=t.id AND l.hold=0)";
		$query     = "SELECT
			t.id AS id,
			t.catid AS category_id,
			" . $this->text('#__sb_messages', 't', 'subject') . " AS subject,
			t.topic_emoticon AS icon_id,
			IF(t.locked>0, 1, 0) AS locked,
			IF(t.hold>0, 1, 0) AS hold,
			IF(t.ordering>0, 1, 0) AS ordering,
			IF(mt.id IS NULL, (SELECT COUNT(*) FROM #__sb_messages AS c WHERE c.thread=t.id), 0) AS posts,
			IFNULL(t.hits, 0) AS hits,
			IF(mt.id IS NULL, (SELECT COUNT(*) FROM #__sb_attachments AS a
				INNER JOIN #__sb_messages AS am ON am.id=a.mesid
				WHERE am.thread=t.id), 0) AS attachments,
			0 AS poll_id,
			IFNULL(mt.id, 0) AS moved_id,
			IF(mt.id IS NULL, t.id, 0) AS first_post_id,
			{$firsttime} AS first_post_time,
			t.userid AS first_post_userid,
			'' AS first_post_message,
			" . $this->text('#__sb_messages', 't', 'name') . " AS first_post_guest_name,
			IF(mt.id IS NULL, IFNULL(lp.id, t.id), 0) AS last_post_id,
			IFNULL({$lasttime}, {$firsttime}) AS last_post_time,
			IFNULL(lp.userid, t.userid) AS last_post_userid,
			'' AS last_post_message,
			IFNULL(" . $this->text('#__sb_messages', 'lp', 'name') . ", " . $this->text('#__sb_messages', 't', 'name') . ") AS last_post_guest_name,
			'' AS params
		" . $this->topicFrom($lastpost) . "
			AND t.id>{$lastkey}
		ORDER BY t.id ASC";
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
		return $this->getCount("SELECT COUNT(*) FROM #__sb_messages AS m WHERE " . $this->messageCondition('m'));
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
		$lastkey = (int) $lastkey;
		$time    = $this->unixTime('m.time');
		$query   = "SELECT
			m.id AS id,
			m.parent AS parent,
			m.thread AS thread,
			m.catid AS catid,
			" . $this->text('#__sb_messages', 'm', 'name') . " AS name,
			m.userid AS userid,
			" . $this->text('#__sb_messages', 'm', 'email') . " AS email,
			" . $this->text('#__sb_messages', 'm', 'subject') . " AS subject,
			{$time} AS time,
			m.ip AS ip,
			m.topic_emoticon AS topic_emoticon,
			IF(m.locked>0, 1, 0) AS locked,
			IF(m.hold>0, 1, 0) AS hold,
			IF(m.parent=0 AND m.ordering>0, 1, 0) AS ordering,
			IF(m.parent=0, IFNULL(m.hits, 0), 0) AS hits,
			0 AS moved,
			0 AS modified_by,
			0 AS modified_time,
			'' AS modified_reason,
			IFNULL(" . $this->text('#__sb_messages_text', 'mt', 'message') . ", '') AS message
		FROM #__sb_messages AS m
		LEFT JOIN #__sb_messages_text AS mt ON mt.mesid=m.id
		WHERE m.id>{$lastkey} AND " . $this->messageCondition('m') . "
		ORDER BY m.id ASC";
		$result  = $this->getExportData($query, 0, $limit, 'id');

		foreach ($result as &$row)
		{
			$this->parseText($row->name);
			$this->parseText($row->email);
			$this->parseText($row->subject);
			$this->parseBBCode($row->message);

			// A user who is gone keeps the name of the post: Kunena shows it as a guest.
			$row->email = filter_var($row->email, FILTER_VALIDATE_EMAIL) ? $row->email : '';
		}

		return $result;
	}

	/**
	 * Count total number of attachments to be exported
	 */
	public function countAttachments()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__sb_attachments AS a
			INNER JOIN #__sb_messages AS m ON m.id=a.mesid
			WHERE " . $this->messageCondition('m'));
	}

	/**
	 * Export attachments in messages
	 *
	 * The forum kept the absolute path of the file (of the server of then): the file is looked for by its name in the
	 * folders of the forum under the site (uploaded/images, uploaded/files). They become the legacy attachments of Kunena,
	 * which the BBCode [img] and [file] of the messages show.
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
		$query  = "SELECT
			NULL AS id,
			a.mesid AS mesid,
			m.userid AS userid,
			NULL AS hash,
			0 AS size,
			'' AS folder,
			'' AS filetype,
			" . $this->text('#__sb_attachments', 'a', 'filelocation') . " AS filename,
			'' AS filename_real,
			'' AS caption
		FROM #__sb_attachments AS a
		INNER JOIN #__sb_messages AS m ON m.id=a.mesid
		WHERE " . $this->messageCondition('m') . "
		ORDER BY a.mesid, a.filelocation";
		$result = $this->getExportData($query, $start, $limit);

		foreach ($result as &$row)
		{
			$location  = str_replace('\\', '/', self::fixText($row->filename));
			$filename  = basename($location);
			$extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

			if (preg_match('#/uploaded/(images|files)/[^/]+$#i', $location, $m))
			{
				$type = strtolower($m[1]);
			}
			else
			{
				$type = \in_array($extension, array('jpg', 'jpeg', 'png', 'gif', 'bmp'), true) ? 'images' : 'files';
			}

			$filename           = self::safePath($filename) === $filename ? $filename : '';
			$row->folder        = "legacy/{$type}";
			$row->filename      = $filename;
			$row->filename_real = $filename;
			$row->filetype      = self::MIME_TYPES[$extension] ?? ($type === 'images' ? "image/{$extension}" : 'application/octet-stream');

			if ($filename === '')
			{
				continue;
			}

			$candidates = array();

			foreach (self::COMPONENTS as $component)
			{
				$candidates[] = "components/{$component}/uploaded/{$type}/{$filename}";
			}

			$candidates[] = "images/fbfiles/{$type}/{$filename}";
			$file         = $this->findFile($candidates);

			if ($file)
			{
				$row->copypath = $file;
				$row->size     = (int) filesize($file);
			}
		}

		return $result;
	}

	/**
	 * Count total number of user profiles to be exported
	 */
	public function countUserProfile()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__sb_users AS s INNER JOIN #__users AS u ON u.id=s.userid");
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
			s.userid AS userid,
			IF(s.view='threaded', 'threaded', 'flat') AS view,
			" . $this->text('#__sb_users', 's', 'signature') . " AS signature,
			0 AS moderator,
			NULL AS banned,
			IFNULL(s.ordering, 0) AS ordering,
			IFNULL(s.posts, 0) AS posts,
			" . $this->text('#__sb_users', 's', 'avatar') . " AS avatar,
			IFNULL(" . $this->optional('#__sb_users', 's', 'karma') . ", 0) AS karma,
			IFNULL(" . $this->optional('#__sb_users', 's', 'karma_time') . ", 0) AS karma_time,
			0 AS uhits,
			'' AS personalText,
			0 AS gender,
			NULL AS birthdate,
			'' AS location,
			'' AS websitename,
			'' AS websiteurl,
			IF(s.moderator=1, 8, 0) AS `rank`,
			1 AS hideEmail,
			1 AS showOnline
		FROM #__sb_users AS s
		INNER JOIN #__users AS u ON u.id=s.userid
		WHERE s.userid>{$lastkey}
		ORDER BY s.userid ASC";
		$result  = $this->getExportData($query, 0, $limit, 'userid');

		foreach ($result as &$row)
		{
			$this->parseBBCode($row->signature);

			// The avatar is a file of the folder avatars of the forum: <file>, or gallery/<folder>/<file>.
			$avatar      = self::safePath(self::fixText($row->avatar));
			$row->avatar = '';

			if ($avatar !== '' && preg_match('#\.(jpe?g|png|gif)$#i', $avatar, $m))
			{
				$file = $this->findFile(array_map(static fn ($component) => "components/{$component}/avatars/{$avatar}", self::COMPONENTS));

				if ($file)
				{
					$row->avatar   = 'users/avatar' . (int) $row->userid . '.' . strtolower($m[1]);
					$row->copypath = $file;
				}
			}
		}

		return $result;
	}

	/**
	 * Count total number of sessions to be exported
	 */
	public function countSessions()
	{
		return $this->getCount("SELECT COUNT(*) FROM #__sb_sessions WHERE userid>0 AND lasttime>0");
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
		$time  = $this->unixTime('lasttime');
		$query = "SELECT
			userid AS userid,
			NULL AS allowed,
			{$time} AS lasttime,
			'' AS readtopics,
			{$time} AS currvisit
		FROM #__sb_sessions
		WHERE userid>0 AND lasttime>0
		ORDER BY userid";

		return $this->getExportData($query, $start, $limit);
	}

	/**
	 * Count total number of topic subscriptions to be exported
	 */
	public function countUserTopics_Subscribed()
	{
		return $this->getCount("SELECT COUNT(*) FROM (" . $this->subscriptions() . ") AS s");
	}

	/**
	 * The subscriptions of the topics which are exported, once each (the table of the forum has no unique key).
	 */
	protected function subscriptions(): string
	{
		return "SELECT DISTINCT s.userid AS user_id, s.thread AS topic_id, 1 AS subscribed
			FROM #__sb_subscriptions AS s
			INNER JOIN #__sb_messages AS t ON t.id=s.thread AND t.parent=0 AND " . $this->optional('#__sb_messages', 't', 'moved') . "=0
			WHERE s.userid>0";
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
		return $this->getExportData($this->subscriptions() . " ORDER BY topic_id, user_id", $start, $limit);
	}
}
