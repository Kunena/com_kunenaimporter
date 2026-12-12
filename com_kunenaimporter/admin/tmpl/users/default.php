<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

\defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Kunena\Component\Importer\Administrator\View\Users\HtmlView $this */

// Joomla.tableOrdering of the sort links.
HTMLHelper::_('behavior.core');

$columns = [
    'a.id'            => 'COM_KUNENAIMPORTER_HEADING_JOOMLA_ID',
    'a.extid'         => 'COM_KUNENAIMPORTER_HEADING_EXTID',
    'a.name'          => 'COM_KUNENAIMPORTER_HEADING_NAME',
    'a.username'      => 'COM_KUNENAIMPORTER_HEADING_USERNAME',
    'a.block'         => 'COM_KUNENAIMPORTER_HEADING_ENABLED',
    'a.email'         => 'COM_KUNENAIMPORTER_HEADING_EMAIL',
    'a.registerDate'  => 'COM_KUNENAIMPORTER_HEADING_REGISTERED',
    'a.lastvisitDate' => 'COM_KUNENAIMPORTER_HEADING_LAST_VISIT',
];
?>
<form action="<?php echo Route::_('index.php?option=com_kunenaimporter&view=users'); ?>" method="post" name="adminForm" id="adminForm">
	<div class="d-flex flex-wrap gap-2 mb-3">
		<label class="visually-hidden" for="search"><?php echo Text::_('COM_KUNENAIMPORTER_USERS_SEARCH'); ?></label>
		<div class="input-group w-auto">
			<input type="search" name="search" id="search" class="form-control" value="<?php echo $this->escape($this->search); ?>"
				placeholder="<?php echo $this->escape(Text::_('COM_KUNENAIMPORTER_USERS_SEARCH')); ?>">
			<button type="submit" class="btn btn-primary"><?php echo Text::_('JSEARCH_FILTER_SUBMIT'); ?></button>
		</div>
		<label class="visually-hidden" for="filter_type"><?php echo Text::_('COM_KUNENAIMPORTER_USERS_FILTER'); ?></label>
		<select name="filter_type" id="filter_type" class="form-select w-auto" onchange="this.form.submit();">
			<?php foreach ($this::FILTERS as $filter) : ?>
				<option value="<?php echo $filter; ?>" <?php echo $filter === $this->filter ? 'selected' : ''; ?>>
					<?php echo Text::_('COM_KUNENAIMPORTER_USERS_FILTER_' . strtoupper($filter ?: 'all')); ?>
				</option>
			<?php endforeach; ?>
		</select>
	</div>

	<?php if (!$this->items) : ?>
		<div class="alert alert-info"><?php echo Text::_('COM_KUNENAIMPORTER_USERS_EMPTY'); ?></div>
	<?php else : ?>
		<table class="table">
			<caption class="visually-hidden"><?php echo Text::_('COM_KUNENAIMPORTER_TITLE_USERS'); ?></caption>
			<thead>
				<tr>
					<?php foreach ($columns as $column => $label) : ?>
						<th scope="col">
							<?php echo HTMLHelper::_('grid.sort', $label, $column, $this->direction, $this->ordering); ?>
						</th>
					<?php endforeach; ?>
				</tr>
			</thead>
			<tbody>
				<?php foreach ($this->items as $row) : ?>
					<tr>
						<td>
							<?php if ($row->id > 0) : ?>
								<?php echo (int) $row->id; ?>
							<?php elseif ($row->conflict) : ?>
								<span class="badge bg-warning text-dark"><?php echo Text::_('COM_KUNENAIMPORTER_USERS_CONFLICT'); ?></span>
							<?php else : ?>
								<span class="text-muted"><?php echo Text::_('COM_KUNENAIMPORTER_USERS_NOT_MAPPED'); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo (int) $row->extid; ?></td>
						<th scope="row">
							<a href="<?php echo Route::_('index.php?option=com_kunenaimporter&view=user&extid=' . (int) $row->extid); ?>">
								<?php echo $this->escape($row->name ?: $row->username); ?>
							</a>
						</th>
						<td><?php echo $this->escape($row->username); ?></td>
						<td><?php echo Text::_($row->block ? 'JNO' : 'JYES'); ?></td>
						<td><?php echo $this->escape($row->email); ?></td>
						<td><?php echo $row->registerDate ? HTMLHelper::_('date', $row->registerDate, Text::_('DATE_FORMAT_LC4')) : '-'; ?></td>
						<td><?php echo $row->lastvisitDate ? HTMLHelper::_('date', $row->lastvisitDate, Text::_('DATE_FORMAT_LC4')) : Text::_('COM_KUNENAIMPORTER_NEVER'); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php echo $this->pagination->getListFooter(); ?>
	<?php endif; ?>

	<input type="hidden" name="task" value="">
	<input type="hidden" name="filter_order" value="<?php echo $this->escape($this->ordering); ?>">
	<input type="hidden" name="filter_order_Dir" value="<?php echo $this->escape($this->direction); ?>">
	<?php echo HTMLHelper::_('form.token'); ?>
</form>
