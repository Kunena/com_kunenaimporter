<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Component\Importer\Administrator\Helper;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;
use RuntimeException;

/**
 * The settings (params) and the progress of the import (custom_data), both kept in the row of the component in #__extensions.
 *
 * @since  8.0.0
 */
final class ImporterState
{
    private static ?ImporterState $instance = null;

    private int $extensionId;

    private Registry $state;

    private Registry $params;

    private bool $dirty = false;

    private function __construct()
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName(['extension_id', 'params', 'custom_data']))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_kunenaimporter'));
        $row = $db->setQuery($query)->loadObject();

        if (!$row) {
            throw new RuntimeException('The Kunena Importer component is not installed.', 500);
        }

        $this->extensionId = (int) $row->extension_id;
        $this->state       = new Registry($row->custom_data ?: '{}');
        $this->params      = new Registry($row->params ?: '{}');
    }

    public function __destruct()
    {
        $this->save();
    }

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * The settings of the importer. The exporters share this object: a path they detect is saved with the settings.
     */
    public function getParams(): Registry
    {
        return $this->params;
    }

    public function setParam(string $path, mixed $value): void
    {
        $this->dirty = true;
        $this->params->set($path, $value);
    }

    public function getParam(string $path, mixed $default = null): mixed
    {
        return $this->params->get($path, $default);
    }

    public function set(string $path, mixed $value): void
    {
        $this->dirty = true;
        $this->state->set($path, $value);
    }

    public function get(string $path, mixed $default = null): mixed
    {
        return $this->state->get($path, $default);
    }

    /**
     * Choose the forum to import. Another forum than the current one starts from nothing: the path of the previous one
     * is not its path, and nothing of the previous import is done.
     *
     * @param   string[]  $options  The import options (ImportModel::getImportOptions()).
     */
    public function chooseForum(string $forum, array $options): void
    {
        if ($this->getParam('extforum') === $forum) {
            return;
        }

        $this->setParam('extforum', $forum);
        $this->setParam('path', '');
        $this->setParam('usermode', 'joomla');
        $this->setParam('useradd', 'no');

        foreach (['state', 'Users', 'MapUsersRes', 'check', 'failed', 'failedmsg', 'missingfiles'] as $name) {
            $this->set($name, null);
        }

        foreach ($options as $option) {
            $this->set($option, -1);
        }
    }

    public function save(): void
    {
        if (!$this->dirty) {
            return;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = ' . $db->quote($this->params->toString()))
            ->set($db->quoteName('custom_data') . ' = ' . $db->quote($this->state->toString()))
            ->where($db->quoteName('extension_id') . ' = ' . $this->extensionId);
        $db->setQuery($query)->execute();

        $this->dirty = false;
    }
}
