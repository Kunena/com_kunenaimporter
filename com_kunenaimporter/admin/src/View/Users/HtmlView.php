<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Component\Importer\Administrator\View\Users;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Pagination\Pagination;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\Database\DatabaseInterface;

/**
 * The users of the forum and the Joomla users they are mapped to.
 *
 * @since  8.0.0
 */
class HtmlView extends BaseHtmlView
{
    /** The columns which the list can be sorted by. */
    public const array ORDERING = ['a.id', 'a.extid', 'a.name', 'a.username', 'a.block', 'a.email', 'a.registerDate', 'a.lastvisitDate'];

    /** The filters of the list. */
    public const array FILTERS = ['', 'unmapped', 'mapped', 'conflict', 'ignored', 'never'];

    /** @var object[] */
    public array $items = [];

    public Pagination $pagination;

    public string $search = '';

    public string $filter = '';

    public string $ordering = 'a.lastvisitDate';

    public string $direction = 'desc';

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();
        $db  = Factory::getContainer()->get(DatabaseInterface::class);

        $ordering        = $app->getUserStateFromRequest('com_kunenaimporter.users.ordering', 'filter_order', 'a.lastvisitDate', 'cmd');
        $direction       = strtolower($app->getUserStateFromRequest('com_kunenaimporter.users.direction', 'filter_order_Dir', 'desc', 'word'));
        $this->ordering  = \in_array($ordering, self::ORDERING, true) ? $ordering : 'a.lastvisitDate';
        $this->direction = $direction === 'asc' ? 'asc' : 'desc';
        $filter          = (string) $app->getUserStateFromRequest('com_kunenaimporter.users.filter', 'filter_type', 'unmapped', 'cmd');
        $this->filter    = \in_array($filter, self::FILTERS, true) ? $filter : 'unmapped';
        $this->search    = trim((string) $app->getUserStateFromRequest('com_kunenaimporter.users.search', 'search', '', 'string'));
        $limit           = (int) $app->getUserStateFromRequest('global.list.limit', 'limit', $app->get('list_limit', 20), 'uint');
        $limitstart      = (int) $app->getUserStateFromRequest('com_kunenaimporter.users.limitstart', 'limitstart', 0, 'uint');

        $query = $db->createQuery()->from($db->quoteName('#__kunenaimporter_users', 'a'));

        if ($this->search !== '') {
            $like = $db->quote('%' . $db->escape($this->search, true) . '%', false);
            $query->where('(a.extid = ' . (int) $this->search . ' OR a.username LIKE ' . $like . ' OR a.email LIKE ' . $like . ' OR a.name LIKE ' . $like . ')');
        }

        match ($this->filter) {
            'unmapped' => $query->where('a.id IS NULL'),
            'mapped'   => $query->where('a.id > 0'),
            'conflict' => $query->where('a.id IS NULL AND a.conflict > 0'),
            'ignored'  => $query->where('a.id = 0'),
            'never'    => $query->where('a.lastvisitDate IS NULL AND a.id IS NULL'),
            default    => null,
        };

        $count = clone $query;
        $total = (int) $db->setQuery($count->select('COUNT(*)'))->loadResult();

        $this->pagination = new Pagination($total, $limitstart, $limit);

        $query->select('a.*')->order($db->escape($this->ordering) . ' ' . $this->direction)
            ->setLimit($this->pagination->limit, $this->pagination->limitstart);
        $this->items = $db->setQuery($query)->loadObjectList();

        ToolbarHelper::title(Text::_('COM_KUNENAIMPORTER_TITLE_USERS'), 'users');
        ToolbarHelper::custom('mapusers', 'refresh', '', 'COM_KUNENAIMPORTER_TOOLBAR_MAP', false);
        ToolbarHelper::custom('truncatemap', 'delete', '', 'COM_KUNENAIMPORTER_TOOLBAR_DELETE_MAPPING', false);
        ToolbarHelper::link('index.php?option=com_kunenaimporter&view=options', 'COM_KUNENAIMPORTER_TOOLBAR_OPTIONS', 'arrow-left');

        parent::display($tpl);
    }
}
