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
defined('_JEXEC') or die ();

if (!JFactory::getUser()->authorise('core.manage', 'com_kunenaimporter'))
{
	throw new RuntimeException(JText::_('JERROR_ALERTNOAUTHOR'), 400);
}

// Setup error logging.
$now = new JDate();
jimport('joomla.error.log');

$options    = array('logger' => 'w3c', 'text_file' => "kunenaimport-{$now->format('Ymd')}.php");
$categories = array('kunena-import');
$levels     = JDEBUG ? JLog::ALL : JLog::EMERGENCY | JLog::ALERT | JLog::CRITICAL | JLog::ERROR | JLog::WARNING | JLog::NOTICE | JLog::INFO;

JLog::addLogger($options, $levels, $categories);


// Initialize the controller.
require_once JPATH_COMPONENT . '/controller.php';
JLoader::register('KunenaimporterState', JPATH_COMPONENT . '/helper/state.php');

$controller = new KunenaImporterController();
$input      = JFactory::getApplication()->input;

// Perform the Request task.
$controller->execute($input->getCmd('task'));
$controller->redirect();
