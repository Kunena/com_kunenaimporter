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

class KunenaImporterHelper extends JHelperContent
{

	public static function addSubmenu($vName)
	{
		JHtmlSidebar::addEntry(
			'import',
			'index.php?option=com_kunenaimporter&view=import',
			$vName == 'banners'
		);
	}

}
