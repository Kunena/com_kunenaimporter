<?php
/**
 * Kunena Importer component
 *
 * @package    Kunena.com_knenaimporter
 *
 * @copyright  (C) 2008 - 2016 Kunena Team. All rights reserved.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU/GPL
 * @link       http://www.kunena.org
 **/
defined('_JEXEC') or die();

jimport('joomla.application.component.controller');
jimport('joomla.error.profiler');

// Define constants for all pages
define('COM_KUNENAIMPORTER_BASEDIR', __DIR__);
define('COM_KUNENAIMPORTER_BASEURL', JURI::base(true) . '/index.php?option=com_kunenaimporter');

/**
 * Kunena importer Controller
 *
 * @since  K4.0
 */
class KunenaImporterController extends JControllerLegacy
{
	/**
	 * Hold a JInput object for easier access to the input variables.
	 *
	 * @var    JInput
	 * @todo Needed for Joomla 2.5 compatibility
	 */
	protected $input;

	/**
	 * KunenaImporterController constructor.
	 *
	 * @param array $config
	 */
	public function __construct($config = array())
	{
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
	public function start()
	{
		$app = JFactory::getApplication();

		if (!JSession::checkToken('request'))
		{
			$app->enqueueMessage(JText::_('COM_KUNENAIMPORTER_ERROR_TOKEN'), 'error');
			$this->redirectBack();
		}

		$state = KunenaimporterState::getInstance();
		$state->setParam('path', '');
		$forum    = $this->input->getString('select', '');
		$success  = false;
		$exporter = null;

		if ($forum)
		{
			$exporter = $this->getModel($forum, 'KunenaimporterExport');

			if ($exporter)
			{
				$success = $exporter->detectComponent();
			}
		}

		if (!$success)
		{
			$app->enqueueMessage(JText::sprintf("Component '%s' was not detected!", $exporter ? $exporter->exttitle : $forum), 'error');

			if (!$exporter || !$exporter->external)
			{
				$this->redirectBack();
			}
		}

		if ($state->getParam('extforum') != $forum)
		{
			$state->setParam('extforum', $forum);
			$state->setParam('path', $exporter->getPath());
			$state->setParam('usermode', 'joomla');
			$state->setParam('useradd', 'no');
			$state->set('state', null);
			$state->set('Users', null);
			$importer = $this->getModel('import');
			$options  = $importer->getImportOptions();

			foreach ($options as $option)
			{
				$state->set($option, -1);
			}
		}

		$state->save();

		$this->setredirect('index.php?option=com_kunenaimporter');

		return true;
	}

	/**
	 *
	 */
	public function stopmapping()
	{
		$this->setredirect('index.php?option=com_kunenaimporter&view=users');
	}

	/**
	 *
	 */
	public function stopimport()
	{
		$this->setredirect('index.php?option=com_kunenaimporter');
	}

	/**
	 * @throws Exception
	 */
	public function truncatetable()
	{
		if (!$this->checkDependencies())
		{
			return;
		}

		$app = JFactory::getApplication();

		$state     = KunenaimporterState::getInstance();
		$newparams = $this->input->post->get('params', array(), 'array');

		if (!empty($newparams))
		{
			foreach ($newparams as $param => $value)
			{
				if ($state->getParam($param) != $value)
				{
					$this->save();
					break;
				}
			}
		}

		$importer = $this->getModel('import');
		$options  = $importer->getImportOptions();
		$params   = $this->getParams();
		$optlist  = array();

		foreach ($options as $option)
		{
			if (isset($params[$option]))
			{
				$state->set($option, -1);
				$importer->truncateData($option);
				$optlist[] = $option;
			}
		}

		$app->enqueueMessage('Deleted ' . implode(', ', $optlist));
		$this->setredirect('index.php?option=com_kunenaimporter');
	}

	/**
	 * @throws Exception
	 */
	public function truncatemap()
	{
		if (!$this->checkDependencies())
		{
			return;
		}

		$importer = $this->getModel('import');
		$importer->truncateData('users');
		$app   = JFactory::getApplication();
		$state = KunenimporterState::getInstance();
		$state->set('Users', -1);
		$state->set('MapUsers', -1);
		$state->set('CreateUsers', -1);
		$state->set('Users', 0);
		$app->enqueueMessage('Deleted user mapping');
		$this->setredirect('index.php?option=com_kunenaimporter&view=users');
	}

	/**
	 * @throws Exception
	 */
	public function mapusers()
	{
		if (!$this->checkDependencies())
		{
			return;
		}

		$limit = 100;

		$app = JFactory::getApplication();

		$component = JComponentHelper::getComponent('com_kunenaimporter');
		$params    = $component->params;
		$extforum  = $params->get('extforum');
		$exporter  = $this->getModel($extforum ? $extforum : 'base', 'KunenaimporterExport');
		$success   = $exporter->detect();
		$errormsg  = $exporter->getError();
		$importer  = $this->getModel('import');
		$state     = KunenaimporterState::getInstance();

		if (!$success || $errormsg)
		{
			return;
		}

		$empty  = array('start' => 0, 'all' => 0, 'new' => 0, 'conflict' => 0, 'failed' => 0, 'total' => 0);
		$result = $app->getUserState('com_kunenaimporter.MapUsersRes', $empty);

		do
		{
			$result = $importer->mapUsers($result, $limit);
			$state->set('MapUsers', intval($result['all']));
			$state->set('MapUsersRes', $result);
			$timeout = $this->checkTimeout();
		} while ($result['now'] && !$timeout);

		if ($timeout)
		{
			$view = '&view=mapusers';
		}
		else
		{
			$view = '&view=users';
			$app->enqueueMessage("Mapped {$result['new']}/{$result['total']} unmapped users. Conflicts: {$result['conflict']}. Errors: {$result['failed']}.");
			$state->set('MapUsers', 0);
			$state->set('MapUsersRes', $empty);
		}

		$this->setredirect('index.php?option=com_kunenaimporter' . $view);
	}

	/**
	 *
	 */
	public function selectuser()
	{
		if (!$this->checkDependencies())
		{
			return;
		}

		$extid          = $this->input->getInt('extid', 0);
		$cid            = $this->input->post->get('cid', array(0), 'array');
		$userdata['id'] = array_shift($cid);

		if ($userdata['id'] == 'NEW')
		{
			$userdata['id'] = 0;
		}
		elseif (!intval($userdata['id']))
		{
			$this->setredirect('index.php?option=com_kunenaimporter&view=users');

			return;
		}
		elseif ($userdata['id'] < 0)
		{
			$userdata['id'] = $this->input->getInt('userid', 0);
		}

		$replace = $this->input->getInt('replace', 0);

		require_once __DIR__ . '/models/kunena.php';
		$importer = $this->getModel('import');

		$extuser = JTable::getInstance('ExtUser', 'KunenaImporterTable');
		$extuser->load($extid);
		$success = true;
		$oldid   = $extuser->id;

		if ($oldid > 0)
		{
			$importer->updateUserData($oldid, -$extid);
		}

		if ($userdata['id'] == 0)
		{
			$userdata['id'] = $importer->createUser($extuser);

			if (!is_numeric($userdata ['id']))
			{
				$this->setredirect('index.php?option=com_kunenaimporter&view=users', $userdata['id'], 'notice');

				return;
			}
		}

		if ($userdata['id'] > 0)
		{
			$success = $importer->updateUserData(-$extid, $userdata['id'], $replace);
		}

		if ($success && $extuser->save($userdata) === false)
		{
			die("ERROR: Saving external data for {$userdata['username']} failed: " . $extuser->getError() . "<br />");
			$importer->updateUserData($userdata['id'], $oldid);
		}

		if (!$success)
		{
			$importer->updateUserData(-$extid, $oldid);
		}

		$this->setredirect('index.php?option=com_kunenaimporter&view=users');
	}

	/**
	 * @throws
	 */
	public function importforum()
	{
		if (!$this->checkDependencies())
		{
			return;
		}

		$limit   = 500;
		$timeout = false;

		$state     = KunenaimporterState::getInstance();
		$newparams = $this->input->post->get('params', array(), 'array');

		if (!empty($newparams))
		{
			foreach ($newparams as $param => $value)
			{
				if ($state->getParam($param) != $value)
				{
					$this->save();
					$this->setredirect('index.php?option=com_kunenaimporter', 'Configuration saved. Please try again.', 'notice');

					return;
				}
			}
		}

		$extforum = $state->getParam('extforum');
		$exporter = $this->getModel($extforum ? $extforum : 'base', 'KunenaimporterExport');
		$success  = $exporter->detect();
		$errormsg = $exporter->getError();
		$importer = $this->getModel('import');

		$options = $importer->getImportOptions();
		$params  = $this->getParams();

		if (!$success || $errormsg)
		{
			return;
		}

		foreach ($options as $option)
		{
			$start   = (int) $state->get($option);
			$lastkey = $start > 0 ? (int) $state->get('lastkey' . $option) : 0;

			if (isset($params[$option]))
			{
				// Whether to truncate Joomla users table
				$truncatejoomla = $exporter->external && $state->getParam('usermode') == 'external';

				do
				{
					if ($start < 0 || $params[$option])
					{
						$importer->truncateData($option, $truncatejoomla);
						$params[$option] = $start = 0;
					}

					$data   = $exporter->exportData($option, $start, $limit, $lastkey);
					$icount = $importer->importData($option, $data);
					$count  = count($data);
					$start += $count;

					// Get the last key if it exists. Allows to speed up the queries consisting of primary key.
					if (end($data) !== false)
					{
						$lastkey = key($data);
					}

					if ($option == 'createusers')
					{
						$state->set('MapUsers', $state->get('MapUsers') + $icount);
					}

					$state->set($option, $start);
					$state->set('lastkey' . $option, $lastkey);
					$timeout = $this->checkTimeout();

					unset($data);
				} while ($count && !$timeout);
			}

			if ($timeout)
			{
				break;
			}
		}

		$message = null;
		$view    = '';

		if ($timeout)
		{
			$view = '&view=import';
		}
		else
		{
			$message = "Import done!";
		}

		$state->set('state', $params);
		$state->save();
		$this->setredirect('index.php?option=com_kunenaimporter' . $view, $message);

	}

	/**
	 * @return bool
	 */
	public function save()
	{
		$component = 'com_kunenaimporter';

		$table   = JTable::getInstance('extension');
		$success = $table->load(array('element' => 'com_kunenaimporter'));

		if (!$success)
		{
			throw new RuntimeException('Importer component not found!', 500);
		}

		$post           = JRequest::get('post');
		$post['option'] = $component;
		$table->bind($post);

		if ($table->save($post))
		{
			$msg  = JText::_('Configuration Saved');
			$type = 'message';
		}
		else
		{
			$msg  = JText::_('Error Saving Configuration');
			$type = 'notice';
		}

		// Check the table in so it can be edited.... we are done with it anyway
		$link = 'index.php?option=com_kunenaimporter';
		$this->setRedirect($link, $msg, $type);

		return true;
	}

	/**
	 * @param bool  $cachable
	 * @param array $urlparams
	 *
	 * @throws Exception
	 */
	public function display($cachable = false, $urlparams = array())
	{
		$document = JFactory::getDocument();
		$document->addStyleSheet('components/com_kunenaimporter/assets/importer.css');

		$document->setTitle(JText::_('Kunena Forum Importer'));
		JToolBarHelper::title(JText::_('Kunena Forum Importer'));

		$this->checkDependencies();
		$component = JComponentHelper::getComponent('com_kunenaimporter');
		$params    = $component->params;
		$forum     = $params->get('extforum');

		if (!$forum)
		{
			$cmd = 'start';
		}

		$cmd           = !empty($cmd) ? $cmd : $this->input->getCmd('view', 'default');
		$template_path = COM_KUNENAIMPORTER_BASEDIR . '/template/' . $cmd;

		$view      = $this->getView($cmd, 'html', '', array('template_path' => $template_path));
		$component = JComponentHelper::getComponent('com_kunenaimporter');
		$params    = $component->params;
		$model     = $this->getModel('import');
		$view->setModel($model, true);
		$extforum = $params->get('extforum');
		$export   = $this->getModel($extforum ? $extforum : 'base', 'KunenaimporterExport');
		$view->setModel($export, false);

		if ($cmd != 'start')
		{
			JSubMenuHelper::addEntry(JText::_('Choose Your Software'), 'index.php?option=com_kunenaimporter&view=start', $cmd == 'start');
			JSubMenuHelper::addEntry(JText::_('Importer Configuration'), 'index.php?option=com_kunenaimporter&view=default', $cmd == 'default');

			if ($export->external)
			{
				JSubMenuHelper::addEntry(JText::_('Migrate Users'), 'index.php?option=com_kunenaimporter&view=users', $cmd == 'users');
			}
		}
		else
		{
			JSubMenuHelper::addEntry(JText::_('Kunena'), 'index.php?option=com_kunena', $cmd == 'default');
			JSubMenuHelper::addEntry(JText::_('Uninstall Importer'), 'index.php?option=com_installer&view=manage&filter[type]=component&filter[search]=Kunena%20Forum%20Importer', $cmd == 'default');
		}

		$view->display();
	}

	/**
	 * @return bool
	 */
	protected function checkTimeout()
	{
		static $start = null;

		list($usec, $sec) = explode(' ', microtime());

		$time = ((float) $usec + (float) $sec);

		if (empty($start))
		{
			$start = $time;
		}

		if ($time - $start < 5)
		{
			return false;
		}

		return true;
	}

	/**
	 * @return array|mixed
	 */
	protected function getParams()
	{
		$form = $this->input->getBool('form');

		$state = KunenaimporterState::getInstance();

		if ($form)
		{
			$values = $this->input->post->get('cid', array(), 'array');
			$state->set('state', $values);
		}
		else
		{
			$values = (array) $state->get('state', array());
			$this->input->post->set('cid', $values);
		}

		return $values;
	}

	/**
	 *
	 * @throws Exception
	 */
	protected function redirectBack()
	{
		$httpReferer = $this->input->server->getString('HTTP_REFERER', JURI::base(true));
		JFactory::getApplication()->redirect($httpReferer);
	}

	/**
	 *
	 * @return bool
	 *
	 * @throws Exception
	 */
	protected function checkDependencies()
	{
		// Test if Kunena is installed and if the minimum version requirement is met
		$minKunenaVersion = '4.0';

		if (!class_exists('KunenaForum') || !KunenaForum::isCompatible($minKunenaVersion))
		{
			JFactory::getApplication()->enqueueMessage(JText::sprintf('COM_KUNENAIMPORTER_DEPENDENCY_FAIL', $minKunenaVersion), 'error');

			return false;
		}

		KunenaForum::setup();

		return true;
	}
}
