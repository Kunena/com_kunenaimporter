-- Kunena Importer 8.0: the dates of the external users are NULL when they are unknown (a zero date is refused by MySQL in strict mode).
ALTER TABLE `#__kunenaimporter_users` MODIFY `registerDate` datetime DEFAULT NULL;
ALTER TABLE `#__kunenaimporter_users` MODIFY `lastvisitDate` datetime DEFAULT NULL;
ALTER TABLE `#__kunenaimporter_users` MODIFY `params` text;
