<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Component\Importer\Administrator\View\Progress;

\defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Kunena\Component\Importer\Administrator\Exporter\ExporterFactory;
use Kunena\Component\Importer\Administrator\Helper\ImporterState;
use Kunena\Component\Importer\Administrator\Model\ImportModel;

/**
 * The progress of a running import, which continues with the next batch by itself.
 *
 * @since  8.0.0
 */
class HtmlView extends BaseHtmlView
{
    /** @var array<int, array{name: string, task: string, desc: string, status: int, total: int}> */
    public array $options = [];

    /** @var array<string, int> */
    public array $selected = [];

    public string $title = '';

    public string $errormsg = '';

    public string $continueUrl = '';

    public function display($tpl = null): void
    {
        $state    = ImporterState::getInstance();
        $exporter = ExporterFactory::create((string) $state->getParam('extforum'));

        if ($exporter->detect() && !$exporter->getError()) {
            $this->options = $exporter->getExportOptions(new ImportModel());
        }

        $this->title       = (string) $exporter->exttitle;
        $this->errormsg    = $exporter->getError();
        $this->selected    = (array) $state->get('state', []);
        $this->continueUrl = Route::_('index.php?option=com_kunenaimporter&task=import&' . Session::getFormToken() . '=1', false);

        ToolbarHelper::title(Text::sprintf('COM_KUNENAIMPORTER_TITLE_PROGRESS', $this->title), 'upload');
        ToolbarHelper::custom('stopimport', 'cancel', '', 'COM_KUNENAIMPORTER_TOOLBAR_STOP', false);

        $wa = $this->getDocument()->getWebAssetManager();
        $wa->getRegistry()->addExtensionRegistryFile('com_kunenaimporter');
        $wa->useStyle('com_kunenaimporter.importer');

        if (!$this->errormsg) {
            $wa->useScript('com_kunenaimporter.continue');
        }

        parent::display($tpl);
    }
}
