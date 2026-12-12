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
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;

/** @var \Kunena\Component\Importer\Administrator\View\Start\HtmlView $this */

$token = Session::getFormToken();
?>
<div class="kunenaimporter">
	<div class="alert alert-warning">
		<?php echo Text::_('COM_KUNENAIMPORTER_START_WARNING'); ?>
	</div>

	<?php if (!$this->kunenaVersion) : ?>
		<div class="alert alert-danger"><?php echo Text::sprintf('COM_KUNENAIMPORTER_ERROR_KUNENA', '8.0'); ?></div>
	<?php endif; ?>

	<?php if (!$this->canChoose) : ?>
		<div class="alert alert-info"><?php echo Text::_('COM_KUNENAIMPORTER_START_ADMIN_ONLY'); ?></div>
	<?php endif; ?>

	<div class="row">
		<div class="col-lg-8">
			<?php foreach ($this->groups as $group => $forums) : ?>
				<h2 class="h4 mt-3"><?php echo Text::_('COM_KUNENAIMPORTER_GROUP_' . strtoupper($group)); ?></h2>
				<p class="text-muted"><?php echo Text::_('COM_KUNENAIMPORTER_GROUP_' . strtoupper($group) . '_DESC'); ?></p>
				<div class="kunenaimporter-forums">
					<?php foreach ($forums as $name => $title) : ?>
						<?php $src = HTMLHelper::_('image', 'com_kunenaimporter/' . $name . '.png', '', null, true, 1); ?>
						<?php // A forum without a logo shows its first letter. ?>
						<?php $image = $src
							? '<img src="' . $this->escape($src) . '" alt="" width="48" height="48" loading="lazy">'
							: '<span class="kunenaimporter-forum-letter" aria-hidden="true">' . $this->escape(mb_substr($title, 0, 1)) . '</span>'; ?>
						<?php if ($this->canChoose) : ?>
							<a class="kunenaimporter-forum<?php echo $name === $this->current ? ' is-current' : ''; ?>"
								href="<?php echo Route::_('index.php?option=com_kunenaimporter&task=start&select=' . $name . '&' . $token . '=1'); ?>"
								<?php echo $name === $this->current ? 'aria-current="true"' : ''; ?>>
								<?php echo $image; ?>
								<span><?php echo $this->escape($title); ?></span>
							</a>
						<?php else : ?>
							<span class="kunenaimporter-forum<?php echo $name === $this->current ? ' is-current' : ''; ?>">
								<?php echo $image; ?>
								<span><?php echo $this->escape($title); ?></span>
							</span>
						<?php endif; ?>
					<?php endforeach; ?>
				</div>
			<?php endforeach; ?>
		</div>
		<div class="col-lg-4">
			<div class="card mt-3">
				<div class="card-body">
					<h2 class="h4 card-title"><?php echo Text::_('COM_KUNENAIMPORTER_START_HOW_TITLE'); ?></h2>
					<ol class="mb-0">
						<li><?php echo Text::_('COM_KUNENAIMPORTER_START_HOW_1'); ?></li>
						<li><?php echo Text::_('COM_KUNENAIMPORTER_START_HOW_2'); ?></li>
						<li><?php echo Text::_('COM_KUNENAIMPORTER_START_HOW_3'); ?></li>
						<li><?php echo Text::_('COM_KUNENAIMPORTER_START_HOW_4'); ?></li>
					</ol>
				</div>
			</div>
			<?php if ($this->kunenaVersion) : ?>
				<p class="mt-3 text-muted"><?php echo Text::sprintf('COM_KUNENAIMPORTER_KUNENA_VERSION', $this->escape($this->kunenaVersion)); ?></p>
			<?php endif; ?>
			<div class="kunenaimporter-legal small text-muted mt-3">
				<p class="mb-1"><?php echo Text::_('COM_KUNENAIMPORTER_START_COPYRIGHT'); ?></p>
				<p class="mb-0"><?php echo Text::_('COM_KUNENAIMPORTER_START_TRADEMARKS'); ?></p>
			</div>
		</div>
	</div>
</div>
