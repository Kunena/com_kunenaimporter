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
defined('_JEXEC') or die();

// Import Joomla! libraries
jimport('joomla.application.component.view');

class KunenaimporterViewImport extends JViewLegacy
{

	function display($tpl = null)
	{
		$component = JComponentHelper::getComponent('com_kunenaimporter');
		$params    = $component->params;
		$importer  = $this->getModel('import');
		$exporter  = $this->getModel('export');
		$success   = $exporter->detect();
		$errormsg  = $exporter->getError();
		$messages  = $exporter->getMessages();

		if (!$success || $errormsg)
		{
			$status    = 'fail';
			$statusmsg = '???';
			$action    = '<a href="' . JRoute::_(COM_KUNENAIMPORTER_BASEURL) . '">Check again</a>';
		}
		else
		{
			$status    = 'success';
			$statusmsg = 'NONE';
			$action    = '<a href="' . JRoute::_(COM_KUNENAIMPORTER_BASEURL . '&view=import') . '">Import</a>';
		}

		if (!$errormsg)
		{
			$options       = $exporter->getExportOptions($importer);
			$this->options = $options;
		}

		$this->params    = $params;
		$this->errormsg  = $errormsg;
		$this->messages  = $messages;
		$this->status    = $status;
		$this->statusmsg = $statusmsg;
		$this->action    = $action;

		if (!$errormsg)
		{
			JToolBarHelper::custom('import', 'upload', 'upload', JText::_('Import'), false);
		}

		JToolBarHelper::custom('stopimport', 'cancel', 'cancel', JText::_('Cancel'), false);
		$document = JFactory::getDocument();
		$document->addScriptDeclaration("setTimeout(\"location='" . JRoute::_(COM_KUNENAIMPORTER_BASEURL . '&task=import') . "'\", 500);");

		parent::display($tpl);
	}
}
