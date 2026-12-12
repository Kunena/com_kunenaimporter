<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Component\Importer\Administrator\View\Mapusers;

\defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Kunena\Component\Importer\Administrator\Helper\ImporterState;

/**
 * The progress of the mapping of the users, which continues with the next batch by itself.
 *
 * @since  8.0.0
 */
class HtmlView extends BaseHtmlView
{
    public int $done = 0;

    public int $total = 0;

    public string $continueUrl = '';

    public function display($tpl = null): void
    {
        $result            = (array) ImporterState::getInstance()->get('MapUsersRes', []);
        $this->done        = (int) ($result['all'] ?? 0);
        $this->total       = (int) ($result['total'] ?? 0);
        $this->continueUrl = Route::_('index.php?option=com_kunenaimporter&task=mapusers&' . Session::getFormToken() . '=1', false);

        ToolbarHelper::title(Text::_('COM_KUNENAIMPORTER_TITLE_MAPUSERS'), 'users');
        ToolbarHelper::custom('stopmapping', 'cancel', '', 'COM_KUNENAIMPORTER_TOOLBAR_STOP', false);

        $wa = $this->getDocument()->getWebAssetManager();
        $wa->getRegistry()->addExtensionRegistryFile('com_kunenaimporter');
        $wa->useStyle('com_kunenaimporter.importer')->useScript('com_kunenaimporter.continue');

        parent::display($tpl);
    }
}
