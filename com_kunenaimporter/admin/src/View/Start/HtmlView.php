<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Component\Importer\Administrator\View\Start;

\defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Kunena\Component\Importer\Administrator\Exporter\ExporterFactory;
use Kunena\Component\Importer\Administrator\Helper\ImporterState;
use Kunena\Forum\Libraries\Forum\KunenaForum;

/**
 * The choice of the forum to import.
 *
 * @since  8.0.0
 */
class HtmlView extends BaseHtmlView
{
    /** @var array<string, array<string, string>> The forums by group: name => title. */
    public array $groups = [];

    public string $current = '';

    public ?string $kunenaVersion = null;

    public bool $canChoose = false;

    public function display($tpl = null): void
    {
        foreach (ExporterFactory::GROUPS as $group => $exporters) {
            foreach (array_keys($exporters) as $name) {
                $this->groups[$group][$name] = Text::_('COM_KUNENAIMPORTER_FORUM_' . strtoupper($name));
            }
        }

        $this->current       = (string) ImporterState::getInstance()->getParam('extforum');
        $this->kunenaVersion = class_exists(KunenaForum::class) && KunenaForum::installed() ? KunenaForum::version() : null;
        $this->canChoose     = $this->getCurrentUser()->authorise('core.admin', 'com_kunenaimporter');

        ToolbarHelper::title(Text::_('COM_KUNENAIMPORTER_TITLE_START'), 'upload');

        if ($this->current) {
            ToolbarHelper::link('index.php?option=com_kunenaimporter&view=options', 'COM_KUNENAIMPORTER_TOOLBAR_OPTIONS', 'arrow-right');
        }

        if ($this->canChoose) {
            ToolbarHelper::preferences('com_kunenaimporter');
        }

        $this->getDocument()->getWebAssetManager()->getRegistry()->addExtensionRegistryFile('com_kunenaimporter');
        $this->getDocument()->getWebAssetManager()->useStyle('com_kunenaimporter.importer');

        parent::display($tpl);
    }
}
