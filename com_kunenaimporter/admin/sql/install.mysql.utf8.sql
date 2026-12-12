CREATE TABLE IF NOT EXISTS `#__kunenaimporter_users` (
  `extid` int NOT NULL AUTO_INCREMENT,
  `extusername` varchar(150) NOT NULL DEFAULT '',
  `id` int DEFAULT NULL,
  `name` varchar(255) DEFAULT '',
  `username` varchar(150) DEFAULT '',
  `email` varchar(100) NOT NULL DEFAULT '',
  `password` varchar(255) NOT NULL DEFAULT '',
  `usertype` varchar(255) NOT NULL DEFAULT '',
  `block` tinyint NOT NULL DEFAULT 0,
  `sendEmail` tinyint NOT NULL DEFAULT 0,
  `registerDate` datetime DEFAULT NULL,
  `lastvisitDate` datetime DEFAULT NULL,
  `activation` varchar(100) NOT NULL DEFAULT '',
  `params` text,
  `conflict` text,
  `error` text,
  `migrated` tinyint NOT NULL DEFAULT 0,
  PRIMARY KEY (`extid`),
  KEY `extusername` (`extusername`),
  KEY `id` (`id`),
  KEY `username` (`username`),
  KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__kunenaimporter_redirects` (
  `type` varchar(20) NOT NULL,
  `slug` varchar(190) NOT NULL,
  `id` int NOT NULL,
  PRIMARY KEY (`type`, `slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
