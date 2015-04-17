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
defined('_JEXEC') or die ();

class Com_KunenaImporterInstallerScript
{
	/**
	 * List of supported versions. Newest version first!
	 *
	 * @var array
	 */
	protected $versions = array(
		'PHP'     => array(
			'5.3' => '5.3.1',
			'0'   => '5.4.15' // Preferred version
		),
		'MySQL'   => array(
			'5.1' => '5.1',
			'0'   => '5.5' // Preferred version
		),
		'Joomla!' => array(
			'3.4' => '3.4.0',
			'3.3' => '3.3.6',
			'3.2' => '3.2.7',
			'3.1' => '3.1.5',
			'3.0' => '3.0.4',
			'2.5' => '2.5.28',
			'0'   => '3.3.6' // Preferred version
		)
	);

	/**
	 * List of required PHP extensions.
	 *
	 * @var array
	 */
	protected $extensions = array('dom', 'gd', 'json', 'pcre', 'SimpleXML');

	/**
	 * @param string              $type
	 * @param JInstallerComponent $parent
	 *
	 * @return bool
	 *
	 */
	public function preflight($type, $parent)
	{
		// Prevent installation if requirements are not met.
		if (!$this->checkRequirements())
		{
			return false;
		}

		return true;
	}

	/**
	 * @param string              $type
	 * @param JInstallerComponent $parent
	 *
	 */
	function postflight($type, $parent)
	{
		$path = $parent->getParent()->getPath('extension_root');
		$name = $parent->get('name');

		// Delete old manifest file.
		if (JFile::exists("{$path}/{$name}.j25.xml"))
		{
			JFile::delete("{$path}/{$name}.j25.xml");
		}
	}

	public function checkRequirements()
	{
		$db   = JFactory::getDbo();
		$pass = $this->checkVersion('PHP', phpversion());
		$pass &= $this->checkVersion('Joomla!', JVERSION);
		$pass &= $this->checkVersion('MySQL', $db->getVersion());
		$pass &= $this->checkDbo($db->name, array('mysql', 'mysqli'));
		$pass &= $this->checkExtensions($this->extensions);

		return $pass;
	}

	// Internal functions

	protected function checkVersion($name, $version)
	{
		$app = JFactory::getApplication();

		$major = $minor = 0;

		foreach ($this->versions[$name] as $major => $minor)
		{
			if (!$major || version_compare($version, $major, '<'))
			{
				continue;
			}
			if (version_compare($version, $minor, '>='))
			{
				return true;
			}
			break;
		}

		if (!$major)
		{
			$minor = reset($this->versions[$name]);
		}

		$recommended = end($this->versions[$name]);
		$app->enqueueMessage(sprintf("%s %s is not supported. Minimum required version is %s %s, but it is higly recommended to use %s %s or later.", $name, $version, $name, $minor, $name, $recommended), 'notice');

		return false;
	}

	protected function checkDbo($name, $types)
	{
		$app = JFactory::getApplication();

		if (in_array($name, $types))
		{
			return true;
		}

		$app->enqueueMessage(sprintf("Database driver '%s' is not supported. Please use MySQL instead.", $name), 'notice');

		return false;
	}

	protected function checkExtensions($extensions)
	{
		$app = JFactory::getApplication();

		$pass = 1;

		foreach ($extensions as $name)
		{
			if (!extension_loaded($name))
			{
				$pass = 0;
				$app->enqueueMessage(sprintf("Required PHP extension '%s' is missing. Please install it into your system.", $name), 'notice');
			}
		}

		return $pass;
	}
}
