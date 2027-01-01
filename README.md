# NibeAPI – Weboberfläche für die lokale REST API der Nibe S-Serie Wärmepumpen

**Nibe Wärmepumpe lokal auslesen, aufzeichnen und steuern, ohne Cloud und ohne myUplink.** NibeAPI ist eine selbst gehostete Weboberfläche (PHP, MariaDB oder SQLite, **Docker**) für die lokale REST API der **Nibe S-Serie**.
Sie zeigt alle Datenpunkte der Anlage, protokolliert Änderungen, meldet Alarme per E-Mail oder Telegram, schreibt nach **InfluxDB**, liefert Werte per **MQTT** an **Home Assistant** und kann die Wärmepumpe über eigene Regeln steuern.

> 🇬🇧 **English:** Self-hosted web interface for the local REST API of Nibe S-series heat pumps. Browse and edit all data points, log changes, get alarm notifications by e-mail or Telegram, export to InfluxDB (Grafana), publish sensors to Home Assistant via MQTT discovery and automate your heat pump with time- and condition-based rules. Runs with Docker (amd64/arm64) or on any PHP web server. No cloud, no myUplink. The user interface is in German.

![NibeAPI: Übersicht aller Datenpunkte einer Nibe Wärmepumpe](NibeApiUebersicht.png)

## Inhalt

[Funktionen](#funktionen) · [Unterstützte Geräte](#unterstützte-geräte) · [REST API einschalten](#1-rest-api-an-der-wärmepumpe-einschalten) · [Docker](#2a-installation-mit-docker-empfohlen) · [Webserver](#2b-installation-auf-einem-webserver-mit-php) · [Home Assistant](#mqtt-für-home-assistant-und-eedc) · [Datensicherung](#datensicherung) · [Screenshots](#screenshots) · [Sicherheit](#sicherheit) · [Mitmachen](#mitmachen)

## Funktionen

- **Alle Datenpunkte** der Anlage mit Filter, Sortierung und speicherbaren Auswahlen, inklusive API-ID und Modbus-ID
- **Werte ändern** direkt im Browser, wenn das Schreiben an der Wärmepumpe erlaubt ist
- **Historie** aller schreibbaren Werte: Was wurde wann geändert, von NibeAPI, von einer Regel oder an der Anlage bzw. in der App? Mit Rückgängig-Funktion
- **Steuerung mit Regeln** (WENN/DANN/SONST) nach Uhrzeit, Wochentag und beliebigen Datenpunkten, mit Hysterese, Haltezeit und Probelauf
- **Alarme** anzeigen und per **E-Mail** oder **Telegram** melden
- **InfluxDB** 1.x und 2.x, z. B. für Auswertungen mit Grafana
- **MQTT** für Home Assistant (die Sensoren werden automatisch angelegt) und für EEDC
- **Mehrere Geräte** an einer Installation
- **Export und Vergleich** von Datenpunkten (JSON), Import der Nibe-Logdateien
- **Datensicherung** automatisch oder per Klick, mit Wiederherstellung, Verschlüsselung und Kopie auf einen Server
- **MariaDB/MySQL oder SQLite**, der Wechsel ist ohne Datenverlust möglich
- Einstellungen im Browser, optionale Anmeldung mit Passwort

## Unterstützte Geräte

Nibe Geräte der **S-Serie** mit lokaler REST API (Menü 7.5.15). Dazu gehören je nach Softwarestand z. B. SMO S40, VVM S320/S325/S500, S1155/S1255, S1156/S1256 und S735.
Entwickelt wird mit einem **VVM S320** und einer **S2125**.

Fehlt das Menü 7.5.15, bitte zuerst die Software der Wärmepumpe aktualisieren. Geräte der **F-Serie** (auch SMO 20 und SMO 40) haben diese Schnittstelle nicht.

Läuft NibeAPI bei dir mit einem anderen Modell? Dann melde es gern über ein [Issue](https://github.com/SvenPausH/NibeAPI/issues).

## 1. REST API an der Wärmepumpe einschalten

Am Display der Wärmepumpe den Menüpunkt **7.5.15** öffnen:

| Einstellung | Bedeutung |
|---|---|
| Schieberegler oben | einschalten |
| Benutzername / Passwort | frei wählen, NibeAPI meldet sich damit an |
| IP-Adressenbeschränkung | optional, begrenzt den Zugriff auf ein Gerät (empfohlen) |
| Vertrauensw. IP | IP-Adresse des Rechners, auf dem NibeAPI läuft |
| Nur Lesen von REST API | für den Anfang einschalten. Zum Ändern von Werten und für die Steuerung ausschalten |

## 2a. Installation mit Docker (empfohlen)

Das fertige Image enthält die Hintergrund-Aufgaben, MariaDB wird mit eingerichtet. Es läuft auf PC/Server (amd64) und Raspberry Pi 4/5 mit 64-Bit-System (arm64).

```bash
mkdir nibeapi && cd nibeapi
curl -LO https://raw.githubusercontent.com/SvenPausH/NibeAPI/main/compose.yaml
curl -L -o .env https://raw.githubusercontent.com/SvenPausH/NibeAPI/main/.env.example
nano .env            # IP, Benutzer und Passwort der Wärmepumpe sowie DB_PASSWORD eintragen
docker compose up -d
```

Wer keinen eigenen Datenbank-Container möchte, lädt statt `compose.yaml` die [`compose.sqlite.yaml`](compose.sqlite.yaml) und speichert sie als `compose.yaml`. `DB_PASSWORD` wird dann nicht gebraucht.

Danach `http://<IP-des-Docker-Hosts>:8080` öffnen. Updates, eigene Datenbank und alle Variablen: **[DOCKER.md](DOCKER.md)**

## 2b. Installation auf einem Webserver mit PHP

Benötigt werden PHP 8 mit cURL und mbstring sowie eine Datenbank: **SQLite** (PDO-SQLite, eine einzelne Datei) oder **MariaDB/MySQL** (PDO-MySQL).

1. Den Inhalt des Ordners `nibeapi` in ein Verzeichnis des Webservers kopieren.
2. Nur für MariaDB/MySQL: eine Datenbank anlegen und `nibeapi/db_nibeapi.sql` importieren. Neuere Tabellen legt NibeAPI beim ersten Aufruf selbst an, der Datenbank-Benutzer braucht dafür das Recht `CREATE`.
3. `_config.php` nach `config.php` kopieren und die Datenbank eintragen. Für SQLite genügt `define('DB_TYPE', 'sqlite');`, für MariaDB/MySQL sind es `DB_HOST`, `DB_NAME`, `DB_USER` und `DB_PASSWORD`. Der Webserver muss den Ordner `nibeapi/data` anlegen und beschreiben dürfen.
4. Seite im Browser öffnen und unter **🔧 Einstellungen** die Verbindung zur Wärmepumpe eintragen und testen.
5. Zwei Cronjobs einrichten, für Benachrichtigungen, Historie, InfluxDB, MQTT und die Steuerung:

```
* * * * * /usr/bin/php /pfad/zu/nibeapi/notification-monitor.php >/dev/null 2>&1
* * * * * /usr/bin/php /pfad/zu/nibeapi/control-cron.php >/dev/null 2>&1
```

Mit SQLite müssen die Cronjobs als Benutzer des Webservers laufen, z. B. mit `sudo crontab -u www-data -e`.

**Ohne Datenbank** (`USE_DB = false`) entfallen unter anderem Historie und Steuerung. In der `config.php` dann mindestens eintragen:

| Parameter | Bedeutung |
|---|---|
| `API_BASE_URL` | Adresse der Wärmepumpe, z. B. `https://192.168.1.44:8443` |
| `API_USERNAME`, `API_PASSWORD` | Zugang aus Menü 7.5.15 |

## Gut zu wissen

- NibeAPI bietet das Ändern immer an. Ob ein Wert übernommen wird, entscheidet die Wärmepumpe.
- Manche Werte ändert die Anlage ständig selbst, z. B. die Gradminuten. Sie lassen sich mit `NO_DB_UPDATE_APIID` von der Historie ausnehmen.
- Das Zurücksetzen von Alarmen ist nach API-Vorgabe umgesetzt, funktioniert an der Anlage aber derzeit nicht.
- Die **Steuerung** ist nach der Installation ausgeschaltet. Regeln zuerst mit „Live prüfen“ oder `php control-cron.php --dry-run` testen. Mehr dazu: [Anleitung zur Steuerung](nibeapi/UPGRADE_3.5.0.md#steuerung)

## MQTT für Home Assistant und EEDC

NibeAPI sendet Werte an einen MQTT-Broker, z. B. Mosquitto oder den Broker eines Victron Cerbo GX. Es sendet nur und empfängt nichts. Gebraucht wird die Datenbank und der Cronjob `notification-monitor.php`.

1. Unter **🔧 Einstellungen → MQTT** den Broker eintragen, „Verbindung testen“ und „MQTT aktiv“ einschalten.
2. Über **📋 Datenpunkte auswählen** festlegen, was gesendet wird. Ohne eigene Auswahl sind es Temperaturen, Gradminuten, Leistung, Verdichterfrequenz und die Energiezähler.
3. In Home Assistant erscheint unter Einstellungen → Geräte & Dienste → MQTT das Gerät **Nibe**. Es muss denselben Broker verwenden.

Geänderte Werte kommen beim nächsten Durchlauf an (höchstens eine Minute), alle Werte zusätzlich alle 5 Minuten. Bleiben sie 15 Minuten aus, zeigt Home Assistant „nicht verfügbar“. Liefert die Wärmepumpe keinen gültigen Wert, wird nichts gesendet, auch keine 0. Sensoren dürfen in Home Assistant umbenannt werden.

| Topic | Inhalt |
|---|---|
| `nibeapi/<Seriennummer>/<API-ID>` | Wert als Zahl, das Präfix ist einstellbar |
| `homeassistant/sensor/nibeapi_<Seriennummer>_<API-ID>/config` | Anmeldung in Home Assistant |

**EEDC** bekommt die Zähler auf einem von zwei Wegen, bitte nur einen davon verwenden:

- **Über Home Assistant:** in EEDC beim Gerät Wärmepumpe „Gesamtverbrauch“ als Stromverbrauch und „Gesamtproduktion“ als Wärme gesamt zuordnen.
- **Direkt per MQTT:** in EEDC den Broker einrichten, danach unter Einstellungen → Datenquellen → „MQTT-Topics“ ein Topic der Wärmepumpe kopieren und in NibeAPI bei „EEDC-Topic“ einfügen.

Zur Fehlersuche, `--dry-run` zeigt nur an, was gesendet würde:

```bash
php notification-monitor.php --test-mqtt
php notification-monitor.php --dry-run --debug
```

Laufen zwei Installationen mit derselben Wärmepumpe, z. B. ein Testserver, MQTT nur auf einer davon einschalten.

## Datensicherung

Unter **🔧 Einstellungen → 💾 Datensicherung** lässt sich die Datenbank sichern und wiederherstellen. Von allein wird jede Nacht um 3 Uhr gesichert, das übernimmt `notification-monitor.php`. Behalten werden je eine Sicherung der letzten 7 Tage, 4 Wochen und 6 Monate.

- Eine Sicherung enthält alles aus der Datenbank: Einstellungen, Regeln, Historie, Alarme, Menüpunkte und Auswahlen. **Auch die Zugangsdaten** für Wärmepumpe, E-Mail, Telegram, InfluxDB und MQTT stehen darin. Deshalb am besten eine Passphrase vergeben und die Anmeldung einschalten.
- Die `config.php` bzw. `.env` gehört nicht dazu, ebenso die Passphrase und der Zugang zum Sicherungsserver.
- Eine Kopie auf einem anderen Gerät schützt vor einem Defekt des Datenträgers: herunterladen oder unter „Sicherungsserver“ ein NAS eintragen (SFTP).
- Auf einem Testserver beim Wiederherstellen „Steuerung danach ausschalten“ ankreuzen, sonst steuern zwei Server dieselbe Wärmepumpe.

**Von MariaDB/MySQL zu SQLite wechseln** (oder zurück): auf der Seite Datensicherung unter „Datenbank wechseln“ auf den Knopf klicken. NibeAPI sichert, überträgt alle Daten und stellt um. Die bisherige Datenbank bleibt erhalten. Die Auswahl gilt, bis `DB_TYPE` in der `config.php` bzw. `.env` geändert wird. SQL-Dateien aus phpMyAdmin oder `mysqldump` können nicht eingespielt werden, bitte immer die Sicherung von NibeAPI nehmen.

Auf der Kommandozeile, als Benutzer des Webservers:

```bash
sudo -u www-data php backup-cli.php --create
sudo -u www-data php backup-cli.php --list
sudo -u www-data php backup-cli.php --restore=nibeapi-20261228T020000Z-auto.jsonl.gz
```

Eine verschlüsselte Sicherung ist auch ohne NibeAPI lesbar: `openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -in DATEI.enc | gunzip`

## Screenshots

### Steuerung mit Regeln
![Regelbasierte Steuerung einer Nibe Wärmepumpe](NibeSteuerung.png)

### Historie
![Historie geänderter Datenpunkte](NibeApiHistorie.png)

### Alarme
![Alarme und Benachrichtigungen der Wärmepumpe](NibeApiAlarme.png)

### Menüpunkte pflegen
![Zuordnung von Datenpunkten zu Menüpunkten](NibeApiMenuepunkte.png)

## Sicherheit

NibeAPI kann Einstellungen der Wärmepumpe ändern und gehört ins Heimnetz. Die Anmeldung unter **Einstellungen → Anmeldung** einschalten und für den Zugriff von außen ein VPN nutzen. Alle Änderungen an der Anlage erfolgen auf eigene Verantwortung.

## Mitmachen

Fehler und Wünsche bitte als [Issue](https://github.com/SvenPausH/NibeAPI/issues) melden. Besonders willkommen sind Ergänzungen zur Zuordnung der Menüpunkte (`Tabellenibe_menuepunkte.sql`).

Alle Änderungen je Version stehen im [CHANGELOG](CHANGELOG.md).

## Lizenz

[GPL-3.0](LICENSE). Dies ist ein privates Projekt und steht in keiner Verbindung zu NIBE.
