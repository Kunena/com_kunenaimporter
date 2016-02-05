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

class KunenaimporterState
{
	protected static $instance;

	protected $component;

	/**
	 * @var JRegistry
	 */
	protected $state;

	/**
	 * @var JRegistry
	 */
	protected $params;

	protected $dirty = false;

	public function __construct()
	{
		$this->component = JTable::getInstance('extension');
		$success         = $this->component->load(array('element' => 'com_kunenaimporter'));

		if (!$success)
		{
			throw new RuntimeException('Importer component not found!', 500);
		}

		$this->state  = new JRegistry($this->component->custom_data);
		$this->params = new JRegistry($this->component->params);
	}

	public function __destruct()
	{
		if ($this->dirty)
		{
			$this->save();
		}
	}

	public function setParam($path, $value)
	{
		$this->dirty = true;

		return $this->params->set($path, $value);
	}

	public function getParam($path, $value = null)
	{
		return $this->params->get($path, $value);
	}

	public function set($path, $value)
	{
		$this->dirty = true;

		return $this->state->set($path, $value);
	}

	public function get($path, $value = null)
	{
		return $this->state->get($path, $value);
	}

	public function save()
	{
		if ($this->dirty === false)
		{
			return true;
		}

		$this->component->params      = $this->params->toString();
		$this->component->custom_data = $this->state->toString();

		$this->dirty = false;

		// Store the settings.
		if (!$this->component->check() || !$this->component->store() || !$this->component->checkin())
		{
			throw RuntimeException('Importer could not save its state: ' . $this->component->getError());
		}

		// Set the error to empty and return true.
		$this->component->setError('');

		return true;
	}

	/**
	 * @return KunenaimporterState
	 */
	public static function getInstance()
	{
		if (!static::$instance)
		{
			static::$instance = new KunenaimporterState;
		}

		return static::$instance;
	}

	public static function addSubmenu($vName)
	{
		JHtmlSidebar::addEntry(
			'test',
			'index.php?option=com_kunenaimporter&view=test',
			$vName == 'banners'
		);
	}

}
