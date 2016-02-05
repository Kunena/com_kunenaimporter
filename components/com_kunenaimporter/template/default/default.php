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

JHTML::_('behavior.tooltip');
$disabled = '';
if (!empty($this->errormsg))
{
	$disabled = ' disabled="disabled"';
}
?>
<div class="row-fluid">
	<div class="span8">
		<form action="index.php" method="post" name="adminForm" id="adminForm" class="form form-horizontal">
			<input type="hidden" name="option" value="com_kunenaimporter" />
			<input type="hidden" name="task" value="" />
			<input type="hidden" name="form" value="1" />
			<input type="hidden" name="boxchecked" value="0" />
			<?php echo JHTML::_('form.token'); ?>

			<h1><?php echo JText::sprintf('Import Options for %s', $this->title); ?></h1>

			<?php if (!empty($this->form)) : ?>
				<div class="well">
					<?php foreach ($this->form->getFieldset('config') as $field): ?>
						<?php if (!$field->hidden) : ?>
							<?php echo $field->label; ?>
						<?php endif; ?>
						<div><?php echo $field->input; ?></div>
					<?php endforeach; ?>
				</div>
			<?php endif ?>

			<table class="table table-striped">
				<thead>
				<tr>
					<th>
						<input type="checkbox" name="toggle" value="" <?php echo $disabled; ?> onclick="Joomla.checkAll(this);" />
					</th>
					<th><?php echo JText::_('Task'); ?></th>
					<th><?php echo JText::_('Status'); ?></th>
					<th><?php echo JText::_('Description'); ?></th>
				</tr>
				</thead>
				<tbody>
				<?php if (isset($this->options)): ?>

					<?php
					$rowNum = 0;
					if ($this->options):
						foreach ($this->options as $item => $option):
							$checked = ($option['status'] < $option['total']) ? 'checked="checked"' : '';

							if ($option['status'] < 0)
							{
								$statusmsg = '<font color="red">0 / ' . $option['total'] . '</font>';
							}
							else
							{
								if ($option['status'] < $option['total'])
								{
									$statusmsg = '<font color="#b0b000">' . $option['status'] . ' / ' . $option['total'] . '</font>';
								}
								else
								{
									$statusmsg = '<font color="green">' . $option['total'] . '</font>';
								}
							}

							$id      = '<input type="checkbox" id="cb' . $rowNum . '" name="cid[' . $option['name'] . ']" value="' . intval($option['status'] == $option['total']) . '" onclick="isChecked(this.checked);" ' . $checked . ' />';
							?>
							<tr>
								<td><?php echo $id; ?></td>
								<td>
									<label for="cb<?php echo $rowNum++; ?>"><?php echo JText::_($option['task']); ?></label>
								</td>
								<td><?php echo $statusmsg; ?></td>
								<td><?php echo JText::_($option['desc']); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				<?php else: ?>
					<tr>
						<td style="color: red; text-align: left;" colspan="4">Import is currently not possible because of the above errors.</td>
					</tr>
				<?php endif; ?>
				</tbody>
			</table>
		</form>
	</div>

	<div class="span4 well">
		<?php echo JHtml::_('tabs.start', 'tab_group_stats'); ?>
		<?php echo JHtml::_('tabs.panel', JText::_('Instructions'), 'welcome'); ?>
		<div>
			<p>
				<strong style="color: red;">Please follow the instructions to avoid mistakes that could render your site unusable!</strong>
			</p>
			<p>
				You should always start the import by truncating all the tables you are going to import into Kunena. This action will destroy
				selected data from your Kunena installation! Import will fail on error if the tables are not empty.
			</p>
			<p>
				If you are going to import external software like phpBB or SMF, you need to set the path (if auto detect fails) and choose
				if you want to keep or delete Joomla users. If this is your existing Joomla site, you should always use existing users, otherwise
				you should always delete all users. It is also recommended to let importer to automatically create all missing users.
			</p>
			<p>
				When you are ready, select all the data you want to import and start the import. Importing your forum data can take a while. If you
				run into any kinds of issues, please send support request with the error message.
			</p>
			<p>
				If you imported phpBB or SMF, you should take a look into
				<strong>Migrate Users</strong> tab. There you should map all the conflicting
				users and missing users, if you didn't let the importer to automatically create them. All data will be automatically updated if you
				change mapping, for example if the automatic user mapping was wrong.
			</p>
			<p>
				<strong>NOTE:</strong> It is very important that you configure and carefully test your new forum after migration. Migrating your existing
				forum always cause some data to be lost, so be careful to check that all data which is important to you will be imported.
			</p>
		</div>

		<?php echo JHtml::_('tabs.panel', JText::_('Importer Status Information'), 'status') ?>

		<div>
			<?php if (isset($this->messages))
			{
				echo $this->messages;
			} ?>
		</div>

		<?php JHtml::_('tabs.end'); ?>
	</div>
</div>

<?php require 'recount.php'; ?>
