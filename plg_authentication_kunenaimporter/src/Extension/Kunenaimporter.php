<?php

/**
 * Kunena Importer authentication plugin
 *
 * @package     Kunena.plg_authentication_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Plugin\Authentication\Kunenaimporter\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Authentication\Authentication;
use Joomla\CMS\Event\User\AuthenticationEvent;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\User\UserFactoryAwareTrait;
use Joomla\CMS\User\UserHelper;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\ParameterType;
use Joomla\Event\SubscriberInterface;
use Kunena\Plugin\Authentication\Kunenaimporter\PasswordVerifier;

/**
 * A user imported from a forum signs in with the password of the forum, once: then Joomla keeps the password in its own
 * hash and the hash of the forum is deleted.
 *
 * The plugin only answers for a Joomla user which still has a hash of the forum; for every other user it leaves the
 * answer of the other plugins alone.
 *
 * @since  8.0.0
 */
final class Kunenaimporter extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;
    use UserFactoryAwareTrait;

    public static function getSubscribedEvents(): array
    {
        return ['onUserAuthenticate' => 'onUserAuthenticate'];
    }

    public function onUserAuthenticate(AuthenticationEvent $event): void
    {
        $credentials = $event->getCredentials();
        $response    = $event->getAuthenticationResponse();
        $username    = (string) ($credentials['username'] ?? '');
        $password    = (string) ($credentials['password'] ?? '');

        if ($username === '' || $password === '') {
            return;
        }

        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName(['u.id', 'i.extid', 'i.extusername', 'i.password']))
            ->from($db->quoteName('#__users', 'u'))
            ->join('INNER', $db->quoteName('#__kunenaimporter_users', 'i'), $db->quoteName('i.id') . ' = ' . $db->quoteName('u.id'))
            ->where($db->quoteName('u.username') . ' = :username')
            ->where($db->quoteName('i.password') . ' != ' . $db->quote(''))
            // Only a user which the importer created: a Joomla user mapped to a user of the forum keeps its own password.
            ->where($db->quoteName('i.migrated') . ' = 1')
            ->bind(':username', $username);

        try {
            $imported = $db->setQuery($query, 0, 1)->loadObject();
        } catch (\RuntimeException) {
            // The table of the importer is gone: nothing to check.
            return;
        }

        if (!$imported || !PasswordVerifier::verify($password, (string) $imported->password, (string) $imported->extusername)) {
            return;
        }

        $userId = (int) $imported->id;
        $extId  = (int) $imported->extid;
        $user   = $this->getUserFactory()->loadUserById($userId);

        // The password of a forum never opens an account which can manage the site: such a user sets a Joomla password.
        if ($user->authorise('core.admin') || $user->authorise('core.login.admin')) {
            return;
        }

        $hash = UserHelper::hashPassword($password);

        // From now on Joomla checks the password itself: the hash of the forum is not needed any more.
        $update = $db->createQuery()
            ->update($db->quoteName('#__users'))
            ->set($db->quoteName('password') . ' = :hash')
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':hash', $hash)
            ->bind(':id', $userId, ParameterType::INTEGER);
        $db->setQuery($update)->execute();

        $clear = $db->createQuery()
            ->update($db->quoteName('#__kunenaimporter_users'))
            ->set($db->quoteName('password') . ' = ' . $db->quote(''))
            ->where($db->quoteName('extid') . ' = :extid')
            ->bind(':extid', $extId, ParameterType::INTEGER);
        $db->setQuery($clear)->execute();

        $response->type     = 'Kunenaimporter';
        $response->email    = $user->email;
        $response->fullname = $user->name;
        $app                = $this->getApplication();

        if ($app->isClient('administrator')) {
            $response->language = $user->getParam('admin_language');
        } else {
            $response->language = $user->getParam('language');

            if ($app->get('offline') && !$user->authorise('core.login.offline')) {
                $response->status        = Authentication::STATUS_FAILURE;
                $response->error_message = $app->getLanguage()->_('JLIB_LOGIN_DENIED');

                return;
            }
        }

        $response->status        = Authentication::STATUS_SUCCESS;
        $response->error_message = '';
        $event->stopPropagation();
    }
}
