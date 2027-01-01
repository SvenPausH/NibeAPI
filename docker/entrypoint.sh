#!/bin/bash
# Startskript des Containers:
#  1. wartet auf die Datenbank und legt die Tabellen beim ersten Start an
#     (bei DB_TYPE=sqlite legt NibeAPI die Datei /data/nibeapi.sqlite selbst an)
#  2. startet im Hintergrund die "Cronjobs" (control-cron.php, notification-monitor.php)
#  3. startet Apache
set -e

log() { echo "[nibeapi] $*"; }

USE_DB="${USE_DB:-true}"
DB_TYPE="$(echo "${DB_TYPE:-mysql}" | tr "[:upper:]" "[:lower:]")"
CRON_ENABLED="${CRON_ENABLED:-true}"
CRON_INTERVAL="${CRON_INTERVAL:-60}"

log "NibeAPI $(php -r 'require "/var/www/html/version.php"; echo NIBEAPI_VERSION;' 2>/dev/null || echo '?') startet"

# ---------------------------------------------------------------------------
# 1. Datenbank
# ---------------------------------------------------------------------------
# Verzeichnis für Sicherungen und SQLite muss dem Webserver gehören (auch bei einem eingebundenen Ordner)
mkdir -p /data
if ! runuser -u www-data -- test -w /data; then
    chown www-data:www-data /data || log "WARNUNG: /data ist für www-data nicht beschreibbar."
fi

# Wurde die Datenbank auf der Seite Datensicherung gewechselt, gilt diese Auswahl
CHOSEN="$(runuser -u www-data -- php -r 'require "/var/www/html/config.php"; require "/var/www/html/db.php"; echo nibeDbType();' 2>/dev/null || true)"
case "$CHOSEN" in
    mysql|sqlite) DB_TYPE="$CHOSEN" ;;
esac
[ "$USE_DB" = "true" ] && log "Datenbank: $DB_TYPE"

if [ "$USE_DB" = "true" ] && [ "$DB_TYPE" != "sqlite" ] && [ "${DB_AUTO_INIT:-true}" = "true" ]; then
    export MYSQL_PWD="${DB_PASSWORD:-}"
    DB_ARGS=(-h "${DB_HOST:-db}" -P "${DB_PORT:-3306}" -u "${DB_USER:-nibeapi}" --skip-ssl)

    log "Warte auf Datenbank ${DB_HOST:-db} ..."
    for i in $(seq 1 60); do
        if mariadb-admin "${DB_ARGS[@]}" ping --silent >/dev/null 2>&1; then
            break
        fi
        if [ "$i" -eq 60 ]; then
            log "FEHLER: Datenbank nicht erreichbar – Start ohne Datenbank-Einrichtung."
        fi
        sleep 2
    done

    DB="${DB_NAME:-nibeapi}"
    if mariadb "${DB_ARGS[@]}" "$DB" -N -e "SHOW TABLES LIKE 'nibe_datenpunkte'" 2>/dev/null | grep -q nibe_datenpunkte; then
        log "Datenbank vorhanden."
    else
        log "Leere Datenbank – lege Tabellen an ..."
        mariadb "${DB_ARGS[@]}" "$DB" < /opt/nibeapi/sql/01_db_nibeapi.sql
    fi
    # Update-Skripte sind idempotent und dürfen bei jedem Start laufen
    mariadb "${DB_ARGS[@]}" "$DB" < /opt/nibeapi/sql/02_db_update_3.5.0.sql \
        && log "Datenbank-Schema aktuell." \
        || log "WARNUNG: Datenbank-Update fehlgeschlagen."
    unset MYSQL_PWD
fi

if [ "$USE_DB" = "true" ] && { [ "$DB_TYPE" = "sqlite" ] || [ "${DB_AUTO_INIT:-true}" = "true" ]; }; then
    # Einstellungen laden – beim allerersten Start werden dabei die Werte aus der .env
    # einmalig in die Datenbank übernommen (danach gilt die Seite "Einstellungen")
    runuser -u www-data -- php -r 'require "/var/www/html/bootstrap.php";
        $s = nibeSettingsState();
        if (!empty($s["error"])) { echo "[nibeapi] WARNUNG Einstellungen: ", $s["error"], "\n"; }
        elseif (!empty($s["imported"])) { echo "[nibeapi] Einstellungen aus der .env in die Datenbank übernommen.\n"; }
        else { echo "[nibeapi] Einstellungen aus der Datenbank geladen.\n"; }' \
        || log "WARNUNG: Einstellungen konnten nicht geladen werden."
fi

# ---------------------------------------------------------------------------
# 2. Hintergrund-Aufgaben (ersetzt den Cronjob)
# ---------------------------------------------------------------------------
# Wie ein Cronjob "* * * * *": jedes Skript läuft in einer eigenen Schleife und startet immer zur
# vollen Minute (bei CRON_INTERVAL=60). Getrennte Schleifen, damit eine langsame Antwort der
# Wärmepumpe bei der Steuerung die Datenpunkte/InfluxDB nicht verzögert (und umgekehrt).
run_every() {
    local script="$1"
    cd /var/www/html
    while true; do
        now=$(date +%s)
        sleep $(( CRON_INTERVAL - now % CRON_INTERVAL ))
        # als www-data ausführen, damit Log-Dateien auch für Apache schreibbar bleiben
        runuser -u www-data -- php "$script" || log "$script beendet mit Fehler"
    done
}

if [ "$CRON_ENABLED" = "true" ]; then
    log "Starte Hintergrund-Aufgaben: control-cron.php und notification-monitor.php alle ${CRON_INTERVAL}s"
    run_every control-cron.php &
    run_every notification-monitor.php &
fi

# ---------------------------------------------------------------------------
# 3. Apache starten (oder einen anderen Befehl, z.B. "bash")
# ---------------------------------------------------------------------------
exec "$@"
