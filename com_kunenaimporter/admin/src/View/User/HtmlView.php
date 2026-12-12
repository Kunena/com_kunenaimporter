<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Component\Importer\Administrator\View\User;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\Database\DatabaseInterface;
use Kunena\Component\Importer\Administrator\Model\ImportModel;
use Kunena\Component\Importer\Administrator\Table\ExtUser;

/**
 * Map one user of the forum to a Joomla user.
 *
 * @since  8.0.0
 */
class HtmlView extends BaseHtmlView
{
    public ExtUser $user;

    /** @var object[] The Joomla users which could be this user, the best first. */
    public array $items = [];

    public function display($tpl = null): void
    {
        $extid      = Factory::getApplication()->getInput()->getInt('extid', 0);
        $this->user = new ExtUser(Factory::getContainer()->get(DatabaseInterface::class));

        if (!$extid || !$this->user->load($extid)) {
            throw new \RuntimeException(Text::_('COM_KUNENAIMPORTER_ERROR_NO_USER'), 404);
        }

        $this->items = (new ImportModel())->findPotentialUsers($this->user, true);

        ToolbarHelper::title(Text::sprintf('COM_KUNENAIMPORTER_TITLE_USER', $this->user->username), 'user');
        ToolbarHelper::custom('select', 'checkmark', '', 'COM_KUNENAIMPORTER_TOOLBAR_SELECT', false);
        ToolbarHelper::link('index.php?option=com_kunenaimporter&view=users', 'JTOOLBAR_BACK', 'arrow-left');

        parent::display($tpl);
    }
}
