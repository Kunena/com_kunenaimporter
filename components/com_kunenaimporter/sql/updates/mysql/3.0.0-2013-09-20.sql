ALTER TABLE `#__kunenaimporter_users` CHANGE `usertype` `usertype` VARCHAR( 255 ) NOT NULL DEFAULT '';
ALTER TABLE `#__kunenaimporter_users` ADD `sendEmail` TINYINT( 4 ) NOT NULL DEFAULT '0' AFTER `block`;
ALTER TABLE `#__kunenaimporter_users` DROP `gid`;
ALTER TABLE `#__kunenaimporter_users` ADD `activation` VARCHAR( 100 ) NOT NULL DEFAULT '' AFTER `lastvisitDate`
