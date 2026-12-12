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

/** @var \Kunena\Component\Importer\Administrator\View\Mapusers\HtmlView $this */

$percent = $this->total > 0 ? min(100, (int) floor(100 * $this->done / $this->total)) : 0;
?>
<div class="kunenaimporter" data-kunenaimporter-continue="<?php echo $this->escape($this->continueUrl); ?>">
	<p role="status"><?php echo Text::_('COM_KUNENAIMPORTER_MAPUSERS_RUNNING'); ?></p>
	<div class="progress" role="progressbar" aria-label="<?php echo $this->escape(Text::_('COM_KUNENAIMPORTER_TASK_MAPUSERS')); ?>"
		aria-valuenow="<?php echo $percent; ?>" aria-valuemin="0" aria-valuemax="100">
		<div class="progress-bar" style="width: <?php echo $percent; ?>%">
			<?php echo Text::sprintf('COM_KUNENAIMPORTER_PROGRESS_COUNT', $this->done, $this->total); ?>
		</div>
	</div>
	<form action="index.php?option=com_kunenaimporter" method="post" name="adminForm" id="adminForm">
		<input type="hidden" name="task" value="">
	</form>
</div>
