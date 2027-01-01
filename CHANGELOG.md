# Änderungen

## Version 3.9.0
- ✨ **Datenbank per Klick wechseln** (Datensicherung → Datenbank wechseln): NibeAPI sichert alles, überträgt die Daten von MariaDB/MySQL nach SQLite oder zurück und stellt um. Die `config.php` muss dafür nicht mehr geändert werden, die bisherige Datenbank bleibt erhalten.
- ✨ Vor dem Wechsel zu SQLite wird geprüft, ob die Cronjobs in die Datenbankdatei schreiben dürfen.

## Version 3.8.0
- ✨ **MQTT für Home Assistant** (Einstellungen → MQTT): NibeAPI sendet ausgewählte Datenpunkte an einen MQTT-Broker, Home Assistant legt die Sensoren unter dem Gerät „Nibe“ von selbst an. NibeAPI sendet nur, über MQTT lässt sich nichts an der Wärmepumpe ändern. Standardmäßig ausgeschaltet.
- ✨ Neue Seite **MQTT-Datenpunkte**: alle Datenpunkte mit aktuellem Wert durchsuchen und auswählen, was gesendet wird.
- ✨ **EEDC** kann direkt beliefert werden: Stromverbrauch, Wärme, Leistung und Temperaturen kommen auf den Topics an, die EEDC für eine Wärmepumpe erwartet.
- ✨ Die Wärmepumpe wird je Durchlauf nur noch einmal je Gerät nach den Datenpunkten gefragt. Bisher gab es für InfluxDB eine zweite Abfrage.
- 🐛 InfluxDB: Fehlte ein Wert in der Antwort der Wärmepumpe, wurde 0 geschrieben. Jetzt wird er ausgelassen.
- 🐛 InfluxDB: Nicht angeschlossene Fühler wurden trotz des Filters „-3.276“ mit -3276,8 °C geschrieben.
- 🐛 InfluxDB: Energiezähler wie „Gesamtverbrauch“ wurden auf ganze kWh gerundet. Sie kommen jetzt mit einer Nachkommastelle an.
- ! Die neue Tabelle `nibe_mqtt_punkte` wird automatisch angelegt. Hat der Datenbank-Benutzer kein Recht `CREATE`, bitte `db_update_3.8.0.sql` ausführen.

## Version 3.7.1
- 🐛 Der Import von Nibe-Logdateien schlug mit MariaDB/MySQL bei jeder Zeile fehl, weil das Gerät nicht mitgespeichert wurde. Die Werte werden jetzt dem auf der Übersicht gewählten Gerät zugeordnet, der Import-Dialog zeigt es an.

## Version 3.7.0
- ✨ Neue Seite **Datensicherung** (über Einstellungen): Datenbank mit einem Klick sichern, herunterladen und wiederherstellen. Vor dem Wiederherstellen wird die Sicherung geprüft, der Inhalt angezeigt und der jetzige Stand gesichert.
- ✨ Automatische Sicherung täglich oder wöchentlich über den vorhandenen Cronjob `notification-monitor.php`, mit Aufbewahrungsregeln. Auf Wunsch verschlüsselt und als Kopie auf einem Server (SFTP). Fehler werden per E-Mail oder Telegram gemeldet.
- ✨ **SQLite** als Alternative zu MariaDB/MySQL: `define('DB_TYPE', 'sqlite');` in der `config.php`, bei Docker die `compose.sqlite.yaml`. Es wird kein Datenbank-Server mehr benötigt. MariaDB/MySQL bleibt der Standard, an bestehenden Installationen ändert sich nichts.
- ✨ Eine Sicherung passt zu beiden Datenbanken. So lässt sich eine Installation von MariaDB/MySQL nach SQLite umziehen und umgekehrt (Datensicherung → Datenbank wechseln).
- ✨ `backup-cli.php` sichert und stellt auf der Kommandozeile wieder her.
- ! Webserver: Für die Sicherungen braucht NibeAPI einen beschreibbaren Ordner `nibeapi/data`. Kann er nicht angelegt werden, zeigt die Seite Datensicherung die nötigen Befehle.
- ! Docker: In der `compose.yaml` ist das Volume `nibeapi-data:/data` für die Sicherungen dazugekommen. Bitte die neue `compose.yaml` übernehmen, sonst gehen die Sicherungen bei `docker compose down` verloren.

## Version 3.6.3
- 🐛 Einstellungen: Der Hinweis, dass die alte `config.php` nicht umbenannt werden konnte, blieb nach dem Anpassen von Hand noch 30 Tage stehen. Er verschwindet jetzt, sobald in der `config.php` nur noch der Datenbank-Zugang steht.

## Version 3.6.2
- ✨ Steuerung: Regel-Editor mit beschrifteten Feldern, übersichtlich auf drei Zeilen je Bedingung bzw. Aktion verteilt.
- ✨ Steuerung: Mit UND verbundene Bedingungen stehen in einem gemeinsamen Kasten. Darunter zeigt eine Formel mit Klammern, wie die Bedingung ausgewertet wird. Auch die Regelliste zeigt die Klammern.
- 🐛 Beim Öffnen einer Regel fehlten Name und aktueller Wert der Datenpunkte.
- 🐛 Von einer Regel geänderte Werte wurden in der Historie als „MANUELL“ statt „REGEL“ angezeigt.
- 🐛 Update von 3.5: War die Steuerung nicht ausdrücklich in der `config.php` eingetragen, wäre sie nach dem Update ausgeschaltet gewesen. Sind aktive Regeln vorhanden, bleibt sie jetzt eingeschaltet.

## Version 3.6.00
- ✨ Neue Seite **Einstellungen**: alle Einstellungen werden im Browser gepflegt und in der Datenbank gespeichert (bei `USE_DB = true`). Mit Test der Verbindung zur Wärmepumpe.
- ✨ Beim ersten Aufruf werden die Werte aus der bisherigen `config.php` automatisch in die Datenbank übernommen. Die alte Datei wird in `config-alt-<Datum>.php` umbenannt und durch eine kleine `config.php` ersetzt, die nur noch den Datenbank-Zugang enthält. Ist der Ordner für den Webserver nicht beschreibbar, zeigt die Einstellungsseite, was von Hand zu tun ist.
- ✨ Ohne Datenbank (`USE_DB = false`) funktioniert alles wie bisher über die `config.php`.
- ✨ Optionale Anmeldung mit Benutzername und Passwort (Einstellungen → Anmeldung), mit Sperre nach 5 Fehlversuchen. Passwort vergessen: in der config.php `define('LOGIN_ENABLED', false);` eintragen (Docker: `LOGIN_ENABLED=false` in der .env), dann ist die Anmeldung abgeschaltet.
- ✨ Docker-Image (siehe [DOCKER.md](DOCKER.md))
- ✨ Eine gemeinsame Versionsnummer für alle Seiten (`nibeapi/version.php`).
- ✨ Sprache der Wärmepumpe einstellbar (Einstellungen → Anzeige). In dieser Sprache liefert die Anlage die Bezeichnungen der Datenpunkte und die Alarmtexte; sie wird jetzt bei allen Anfragen an die Anlage mitgeschickt.
- ✨ Die Steuerung ist bei neuen Installationen zunächst ausgeschaltet und wird unter Einstellungen → Steuerung eingeschaltet.
- 🐛 `notification-monitor.php` lief nicht weiter, wenn weder E-Mail noch Telegram aktiv waren – dadurch wurden auch Datenpunkte und InfluxDB nicht mehr aktualisiert und es erschien die Warnung „Cronjob läuft nicht“.
- 🐛 Hilfe zur Cronjob-Warnung zeigte einen toten Link; sie erklärt jetzt je nach Installation (Docker oder Cronjob), was zu prüfen ist.

## Version 3.5.00
- ✨ Datenpunkt Auswahl kann gespeichert werden.
- ✨ Steuerung Erstellung von komplexen Regeln um die Anlage zu steuern.

## Version 3.4.00
- ✨ Komplette RestApi implementiert. Mehrere Geräte werden nun berücksichtigt.
- ✨ Historie Seite mit Filter und Sortiermöglichkeiten.
- ✨ Alarme Seite mit Möglichkeit die Fehler zu löschen. (Die Funktion wurde wie in der Api vorgegeben implementiert, funktioniert aber nicht. Bei Nibe habe ich deshalb ein Ticket eröffnet, welches aber mit Verweis auf den Händler, der sich um die Einstellungen kümmern soll, verwiesen wurde. Leider nicht das erste Mal, dass der Support das Ticket sofort schließt.)
- ✨ Neu Möglichkeit die Menüpunkte der einzelnen Datenpunkte in der Datenbank zu hinterlegen. Die Tabelle kann importiert und weiter gepflegt werden. Wer sich hier mit beteiligen möchte, ist herzlich eingeladen. Die Tabelle Tabellenibe_menuepunkte.sql werde ich immer mal erweitern. Evtl. kommt für einen besseren Austausch auch noch ein Im- / Export.
- ✨ Script, das als Cronjob eingebunden werden kann, das Änderungen in der Steuerung erfasst und bei Alarmen per E-Mail oder Telegram benachrichtigt.
- 🐛 Diverse Bugfixes
- ! Da es eine Änderung der Datenbankstruktur gegeben hat, müssen hier diverse Tabellen und Spalten eingerichtet werden. Schaut einmal in den [upgradeGuide3.4.txt](upgradeGuide3.4.txt)

## Version 3.2.00
- ✨ PHP Datei wurde in mehrere Dateien aufgeteilt, damit die Wartbarkeit verbessert wird.
- ✨ Edit-Modal für Wertänderungen
- ✨ History mit Undo-Funktion
- ✨ Import-Funktion
- ✨ Dynamisches Update-Intervall
- ✨ Persistente Sortierung
- 🐛 Diverse Bugfixes

## Version 3.0

Es ist eine Datenbankfunktion dazugekommen.
In die Datenbank werden alle schreibbaren Datenpunkte geschrieben. 
Wenn sich ein Wert ändert, wird diese mit Zeitstempel in die Logtabelle geschrieben.
Wird ein Wert mit NibeApi geändert, ist dieser Wert mit markiert.
So kann unterschieden werden ein Wert mit der Anwendung oder an der Steuerung bzw. mit der App geändert wurde.
Nibe ändert schreibbare Werte auch selbst. Bei mir sind es 2 Werte mit Gradminuten. Diese können mit dem Parameter NO_DB_UPDATE_APIID ausgeschlossen werden, damit das Log nicht unnötig voll läuft.
Die API wird alle 10 Sekunden gelesen. Das Update Intervall ist in der config.php einstellbar.
