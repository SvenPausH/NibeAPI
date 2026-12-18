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
  laufen jede Minute im Hintergrund – ein Cronjob ist nicht nötig

Logs ansehen: `docker compose logs -f nibeapi`

## Update auf eine neue Version

```bash
docker compose pull
docker compose up -d
```

Die Daten bleiben im Docker-Volume `db-data` erhalten.
Eine bestimmte Version statt `latest` nutzen: in der `compose.yaml` z.B. `ghcr.io/svenpaush/nibeapi:3.5.1`.

## Einstellungen

Jede Einstellung aus `nibeapi/_config.php` kann in der `.env` mit **gleichem Namen** gesetzt werden,
z.B. `API_UPDATE_INTERVAL=15000`. Listen werden mit Komma getrennt: `NO_DB_UPDATE_APIID=781,1704`.
Nach einer Änderung: `docker compose up -d`.

Zusätzliche Einstellungen nur für Docker:

| Variable | Standard | Bedeutung |
|---|---|---|
| `NIBEAPI_PORT` | `8080` | Port der Weboberfläche |
| `CRON_ENABLED` | `true` | Hintergrund-Aufgaben im Container ausführen |
| `CRON_INTERVAL` | `60` | Abstand der Hintergrund-Aufgaben in Sekunden |
| `DB_AUTO_INIT` | `true` | Tabellen beim Start automatisch anlegen/aktualisieren |
| `DB_PORT` | – | Port der Datenbank, falls nicht 3306 |

**Eigene, schon vorhandene Datenbank nutzen:** den Abschnitt `db:` und `depends_on:` aus der
`compose.yaml` entfernen und in der `.env` `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` setzen
(die Zeilen unter `environment:` in der `compose.yaml` dann ebenfalls löschen).

**Eigene config.php statt Umgebungsvariablen:** in der `compose.yaml` beim Dienst `nibeapi` ergänzen:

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

Alles läuft automatisch über GitHub Actions (`.github/workflows/docker-publish.yml`):

| Aktion | Ergebnis |
|---|---|
| `git push` auf `main` | Image `:edge` (Testversion) |
| `git tag v3.5.1 && git push origin v3.5.1` | Images `:3.5.1`, `:3.5`, `:latest` + GitHub Release mit ZIP |

Den Fortschritt sieht man im Repository unter dem Reiter **Actions**.
