<?php
/**
 * Kunena Importer component
 *
 * @package       Kunena.com_kunenaimporter
 *
 * @copyright (C) 2008 - 2016 Kunena Team. All rights reserved.
 * @license       http://www.gnu.org/copyleft/gpl.html GNU/GPL
 * @link          http://www.kunena.org
 **/
defined('_JEXEC') or die();

require_once __DIR__ . '/base.php';

class KunenaimporterExportSmf2 extends KunenaimporterExportBase
{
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
	protected $versionmax = '2.0.999';

	protected $dbconfig = null;
	protected $config = null;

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
		if (!JFile::exists("{$path}/Settings.php")
			|| !JFile::exists("{$path}/Sources/BoardIndex.php"))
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
			$app                = JFactory::getApplication();
			$option['driver']   = $app->getCfg('dbtype');
			$option['host']     = $config['db_server'];
			$option['user']     = $config['db_user'];
			$option['password'] = $config['db_passwd'];
			$option['database'] = $config['db_name'];
			$option['prefix']   = $config['db_prefix'];
			$database           = JDatabase::getInstance($option);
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
			require "{$this->basepath}/Settings.php";
			$this->dbconfig = get_defined_vars();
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
		$s = html_entity_decode($s);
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
			array('KunenaimporterExportPhpbb3', 'convertUrl')
		),
		array(
			'#<!\-\- (?:[mw]) \-\-><a (?:class="[\w-]+" )?href="(.*?)">.*?</a><!\-\- (?:[mw]) \-\->#u',
			array('KunenaimporterExportPhpbb3', 'convertUrl')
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
			JLog::add("{$postText}: No bbcode_uid!", JLog::WARNING, 'kunena-import');
			JFactory::getApplication()->enqueueMessage("{$postText}: No bbcode_uid!");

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
			JLog::add("{$postText}: Attachment not found.", JLog::WARNING, 'kunena-import');
			JFactory::getApplication()->enqueueMessage("{$postText}: Attachment not found.");
		}
		elseif ($count > 1)
		{
			JLog::add("{$postText}: Too many attachments found: " . json_encode($results), JLog::WARNING, 'kunena-import');
			JFactory::getApplication()->enqueueMessage("{$postText}: Too many attachments found: " . json_encode($results));
		}

		$object = reset($results);
		$id     = $object ? $object->id : 0;

		if ($object && $object->real_filename != $filename)
		{
			JLog::add("{$postText}: Attachment filename does not match: {$object->real_filename}", JLog::WARNING, 'kunena-import');
			JFactory::getApplication()->enqueueMessage("{$postText}: Attachment filename does not match: {$object->real_filename}");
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

	public function convertUrl($url)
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

		// Die if there's a bug in the code.
		$output = ob_get_clean();

		if ($output)
		{
			die($output);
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

		$config['board_title']     = $dbconfig['mbname'];
		$config['email']           = $dbconfig['webmaster_email'];
		$config['board_offline']   = (bool) $dbconfig['maintenance'];
		$config['board_ofset']     = $result['time_offset']->value; // + default_timezone
		$config['offline_message'] = "<h1>{$dbconfig['mmessage']}</h1><p>{$dbconfig['mmessage']}</p>";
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
		$query  = "SELECT
		t.id_topic AS id,
		t.id_board AS category_id,
		m.subject AS subject,
		0 AS icon_id,
		0 AS locked,
		0 AS hold,
		0 AS ordering,
		num_replies AS posts,
		num_views AS hits,
		0 AS attachments,
		id_poll AS poll_id,
		0 AS moved_id,
		id_first_msg AS first_post_id,
		m.poster_time AS first_post_time,
		0 AS first_post_userid,
		t.id_first_msg AS first_post_message,
		'' AS first_post_guest_name,
		id_last_msg AS last_post_id,
		0 AS last_post_time,
		0 AS last_post_userid,
		t.id_last_msg AS last_post_message,
		'' AS last_post_guest_name,
		'' AS params
		FROM #__messages AS m
		LEFT JOIN #__topics AS t ON m.id_topic = t.id_topic";
		$result = $this->getExportData($query, $start, $limit);
		foreach ($result as $key => &$row)
		{
			$this->parseText($row->subject);
			$this->parseText($row->first_post_guest_name);
			$this->parseText($row->last_post_guest_name);
			$this->parseBBCode($row->first_post_message);
			$this->parseBBCode($row->last_post_message);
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
			IF(m.poster_name, m.poster_name, u.member_name) AS name,
			m.id_member AS userid,
			m.poster_email AS email,
			m.subject AS subject,
			m.poster_time AS time,
			m.poster_ip AS ip,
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
		$query  = "SELECT
			u.id_member AS userid,
			'flat' AS view,
			u.signature AS signature,
			0 AS moderator,
			NULL AS banned,
			0 AS ordering,
			u.posts AS posts,
			avatar AS avatar,
			(karma_good-karma_bad) AS karma,
			0 AS karma_time,
			1 AS group_id,
			0 AS uhits,
			u.personal_text AS personalText,
			u.gender AS gender,
			u.birthdate AS birthdate,
			u.location AS location,
			u.icq AS ICQ,
			u.aim AS AIM,
			u.yim AS YIM,
			u.msn AS MSN,
			u.msn AS microsoft,
			NULL AS SKYPE,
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
			0 AS rank,
			hide_email AS hideEmail,
			show_online AS showOnline
		FROM #__members AS u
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
				if (stristr($row->avatar, 'http://'))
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
		$query = "SELECT COUNT(*) FROM #__attachments";

		return $this->getCount($query);
	}

	public function &exportAttachments($start = 0, $limit = 0, $path = null) {
		$query = "SELECT
			id_attach AS id,
			id_msg AS mesid,
			id_member AS userid,
			file_hash AS hash,
			size AS size,
			id_folder AS folder,
			IF(LENGTH(mime_type)>0,mime_type,fileext) AS filetype,
			filename AS filename
		FROM #__attachments";
		$result = $this->getExportData($query, $start, $limit, 'id');
		foreach($result as &$row) {
			$row->folder = 'smf2/'.$row->folder;
			$row->copypath = KunenaFactory::getConfig()->attachmentUploadDir;
		}
		return $result;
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
			$folders   = JFolder::folders($path);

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
		$s = html_entity_decode($s, ENT_COMPAT, 'UTF-8');
		$s = preg_replace("/\r/", '', $s);
		$s = preg_replace("/\n/", '', $s);
		$s = preg_replace('/<br \/>/', "\n", $s);
		$s = preg_replace('/\[s\]/', "[strike]", $s);
		$s = preg_replace('/\[\/s\]/', "[/strike]", $s);

		return $s;
	}
}
if (!function_exists('utf8_clean_string'))
{
	/**
	 * This function is used to generate a "clean" version of a string.
	 * Clean means that it is a case insensitive form (case folding) and that it is normalized (NFC).
	 * Additionally a homographs of one character are transformed into one specific character (preferably ASCII
	 * if it is an ASCII character).
	 *
	 * Please be aware that if you change something within this function or within
	 * functions used here you need to rebuild/update the username_clean column in the users table. And all other
	 * columns that store a clean string otherwise you will break this functionality.
	 *
	 * @param    string $text An unclean string, mabye user input (has to be valid UTF-8!)
	 *
	 * @return    string            Cleaned up version of the input string
	 */
	function utf8_clean_string($text)
	{
		global $phpbb_root_path, $phpEx;

		static $homographs = array();

		if (empty($homographs))
		{
			$homographs = include($phpbb_root_path . 'includes/utf/data/confusables.' . $phpEx);
		}

		$text = utf8_case_fold_nfkc($text);
		$text = strtr($text, $homographs);
		// Other control characters
		$text = preg_replace('#(?:[\x00-\x1F\x7F]+|(?:\xC2[\x80-\x9F])+)#', '', $text);

		// we can use trim here as all the other space characters should have been turned
		// into normal ASCII spaces by now
		return trim($text);
	}
}

if (!function_exists('utf8_case_fold_nfkc'))
{
	/**
	 * Takes the input and does a "special" case fold. It does minor normalization
	 * and returns NFKC compatable text
	 *
	 * @param    string $text   text to be case folded
	 * @param    string $option determines how we will fold the cases
	 *
	 * @return    string            case folded text
	 */
	function utf8_case_fold_nfkc($text, $option = 'full')
	{
		static $fc_nfkc_closure = array(
			"\xCD\xBA"         => "\x20\xCE\xB9",
			"\xCF\x92"         => "\xCF\x85",
			"\xCF\x93"         => "\xCF\x8D",
			"\xCF\x94"         => "\xCF\x8B",
			"\xCF\xB2"         => "\xCF\x83",
			"\xCF\xB9"         => "\xCF\x83",
			"\xE1\xB4\xAC"     => "\x61",
			"\xE1\xB4\xAD"     => "\xC3\xA6",
			"\xE1\xB4\xAE"     => "\x62",
			"\xE1\xB4\xB0"     => "\x64",
			"\xE1\xB4\xB1"     => "\x65",
			"\xE1\xB4\xB2"     => "\xC7\x9D",
			"\xE1\xB4\xB3"     => "\x67",
			"\xE1\xB4\xB4"     => "\x68",
			"\xE1\xB4\xB5"     => "\x69",
			"\xE1\xB4\xB6"     => "\x6A",
			"\xE1\xB4\xB7"     => "\x6B",
			"\xE1\xB4\xB8"     => "\x6C",
			"\xE1\xB4\xB9"     => "\x6D",
			"\xE1\xB4\xBA"     => "\x6E",
			"\xE1\xB4\xBC"     => "\x6F",
			"\xE1\xB4\xBD"     => "\xC8\xA3",
			"\xE1\xB4\xBE"     => "\x70",
			"\xE1\xB4\xBF"     => "\x72",
			"\xE1\xB5\x80"     => "\x74",
			"\xE1\xB5\x81"     => "\x75",
			"\xE1\xB5\x82"     => "\x77",
			"\xE2\x82\xA8"     => "\x72\x73",
			"\xE2\x84\x82"     => "\x63",
			"\xE2\x84\x83"     => "\xC2\xB0\x63",
			"\xE2\x84\x87"     => "\xC9\x9B",
			"\xE2\x84\x89"     => "\xC2\xB0\x66",
			"\xE2\x84\x8B"     => "\x68",
			"\xE2\x84\x8C"     => "\x68",
			"\xE2\x84\x8D"     => "\x68",
			"\xE2\x84\x90"     => "\x69",
			"\xE2\x84\x91"     => "\x69",
			"\xE2\x84\x92"     => "\x6C",
			"\xE2\x84\x95"     => "\x6E",
			"\xE2\x84\x96"     => "\x6E\x6F",
			"\xE2\x84\x99"     => "\x70",
			"\xE2\x84\x9A"     => "\x71",
			"\xE2\x84\x9B"     => "\x72",
			"\xE2\x84\x9C"     => "\x72",
			"\xE2\x84\x9D"     => "\x72",
			"\xE2\x84\xA0"     => "\x73\x6D",
			"\xE2\x84\xA1"     => "\x74\x65\x6C",
			"\xE2\x84\xA2"     => "\x74\x6D",
			"\xE2\x84\xA4"     => "\x7A",
			"\xE2\x84\xA8"     => "\x7A",
			"\xE2\x84\xAC"     => "\x62",
			"\xE2\x84\xAD"     => "\x63",
			"\xE2\x84\xB0"     => "\x65",
			"\xE2\x84\xB1"     => "\x66",
			"\xE2\x84\xB3"     => "\x6D",
			"\xE2\x84\xBB"     => "\x66\x61\x78",
			"\xE2\x84\xBE"     => "\xCE\xB3",
			"\xE2\x84\xBF"     => "\xCF\x80",
			"\xE2\x85\x85"     => "\x64",
			"\xE3\x89\x90"     => "\x70\x74\x65",
			"\xE3\x8B\x8C"     => "\x68\x67",
			"\xE3\x8B\x8E"     => "\x65\x76",
			"\xE3\x8B\x8F"     => "\x6C\x74\x64",
			"\xE3\x8D\xB1"     => "\x68\x70\x61",
			"\xE3\x8D\xB3"     => "\x61\x75",
			"\xE3\x8D\xB5"     => "\x6F\x76",
			"\xE3\x8D\xBA"     => "\x69\x75",
			"\xE3\x8E\x80"     => "\x70\x61",
			"\xE3\x8E\x81"     => "\x6E\x61",
			"\xE3\x8E\x82"     => "\xCE\xBC\x61",
			"\xE3\x8E\x83"     => "\x6D\x61",
			"\xE3\x8E\x84"     => "\x6B\x61",
			"\xE3\x8E\x85"     => "\x6B\x62",
			"\xE3\x8E\x86"     => "\x6D\x62",
			"\xE3\x8E\x87"     => "\x67\x62",
			"\xE3\x8E\x8A"     => "\x70\x66",
			"\xE3\x8E\x8B"     => "\x6E\x66",
			"\xE3\x8E\x8C"     => "\xCE\xBC\x66",
			"\xE3\x8E\x90"     => "\x68\x7A",
			"\xE3\x8E\x91"     => "\x6B\x68\x7A",
			"\xE3\x8E\x92"     => "\x6D\x68\x7A",
			"\xE3\x8E\x93"     => "\x67\x68\x7A",
			"\xE3\x8E\x94"     => "\x74\x68\x7A",
			"\xE3\x8E\xA9"     => "\x70\x61",
			"\xE3\x8E\xAA"     => "\x6B\x70\x61",
			"\xE3\x8E\xAB"     => "\x6D\x70\x61",
			"\xE3\x8E\xAC"     => "\x67\x70\x61",
			"\xE3\x8E\xB4"     => "\x70\x76",
			"\xE3\x8E\xB5"     => "\x6E\x76",
			"\xE3\x8E\xB6"     => "\xCE\xBC\x76",
			"\xE3\x8E\xB7"     => "\x6D\x76",
			"\xE3\x8E\xB8"     => "\x6B\x76",
			"\xE3\x8E\xB9"     => "\x6D\x76",
			"\xE3\x8E\xBA"     => "\x70\x77",
			"\xE3\x8E\xBB"     => "\x6E\x77",
			"\xE3\x8E\xBC"     => "\xCE\xBC\x77",
			"\xE3\x8E\xBD"     => "\x6D\x77",
			"\xE3\x8E\xBE"     => "\x6B\x77",
			"\xE3\x8E\xBF"     => "\x6D\x77",
			"\xE3\x8F\x80"     => "\x6B\xCF\x89",
			"\xE3\x8F\x81"     => "\x6D\xCF\x89",
			"\xE3\x8F\x83"     => "\x62\x71",
			"\xE3\x8F\x86"     => "\x63\xE2\x88\x95\x6B\x67",
			"\xE3\x8F\x87"     => "\x63\x6F\x2E",
			"\xE3\x8F\x88"     => "\x64\x62",
			"\xE3\x8F\x89"     => "\x67\x79",
			"\xE3\x8F\x8B"     => "\x68\x70",
			"\xE3\x8F\x8D"     => "\x6B\x6B",
			"\xE3\x8F\x8E"     => "\x6B\x6D",
			"\xE3\x8F\x97"     => "\x70\x68",
			"\xE3\x8F\x99"     => "\x70\x70\x6D",
			"\xE3\x8F\x9A"     => "\x70\x72",
			"\xE3\x8F\x9C"     => "\x73\x76",
			"\xE3\x8F\x9D"     => "\x77\x62",
			"\xE3\x8F\x9E"     => "\x76\xE2\x88\x95\x6D",
			"\xE3\x8F\x9F"     => "\x61\xE2\x88\x95\x6D",
			"\xF0\x9D\x90\x80" => "\x61",
			"\xF0\x9D\x90\x81" => "\x62",
			"\xF0\x9D\x90\x82" => "\x63",
			"\xF0\x9D\x90\x83" => "\x64",
			"\xF0\x9D\x90\x84" => "\x65",
			"\xF0\x9D\x90\x85" => "\x66",
			"\xF0\x9D\x90\x86" => "\x67",
			"\xF0\x9D\x90\x87" => "\x68",
			"\xF0\x9D\x90\x88" => "\x69",
			"\xF0\x9D\x90\x89" => "\x6A",
			"\xF0\x9D\x90\x8A" => "\x6B",
			"\xF0\x9D\x90\x8B" => "\x6C",
			"\xF0\x9D\x90\x8C" => "\x6D",
			"\xF0\x9D\x90\x8D" => "\x6E",
			"\xF0\x9D\x90\x8E" => "\x6F",
			"\xF0\x9D\x90\x8F" => "\x70",
			"\xF0\x9D\x90\x90" => "\x71",
			"\xF0\x9D\x90\x91" => "\x72",
			"\xF0\x9D\x90\x92" => "\x73",
			"\xF0\x9D\x90\x93" => "\x74",
			"\xF0\x9D\x90\x94" => "\x75",
			"\xF0\x9D\x90\x95" => "\x76",
			"\xF0\x9D\x90\x96" => "\x77",
			"\xF0\x9D\x90\x97" => "\x78",
			"\xF0\x9D\x90\x98" => "\x79",
			"\xF0\x9D\x90\x99" => "\x7A",
			"\xF0\x9D\x90\xB4" => "\x61",
			"\xF0\x9D\x90\xB5" => "\x62",
			"\xF0\x9D\x90\xB6" => "\x63",
			"\xF0\x9D\x90\xB7" => "\x64",
			"\xF0\x9D\x90\xB8" => "\x65",
			"\xF0\x9D\x90\xB9" => "\x66",
			"\xF0\x9D\x90\xBA" => "\x67",
			"\xF0\x9D\x90\xBB" => "\x68",
			"\xF0\x9D\x90\xBC" => "\x69",
			"\xF0\x9D\x90\xBD" => "\x6A",
			"\xF0\x9D\x90\xBE" => "\x6B",
			"\xF0\x9D\x90\xBF" => "\x6C",
			"\xF0\x9D\x91\x80" => "\x6D",
			"\xF0\x9D\x91\x81" => "\x6E",
			"\xF0\x9D\x91\x82" => "\x6F",
			"\xF0\x9D\x91\x83" => "\x70",
			"\xF0\x9D\x91\x84" => "\x71",
			"\xF0\x9D\x91\x85" => "\x72",
			"\xF0\x9D\x91\x86" => "\x73",
			"\xF0\x9D\x91\x87" => "\x74",
			"\xF0\x9D\x91\x88" => "\x75",
			"\xF0\x9D\x91\x89" => "\x76",
			"\xF0\x9D\x91\x8A" => "\x77",
			"\xF0\x9D\x91\x8B" => "\x78",
			"\xF0\x9D\x91\x8C" => "\x79",
			"\xF0\x9D\x91\x8D" => "\x7A",
			"\xF0\x9D\x91\xA8" => "\x61",
			"\xF0\x9D\x91\xA9" => "\x62",
			"\xF0\x9D\x91\xAA" => "\x63",
			"\xF0\x9D\x91\xAB" => "\x64",
			"\xF0\x9D\x91\xAC" => "\x65",
			"\xF0\x9D\x91\xAD" => "\x66",
			"\xF0\x9D\x91\xAE" => "\x67",
			"\xF0\x9D\x91\xAF" => "\x68",
			"\xF0\x9D\x91\xB0" => "\x69",
			"\xF0\x9D\x91\xB1" => "\x6A",
			"\xF0\x9D\x91\xB2" => "\x6B",
			"\xF0\x9D\x91\xB3" => "\x6C",
			"\xF0\x9D\x91\xB4" => "\x6D",
			"\xF0\x9D\x91\xB5" => "\x6E",
			"\xF0\x9D\x91\xB6" => "\x6F",
			"\xF0\x9D\x91\xB7" => "\x70",
			"\xF0\x9D\x91\xB8" => "\x71",
			"\xF0\x9D\x91\xB9" => "\x72",
			"\xF0\x9D\x91\xBA" => "\x73",
			"\xF0\x9D\x91\xBB" => "\x74",
			"\xF0\x9D\x91\xBC" => "\x75",
			"\xF0\x9D\x91\xBD" => "\x76",
			"\xF0\x9D\x91\xBE" => "\x77",
			"\xF0\x9D\x91\xBF" => "\x78",
			"\xF0\x9D\x92\x80" => "\x79",
			"\xF0\x9D\x92\x81" => "\x7A",
			"\xF0\x9D\x92\x9C" => "\x61",
			"\xF0\x9D\x92\x9E" => "\x63",
			"\xF0\x9D\x92\x9F" => "\x64",
			"\xF0\x9D\x92\xA2" => "\x67",
			"\xF0\x9D\x92\xA5" => "\x6A",
			"\xF0\x9D\x92\xA6" => "\x6B",
			"\xF0\x9D\x92\xA9" => "\x6E",
			"\xF0\x9D\x92\xAA" => "\x6F",
			"\xF0\x9D\x92\xAB" => "\x70",
			"\xF0\x9D\x92\xAC" => "\x71",
			"\xF0\x9D\x92\xAE" => "\x73",
			"\xF0\x9D\x92\xAF" => "\x74",
			"\xF0\x9D\x92\xB0" => "\x75",
			"\xF0\x9D\x92\xB1" => "\x76",
			"\xF0\x9D\x92\xB2" => "\x77",
			"\xF0\x9D\x92\xB3" => "\x78",
			"\xF0\x9D\x92\xB4" => "\x79",
			"\xF0\x9D\x92\xB5" => "\x7A",
			"\xF0\x9D\x93\x90" => "\x61",
			"\xF0\x9D\x93\x91" => "\x62",
			"\xF0\x9D\x93\x92" => "\x63",
			"\xF0\x9D\x93\x93" => "\x64",
			"\xF0\x9D\x93\x94" => "\x65",
			"\xF0\x9D\x93\x95" => "\x66",
			"\xF0\x9D\x93\x96" => "\x67",
			"\xF0\x9D\x93\x97" => "\x68",
			"\xF0\x9D\x93\x98" => "\x69",
			"\xF0\x9D\x93\x99" => "\x6A",
			"\xF0\x9D\x93\x9A" => "\x6B",
			"\xF0\x9D\x93\x9B" => "\x6C",
			"\xF0\x9D\x93\x9C" => "\x6D",
			"\xF0\x9D\x93\x9D" => "\x6E",
			"\xF0\x9D\x93\x9E" => "\x6F",
			"\xF0\x9D\x93\x9F" => "\x70",
			"\xF0\x9D\x93\xA0" => "\x71",
			"\xF0\x9D\x93\xA1" => "\x72",
			"\xF0\x9D\x93\xA2" => "\x73",
			"\xF0\x9D\x93\xA3" => "\x74",
			"\xF0\x9D\x93\xA4" => "\x75",
			"\xF0\x9D\x93\xA5" => "\x76",
			"\xF0\x9D\x93\xA6" => "\x77",
			"\xF0\x9D\x93\xA7" => "\x78",
			"\xF0\x9D\x93\xA8" => "\x79",
			"\xF0\x9D\x93\xA9" => "\x7A",
			"\xF0\x9D\x94\x84" => "\x61",
			"\xF0\x9D\x94\x85" => "\x62",
			"\xF0\x9D\x94\x87" => "\x64",
			"\xF0\x9D\x94\x88" => "\x65",
			"\xF0\x9D\x94\x89" => "\x66",
			"\xF0\x9D\x94\x8A" => "\x67",
			"\xF0\x9D\x94\x8D" => "\x6A",
			"\xF0\x9D\x94\x8E" => "\x6B",
			"\xF0\x9D\x94\x8F" => "\x6C",
			"\xF0\x9D\x94\x90" => "\x6D",
			"\xF0\x9D\x94\x91" => "\x6E",
			"\xF0\x9D\x94\x92" => "\x6F",
			"\xF0\x9D\x94\x93" => "\x70",
			"\xF0\x9D\x94\x94" => "\x71",
			"\xF0\x9D\x94\x96" => "\x73",
			"\xF0\x9D\x94\x97" => "\x74",
			"\xF0\x9D\x94\x98" => "\x75",
			"\xF0\x9D\x94\x99" => "\x76",
			"\xF0\x9D\x94\x9A" => "\x77",
			"\xF0\x9D\x94\x9B" => "\x78",
			"\xF0\x9D\x94\x9C" => "\x79",
			"\xF0\x9D\x94\xB8" => "\x61",
			"\xF0\x9D\x94\xB9" => "\x62",
			"\xF0\x9D\x94\xBB" => "\x64",
			"\xF0\x9D\x94\xBC" => "\x65",
			"\xF0\x9D\x94\xBD" => "\x66",
			"\xF0\x9D\x94\xBE" => "\x67",
			"\xF0\x9D\x95\x80" => "\x69",
			"\xF0\x9D\x95\x81" => "\x6A",
			"\xF0\x9D\x95\x82" => "\x6B",
			"\xF0\x9D\x95\x83" => "\x6C",
			"\xF0\x9D\x95\x84" => "\x6D",
			"\xF0\x9D\x95\x86" => "\x6F",
			"\xF0\x9D\x95\x8A" => "\x73",
			"\xF0\x9D\x95\x8B" => "\x74",
			"\xF0\x9D\x95\x8C" => "\x75",
			"\xF0\x9D\x95\x8D" => "\x76",
			"\xF0\x9D\x95\x8E" => "\x77",
			"\xF0\x9D\x95\x8F" => "\x78",
			"\xF0\x9D\x95\x90" => "\x79",
			"\xF0\x9D\x95\xAC" => "\x61",
			"\xF0\x9D\x95\xAD" => "\x62",
			"\xF0\x9D\x95\xAE" => "\x63",
			"\xF0\x9D\x95\xAF" => "\x64",
			"\xF0\x9D\x95\xB0" => "\x65",
			"\xF0\x9D\x95\xB1" => "\x66",
			"\xF0\x9D\x95\xB2" => "\x67",
			"\xF0\x9D\x95\xB3" => "\x68",
			"\xF0\x9D\x95\xB4" => "\x69",
			"\xF0\x9D\x95\xB5" => "\x6A",
			"\xF0\x9D\x95\xB6" => "\x6B",
			"\xF0\x9D\x95\xB7" => "\x6C",
			"\xF0\x9D\x95\xB8" => "\x6D",
			"\xF0\x9D\x95\xB9" => "\x6E",
			"\xF0\x9D\x95\xBA" => "\x6F",
			"\xF0\x9D\x95\xBB" => "\x70",
			"\xF0\x9D\x95\xBC" => "\x71",
			"\xF0\x9D\x95\xBD" => "\x72",
			"\xF0\x9D\x95\xBE" => "\x73",
			"\xF0\x9D\x95\xBF" => "\x74",
			"\xF0\x9D\x96\x80" => "\x75",
			"\xF0\x9D\x96\x81" => "\x76",
			"\xF0\x9D\x96\x82" => "\x77",
			"\xF0\x9D\x96\x83" => "\x78",
			"\xF0\x9D\x96\x84" => "\x79",
			"\xF0\x9D\x96\x85" => "\x7A",
			"\xF0\x9D\x96\xA0" => "\x61",
			"\xF0\x9D\x96\xA1" => "\x62",
			"\xF0\x9D\x96\xA2" => "\x63",
			"\xF0\x9D\x96\xA3" => "\x64",
			"\xF0\x9D\x96\xA4" => "\x65",
			"\xF0\x9D\x96\xA5" => "\x66",
			"\xF0\x9D\x96\xA6" => "\x67",
			"\xF0\x9D\x96\xA7" => "\x68",
			"\xF0\x9D\x96\xA8" => "\x69",
			"\xF0\x9D\x96\xA9" => "\x6A",
			"\xF0\x9D\x96\xAA" => "\x6B",
			"\xF0\x9D\x96\xAB" => "\x6C",
			"\xF0\x9D\x96\xAC" => "\x6D",
			"\xF0\x9D\x96\xAD" => "\x6E",
			"\xF0\x9D\x96\xAE" => "\x6F",
			"\xF0\x9D\x96\xAF" => "\x70",
			"\xF0\x9D\x96\xB0" => "\x71",
			"\xF0\x9D\x96\xB1" => "\x72",
			"\xF0\x9D\x96\xB2" => "\x73",
			"\xF0\x9D\x96\xB3" => "\x74",
			"\xF0\x9D\x96\xB4" => "\x75",
			"\xF0\x9D\x96\xB5" => "\x76",
			"\xF0\x9D\x96\xB6" => "\x77",
			"\xF0\x9D\x96\xB7" => "\x78",
			"\xF0\x9D\x96\xB8" => "\x79",
			"\xF0\x9D\x96\xB9" => "\x7A",
			"\xF0\x9D\x97\x94" => "\x61",
			"\xF0\x9D\x97\x95" => "\x62",
			"\xF0\x9D\x97\x96" => "\x63",
			"\xF0\x9D\x97\x97" => "\x64",
			"\xF0\x9D\x97\x98" => "\x65",
			"\xF0\x9D\x97\x99" => "\x66",
			"\xF0\x9D\x97\x9A" => "\x67",
			"\xF0\x9D\x97\x9B" => "\x68",
			"\xF0\x9D\x97\x9C" => "\x69",
			"\xF0\x9D\x97\x9D" => "\x6A",
			"\xF0\x9D\x97\x9E" => "\x6B",
			"\xF0\x9D\x97\x9F" => "\x6C",
			"\xF0\x9D\x97\xA0" => "\x6D",
			"\xF0\x9D\x97\xA1" => "\x6E",
			"\xF0\x9D\x97\xA2" => "\x6F",
			"\xF0\x9D\x97\xA3" => "\x70",
			"\xF0\x9D\x97\xA4" => "\x71",
			"\xF0\x9D\x97\xA5" => "\x72",
			"\xF0\x9D\x97\xA6" => "\x73",
			"\xF0\x9D\x97\xA7" => "\x74",
			"\xF0\x9D\x97\xA8" => "\x75",
			"\xF0\x9D\x97\xA9" => "\x76",
			"\xF0\x9D\x97\xAA" => "\x77",
			"\xF0\x9D\x97\xAB" => "\x78",
			"\xF0\x9D\x97\xAC" => "\x79",
			"\xF0\x9D\x97\xAD" => "\x7A",
			"\xF0\x9D\x98\x88" => "\x61",
			"\xF0\x9D\x98\x89" => "\x62",
			"\xF0\x9D\x98\x8A" => "\x63",
			"\xF0\x9D\x98\x8B" => "\x64",
			"\xF0\x9D\x98\x8C" => "\x65",
			"\xF0\x9D\x98\x8D" => "\x66",
			"\xF0\x9D\x98\x8E" => "\x67",
			"\xF0\x9D\x98\x8F" => "\x68",
			"\xF0\x9D\x98\x90" => "\x69",
			"\xF0\x9D\x98\x91" => "\x6A",
			"\xF0\x9D\x98\x92" => "\x6B",
			"\xF0\x9D\x98\x93" => "\x6C",
			"\xF0\x9D\x98\x94" => "\x6D",
			"\xF0\x9D\x98\x95" => "\x6E",
			"\xF0\x9D\x98\x96" => "\x6F",
			"\xF0\x9D\x98\x97" => "\x70",
			"\xF0\x9D\x98\x98" => "\x71",
			"\xF0\x9D\x98\x99" => "\x72",
			"\xF0\x9D\x98\x9A" => "\x73",
			"\xF0\x9D\x98\x9B" => "\x74",
			"\xF0\x9D\x98\x9C" => "\x75",
			"\xF0\x9D\x98\x9D" => "\x76",
			"\xF0\x9D\x98\x9E" => "\x77",
			"\xF0\x9D\x98\x9F" => "\x78",
			"\xF0\x9D\x98\xA0" => "\x79",
			"\xF0\x9D\x98\xA1" => "\x7A",
			"\xF0\x9D\x98\xBC" => "\x61",
			"\xF0\x9D\x98\xBD" => "\x62",
			"\xF0\x9D\x98\xBE" => "\x63",
			"\xF0\x9D\x98\xBF" => "\x64",
			"\xF0\x9D\x99\x80" => "\x65",
			"\xF0\x9D\x99\x81" => "\x66",
			"\xF0\x9D\x99\x82" => "\x67",
			"\xF0\x9D\x99\x83" => "\x68",
			"\xF0\x9D\x99\x84" => "\x69",
			"\xF0\x9D\x99\x85" => "\x6A",
			"\xF0\x9D\x99\x86" => "\x6B",
			"\xF0\x9D\x99\x87" => "\x6C",
			"\xF0\x9D\x99\x88" => "\x6D",
			"\xF0\x9D\x99\x89" => "\x6E",
			"\xF0\x9D\x99\x8A" => "\x6F",
			"\xF0\x9D\x99\x8B" => "\x70",
			"\xF0\x9D\x99\x8C" => "\x71",
			"\xF0\x9D\x99\x8D" => "\x72",
			"\xF0\x9D\x99\x8E" => "\x73",
			"\xF0\x9D\x99\x8F" => "\x74",
			"\xF0\x9D\x99\x90" => "\x75",
			"\xF0\x9D\x99\x91" => "\x76",
			"\xF0\x9D\x99\x92" => "\x77",
			"\xF0\x9D\x99\x93" => "\x78",
			"\xF0\x9D\x99\x94" => "\x79",
			"\xF0\x9D\x99\x95" => "\x7A",
			"\xF0\x9D\x99\xB0" => "\x61",
			"\xF0\x9D\x99\xB1" => "\x62",
			"\xF0\x9D\x99\xB2" => "\x63",
			"\xF0\x9D\x99\xB3" => "\x64",
			"\xF0\x9D\x99\xB4" => "\x65",
			"\xF0\x9D\x99\xB5" => "\x66",
			"\xF0\x9D\x99\xB6" => "\x67",
			"\xF0\x9D\x99\xB7" => "\x68",
			"\xF0\x9D\x99\xB8" => "\x69",
			"\xF0\x9D\x99\xB9" => "\x6A",
			"\xF0\x9D\x99\xBA" => "\x6B",
			"\xF0\x9D\x99\xBB" => "\x6C",
			"\xF0\x9D\x99\xBC" => "\x6D",
			"\xF0\x9D\x99\xBD" => "\x6E",
			"\xF0\x9D\x99\xBE" => "\x6F",
			"\xF0\x9D\x99\xBF" => "\x70",
			"\xF0\x9D\x9A\x80" => "\x71",
			"\xF0\x9D\x9A\x81" => "\x72",
			"\xF0\x9D\x9A\x82" => "\x73",
			"\xF0\x9D\x9A\x83" => "\x74",
			"\xF0\x9D\x9A\x84" => "\x75",
			"\xF0\x9D\x9A\x85" => "\x76",
			"\xF0\x9D\x9A\x86" => "\x77",
			"\xF0\x9D\x9A\x87" => "\x78",
			"\xF0\x9D\x9A\x88" => "\x79",
			"\xF0\x9D\x9A\x89" => "\x7A",
			"\xF0\x9D\x9A\xA8" => "\xCE\xB1",
			"\xF0\x9D\x9A\xA9" => "\xCE\xB2",
			"\xF0\x9D\x9A\xAA" => "\xCE\xB3",
			"\xF0\x9D\x9A\xAB" => "\xCE\xB4",
			"\xF0\x9D\x9A\xAC" => "\xCE\xB5",
			"\xF0\x9D\x9A\xAD" => "\xCE\xB6",
			"\xF0\x9D\x9A\xAE" => "\xCE\xB7",
			"\xF0\x9D\x9A\xAF" => "\xCE\xB8",
			"\xF0\x9D\x9A\xB0" => "\xCE\xB9",
			"\xF0\x9D\x9A\xB1" => "\xCE\xBA",
			"\xF0\x9D\x9A\xB2" => "\xCE\xBB",
			"\xF0\x9D\x9A\xB3" => "\xCE\xBC",
			"\xF0\x9D\x9A\xB4" => "\xCE\xBD",
			"\xF0\x9D\x9A\xB5" => "\xCE\xBE",
			"\xF0\x9D\x9A\xB6" => "\xCE\xBF",
			"\xF0\x9D\x9A\xB7" => "\xCF\x80",
			"\xF0\x9D\x9A\xB8" => "\xCF\x81",
			"\xF0\x9D\x9A\xB9" => "\xCE\xB8",
			"\xF0\x9D\x9A\xBA" => "\xCF\x83",
			"\xF0\x9D\x9A\xBB" => "\xCF\x84",
			"\xF0\x9D\x9A\xBC" => "\xCF\x85",
			"\xF0\x9D\x9A\xBD" => "\xCF\x86",
			"\xF0\x9D\x9A\xBE" => "\xCF\x87",
			"\xF0\x9D\x9A\xBF" => "\xCF\x88",
			"\xF0\x9D\x9B\x80" => "\xCF\x89",
			"\xF0\x9D\x9B\x93" => "\xCF\x83",
			"\xF0\x9D\x9B\xA2" => "\xCE\xB1",
			"\xF0\x9D\x9B\xA3" => "\xCE\xB2",
			"\xF0\x9D\x9B\xA4" => "\xCE\xB3",
			"\xF0\x9D\x9B\xA5" => "\xCE\xB4",
			"\xF0\x9D\x9B\xA6" => "\xCE\xB5",
			"\xF0\x9D\x9B\xA7" => "\xCE\xB6",
			"\xF0\x9D\x9B\xA8" => "\xCE\xB7",
			"\xF0\x9D\x9B\xA9" => "\xCE\xB8",
			"\xF0\x9D\x9B\xAA" => "\xCE\xB9",
			"\xF0\x9D\x9B\xAB" => "\xCE\xBA",
			"\xF0\x9D\x9B\xAC" => "\xCE\xBB",
			"\xF0\x9D\x9B\xAD" => "\xCE\xBC",
			"\xF0\x9D\x9B\xAE" => "\xCE\xBD",
			"\xF0\x9D\x9B\xAF" => "\xCE\xBE",
			"\xF0\x9D\x9B\xB0" => "\xCE\xBF",
			"\xF0\x9D\x9B\xB1" => "\xCF\x80",
			"\xF0\x9D\x9B\xB2" => "\xCF\x81",
			"\xF0\x9D\x9B\xB3" => "\xCE\xB8",
			"\xF0\x9D\x9B\xB4" => "\xCF\x83",
			"\xF0\x9D\x9B\xB5" => "\xCF\x84",
			"\xF0\x9D\x9B\xB6" => "\xCF\x85",
			"\xF0\x9D\x9B\xB7" => "\xCF\x86",
			"\xF0\x9D\x9B\xB8" => "\xCF\x87",
			"\xF0\x9D\x9B\xB9" => "\xCF\x88",
			"\xF0\x9D\x9B\xBA" => "\xCF\x89",
			"\xF0\x9D\x9C\x8D" => "\xCF\x83",
			"\xF0\x9D\x9C\x9C" => "\xCE\xB1",
			"\xF0\x9D\x9C\x9D" => "\xCE\xB2",
			"\xF0\x9D\x9C\x9E" => "\xCE\xB3",
			"\xF0\x9D\x9C\x9F" => "\xCE\xB4",
			"\xF0\x9D\x9C\xA0" => "\xCE\xB5",
			"\xF0\x9D\x9C\xA1" => "\xCE\xB6",
			"\xF0\x9D\x9C\xA2" => "\xCE\xB7",
			"\xF0\x9D\x9C\xA3" => "\xCE\xB8",
			"\xF0\x9D\x9C\xA4" => "\xCE\xB9",
			"\xF0\x9D\x9C\xA5" => "\xCE\xBA",
			"\xF0\x9D\x9C\xA6" => "\xCE\xBB",
			"\xF0\x9D\x9C\xA7" => "\xCE\xBC",
			"\xF0\x9D\x9C\xA8" => "\xCE\xBD",
			"\xF0\x9D\x9C\xA9" => "\xCE\xBE",
			"\xF0\x9D\x9C\xAA" => "\xCE\xBF",
			"\xF0\x9D\x9C\xAB" => "\xCF\x80",
			"\xF0\x9D\x9C\xAC" => "\xCF\x81",
			"\xF0\x9D\x9C\xAD" => "\xCE\xB8",
			"\xF0\x9D\x9C\xAE" => "\xCF\x83",
			"\xF0\x9D\x9C\xAF" => "\xCF\x84",
			"\xF0\x9D\x9C\xB0" => "\xCF\x85",
			"\xF0\x9D\x9C\xB1" => "\xCF\x86",
			"\xF0\x9D\x9C\xB2" => "\xCF\x87",
			"\xF0\x9D\x9C\xB3" => "\xCF\x88",
			"\xF0\x9D\x9C\xB4" => "\xCF\x89",
			"\xF0\x9D\x9D\x87" => "\xCF\x83",
			"\xF0\x9D\x9D\x96" => "\xCE\xB1",
			"\xF0\x9D\x9D\x97" => "\xCE\xB2",
			"\xF0\x9D\x9D\x98" => "\xCE\xB3",
			"\xF0\x9D\x9D\x99" => "\xCE\xB4",
			"\xF0\x9D\x9D\x9A" => "\xCE\xB5",
			"\xF0\x9D\x9D\x9B" => "\xCE\xB6",
			"\xF0\x9D\x9D\x9C" => "\xCE\xB7",
			"\xF0\x9D\x9D\x9D" => "\xCE\xB8",
			"\xF0\x9D\x9D\x9E" => "\xCE\xB9",
			"\xF0\x9D\x9D\x9F" => "\xCE\xBA",
			"\xF0\x9D\x9D\xA0" => "\xCE\xBB",
			"\xF0\x9D\x9D\xA1" => "\xCE\xBC",
			"\xF0\x9D\x9D\xA2" => "\xCE\xBD",
			"\xF0\x9D\x9D\xA3" => "\xCE\xBE",
			"\xF0\x9D\x9D\xA4" => "\xCE\xBF",
			"\xF0\x9D\x9D\xA5" => "\xCF\x80",
			"\xF0\x9D\x9D\xA6" => "\xCF\x81",
			"\xF0\x9D\x9D\xA7" => "\xCE\xB8",
			"\xF0\x9D\x9D\xA8" => "\xCF\x83",
			"\xF0\x9D\x9D\xA9" => "\xCF\x84",
			"\xF0\x9D\x9D\xAA" => "\xCF\x85",
			"\xF0\x9D\x9D\xAB" => "\xCF\x86",
			"\xF0\x9D\x9D\xAC" => "\xCF\x87",
			"\xF0\x9D\x9D\xAD" => "\xCF\x88",
			"\xF0\x9D\x9D\xAE" => "\xCF\x89",
			"\xF0\x9D\x9E\x81" => "\xCF\x83",
			"\xF0\x9D\x9E\x90" => "\xCE\xB1",
			"\xF0\x9D\x9E\x91" => "\xCE\xB2",
			"\xF0\x9D\x9E\x92" => "\xCE\xB3",
			"\xF0\x9D\x9E\x93" => "\xCE\xB4",
			"\xF0\x9D\x9E\x94" => "\xCE\xB5",
			"\xF0\x9D\x9E\x95" => "\xCE\xB6",
			"\xF0\x9D\x9E\x96" => "\xCE\xB7",
			"\xF0\x9D\x9E\x97" => "\xCE\xB8",
			"\xF0\x9D\x9E\x98" => "\xCE\xB9",
			"\xF0\x9D\x9E\x99" => "\xCE\xBA",
			"\xF0\x9D\x9E\x9A" => "\xCE\xBB",
			"\xF0\x9D\x9E\x9B" => "\xCE\xBC",
			"\xF0\x9D\x9E\x9C" => "\xCE\xBD",
			"\xF0\x9D\x9E\x9D" => "\xCE\xBE",
			"\xF0\x9D\x9E\x9E" => "\xCE\xBF",
			"\xF0\x9D\x9E\x9F" => "\xCF\x80",
			"\xF0\x9D\x9E\xA0" => "\xCF\x81",
			"\xF0\x9D\x9E\xA1" => "\xCE\xB8",
			"\xF0\x9D\x9E\xA2" => "\xCF\x83",
			"\xF0\x9D\x9E\xA3" => "\xCF\x84",
			"\xF0\x9D\x9E\xA4" => "\xCF\x85",
			"\xF0\x9D\x9E\xA5" => "\xCF\x86",
			"\xF0\x9D\x9E\xA6" => "\xCF\x87",
			"\xF0\x9D\x9E\xA7" => "\xCF\x88",
			"\xF0\x9D\x9E\xA8" => "\xCF\x89",
			"\xF0\x9D\x9E\xBB" => "\xCF\x83",
			"\xF0\x9D\x9F\x8A" => "\xCF\x9D",
		);
		global $phpbb_root_path, $phpEx;

		// do the case fold
		$text = utf8_case_fold($text, $option);

		if (!class_exists('utf_normalizer'))
		{
			global $phpbb_root_path, $phpEx;
			include($phpbb_root_path . 'includes/utf/utf_normalizer.' . $phpEx);
		}

		// convert to NFKC
		utf_normalizer::nfkc($text);

		// FC_NFKC_Closure, http://www.unicode.org/Public/5.0.0/ucd/DerivedNormalizationProps.txt
		$text = strtr($text, $fc_nfkc_closure);

		return $text;
	}
}

if (!function_exists('utf8_case_fold'))
{
	/**
	 * Case folds a unicode string as per Unicode 5.0, section 3.13
	 *
	 * @param    string $text   text to be case folded
	 * @param    string $option determines how we will fold the cases
	 *
	 * @return    string            case folded text
	 */
	function utf8_case_fold($text, $option = 'full')
	{
		static $uniarray = array();
		global $phpbb_root_path, $phpEx;

		// common is always set
		if (!isset($uniarray['c']))
		{
			$uniarray['c'] = include($phpbb_root_path . 'includes/utf/data/case_fold_c.' . $phpEx);
		}

		// only set full if we need to
		if ($option === 'full' && !isset($uniarray['f']))
		{
			$uniarray['f'] = include($phpbb_root_path . 'includes/utf/data/case_fold_f.' . $phpEx);
		}

		// only set simple if we need to
		if ($option !== 'full' && !isset($uniarray['s']))
		{
			$uniarray['s'] = include($phpbb_root_path . 'includes/utf/data/case_fold_s.' . $phpEx);
		}

		// common is always replaced
		$text = strtr($text, $uniarray['c']);

		if ($option === 'full')
		{
			// full replaces a character with multiple characters
			$text = strtr($text, $uniarray['f']);
		}
		else
		{
			// simple replaces a character with another character
			$text = strtr($text, $uniarray['s']);
		}

		return $text;
	}
}
