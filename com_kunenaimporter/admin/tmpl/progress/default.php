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

use Joomla\CMS\Language\Text;

/** @var \Kunena\Component\Importer\Administrator\View\Progress\HtmlView $this */
?>
<div class="kunenaimporter" <?php echo $this->errormsg ? '' : 'data-kunenaimporter-continue="' . $this->escape($this->continueUrl) . '"'; ?>>
	<?php if ($this->errormsg) : ?>
		<div class="alert alert-danger"><?php echo $this->escape($this->errormsg); ?></div>
	<?php else : ?>
		<p role="status"><?php echo Text::_('COM_KUNENAIMPORTER_PROGRESS_RUNNING'); ?></p>
	<?php endif; ?>

	<table class="table">
		<caption class="visually-hidden"><?php echo Text::_('COM_KUNENAIMPORTER_PROGRESS_CAPTION'); ?></caption>
		<thead>
			<tr>
				<th scope="col"><?php echo Text::_('COM_KUNENAIMPORTER_HEADING_TASK'); ?></th>
				<th scope="col" class="w-50"><?php echo Text::_('COM_KUNENAIMPORTER_HEADING_PROGRESS'); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ($this->options as $option) : ?>
				<?php
				if (!\array_key_exists($option['name'], $this->selected) && $option['status'] < $option['total']) {
					continue;
				}

				$percent = $option['total'] > 0 ? (int) floor(100 * max(0, $option['status']) / $option['total']) : 100;
				$percent = min(100, $percent);
				?>
				<tr>
					<th scope="row"><?php echo Text::_($option['task']); ?></th>
					<td>
						<div class="progress" role="progressbar" aria-label="<?php echo $this->escape(Text::_($option['task'])); ?>"
							aria-valuenow="<?php echo $percent; ?>" aria-valuemin="0" aria-valuemax="100">
							<div class="progress-bar<?php echo $percent >= 100 ? ' bg-success' : ''; ?>" style="width: <?php echo $percent; ?>%">
								<?php echo Text::sprintf('COM_KUNENAIMPORTER_PROGRESS_COUNT', max(0, $option['status']), $option['total']); ?>
							</div>
						</div>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<form action="index.php?option=com_kunenaimporter" method="post" name="adminForm" id="adminForm">
		<input type="hidden" name="task" value="">
	</form>
</div>
