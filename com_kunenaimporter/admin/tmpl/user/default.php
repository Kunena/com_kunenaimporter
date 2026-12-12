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

/** @var \Kunena\Component\Importer\Administrator\View\User\HtmlView $this */

$user = $this->user;
?>
<form action="<?php echo Route::_('index.php?option=com_kunenaimporter&view=user&extid=' . (int) $user->extid); ?>" method="post" name="adminForm" id="adminForm">
	<div class="card mb-3">
		<div class="card-body">
			<h2 class="h4 card-title"><?php echo Text::_('COM_KUNENAIMPORTER_USER_FORUM'); ?></h2>
			<dl class="row mb-0">
				<dt class="col-sm-3"><?php echo Text::_('COM_KUNENAIMPORTER_HEADING_EXTID'); ?></dt>
				<dd class="col-sm-9"><?php echo (int) $user->extid; ?></dd>
				<dt class="col-sm-3"><?php echo Text::_('COM_KUNENAIMPORTER_HEADING_NAME'); ?></dt>
				<dd class="col-sm-9"><?php echo $this->escape($user->name); ?></dd>
				<dt class="col-sm-3"><?php echo Text::_('COM_KUNENAIMPORTER_HEADING_USERNAME'); ?></dt>
				<dd class="col-sm-9"><?php echo $this->escape($user->username); ?></dd>
				<dt class="col-sm-3"><?php echo Text::_('COM_KUNENAIMPORTER_HEADING_EMAIL'); ?></dt>
				<dd class="col-sm-9"><?php echo $this->escape($user->email); ?></dd>
				<dt class="col-sm-3"><?php echo Text::_('COM_KUNENAIMPORTER_HEADING_LAST_VISIT'); ?></dt>
				<dd class="col-sm-9"><?php echo $user->lastvisitDate ? HTMLHelper::_('date', $user->lastvisitDate, Text::_('DATE_FORMAT_LC4')) : Text::_('COM_KUNENAIMPORTER_NEVER'); ?></dd>
			</dl>
		</div>
	</div>

	<fieldset>
		<legend><?php echo Text::_('COM_KUNENAIMPORTER_USER_MAP_TO'); ?></legend>
		<?php foreach ($this->items as $candidate) : ?>
			<div class="form-check">
				<input class="form-check-input" type="radio" name="choice" id="choice<?php echo (int) $candidate->id; ?>"
					value="<?php echo (int) $candidate->id; ?>" <?php echo (int) $candidate->id === (int) $user->id ? 'checked' : ''; ?>>
				<label class="form-check-label" for="choice<?php echo (int) $candidate->id; ?>">
					<?php echo Text::sprintf('COM_KUNENAIMPORTER_USER_CANDIDATE', $this->escape($candidate->name), $this->escape($candidate->username), $this->escape($candidate->email), (int) $candidate->id); ?>
					<?php if ((int) $candidate->id === (int) $user->id) : ?>
						<span class="badge bg-success"><?php echo Text::_('COM_KUNENAIMPORTER_USER_CURRENT'); ?></span>
					<?php endif; ?>
				</label>
			</div>
		<?php endforeach; ?>
		<?php if (!$user->id) : ?>
			<div class="form-check">
				<input class="form-check-input" type="radio" name="choice" id="choiceNew" value="new" <?php echo $this->items ? '' : 'checked'; ?>>
				<label class="form-check-label" for="choiceNew"><?php echo Text::_('COM_KUNENAIMPORTER_USER_CREATE'); ?></label>
			</div>
		<?php endif; ?>
		<div class="form-check d-flex flex-wrap align-items-center gap-2">
			<input class="form-check-input" type="radio" name="choice" id="choiceId" value="id">
			<label class="form-check-label" for="choiceId"><?php echo Text::_('COM_KUNENAIMPORTER_USER_BY_ID'); ?></label>
			<label class="visually-hidden" for="userid"><?php echo Text::_('COM_KUNENAIMPORTER_HEADING_JOOMLA_ID'); ?></label>
			<input type="number" min="1" name="userid" id="userid" class="form-control w-auto" onfocus="document.getElementById('choiceId').checked = true;">
		</div>
		<div class="form-check mt-3">
			<input class="form-check-input" type="checkbox" name="replace" id="replace" value="1">
			<label class="form-check-label" for="replace"><?php echo Text::_('COM_KUNENAIMPORTER_USER_REPLACE'); ?></label>
		</div>
	</fieldset>

	<input type="hidden" name="task" value="">
	<input type="hidden" name="extid" value="<?php echo (int) $user->extid; ?>">
	<?php echo HTMLHelper::_('form.token'); ?>
</form>
