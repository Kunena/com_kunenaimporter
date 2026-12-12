-- Kunena Importer 8.0: the slugs of the forums which link by slug, for the redirect of their old links.
CREATE TABLE IF NOT EXISTS `#__kunenaimporter_redirects` (
  `type` varchar(20) NOT NULL,
  `slug` varchar(190) NOT NULL,
  `id` int NOT NULL,
  PRIMARY KEY (`type`, `slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
