<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Component\Importer\Administrator\Exporter;

\defined('_JEXEC') or die;

/**
 * The exporters which can be chosen.
 *
 * @since  8.0.0
 */
final class ExporterFactory
{
    /**
     * The exporters by their name, in the groups of the start page.
     *
     * @var array<string, array<string, class-string<Exporter>>>
     */
    public const array GROUPS = [
        'external' => [
            'phpbb3'   => Phpbb3Exporter::class,
            'phpbb2'   => Phpbb2Exporter::class,
            'smf2'     => Smf2Exporter::class,
            'mybb'     => MybbExporter::class,
            'bbpress'  => BbpressExporter::class,
            'wpforo'   => WpforoExporter::class,
            'simplepress' => SimplepressExporter::class,
            'flarum'   => FlarumExporter::class,
            'vbulletin' => VbulletinExporter::class,
            'fluxbb'   => FluxbbExporter::class,
            'pnphpbb2' => Pnphpbb2Exporter::class,
        ],
        'joomla' => [
            'agora'       => AgoraExporter::class,
            'ccboard'     => CcboardExporter::class,
            'chronoforums2' => Chronoforums2Exporter::class,
            'discussions' => DiscussionsExporter::class,
            'fireboard'   => FireboardExporter::class,
            'joobb'       => JoobbExporter::class,
            'joomlaboard' => JoomlaboardExporter::class,
            // The forum of a Joomla 3 site, read from the folder of that site (an external exporter).
            'meela'       => MeelaExporter::class,
            'modernforum' => ModernforumExporter::class,
            'ninjaboard'  => NinjaboardExporter::class,
            'tfforum'     => TfforumExporter::class,
        ],
        'profiles' => [
            'cb'        => CbExporter::class,
            'jomsocial' => JomsocialExporter::class,
        ],
    ];

    /**
     * Whether an exporter of this name exists.
     */
    public static function exists(string $name): bool
    {
        return self::className($name) !== null;
    }

    /**
     * The addresses of the old forum, for the redirect of its links (see Exporter::getRedirects()).
     *
     * @return  string[]
     */
    public static function redirects(string $name): array
    {
        $class = self::className($name);

        return $class ? $class::getRedirects() : [];
    }

    /**
     * Whether the forum is a standalone one (not a component of this Joomla site).
     */
    public static function isExternal(string $name): bool
    {
        $class = self::className($name);

        return $class && (bool) ((new \ReflectionClass($class))->getDefaultProperties()['external'] ?? false);
    }

    /**
     * The exporter of a forum, or the base exporter (which asks to choose a forum) for an unknown name.
     */
    public static function create(string $name): Exporter
    {
        $class = self::className($name) ?? Exporter::class;

        return new $class();
    }

    /**
     * @return  class-string<Exporter>|null
     */
    private static function className(string $name): ?string
    {
        foreach (self::GROUPS as $exporters) {
            if (isset($exporters[$name])) {
                return $exporters[$name];
            }
        }

        return null;
    }
}
