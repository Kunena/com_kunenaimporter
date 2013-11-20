<?php
/**
 * Kunena Importer component
 * @package Kunena.com_kunenaimporter
 *
 * @copyright (C) 2008 - 2013 Kunena Team. All rights reserved.
 * @license http://www.gnu.org/copyleft/gpl.html GNU/GPL
 * @link http://www.kunena.org
 **/
defined('_JEXEC') or die();

jimport('joomla.application.component.controller');
jimport('joomla.error.profiler');

// Define constants for all pages
define('COM_KUNENAIMPORTER_BASEDIR', __DIR__);
define('COM_KUNENAIMPORTER_BASEURL', JURI::base(true) . '/index.php?option=com_kunenaimporter');

/**
 * Kunena importer Controller
 */
class KunenaImporterController extends JControllerLegacy {
	/**
	 * Hold a JInput object for easier access to the input variables.
	 *
	 * @var    JInput
	 * @todo Needed for Joomla 2.5 compatibility
	 */
	protected $input;

	public function __construct($config = array()) {
		@set_time_limit(120);

		$this->input = JFactory::getApplication()->input;

		$this->item_type = 'Default';
		$this->addModelPath(COM_KUNENAIMPORTER_BASEDIR . '/models');
		$this->addModelPath(COM_KUNENAIMPORTER_BASEDIR . '/export');
		parent::__construct();
		$this->registerTask('start', 'start');
		$this->registerTask('truncatemap', 'truncatemap');
		$this->registerTask('mapusers', 'mapusers');
		$this->registerTask('stopmapping', 'stopmapping');
		$this->registerTask('select', 'selectuser');
		$this->registerTask('import', 'importforum');
		$this->registerTask('stopimport', 'stopimport');
		$this->registerTask('truncate', 'truncatetable');
	}

	/**
	 * This task gets run first time user users component
	 */
	public function start() {
		$app = JFactory::getApplication();
		if (!JSession::checkToken('request')) {
			$app->enqueueMessage(JText::_('COM_KUNENAIMPORTER_ERROR_TOKEN'), 'error');
			$this->redirectBack();
		}
		$component = JComponentHelper::getComponent('com_kunenaimporter');
		$params = $component->params;
		$params->set('path', '');
		$forum = $this->input->getString('select', '');
		$success = false;
		$exporter = null;
		if ($forum) {
			$exporter = $this->getModel($forum, 'KunenaimporterExport');
			if ($exporter) $success = $exporter->detectComponent();
		}
		if (!$success) {
			$app->enqueueMessage(JText::sprintf("Component '%s' was not detected!", $exporter ? $exporter->exttitle : $forum), 'error');
			if (!$exporter || !$exporter->external) $this->redirectBack();
		}

		if ($params->get('extforum') != $forum) {
			$table = JTable::getInstance('extension');
			$success = $table->load(array('element'=>'com_kunenaimporter'));
			if (!$success) {
				JError::raiseWarning(500, 'Not a valid component');
				return false;
			}
			$post = array('params' => array('extforum'=>$forum, 'path'=>$exporter->getPath(), 'usermode'=>'joomla', 'useradd'=>'no'));
			$table->bind($post);
			if (!$table->save($post)) {
				$app->enqueueMessage(JText::_('Saving configuration failed!'), 'error');
				$this->redirectBack();
			}
			$app->setUserState('com_kunenaimporter.state', null);
			$app->setUserState('com_kunenaimporter.Users', null);
			$importer = $this->getModel('import');
			$options = $importer->getImportOptions();
			foreach($options as $option) {
				$app->setUserState('com_kunenaimporter.' . $option, -1);
			}
		}

		$this->setredirect('index.php?option=com_kunenaimporter');

		return true;
	}

	public function stopmapping() {
		$this->setredirect('index.php?option=com_kunenaimporter&view=users');
	}

	public function stopimport() {
		$this->setredirect('index.php?option=com_kunenaimporter');
	}

	public function truncatetable() {
		if (!$this->checkDependencies()) return;

		$app = JFactory::getApplication();

		$component = JComponentHelper::getComponent('com_kunenaimporter');
		$params = $component->params;
		$newparams = $this->input->post->get('params', array(), 'array');
		if (!empty($newparams)) {
			foreach ($newparams as $param=>$value) {
				if ($params->get($param) != $value) {
					$this->save();
					break;
				}
			}
		}

		$importer = $this->getModel('import');
		$options = $importer->getImportOptions();
		$state = $this->getParams();
		$optlist = array();
		foreach($options as $option) {
			if (isset($state [$option])) {
				$app->setUserState('com_kunenaimporter.' . $option, -1);
				$importer->truncateData($option);
				$optlist[] = $option;
			}
		}

		$app->enqueueMessage('Deleted ' . implode(', ', $optlist));
		$this->setredirect('index.php?option=com_kunenaimporter');
	}

	public function truncatemap() {
		if (!$this->checkDependencies()) return;

		$importer = $this->getModel('import');
		$importer->truncateData ('users');
		$app = JFactory::getApplication();
		$app->setUserState('com_kunenaimporter.users', -1);
		$app->setUserState('com_kunenaimporter.mapusers', -1);
		$app->setUserState('com_kunenaimporter.createusers', -1);
		$app->setUserState('com_kunenaimporter.Users', 0);
		$app->enqueueMessage('Deleted user mapping');
		$this->setredirect('index.php?option=com_kunenaimporter&view=users');
	}

	public function mapusers() {
		if (!$this->checkDependencies()) return;

		$limit = 100;

		$app = JFactory::getApplication();

		$component = JComponentHelper::getComponent('com_kunenaimporter');
		$params = $component->params;
		$extforum = $params->get('extforum');
		$exporter = $this->getModel($extforum ? $extforum : 'base', 'KunenaimporterExport');
		$success = $exporter->detect();
		$errormsg = $exporter->getError();
		$importer = $this->getModel('import');

		if (!$success || $errormsg)
			return;

		$empty = array('start'=>0, 'all'=>0, 'new'=>0, 'conflict'=>0, 'failed'=>0, 'total'=>0);
		$result = $app->getUserState('com_kunenaimporter.MapUsersRes', $empty);
		do {
			$result = $importer->mapUsers($result, $limit);
			$app->setUserState('com_kunenaimporter.MapUsers', intval($result['all']));
			$app->setUserState('com_kunenaimporter.MapUsersRes', $result);
			$timeout = $this->checkTimeout();
		} while ($result['now'] && ! $timeout);

		if ($timeout) {
			$view = '&view=mapusers';
		} else {
			$view = '&view=users';
			$app->enqueueMessage("Mapped {$result['new']}/{$result['total']} unmapped users. Conflicts: {$result['conflict']}. Errors: {$result['failed']}.");
			$app->setUserState('com_kunenaimporter.MapUsers', 0);
			$app->setUserState('com_kunenaimporter.MapUsersRes', $empty);
		}
		$this->setredirect('index.php?option=com_kunenaimporter' . $view);
	}

	public function selectuser() {
		if (!$this->checkDependencies()) return;

		$extid = $this->input->getInt('extid', 0);
		$cid = $this->input->post->get('cid', array(0), 'array');
		$userdata['id'] = array_shift($cid);
		if ($userdata['id'] == 'NEW') {
			$userdata['id'] = 0;
		} elseif (!intval($userdata['id'])) {
			$this->setredirect('index.php?option=com_kunenaimporter&view=users');
			return;
		} elseif ($userdata['id'] < 0) {
			$userdata['id'] = $this->input->getInt('userid', 0);
		}
		$replace = $this->input->getInt('replace', 0);

		require_once __DIR__ . '/models/kunena.php';
		$importer = $this->getModel('import');

		$extuser = JTable::getInstance('ExtUser', 'KunenaImporterTable');
		$extuser->load($extid);
		$success = true;
		$oldid = $extuser->id;
		if ($oldid > 0) $importer->updateUserData($oldid, -$extid);
		if ($userdata['id'] == 0) {
			$userdata['id'] = $importer->createUser($extuser);
			if (!is_numeric($userdata ['id'])) {
				$this->setredirect('index.php?option=com_kunenaimporter&view=users', $userdata['id'], 'notice');
				return;
			}
		}
		if ($userdata['id'] > 0) $success = $importer->updateUserData(-$extid, $userdata['id'], $replace);
		if ($success && $extuser->save($userdata) === false) {
			die("ERROR: Saving external data for {$userdata['username']} failed: " . $extuser->getError() . "<br />");
			//$importer->updateUserData($userdata['id'], $oldid);
		}
		if (!$success) {
			$importer->updateUserData(-$extid, $oldid);
		}

		$this->setredirect('index.php?option=com_kunenaimporter&view=users');
	}

	public function importforum() {
		if (!$this->checkDependencies()) return;

		$limit = 500;
		$timeout = false;

		$app = JFactory::getApplication();

		$component = JComponentHelper::getComponent('com_kunenaimporter');
		$params = $component->params;
		$newparams = $this->input->post->get('params', array(), 'array');
		if (!empty($newparams)) {
			foreach ($newparams as $param=>$value) {
				if ($params->get($param) != $value) {
					$this->save();
					$this->setredirect('index.php?option=com_kunenaimporter', 'Configuration saved. Please try again.', 'notice');
					return;
				}
			}
		}

		$extforum = $params->get('extforum');
		$exporter = $this->getModel($extforum ? $extforum : 'base', 'KunenaimporterExport');
		$success = $exporter->detect();
		$errormsg = $exporter->getError();
		$importer = $this->getModel('import');

		$options = $importer->getImportOptions();
		$state = $this->getParams();

		if (!$success || $errormsg)
			return;

		foreach($options as $option) {
			$start = (int) $app->getUserState('com_kunenaimporter.' . $option);
			$lastkey = $start > 0 ? (int) $app->getUserState('com_kunenaimporter.lastkey' . $option) : 0;
			if (isset($state [$option])) {
				// Whether to truncate Joomla users table
				$truncatejoomla = $exporter->external && $params->get('usermode') == 'external';
				do {
					if ($start < 0 || $state [$option]) {
						$importer->truncateData($option, $truncatejoomla);
						$state [$option] = $start = 0;
					}
					$data = $exporter->exportData($option, $start, $limit, $lastkey);
					$icount = $importer->importData($option, $data);
					$count = count($data);
					$start += $count;
					// Get the last key if it exists. Allows to speed up the queries consisting of primary key.
					if (end($data) !== false) {
						$lastkey = key($data);
					}

					if ($option == 'createusers') {
						$app->setUserState('com_kunenaimporter.mapusers', $app->getUserState('com_kunenaimporter.mapusers')+$icount);
					}
					$app->setUserState('com_kunenaimporter.' . $option, $start);
					$app->setUserState('com_kunenaimporter.lastkey' . $option, $lastkey);
					$timeout = $this->checkTimeout();
					unset($data);
				} while($count && !$timeout);
			}
			if ($timeout)
				break;
		}

		$message = null;
		$view = '';
		if ($timeout)
			$view = '&view=import';
		else {
			$message = "Import done!";
		}
		$app->setUserState('com_kunenaimporter.state', $state);
		$this->setredirect('index.php?option=com_kunenaimporter' . $view, $message);

	/*
		// Check errors
		$query = "SELECT * FROM `#__kunenaimporter_users` WHERE userid=0 OR conflict>0 OR error!=''";
		$db->setQuery($query);
		$userlist = $db->loadObjectList();
		if (count($userlist)) {
			echo "<ul>";
			foreach ($userlist as $user) {
				echo "<li>";
				if ($user->userid == 0) {
					$error = JText::_($user->error);
					echo "<b>SAVING USER FAILED:</b> $user->extname ($user->extuserid):  $error<br />";
				} else {
					echo "<b>USERNAME CONFLICT:</b> $user->extname ($user->extuserid): $user->userid == $user->conflict<br />";
				}
				echo "</li>";
			}
			echo "</ul>";
		}
*/
	}

	public function save() {
		$component = 'com_kunenaimporter';

		$table = JTable::getInstance('extension');
		$success = $table->load(array('element'=>'com_kunenaimporter'));
		if (! $success) {
			JError::raiseWarning(500, 'Not a valid component');
			return false;
		}

		$post = JRequest::get('post');
		$post['option'] = $component;
		$table->bind($post);

		if ($table->save($post)) {
			$msg = JText::_('Configuration Saved');
			$type = 'message';
		} else {
			$msg = JText::_('Error Saving Configuration');
			$type = 'notice';
		}

		// Check the table in so it can be edited.... we are done with it anyway
		$link = 'index.php?option=com_kunenaimporter';
		$this->setRedirect($link, $msg, $type);

		return true;
	}

	public function display($cachable = false, $urlparams = array()) {
		$document = JFactory::getDocument();
		$document->addStyleSheet('components/com_kunenaimporter/assets/importer.css');

		$document->setTitle(JText::_('Kunena Forum Importer'));
		JToolBarHelper::title(JText::_('Forum Importer'), 'kunenaimporter.png');

		$this->checkDependencies();
		$component = JComponentHelper::getComponent('com_kunenaimporter');
		$params = $component->params;
		$forum = $params->get('extforum');
		if (!$forum) {
			$cmd = 'start';
		}

		$cmd = !empty($cmd) ? $cmd : $this->input->getCmd('view', 'default');
		$template_path = COM_KUNENAIMPORTER_BASEDIR .'/template/'.
			(version_compare(JVERSION, '3.0', '>') ? 'joomla3' : 'joomla2') .'/'. $cmd;

		$view = $this->getView($cmd, 'html', '', array('template_path'=>$template_path));
		$component = JComponentHelper::getComponent('com_kunenaimporter');
		$params = $component->params;
		$model = $this->getModel('import');
		$view->setModel($model, true);
		$extforum = $params->get('extforum');
		$export = $this->getModel($extforum ? $extforum : 'base', 'KunenaimporterExport');
		$view->setModel($export, false);

		if ($cmd != 'start') {
			JSubMenuHelper::addEntry(JText::_('Choose Your Software'), 'index.php?option=com_kunenaimporter&view=start', $cmd == 'start');
			JSubMenuHelper::addEntry(JText::_('Importer Configuration'), 'index.php?option=com_kunenaimporter&view=default', $cmd == 'default');
			if ($export->external) {
				JSubMenuHelper::addEntry(JText::_('Migrate Users'), 'index.php?option=com_kunenaimporter&view=users', $cmd == 'users');
			}
		}

		$view->display();
	}

	protected function checkTimeout() {
		static $start = null;

		list($usec, $sec) = explode(' ', microtime());
		$time = (( float) $usec + (float) $sec);

		if (empty($start))
			$start = $time;

		if ($time - $start < 5)
			return false;
		return true;
	}

	protected function getParams() {
		$app = JFactory::getApplication();
		$form = $this->input->getBool('form');

		if ($form) {
			$state = $this->input->post->get('cid', array(), 'array');
			$app->setUserState('com_kunenaimporter.state', $state);
		} else {
			$state = $app->getUserState('com_kunenaimporter.state');
			if (!is_array($state)) {
				$state = array();
			}
			$this->input->post->set('cid', $state);
		}
		return $state;
	}

	protected function redirectBack() {
		$httpReferer = $this->input->server->getString('HTTP_REFERER', JURI::base(true));
		JFactory::getApplication()->redirect($httpReferer);
	}

	protected function checkDependencies() {
		// Test if Kunena is installed and if the minimum version requirement is met
		$minKunenaVersion = '3.0.93';
		if (!class_exists('KunenaForum') || !KunenaForum::isCompatible($minKunenaVersion)) {
			JFactory::getApplication()->enqueueMessage( JText::sprintf('COM_KUNENAIMPORTER_DEPENDENCY_FAIL', $minKunenaVersion), 'error');
			return false;
		}
		KunenaForum::setup();
		return true;
	}
}
