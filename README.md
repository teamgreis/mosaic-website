# Mosaic – Safe Space (Schulprojekt Carl-Krämer-Realschule Hilchenbach)

Web-Anwendung für den Safe Space der **Carl-Krämer-Realschule Hilchenbach** inklusive:
- **Startseite (`index.php`):** Sonderankündigung, Hero-Bereich, Monatskalender & Termine sowie dynamischer Block-Baukasten (Text, Karten, FAQ).
- **Team-Studio (`admin.php`):** Rollen- und rechtegestütztes Backend (`mosaic_users`, `mosaic_permissions`, `mosaic_role_permissions`, `mosaic_user_permissions`) für Übersicht, Kalender, Pausenplan, Schüler & Eltern, Klassenbuch, Monitor-Board, Ankündigungen, Baukasten, Design/Texte, Accounts sowie JSON-Backup & Schema-Migrationen.
- **Lehrer-Portal (`teachers.php`):** Eigener geschützter Bereich für Lehrkräfte (`role = teacher`) zur Pflege der Pausenbesetzung (`mosaic_break_duty`) und des Safe-Space-Klassenbuchs (`mosaic_classbook_entries`).
- **Schüler- & Elternbereich (`student_parent.php`):** Rollenbasierter Bereich für `student` und `parent` mit zugeordneten Profilen sowie für die jeweilige Gruppe freigegebenen Klassenbuch-Einträgen.
- **Mosaic Hub (`mosaic_hub.php`):** Ressourcen- & Hilfeverzeichnis, vertrauliche Gesprächsanfragen (`mosaic_support_requests`) sowie für Team/Lehrkräfte Aufgaben (`mosaic_tasks`), interne Mitteilungen (`mosaic_messages`) und Raumreservierungen (`mosaic_rooms`, `mosaic_room_bookings`).
- **Monitor-Board (`display.php`):** Kiosk-/Flur-/Lehrerzimmer-Ansicht mit automatischer Folienrotation (`split`) oder Gesamtübersicht (`grid`), Zielgruppenfilter (`all`, `public`, `teachers`) und anstehenden Terminen.
- **Barrierefreiheit & Kennzahlen (`portal_insights.php`):** Session-basierte Anzeigeoptionen (größere Schrift, stärkerer Kontrast, Bewegungsreduktion), aggregierte Kennzahlen (`dashboard.view`) und Audit-Protokoll (`audit.view`).

## Ersteinrichtung & Datenbank
1. Webserver mit PHP 8.1+ (PDO MySQL) und MariaDB/MySQL bereitstellen.
2. Beim ersten Aufruf einer Seite startet automatisch die Ersteinrichtung (`ensureMosaicConfiguredOrRenderSetup()`). Alternativ können Umgebungsvariablen (`MOSAIC_DB_HOST`, `MOSAIC_DB_NAME`, `MOSAIC_DB_USER`, `MOSAIC_DB_PASS`) gesetzt werden.
3. Nach Eingabe der Datenbankdaten und des ersten Admin-Accounts werden die Tabellen sowie Schema-Migrationen bis Version **4** automatisch angelegt.