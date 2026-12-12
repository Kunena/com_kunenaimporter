[![Kunena](https://www.kunena.org/images/logo.png)](https://www.kunena.org)

## PRIVATE KUNENA TEAM SOFTWARE
This component may only used for paid services by http://www.kunena.org/services and may not be sold/published for non Team Members.

## ABOUT

Kunena Importer imports another forum into Kunena 8:

* Standalone forums on the same server: phpBB 3, phpBB 2, SMF 2, PNphpBB2
* Forums of an older Joomla site (their tables are enough): Agora, ccBoard, Discussions, Joo!BB, Ninjaboard
* Profiles: Community Builder, JomSocial

It imports the categories, topics, messages, polls, attachments, users and their profiles, avatars, ranks,
subscriptions, moderators, emoticons and announcements, in batches, so that a large forum fits the time limits of PHP.

The package has two extensions:

* `com_kunenaimporter`: the component, in Components > Kunena Importer.
* `plg_authentication_kunenaimporter`: the users of the forum sign in with the password of their forum
  (phpBB, SMF and PostNuke hashes). At the first sign-in Joomla takes the password over and the old hash is deleted.

## REQUIREMENTS

Joomla 6, PHP 8.4 and Kunena 8.0 or later.

## USAGE

1. Back up the site and its database.
2. Install `pkg_kunenaimporter-<version>.zip` in System > Install > Extensions.
3. Open Components > Kunena Importer and choose the forum.
4. For a standalone forum, check the detection; if the forum was not found, enter its path (relative to Joomla) and save.
5. Select what to import and Import. Keep the page open until the import is done.
6. Recount the statistics, then check the forum.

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
