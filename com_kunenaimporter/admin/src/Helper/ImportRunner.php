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

use Kunena\Component\Importer\Administrator\Exporter\Exporter;
use Kunena\Component\Importer\Administrator\Model\ImportModel;

/**
 * The import, in batches, until it is done or the time of the request is over: the page of the import and the command
 * of the console run the same import. The progress is in the state of the importer, so that the next run continues.
 *
 * @since  8.0.0
 */
final class ImportRunner
{
    /** The rows of one batch of the import. */
    public const int IMPORT_LIMIT = 500;

    /** The users of one batch of the mapping. */
    public const int MAP_LIMIT = 100;

    /** The progress of a mapping which has not started. */
    public const array MAP_EMPTY = ['start' => 0, 'all' => 0, 'new' => 0, 'conflict' => 0, 'failed' => 0, 'total' => 0, 'now' => 0];

    /**
     * @param   \Closure(): bool  $timeout  Whether the time of this run is over (checked after each batch).
     */
    public function __construct(
        private readonly Exporter $exporter,
        private readonly ImportModel $importer,
        private readonly \Closure $timeout
    ) {
    }

    /**
     * Import the options of $params (option => 1 to start it again, 0 to continue it), in the order of the import.
     * A finished option is taken out of $params.
     *
     * @param   ?\Closure(string $option, int $done): void  $progress  Told after each batch.
     *
     * @return  bool  Whether the time was over before the import was done.
     */
    public function import(array &$params, ?\Closure $progress = null): bool
    {
        $state   = ImporterState::getInstance();
        $timeout = false;

        // Whether the users of Joomla are deleted with the users of the forum.
        $truncatejoomla = $this->exporter->external && $state->getParam('usermode') === 'external';

        foreach ($this->importer->getImportOptions() as $option) {
            if (!isset($params[$option])) {
                continue;
            }

            $start   = (int) $state->get($option);
            $lastkey = $start > 0 ? $state->get('lastkey' . $option, 0) : 0;

            do {
                if ($start < 0 || $params[$option]) {
                    $this->importer->truncateData($option, $truncatejoomla);
                    $params[$option] = $start = 0;
                    $lastkey         = 0;
                }

                $data   = $this->exporter->exportData($option, $start, self::IMPORT_LIMIT, $lastkey);
                $icount = $this->importer->importData($option, $data);
                $count  = \count($data);
                $start += $count;

                // The last key of the batch: the next batch starts after it (much faster than an offset).
                if (end($data) !== false) {
                    $lastkey = key($data);
                }

                if ($option === 'createusers') {
                    $state->set('MapUsers', (int) $state->get('MapUsers') + $icount);
                }

                $state->set($option, $start);
                $state->set('lastkey' . $option, $lastkey);
                $timeout = ($this->timeout)();

                unset($data);

                if ($progress) {
                    $progress($option, $start);
                }
            } while ($count && !$timeout);

            if ($timeout) {
                break;
            }

            // The option is done: it is not imported again by the next run.
            unset($params[$option]);
        }

        return $timeout;
    }

    /**
     * Map the users of the forum to the users of Joomla, until it is done or the time is over.
     *
     * @return  array{0: array, 1: bool}  The progress (MAP_EMPTY when done), and whether the time was over.
     */
    public function mapUsers(): array
    {
        $state  = ImporterState::getInstance();
        $result = (array) $state->get('MapUsersRes', self::MAP_EMPTY) + self::MAP_EMPTY;

        do {
            $result = $this->importer->mapUsers($result, self::MAP_LIMIT);
            $state->set('MapUsersRes', $result);
            $timeout = ($this->timeout)();
        } while ($result['now'] && !$timeout);

        return [$result, $timeout];
    }
}
