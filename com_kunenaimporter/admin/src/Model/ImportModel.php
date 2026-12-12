<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Component\Importer\Administrator\Model;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Table\User as UserTable;
use Joomla\CMS\Table\Usergroup;
use Joomla\CMS\User\UserHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Filesystem\File;
use Joomla\Filesystem\Folder;
use Kunena\Component\Importer\Administrator\Helper\ImporterState;
use Kunena\Component\Importer\Administrator\Helper\KunenaWriter;
use Kunena\Component\Importer\Administrator\Table\ExtUser;
use Kunena\Forum\Libraries\Config\KunenaConfig;

/**
 * Imports the data of an exporter into Kunena 8.
 *
 * @since  8.0.0
 */
class ImportModel
{
    /**
     * The import options, in the order of the import: users before what they wrote, categories before topics.
     */
    private const array OPTIONS = ['config', 'usergroups', 'users', 'mapusers', 'createusers', 'userprofile', 'avatars', 'ranks',
        'sessions', 'categories', 'usercategories_role', 'usercategories_allreadtime', 'usercategories_subscribed', 'topics',
        'messages', 'polls', 'pollsoptions', 'pollsusers', 'usertopics_allreadtime', 'usertopics_subscribed', 'attachments',
        'favorites', 'thankyou', 'usersbanned', 'smilies', 'announcements', 'avatargalleries', 'redirects'];

    /**
     * The tables of Kunena 8 which an option fills with its rows.
     */
    private const array TABLES = [
        'users'         => '#__kunenaimporter_users',
        'userprofile'   => '#__kunena_users',
        'ranks'         => '#__kunena_ranks',
        'sessions'      => '#__kunena_sessions',
        'categories'    => '#__kunena_categories',
        'topics'        => '#__kunena_topics',
        'messages'      => '#__kunena_messages',
        'polls'         => '#__kunena_polls',
        'pollsoptions'  => '#__kunena_polls_options',
        'pollsusers'    => '#__kunena_polls_users',
        'attachments'   => '#__kunena_attachments',
        'smilies'       => '#__kunena_smileys',
        'announcements' => '#__kunena_announcement',
        'thankyou'      => '#__kunena_thankyou',
        'usersbanned'   => '#__kunena_users_banned',
        'redirects'     => '#__kunenaimporter_redirects',
    ];

    /**
     * The columns with the id of a user, which change from the id of the forum into the id of the Joomla user.
     */
    private const array USER_FIELDS = [
        'topics'         => ['first_post_userid', 'last_post_userid'],
        'messages'       => ['userid', 'modified_by'],
        'attachments'    => ['userid'],
        'favorites'      => ['userid'],
        'userprofile'    => ['userid'],
        'avatars'        => ['userid'],
        'sessions'       => ['userid'],
        'usercategories' => ['user_id'],
        'usertopics'     => ['user_id'],
        'pollsusers'     => ['userid'],
        'thankyou'       => ['userid', 'targetuserid'],
        'usersbanned'    => ['userid', 'created_by', 'modified_by'],
        'announcements'  => ['created_by'],
    ];

    /**
     * The Joomla groups of the user types of the forums.
     */
    private const array USERTYPES = ['Registered' => 2, 'Author' => 3, 'Editor' => 4, 'Publisher' => 5, 'Manager' => 6,
        'Administrator' => 7, 'Super Administrator' => 8, 'Super Users' => 8];

    private DatabaseInterface $db;

    private KunenaWriter $writer;

    private int $timedelta = 0;

    /** @var array<int, object> The Joomla users of the external users of the current batch, by extid. */
    private array $useridmap = [];

    public function __construct()
    {
        $this->db     = Factory::getContainer()->get(DatabaseInterface::class);
        $this->writer = new KunenaWriter($this->db);

        // The query monitor of a debug site stays: the debug plugin needs it at the end of the request (without it the
        // request ends with an error 500), and a batch of the import is short.
    }

    /**
     * The tables in Kunena of the options whose rows are one row in Kunena each: the report compares their counts.
     */
    private const array REPORTED = ['users' => '#__kunenaimporter_users', 'ranks' => '#__kunena_ranks',
        'categories' => '#__kunena_categories', 'topics' => '#__kunena_topics', 'messages' => '#__kunena_messages',
        'polls' => '#__kunena_polls', 'pollsoptions' => '#__kunena_polls_options', 'pollsusers' => '#__kunena_polls_users',
        'attachments' => '#__kunena_attachments', 'smilies' => '#__kunena_smileys', 'announcements' => '#__kunena_announcement',
        'thankyou' => '#__kunena_thankyou', 'usersbanned' => '#__kunena_users_banned', 'redirects' => '#__kunenaimporter_redirects'];

    /**
     * The report of the import: for each option which was imported, its rows in the forum and in Kunena, the rows
     * which failed (with the first errors) and the attachments whose file was not found.
     *
     * @param   array<int, array{name: string, task: string, status: int, total: int}>  $options  Of Exporter::getExportOptions().
     *
     * @return  array<int, array{task: string, forum: int, kunena: ?int, failed: int, missing: int, errors: string[]}>
     */
    public function getReport(array $options): array
    {
        $state  = ImporterState::getInstance();
        $report = [];

        foreach ($options as $option) {
            $name = $option['name'];

            if ($option['status'] <= 0) {
                continue;
            }

            $kunena = isset(self::REPORTED[$name])
                ? (int) $this->db->setQuery('SELECT COUNT(*) FROM ' . $this->db->quoteName(self::REPORTED[$name]))->loadResult()
                : null;

            $report[] = [
                'name'    => $name,
                'task'    => $option['task'],
                'forum'   => (int) $option['total'],
                'kunena'  => $kunena,
                'failed'  => (int) $state->get('failed.' . $name),
                'missing' => (int) $state->get('missingfiles.' . $name),
                'errors'  => (array) $state->get('failedmsg.' . $name, []),
            ];

            // The users who have no Joomla account yet: their messages are shown as by guests until they get one.
            if ($name === 'users') {
                $report[array_key_last($report)]['unmapped'] = (int) $this->db->setQuery(
                    'SELECT COUNT(*) FROM #__kunenaimporter_users WHERE id IS NULL OR id <= 0'
                )->loadResult();
            }
        }

        return $report;
    }

    /**
     * @return  string[]
     */
    public function getImportOptions(): array
    {
        return self::OPTIONS;
    }

    public function getUsername(string $name): string
    {
        return strtr($name, "<>\"'%;()&", '_________');
    }

    /**
     * The Joomla users which could be the external user, the best first.
     *
     * @param   bool  $all  Also the users which are mapped already.
     *
     * @return  object[]  By points: 2 for the same username, 1 for the same email.
     */
    public function findPotentialUsers(ExtUser $extuser, bool $all = false): array
    {
        $query = $this->db->createQuery()
            ->select('u.*')
            ->from($this->db->quoteName('#__users', 'u'))
            ->join('LEFT', $this->db->quoteName('#__kunenaimporter_users', 'e'), 'e.id = u.id')
            // The collation of Joomla ignores accents (Ádmin is admin): the names are compared as written, only the case is ignored.
            ->where('(LOWER(u.username) COLLATE utf8mb4_bin = LOWER(' . $this->db->quote((string) $extuser->username) . ') COLLATE utf8mb4_bin'
                . ' OR LOWER(u.email) COLLATE utf8mb4_bin = LOWER(' . $this->db->quote((string) $extuser->email) . ') COLLATE utf8mb4_bin)');

        if (!$all) {
            $query->where('e.id IS NULL');
        } elseif ($extuser->id) {
            $query->orWhere('u.id = ' . (int) $extuser->id);
        }

        $newlist = [];

        foreach ($this->db->setQuery($query)->loadObjectList('id') as $user) {
            $points = 0;

            if ((string) $extuser->username !== '' && mb_strtolower((string) $extuser->username) === mb_strtolower($user->username)) {
                $points += 2;
            }

            if ((string) $extuser->email !== '' && mb_strtolower((string) $extuser->email) === mb_strtolower($user->email)) {
                $points += 1;
            }

            // The user of the current mapping stays in the list; another user is only a candidate when something matches.
            if ($points || (int) $user->id === (int) $extuser->id) {
                $user->points = $points;
                $newlist[]    = $user;
            }
        }

        usort($newlist, static fn ($a, $b) => $b->points <=> $a->points);

        return $newlist;
    }

    private function mapUser(ExtUser $extuser): int
    {
        if ($extuser->id !== null) {
            return (int) $extuser->id;
        }

        $userlist = $this->findPotentialUsers($extuser);
        $best     = array_shift($userlist);

        if (!$best) {
            return 0;
        }

        // Mapped by itself only when the email matches too: a username alone can belong to another person, whose account
        // would then get the messages (and the password) of the forum. Else, or with more candidates, the administrator
        // chooses (a conflict).
        $sure = ($best->points & 1) && !$userlist;

        return $sure ? (int) $best->id : -(int) $best->id;
    }

    /**
     * Map the external users to Joomla users, a batch at a time.
     *
     * @param   array  $result  The progress (start, all, new, conflict, failed, total).
     */
    public function mapUsers(array $result, int $limit): array
    {
        if (!$result['total']) {
            $result['total'] = (int) $this->db->setQuery('SELECT COUNT(*) FROM #__kunenaimporter_users WHERE id IS NULL')->loadResult();

            // During the first run map all the easy users: the same username and email.
            $this->db->setQuery(
                'INSERT INTO #__kunenaimporter_users (extid, id)
				(SELECT i.extid, u.id FROM #__kunenaimporter_users AS i
				INNER JOIN #__users AS u ON LOWER(i.username) COLLATE utf8mb4_bin = LOWER(u.username) COLLATE utf8mb4_bin
					AND LOWER(i.email) COLLATE utf8mb4_bin = LOWER(u.email) COLLATE utf8mb4_bin
				WHERE i.id IS NULL)
				ON DUPLICATE KEY UPDATE id=VALUES(id)'
            )->execute();

            $result['all'] = $result['new'] = $result['now'] = $this->db->getAffectedRows();

            return $result;
        }

        $this->db->setQuery('SELECT * FROM #__kunenaimporter_users WHERE id IS NULL AND extid > ' . (int) $result['start'] . ' ORDER BY extid LIMIT ' . max(1, $limit));
        $users = $this->db->loadAssocList();

        $result['now'] = 0;

        foreach ($users as $userdata) {
            $result['start'] = $userdata['extid'];
            $result['now']++;
            $result['all']++;

            $extuser = new ExtUser($this->db);
            $extuser->bind($userdata);
            $extuser->exists(true);
            $uid = $this->mapUser($extuser);

            if (!$uid) {
                continue;
            }

            if ($uid > 0) {
                $update = ['id' => $uid];
                $result['new']++;
            } else {
                $update = ['conflict' => abs($uid)];
                $result['conflict']++;
            }

            try {
                $extuser->save($update);

                if ($uid > 0) {
                    $this->updateUserData(-(int) $extuser->extid, $uid);
                }
            } catch (\RuntimeException $e) {
                $result['failed']++;
                Log::add("Kunena Importer: mapping {$extuser->username} failed: " . $e->getMessage(), Log::WARNING, 'kunena-import');
            }
        }

        return $result;
    }

    /**
     * Empty what an option imports.
     */
    public function truncateData(string $option, bool $truncateusers = false): void
    {
        // The report of the import starts again with the option.
        $state = ImporterState::getInstance();
        $state->set('failed.' . $option, 0);
        $state->set('failedmsg.' . $option, []);
        $state->set('missingfiles.' . $option, 0);

        switch ($option) {
            case 'config':
            case 'avatargalleries':
            case 'usergroups':
            case 'mapusers':
            case 'createusers':
            case 'avatars':
                return;
            case 'users':
                if ($truncateusers) {
                    $this->truncateJoomlaUsers();
                }

                $this->truncate('#__kunenaimporter_users');

                return;
            case 'messages':
                $this->truncate('#__kunena_messages');
                $this->truncate('#__kunena_messages_text');

                return;
            case 'categories':
                $this->truncate('#__kunena_categories');
                $this->db->setQuery("DELETE FROM #__kunena_aliases WHERE type = 'catid'")->execute();

                return;
            case 'usercategories_role':
            case 'usercategories_allreadtime':
            case 'usercategories_subscribed':
                $column = substr($option, \strlen('usercategories_'));
                $this->db->setQuery('UPDATE #__kunena_user_categories SET ' . $this->db->quoteName($column) . ' = 0')->execute();

                return;
            case 'usertopics_allreadtime':
                $this->truncate('#__kunena_user_read');

                return;
            case 'usertopics_subscribed':
                $this->db->setQuery('UPDATE #__kunena_user_topics SET subscribed = 0')->execute();

                return;
            case 'favorites':
                $this->db->setQuery('UPDATE #__kunena_user_topics SET favorite = 0')->execute();

                return;
        }

        if (!isset(self::TABLES[$option])) {
            throw new \InvalidArgumentException(\sprintf('Unknown import option: %s', $option));
        }

        $this->truncate(self::TABLES[$option]);
    }

    private function truncate(string $table): void
    {
        $this->db->setQuery('TRUNCATE TABLE ' . $this->db->quoteName($table))->execute();
    }

    /**
     * Delete the Joomla users, except the Super Users.
     */
    public function truncateJoomlaUsers(): void
    {
        $admins = $this->db->setQuery(
            'SELECT u.id FROM #__users AS u INNER JOIN #__user_usergroup_map AS m ON u.id = m.user_id WHERE m.group_id = 8'
        )->loadColumn();
        $admins = implode(',', array_map('intval', $admins));

        if (!$admins) {
            return;
        }

        // The ids of the deleted users are not given again (no reset of AUTO_INCREMENT): the articles, logs and other rows
        // which name a deleted user would otherwise belong to an imported user of the forum.
        $this->db->setQuery("DELETE FROM #__users WHERE id NOT IN ({$admins})")->execute();

        // The data of Joomla which belongs to one user goes with the user.
        foreach (['#__user_usergroup_map', '#__user_profiles', '#__user_notes', '#__user_mfa', '#__messages_cfg', '#__privacy_consents',
            '#__action_logs_users'] as $table) {
            $this->db->setQuery("DELETE FROM {$table} WHERE user_id NOT IN ({$admins})")->execute();
        }

        $this->db->setQuery("DELETE FROM #__session WHERE userid > 0 AND userid NOT IN ({$admins})")->execute();
        $this->db->setQuery(
            "DELETE v FROM #__fields_values AS v INNER JOIN #__fields AS f ON f.id = v.field_id"
            . " WHERE f.context = 'com_users.user' AND v.item_id NOT IN ('" . str_replace(',', "','", $admins) . "')"
        )->execute();
        // The tokens of the remember me cookie name the user by the username.
        $this->db->setQuery(
            'DELETE FROM #__user_keys WHERE user_id NOT IN (SELECT username FROM #__users)'
        )->execute();
    }

    /**
     * Import a batch of rows of an option.
     *
     * @return  int  The number of rows imported.
     */
    public function importData(string $option, array &$data): int
    {
        if (empty($data)) {
            return 0;
        }

        $state           = ImporterState::getInstance();
        $this->timedelta = (int) $state->get('timedelta');

        // The old links of the forum whose topics are in Kunena now go to Kunena (the redirect plugin).
        if ($option === 'topics' && $state->getParam('redirectforum') !== $state->getParam('extforum')) {
            $state->setParam('redirectforum', (string) $state->getParam('extforum'));
        }

        switch ($option) {
            case 'config':
                return $this->importConfig($data);
            case 'usergroups':
                return $this->importUserGroups($data);
            case 'users':
                return $this->importExtUsers($data);
            case 'mapusers':
                return 0;
            case 'createusers':
                return $this->createUsers($data);
            case 'messages':
                return $this->importMessages($data);
            case 'attachments':
                return $this->importAttachments($data);
            case 'avatargalleries':
                return $this->importAvatarGalleries($data);
            case 'avatars':
                return $this->importAvatars($data);
            case 'categories':
                return $this->importCategories($data);
            case 'usercategories_role':
            case 'usercategories_allreadtime':
            case 'usercategories_subscribed':
                return $this->importUserCategories($option, $data);
            case 'usertopics_allreadtime':
            case 'usertopics_subscribed':
            case 'favorites':
                return $this->importUserTopics($option, $data);
            case 'polls':
                $count = $this->importDefault($option, $data);

                // The topics of Kunena 8 know their poll.
                $this->db->setQuery(
                    'UPDATE #__kunena_topics AS t INNER JOIN #__kunena_polls AS p ON t.id = p.threadid SET t.poll_id = p.id'
                )->execute();

                return $count;
            default:
                if (!isset(self::TABLES[$option])) {
                    return 0;
                }

                return $this->importDefault($option, $data);
        }
    }

    /**
     * The configuration of the forum into the configuration of Kunena 8, whose options are named in camelCase
     * (board_title becomes boardTitle). An option which Kunena 8 does not have is left out.
     */
    private function importConfig(array &$data): int
    {
        $newConfig = end($data);
        $newConfig = \is_object($newConfig) ? get_object_vars($newConfig) : (array) $newConfig;

        $this->timedelta = (int) ($newConfig['timedelta'] ?? 0);
        unset($newConfig['timedelta'], $newConfig['id']);
        ImporterState::getInstance()->set('timedelta', $this->timedelta);

        $config = KunenaConfig::getInstance();
        $known  = [];

        foreach (array_keys($config->toArray()) as $key) {
            $known[strtolower(str_replace('_', '', $key))] = $key;
        }

        $count = 0;

        foreach ($newConfig as $name => $value) {
            $key = $known[strtolower(str_replace('_', '', (string) $name))] ?? null;

            // A setting which the forum does not have (null) keeps the value of Kunena.
            if ($key !== null && $value !== null) {
                $config->$key = $value;
                $count++;
            }
        }

        $config->save();

        return $count ? 1 : 0;
    }

    private function importExtUsers(array &$data): int
    {
        $count = 0;

        foreach ($data as $row) {
            $extuser = new ExtUser($this->db);
            $extuser->bind($row);

            try {
                $extuser->store();
                $count++;
            } catch (\RuntimeException $e) {
                $this->logFailure('users', $e);
            }
        }

        return $count;
    }

    public function createUsers(array &$data): int
    {
        $count = 0;

        foreach ($data as $extuser) {
            $result = $this->createUser($extuser);

            if (\is_int($result) && $result > 0) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The ids of the users in a batch into Joomla ids: the Joomla user of a mapped user, -extid for a user who is not mapped
     * yet (changed when the user is mapped).
     */
    private function updateUserFields(string $option, array &$data): void
    {
        if (empty(self::USER_FIELDS[$option])) {
            return;
        }

        $extids = [];

        foreach ($data as $item) {
            foreach (self::USER_FIELDS[$option] as $field) {
                if (!empty($item->$field)) {
                    $extids[] = (int) $item->$field;
                }
            }
        }

        $this->loadUsers($extids);

        foreach ($data as $item) {
            foreach (self::USER_FIELDS[$option] as $field) {
                if (isset($item->$field)) {
                    $item->$field = $this->getUser((int) $item->$field)->userid;
                }
            }
        }
    }

    private function importUserCategories(string $option, array &$data): int
    {
        $this->updateUserFields('usercategories', $data);
        $column = substr($option, \strlen('usercategories_'));
        $count  = 0;

        $this->db->transactionStart();

        foreach ($data as $item) {
            $value = (int) $item->$column;
            $query = 'INSERT INTO #__kunena_user_categories (user_id, category_id, ' . $this->db->quoteName($column) . ')'
                . ' VALUES (' . (int) $item->user_id . ', ' . (int) $item->category_id . ', ' . $value . ')'
                . ' ON DUPLICATE KEY UPDATE ' . $this->db->quoteName($column) . ' = ' . $value;

            try {
                $this->db->setQuery($query)->execute();
                $count++;
            } catch (\RuntimeException $e) {
                $this->logFailure($option, $e);
            }
        }

        $this->db->transactionCommit();

        return $count;
    }

    /**
     * Read times, subscriptions and favorites of topics. The category of the topic comes from the topics imported before.
     */
    private function importUserTopics(string $option, array &$data): int
    {
        $this->updateUserFields($option === 'favorites' ? 'favorites' : 'usertopics', $data);
        $count = 0;

        $this->db->transactionStart();

        foreach ($data as $item) {
            switch ($option) {
                case 'usertopics_allreadtime':
                    $query = 'INSERT INTO #__kunena_user_read (user_id, topic_id, category_id, message_id, time)'
                        . ' VALUES (' . (int) $item->user_id . ', ' . (int) $item->topic_id . ', ' . (int) $item->category_id
                        . ', ' . (int) $item->message_id . ', ' . (int) $item->time . ')'
                        . ' ON DUPLICATE KEY UPDATE time = ' . (int) $item->time;
                    break;
                case 'usertopics_subscribed':
                    $query = 'INSERT INTO #__kunena_user_topics (user_id, topic_id, category_id, subscribed)'
                        . ' SELECT ' . (int) $item->user_id . ', t.id, t.category_id, ' . (int) $item->subscribed
                        . ' FROM #__kunena_topics AS t WHERE t.id = ' . (int) $item->topic_id
                        . ' ON DUPLICATE KEY UPDATE subscribed = ' . (int) $item->subscribed;
                    break;
                default:
                    // A favorite of Kunena 1 to 4 (thread, userid) is a column of the topic of the user in Kunena 8.
                    $query = 'INSERT INTO #__kunena_user_topics (user_id, topic_id, category_id, favorite)'
                        . ' SELECT ' . (int) $item->userid . ', t.id, t.category_id, 1'
                        . ' FROM #__kunena_topics AS t WHERE t.id = ' . (int) $item->thread
                        . ' ON DUPLICATE KEY UPDATE favorite = 1';
            }

            try {
                $this->db->setQuery($query)->execute();
                $count++;
            } catch (\RuntimeException $e) {
                $this->logFailure($option, $e);
            }
        }

        $this->db->transactionCommit();

        return $count;
    }

    private function importDefault(string $option, array &$data): int
    {
        $this->updateUserFields($option, $data);
        $table = self::TABLES[$option];
        $count = 0;

        $this->db->transactionStart();

        foreach ($data as $item) {
            $this->copyFile($option, $item);

            try {
                $this->writer->insert($table, $item);
                $count++;
            } catch (\RuntimeException $e) {
                $this->logFailure($option, $e);
            }
        }

        $this->db->transactionCommit();

        return $count;
    }

    /**
     * Copy the image of a rank or the avatar of a profile ($item->copypath) into the media of Kunena.
     */
    private function copyFile(string $option, object $item): void
    {
        if (empty($item->copypath) || !is_file($item->copypath)) {
            return;
        }

        $destpath = match ($option) {
            'ranks'                 => JPATH_ROOT . '/media/kunena/ranks/' . basename((string) ($item->rank_image ?? $item->rankImage ?? '')),
            'userprofile', 'avatars' => JPATH_ROOT . '/media/kunena/avatars/' . $item->avatar,
            'smilies'               => JPATH_ROOT . '/media/kunena/emoticons/' . basename(str_replace('\\', '/', (string) ($item->location ?? ''))),
            default                 => null,
        };

        // An emoticon of the forum with the name of one of Kunena (1.png...) keeps the image of Kunena: only new ones are copied.
        if ($option === 'smilies' && $destpath && is_file($destpath)) {
            return;
        }

        if ($destpath && !str_ends_with($destpath, '/') && !str_contains(substr($destpath, \strlen(JPATH_ROOT)), '..')) {
            Folder::create(\dirname($destpath));
            File::copy($item->copypath, $destpath);
        }
    }

    /**
     * The avatars of a profile component (Community Builder, JomSocial) into the profiles of Kunena.
     */
    private function importAvatars(array &$data): int
    {
        $this->updateUserFields('avatars', $data);
        $count = 0;

        foreach ($data as $item) {
            $this->copyFile('avatars', $item);

            $query = 'INSERT INTO #__kunena_users (userid, avatar) VALUES (' . (int) $item->userid . ', ' . $this->db->quote((string) $item->avatar) . ')'
                . ' ON DUPLICATE KEY UPDATE avatar = VALUES(avatar)';

            try {
                $this->db->setQuery($query)->execute();
                $count++;
            } catch (\RuntimeException $e) {
                $this->logFailure('avatars', $e);
            }
        }

        return $count;
    }

    /**
     * The categories, and their aliases: Kunena 8 finds a category of a SEF address through #__kunena_aliases.
     */
    private function importCategories(array &$data): int
    {
        $count = 0;

        $this->db->transactionStart();

        foreach ($data as $item) {
            $alias = OutputFilter::stringURLSafe((string) (($item->alias ?? '') ?: ($item->name ?? '')));
            $alias = $alias ?: 'category-' . (int) $item->id;

            if ($this->aliasExists($alias)) {
                $alias .= '-' . (int) $item->id;
            }

            $item->alias = $alias;

            if (empty($item->params)) {
                $item->params = '{}';
            }

            // The topic icons of a category come from a set: the template of Kunena has none for an empty one.
            if (empty($item->iconset)) {
                $item->iconset = 'default';
            }

            try {
                $this->writer->insert('#__kunena_categories', $item);
                $this->db->setQuery(
                    'INSERT INTO #__kunena_aliases (alias, type, item, state) VALUES ('
                    . $this->db->quote($alias) . ", 'catid', " . $this->db->quote((string) (int) $item->id) . ', 1)'
                )->execute();
                $count++;
            } catch (\RuntimeException $e) {
                $this->logFailure('categories', $e);
            }
        }

        $this->db->transactionCommit();

        return $count;
    }

    private function aliasExists(string $alias): bool
    {
        $query = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__kunena_aliases'))
            ->where($this->db->quoteName('alias') . ' = :alias')
            ->bind(':alias', $alias);

        return (bool) $this->db->setQuery($query)->loadResult();
    }

    private function importAttachments(array &$data): int
    {
        $this->updateUserFields('attachments', $data);
        $count = 0;

        $this->db->transactionStart();

        foreach ($data as $item) {
            if ($count % 20 === 0) {
                @set_time_limit(30);
            }

            $item->folder = 'media/kunena/attachments/' . trim((string) $item->folder, '/');
            $filename     = basename((string) $item->filename);

            if (empty($item->copypath) || !is_file($item->copypath)) {
                $state = ImporterState::getInstance();
                $state->set('missingfiles.attachments', (int) $state->get('missingfiles.attachments') + 1);
            }

            if (!empty($item->copypath) && is_file($item->copypath) && $filename !== '') {
                $path = JPATH_ROOT . "/{$item->folder}";

                if (!is_dir($path) && Folder::create($path)) {
                    File::write("{$path}/index.html", '<html><body></body></html>');
                }

                $item->hash = md5_file($item->copypath);
                File::copy($item->copypath, "{$path}/{$filename}");

                if (!empty($item->copypaththumb) && is_file($item->copypaththumb)) {
                    if (!is_dir("{$path}/thumb") && Folder::create("{$path}/thumb")) {
                        File::write("{$path}/thumb/index.html", '<html><body></body></html>');
                    }

                    File::copy($item->copypaththumb, "{$path}/thumb/{$filename}");
                }
            }

            if (empty($item->filename_real)) {
                $item->filename_real = $item->filename;
            }

            try {
                $this->writer->insert('#__kunena_attachments', $item);
                $count++;
            } catch (\RuntimeException $e) {
                $this->logFailure('attachments', $e);
            }
        }

        $this->db->transactionCommit();

        return $count;
    }

    /**
     * Copy the avatar galleries (folder => path) into media/kunena/avatars/gallery.
     */
    private function importAvatarGalleries(array &$data): int
    {
        $count = 0;

        foreach ($data as $item => $path) {
            $target = JPATH_ROOT . '/media/kunena/avatars/gallery/' . basename((string) $item);

            if (is_dir($path)) {
                if (Folder::copy($path, $target, '', true)) {
                    $count++;
                }

                File::write("{$target}/index.html", '<html><body></body></html>');
            } elseif (is_file($path)) {
                Folder::create(\dirname($target));

                if (File::copy($path, $target)) {
                    $count++;
                }
            }
        }

        return $count;
    }

    private function importMessages(array &$messages): int
    {
        $extids = [];

        foreach ($messages as $message) {
            foreach (['userid', 'modified_by'] as $field) {
                if (!empty($message->$field)) {
                    $extids[] = (int) $message->$field;
                }
            }
        }

        $this->loadUsers($extids);
        $joomlaUsers = [];
        $count       = 0;

        foreach ($messages as $message) {
            $message->time = (int) $message->time + $this->timedelta;

            if (!empty($message->modified_time)) {
                $message->modified_time = (int) $message->modified_time + $this->timedelta;
            }

            if ($message->userid) {
                $user = $this->getUser((int) $message->userid);

                // The user has been in the forum when the message was written: the last visit is at least then.
                $lastvisit = $user->lastvisitDate ? strtotime((string) $user->lastvisitDate) : 0;

                if ($user->extid && $lastvisit < $message->time - 86400) {
                    $date = gmdate('Y-m-d H:i:s', $message->time);
                    $this->db->setQuery(
                        'UPDATE #__kunenaimporter_users SET lastvisitDate = ' . $this->db->quote($date) . ' WHERE extid = ' . (int) $user->extid
                    )->execute();
                    $this->useridmap[(int) $message->userid]->lastvisitDate = $date;
                }

                $message->userid = $user->userid;
            }

            if (!empty($message->modified_by)) {
                $message->modified_by = $this->getUser((int) $message->modified_by)->userid;
            }

            if ($message->userid > 0 && (empty($message->email) || empty($message->name))) {
                $joomlaUsers[] = (int) $message->userid;
            }
        }

        $names = $this->joomlaUsers($joomlaUsers);

        $this->db->transactionStart();

        foreach ($messages as $message) {
            if (isset($names[$message->userid])) {
                $message->email = $message->email ?: $names[$message->userid]->email;
                $message->name  = $message->name ?: $names[$message->userid]->username;
            }

            $text = (string) ($message->message ?? '');
            unset($message->message);

            try {
                $this->writer->insert('#__kunena_messages', $message);
                $messageText = (object) ['mesid' => (int) $message->id, 'message' => $text];
                $this->db->insertObject('#__kunena_messages_text', $messageText);
                $count++;
            } catch (\RuntimeException $e) {
                $this->logFailure('messages', $e);
            }
        }

        $this->db->transactionCommit();

        return $count;
    }

    /**
     * @param   int[]  $ids
     *
     * @return  object[]  (id, username, email) by id.
     */
    private function joomlaUsers(array $ids): array
    {
        $ids = array_values(array_unique($ids));

        if (!$ids) {
            return [];
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'username', 'email']))
            ->from($this->db->quoteName('#__users'))
            ->whereIn($this->db->quoteName('id'), $ids);

        return $this->db->setQuery($query)->loadObjectList('id');
    }

    /**
     * The user groups of the forum into the user groups of Joomla, with their ids.
     */
    public function importUserGroups(array &$groups): int
    {
        $count = 0;

        // The groups of the forum get new ids: Joomla's own groups have the ids 1 to 9, and the first own group of phpBB is 8
        // (Super Users in Joomla). A group whose title Joomla has already is not added again.
        foreach ($groups as $group) {
            $count++;
            $title = trim((string) $group->title);

            if ($title === '') {
                continue;
            }

            $query = $this->db->createQuery()
                ->select('COUNT(*)')
                ->from($this->db->quoteName('#__usergroups'))
                ->where($this->db->quoteName('title') . ' = :title')
                ->bind(':title', $title);

            if ($this->db->setQuery($query)->loadResult()) {
                continue;
            }

            $row = (object) ['parent_id' => 2, 'lft' => 0, 'rgt' => 0, 'title' => $title];
            $this->db->insertObject('#__usergroups', $row);
        }

        // The nested set of the groups is made again with the new groups.
        (new Usergroup($this->db))->rebuild();

        return $count;
    }

    /**
     * @param   int[]  $extids
     */
    private function loadUsers(array $extids): void
    {
        $this->useridmap = ExtUser::loadIdMap($this->db, $extids);
    }

    /**
     * The Joomla user of an external user.
     *
     * Without imported users (a forum which was a Joomla component) the id of the forum is the Joomla id.
     */
    private function getUser(int $extid): object
    {
        if (isset($this->useridmap[$extid])) {
            $user         = $this->useridmap[$extid];
            $user->userid = $user->id ? (int) $user->id : -$extid;

            return $user;
        }

        $user                = new \stdClass();
        $user->id            = empty($this->useridmap) ? $extid : 0;
        $user->userid        = empty($this->useridmap) ? $extid : -$extid;
        $user->extid         = empty($this->useridmap) ? 0 : $extid;
        $user->lastvisitDate = Factory::getDate()->toSql();

        return $user;
    }

    /**
     * Create the Joomla user of an external user. The password of the forum stays with the external user: the authentication
     * plugin of the importer checks it at the first login.
     *
     * @return  int|string  The id of the new user, 0 when the user is mapped already, or the error.
     */
    public function createUser(ExtUser $extuser): int|string
    {
        if ($extuser->id) {
            return 0;
        }

        $data = $extuser->getProperties();
        unset($data['password'], $data['id']);
        $data['username'] = $this->getUsername((string) ($data['username'] ?: $data['extusername']));
        $data['name']     = $data['name'] ?: $data['username'];

        if (empty($data['registerDate']) || str_starts_with((string) $data['registerDate'], '0000')) {
            unset($data['registerDate']);
        }

        if (empty($data['lastvisitDate']) || str_starts_with((string) $data['lastvisitDate'], '0000')) {
            $data['lastvisitDate'] = null;
        }

        $data['params']       = $data['params'] ?: '{}';
        $data['registerDate'] ??= Factory::getDate()->toSql();

        // A random password: the user logs in with the password of the forum (the authentication plugin), or asks a new one.
        $data['password'] = UserHelper::hashPassword(UserHelper::genRandomPassword(32));

        // The table, not User::save(): the user plugin of Joomla would email every imported user when an administrator saves
        // a new user, and the import creates thousands.
        $user = new UserTable($this->db);

        try {
            if (!$user->bind($data) || !$user->check()) {
                return $user->getError();
            }

            $user->groups = [self::USERTYPES[$extuser->usertype] ?? self::USERTYPES['Registered']];

            if (!$user->store()) {
                return $user->getError();
            }
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        // Migrated: the importer made this Joomla user, which may sign in with the password of the forum.
        $extuser->save(['id' => (int) $user->id, 'migrated' => 1]);
        $this->updateUserData(-(int) $extuser->extid, (int) $user->id);

        return (int) $user->id;
    }

    /**
     * Move everything of a user to another user id: from the placeholder -extid to the Joomla user, or back.
     *
     * @param   bool  $replace  Delete the profile of the new user first (the profile of the forum replaces it).
     */
    public function updateUserData(int $oldid, int $newid, bool $replace = false): bool
    {
        if (!$oldid) {
            return false;
        }

        if ($replace) {
            $this->db->setQuery('DELETE FROM #__kunena_users WHERE userid = ' . $newid)->execute();
        }

        $columns = [
            ['#__kunena_announcement', 'created_by'],
            ['#__kunena_attachments', 'userid'],
            ['#__kunena_topics', 'first_post_userid'],
            ['#__kunena_topics', 'last_post_userid'],
            ['#__kunena_messages', 'userid'],
            ['#__kunena_messages', 'modified_by'],
            ['#__kunena_polls_users', 'userid'],
            ['#__kunena_sessions', 'userid'],
            ['#__kunena_thankyou', 'userid'],
            ['#__kunena_thankyou', 'targetuserid'],
            ['#__kunena_user_categories', 'user_id'],
            ['#__kunena_user_read', 'user_id'],
            ['#__kunena_user_topics', 'user_id'],
            ['#__kunena_users_banned', 'userid'],
            ['#__kunena_users_banned', 'created_by'],
            ['#__kunena_users_banned', 'modified_by'],
            ['#__kunena_users', 'userid'],
        ];

        foreach ($columns as [$table, $column]) {
            $query = $this->db->createQuery()
                ->update($this->db->quoteName($table))
                ->set($this->db->quoteName($column) . ' = :newid')
                ->where($this->db->quoteName($column) . ' = :oldid')
                ->bind(':newid', $newid, ParameterType::INTEGER)
                ->bind(':oldid', $oldid, ParameterType::INTEGER);

            try {
                $this->db->setQuery($query)->execute();
            } catch (\RuntimeException $e) {
                // A row of the user exists already (a profile, a read time): the id cannot be taken.
                Factory::getApplication()->enqueueMessage(Text::sprintf('COM_KUNENAIMPORTER_WARNING_USERID_IN_USE', $newid, $e->getMessage()), 'warning');

                return false;
            }
        }

        return true;
    }

    private function logFailure(string $option, \Throwable $e): void
    {
        // For the report of the import: how many rows failed, and the first errors.
        $state    = ImporterState::getInstance();
        $messages = (array) $state->get('failedmsg.' . $option, []);
        $state->set('failed.' . $option, (int) $state->get('failed.' . $option) + 1);

        if (\count($messages) < 5) {
            $messages[] = $e->getMessage();
            $state->set('failedmsg.' . $option, $messages);
        }

        Log::add("Kunena Importer: {$option} failed: " . $e->getMessage(), Log::WARNING, 'kunena-import');
        Factory::getApplication()->enqueueMessage(Text::sprintf('COM_KUNENAIMPORTER_ERROR_LOGGED', $e->getMessage()), 'warning');
    }
}
