<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Component\Importer\Administrator\View\Options;

\defined('_JEXEC') or die;

use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Kunena\Component\Importer\Administrator\Exporter\Exporter;
use Kunena\Component\Importer\Administrator\Exporter\ExporterFactory;
use Kunena\Component\Importer\Administrator\Helper\ImporterState;
use Kunena\Component\Importer\Administrator\Model\ImportModel;

/**
 * The import options of the chosen forum, with their progress.
 *
 * @since  8.0.0
 */
class HtmlView extends BaseHtmlView
{
    public Exporter $exporter;

    public ?Form $form = null;

    /** @var array<int, array{name: string, task: string, desc: string, status: int, total: int}> */
    public array $options = [];

    /** @var array<int, array{0: string, 1: string, 2: ?bool}> */
    public array $messages = [];

    public string $errormsg = '';

    public bool $canAdmin = false;

    /** @var array{time?: string, findings?: array} The last check of the forum before the import. */
    public array $check = [];

    /** @var array The report of the import (ImportModel::getReport()). */
    public array $report = [];

    public function display($tpl = null): void
    {
        $state          = ImporterState::getInstance();
        $this->exporter = ExporterFactory::create((string) $state->getParam('extforum'));
        $this->canAdmin = $this->getCurrentUser()->authorise('core.admin', 'com_kunenaimporter');

        if ($this->exporter->external) {
            Form::addFormPath(JPATH_ADMINISTRATOR . '/components/com_kunenaimporter/forms');
            $this->form = Form::getInstance('com_kunenaimporter.settings', 'settings', ['control' => 'jform']);
            $this->form->bind($state->getParams()->toArray());
        }

        if ($this->exporter->detect() && !$this->exporter->getError()) {
            $importer      = new ImportModel();
            $this->options = $this->exporter->getExportOptions($importer);
            $this->report  = $importer->getReport($this->options);
        }

        $this->check = (array) json_decode((string) $state->get('check', ''), true);

        $this->errormsg = $this->exporter->getError();
        $this->messages = $this->exporter->getMessages();

        // The path which the exporter found is kept.
        $state->save();

        $this->addToolbar();

        $this->getDocument()->getWebAssetManager()->getRegistry()->addExtensionRegistryFile('com_kunenaimporter');
        $this->getDocument()->getWebAssetManager()->useStyle('com_kunenaimporter.importer');

        parent::display($tpl);
    }

    private function addToolbar(): void
    {
        ToolbarHelper::title(Text::sprintf('COM_KUNENAIMPORTER_TITLE_OPTIONS', $this->exporter->exttitle ?: Text::_('COM_KUNENAIMPORTER')), 'upload');

        if (!$this->errormsg) {
            ToolbarHelper::custom('check', 'search', '', 'COM_KUNENAIMPORTER_TOOLBAR_CHECK', false);
            ToolbarHelper::custom('import', 'upload', '', 'COM_KUNENAIMPORTER_TOOLBAR_IMPORT', false);
            ToolbarHelper::custom('truncate', 'delete', '', 'COM_KUNENAIMPORTER_TOOLBAR_TRUNCATE', false);
        }

        if ($this->form && $this->canAdmin) {
            ToolbarHelper::custom('save', 'save', '', 'COM_KUNENAIMPORTER_TOOLBAR_SAVE_SETTINGS', false);
        }

        if ($this->exporter->external) {
            ToolbarHelper::link('index.php?option=com_kunenaimporter&view=users', 'COM_KUNENAIMPORTER_TOOLBAR_USERS', 'users');
        }

        ToolbarHelper::link('index.php?option=com_kunenaimporter&view=start', 'COM_KUNENAIMPORTER_TOOLBAR_CHOOSE', 'arrow-left');
    }
}
