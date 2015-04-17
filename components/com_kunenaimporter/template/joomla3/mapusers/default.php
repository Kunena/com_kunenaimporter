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
?>
<form action="index.php?option=com_kunenaimporter" method="post" name="adminForm" id="adminForm">
	<input type="hidden" name="task" value="" />

	<h1><?php echo JText::_('User mapping'); ?></h1>

	<table class="table table-striped">
		<thead>
		<tr>
			<th width="1%"><?php echo "X"; ?></th>
			<th width="19%"><?php echo JText::_('Task'); ?></th>
			<th width="10%"><?php echo JText::_('Progress'); ?></th>
			<th width="70%"><?php echo JText::_('Description'); ?></th>
		</tr>
		</thead>
		<tbody>
		<?php if (isset($this->options)): ?>

			<?php
			$disabled = '';
			if (!empty($this->errormsg))
			{
				$disabled = ' disabled="disabled"';
			}
			foreach ($this->options as $option):

				if (JRequest::getBool($option['name'], 0))
				{
					$checked = ' checked="checked"';
				}
				else
				{
					$checked = '';
				}

				if (!$option['status'] && $option['total'])
				{
					$statusmsg = '<font color="red">0 %</font>';
				}
				else
				{
					if ($option['status'] < $option['total'])
					{
						$statusmsg = '<font color="#b0b000">' . (int) (100 * $option['status'] / $option['total']) . ' %</font>';
					}
					else
					{
						$statusmsg = '<font color="green">100 %</font>';
					}
				}
				?>
				<tr>
					<td>
						<input type="checkbox" name="<?php echo $option['name']; ?>" <?php echo $disabled . $checked; ?> />
					</td>
					<td><?php echo JText::_($option['task']); ?></td>
					<td><?php echo $statusmsg; ?></td>
					<td><?php echo JText::_($option['desc']); ?></td>
				</tr>
			<?php endforeach; ?>
		<?php else: ?>
			<tr>
				<td style="color: red; text-align: left;" colspan="5">Import is currently not possible because of the above errors.</td>
			</tr>
		<?php endif; ?>
		</tbody>
	</table>
</form>
