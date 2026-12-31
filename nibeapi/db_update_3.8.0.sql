-- NibeAPI 3.8.0: Datenpunkte für MQTT
-- Die Tabelle wird beim ersten Aufruf automatisch angelegt.
-- Diese Datei ist nur für die manuelle Einrichtung (z. B. phpMyAdmin) gedacht und kann
-- gefahrlos mehrfach ausgeführt werden. Bei SQLite wird sie nicht gebraucht.

CREATE TABLE IF NOT EXISTS `nibe_mqtt_punkte` (
  `deviceId` int(10) NOT NULL,
  `api_id` int(10) NOT NULL,
  `aktiv` tinyint(1) NOT NULL DEFAULT 1,
  `topic` varchar(255) DEFAULT NULL,
  `last_value` varchar(40) DEFAULT NULL,
  `last_sent` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`deviceId`, `api_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
