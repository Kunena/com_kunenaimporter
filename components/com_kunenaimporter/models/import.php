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

// TODO: Better Error detection
// TODO: User Mapping

// Import Joomla! libraries
jimport('joomla.application.component.modelitem');

class KunenaimporterModelImport extends JModelItem
{
	protected $userfields = array(
		'topics'         => array('first_post_userid', 'last_post_userid'),
		'messages'       => array('userid', 'modified_by'),
		'attachments'    => array('userid'),
		'favorites'      => array('userid'),
		'userprofile'    => array('userid'),
		'sessions'       => array('userid'),
		//'categories'=>array('checked_out'),
		'usercategories' => array('user_id'),
		'usertopics'     => array('user_id'),
		'pollsusers'     => array('userid'),
		'thankyou'       => array('userid', 'target_userid'),
		'usersbanned'    => array('userid', 'created_by', 'modified_by'),
	);

	protected $usertypes = null;
	protected $timedelta = null;
	protected $useridmap = null;

	/**
	 * @var JDatabaseDriver
	 */
	protected $db;
	protected $oldDebug;

	public function __construct()
	{
		parent::__construct();
		$this->db = JFactory::getDBO();

		// Turn off database debug -- all the queries cause PHP to run out of memory.
		$this->oldDebug = $this->db->setDebug(0);

		$this->usertypes = array('Registered' => 2, 'Author' => 3, 'Editor' => 4, 'Publisher' => 5, 'Manager' => 6, 'Administrator' => 7, 'Super Administrator' => 8, 'Super Users' => 8);

		// Everything else than user import can be found from here:
		if (class_exists('KunenaForum'))
		{
			require_once COM_KUNENAIMPORTER_BASEDIR . '/models/kunena.php';
		}
	}

	public function getImportOptions()
	{
		// version
		$options = array('config', 'usergroups', 'users', 'mapusers', 'createusers', 'userprofile', 'avatars', 'ranks', 'sessions', 'whoisonline', 'categories', 'usercategories_role', 'usercategories_allreadtime', 'usercategories_subscribed', 'topics', 'messages', 'polls', 'pollsoptions', 'pollsusers', 'usertopics_allreadtime', 'usertopics_subscribed', 'attachments', 'favorites', 'smilies', 'announcements', 'avatargalleries');

		return $options;
	}

	protected function commitStart()
	{
		$query = "SET autocommit=0;";
		$this->db->setQuery($query);
		$result = $this->db->execute() or jexit("<br />Disabling autocommit failed:<br />$query<br />" . $this->db->getErrorMsg());
	}

	protected function commitEnd()
	{
		$query = "COMMIT;";
		$this->db->setQuery($query);
		$result = $this->db->execute() or jexit("<br />Commit failed:<br />$query<br />" . $this->db->getErrorMsg());
		$query = "SET autocommit=1;";
		$this->db->setQuery($query);
		$result = $this->db->execute() or jexit("<br />Enabling autocommit failed:<br />$query<br />" . $this->db->getErrorMsg());
	}

	public function disableKeys($table)
	{
		$query = "ALTER TABLE {$table} DISABLE KEYS";
		$this->db->setQuery($query);
		$result = $this->db->execute() or jexit("<br />Disable keys failed:<br />$query<br />" . $this->db->getErrorMsg());
	}

	public function enableKeys($table)
	{
		$query = "ALTER TABLE {$table} ENABLE KEYS";
		$this->db->setQuery($query);
		$result = $this->db->execute() or jexit("<br />Enable keys failed:<br />$query<br />" . $this->db->getErrorMsg());
	}

	public function getUsername($name)
	{
		return strtr($name, "<>\"'%;()&", '_________');
	}

	public function findPotentialUsers($extuser, $all = false)
	{
		// Check if user exists in Joomla
		$query = "SELECT u.*
		FROM `#__users` AS u
		LEFT JOIN `#__kunenaimporter_users` AS e ON e.id=u.id
		WHERE (u.username LIKE {$this->db->quote($extuser->username)}
		OR u.email LIKE {$this->db->quote($extuser->email)})";

		if (!$all)
		{
			$query .= " AND e.id IS NULL";
		}
		else
		{
			if ($extuser->id)
			{
				$query .= " OR u.id={$this->db->quote($extuser->id)}";
			}
		}

		$this->db->setQuery($query);
		$userlist = (array) $this->db->loadObjectList('id');

		$newlist = array();
		foreach ($userlist as $user)
		{
			$points = 0;

			if (strtolower($extuser->username) == strtolower($user->username))
			{
				$points += 2;
			}

			if (strtolower($extuser->email) == strtolower($user->email))
			{
				$points += 1;
			}

			$user->points     = $points;
			$newlist[$points] = $user;
		}
		krsort($newlist);

		return $newlist;
	}

	protected function mapUser($extuser)
	{
		if ($extuser->id !== null)
		{
			return $extuser->id;
		}

		$userlist = $this->findPotentialUsers($extuser);
		$best     = array_shift($userlist);

		if (!$best)
		{
			return 0;
		}

		if (!empty($userlist))
		{
			return -$best->id;
		}

		return $best->id;
	}

	public function mapUsers($result, $limit)
	{
		if (!$result['total'])
		{
			$query = "SELECT COUNT(*) FROM `#__kunenaimporter_users` WHERE id IS NULL";
			$this->db->setQuery($query);
			$result['total'] = $this->db->loadResult();

			// During the first run we want to map all the easy users having the same username & email.
			$query = "INSERT INTO #__kunenaimporter_users (extid, id)
				(SELECT i.extid, u.id FROM #__kunenaimporter_users AS i
				INNER JOIN #__users AS u ON i.username=u.username AND i.email=u.email
				WHERE i.id IS NULL)
			ON DUPLICATE KEY UPDATE id=VALUES(id)";
			$this->db->setQuery($query);
			$this->db->execute();

			$result['all'] = $result['new'] = $result['now'] = $this->db->getAffectedRows();

			return $result;
		}

		$query = "SELECT * FROM `#__kunenaimporter_users` WHERE id IS NULL AND extid > " . intval($result['start']);
		$this->db->setQuery($query, 0, $limit);
		$users = (array) $this->db->loadAssocList();

		$result['now'] = 0;

		foreach ($users as $userdata)
		{
			$result['start'] = $userdata['extid'];
			$result['now']++;
			$extuser = JTable::getInstance('ExtUser', 'KunenaImporterTable');
			$extuser->bind($userdata);
			unset($userdata);
			$extuser->exists(true);
			$uid = $this->mapUser($extuser);
			$result['all']++;

			if (!$uid)
			{
				continue;
			}

			$userdata = array();

			if ($uid > 0)
			{
				$userdata['id'] = abs($uid);
				$result['new']++;
			}
			else
			{
				$userdata['conflict'] = abs($uid);
				$result['conflict']++;
			}

			if ($extuser->save($userdata) === false)
			{
				$result['failed']++;
				echo "ERROR: Saving external {$extuser->username} failed: " . $extuser->getError() . "<br />";
			}
			elseif ($uid > 0)
			{
				$this->updateUserData(-$extuser->extid, $uid);
			}
		}

		unset($users);

		return $result;
	}

	protected function UpdateCatStats()
	{
	}

	public function truncateData($option, $truncateusers = false)
	{
		if ($option == 'config' || $option == 'avatargalleries')
		{
			return;
		}

		if ($option == 'usergroups' || $option == 'mapusers' || $option == 'createusers')
		{
			return;
		}

		if ($option == 'avatars')
		{
			return;
		}

		if ($option == 'users')
		{
			if ($truncateusers)
			{
				$this->truncateJoomlaUsers();
			}

			$option = 'extuser';
		}

		if ($option == 'messages')
		{
			$this->truncateData($option . '_text');
		}

		$this->db = JFactory::getDBO();

		if ($option == 'usercategories_role')
		{
			$query = "UPDATE #__kunena_user_categories SET role=0";
		}
		elseif ($option == 'usercategories_allreadtime')
		{
			$query = "UPDATE #__kunena_user_categories SET allreadtime=0";
		}
		elseif ($option == 'usercategories_subscribed')
		{
			$query = "UPDATE #__kunena_user_categories SET subscribed=0";
		}
		elseif ($option == 'usertopics_allreadtime')
		{
			$query = "TRUNCATE TABLE " . $this->db->quoteName('#__kunena_user_read');
		}
		elseif ($option == 'usertopics_subscribed')
		{
			$query = "UPDATE #__kunena_user_topics SET subscribed=0";
		}
		else
		{
			$table = JTable::getInstance($option, 'KunenaImporterTable');

			if (!$table)
			{
				die ("<br />{$option}: Table doesn't exist!");
			}

			$query = "TRUNCATE TABLE " . $this->db->quoteName($table->getTableName());
		}

		$this->db->setQuery($query);
		$result = $this->db->execute() or jexit("<br />{$option}: Invalid query:<br />$query<br />" . $this->db->getErrorMsg());
	}

	public function truncateJoomlaUsers()
	{
		$this->db = JFactory::getDBO();
		// Leave only Super Administrators
		// @TODO: what to do with #__contact_details?
		$query = "SELECT u.id FROM #__users AS u INNER JOIN #__user_usergroup_map AS m ON u.id=m.user_id WHERE m.group_id=8";
		$this->db->setQuery($query);
		$admins = implode(',', $this->db->loadColumn());

		if (!$admins)
		{
			return;
		}

		$query = "DELETE FROM #__users WHERE id NOT IN ({$admins})";
		$this->db->setQuery($query);
		$result = $this->db->execute() or jexit("<br />Invalid query:<br />$query<br />" . $this->db->getErrorMsg());
		$query = "ALTER TABLE #__users AUTO_INCREMENT = 0";
		$this->db->setQuery($query);
		$result = $this->db->execute() or jexit("<br />Invalid query:<br />$query<br />" . $this->db->getErrorMsg());
		$query = "DELETE FROM #__user_usergroup_map WHERE user_id NOT IN ({$admins})";
		$this->db->setQuery($query);
		$result = $this->db->execute() or jexit("<br />Invalid query:<br />$query<br />" . $this->db->getErrorMsg());
		$query = "DELETE FROM #__user_profiles WHERE user_id NOT IN ({$admins})";
		$this->db->setQuery($query);
		$result = $this->db->execute() or jexit("<br />Invalid query:<br />$query<br />" . $this->db->getErrorMsg());
	}

	public function importData($option, &$data)
	{
		if (empty($data))
		{
			return 0;
		}

		$count           = 0;
		$state           = KunenaimporterState::getInstance();
		$this->timedelta = intval($state->get('timedelta'));
		switch ($option)
		{
			case 'config' :
				$newConfig = end($data);

				if (is_object($newConfig))
				{
					$newConfig = $newConfig->GetClassVars();
				}

				$newConfig['id'] = 1;
				$this->timedelta = intval(isset($newConfig['timedelta']) ? $newConfig['timedelta'] : 0);
				unset($newConfig['timedelta']);
				$state->set('timedelta', $this->timedelta);
				$kunenaConfig = KunenaFactory::getConfig();

				if ($kunenaConfig->save($newConfig))
				{
					$count++;
				}

				break;
			case 'usergroups' :
				$count = $this->importUserGroups($data);
				break;
			case 'messages' :
				// time, modified_time
				$count = $this->importMessages($data);
				break;
			case 'attachments':
				$count = $this->importAttachments($data);
				break;
			case 'avatargalleries':
				$count = $this->importAvatarGalleries($data);
				break;
			case 'mapusers':
				break;
			case 'createusers':
				$count = $this->createUsers($data);
				break;
			case 'usercategories_role':
			case 'usercategories_allreadtime':
			case 'usercategories_subscribed':
				$count = $this->importUserCategories($option, $data);
				break;
			case 'usertopics_allreadtime':
			case 'usertopics_subscribed':
				$count = $this->importUserTopics($option, $data);
				break;
			case 'avatars':
				$count = $this->importAvatars($data);
				break;
			case 'users':
				$option = 'extuser';
			// Continue
			case 'userprofile':
				// karma_time, banned:datetime
			case 'topics' :
				// first_post_time, last_post_time
			case 'ranks':
			case 'sessions':
				// lasttime, currvisit
			case 'categories':
			case 'smilies':
			case 'announcements':
				// created:datetime
			case 'favorites':
			case 'polls':
			case 'pollsoptions':
			case 'pollsusers':
				// lasttime:timestamp
			case 'thankyou':
			case 'usersbanned':
				// expiration:datetime, created_time:datetime, modified_time:datetime
			case 'whoisonline':
				$count = $this->importDefault($option, $data);
		}

		return $count;
	}

	public function createUsers(&$data)
	{
		$count = 0;
		foreach ($data as $extuser)
		{
			if ($this->createUser($extuser) > 0)
			{
				$count++;
			}
		}

		return $count;
	}

	protected function updateUserFields($option, &$data)
	{
		// If table has userids in it, we need to convert them to Joomla userids
		$userids = !empty($this->userfields[$option]);

		if ($userids)
		{
			$extids = array();
			foreach ($data as $item)
			{
				foreach ($this->userfields[$option] as $field)
				{
					$extids[$item->$field] = $item->$field;
				}
			}
			$this->loadUsers($extids);

			foreach ($data as $item)
			{
				foreach ($this->userfields[$option] as $field)
				{
					$item->$field = $this->getUser($item->$field)->userid;
				}
			}
		}
	}

	protected function importUserCategories($option, &$data)
	{
		$this->updateUserFields('usercategories', $data);

		$this->commitStart();
		$count = 0;

		foreach ($data as $item)
		{
			$query = '';
			switch ($option)
			{
				case 'usercategories_role':
					$query = "INSERT INTO #__kunena_user_categories (user_id, category_id, role)
						VALUES ({$item->user_id}, {$item->category_id}, {$item->role})
						ON DUPLICATE KEY UPDATE role={$item->role}";
					break;
				case 'usercategories_allreadtime':
					$query = "INSERT INTO #__kunena_user_categories (user_id, category_id, allreadtime)
						VALUES ({$item->user_id}, {$item->category_id}, {$item->allreadtime})
						ON DUPLICATE KEY UPDATE allreadtime={$this->db->quote($item->allreadtime)}";
					break;
				case 'usercategories_subscribed':
					$query = "INSERT INTO #__kunena_user_categories (user_id, category_id, subscribed)
						VALUES ({$item->user_id}, {$item->category_id}, {$item->subscribed})
						ON DUPLICATE KEY UPDATE subscribed={$item->subscribed}";
					break;
			}

			if (!$query)
			{
				jexit("<br />Empty query:<br />");
			}

			$this->db->setQuery($query);
			$this->db->execute() or die("<br />Invalid query:<br />$query<br />" . $this->db->getErrorMsg());
			$count++;
		}

		$this->commitEnd();

		return $count;
	}

	protected function importUsertopics($option, &$data)
	{
		$this->updateUserFields('usertopics', $data);

		$this->commitStart();
		$count = 0;

		foreach ($data as $item)
		{
			$query = '';

			switch ($option)
			{
				case 'usertopics_allreadtime':
					$query = "INSERT INTO #__kunena_user_read (user_id, topic_id, category_id, message_id, time)
						VALUES ({$item->user_id}, {$item->topic_id}, {$item->category_id}, {$item->message_id}, {$this->db->quote($item->time)})
						ON DUPLICATE KEY UPDATE time={$this->db->quote($item->time)}";
					break;
				case 'usertopics_subscribed':
					$query = "INSERT INTO #__kunena_user_topics (user_id, topic_id, subscribed)
						VALUES ({$item->user_id}, {$item->topic_id}, {$item->subscribed})
						ON DUPLICATE KEY UPDATE subscribed={$item->subscribed}";
					break;
			}

			if (!$query)
			{
				jexit("<br />Empty query:<br />");
			}

			$this->db->setQuery($query);
			$this->db->execute() or die("<br />Invalid query:<br />$query<br />" . $this->db->getErrorMsg());
			$count++;
		}

		$this->commitEnd();

		return $count;
	}

	protected function importDefault($option, &$data, $update = null)
	{
		$this->updateUserFields($option, $data);

		$this->commitStart();
		$count = 0;

		foreach ($data as $item)
		{
			if (!empty($item->copypath) && file_exists($item->copypath))
			{
				// There is attached file to be copied
				switch ($option)
				{
					case 'ranks':
						$destpath = JPATH_ROOT . "/components/com_kunena/template/default/images/ranks/{$item->rank_image}";
						break;
					case 'userprofile':
						$destpath = JPATH_ROOT . "/media/kunena/avatars/{$item->avatar}";
						break;
					default:
				}

				if (!empty($destpath))
				{
					JFile::copy($item->copypath, $destpath);
				}
			}

			// Save row into table
			$table = JTable::getInstance($option, 'KunenaImporterTable');

			if ($update)
			{
				$table->load($item->$update);
			}

			try
			{
				if ($table->save($item) === false)
				{
					throw new Exception($table->getError());
				}
			} catch (Exception $e)
			{
				JLog::add("Kunena Importer save failed: " . $e->getMessage(), JLog::WARNING, 'kunena-import');
				JFactory::getApplication()->enqueueMessage("Error logged: " . $e->getMessage());
			}
			$count++;
		}
		$this->commitEnd();

		return $count;
	}

	protected function importAvatars(&$data)
	{
		return $this->importDefault('userprofile', $data, 'userid');
	}

	protected function importAttachments(&$data)
	{
		$this->updateUserFields('attachments', $data);

		$this->commitStart();
		$count = 0;

		foreach ($data as $item)
		{
			if ($count % 20 == 0)
			{
				@set_time_limit(30);
			}

			$item->folder = 'media/kunena/attachments/' . $item->folder;

			if (file_exists($item->copypath))
			{
				$path = JPATH_ROOT . "/{$item->folder}";

				// Create upload folder and index.html
				if (!JFolder::exists($path) && JFolder::create($path))
				{
					$data = '<html><body></body></html>';
					JFile::write("{$path}/index.html", $data);
				}

				$item->hash = md5_file($item->copypath);
				JFile::copy($item->copypath, "{$path}/{$item->filename}");

				if (file_exists($item->copypaththumb))
				{
					if (!JFolder::exists("{$path}/thumb") && JFolder::create("{$path}/thumb"))
					{
						$data = '<html><body></body></html>';
						JFile::write("{$path}/thumb/index.html", $data);
					}

					JFile::copy($item->copypaththumb, "{$path}/thumb/{$item->filename}");
				}
				$count++;
			}

			$table = JTable::getInstance('attachments', 'KunenaImporterTable');

			if ($table->save($item) === false)
			{
				die("ERROR: " . $table->getError());
			}
		}

		$this->commitEnd();

		return $count;
	}

	protected function importAvatarGalleries(&$data)
	{
		$count = 0;
		foreach ($data as $item => $path)
		{
			if (is_dir($path))
			{
				// Copy gallery
				if (JFolder::copy($path, JPATH_ROOT . "/media/kunena/avatars/gallery/{$item}", '', true))
				{
					$count++;
				}

				// Create index.html
				$contents = '<html><body></body></html>';
				JFile::write(JPATH_ROOT . "/media/kunena/avatars/gallery/{$item}/index.html", $contents);
			}
			elseif (is_file($path))
			{
				if (JFile::copy($path, JPATH_ROOT . "/media/kunena/avatars/gallery/{$item}", '', true))
				{
					$count++;
				}
			}
		}

		return $count;
	}

	protected function importMessages(&$messages)
	{
		// Get external user information
		$extids = array();
		foreach ($messages as $message)
		{
			if (!empty($message->userid))
			{
				$extids[$message->userid] = $message->userid;
			}

			if (!empty($message->modified_by))
			{
				$extids[$message->modified_by] = $message->modified_by;
			}
		}

		$this->loadUsers($extids);

		$this->commitStart();
		$count = 0;

		foreach ($messages as $message)
		{
			if ($message->userid)
			{
				$user = $this->getUser($message->userid);
				if ($user->extid && $user->lastvisitDate < $message->time - 86400)
				{
					// user MUST have been in the forum in the past 24 hours, update last visit..
					$extuser = JTable::getInstance('ExtUser', 'KunenaImporterTable');
					$extuser->load($message->userid);
					$extuser->lastvisitDate = $this->useridmap[$message->userid]->lastvisitDate = $message->time;
					$extuser->save($extuser->getProperties());
				}
				$message->userid = $user->userid;
			}

			$message->time += $this->timedelta;

			if ($message->modified_time)
			{
				$message->modified_time += $this->timedelta;
			}

			if ($message->modified_by)
			{
				$user                 = $this->getUser($message->modified_by);
				$message->modified_by = $user->userid;
			}

			if ($message->userid > 0 && (empty($message->email) || empty($message->name)))
			{
				$user = JUser::getInstance($message->userid);

				if (empty($message->email))
				{
					$message->email = $user->email;
				}

				if (empty($message->name))
				{
					$message->name = $user->username;
				}
			}

			$msgtable = JTable::getInstance('KunenaMessages', 'Table');
			$msgtable->bind($message);

			if (!$msgtable->check() || !$msgtable->store())
			{
				echo("ERROR: " . $msgtable->getError());
			} //FIXME

			$count++;
		}
		$this->commitEnd();

		$this->updateCatStats();

		return $count;
	}

	public function importUserGroups(&$groups)
	{
		$count = 0;
		foreach ($groups as $group)
		{
			$count++;
			$table = JTable::getInstance('Usergroup');

			if ($table->load($group->id))
			{
				if ($group->title == $table->title)
				{
					continue;
				}

				// TODO: make sure that user groups do not overlap (1..9 are reserved by Joomla)
				throw new Exception(sprintf('User Group %d: %s already exists!', $table->id, $table->title));
			}

			$query = "INSERT INTO #__usergroups SET id={$group->id}";
			$this->db->setQuery($query);
			$this->db->execute() or die("<br />Invalid query:<br />$query<br />" . $this->db->getErrorMsg());

			$table->bind($group);

			if (!$table->check() || !$table->store())
			{
				echo("ERROR: " . $table->getError());
			} //FIXME
		}

		return $count;
	}

	protected function loadUsers(&$extids)
	{
		$extuser         = JTable::getInstance('ExtUser', 'KunenaImporterTable');
		$this->useridmap = $extuser->loadIdMap($extids);
	}

	protected function getUser($extid)
	{
		if (isset($this->useridmap[$extid]))
		{
			$user         = $this->useridmap[$extid];
			$user->userid = $user->id ? $user->id : -$extid;
		}
		else
		{
			$user                = new StdClass();
			$user->id            = empty($this->useridmap) ? $extid : 0;
			$user->userid        = empty($this->useridmap) ? $extid : -$extid;
			$user->extid         = empty($this->useridmap) ? 0 : $extid;
			$user->lastvisitDate = JFactory::getDate()->toUnix();
		}

		return $user;
	}

	public function createUser(KunenaImporterTableExtUser $extuser)
	{
		if ($extuser->id)
		{
			return 0;
		}

		$data = get_object_vars($extuser);

		if (empty($data['password2']))
		{
			unset($data['password']);
		}

		$user = new JUser();

		if (!$user->bind($data))
		{
			jexit('Error binding user');
		}

		$this->setUserGroup($user, $extuser->usertype);

		if (!$user->save())
		{
			return $user->getError();
		}

		$data['id'] = $user->id;

		if (!$extuser->save($data))
		{
			jexit('Error saving extuser');
		}

		return $user->id;
	}

	public function setUserGroup($user, $usertype)
	{
		if (!isset($this->usertypes[$usertype]))
		{
			$usertype = 'Registered';
		}

		$groupid      = $this->usertypes[$usertype];
		$user->groups = array($usertype => $groupid);
	}

	public function updateUserData($oldid, $newid, $replace = false)
	{
		if (!$oldid)
		{
			return false;
		}

		if ($replace)
		{
			$this->db->setQuery("DELETE FROM `#__kunena_users` WHERE `userid` = {$this->db->quote($oldid)}");
			$this->db->execute();
		}

		$queries[] = "UPDATE `#__kunena_announcement` SET `created_by` = {$this->db->quote($newid)} WHERE `created_by` = {$this->db->quote($oldid)}";
		$queries[] = "UPDATE `#__kunena_attachments` SET `userid` = {$this->db->quote($newid)} WHERE `userid` = {$this->db->quote($oldid)}";
		$queries[] = "UPDATE `#__kunena_keywords_map` SET `user_id` = {$this->db->quote($newid)} WHERE `user_id` = {$this->db->quote($oldid)}";
		$queries[] = "UPDATE `#__kunena_topics` SET `first_post_userid` = {$this->db->quote($newid)} WHERE `first_post_userid` = {$this->db->quote($oldid)}";
		$queries[] = "UPDATE `#__kunena_topics` SET `last_post_userid` = {$this->db->quote($newid)} WHERE `last_post_userid` = {$this->db->quote($oldid)}";
		$queries[] = "UPDATE `#__kunena_messages` SET `userid` = {$this->db->quote($newid)} WHERE `userid` = {$this->db->quote($oldid)}";
		$queries[] = "UPDATE `#__kunena_messages` SET `modified_by` = {$this->db->quote($newid)} WHERE `modified_by` = {$this->db->quote($oldid)}";
		$queries[] = "UPDATE `#__kunena_polls_users` SET `userid` = {$this->db->quote($newid)} WHERE `userid` = {$this->db->quote($oldid)}";
		$queries[] = "UPDATE `#__kunena_sessions` SET `userid` = {$this->db->quote($newid)} WHERE `userid` = {$this->db->quote($oldid)}";
		$queries[] = "UPDATE `#__kunena_thankyou` SET `userid` = {$this->db->quote($newid)} WHERE `userid` = {$this->db->quote($oldid)}";
		$queries[] = "UPDATE `#__kunena_thankyou` SET `targetuserid` = {$this->db->quote($newid)} WHERE `targetuserid` = {$this->db->quote($oldid)}";
		// FIXME: 1062 Duplicate entry '552-0' for key 'PRIMARY' SQL=UPDATE `j25_kunena_user_categories` SET `user_id` = '552' WHERE `user_id` = '-12'
		// FIXME: when there's already existing column for the user.
		$queries[] = "UPDATE `#__kunena_user_categories` SET `user_id` = {$this->db->quote($newid)} WHERE `user_id` = {$this->db->quote($oldid)}";
		$queries[] = "UPDATE `#__kunena_user_read` SET `user_id` = {$this->db->quote($newid)} WHERE `user_id` = {$this->db->quote($oldid)}";
		$queries[] = "UPDATE `#__kunena_user_topics` SET `user_id` = {$this->db->quote($newid)} WHERE `user_id` = {$this->db->quote($oldid)}";
		$queries[] = "UPDATE `#__kunena_users_banned` SET `userid` = {$this->db->quote($newid)} WHERE `userid` = {$this->db->quote($oldid)}";
		$queries[] = "UPDATE `#__kunena_users_banned` SET `created_by` = {$this->db->quote($newid)} WHERE `created_by` = {$this->db->quote($oldid)}";
		$queries[] = "UPDATE `#__kunena_users_banned` SET `modified_by` = {$this->db->quote($newid)} WHERE `modified_by` = {$this->db->quote($oldid)}";
		$queries[] = "UPDATE `#__kunena_users` SET `userid` = {$this->db->quote($newid)} WHERE `userid` = {$this->db->quote($oldid)}";

		foreach ($queries as $query)
		{
			$this->db->setQuery($query);
			$error = null;

			try
			{
				$this->db->execute();

				// Joomla 2.5
				if ($this->db->getErrorNum())
				{
					$error = $this->db->getErrorMsg();
				}
			} catch (Exception $e)
			{
				$error = $e->getMessage();
			}

			if ($error)
			{
				$app = JFactory::getApplication();
				$app->enqueueMessage("WARNING: Userid {$newid} is already in use! Cannot map user to it ($error).", 'notice');

				return false;
			}
		}

		return true;
	}
}
