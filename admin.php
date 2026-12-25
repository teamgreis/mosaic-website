<?php
declare(strict_types=1);

$dataDir = __DIR__ . '/data';
$dataFile = $dataDir . '/content.json';

$data = [
    'announcement' => [
        'enabled' => false,
        'title' => '',
        'text' => '',
        'level' => 'info',
    ],
    'events' => [],
];

if (is_readable($dataFile)) {
    $raw = file_get_contents($dataFile);
    $decoded = json_decode((string)$raw, true);
    if (is_array($decoded)) {
        if (isset($decoded['announcement']) && is_array($decoded['announcement'])) {
            $data['announcement'] = array_merge($data['announcement'], $decoded['announcement']);
        }
        if (isset($decoded['events']) && is_array($decoded['events'])) {
            $data['events'] = $decoded['events'];
        }
    }
}

$message = '';
$error = '';

function save_mosaic_data(string $dir, string $file, array $payload, string &$err): bool
{
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        $err = 'Das Verzeichnis data/ konnte nicht angelegt werden. Bitte Berechtigungen prüfen.';
        return false;
    }
    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if ($json === false || file_put_contents($file, $json . PHP_EOL, LOCK_EX) === false) {
        $err = 'Die Daten konnten nicht in data/content.json gespeichert werden. Bitte Schreibrechte des Webserver-Nutzers prüfen.';
        return false;
    }
    return true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_announcement') {
        $enabled = isset($_POST['announcement_enabled']);
        $title = trim((string)($_POST['announcement_title'] ?? ''));
        $text = trim((string)($_POST['announcement_text'] ?? ''));
        $level = (string)($_POST['announcement_level'] ?? 'info');
        if (!in_array($level, ['info', 'positive', 'urgent'], true)) {
            $level = 'info';
        }

        $data['announcement'] = [
            'enabled' => $enabled,
            'title' => $title,
            'text' => $text,
            'level' => $level,
        ];

        if (save_mosaic_data($dataDir, $dataFile, $data, $error)) {
            $message = 'Sonderankündigung gespeichert.';
        }
    } elseif ($action === 'add_event') {
        $title = trim((string)($_POST['event_title'] ?? ''));
        $date = trim((string)($_POST['event_date'] ?? ''));
        $time = trim((string)($_POST['event_time'] ?? ''));
        $place = trim((string)($_POST['event_place'] ?? ''));
        $participation = trim((string)($_POST['event_participation'] ?? ''));
        $description = trim((string)($_POST['event_description'] ?? ''));

        if ($title === '') {
            $error = 'Bitte einen Titel für den Termin oder die Aktivität angeben.';
        } else {
            $data['events'][] = [
                'id' => bin2hex(random_bytes(6)),
                'title' => $title,
                'date' => $date,
                'time' => $time,
                'place' => $place,
                'participation' => $participation,
                'description' => $description,
            ];
            if (save_mosaic_data($dataDir, $dataFile, $data, $error)) {
                $message = 'Termin / Aktivität hinzugefügt.';
            }
        }
    } elseif ($action === 'delete_event') {
        $deleteId = (string)($_POST['event_id'] ?? '');
        $data['events'] = array_values(array_filter(
            $data['events'],
            static fn($item): bool => is_array($item) && (($item['id'] ?? '') !== $deleteId)
        ));
        if (save_mosaic_data($dataDir, $dataFile, $data, $error)) {
            $message = 'Termin / Aktivität entfernt.';
        }
    }
}

function e(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function has_icon_file(): bool
{
    $p = __DIR__ . '/assets/mosaic-icon.png';
    return is_file($p) && is_readable($p);
}

$ann = $data['announcement'];
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Team-Admin | Mosaic</title>
  <?php if (has_icon_file()): ?>
    <link rel="icon" type="image/png" href="assets/mosaic-icon.png">
  <?php endif; ?>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
  <header class="site-header">
    <div class="container header-inner">
      <a class="brand" href="index.php">
        <?php if (has_icon_file()): ?>
          <img class="brand-icon" src="assets/mosaic-icon.png" alt="Mosaic Symbol" width="34" height="34">
        <?php endif; ?>
        <span>Mosaic – Team-Admin</span>
      </a>
      <nav class="nav" aria-label="Admin-Navigation">
        <a href="index.php">Zur Website</a>
        <a href="#ankuedigung">Sonderankündigung</a>
        <a href="#termine">Termine &amp; Aktivitäten</a>
      </nav>
    </div>
  </header>

  <main class="admin-wrap">
    <div class="container">
      <div class="section-header">
        <h1>Verwaltung für Projektleitung &amp; Team</h1>
        <p>
          Hier könnt ihr Sonderankündigungen sowie bestätigte Termine oder Workshops für die Mosaic-Seite pflegen.
          Schützt <code>admin.php</code> über YunoHost (z. B. Permission/SSO), damit nur berechtigte Teammitglieder Zugriff haben.
        </p>
      </div>

      <?php if ($message !== ''): ?>
        <div class="notice-ok" role="status"><?= e($message) ?></div>
      <?php endif; ?>
      <?php if ($error !== ''): ?>
        <div class="notice-err" role="alert"><?= e($error) ?></div>
      <?php endif; ?>

      <div class="grid-2">
        <!-- Sonderankündigung -->
        <section id="ankuedigung" class="card">
          <h2>Sonderankündigung</h2>
          <form method="post">
            <input type="hidden" name="action" value="save_announcement">

            <div class="checkbox-row">
              <input id="announcement_enabled" type="checkbox" name="announcement_enabled" <?= !empty($ann['enabled']) ? 'checked' : '' ?>>
              <label for="announcement_enabled" style="margin: 0;">Sonderankündigung auf der Startseite anzeigen</label>
            </div>

            <div class="form-group">
              <label for="announcement_level">Art des Hinweises</label>
              <select id="announcement_level" name="announcement_level">
                <option value="info" <?= (($ann['level'] ?? 'info') === 'info') ? 'selected' : '' ?>>Allgemeiner Hinweis</option>
                <option value="positive" <?= (($ann['level'] ?? '') === 'positive') ? 'selected' : '' ?>>Neuigkeit</option>
                <option value="urgent" <?= (($ann['level'] ?? '') === 'urgent') ? 'selected' : '' ?>>Wichtige Ankündigung</option>
              </select>
            </div>

            <div class="form-group">
              <label for="announcement_title">Überschrift</label>
              <input id="announcement_title" type="text" name="announcement_title" value="<?= e((string)($ann['title'] ?? '')) ?>" placeholder="z. B. Hinweis zum nächsten Treffen">
            </div>

            <div class="form-group">
              <label for="announcement_text">Text</label>
              <textarea id="announcement_text" name="announcement_text" rows="4" placeholder="Kurze, klare Information für Besucher..."><?= e((string)($ann['text'] ?? '')) ?></textarea>
            </div>

            <button class="btn btn-primary" type="submit">Ankündigung speichern</button>
          </form>
        </section>

        <!-- Neuer Termin / Aktivität -->
        <section id="termine" class="card">
          <h2>Neuen Termin / Workshop eintragen</h2>
          <form method="post">
            <input type="hidden" name="action" value="add_event">

            <div class="form-group">
              <label for="event_title">Titel *</label>
              <input id="event_title" type="text" name="event_title" required placeholder="z. B. Kreativ-Workshop">
            </div>

            <div class="form-group">
              <label for="event_date">Datum</label>
              <input id="event_date" type="text" name="event_date" placeholder="nur eintragen, wenn feststehend">
            </div>

            <div class="form-group">
              <label for="event_time">Uhrzeit / Pause</label>
              <input id="event_time" type="text" name="event_time" placeholder="z. B. 2. Pause oder feste Uhrzeit">
            </div>

            <div class="form-group">
              <label for="event_place">Ort</label>
              <input id="event_place" type="text" name="event_place" placeholder="z. B. Raum 106">
            </div>

            <div class="form-group">
              <label for="event_participation">Teilnahmeinformationen (optional)</label>
              <input id="event_participation" type="text" name="event_participation" placeholder="z. B. Freiwillig, ohne Anmeldung">
            </div>

            <div class="form-group">
              <label for="event_description">Beschreibung</label>
              <textarea id="event_description" name="event_description" rows="3" placeholder="Was erwartet die Teilnehmenden?"></textarea>
            </div>

            <button class="btn btn-primary" type="submit">Termin hinzufügen</button>
          </form>
        </section>
      </div>

      <!-- Bestehende Termine -->
      <section class="card" style="margin-top: 22px;">
        <h2>Aktuell eingetragene Termine &amp; Aktivitäten</h2>
        <?php if (empty($data['events'])): ?>
          <p style="margin: 0; color: var(--text-muted);">Noch keine Termine eingetragen.</p>
        <?php else: ?>
          <?php foreach ($data['events'] as $ev): ?>
            <?php if (!is_array($ev)) continue; ?>
            <div class="event-admin-item">
              <div>
                <strong><?= e((string)($ev['title'] ?? 'Termin')) ?></strong><br>
                <span style="color: var(--text-soft); font-size: 0.9rem;">
                  <?= e(implode(' · ', array_filter([
                      trim((string)($ev['date'] ?? '')),
                      trim((string)($ev['time'] ?? '')),
                      trim((string)($ev['place'] ?? '')),
                  ]))) ?>
                </span>
                <?php if (trim((string)($ev['description'] ?? '')) !== ''): ?>
                  <p style="margin: 6px 0 0 0; color: var(--text-muted);"><?= nl2br(e((string)$ev['description'])) ?></p>
                <?php endif; ?>
                <?php if (trim((string)($ev['participation'] ?? '')) !== ''): ?>
                  <p style="margin: 6px 0 0 0; color: var(--text-soft); font-size: 0.88rem;">Teilnahme: <?= e((string)$ev['participation']) ?></p>
                <?php endif; ?>
              </div>
              <form method="post" onsubmit="return confirm('Diesen Eintrag wirklich löschen?');">
                <input type="hidden" name="action" value="delete_event">
                <input type="hidden" name="event_id" value="<?= e((string)($ev['id'] ?? '')) ?>">
                <button class="btn-danger" type="submit">Löschen</button>
              </form>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>
    </div>
  </main>
</body>
</html>