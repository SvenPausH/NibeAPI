#!/bin/bash
# Startskript des Containers:
#  1. wartet auf die Datenbank und legt die Tabellen beim ersten Start an
#  2. startet im Hintergrund die "Cronjobs" (control-cron.php, notification-monitor.php)
#  3. startet Apache
set -e

log() { echo "[nibeapi] $*"; }

USE_DB="${USE_DB:-true}"
CRON_ENABLED="${CRON_ENABLED:-true}"
CRON_INTERVAL="${CRON_INTERVAL:-60}"

log "NibeAPI ${NIBEAPI_VERSION:-dev} startet"

# ---------------------------------------------------------------------------
# 1. Datenbank
# ---------------------------------------------------------------------------
if [ "$USE_DB" = "true" ] && [ "${DB_AUTO_INIT:-true}" = "true" ]; then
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
if [ "$CRON_ENABLED" = "true" ]; then
    log "Starte Hintergrund-Aufgaben (alle ${CRON_INTERVAL}s)"
    (
        cd /var/www/html
        while true; do
            start=$(date +%s)
            # als www-data ausführen, damit Log-Dateien auch für Apache schreibbar bleiben
            runuser -u www-data -- php control-cron.php        || log "control-cron.php beendet mit Fehler"
            runuser -u www-data -- php notification-monitor.php || log "notification-monitor.php beendet mit Fehler"
            elapsed=$(( $(date +%s) - start ))
            sleep $(( CRON_INTERVAL > elapsed ? CRON_INTERVAL - elapsed : 1 ))
        done
    ) &
fi

# ---------------------------------------------------------------------------
# 3. Apache starten (oder einen anderen Befehl, z.B. "bash")
# ---------------------------------------------------------------------------
exec "$@"
