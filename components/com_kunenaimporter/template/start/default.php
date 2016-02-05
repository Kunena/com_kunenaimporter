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
JFactory::getApplication()->enqueueMessage('WARNING: Using this component may cause data losses in your site! Please follow the instructions!', 'notice')
?>
<div class="row-fluid">
	<div class="span7">
		<h2  style="clear:both; padding-top: 20px;">3rt Party Integrations</h2>
		<ul class="thumbnails">
			<li class="span2">
				<div class="thumbnail">
					<a href="index.php?option=com_kunenaimporter&amp;task=start&amp;select=jomsocial&amp;<?php echo JSession::getFormToken() ?>=1">
						<?php
						echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/jomsocial.png', 'JomSocial') ?>
						<p>JomSocial</p>
					</a>
				</div>
			</li>
			<li class="span2">
				<div class="thumbnail">
					<a href="index.php?option=com_kunenaimporter&amp;task=start&amp;select=cb&amp;<?php echo JSession::getFormToken() ?>=1">
						<?php
						echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/cb.png', 'CB') ?>
						<p>Community Builder</p>
					</a>
				</div>
			</li>
		</ul>

		<h2 style="clear:both; padding-top: 10px;">Joomla Components</h2>
		<ul class="thumbnails">
			<li class="span2">
				<div class="thumbnail">
					<a href="index.php?option=com_kunenaimporter&amp;task=start&amp;select=agora&amp;<?php echo JSession::getFormToken() ?>=1">
						<?php echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/agora.png', 'Agora') ?>
						<p>Agora</p>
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
						<?php echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/discussions.png', 'Discussions') ?>
						<p>Discussions</p>
					</a>
				</div>
			</li>
			<li class="span2">
				<div class="thumbnail">
					<a href="index.php?option=com_kunenaimporter&amp;task=start&amp;select=joobb&amp;<?php echo JSession::getFormToken() ?>=1">
						<?php echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/joobb.png', 'Joo!BB') ?>
						<p>Joo!BB</p>
					</a>
				</div>
			</li>
			<li class="span2">
				<div class="thumbnail">
					<a href="index.php?option=com_kunenaimporter&amp;task=start&amp;select=ninjaboard&amp;<?php echo JSession::getFormToken() ?>=1">
						<?php echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/ninjaboard.png', 'Ninjaboard') ?>
						<p>Ninjaboard</p>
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
						<?php echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/pnphpbb2.png', 'PNphpBB2') ?>
						<p>PNphpBB2</p>
					</a>
				</div>
			</li>
			<li class="span2">
				<div class="thumbnail">
					<a href="index.php?option=com_kunenaimporter&amp;task=start&amp;select=smf2&amp;<?php echo JSession::getFormToken() ?>=1">
						<?php echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/smf2.png', 'SMF2') ?>
						<p>SMF2</p>
					</a>
				</div>
			</li>
			<li class="span2">
				<div class="thumbnail">
					<a href="index.php?option=com_kunenaimporter&amp;task=start&amp;select=vbulletin&amp;<?php echo JSession::getFormToken() ?>=1">
						<?php echo JHTML::_('image', 'administrator/components/com_kunenaimporter/assets/vbulletin.png', 'vbulletin') ?>
						<p>vBulletin</p>
					</a>
				</div>
			</li>
		</ul>
	</div>
	<div class="span5">
		<div>
			<h3>Kunena Info</h3>
			<div>
				<dl class="dl-horizontal">
					<hr class="hr-condensed">
					<dt><?php echo JText::_('Version') ?>:</dt>
					<dd><?php echo KunenaForum::version(); ?></dd>
					<hr class="hr-condensed">
					<dt><?php echo JText::_('Codename') ?>:</dt>
					<dd><?php echo KunenaForum::versionName(); ?></dd>
					<hr class="hr-condensed">
					<dt><?php echo JText::_('Date') ?>:</dt>
					<dd><?php echo KunenaForum::versionDate(); ?></dd>
				</dl>
			</div>
		</div>
		<br />
		<br />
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
		</div>
		<?php echo JHtml::_('tabs.end'); ?>
	</div>
</div>
