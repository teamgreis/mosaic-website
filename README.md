# Mosaic – Website & Team-Admin (`my_webapp` / YunoHost)

Schülergeführtes Safe-Space-Projekt an der **Carl-Krämer-Realschule Hilchenbach**.

## Einrichtung auf YunoHost (`my_webapp`)
1. Installiere in YunoHost eine `my_webapp`-Instanz mit **PHP-Unterstützung**.
2. Lade `index.php`, `admin.php`, `404.php`, `assets/style.css`, `data/content.json` sowie die Logo-Dateien (`assets/mosaic-banner.png`, `assets/mosaic-icon.png`, `assets/mosaic-og.png`) in das Webverzeichnis hoch.
3. Setze für `data/` und `data/content.json` Schreibrechte für den Webserver-Benutzer (z. B. `www-data`), damit `admin.php` speichern kann.
4. Sichere `admin.php` über die YunoHost-Zugriffsrechte/SSO ab, sodass nur berechtigte Teammitglieder zugreifen können.
5. Prüfe vor Veröffentlichung alle rechtlichen Angaben (Impressum, Datenschutz, verantwortliche Stellen, offizielle Schuladresse, freigegebene Medien/Logos) mit den zuständigen schulischen Verantwortlichen.