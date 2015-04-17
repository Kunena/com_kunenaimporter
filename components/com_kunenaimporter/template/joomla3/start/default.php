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

JHTML::_('behavior.tooltip');
JFactory::getApplication()->enqueueMessage('WARNING: Using this component may cause data losses in your site! Please follow the instructions!', 'notice')
?>
<div class="row-fluid">
	<div class="span6">
		<h1>1. Choose Your Software</h1>

		<h2>Joomla Components</h2>
		<ul class="thumbnails">
			<li class="span2">
				<div class="thumbnail">
					<a href="index.php?option=com_kunenaimporter&amp;task=start&amp;select=agora&amp;<?php echo JSession::getFormToken() ?>=1">
						<?php echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/agora-gray.png', 'Agora') ?>
						<p>Agora (experimental)</p>
					</a>
				</div>
			</li>
			<li class="span2">
				<div class="thumbnail">
					<a href="index.php?option=com_kunenaimporter&amp;task=start&amp;select=ccboard&amp;<?php echo JSession::getFormToken() ?>=1">
						<?php echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/ccboard.png', 'ccBoard') ?>
						<p>ccBoard</p>
					</a>
				</div>
			</li>
			<li class="span2">
				<div class="thumbnail">
					<a href="index.php?option=com_kunenaimporter&amp;task=start&amp;select=discussions&amp;<?php echo JSession::getFormToken() ?>=1">
						<?php echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/discussions-gray.png', 'Discussions') ?>
						<p>Discussions (experimental)</p>
					</a>
				</div>
			</li>
			<li class="span2">
				<div class="thumbnail">
					<a href="index.php?option=com_kunenaimporter&amp;task=start&amp;select=jomsocial&amp;<?php echo JSession::getFormToken() ?>=1">
						<?php
						// FIXME: icon
						echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/joobb-gray.png', 'JomSocial') ?>
						<p>JomSocial</p>
					</a>
				</div>
			</li>
			<li class="span2">
				<div class="thumbnail">
					<a href="index.php?option=com_kunenaimporter&amp;task=start&amp;select=joobb&amp;<?php echo JSession::getFormToken() ?>=1">
						<?php echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/joobb-gray.png', 'Joo!BB') ?>
						<p>Joo!BB (experimental)</p>
					</a>
				</div>
			</li>
			<li class="span2">
				<div class="thumbnail">
					<a href="index.php?option=com_kunenaimporter&amp;task=start&amp;select=ninjaboard&amp;<?php echo JSession::getFormToken() ?>=1">
						<?php echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/ninjaboard-gray.png', 'Ninjaboard') ?>
						<p>Ninjaboard (experimental)</p>
					</a>
				</div>
			</li>
		</ul>
		<h2 style="clear:both; padding-top: 10px;">External Software</h2>
		<ul class="thumbnails">
			<li class="span2">
				<div class="thumbnail">
					<a href="index.php?option=com_kunenaimporter&amp;task=start&amp;select=phpbb2&amp;<?php echo JSession::getFormToken() ?>=1">
						<?php echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/phpbb2.png', 'phpBB2') ?>
						<p>phpBB2</p>
					</a>
				</div>
			</li>
			<li class="span2">
				<div class="thumbnail">
					<a href="index.php?option=com_kunenaimporter&amp;task=start&amp;select=phpbb3&amp;<?php echo JSession::getFormToken() ?>=1">
						<?php echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/phpbb3.png', 'phpBB3') ?>
						<p>phpBB3</p>
					</a>
				</div>
			</li>
			<li class="span2">
				<div class="thumbnail">
					<a href="index.php?option=com_kunenaimporter&amp;task=start&amp;select=pnphpbb2&amp;<?php echo JSession::getFormToken() ?>=1">
						<?php echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/pnphpbb2-gray.png', 'PNphpBB2') ?>
						<p>PNphpBB2 (experimental)</p>
					</a>
				</div>
			</li>
			<li class="span2">
				<div class="thumbnail">
					<a href="index.php?option=com_kunenaimporter&amp;task=start&amp;select=smf2&amp;<?php echo JSession::getFormToken() ?>=1">
						<?php echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/smf2-gray.png', 'SMF2') ?>
						<p>SMF2 (experimental)</p>
					</a>
				</div>
			</li>
		</ul>
	</div>
	<div class="span6">
		<?php echo JHtml::_('tabs.start', 'tab_group_stats'); ?>
		<?php echo JHtml::_('tabs.panel', JText::_('Welcome to Kunena Forum Importer'), 'welcome') ?>
		<div>
			<p>
				<strong>This component allows you to import data from your current forum into Kunena.</strong>
			</p>
			<h3>Instructions:</h3>

			<div class="alert">
				<strong>Please follow the instructions to avoid mistakes that could render your site unusable!</strong>
			</div>
			<div>
				Before you import:
				<ul>
					<li>Backup your site</li>
					<li>Create test site from backup</li>
					<li>Go to test site</li>
					<li>Install Kunena</li>
					<li>Import your data</li>
					<li>Test everything</li>
				</ul>
			</div>
			<p>
				In this page you can choose your current software - importer supports many Joomla
				and standalone forums. Full list of supported software can be found from the left.
			</p>
			<p>
				Please click the software you want to import from. This action will take you into the
				next page containing more options. <strong>Note:</strong> Going to next page will not start import.
			</p>
			<p>
				<strong>Grayed out</strong> imports are still experimental.
			</p>
		</div>
		<?php echo JHtml::_('tabs.end'); ?>
	</div>
</div>
