[![Kunena](https://www.kunena.org/images/logo.png)](https://www.kunena.org)

## ABOUT

Kunena Importer imports another forum into Kunena 8:

* Standalone forums on the same server: phpBB 3.0 to 4.0, phpBB 2, SMF 2.0 and 2.1, MyBB 1.8, vBulletin 3.8 and 4,
  Flarum 1 and 2, bbPress 2 (WordPress), PNphpBB2
* Forums of a Joomla site (their tables are enough): Agora, ccBoard, ChronoForums 2, Discussions, Joo!BB, Modern Forum,
  Ninjaboard, TF Forum, and the older FireBoard / Kunena 1.0–1.5 and JoomlaBoard / SimpleBoard
* The forum of a separate Joomla 3 site, read from its folder: Meela, Kunena 4 and 5
* Profiles: Community Builder, JomSocial

It imports the categories, topics, messages, polls, attachments, users and their profiles, avatars, ranks,
subscriptions, moderators, emoticons, announcements, thank-yous and bans, in batches, so that a large forum fits the time limits of PHP.

The package has two extensions:

* `com_kunenaimporter`: the component, in Components > Kunena Importer.
* `plg_authentication_kunenaimporter`: the users of the forum sign in with the password of their forum
  (the hashes of each forum above, and of Joomla 3). At the first sign-in Joomla takes the password over and the old hash is deleted.

## REQUIREMENTS

Joomla 6, PHP 8.4 and Kunena 8.0 or later.

## USAGE

1. Back up the site and its database.
2. Install `pkg_kunenaimporter-<version>.zip` in System > Install > Extensions.
3. Open Components > Kunena Importer and choose the forum.
4. For a standalone forum, check the detection; if the forum was not found, enter its path (relative to Joomla) and save.
5. Select what to import and Import. Keep the page open until the import is done.
6. Recount the statistics, then check the forum.

## TRADEMARKS

phpBB, Simple Machines (SMF), MyBB, vBulletin, bbPress, Flarum, ChronoForums, Modern Forum, TF Forum, Meela and the other
names and logos of forums shown in the importer are trademarks of their owners. They are used only to name the forum
software which the importer reads. The Kunena Importer is not made, endorsed or supported by them.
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
