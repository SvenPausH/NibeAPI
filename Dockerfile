# NibeAPI – Docker Image
# Bauen:   docker build -t nibeapi .
# Starten: siehe compose.yaml und DOCKER.md

FROM php:8.3-apache

# Version wird von GitHub Actions beim Bauen übergeben (z.B. 3.6.0) – nur für die Image-Beschreibung.
# Die angezeigte Version steht in nibeapi/version.php.
ARG VERSION=dev
# Kennzeichen für die Anwendung: Hilfetexte für Docker statt für Cronjobs anzeigen
ENV NIBEAPI_DOCKER=1
LABEL org.opencontainers.image.title="NibeAPI" \
      org.opencontainers.image.description="Weboberfläche für die lokale REST API von Nibe S Wärmepumpen" \
      org.opencontainers.image.version="${VERSION}" \
      org.opencontainers.image.licenses="GPL-3.0"

# PHP-Erweiterung für MariaDB/MySQL (SQLite ist im PHP-Image schon enthalten) + MariaDB-Client (für die automatische Datenbank-Einrichtung)
RUN apt-get update \
 && apt-get install -y --no-install-recommends mariadb-client \
 && rm -rf /var/lib/apt/lists/* \
 && docker-php-ext-install pdo_mysql \
 && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

# Anwendung in das Web-Verzeichnis kopieren
COPY nibeapi/ /var/www/html/

# SQL-Dateien für die Ersteinrichtung der Datenbank außerhalb des Web-Verzeichnisses ablegen,
# Entwickler-/Altdateien aus dem Web-Verzeichnis entfernen
RUN mkdir -p /opt/nibeapi/sql /var/log/nibeapi /data \
 && mv /var/www/html/db_nibeapi.sql /opt/nibeapi/sql/01_db_nibeapi.sql \
 && mv /var/www/html/db_update_3.5.0.sql /opt/nibeapi/sql/02_db_update_3.5.0.sql \
 && rm -f /var/www/html/_config.php /var/www/html/*.old /var/www/html/*.patch \
          /var/www/html/*.sql /var/www/html/*.txt /var/www/html/*.md \
 && chown -R www-data:www-data /var/log/nibeapi /data \
 && chmod 700 /data

# config.php, die alle Einstellungen aus Umgebungsvariablen liest
COPY docker/config.php /var/www/html/config.php
COPY docker/entrypoint.sh /usr/local/bin/nibe-entrypoint
RUN chmod +x /usr/local/bin/nibe-entrypoint

# Datensicherungen und bei DB_TYPE=sqlite die Datenbank
VOLUME /data

EXPOSE 80
ENTRYPOINT ["nibe-entrypoint"]
CMD ["apache2-foreground"]
