<?php
/**
 * Kunena Importer component
 *
 * @package       Kunena.com_kunenaimporter
 *
 * @copyright (C) 2008 - 2015 Kunena Team. All rights reserved.
 * @license       http://www.gnu.org/copyleft/gpl.html GNU/GPL
 * @link          http://www.kunena.org
 **/
defined('_JEXEC') or die ();

// Access check in Joomla! 2.5.
if (!JFactory::getUser()->authorise('core.manage', 'com_kunenaimporter'))
{
	return JError::raiseError(403, JText::_('JERROR_ALERTNOAUTHOR'));
}

// Setup error logging.
$now = new JDate();
jimport('joomla.error.log');

$options    = array('logger' => 'w3c', 'text_file' => "kunenaimport-{$now->format('Ymd')}.php");
$categories = array('kunena-import');
$levels     = JDEBUG ? JLog::ALL : JLog::EMERGENCY | JLog::ALERT | JLog::CRITICAL | JLog::ERROR | JLog::WARNING | JLog::NOTICE | JLog::INFO;

JLog::addLogger($options, $levels, $categories);

JLoader::register('KunenaimporterState', JPATH_COMPONENT . '/helper/state.php');

// Initialize the controller.
require_once JPATH_COMPONENT . '/controller.php';

$controller = new KunenaImporterController();
$input      = JFactory::getApplication()->input;

// Perform the Request task.
$controller->execute($input->getCmd('task'));
$controller->redirect();
