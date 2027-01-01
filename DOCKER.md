# NibeAPI mit Docker

Das fertige Image liegt in der GitHub Container Registry:
`ghcr.io/svenpaush/nibeapi` – für normale PCs/Server (amd64) und Raspberry Pi 4/5 mit 64-Bit-System (arm64).

## Schnellstart

Benötigt werden nur zwei Dateien: `compose.yaml` und `.env`
(beide liegen im Repository und in jedem Release zum Download).

```bash
mkdir nibeapi && cd nibeapi
# compose.yaml und .env.example hierher kopieren, dann:
cp .env.example .env
nano .env            # IP, Benutzer, Passwort der Wärmepumpe + DB_PASSWORD eintragen
docker compose up -d
```

Danach ist die Oberfläche unter `http://<IP-des-Docker-Hosts>:8080` erreichbar.

Beim ersten Start passiert automatisch:
- MariaDB wird gestartet, die Tabellen werden angelegt (inkl. Update 3.5.0)
- Steuerung (`control-cron.php`) und Alarm-Überwachung (`notification-monitor.php`)
  laufen jede Minute im Hintergrund, jeweils zur vollen Minute und unabhängig voneinander –
  ein Cronjob ist nicht nötig. `notification-monitor.php` aktualisiert dabei auch die Datenpunkte
  in der Datenbank, schreibt nach InfluxDB und sendet per MQTT.
- Die Steuerung ist anfangs ausgeschaltet und wird unter Einstellungen → Steuerung eingeschaltet.

Logs ansehen: `docker compose logs -f nibeapi`

## Ohne Datenbank-Container (SQLite)

Mit `compose.sqlite.yaml` läuft nur ein einziger Container, die Datenbank ist eine Datei im Volume `nibeapi-data`.
Die Datei als `compose.yaml` speichern und wie oben starten. `DB_PASSWORD` wird nicht gebraucht.

**Von MariaDB zu SQLite wechseln:**

1. Unter Einstellungen → Datensicherung → „Datenbank wechseln“ auf „Zu SQLite wechseln“ klicken. NibeAPI überträgt alle Daten und benutzt danach SQLite.
2. Wenn alles läuft, wird der Datenbank-Container nicht mehr gebraucht: `compose.yaml` umbenennen, `compose.sqlite.yaml` im selben Ordner
   als `compose.yaml` speichern und `docker compose up -d --remove-orphans` ausführen. Die alten Daten bleiben im Volume `db-data` erhalten.

Voraussetzung für Schritt 2 ist das Volume `nibeapi-data` in der bisherigen `compose.yaml` (seit 3.7.0 enthalten), denn dort liegt die SQLite-Datei.

## Datensicherung

Sicherungen liegen im Volume `nibeapi-data` unter `/data/backups`. Um sie in einem eigenen Ordner zu haben,
in der `compose.yaml` `nibeapi-data:/data` durch z. B. `./data:/data` ersetzen.
Alles Weitere steht im [README](README.md#datensicherung). Auf der Kommandozeile:

```bash
docker exec -u www-data nibeapi php backup-cli.php --list
```

## Update auf eine neue Version

```bash
docker compose pull
docker compose up -d
```

Die Daten bleiben in den Docker-Volumes `db-data` und `nibeapi-data` erhalten. Installationen von vor 3.7.0 sollten die
aktuelle `compose.yaml` übernehmen, darin ist das Volume `nibeapi-data` für die Sicherungen dazugekommen.
Eine bestimmte Version statt `latest` nutzen: in der `compose.yaml` z.B. `ghcr.io/svenpaush/nibeapi:3.5.1`.

## Einstellungen

In der `.env` stehen nur die Grunddaten: Port, Zeitzone, Zugang zur Wärmepumpe und das
Datenbank-Passwort. **Alle anderen Einstellungen** (E-Mail, Telegram, InfluxDB, MQTT, Steuerung, …)
werden im Browser über **🔧 Einstellungen** gemacht und in der Datenbank gespeichert.
Sie gelten sofort, ein Neustart des Containers ist nicht nötig.

Beim allerersten Start werden die Werte aus der `.env` (z. B. `API_BASE_URL`, `API_USERNAME`,
`API_PASSWORD`) einmalig in die Datenbank übernommen. Danach werden sie in der `.env` nicht mehr
gelesen – Änderungen also auf der Einstellungsseite machen. Die Seite zeigt an, welche Einträge der
`.env` ignoriert werden.

Nur in der `.env` (bzw. `compose.yaml`) änderbar, weil ohne sie die Datenbank nicht erreichbar ist:

| Variable | Standard | Bedeutung |
|---|---|---|
| `DB_PASSWORD` | – | Passwort der Datenbank |
| `USE_DB` | `true` | Datenbank verwenden |
| `DB_TYPE` | `mysql` | `mysql` für MariaDB/MySQL oder `sqlite` |
| `NIBEAPI_PORT` | `8080` | Port der Weboberfläche |
| `TZ` | `Europe/Berlin` | Zeitzone des Containers |
| `CRON_ENABLED` | `true` | Hintergrund-Aufgaben im Container ausführen |
| `CRON_INTERVAL` | `60` | Takt der Hintergrund-Aufgaben in Sekunden (Start jeweils zur vollen Minute) |
| `DB_AUTO_INIT` | `true` | Tabellen beim Start automatisch anlegen/aktualisieren |
| `DB_PORT` | – | Port der Datenbank, falls nicht 3306 |

### Anmeldung

Unter **🔧 Einstellungen → Anmeldung** lässt sich ein Login mit Benutzername und Passwort einschalten.
Danach sind alle Seiten nur noch nach Anmeldung erreichbar (die Hintergrund-Aufgaben laufen weiter).

**Passwort vergessen?** In der `.env` die Zeile `LOGIN_ENABLED=false` ergänzen und
`docker compose up -d` ausführen. Die Anmeldung ist dann abgeschaltet, bis die Zeile wieder entfernt wird –
in der Zwischenzeit kann auf der Einstellungsseite ein neues Passwort vergeben werden.

Die Anmeldung schützt vor neugierigen Mitbewohnern und Geräten im Heimnetz. Soll NibeAPI aus dem Internet
erreichbar sein, gehört sie zusätzlich hinter einen Reverse-Proxy mit HTTPS (z. B. Nginx Proxy Manager, Traefik)
oder besser hinter ein VPN.

**Ohne Datenbank (`USE_DB=false`):** Dann werden alle Einstellungen wie früher aus der `.env`
gelesen – mit den gleichen Namen wie in `nibeapi/_config.php` (Beispiele unten in `.env.example`).
Die Einstellungsseite zeigt die Werte dann nur an. Die Anmeldung wird dann mit
`LOGIN_ENABLED=true`, `LOGIN_USERNAME=…` und `LOGIN_PASSWORD=…` eingeschaltet.

**Eigene, schon vorhandene Datenbank nutzen:** den Abschnitt `db:` und `depends_on:` aus der
`compose.yaml` entfernen und in der `.env` `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` setzen
(die Zeilen unter `environment:` in der `compose.yaml` dann ebenfalls löschen).

**Eigene config.php statt Umgebungsvariablen** (nur Datenbank-Zugang bzw. ohne Datenbank alle Werte):
in der `compose.yaml` beim Dienst `nibeapi` ergänzen:

```yaml
    volumes:
      - ./config.php:/var/www/html/config.php:ro
```

**Menüpunkte importieren:** `Tabellenibe_menuepunkte.sql` wird nicht automatisch geladen.
Bei Bedarf z.B. mit phpMyAdmin oder:
`docker exec -i nibeapi-db mariadb -unibeapi -p<DB_PASSWORD> nibeapi < Tabellenibe_menuepunkte.sql`
(die Datei vorher auf die `INSERT`-Zeilen kürzen, die Tabelle existiert bereits).

---

## Für Entwickler

### Lokal mit Live-Code entwickeln

```bash
cp .env.example .env
docker compose -f compose.yaml -f compose.dev.yaml up --build
```

Der Ordner `nibeapi/` wird direkt in den Container eingebunden – Änderungen sind nach einem
Browser-Reload sichtbar. Nur bei Änderungen am `Dockerfile` oder in `docker/` neu bauen (`--build`).

### Neue Version veröffentlichen

Die Versionsnummer steht nur an einer Stelle: `nibeapi/version.php`. Vor dem Taggen dort erhöhen –
passt der Tag nicht dazu, bricht der automatische Build mit einem Hinweis ab.

Alles läuft automatisch über GitHub Actions (`.github/workflows/docker-publish.yml`):

| Aktion | Ergebnis |
|---|---|
| `git push` auf `main` | Image `:edge` (Testversion) |
| `git tag v3.5.1 && git push origin v3.5.1` | Images `:3.5.1`, `:3.5`, `:latest` + GitHub Release mit ZIP |

Den Fortschritt sieht man im Repository unter dem Reiter **Actions**.
