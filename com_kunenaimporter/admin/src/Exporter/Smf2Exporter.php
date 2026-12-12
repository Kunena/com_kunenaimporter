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
use Joomla\CMS\Log\Log;

class Smf2Exporter extends Exporter
{
	/**
	 * The addresses of the old forum, for the redirect of its links. SMF: index.php?topic=12.msg34 (a post), ?topic=12.0, ?board=3.0, ?msg=34, ?action=profile;u=5, and the queryless index.php/topic,12.0.html.
	 *
	 * @return  string[]
	 */
	public static function getRedirects(): array
	{
		return [
			'#/index\.php[?/](?:.*[&;,])?topic[=,]\d+\.msg(?<message>\d+)#',
			'#/index\.php\?(?:.*[&;])?msg=(?<message>\d+)#',
			'#/index\.php[?/](?:.*[&;])?topic[=,](?<topic>\d+)#',
			'#/index\.php[?/](?:.*[&;])?board[=,](?<category>\d+)#',
			'#/index\.php[?/](?=.*\baction[=,]profile\b)(?:.*[&;,])?u[=,](?<user>\d+)#',
		];
	}

	/** The message whose BBCode is converted, for the log and the uid of phpBB. */
	protected $post_id = null;

	protected $bbcode_id = null;

	protected $bbcode_uid = null;

	/**
	 * Extension name ([a-z0-9_], wihtout 'com_' prefix)
	 *
	 * @var string
	 */
	public $extname = 'smf2';

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = 'SMF2';

	/**
	 * External application
	 *
	 * @var bool
	 */
	public $external = true;

	/**
	 * Minimum required version
	 *
	 * @var string or null
	 */
	protected $versionmin = '2.0 RC3';

	/**
	 * Maximum accepted version
	 *
	 * @var string or null
	 */
	protected $versionmax = '2.1.999';

	protected $dbconfig = null;
	protected $config = null;

	/**
	 * The columns of the members of SMF 2.1, which moved the location, the gender and the messengers to custom profile
	 * fields and dropped the karma (null until read).
	 *
	 * @var bool|null
	 */
	protected $smf21 = null;

	/**
	 * SMF 2.1: the database has the schema of 2.1 (its version string, "2.1 RC4", does not compare well).
	 */
	protected function isSmf21(): bool
	{
		if ($this->smf21 === null)
		{
			$columns     = $this->ext_database->getTableColumns('#__members');
			$this->smf21 = !isset($columns['icq']);
		}

		return $this->smf21;
	}

	/**
	 * The IP of a message: SMF 2.1 stores it binary (VARBINARY(16)), 2.0 as text.
	 */
	protected function ipColumn(string $column): string
	{
		return $this->isSmf21() ? "INET6_NTOA({$column})" : $column;
	}

	/**
	 * Detect if component exists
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

		// Make sure that configuration file exist, but check also something else
		if (!is_file("{$path}/Settings.php")
			|| !is_file("{$path}/Sources/BoardIndex.php"))
		{
			return false;
		}

		return true;
	}

	/**
	 * Get database object
	 */
	public function getDatabase()
	{
		$config   = $this->getDBConfig();
		$database = null;

		if ($config)
		{
			$app                = Factory::getApplication();
			$option['driver']   = $app->get('dbtype');
			$option['host']     = $config['db_server'] ?? 'localhost';
			$option['port']     = !empty($config['db_port']) ? (int) $config['db_port'] : null;
			$option['user']     = $config['db_user'] ?? '';
			$option['password'] = $config['db_passwd'] ?? '';
			$option['database'] = $config['db_name'] ?? '';
			$option['prefix']   = $config['db_prefix'] ?? 'smf_';
			$database           = $this->connect($option);
		}

		return $database;
	}

	/**
	 * Get component version
	 */
	public function getVersion()
	{
		$config  = $this->getConfig();
		$version = isset($config['smfVersion']) ? $config['smfVersion']->value : '';

		return $version;
	}

	protected function &getDBConfig()
	{
		if (!$this->dbconfig)
		{
			$this->dbconfig = $this->readPhpConfig("{$this->basepath}/Settings.php");
		}

		return $this->dbconfig;
	}

	/**
	 * Remove htmlentities, addslashes etc
	 *
	 * @param string $s String
	 */
	protected function parseText(&$s)
	{
		$s = html_entity_decode((string) $s);
	}

	// BBCode patterns can be found from
	// https://github.com/phpbb/phpbb/blob/master/phpBB/includes/message_parser.php#L114-L128
	protected static $bbcodes = array(
		'code'       => array('#\[code(?:=([a-z]+))?\](.+)\[/code\]#uis', array('parseTagCode')),
		'quote'      => array('#\[quote(?:=&quot;(.*?)&quot;)?\](.+)\[/quote\]#uis', false),
		'attachment' => array('#\[attachment(?:=([a-z0-9]+))\](.*?)\[/attachment\]#uis', array('parseTagAttachment')),
		'b'          => array('#\[b\](.*?)\[/b\]#uis', false),
		'i'          => array('#\[i\](.*?)\[/i\]#uis', false),
		'ext'        => array('#\[ext(?:=(.*))?\](.*)\[/ext\]#uiU', array('parseTagUrl')),
		'url'        => array('#\[url(?:=(.*))?\](.*)\[/url\]#uiU', array('parseTagUrl')),
		'img'        => array('#\[img\](.*)\[/img\]#uiU', false),
		'size'       => array('#\[size=([\-\+]?\d+)\](.*?)\[/size\]#uis', array('parseTagSize')),
		'color'      => array('!\[color=(#[0-9a-f]{3}|#[0-9a-f]{6}|[a-z\-]+)\](.*?)\[/color\]!uis', false),
		'u'          => array('#\[u\](.*?)\[/u\]#uis', false),
		'list'       => array('#\[list(?:=(?:[a-z0-9]|disc|circle|square))?].*\[/list]#uis', false),
		'\*'         => array('#\[\*\](.*?)\[/\*\]#uis', '[li]\\1[/li]'),
		'li'         => array('#\[li\](.*?)\[/li\]#uis', false),
		'email'      => array('#\[email=?(.*?)?\](.*?)\[/email\]#uis', false),
		'flash'      => array('#\[flash=([0-9]+),([0-9]+)\](.*?)\[/flash\]#ui', false)
	);

	// HTML patterns can be found from
	// https://github.com/phpbb/phpbb/blob/master/phpBB/includes/functions.php#L3526-L3535
	protected static $bbcode_htm = array(
		array(
			'#<!\-\- e \-\-><a href="mailto:(.*?)">.*?</a><!\-\- e \-\->#u',
			'\\1'
		),
		array(
			'#<!\-\- l \-\-><a (?:class="[\w-]+" )?href="(.*?)(?:(&amp;|\?)sid=[0-9a-f]{32})?">.*?</a><!\-\- l \-\->#u',
			array(self::class, 'convertUrl')
		),
		array(
			'#<!\-\- (?:[mw]) \-\-><a (?:class="[\w-]+" )?href="(.*?)">.*?</a><!\-\- (?:[mw]) \-\->#u',
			array(self::class, 'convertUrl')
		),
		array(
			'#<!\-\- s(.*?) \-\-><img src="\{SMILIES_PATH\}\/.*? \/><!\-\- s\1 \-\->#u',
			' \\1 '
		),
		array(
			'#<!\-\- .*? \-\->#us',
			''
		),
		array(
			'#<.*?>#us',
			''
		)
	);

	public function parseTagCode(array $matches)
	{
		$type = $matches[1];
		$code = $matches[2];

		$code = str_replace('&nbsp; &nbsp;', "    ", $code);
		$code = str_replace('&nbsp;', ' ', $code);

		$code = preg_replace('#</li><li style="" class="li\d">#u', "\n", $code);

		return $type ? "[code={$type}]{$code}[/code]" : "[code]{$code}[/code]";
	}

	public function parseTagAttachment(array $matches)
	{
		if (strpos($matches[0], '<!--%20') !== false)
		{
			$matches[0] = urldecode($matches[0]);
			$matches[2] = urldecode($matches[2]);
		}

		$tag = preg_replace('#<!\-\- .*? \-\->#us', '', html_entity_decode($matches[0], ENT_COMPAT, 'UTF-8'));

		// Use bbcode_uid from the tag if it exists, otherwise assume the current post.
		$bbcode_uid = $matches[1] ? $matches[1] : $this->bbcode_uid;

		// Find out the id of the attachment defaulting on 'NA'.
		$id = preg_replace('#^<!\-\- ia(\d+) \-\->.*?<!\-\- ia\\1 \-\->$#us', '\\1', $matches[2]);

		if ($id == $matches[2])
		{
			$id = 'NA';
		}

		$filename = preg_replace('#<!\-\- .*? \-\->#us', '', $matches[2]);

		$postText = $this->post_id ? "Post {$this->post_id}:{$id} - {$tag}" : "{$tag}:{$id}";

		if (!$bbcode_uid)
		{
			Log::add("{$postText}: No bbcode_uid!", Log::WARNING, 'kunena-import');
			Factory::getApplication()->enqueueMessage("{$postText}: No bbcode_uid!");

			return htmlentities("[attachment]{$filename}[/attachment]", ENT_COMPAT, 'UTF-8');
		}

		$db    = $this->ext_database;
		$query = $db->getQuery(true);
		$query
			->select('a.attach_id AS id, a.real_filename, p.post_id, p.poster_id, p.bbcode_uid')
			->from('#__attachments AS a')
			->innerJoin('#__posts AS p ON p.post_id=a.post_msg_id')
			->order('a.attach_id DESC');

		if ($this->post_id && $bbcode_uid == $this->bbcode_uid)
		{
			// As bbcode_uid matches to the current post, use post_id.
			$query->where("p.post_id={$db->quote($this->post_id)}");
		}
		else
		{
			// External bbcode_uid, try to find it.
			$query->where("p.bbcode_uid={$db->quote($bbcode_uid)}");
		}

		$db->setQuery($query);
		$results = (array) $db->loadObjectList();

		if (isset($results[$id]))
		{
			// Attachment position exists.
			$results = array($results[$id]);
		}
		elseif (count($results) == 1)
		{
			// Post has only 1 attachment -- has to be it.
			$results = array($results[0]);
		}
		else
		{
			// By last resort try to find the attachment by name.
			foreach ($results as $key => $result)
			{
				if ($result->real_filename != $filename)
				{
					unset($results[$key]);
				}
			}
		}

		$count = count($results);

		if ($count == 0)
		{
			Log::add("{$postText}: Attachment not found.", Log::WARNING, 'kunena-import');
			Factory::getApplication()->enqueueMessage("{$postText}: Attachment not found.");
		}
		elseif ($count > 1)
		{
			Log::add("{$postText}: Too many attachments found: " . json_encode($results), Log::WARNING, 'kunena-import');
			Factory::getApplication()->enqueueMessage("{$postText}: Too many attachments found: " . json_encode($results));
		}

		$object = reset($results);
		$id     = $object ? $object->id : 0;

		if ($object && $object->real_filename != $filename)
		{
			Log::add("{$postText}: Attachment filename does not match: {$object->real_filename}", Log::WARNING, 'kunena-import');
			Factory::getApplication()->enqueueMessage("{$postText}: Attachment filename does not match: {$object->real_filename}");
		};

		return htmlentities($id ? "[attachment={$id}]{$filename}[/attachment]" : "[attachment]{$filename}[/attachment]", ENT_COMPAT, 'UTF-8');
	}

	public function parseTagUrl(array $matches)
	{
		$url = $matches[1];
		if (!$url || $url == $matches[2])
		{
			$url  = $matches[2];
			$text = '';
		}
		else
		{
			$text = $matches[2];
		}

		$url = self::convertUrl($url);

		return trim($text) ? "[url={$url}]{$text}[/url]" : "[url]{$url}[/url]";
	}

	public static function convertUrl($url)
	{
		if (is_array($url))
		{
			$url = $url[1];
		}

		return $url;
	}

	public function parseTagSize(array $matches)
	{
		$oldsize = $matches[1];
		$size    = 1;

		if ($oldsize >= 50)
		{
			$size++;
		}

		if ($oldsize >= 80)
		{
			$size++;
		}

		if ($oldsize >= 130)
		{
			$size++;
		}

		if ($oldsize >= 180)
		{
			$size++;
		}

		if ($oldsize >= 230)
		{
			$size++;
		}

		$content = $matches[2];

		return "[size={$size}]{$content}[/size]";
	}

	/**
	 * Convert BBCode to Kunena BBCode
	 *
	 * @param string $s String
	 */
	protected function parseBBCode(&$s, $id = null, $uid = null)
	{
		ob_start();

		$this->post_id    = $id;
		$this->bbcode_uid = $uid;

		if (strpos($s, '[') !== false && strpos($s, ']') !== false)
		{
			// The attachments in the text of SMF 2.1: [attach id=12 width=300]name[/attach] or [attach]12[/attach]; Kunena keeps
			// the ids of the attachments.
			$s = preg_replace_callback(
				'#\[attach(?:\s+[^\]]*?\bid=(\d+)[^\]]*)?\](.*?)\[/attach\]#is',
				static fn (array $m): string => $m[1] !== ''
					? "[attachment={$m[1]}]" . trim($m[2]) . '[/attachment]'
					: (ctype_digit(trim($m[2])) ? '[attachment=' . trim($m[2]) . '][/attachment]' : $m[0]),
				$s
			);

			// Handle special case for attachments (we need bbcode_uid).
			$s = preg_replace('#\[attachment(=(?:.*))?:([0-9a-z]{8,8})]#uiU', '[attachment=\\2]', $s);
			$s = preg_replace('#\[\/attachment:([0-9a-z]{8,8})]#uiU', '[/attachment]', $s);

			// Remove BBCode UIDs.
			$list = implode('|', array_keys(self::$bbcodes));
			$s    = preg_replace('#\[(/?(' . $list . ')(=(.*))?):(\w:)?([0-9a-z]{8,8})]#uiU', '[\\1]', $s);

			// Go through all the BBCodes and replace if needed.
			foreach (self::$bbcodes as $array)
			{
				list($regexp, $replace) = $array;

				if ($replace === false)
				{
					continue;
				}

				if (is_array($replace))
				{
					$s = preg_replace_callback($regexp, array($this, $replace[0]), $s);
				}
				else
				{
					$s = preg_replace($regexp, $replace, $s);
				}
			}
		}

		// Go through inline links, email addresses and smileys (must be done before BBCode).
		if (strpos($s, '<') !== false && strpos($s, '>') !== false)
		{
			// Convert newlines.
			$s = str_replace('<br />', "\n", $s);

			// Go through all the HTML and replace or remove it.
			foreach (self::$bbcode_htm as $array)
			{
				list($regexp, $replace) = $array;

				if (is_array($replace))
				{
					$s = preg_replace_callback($regexp, $replace, $s);
				}
				else
				{
					$s = preg_replace($regexp, $replace, $s);
				}
			}
		}

		$s = html_entity_decode(str_replace('&nbsp;', ' ', $s), ENT_COMPAT | ENT_HTML401, 'UTF-8');

		// Output of the conversion (a notice of a regular expression) is logged: the import goes on.
		$output = ob_get_clean();

		if ($output)
		{
			Log::add('Kunena Importer: BBCode conversion: ' . strip_tags($output), Log::WARNING, 'kunena-import');
		}

		$this->bbcode_id = $this->bbcode_uid = null;
	}

	public function &getConfig()
	{
		if (empty($this->config))
		{
			$query = "SELECT variable, value FROM #__settings";
			$this->ext_database->setQuery($query);
			$this->config = $this->ext_database->loadObjectList('variable');
		}

		return $this->config;
	}

	public function countConfig()
	{
		return 1;
	}

	public function &exportConfig($start = 0, $limit = 0)
	{
		$config = array();

		if ($start)
		{
			return $config;
		}

		$dbconfig = $this->getDBConfig();
		$query    = "SELECT variable, value FROM #__settings";
		$this->ext_database->setQuery($query);
		$result = $this->ext_database->loadObjectList('variable');

		$config['id'] = 1;

		$config['board_title']     = $dbconfig['mbname'] ?? '';
		$config['email']           = $dbconfig['webmaster_email'] ?? '';
		$config['board_offline']   = !empty($dbconfig['maintenance']);
		$config['board_ofset']     = isset($result['time_offset']) ? $result['time_offset']->value : 0; // + default_timezone
		$config['offline_message'] = '<h1>' . htmlspecialchars((string) ($dbconfig['mtitle'] ?? ''), ENT_QUOTES, 'UTF-8') . '</h1><p>'
			. htmlspecialchars((string) ($dbconfig['mmessage'] ?? ''), ENT_QUOTES, 'UTF-8') . '</p>';
		// $config['enablerss'] = null;
		// $config['enablepdf'] = null;
		// $config['threads_per_page'] = null;
		// $config['messages_per_page'] = null;
		// $config['messages_per_page_search'] = null;
		// $config['showhistory'] = null;
		// $config['historylimit'] = null;
		// $config['shownew'] = null;
		// $config['jmambot'] = null;
		// $config['disemoticons'] = null;
		// $config['template'] = null;
		// $config['showannouncement'] = null;
		// $config['avataroncat'] = null;
		// $config['catimagepath'] = null;
		// $config['showchildcaticon'] = null;
		// $config['annmodid'] = null;
		// $config['rtewidth'] = null;
		// $config['rteheight'] = null;
		// $config['enableforumjump'] = null;
		// $config['reportmsg'] = null;
		// $config['username'] = null;
		// $config['askemail'] = null;
		// $config['showemail'] = null;
		// $config['showuserstats'] = null;
		// $config['showkarma'] = null;
		// $config['useredit'] = null;
		// $config['useredittime'] = null;
		// $config['useredittimegrace'] = null;
		// $config['editmarkup'] = null;
		// $config['allowsubscriptions'] = null;
		// $config['subscriptionschecked'] = null;
		// $config['allowfavorites'] = null;
		// $config['maxsubject'] = null;
		// $config['maxsig'] = null;
		// $config['regonly'] = null;
		// $config['changename'] = null;
		// $config['pubwrite'] = null;
		// $config['floodprotection'] = null;
		// $config['mailmod'] = null;
		// $config['mailadmin'] = null;
		// $config['captcha'] = null;
		// $config['mailfull'] = null;
		// $config['allowavatar'] = null;
		// $config['allowavatarupload'] = null;
		// $config['allowavatargallery'] = null;
		// $config['avatarquality'] = null;
		// $config['avatarsize'] = null;
		$config['allowimageupload'] = $result['attachmentEnable']->value;
		// $config['allowimageregupload'] = null;
		$config['imageheight']     = $result['max_image_height']->value;
		$config['imagewidth']      = $result['max_image_width']->value;
		$config['imagesize']       = $result['attachmentSizeLimit']->value;
		$config['allowfileupload'] = $result['attachmentEnable']->value;
		// $config['allowfileregupload'] = null;
		// $config['filetypes'] = null;
		$config['filesize'] = $result['attachmentSizeLimit']->value;
		// $config['showranking'] = null;
		// $config['rankimages'] = null;
		// $config['avatar_src'] = null;
		// $config['pm_component'] = null;
		// $config['discussbot'] = null;
		// $config['userlist_rows'] = null;
		// $config['userlist_online'] = null;
		// $config['userlist_avatar'] = null;
		// $config['userlist_name'] = null;
		// $config['userlist_username'] = null;
		// $config['userlist_posts'] = null;
		// $config['userlist_karma'] = null;
		// $config['userlist_email'] = null;
		// $config['userlist_usertype'] = null;
		// $config['userlist_joindate'] = null;
		// $config['userlist_lastvisitdate'] = null;
		// $config['userlist_userhits'] = null;
		// $config['latestcategory'] = null;
		// $config['showstats'] = null;
		$config['showwhoisonline'] = $result['who_enabled']->value;
		// $config['showgenstats'] = null;
		// $config['showpopuserstats'] = null;
		// $config['popusercount'] = null;
		// $config['showpopsubjectstats'] = null;
		// $config['popsubjectcount'] = null;
		// $config['usernamechange'] = null;
		// $config['rules_infb'] = null;
		// $config['rules_cid'] = null;
		// $config['help_infb'] = null;
		// $config['help_cid'] = null;
		// $config['showspoilertag'] = null;
		// $config['showvideotag'] = null;
		// $config['showebaytag'] = null;
		// $config['trimlongurls'] = null;
		// $config['trimlongurlsfront'] = null;
		// $config['trimlongurlsback'] = null;
		// $config['autoembedyoutube'] = null;
		// $config['autoembedebay'] = null;
		// $config['ebaylanguagecode'] = null;
		// $config['fbsessiontimeout'] = null;
		// $config['highlightcode'] = null;
		// $config['rss_type'] = null;
		// $config['rss_timelimit'] = null;
		// $config['rss_limit'] = null;
		// $config['rss_included_categories'] = null;
		// $config['rss_excluded_categories'] = null;
		// $config['rss_specification'] = null;
		// $config['rss_allow_html'] = null;
		// $config['rss_author_format'] = null;
		// $config['rss_author_in_title'] = null;
		// $config['rss_word_count'] = null;
		// $config['rss_old_titles'] = null;
		// $config['rss_cache'] = null;
		// $config['fbdefaultpage'] = null;
		// $config['default_sort'] = null;
		// $config['alphauserpointsnumchars'] = null;
		// $config['sef'] = null;
		// $config['sefcats'] = null;
		// $config['sefutf8'] = null;
		// $config['showimgforguest'] = null;
		// $config['showfileforguest'] = null;
		// $config['pollnboptions'] = null;
		// $config['pollallowvoteone'] = null;
		// $config['pollenabled'] = null;
		// $config['poppollscount'] = null;
		// $config['showpoppollstats'] = null;
		// $config['polltimebtvotes'] = null;
		// $config['pollnbvotesbyuser'] = null;
		// $config['pollresultsuserslist'] = null;
		// $config['maxpersotext'] = null;
		// $config['ordering_system'] = null;
		// $config['post_dateformat'] = null;
		// $config['post_dateformat_hover'] = null;
		// $config['hide_ip'] = null;
		// $config['js_actstr_integration'] = null;
		// $config['imagetypes'] = null;
		// $config['checkmimetypes'] = null;
		// $config['imagemimetypes'] = null;
		// $config['imagequality'] = null;
		$config['thumbheight'] = $result['attachmentThumbHeight']->value;
		$config['thumbwidth']  = $result['attachmentThumbWidth']->value;
		// $config['hideuserprofileinfo'] = null;
		// $config['integration_access'] = null;
		// $config['integration_login'] = null;
		// $config['integration_avatar'] = null;
		// $config['integration_profile'] = null;
		// $config['integration_private'] = null;
		// $config['integration_activity'] = null;
		// $config['boxghostmessage'] = null;
		// $config['userdeletetmessage'] = null;
		// $config['latestcategory_in'] = null;
		// $config['topicicons'] = null;
		// $config['onlineusers'] = null;
		// $config['debug'] = null;
		// $config['catsautosubscribed'] = null;
		// $config['showbannedreason'] = null;
		// $config['version_check'] = null;
		// $config['showthankyou'] = null;
		// $config['showpopthankyoustats'] = null;
		// $config['popthankscount'] = null;
		// $config['mod_see_deleted'] = null;
		// $config['bbcode_img_secure'] = null;
		// $config['listcat_show_moderators'] = null;
		// $config['lightbox'] = null;
		// $config['activity_limit'] = null;
		// $config['show_list_time'] = null;
		// $config['show_session_type'] = null;
		// $config['show_session_starttime'] = null;
		// $config['userlist_allowed'] = null;
		// $config['userlist_count_users'] = null;
		// $config['enable_threaded_layouts'] = null;
		// $config['category_subscriptions'] = null;
		// $config['topic_subscriptions'] = null;
		// $config['pubprofile'] = null;
		// $config['thankyou_max'] = null;
		$result = array('1' => $config);

		return $result;
	}

	public function countCategories()
	{
		static $count = false;

		if ($count === false)
		{
			$query = "SELECT COUNT(*) FROM #__categories";
			$count = $this->getCount($query);
			$query = "SELECT COUNT(*) FROM #__boards";
			$count += $this->getCount($query);
		}

		return $count;
	}

	public function &exportCategories($start = 0, $limit = 0)
	{
		$query = "SELECT MAX(id_board) FROM #__boards";
		$this->ext_database->setQuery($query);
		$maxboard = (int) $this->ext_database->loadResult();
		$query    = "(SELECT
			id_board AS id,
			IF(id_parent,id_parent,id_cat+{$maxboard}) AS parent_id,
			name AS name,
			0 AS locked,
			NULL AS moderators,
			1 AS access,
			1 AS pub_access,
			1 AS pub_recurse,
			0 AS admin_access,
			1 AS admin_recurse,
			board_order AS ordering,
			0 AS future2,
			1 AS published,
			0 AS checked_out,
			'0000-00-00 00:00:00' AS checked_out_time,
			0 AS review,
			0 AS allow_anonymous,
			0 as post_anonymous,
			0 AS hits,
			description AS description,
			'' AS headerdesc,
			'' AS class_sfx,
			0 AS allow_polls,
			num_posts AS numPosts,
			num_topics AS numTopics
		FROM #__boards ORDER BY id)
		UNION ALL
		(SELECT
			id_cat+{$maxboard} AS id,
			0 AS parent_id,
			name AS name,
			0 AS locked,
			NULL AS moderators,
			1 AS access,
			1 AS pub_access,
			1 AS pub_recurse,
			0 AS admin_access,
			1 AS admin_recurse,
			cat_order AS ordering,
			0 AS future2,
			1 AS published,
			0 AS checked_out,
			'0000-00-00 00:00:00' AS checked_out_time,
			0 AS review,
			0 AS allow_anonymous,
			0 as post_anonymous,
			0 AS hits,
			'' AS description,
			'' AS headerdesc,
			'' AS class_sfx,
			0 AS allow_polls,
			0 AS numPosts,
			0 AS numTopics
		FROM #__categories ORDER BY id)";
		$result   = $this->getExportData($query, $start, $limit, 'id');

		foreach ($result as &$row)
		{
			$row->name        = $this->prep($row->name);
			$row->description = $this->prep($row->description);
		}

		return $result;
	}

	/**
	 * Count total number of topics to be exported
	 */
	public function countTopics()
	{
		$query = "SELECT COUNT(*) FROM #__topics";
		$count = $this->getCount($query);

		return $count;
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
	public function &exportTopics($start = 0, $limit = 0)
	{
		// One row for each topic, with its first and its last message.
		$query  = "SELECT
			t.id_topic AS id,
			t.id_board AS category_id,
			m.subject AS subject,
			0 AS icon_id,
			t.locked AS locked,
			IF(t.approved=1,0,1) AS hold,
			t.is_sticky AS ordering,
			t.num_replies+1 AS posts,
			t.num_views AS hits,
			0 AS attachments,
			t.id_poll AS poll_id,
			0 AS moved_id,
			t.id_first_msg AS first_post_id,
			m.poster_time AS first_post_time,
			m.id_member AS first_post_userid,
			m.body AS first_post_message,
			IF(m.id_member=0, m.poster_name, '') AS first_post_guest_name,
			t.id_last_msg AS last_post_id,
			l.poster_time AS last_post_time,
			l.id_member AS last_post_userid,
			l.body AS last_post_message,
			IF(l.id_member=0, l.poster_name, '') AS last_post_guest_name,
			'' AS params
		FROM #__topics AS t
		INNER JOIN #__messages AS m ON m.id_msg = t.id_first_msg
		LEFT JOIN #__messages AS l ON l.id_msg = t.id_last_msg
		ORDER BY t.id_topic";
		$result = $this->getExportData($query, $start, $limit, 'id');

		foreach ($result as &$row)
		{
			$row->subject               = $this->prep($row->subject);
			$row->first_post_guest_name = $this->prep($row->first_post_guest_name);
			$row->last_post_guest_name  = $this->prep($row->last_post_guest_name);
			$row->first_post_message    = $this->prep($row->first_post_message);
			$row->last_post_message     = $this->prep($row->last_post_message);
		}

		return $result;
	}

	public function countMessages()
	{
		$query = "SELECT COUNT(*) FROM #__messages";

		return $this->getCount($query);
	}

	public function &exportMessages($start = 0, $limit = 0)
	{
		$query  = "SELECT
			m.id_msg AS id,
			IF(m.id_msg=t.id_first_msg,0,t.id_first_msg) AS parent,
			t.id_first_msg AS thread,
			t.id_board AS catid,
			IF(m.poster_name != '', m.poster_name, u.member_name) AS name,
			m.id_member AS userid,
			m.poster_email AS email,
			m.subject AS subject,
			m.poster_time AS time,
			{$this->ipColumn('m.poster_ip')} AS ip,
			0 AS topic_emoticon,
			IF(m.id_msg=t.id_first_msg,locked,0) AS locked,
			IF(m.approved=1,0,1) AS hold,
			IF(m.id_msg=t.id_first_msg,t.is_sticky,0) AS ordering,
			t.num_views AS hits,
			0 AS moved,
			IF(m.modified_time>0,m.id_msg_modified,0) AS modified_by,
			m.modified_time AS modified_time,
			'' AS modified_reason,
			m.body AS message
		FROM #__messages AS m
		LEFT JOIN #__topics AS t ON m.id_topic = t.id_topic
		LEFT JOIN #__members AS u ON m.id_member = u.id_member
		ORDER BY m.id_msg";
		$result = $this->getExportData($query, $start, $limit, 'id');

		foreach ($result as &$row)
		{
			$row->subject = $this->prep($row->subject);
			$row->message = $this->prep($row->message);
		}

		return $result;
	}

	public function countSessions()
	{
		$query = "SELECT COUNT(*) FROM #__members WHERE last_login>0";

		return $this->getCount($query);
	}

	public function &exportSessions($start = 0, $limit = 0)
	{
		$query  = "SELECT
			id_member AS userid,
			NULL AS allowed,
			last_login AS lasttime,
			'' AS readtopics,
			last_login AS currvisit
		FROM #__members
		WHERE last_login>0";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	public function countSubscriptions()
	{
		$query = "SELECT COUNT(*) FROM #__log_notify";

		return $this->getCount($query);
	}

	public function &exportSubscriptions($start = 0, $limit = 0)
	{
		$query  = "SELECT
			t.id_first_msg AS thread,
			s.id_member AS userid,
			0 AS future1
		FROM #__log_notify AS s
		INNER JOIN #__topics AS t ON s.id_topic=t.id_topic";
		$result = $this->getExportData($query, $start, $limit);

		return $result;
	}

	public function countUserProfile()
	{
		$query = "SELECT COUNT(*) FROM #__members";

		return $this->getCount($query);
	}

	public function &exportUserProfile($start = 0, $limit = 0)
	{
		if ($this->isSmf21())
		{
			// SMF 2.1: the custom profile fields of the default theme, and no karma nor hidden email.
			$fields = "0 AS karma,
			gender.value AS gender,
			location.value AS location,
			icq.value AS ICQ,
			NULL AS AIM,
			NULL AS YIM,
			NULL AS MSN,
			NULL AS microsoft,
			skype.value AS SKYPE,
			0 AS hideEmail,";
			$joins  = '';

			foreach (['gender' => 'cust_gender', 'location' => 'cust_loca', 'icq' => 'cust_icq', 'skype' => 'cust_skype'] as $alias => $variable)
			{
				$joins .= " LEFT JOIN #__themes AS {$alias} ON {$alias}.id_member = u.id_member AND {$alias}.id_theme = 1"
					. " AND {$alias}.variable = '{$variable}'";
			}
		}
		else
		{
			$fields = "(karma_good-karma_bad) AS karma,
			u.gender AS gender,
			u.location AS location,
			u.icq AS ICQ,
			u.aim AS AIM,
			u.yim AS YIM,
			u.msn AS MSN,
			u.msn AS microsoft,
			NULL AS SKYPE,
			hide_email AS hideEmail,";
			$joins  = '';
		}

		$query  = "SELECT
			u.id_member AS userid,
			'flat' AS view,
			u.signature AS signature,
			0 AS moderator,
			NULL AS banned,
			0 AS ordering,
			u.posts AS posts,
			avatar AS avatar,
			{$fields}
			0 AS karma_time,
			1 AS group_id,
			0 AS uhits,
			u.personal_text AS personalText,
			u.birthdate AS birthdate,
			NULL AS TWITTER,
			NULL AS FACEBOOK,
			NULL AS GTALK,
			NULL AS MYSPACE,
			NULL AS LINKEDIN,
			NULL AS DELICIOUS,
			NULL AS FRIENDFEED,
			NULL AS DIGG,
			NULL AS BLOGSPOT,
			NULL AS FLICKR,
			NULL AS BEBO,
			u.website_title AS websitename,
			u.website_url AS websiteurl,
			0 AS `rank`,
			show_online AS showOnline
		FROM #__members AS u{$joins}
		ORDER BY u.id_member";
		$result = $this->getExportData($query, $start, $limit, 'userid');

		$config = $this->getConfig();

		if (!empty($config['custom_avatar_enabled']->value))
		{
			$avatar_path = $config['custom_avatar_dir']->value;
		}
		elseif (!empty($config['currentAttachmentUploadDir']->value))
		{
			$avatar_path = $config['custom_avatar_dir']->value;
		}

		foreach ($result as &$row)
		{
			if ($row->avatar)
			{
				if (preg_match('#^https?://#i', $row->avatar))
				{
					// URLs are not supported
					$row->avatar = '';
				}
				else
				{
					// Gallery
					$row->avatar = "gallery/{$row->avatar}";
				}
			}

			// Convert bbcode in signature
			$row->signature = $this->prep($row->signature);
			$row->location  = $this->prep($row->location);

			// SMF 2.1 stores the option of the field: {gender_1} is male, {gender_2} female (the same numbers as Kunena).
			if (\is_string($row->gender) && preg_match('#^\{gender_(\d)\}$#', $row->gender, $gender))
			{
				$row->gender = (int) $gender[1];
			}

			$row->gender = (int) $row->gender;
		}

		return $result;
	}

	public function countUsers()
	{
		$query = "SELECT COUNT(*) FROM #__members";

		return $this->getCount($query);
	}

	public function &exportUsers($start = 0, $limit = 0)
	{
		$query  = "SELECT
			u.id_member AS extid,
			u.member_name AS extusername,
			u.real_name AS name,
			u.member_name AS username,
			u.email_address AS email,
			CONCAT('smf2::', u.password_salt,':',u.passwd) AS password,
			'Registered' AS usertype,
			IF(is_activated>0,0,1) AS block,
			FROM_UNIXTIME(u.date_registered) AS registerDate,
			IF(u.last_login>0, FROM_UNIXTIME(u.last_login), '0000-00-00 00:00:00') AS lastvisitDate,
			NULL AS params
		FROM #__members AS u
		ORDER BY u.id_member";
		$result = $this->getExportData($query, $start, $limit, 'extid');

		foreach ($result as &$row)
		{
			$row->name     = html_entity_decode($row->name);
			$row->username = html_entity_decode($row->username);
		}

		return $result;
	}

	public function countAttachments()
	{
		// Attachments of messages only: the table has the avatars and the thumbnails too.
		$query = "SELECT COUNT(*) FROM #__attachments WHERE id_msg > 0 AND attachment_type = 0";

		return $this->getCount($query);
	}

	public function &exportAttachments($start = 0, $limit = 0, $lastkey = 0)
	{
		$lastkey = (int) $lastkey;
		$query   = "SELECT
			a.id_attach AS id,
			a.id_msg AS mesid,
			m.id_member AS userid,
			a.file_hash AS filehash,
			a.size AS size,
			a.id_folder AS folder,
			IF(LENGTH(a.mime_type)>0,a.mime_type,a.fileext) AS filetype,
			a.filename AS filename_real,
			a.id_thumb
		FROM #__attachments AS a
		LEFT JOIN #__messages AS m ON m.id_msg = a.id_msg
		WHERE a.id_msg > 0 AND a.attachment_type = 0 AND a.id_attach > {$lastkey}
		ORDER BY a.id_attach";
		$result  = $this->getExportData($query, 0, $limit, 'id');
		$dirs    = $this->getAttachmentDirs();

		foreach ($result as $row)
		{
			$dir = $dirs[(int) $row->folder] ?? reset($dirs);

			// SMF 2.0 keeps a file as id_hash, SMF 2.1 as id_hash.dat.
			$row->copypath = '';

			foreach (["{$row->id}_{$row->filehash}.dat", "{$row->id}_{$row->filehash}"] as $name)
			{
				if ($dir && $row->filehash && is_file("{$dir}/{$name}"))
				{
					$row->copypath = "{$dir}/{$name}";
					break;
				}
			}

			// The name in Kunena is unique in the folder: two attachments can have the same name.
			$this->parseText($row->filename_real);
			$row->filename = $row->id . '_' . preg_replace('/[^\w.\-]+/u', '_', (string) $row->filename_real);
			$row->folder   = 'smf2/' . (int) $row->folder;
			$row->hash     = null;
		}

		return $result;
	}

	/**
	 * The folders of the attachments of SMF by their id: one folder (a path), or several (serialized in SMF 2.0, JSON in 2.1).
	 *
	 * @return  array<int, string>
	 */
	protected function getAttachmentDirs()
	{
		$config = $this->getConfig();
		$value  = isset($config['attachmentUploadDir']) ? (string) $config['attachmentUploadDir']->value : '';

		if ($value === '')
		{
			return array();
		}

		$dirs = json_decode($value, true);

		if (!is_array($dirs) && str_starts_with($value, 'a:'))
		{
			$dirs = @unserialize($value, array('allowed_classes' => false));
		}

		if (!is_array($dirs))
		{
			$dirs = array(1 => $value);
		}

		$basepath = $this->basepath;

		// A folder which is not absolute is in the folder of SMF.
		return array_map(static function ($dir) use ($basepath) {
			$dir = rtrim((string) $dir, '/\\');

			return preg_match('#^([a-zA-Z]:)?[/\\\\]#', $dir) ? $dir : "{$basepath}/{$dir}";
		}, $dirs);
	}


	public function mapJoomlaUser($joomlauser)
	{
		$query = "SELECT id_member
			FROM #__members WHERE member_name={$this->ext_database->Quote($joomlauser->username)}";

		$this->ext_database->setQuery($query);
		$result = intval($this->ext_database->loadResult());

		return $result;
	}

	protected function &getAvatarGalleries()
	{
		static $galleries = false;

		if ($galleries === false)
		{
			$config    = $this->getConfig();
			$path      = $config['avatar_directory']->value;
			$galleries = array();
			$folders   = $this->folders($path);

			foreach ($folders as $folder)
			{
				$galleries[$folder] = "{$path}/{$folder}";
			}
		}

		return $galleries;
	}

	public function countAvatarGalleries()
	{
		return count($this->getAvatarGalleries());
	}

	public function &exportAvatarGalleries($start = 0, $limit = 0)
	{
		$galleries = array_slice($this->getAvatarGalleries(), $start, $limit);

		return $galleries;
	}

	protected function prep($s)
	{
		$s = html_entity_decode((string) $s, ENT_COMPAT, 'UTF-8');
		$s = preg_replace("/\r/", '', $s);
		$s = preg_replace("/\n/", '', $s);
		$s = preg_replace('/<br \/>/', "\n", $s);
		$s = preg_replace('/\[s\]/', "[strike]", $s);
		$s = preg_replace('/\[\/s\]/', "[/strike]", $s);

		// The quote of SMF, [quote author=Name link=msg=1 date=2], in the form of Kunena: [quote="Name post=1"]. The messages keep
		// their id, so the link to the quoted message stays.
		$s = preg_replace_callback(
			'#\[quote\s+author=(.*?)(?:\s+link=(?:topic=\d+\.)?msg(?:=|\#msg)?(\d+))?(?:\s+date=\d+)?\]#iu',
			static fn (array $m): string => '[quote="' . trim($m[1], " \"") . (empty($m[2]) ? '' : ' post=' . $m[2]) . '"]',
			$s
		);

		return $s;
	}
}
