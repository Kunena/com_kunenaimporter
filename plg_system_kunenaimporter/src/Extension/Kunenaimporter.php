<?php

/**
 * Kunena Importer redirect plugin
 *
 * @package     Kunena.plg_system_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Plugin\System\Kunenaimporter\Extension;

\defined('_JEXEC') or die;

use Joomla\Application\ApplicationEvents;
use Joomla\Application\Event\ApplicationEvent;
use Joomla\CMS\Application\ConsoleApplication;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\ParameterType;
use Joomla\Event\SubscriberInterface;
use Kunena\Component\Importer\Administrator\Console\ImportCommand;
use Kunena\Component\Importer\Administrator\Exporter\ExporterFactory;

/**
 * The links of the imported forum go to the same page in Kunena: Kunena keeps the ids of the categories, topics and
 * posts of the forum, its users are found in the user map of the importer, and the slugs of the forums which link by
 * slug (WordPress) in the slugs which the import saved. A link which leads nowhere is left alone (a 404 of Joomla).
 *
 * It also adds the command kunenaimporter:import to the console of Joomla.
 *
 * @since  8.0.0
 */
final class Kunenaimporter extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;

    /** Whether the path of this request is one of the site (looked up once). */
    private ?bool $sitePath = null;

    public static function getSubscribedEvents(): array
    {
        // Before the routing of Joomla: the router answers an address it does not know with a 404.
        return [
            'onAfterInitialise'                => 'onAfterInitialise',
            ApplicationEvents::BEFORE_EXECUTE => 'registerCommands',
        ];
    }

    public function registerCommands(ApplicationEvent $event): void
    {
        $app = $event->getApplication();

        if ($app instanceof ConsoleApplication && class_exists(ImportCommand::class)) {
            $app->addCommand(new ImportCommand());
        }
    }

    public function onAfterInitialise(): void
    {
        $app = $this->getApplication();

        if (!$app->isClient('site') || !\in_array($app->getInput()->getMethod(), ['GET', 'HEAD'], true)) {
            return;
        }

        $forum = (string) ComponentHelper::getParams('com_kunenaimporter')->get('redirectforum', '');

        if ($forum === '' || !class_exists(ExporterFactory::class)) {
            return;
        }

        $uri     = Uri::getInstance();
        $query   = (string) $uri->getQuery();
        $request = rawurldecode((string) $uri->getPath()) . ($query !== '' ? '?' . $query : '');

        // A link of Joomla itself (index.php?option=...) is not one of a standalone forum.
        if (ExporterFactory::isExternal($forum) && preg_match('/(^|&)option=/', $query)) {
            return;
        }

        foreach (ExporterFactory::redirects($forum) as $pattern) {
            if (!preg_match($pattern, $request, $match)) {
                continue;
            }

            // A link by slug only (WordPress) can be one of this site: Kunena takes its aliases from the same slugs.
            $byId = array_filter(['topic', 'message', 'category', 'user'], static fn ($name) => ($match[$name] ?? '') !== '');

            if (!$byId && $this->isSitePath((string) $uri->getPath())) {
                continue;
            }

            $url = $this->target($match);

            // A pattern whose topic, slug or user is not in Kunena leaves the link to the next one.
            if ($url !== null) {
                $app->redirect($url, 301);
            }
        }
    }

    /**
     * The address in Kunena of what a link of the forum shows, or null when it is not in Kunena. It is the address
     * without SEF: the router of Joomla is not ready before the routing, and Kunena shows its page under its own address.
     *
     * @param   array<string, string>  $match  The named groups of the pattern which matched.
     */
    private function target(array $match): ?string
    {
        $get = static fn (string $name): string => (string) ($match[$name] ?? '');

        $base = Uri::root(true) . '/index.php?option=com_kunena';

        if (ctype_digit($get('message'))) {
            $message = $this->row('#__kunena_messages', ['thread', 'catid'], (int) $get('message'));

            if ($message) {
                $id = (int) $get('message');

                return "{$base}&view=topic&catid={$message->catid}&id={$message->thread}&mesid={$id}#{$id}";
            }
        }

        $topic = ctype_digit($get('topic')) ? (int) $get('topic') : $this->slug('topic', $get('topicslug'));

        if ($topic) {
            $row = $this->row('#__kunena_topics', ['id', 'category_id'], $topic);

            return $row ? "{$base}&view=topic&catid={$row->category_id}&id={$row->id}" : null;
        }

        $category = ctype_digit($get('category')) ? (int) $get('category') : $this->slug('category', $get('categoryslug'));

        if ($category) {
            return $this->row('#__kunena_categories', ['id'], $category) ? "{$base}&view=category&catid={$category}" : null;
        }

        $user = ctype_digit($get('user')) ? $this->userId((int) $get('user')) : $this->userByName($get('username'));

        if ($user) {
            return "{$base}&view=user&userid={$user}";
        }

        return null;
    }

    /**
     * A row of Kunena by its id (only the columns which the address needs), or null.
     *
     * @param   string[]  $columns
     */
    private function row(string $table, array $columns, int $id): ?object
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName($columns))
            ->from($db->quoteName($table))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        return $db->setQuery($query)->loadObject() ?: null;
    }

    /**
     * Whether a path is one of this site: under the route of a menu item (after the language code of the site, if any).
     */
    private function isSitePath(string $path): bool
    {
        return $this->sitePath ??= $this->findSitePath($path);
    }

    private function findSitePath(string $path): bool
    {
        $path = trim(substr($path, \strlen(Uri::root(true))), '/');
        $path = preg_replace('#^index\.php(/|$)#', '', $path);

        if ($path === '') {
            return true;
        }

        $db    = $this->getDatabase();
        $parts = explode('/', $path);
        $sefs  = $db->setQuery($db->createQuery()->select($db->quoteName('sef'))->from($db->quoteName('#__languages'))
            ->where($db->quoteName('published') . ' = 1'))->loadColumn();

        if (\count($parts) > 1 && \in_array($parts[0], $sefs, true)) {
            array_shift($parts);
        }

        $first = $parts[0];
        $query = $db->createQuery()
            ->select('1')
            ->from($db->quoteName('#__menu'))
            ->where($db->quoteName('client_id') . ' = 0')
            ->where($db->quoteName('published') . ' = 1')
            ->where('(' . $db->quoteName('path') . ' = :first OR ' . $db->quoteName('path') . ' LIKE :under)')
            ->bind(':first', $first)
            ->bind(':under', $under);
        $under = $first . '/%';

        return (bool) $db->setQuery($query, 0, 1)->loadResult();
    }

    /**
     * The id in Kunena of a slug of the forum (a topic or category), from the slugs saved by the import.
     */
    private function slug(string $type, string $slug): int
    {
        $slug = trim($slug, '/');

        if ($slug === '') {
            return 0;
        }

        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__kunenaimporter_redirects'))
            ->where($db->quoteName('type') . ' = :type')
            ->where($db->quoteName('slug') . ' = :slug')
            ->bind(':type', $type)
            ->bind(':slug', $slug);

        $id = (int) $db->setQuery($query, 0, 1)->loadResult();

        // A forum in a forum (WordPress: /forums/forum/parent/child/) is saved by its own slug.
        return $id || !str_contains($slug, '/') ? $id : $this->slug($type, basename($slug));
    }

    /**
     * The Joomla user of a user of the forum, from the user map of the importer; a forum of this Joomla site (no map)
     * has the ids of Joomla already.
     */
    private function userId(int $extid): int
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__kunenaimporter_users'))
            ->where($db->quoteName('extid') . ' = :extid')
            ->where($db->quoteName('id') . ' > 0')
            ->bind(':extid', $extid, ParameterType::INTEGER);
        $id = (int) $db->setQuery($query)->loadResult();

        return $id ?: ($this->hasUserMap() ? 0 : $extid);
    }

    private function userByName(string $name): int
    {
        $name = trim($name, '/');

        if ($name === '') {
            return 0;
        }

        $db = $this->getDatabase();

        // The profile slug of a WordPress forum is the nicename of the user, which the import saved.
        $id = $this->slug('user', $name);

        if ($id) {
            return $this->userId($id);
        }

        $query = $db->createQuery()
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__kunenaimporter_users'))
            ->where($db->quoteName('extusername') . ' = :name')
            ->where($db->quoteName('id') . ' > 0')
            ->bind(':name', $name);

        return (int) $db->setQuery($query, 0, 1)->loadResult();
    }

    private function hasUserMap(): bool
    {
        $db = $this->getDatabase();

        return (bool) $db->setQuery($db->createQuery()->select('1')->from($db->quoteName('#__kunenaimporter_users')), 0, 1)->loadResult();
    }
}
