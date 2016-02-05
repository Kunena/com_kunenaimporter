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
?>
<div id="j-sidebar-container" class="span2">
	<?php echo $this->sidebar; ?>
</div>
<div id="j-main-container" class="span10">
<div class="row row-fluid">
	<form action="index.php" method="post" name="adminForm">
		<input type="hidden" name="option" value="com_kunenaimporter" />
		<input type="hidden" name="task" value="" />

		<h1><?php echo JText::_('Database Import Status'); ?></h1>

		<table class="table table-striped">
			<thead>
			<tr>
				<th width="1%" class="center">X</th>
				<th width="19%"><?php echo JText::_('Task'); ?></th>
				<th width="10%" class="center"><?php echo JText::_('Progress'); ?></th>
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

					$checked = ($option['status'] < $option['total']) ? 'checked="checked"' : '';

					if ($option['status'] < 0)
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
						<td class="center"><?php echo $statusmsg; ?></td>
						<td><?php echo JText::_($option['desc']); ?></td>
					</tr>
				<?php endforeach; ?>
			<?php else: ?>
				<tr>
					<td style="color: red;" colspan="4">Import is currently not possible because of the above errors.</td>
				</tr>
			<?php endif; ?>
			</tbody>
		</table>
	</form>
</div>
</div>
