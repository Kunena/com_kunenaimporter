[![Kunena](https://www.kunena.org/images/logo.png)](https://www.kunena.org)

## ABOUT

Kunena Importer imports another forum into Kunena 8:

* Standalone forums on the same server: phpBB 3.0 to 4.0, phpBB 2, SMF 2.0 and 2.1, MyBB 1.8, vBulletin 3.8 and 4,
  FluxBB 1.4 and 1.5, PunBB 1.4, Flarum 1 and 2, PNphpBB2
* Forums of a WordPress site: bbPress 2, wpForo 2 and 3, Simple:Press 6
* Forums of a Joomla site (their tables are enough): Agora, ccBoard, ChronoForums 2, Discussions, Joo!BB, Modern Forum,
  Ninjaboard, TF Forum, and the older FireBoard / Kunena 1.0–1.5 and JoomlaBoard / SimpleBoard
* The forum of a separate Joomla 3 site, read from its folder: Meela, Kunena 4 and 5
* Profiles: Community Builder, JomSocial

It imports the categories, topics, messages, polls, attachments, users and their profiles, avatars, ranks,
subscriptions, moderators, emoticons, announcements, thank-yous and bans, in batches, so that a large forum fits the time limits of PHP.
The HTML of the forums which store HTML becomes BBCode (paragraphs, lists, tables, quotes with their post, code, colours,
sizes), and the images of attachments in the text become attachments of Kunena.

The package has three extensions:

* `com_kunenaimporter`: the component, in Components > Kunena Importer.
* `plg_authentication_kunenaimporter`: the users of the forum sign in with the password of their forum
  (the hashes of each forum above, and of Joomla 3). At the first sign-in Joomla takes the password over and the old hash is deleted.
* `plg_system_kunenaimporter`: the links of the old forum (topics, posts, forums and profiles, also their friendly
  addresses) go to the same page in Kunena with a permanent redirect, so that search engines and links from other sites
  keep working. It also adds the command `kunenaimporter:import` to the console of Joomla.

## REQUIREMENTS

Joomla 6, PHP 8.4 and Kunena 8.0 or later.

## USAGE

1. Back up the site and its database.
2. Install `pkg_kunenaimporter-<version>.zip` in System > Install > Extensions.
3. Open Components > Kunena Importer and choose the forum.
4. For a standalone forum, check the detection; if the forum was not found, enter its path (relative to Joomla) and save.
5. Check (in the toolbar) looks at the forum without importing: what the import replaces, which users meet a Joomla user,
   which files of attachments are missing, which categories have an access the site does not have, and which markup
   Kunena would not show.
6. Select what to import and Import. Keep the page open until the import is done. The report under the options compares
   the rows of the forum with those in Kunena, with the errors.
7. Recount the statistics, then check the forum.

A large forum is easier to import from the console of Joomla: no time limit, nothing to keep open, and a stopped import
continues where it stopped. It uses the forum and settings chosen in the component.

```
php cli/joomla.php kunenaimporter:import --list
php cli/joomla.php kunenaimporter:import --forum=phpbb3 --path=../phpBB3 --check
php cli/joomla.php kunenaimporter:import
php cli/joomla.php kunenaimporter:import --report
```

The old links reach Joomla only when the old forum is gone from its address (its folder removed, or its domain pointed
to Joomla) and the server sends unknown addresses to Joomla (the `.htaccess` of Joomla, with URL rewriting on).

## TRADEMARKS

phpBB, Simple Machines (SMF), MyBB, vBulletin, FluxBB, PunBB, bbPress, wpForo, Simple:Press, Flarum, ChronoForums,
Modern Forum, TF Forum, Meela and the other names and logos of forums shown in the importer are trademarks of their
owners. They are used only to name the forum software which the importer reads. The Kunena Importer is not made,
endorsed or supported by them.
[LOGOS.md](LOGOS.md) lists where each logo comes from.

## BUILD

```
php build/build.php
```

The package is written to `dist/`.

## LAYOUT

* `pkg_kunenaimporter.xml`, `pkg_script.php`: the package and its checks of the requirements.
* `com_kunenaimporter/admin/src`: the component, namespace `Kunena\Component\Importer\Administrator`;
  `Exporter/` has one class per forum, `Model/ImportModel.php` writes into Kunena.
* `plg_authentication_kunenaimporter`: the authentication plugin.
