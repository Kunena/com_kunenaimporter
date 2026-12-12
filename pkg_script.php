<?php

/**
 * Kunena Importer package
 *
 * @package     Kunena.pkg_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Version;
use Joomla\Database\DatabaseInterface;

/**
 * Checks the requirements before the importer is installed: Joomla 6, PHP 8.4 and Kunena 8.
 *
 * @since  8.0.0
 */
class Pkg_KunenaimporterInstallerScript
{
    private const string PHP_MINIMUM = '8.4.0';

    private const string JOOMLA_MINIMUM = '6.0.0';

    private const string KUNENA_MINIMUM = '8.0.0';

    /**
     * @param   string            $type    install, update or discover_install
     * @param   InstallerAdapter  $parent  The adapter of the package
     *
     * @return  boolean
     *
     * @since   8.0.0
     */
    public function preflight(string $type, InstallerAdapter $parent): bool
    {
        if ($type === 'uninstall') {
            return true;
        }

        $app = Factory::getApplication();
        $app->getLanguage()->load('pkg_kunenaimporter.sys', JPATH_ADMINISTRATOR)
            || $app->getLanguage()->load('pkg_kunenaimporter.sys', $parent->getParent()->getPath('source'));

        if (version_compare(PHP_VERSION, self::PHP_MINIMUM, '<')) {
            $app->enqueueMessage(Text::sprintf('PKG_KUNENAIMPORTER_REQUIRES_PHP', self::PHP_MINIMUM, PHP_VERSION), 'error');

            return false;
        }

        if (version_compare((new Version())->getShortVersion(), self::JOOMLA_MINIMUM, '<')) {
            $app->enqueueMessage(Text::sprintf('PKG_KUNENAIMPORTER_REQUIRES_JOOMLA', self::JOOMLA_MINIMUM, JVERSION), 'error');

            return false;
        }

        $kunena = $this->kunenaVersion();

        if ($kunena === null || version_compare($kunena, self::KUNENA_MINIMUM, '<')) {
            $app->enqueueMessage(Text::sprintf('PKG_KUNENAIMPORTER_REQUIRES_KUNENA', self::KUNENA_MINIMUM, $kunena ?? '-'), 'error');

            return false;
        }

        return true;
    }

    /**
     * A new install enables the authentication plugin: without it the users of the forum cannot sign in with their password.
     * An update leaves it as the administrator set it.
     *
     * @param   string            $type    install, update or discover_install
     * @param   InstallerAdapter  $parent  The adapter of the package
     *
     * @return  void
     *
     * @since   8.0.0
     */
    public function postflight(string $type, InstallerAdapter $parent): void
    {
        if ($type !== 'install' && $type !== 'discover_install') {
            return;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('enabled') . ' = 1')
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('authentication'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('kunenaimporter'));
        $db->setQuery($query)->execute();
    }

    /**
     * The version of the installed Kunena, from its manifest cache: the classes of Kunena are not loaded by the installer.
     *
     * @return  string|null  Null when Kunena is not installed.
     *
     * @since   8.0.0
     */
    private function kunenaVersion(): ?string
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select($db->quoteName('manifest_cache'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_kunena'));
        $cache = $db->setQuery($query)->loadResult();

        if (!$cache) {
            return null;
        }

        $version = json_decode($cache)->version ?? null;

        // A Git checkout of Kunena keeps the placeholder of its build (@kunenaversion@): Kunena takes it as a development
        // version of the branch, so does the importer.
        if (\is_string($version) && str_starts_with($version, '@')) {
            return self::KUNENA_MINIMUM;
        }

        // A development build is 8.0.0-DEV: compare its numbers only.
        return $version ? preg_replace('/-.*$/', '', $version) : null;
    }
}
