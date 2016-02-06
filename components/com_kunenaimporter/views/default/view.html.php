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

// Import Joomla! libraries
jimport('joomla.application.component.view');
jimport('joomla.html.pane');

class KunenaimporterViewDefault extends JViewLegacy
{

	function display($tpl = null)
	{
		KunenaForum::setup();
		KunenaFactory::loadLanguage('com_kunena');
		KunenaFactory::loadLanguage('com_kunena.controllers', 'admin');
		KunenaFactory::loadLanguage('com_kunena.models', 'admin');
		KunenaFactory::loadLanguage('com_kunena.views', 'admin');
		KunenaFactory::loadLanguage('com_kunena.sys', 'admin');

		$component = JComponentHelper::getComponent('com_kunenaimporter');
		$params    = $component->params;

		$importer = $this->getModel('import');
		$extforum = $params->get('extforum');
		$exporter = $this->getModel('export');

		$this->title = $exporter->exttitle;

		if ($exporter->external)
		{
			jimport('joomla.form.form');

			// Add the search path for the admin component config.xml file.
			JForm::addFormPath(JPATH_ADMINISTRATOR . '/components/com_kunenaimporter');

			// Get the form.
			$form = JForm::getInstance('com_config.component', 'config', array('control' => 'params', 'load_data' => false), false, '/config');

			// Bind the form to the data.

			if ($form && $params)
			{
				$form->bind($params);
			}

			$this->form = $form;
		}

		$this->options = '';

		if (is_object($exporter))
		{

			$success  = $exporter->detect();
			$errormsg = $exporter->getError();

			if ($success && !$errormsg)
			{
				$options       = $exporter->getExportOptions($importer);
				$this->options = $options;
			}

			$messages       = $exporter->getMessages();
			$this->messages = $messages;
		}
		else
		{
			$errormsg = 'Exporter not found!';
		}

		$this->errormsg = $errormsg;
		JToolBarHelper::link('index.php?option=com_kunenaimporter&view=start', 'back', 'back');

		if (!$errormsg)
		{

			JToolBarHelper::custom('import', 'upload', 'upload', JText::_('Import'), false);

			if (version_compare(JVERSION, '3.0', '>'))
			{
				$uri = 'index.php?option=com_kunena&view=tools&task=recount&format=json&' . JSession::getFormToken() . '=1';
				$bar = JToolbar::getInstance('toolbar');
				$layout = KunenaLayout::factory('Button/AjaxTask')
					->set('title', JText::_('COM_KUNENA_A_RECOUNT'))
					->set('uri', $uri)
					->set('dataTarget', '#recountModal')
					->set('dataForm', '#hiddenForm')
					->set('class', '');

				$bar->appendButton('Custom', $layout, 'recount');
			}
			else
			{
				JToolBarHelper::custom('recount', 'apply.png', 'apply_f2.png', 'COM_KUNENA_A_RECOUNT', false);
			}

			JToolBarHelper::custom('truncate', 'delete', 'delete', JText::_('Truncate'), false);
			JToolBarHelper::divider();
		}

		if ($exporter->external)
		{
			JToolBarHelper::save('save', JText::_('Save Settings'));
		}

		parent::display($tpl);
	}
}
