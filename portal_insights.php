<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicStartSession();

if (!ensureMosaicConfiguredOrRenderSetup()) {
    exit;
}

function ph(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function pCsrfToken(): string
{
    if (empty($_SESSION['p_csrf_token'])) {
        $_SESSION['p_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['p_csrf_token'];
}

function verifyPCsrf(): bool
{
    $token = $_POST['csrf_token'] ?? '';
    return is_string($token) && hash_equals(pCsrfToken(), $token);
}

$db = mosaicDb();
$savedAppVersion = mosaicSyncAppVersion($db, MOSAIC_APP_VERSION);
$notices = [];
$errors = [];

$a11y = $_SESSION['mosaic_a11y'] ?? [
    'large_text' => false,
    'high_contrast' => false,
    'reduced_motion' => false,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_a11y') {
    if (!verifyPCsrf()) {
        $errors[] = 'Sicherheitstoken ungültig. Bitte Seite neu laden.';
    } else {
        $a11y = [
            'large_text' => !empty($_POST['large_text']),
            'high_contrast' => !empty($_POST['high_contrast']),
            'reduced_motion' => !empty($_POST['reduced_motion']),
        ];
        $_SESSION['mosaic_a11y'] = $a11y;
        $notices[] = 'Barrierefreiheits-Einstellungen für deine Sitzung gespeichert.';
    }
}

$actor = (string) ($_SESSION['mosaic_db_user'] ?? $_SESSION['mosaic_hub_user'] ?? '');
$canAudit = $actor !== '' && mosaicHasPermission($db, $actor, 'audit.view');
$canInsights = $actor !== '' && mosaicHasPermission($db, $actor, 'dashboard.view');

$metrics = [
    'events' => (int) $db->query("SELECT COUNT(*) FROM `mosaic_events`")->fetchColumn(),
    'students' => (int) $db->query("SELECT COUNT(*) FROM `mosaic_students` WHERE `active` = 1")->fetchColumn(),
    'classbook' => (int) $db->query("SELECT COUNT(*) FROM `mosaic_classbook_entries`")->fetchColumn(),
    'tasks_open' => (int) $db->query("SELECT COUNT(*) FROM `mosaic_tasks` WHERE `status` != 'done'")->fetchColumn(),
    'support_open' => (int) $db->query("SELECT COUNT(*) FROM `mosaic_support_requests` WHERE `status` != 'closed'")->fetchColumn(),
    'rooms' => (int) $db->query("SELECT COUNT(*) FROM `mosaic_rooms` WHERE `active` = 1")->fetchColumn(),
];

$auditLogs = $canAudit
    ? $db->query("SELECT * FROM `mosaic_audit_logs` ORDER BY `id` DESC LIMIT 40")->fetchAll()
    : [];

$bodyClasses = [];
if (!empty($a11y['large_text'])) {
    $bodyClasses[] = 'a11y-large-text';
}
if (!empty($a11y['high_contrast'])) {
    $bodyClasses[] = 'a11y-high-contrast';
}
if (!empty($a11y['reduced_motion'])) {
    $bodyClasses[] = 'a11y-reduced-motion';
}
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Mosaic (v<?= ph($savedAppVersion) ?>) – Barrierefreiheit, Kennzahlen &amp; Audit-Log</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    body.a11y-large-text { font-size: 1.12rem; }
    body.a11y-high-contrast .surface,
    body.a11y-high-contrast .event-card {
      background: #ffffff;
      color: #0b090d;
      border: 2px solid #0b090d;
    }
    body.a11y-reduced-motion *,
    body.a11y-reduced-motion *::before,
    body.a11y-reduced-motion *::after {
      animation: none !important;
      transition: none !important;
    }
    .p-alert { padding: 12px 14px; border-radius: 12px; margin-top: 14px; font-weight: 600; }
    .p-alert--ok { background: #eaf7ef; color: #165b33; border: 1px solid #b7e4c7; }
    .p-alert--err { background: #fdecec; color: #8c1c23; border: 1px solid #f5c2c7; }
  </style>
</head>
<body class="<?= ph(implode(' ', $bodyClasses)) ?>">
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="index.php">
      <span class="brand-mark" aria-hidden="true">M</span>
      <span>
        Mosaic Kennzahlen &amp; A11y <span class="version-pill">v<?= ph($savedAppVersion) ?></span>
        <span class="brand-sub">Barrierefreiheit, Auswertungen &amp; Protokoll</span>
      </span>
    </a>
    <nav aria-label="Navigation">
      <ul class="nav-list">
        <li><a href="index.php">Startseite</a></li>
        <li><a href="mosaic_hub.php">Mosaic Hub</a></li>
        <li><a href="student_parent.php">Schüler &amp; Eltern</a></li>
        <li><a href="teachers.php">Lehrer-Portal</a></li>
        <li><a class="nav-pill" href="admin.php">Team-Studio</a></li>
      </ul>
    </nav>
  </div>
</header>

<main class="container" style="padding-bottom:56px;">
  <?php foreach ($notices as $n): ?>
    <div class="p-alert p-alert--ok"><?= ph($n) ?></div>
  <?php endforeach; ?>
  <?php foreach ($errors as $e): ?>
    <div class="p-alert p-alert--err"><?= ph($e) ?></div>
  <?php endforeach; ?>

  <div class="grid-2" style="margin-top:20px;">
    <section class="surface">
      <h1 style="margin:0 0 8px; font-size:1.25rem; color:var(--mosaic-plum);">Barrierefreiheit (Sitzung)</h1>
      <p style="margin:0 0 14px; color:var(--mosaic-muted); font-size:0.92rem;">
        Passe Darstellung und Bewegungseffekte für deinen aktuellen Browser an.
      </p>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= ph(pCsrfToken()) ?>">
        <input type="hidden" name="action" value="save_a11y">
        <label style="display:flex; align-items:center; gap:8px; margin-bottom:10px; font-weight:600;">
          <input type="checkbox" name="large_text" <?= !empty($a11y['large_text']) ? 'checked' : '' ?>>
          Größere Schrift verwenden
        </label>
        <label style="display:flex; align-items:center; gap:8px; margin-bottom:10px; font-weight:600;">
          <input type="checkbox" name="high_contrast" <?= !empty($a11y['high_contrast']) ? 'checked' : '' ?>>
          Hoher Kontrast
        </label>
        <label style="display:flex; align-items:center; gap:8px; margin-bottom:16px; font-weight:600;">
          <input type="checkbox" name="reduced_motion" <?= !empty($a11y['reduced_motion']) ? 'checked' : '' ?>>
          Bewegungen reduzieren
        </label>
        <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Darstellung speichern</button>
      </form>
    </section>

    <section class="surface">
      <h2 style="margin:0 0 8px; font-size:1.25rem; color:var(--mosaic-plum);">Kennzahlen (Safe Space · v<?= ph($savedAppVersion) ?>)</h2>
      <?php if (!$canInsights): ?>
        <p style="margin:0; color:var(--mosaic-muted); font-size:0.92rem;">
          Detaillierte Kennzahlen sind für angemeldete Team- oder Lehrkraft-Accounts mit der Berechtigung <code>dashboard.view</code> freigeschaltet.
        </p>
      <?php else: ?>
        <div class="grid-3">
          <div>
            <div style="font-size:0.82rem; color:var(--mosaic-muted);">Termine</div>
            <div style="font-size:1.6rem; font-weight:800; color:var(--mosaic-wine);"><?= (int) $metrics['events'] ?></div>
          </div>
          <div>
            <div style="font-size:0.82rem; color:var(--mosaic-muted);">Aktive Profile</div>
            <div style="font-size:1.6rem; font-weight:800; color:var(--mosaic-wine);"><?= (int) $metrics['students'] ?></div>
          </div>
          <div>
            <div style="font-size:0.82rem; color:var(--mosaic-muted);">Klassenbuch</div>
            <div style="font-size:1.6rem; font-weight:800; color:var(--mosaic-wine);"><?= (int) $metrics['classbook'] ?></div>
          </div>
          <div>
            <div style="font-size:0.82rem; color:var(--mosaic-muted);">Offene Aufgaben</div>
            <div style="font-size:1.6rem; font-weight:800; color:var(--mosaic-wine);"><?= (int) $metrics['tasks_open'] ?></div>
          </div>
          <div>
            <div style="font-size:0.82rem; color:var(--mosaic-muted);">Offene Anfragen</div>
            <div style="font-size:1.6rem; font-weight:800; color:var(--mosaic-wine);"><?= (int) $metrics['support_open'] ?></div>
          </div>
          <div>
            <div style="font-size:0.82rem; color:var(--mosaic-muted);">Aktive Räume</div>
            <div style="font-size:1.6rem; font-weight:800; color:var(--mosaic-wine);"><?= (int) $metrics['rooms'] ?></div>
          </div>
        </div>
      <?php endif; ?>
    </section>
  </div>

  <?php if ($canAudit): ?>
    <section class="surface" style="margin-top:20px;">
      <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Audit-Protokoll (letzte 40 Aktionen)</h2>
      <?php if (empty($auditLogs)): ?>
        <p style="margin:0; color:var(--mosaic-muted);">Noch keine Protokolleinträge vorhanden.</p>
      <?php else: ?>
        <?php foreach ($auditLogs as $log): ?>
          <div class="event-card">
            <div class="event-top">
              <span class="tag"><?= ph((string) $log['action_key']) ?></span>
              <small style="color:var(--mosaic-muted);"><?= ph((string) $log['created_at']) ?></small>
            </div>
            <div style="font-size:0.9rem;">
              <strong><?= ph((string) $log['actor_user']) ?></strong>
              <?php if ((string) $log['target_type'] !== '' || (string) $log['target_id'] !== ''): ?>
                · <?= ph((string) $log['target_type']) ?> <?= ph((string) $log['target_id']) ?>
              <?php endif; ?>
            </div>
            <?php if ((string) $log['details'] !== ''): ?>
              <div style="font-size:0.86rem; color:var(--mosaic-muted); margin-top:2px;"><?= ph((string) $log['details']) ?></div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</main>
<?= mosaicRenderAutoSyncScript('api_sync.php', 15000, true) ?>
</body>
</html>