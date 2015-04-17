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

// Import Joomla! libraries
jimport('joomla.application.component.model');
jimport('joomla.application.application');
jimport('joomla.filesystem.file');
jimport('joomla.filesystem.folder');

class KunenaimporterExportBase extends JModelLegacy
{
	/**
	 * Extension name ([a-z0-9_], wihtout 'com_' prefix)
	 *
	 * @var string
	 */
	public $extname = null;

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = null;

	/**
	 * External application
	 *
	 * @var bool
	 */
	public $external = false;

	/**
	 * Minimum required version
	 *
	 * @var string or null
	 */
	protected $versionmin = null;

	/**
	 * Maximum accepted version
	 *
	 * @var string or null
	 */
	protected $versionmax = null;

	/**
	 * Current version
	 *
	 * @var string
	 */
	protected $version = null;

	/**
	 * @var JRegistry
	 */
	protected $config = null;

	public $params = null;
	protected $relpath = null;
	protected $basepath = null;
	var $ext_database = null;
	var $ext_same = false;
	var $messages = array();

	public function __construct($config = array())
	{
		// Guess the option from the class name (Option)Export(View).
		if (empty($this->option))
		{
			$r = null;

			if (!preg_match('/(.*)Export/i', get_class($this), $r))
			{
				throw new Exception(JText::_('JLIB_APPLICATION_ERROR_MODEL_GET_NAME'), 500);
			}

			$this->option = 'com_' . strtolower($r[1]);
		}

		parent::__construct($config);

		// Get component parameters
		$component    = JComponentHelper::getComponent('com_kunenaimporter');
		$this->params = $component->params;

		$this->getPath();

		if (!$this->detectComponent())
		{
			return;
		}

		$this->ext_database = $this->getDatabase();
		$this->initialize();
	}

	/**
	 * Method to get the model name
	 *
	 * The model name. By default parsed using the classname or it can be set
	 * by passing a $config['name'] in the class constructor
	 *
	 * @return  string  The name of the model
	 *
	 * @throws  Exception
	 */
	public function getName()
	{
		if (empty($this->name))
		{
			$this->name = 'export';
		}

		return $this->name;
	}

	/**
	 * Get forum path from importer configuration
	 *
	 * @param bool $absolute
	 *
	 * @return string Relative path
	 */
	public function getPath($absolute = false)
	{
		if (!$this->external)
		{
			return '';
		}

		// No path set, try auto detecting forum
		if (!$this->params->get('path'))
		{
			// Find forum from Joomla root
			if ($this->detectComponent(JPATH_ROOT))
			{
				return JPATH_ROOT;
			}

			// Count parent directories to www root
			$parents = trim(JURI::root(true), '/');
			$parents = $parents ? count(explode('/', $parents)) : 0;

			// Create subdirectory lists
			$folders = array();

			while ($parents >= 0)
			{
				$ppath           = trim(str_repeat('/..', $parents), '/');
				$folders[$ppath] = JFolder::folders(JPATH_ROOT . "/{$ppath}");
				$parents--;
			}

			// Find forum from all subdirectories
			foreach ($folders as $ppath => $parent)
			{
				foreach ($parent as $folder)
				{
					if ($this->detectComponent(JPATH_ROOT . "/{$ppath}/{$folder}"))
					{
						$path = trim("{$ppath}/{$folder}", '/');;
						break;
					}
				}
			}
		}

		$this->relpath  = isset($path) ? $path : $this->params->get('path');
		$this->basepath = JPATH_ROOT . "/{$this->relpath}";
		$this->params->set('path', $this->relpath);

		return $absolute ? $this->basepath : $this->relpath;
	}

	public function detectComponent()
	{
		static $enabled = null;

		if ($enabled === null)
		{
			if (!$this->extname || $this->external)
			{
				// External software needs its own detection
				$enabled = false;
			}
			else
			{
				$db    = JFactory::getDbo();
				$query = $db->getQuery(true);
				$query->select('extension_id AS "id", element AS "option", params, enabled');
				$query->from('#__extensions');
				$query->where('`type` = ' . $db->quote('component'));
				$query->where('`element` = ' . $db->quote("com_{$this->extname}"));
				$db->setQuery($query);
				$enabled = $db->loadObject();
			}
		}

		return $enabled;
	}

	public function getDatabase()
	{
		return JFactory::getDbo();
	}

	public function initialize()
	{
	}

	public function &getConfig()
	{
		if (empty($this->config))
		{
			$this->config = JComponentHelper::getParams("com_{$this->extname}");
		}

		return $this->config;
	}

	public function getExportOptions(KunenaimporterModelImport $importer)
	{
		$options   = $importer->getImportOptions();
		$exportOpt = array();

		foreach ($options as $option)
		{
			$count = $this->countData($option);

			if ($count !== false)
			{
				$exportOpt[] = array(
					'name'   => $option,
					'task'   => 'COM_KUNENAIMPORTER_TASK_' . $option,
					'desc'   => 'COM_KUNENAIMPORTER_DESCRIPTION_' . $option,
					'status' => (int) KunenaimporterState::getInstance()->get($option),
					'total'  => $count);
			}
		}

		return $exportOpt;
	}

	public function isCompatible($version)
	{
		if ((!empty($this->versionmin) && version_compare($version, $this->versionmin, '<')) ||
			(!empty($this->versionmax) && version_compare($version, $this->versionmax, '>')))
		{
			return false;
		}

		return true;
	}

	public function detect()
	{
		// Kunena detection and version check
		$minKunenaVersion = '3.0.99';

		if (!class_exists('KunenaForum') || !KunenaForum::isCompatible($minKunenaVersion) || !KunenaForum::installed())
		{
			$this->addMessage('<div>Kunena version: <b style="color:red">FAILED</b></div>');
			$this->addMessage('<br /><div><b>You need to install Kunena ' . $minKunenaVersion . '!</b></div>');
			$this->setError('Kunena not detected!');

			return false;
		}

		$this->addMessage('<div>Kunena version: <b style="color:green">' . KunenaForum::version() . '</b></div>');

		if (get_class($this) == __CLASS__)
		{
			$this->addMessage('<br /><div><b>Please select forum software!</b></div>');
			$this->setError('Forum not selected!');

			return false;
		}

		if ($this->external)
		{
			if (is_dir((string) $this->basepath))
			{
				$this->relpath = JPath::clean((string) $this->relpath);
				$this->addMessage('<div>Using relative path: <b style="color:green">' . $this->relpath . '</b></div>');
			}
			else
			{
				$this->setError($this->exttitle . " not found from {$this->basepath}");
				$this->addMessage('<div>Using relative path: <b style="color:red">' . $this->relpath . '</b></div>');
				$this->addMessage('<div><b>Error:</b> ' . $this->getError() . '</div>');

				return false;
			}
		}

		if (!$this->detectComponent())
		{
			$this->setError($this->exttitle . ' has not been installed into your system!');
			$this->addMessage('<div>Detecting ' . $this->exttitle . ': <b style="color:red">FAILED</b></div>');
			$this->addMessage('<br /><div><b>Error:</b> ' . $this->getError() . '</div>');

			return false;
		}

		$this->addMessage('<div>Detecting ' . $this->exttitle . ': <b style="color:green">OK</b></div>');

		if (JError::isError($this->ext_database))
		{
			$this->setError($this->ext_database->getErrorMsg());
		}
		elseif (!$this->ext_database)
		{
			$this->setError('Database not configured.');
		}

		if ($this->getError())
		{
			$this->addMessage('<div>Database connection: <b style="color:red">FAILED</b></div>');
			$this->addMessage('<br /><div><b>Please check that your external database settings are correct!</b></div><div><b>Error:</b> ' . $this->getError() . '</div>');

			return false;
		}

		$this->addMessage('<div>Database connection: <b style="color:green">OK</b></div>');

		// Check if version is compatible with importer
		$this->version = $this->getVersion();

		if (!$this->isCompatible($this->version))
		{
			$this->setError("Unsupported forum: {$this->exttitle} {$this->version}");
			$this->addMessage('<div>' . $this->exttitle . ' version: <b style="color:red">' . $this->version . '</b></div>');
			$this->addMessage('<div><b>Error:</b> ' . $this->getError() . '</div>');

			return false;
		}

		$this->addMessage('<div>' . $this->exttitle . ' version: <b style="color:green">' . $this->version . '</b></div>');

		return true;
	}

	/**
	 * Get component version
	 */
	public function getVersion()
	{
		// Version can usually be found from <name>.xml file
		$xml = JPATH_ADMINISTRATOR . "/components/com_{$this->extname}/{$this->extname}.xml";

		if (!JFile::exists($xml))
		{
			return false;
		}

		$parser = simplexml_load_file($xml);

		return (string) $parser->version[0];
	}

	protected function addMessage($msg)
	{
		$this->messages[] = $msg;
	}

	public function getMessages()
	{
		return implode('', $this->messages);
	}

	/**
	 * Remove htmlentities, addslashes etc
	 *
	 * @param string $s String
	 */
	protected function parseText(&$s)
	{
	}

	/**
	 * Convert BBCode to Kunena BBCode
	 *
	 * @param string $s String
	 */
	protected function parseBBCode(&$s)
	{
	}

	/**
	 * Convert HTML to Kunena BBCode
	 *
	 * @param string $html
	 */
	protected function parseHTML(&$html)
	{
		$doc = new DOMDocument();
		libxml_use_internal_errors(true);
		$doc->preserveWhiteSpace = false;
		$doc->loadHTML('<?xml encoding="UTF-8"><html><body><div>' . preg_replace('|[\r\n]|', ' ', $html) . '</div></body></html>');
		$nodes = $doc->getElementsByTagName('p');

		foreach ($nodes as $node)
		{
			/** @var DOMElement $node */
			$node->insertBefore(new DOMText("\n"));
		}

		$nodes = $doc->getElementsByTagName('div');

		foreach ($nodes as $node)
		{
			$node->insertBefore(new DOMText("\n"));
		}

		$node = $doc->getElementsByTagName('div')->item(0);
		$html = trim($this->parseHtmlChildren($node));
		libxml_clear_errors();
	}

	protected function parseHtmlChildren(DomElement $node)
	{
		$output = '';

		if ($node->hasChildNodes())
		{
			$children = $node->childNodes;
			foreach ($children as $child)
			{
				switch ($child->nodeType)
				{
					CASE XML_ELEMENT_NODE:
						$output .= $this->parseHtmlChildren($child);
						break;
					case XML_TEXT_NODE:
						$output .= preg_replace('/[\r\n ]+/', ' ', $child->data);
						break;
					case XML_CDATA_SECTION_NODE:
						$output .= $child->data;
						break;
				}
			}
		}

		return $this->parseHtmlNode($node, $output);
	}

	protected function parseHtmlNode(DomElement $node, $output)
	{
		$tag = $node->tagName;

		switch ($tag)
		{
			case 'br':
				return "\n";
			case 'b':
			case 'strong':
				return "[b]{$output}[/b]";
			case 'i':
			case 'em':
				return "[i]{$output}[/i]";
			case 'u':
				return "[u]{$output}[/u]";
			case 'span':
				$style = $node->getAttribute('style');

				if ($style == 'text-decoration: underline;')
				{
					$output = "[u]{$output}[/u]";
				}

				return $output;
			case 'a':
				return "[url={$node->getAttribute('href')}]{$output}[/url]";
			case 'img':
				return "[img]{$node->getAttribute('src')}[/img]";
			case 'address':
				return "{$output}";
			case 'h1':
				return "\n[size=6]{$output}[/size]";
			case 'h2':
				return "\n[size=5]{$output}[/size]";
			case 'h3':
				return "\n[size=4]{$output}[/size]";
			case 'h4':
				return "\n[size=3]{$output}[/size]";
			case 'h5':
				return "\n[size=2]{$output}[/size]";
			case 'h6':
				return "\n[size=1]{$output}[/size]";
			case 'pre':
			case 'li':
			case 'ul':
			case 'ol':
				return "\n[{$tag}]{$output}[/{$tag}]";
			case 'hr':
				return "\n[hr]";
			case 'p':
				$output = trim($output);

				if (!$output)
				{
					return '';
				}

				$style = $node->getAttribute('style');

				if ($node->getAttribute('class' == 'caption'))
				{
					$output = "[center]{$output}[/center]";
				}
				elseif ($style == 'text-align: left;')
				{
					$output = "[left]{$output}[/left]";
				}
				elseif ($style == 'text-align: center;')
				{
					$output = "[center]{$output}[/center]";
				}
				elseif ($style == 'text-align: right;')
				{
					$output = "[right]{$output}[/right]";
				}

				return "\n{$output}";
			case 'div':
			default:
				return "{$output}";
		}
	}

	/**
	 * Map Joomla user to external user
	 *
	 * @param object $joomlauser StdClass(id, username, email)
	 *
	 * @return int External user ID
	 */
	public function mapJoomlaUser($joomlauser)
	{
		return $joomlauser->id;
	}

	public function getCount($query)
	{
		$this->ext_database->setQuery($query);
		$result = $this->ext_database->loadResult();

		if ($this->ext_database->getErrorNum())
		{
			$this->setError($this->ext_database->getErrorMsg());
			$this->addMessage('<div><b>Error:</b> ' . $this->getError() . '</div>');
		}

		return $result;
	}

	public function &getExportData($query, $start = 0, $limit = 0, $key = null)
	{
		$this->ext_database->setQuery($query, $start, $limit);
		$result = $this->ext_database->loadObjectList($key);

		if ($this->ext_database->getErrorNum())
		{
			$this->setError($this->ext_database->getErrorMsg());
			JFactory::getApplication()->enqueueMessage('<b>Error:</b> ' . $this->getError(), 'error');
		}

		return $result;
	}

	public function countData($operation)
	{
		$func = "count{$operation}";

		if (method_exists($this, $func))
		{
			return $this->$func();
		}

		return false;
	}

	public function &exportData($operation, $start = 0, $limit = 0, $lastkey = 0)
	{
		$result = array();
		$func   = "export{$operation}";

		if (method_exists($this, $func))
		{
			$result = $this->$func($start, $limit, $lastkey);
		}

		return $result;
	}

	public function countMapUsers()
	{
		if (!$this->external)
		{
			return false;
		}

		$db    = JFactory::getDbo();
		$query = "SELECT COUNT(*) FROM #__users";
		$db->setQuery($query);

		return $db->loadResult();
	}

	public function &exportMapUsers($start = 0, $limit = 0, $lastkey = 0)
	{
		$db      = JFactory::getDbo();
		$lastkey = (int) $lastkey;

		if (!$start)
		{
			// During the first run we want to map all the easy users having the same username & email.
			$query = "INSERT INTO #__kunenaimporter_users (extid, id)
				(SELECT i.extid, u.id FROM #__kunenaimporter_users AS i
				INNER JOIN #__users AS u ON i.username=u.username AND i.email=u.email
				WHERE i.id IS NULL)
			ON DUPLICATE KEY UPDATE id=VALUES(id)";
			$db->setQuery($query);
			$db->execute();
		}

		$query = "SELECT u.id, u.username, u.email, i.extid, i.id AS mapped_id
			FROM #__users AS u
			LEFT JOIN #__kunenaimporter_users AS i ON i.id=u.id
			WHERE u.id>{$lastkey}";
		$db->setQuery($query, 0, $limit);
		$users = $db->loadObjectList('id');

		foreach ($users as $user)
		{
			$extid = $user->extid ? $user->extid : $this->mapJoomlaUser($user);

			if ($extid && $user->id != $user->mapped_id)
			{
				$extuser = JTable::getInstance('ExtUser', 'KunenaImporterTable');
				$extuser->load($extid);

				if ($extuser->exists() && !$extuser->id)
				{
					$extuser->id = $user->id;

					if ($extuser->store() === false)
					{
						jexit("ERROR: Saving external data for $user->username failed: " . $extuser->getError() . "<br />");
					}
				}
			}
		}

		return $users;
	}

	public function countCreateUsers()
	{
		if (!$this->external || $this->params->get('useradd') != 'yes')
		{
			return false;
		}

		$db    = JFactory::getDbo();
		$query = "SELECT COUNT(*) FROM #__kunenaimporter_users";
		$db->setQuery($query);

		return $db->loadResult();
	}

	public function &exportCreateUsers($start = 0, $limit = 0)
	{
		$db    = JFactory::getDbo();
		$query = "SELECT * FROM #__kunenaimporter_users ORDER BY extid";
		$db->setQuery($query, $start, $limit);
		$extusers = $db->loadObjectList('extid');
		$users    = array();

		foreach ($extusers as $user)
		{
			$extuser = JTable::getInstance('ExtUser', 'KunenaImporterTable');
			$extuser->bind(get_object_vars($user));
			$extuser->exists(true);
			$users[] = $extuser;
		}

		return $users;
	}
}
