-- NibeAPI 3.6.0: Einstellungen in der Datenbank
-- Die Tabelle wird beim ersten Aufruf automatisch angelegt.
-- Diese Datei ist nur für die manuelle Einrichtung (z. B. phpMyAdmin) gedacht und kann
-- gefahrlos mehrfach ausgeführt werden.

CREATE TABLE IF NOT EXISTS `nibe_settings` (
  `name` VARCHAR(64) NOT NULL,
  `value` TEXT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
