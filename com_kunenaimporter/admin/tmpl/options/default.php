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

/** @var \Kunena\Component\Importer\Administrator\View\Options\HtmlView $this */

HTMLHelper::_('behavior.multiselect');
HTMLHelper::_('behavior.core');
?>
<div class="kunenaimporter">
	<div class="row">
		<div class="col-lg-8">
			<?php if (!empty($this->check['findings'])) : ?>
				<section class="card mb-3" id="kunenaimporter-check" aria-labelledby="kunenaimporter-check-title">
					<div class="card-body">
						<h2 class="h4 card-title" id="kunenaimporter-check-title"><?php echo Text::_('COM_KUNENAIMPORTER_CHECK_TITLE'); ?></h2>
						<p class="text-muted small"><?php echo Text::sprintf('COM_KUNENAIMPORTER_CHECK_WHEN', HTMLHelper::_('date', $this->check['time'], Text::_('DATE_FORMAT_LC2'))); ?></p>
						<ul class="list-unstyled mb-0 kunenaimporter-findings">
							<?php foreach ($this->check['findings'] as $finding) : ?>
								<li class="alert alert-<?php echo $this->escape($finding['level']); ?> py-2 mb-2">
									<strong><?php echo $this->escape($finding['title']); ?></strong>
									<?php if ($finding['detail'] !== '') : ?>
										<div class="small"><?php echo $this->escape($finding['detail']); ?></div>
									<?php endif; ?>
									<?php if ($finding['items']) : ?>
										<ul class="small mb-0 mt-1">
											<?php foreach ($finding['items'] as $item) : ?>
												<li><?php echo $this->escape($item); ?></li>
											<?php endforeach; ?>
										</ul>
									<?php endif; ?>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				</section>
			<?php endif; ?>

			<form action="<?php echo Route::_('index.php?option=com_kunenaimporter'); ?>" method="post" name="adminForm" id="adminForm">
				<?php if ($this->form) : ?>
					<fieldset class="options-form">
						<legend><?php echo Text::_('COM_KUNENAIMPORTER_SETTINGS'); ?></legend>
						<?php echo $this->form->renderFieldset('settings'); ?>
					</fieldset>
				<?php endif; ?>

				<table class="table" id="importOptions">
					<caption class="visually-hidden"><?php echo Text::_('COM_KUNENAIMPORTER_OPTIONS_CAPTION'); ?></caption>
					<thead>
						<tr>
							<td class="w-1 text-center">
								<?php echo HTMLHelper::_('grid.checkall'); ?>
							</td>
							<th scope="col"><?php echo Text::_('COM_KUNENAIMPORTER_HEADING_TASK'); ?></th>
							<th scope="col" class="w-15"><?php echo Text::_('COM_KUNENAIMPORTER_HEADING_STATUS'); ?></th>
							<th scope="col" class="d-none d-md-table-cell"><?php echo Text::_('COM_KUNENAIMPORTER_HEADING_DESCRIPTION'); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ($this->options) : ?>
							<?php foreach ($this->options as $i => $option) : ?>
								<?php
								$done = $option['status'] >= $option['total'] && $option['status'] >= 0;

								if ($option['status'] < 0) {
									$status = Text::sprintf('COM_KUNENAIMPORTER_STATUS_NOT_STARTED', $option['total']);
									$class  = 'bg-secondary';
								} elseif (!$done) {
									$status = Text::sprintf('COM_KUNENAIMPORTER_STATUS_PARTLY', $option['status'], $option['total']);
									$class  = 'bg-warning text-dark';
								} else {
									$status = Text::sprintf('COM_KUNENAIMPORTER_STATUS_DONE', $option['total']);
									$class  = 'bg-success';
								}
								?>
								<tr>
									<td class="text-center">
										<input class="form-check-input" type="checkbox" id="cb<?php echo $i; ?>" name="cid[<?php echo $this->escape($option['name']); ?>]"
											value="<?php echo (int) $done; ?>" <?php echo $done ? '' : 'checked'; ?> onclick="Joomla.isChecked(this.checked);">
									</td>
									<th scope="row">
										<label for="cb<?php echo $i; ?>"><?php echo Text::_($option['task']); ?></label>
									</th>
									<td><span class="badge <?php echo $class; ?>"><?php echo $status; ?></span></td>
									<td class="d-none d-md-table-cell text-muted"><?php echo Text::_($option['desc']); ?></td>
								</tr>
							<?php endforeach; ?>
						<?php else : ?>
							<tr>
								<td colspan="4" class="text-danger"><?php echo Text::_('COM_KUNENAIMPORTER_OPTIONS_NOT_POSSIBLE'); ?></td>
							</tr>
						<?php endif; ?>
					</tbody>
				</table>

				<input type="hidden" name="task" value="">
				<input type="hidden" name="form" value="1">
				<input type="hidden" name="boxchecked" value="0">
				<?php echo HTMLHelper::_('form.token'); ?>
			</form>

			<?php if ($this->report) : ?>
				<section class="mt-3" aria-labelledby="kunenaimporter-report-title">
					<h2 class="h4" id="kunenaimporter-report-title"><?php echo Text::_('COM_KUNENAIMPORTER_REPORT_TITLE'); ?></h2>
					<table class="table table-sm">
						<caption class="visually-hidden"><?php echo Text::_('COM_KUNENAIMPORTER_REPORT_TITLE'); ?></caption>
						<thead>
							<tr>
								<th scope="col"><?php echo Text::_('COM_KUNENAIMPORTER_HEADING_TASK'); ?></th>
								<th scope="col" class="text-end"><?php echo Text::_('COM_KUNENAIMPORTER_REPORT_FORUM'); ?></th>
								<th scope="col" class="text-end"><?php echo Text::_('COM_KUNENAIMPORTER_REPORT_KUNENA'); ?></th>
								<th scope="col"><?php echo Text::_('COM_KUNENAIMPORTER_REPORT_NOTES'); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($this->report as $row) : ?>
								<?php $short = $row['kunena'] !== null && $row['kunena'] < $row['forum']; ?>
								<tr class="<?php echo $short || $row['failed'] ? 'table-warning' : ''; ?>">
									<th scope="row"><?php echo Text::_($row['task']); ?></th>
									<td class="text-end"><?php echo (int) $row['forum']; ?></td>
									<td class="text-end"><?php echo $row['kunena'] === null ? '–' : (int) $row['kunena']; ?></td>
									<td class="small">
										<?php if ($row['failed']) : ?>
											<div><?php echo Text::sprintf('COM_KUNENAIMPORTER_REPORT_FAILED', (int) $row['failed']); ?></div>
											<?php foreach ($row['errors'] as $error) : ?>
												<div class="text-muted text-break"><?php echo $this->escape($error); ?></div>
											<?php endforeach; ?>
										<?php elseif ($short) : ?>
											<div><?php echo Text::sprintf('COM_KUNENAIMPORTER_REPORT_SHORT', (int) ($row['forum'] - $row['kunena'])); ?></div>
										<?php endif; ?>
										<?php if ($row['missing']) : ?>
											<div><?php echo Text::sprintf('COM_KUNENAIMPORTER_REPORT_MISSING_FILES', (int) $row['missing']); ?></div>
										<?php endif; ?>
										<?php if (!empty($row['unmapped'])) : ?>
											<div><?php echo Text::sprintf('COM_KUNENAIMPORTER_REPORT_UNMAPPED', (int) $row['unmapped']); ?></div>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<p class="small text-muted"><?php echo Text::_('COM_KUNENAIMPORTER_REPORT_DESC'); ?></p>
				</section>
			<?php endif; ?>

			<?php if (!$this->errormsg) : ?>
				<form action="<?php echo Route::_('index.php?option=com_kunena&view=tools'); ?>" method="post" class="mt-3">
					<input type="hidden" name="task" value="tools.recount">
					<?php foreach (['topics', 'usertopics', 'categories', 'users', 'polls'] as $recount) : ?>
						<input type="hidden" name="<?php echo $recount; ?>" value="1">
					<?php endforeach; ?>
					<?php echo HTMLHelper::_('form.token'); ?>
					<p class="mb-2"><?php echo Text::_('COM_KUNENAIMPORTER_RECOUNT_DESC'); ?></p>
					<button type="submit" class="btn btn-secondary"><?php echo Text::_('COM_KUNENAIMPORTER_RECOUNT'); ?></button>
				</form>
			<?php endif; ?>
		</div>

		<div class="col-lg-4">
			<div class="card mb-3">
				<div class="card-body">
					<h2 class="h4 card-title"><?php echo Text::_('COM_KUNENAIMPORTER_DETECTION'); ?></h2>
					<dl class="kunenaimporter-detection mb-0">
						<?php foreach ($this->messages as [$label, $value, $success]) : ?>
							<dt><?php echo $this->escape($label); ?></dt>
							<dd class="<?php echo $success === true ? 'text-success' : ($success === false ? 'text-danger' : ''); ?>">
								<?php echo $this->escape($value); ?>
							</dd>
						<?php endforeach; ?>
					</dl>
					<?php if ($this->errormsg) : ?>
						<div class="alert alert-danger mt-3 mb-0"><?php echo $this->escape($this->errormsg); ?></div>
					<?php endif; ?>
				</div>
			</div>

			<div class="card">
				<div class="card-body">
					<h2 class="h4 card-title"><?php echo Text::_('COM_KUNENAIMPORTER_INSTRUCTIONS'); ?></h2>
					<p><strong><?php echo Text::_('COM_KUNENAIMPORTER_INSTRUCTIONS_WARNING'); ?></strong></p>
					<p><?php echo Text::_('COM_KUNENAIMPORTER_INSTRUCTIONS_1'); ?></p>
					<?php if ($this->exporter->external) : ?>
						<p><?php echo Text::_('COM_KUNENAIMPORTER_INSTRUCTIONS_2'); ?></p>
					<?php endif; ?>
					<p><?php echo Text::_('COM_KUNENAIMPORTER_INSTRUCTIONS_3'); ?></p>
					<?php if ($this->exporter->external) : ?>
						<p><?php echo Text::_('COM_KUNENAIMPORTER_INSTRUCTIONS_4'); ?></p>
					<?php endif; ?>
					<p class="mb-0"><?php echo Text::_('COM_KUNENAIMPORTER_INSTRUCTIONS_5'); ?></p>
				</div>
			</div>
		</div>
	</div>
</div>
