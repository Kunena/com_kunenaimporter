<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Component\Importer\Administrator\Table;

\defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * A user of the external forum (#__kunenaimporter_users) and the Joomla user it is mapped to (id).
 *
 * The external id (extid) comes from the forum, so a new row has its key already: whether the row exists decides between an
 * insert and an update, not the key (Joomla's Table would update a row which is not there).
 *
 * @since  8.0.0
 */
class ExtUser
{
    /** The columns of #__kunenaimporter_users which are written. */
    private const array COLUMNS = ['extid', 'extusername', 'id', 'name', 'username', 'email', 'password', 'usertype', 'block',
        'sendEmail', 'registerDate', 'lastvisitDate', 'activation', 'params', 'conflict', 'error', 'migrated'];

    /** Columns which are NOT NULL: an empty value of the exporter is stored as ''. */
    private const array NOT_NULL = ['extusername', 'email', 'password', 'usertype', 'activation'];

    public $extid = null;

    public $extusername = null;

    public $id = null;

    public $name = null;

    public $username = null;

    public $email = null;

    public $password = null;

    public $usertype = null;

    public $block = null;

    public $sendEmail = null;

    public $registerDate = null;

    public $lastvisitDate = null;

    public $activation = null;

    public $params = null;

    public $conflict = null;

    public $error = null;

    /** 1 when the importer created the Joomla user: only such a user signs in with the password of the forum. */
    public $migrated = 0;

    private bool $exists = false;

    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    public function load(int $extid): bool
    {
        $query = $this->db->createQuery()
            ->select('*')
            ->from($this->db->quoteName('#__kunenaimporter_users'))
            ->where($this->db->quoteName('extid') . ' = :extid')
            ->bind(':extid', $extid, ParameterType::INTEGER);
        $row = $this->db->setQuery($query)->loadAssoc();

        if (!$row) {
            return false;
        }

        $this->bind($row);
        $this->exists = true;

        return true;
    }

    public function bind(array|object $data): void
    {
        foreach ((array) $data as $key => $value) {
            if (\in_array($key, self::COLUMNS, true)) {
                $this->$key = $value;
            }
        }
    }

    /**
     * Get, and with an argument set, whether the row is in the database.
     */
    public function exists(?bool $exists = null): bool
    {
        $return = $this->exists;

        if ($exists !== null) {
            $this->exists = $exists;
        }

        return $return;
    }

    /**
     * @return  array<string, mixed>
     */
    public function getProperties(): array
    {
        $properties = [];

        foreach (self::COLUMNS as $column) {
            $properties[$column] = $this->$column;
        }

        return $properties;
    }

    public function save(array $data = []): bool
    {
        $this->bind($data);

        return $this->store();
    }

    public function store(): bool
    {
        $row = (object) $this->getProperties();

        foreach (['registerDate', 'lastvisitDate'] as $date) {
            if (!$row->$date || str_starts_with((string) $row->$date, '0000-00-00')) {
                $row->$date = null;
            }
        }

        foreach (self::NOT_NULL as $column) {
            $row->$column ??= '';
        }

        if ($this->exists) {
            // The id is written also when it is null: mapping a user back to nobody clears it.
            $this->db->updateObject('#__kunenaimporter_users', $row, 'extid', true);
        } else {
            $this->db->insertObject('#__kunenaimporter_users', $row, 'extid');
            $this->extid  = $row->extid;
            $this->exists = true;
        }

        return true;
    }

    /**
     * The Joomla users of the given external users.
     *
     * @param   int[]  $extids  The ids of the external users.
     *
     * @return  object[]  (id, extid, lastvisitDate) by extid.
     */
    public static function loadIdMap(DatabaseInterface $db, array $extids): array
    {
        $extids = array_values(array_unique(array_map('intval', $extids)));

        if (!$extids) {
            return [];
        }

        $query = $db->createQuery()
            ->select($db->quoteName(['id', 'extid', 'lastvisitDate']))
            ->from($db->quoteName('#__kunenaimporter_users'))
            ->whereIn($db->quoteName('extid'), $extids);

        return $db->setQuery($query)->loadObjectList('extid');
    }
}
