<?php
declare(strict_types=1);

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
]);
session_start();

require_once __DIR__ . '/db_config.php';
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
        $notices[] = 'Darstellungs- und Barrierefreiheitseinstellungen gespeichert.';
    }
}

$activeAccount = (string) (
    $_SESSION['mosaic_db_user']
    ?? $_SESSION['mosaic_teacher_user']
    ?? $_SESSION['mosaic_sp_user']
    ?? $_SESSION['mosaic_hub_user']
    ?? ''
);

$canViewStats = $activeAccount !== '' && mosaicHasPermission($db, $activeAccount, 'dashboard.view');
$canViewAudit = $activeAccount !== '' && mosaicHasPermission($db, $activeAccount, 'audit.view');

// Anonymisierte / aggregierte Kennzahlen ohne personenbezogene Profile
$stats = [
    'events_total' => 0,
    'tasks_open' => 0,
    'tasks_in_progress' => 0,
    'tasks_done' => 0,
    'room_bookings_total' => 0,
    'resources_published' => 0,
];
$auditRows = [];
$schemaVersion = mosaicGetSchemaVersion($db);

if ($canViewStats) {
    $stats['events_total'] = (int) $db->query("SELECT COUNT(*) FROM `mosaic_events`")->fetchColumn();
    $stats['tasks_open'] = (int) $db->query("SELECT COUNT(*) FROM `mosaic_tasks` WHERE `status` = 'open'")->fetchColumn();
    $stats['tasks_in_progress'] = (int) $db->query("SELECT COUNT(*) FROM `mosaic_tasks` WHERE `status` = 'in_progress'")->fetchColumn();
    $stats['tasks_done'] = (int) $db->query("SELECT COUNT(*) FROM `mosaic_tasks` WHERE `status` = 'done'")->fetchColumn();
    $stats['room_bookings_total'] = (int) $db->query("SELECT COUNT(*) FROM `mosaic_room_bookings`")->fetchColumn();
    $stats['resources_published'] = (int) $db->query("SELECT COUNT(*) FROM `mosaic_resources` WHERE `published` = 1")->fetchColumn();
}

if ($canViewAudit) {
    $auditRows = $db->query(
        "SELECT `id`, `actor_user`, `action_key`, `target_type`, `target_id`, `details`, `created_at`
         FROM `mosaic_audit_logs`
         ORDER BY `created_at` DESC, `id` DESC
         LIMIT 30"
    )->fetchAll();
}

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
  <title>Mosaic – Barrierefreiheit, Kennzahlen &amp; Systemstatus</title>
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
      scroll-behavior: auto !important;
    }
    .p-alert { padding: 12px 14px; border-radius: 12px; margin-top: 14px; font-weight: 600; }
    .p-alert--ok { background: #eaf7ef; color: #165b33; border: 1px solid #b7e4c7; }
    .p-alert--err { background: #fdecec; color: #8c1c23; border: 1px solid #f5c2c7; }
    .stat-num { font-size: 1.8rem; font-weight: 800; color: var(--mosaic-wine); line-height: 1.1; }
    .stat-lbl { font-size: 0.86rem; color: var(--mosaic-muted); margin-top: 4px; }
  </style>
</head>
<body class="<?= ph(implode(' ', $bodyClasses)) ?>">
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="index.php">
      <span class="brand-mark" aria-hidden="true">M</span>
      <span>
        Mosaic Kompass
        <span class="brand-sub">Barrierefreiheit, Kennzahlen &amp; Protokolle</span>
      </span>
    </a>
    <nav aria-label="Navigation">
      <ul class="nav-list">
        <li><a href="index.php">Startseite</a></li>
        <li><a href="student_parent.php">Schüler &amp; Eltern</a></li>
        <li><a href="teachers.php">Lehrer-Portal</a></li>
        <li><a href="mosaic_hub.php">Hub</a></li>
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

  <section class="section">
    <div class="section-head">
      <h2>Barrierefreiheit &amp; Anzeige</h2>
      <p>Passe Schriftgröße, Kontrast und Bewegungsreduktion für dein Gerät an.</p>
    </div>

    <div class="surface">
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= ph(pCsrfToken()) ?>">
        <input type="hidden" name="action" value="save_a11y">

        <div class="grid-3">
          <label style="display:flex; align-items:center; gap:8px; font-weight:600;">
            <input type="checkbox" name="large_text" <?= !empty($a11y['large_text']) ? 'checked' : '' ?>>
            Größere Schrift
          </label>
          <label style="display:flex; align-items:center; gap:8px; font-weight:600;">
            <input type="checkbox" name="high_contrast" <?= !empty($a11y['high_contrast']) ? 'checked' : '' ?>>
            Stärkerer Kontrast
          </label>
          <label style="display:flex; align-items:center; gap:8px; font-weight:600;">
            <input type="checkbox" name="reduced_motion" <?= !empty($a11y['reduced_motion']) ? 'checked' : '' ?>>
            Bewegungen reduzieren
          </label>
        </div>

        <div style="margin-top:16px;">
          <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Ansicht speichern</button>
        </div>
      </form>
    </div>
  </section>

  <section class="section">
    <div class="section-head">
      <h2>Anonymisierte Kennzahlen &amp; Systemstatus</h2>
      <p>Aggregierte Werte ohne personenbezogene Einzelprofile (Schema-Version <?= (int) $schemaVersion ?>).</p>
    </div>

    <?php if (!$canViewStats): ?>
      <div class="surface">
        <p style="margin:0; color:var(--mosaic-muted);">
          Bitte melde dich mit einem berechtigten Account (z. B. Team, Admin oder Lehrkraft) an, um aggregierte Kennzahlen einzusehen.
        </p>
      </div>
    <?php else: ?>
      <div class="grid-3">
        <div class="surface">
          <div class="stat-num"><?= (int) $stats['events_total'] ?></div>
          <div class="stat-lbl">Kalendertermine gesamt</div>
        </div>
        <div class="surface">
          <div class="stat-num"><?= (int) $stats['tasks_open'] ?> / <?= (int) $stats['tasks_in_progress'] ?> / <?= (int) $stats['tasks_done'] ?></div>
          <div class="stat-lbl">Aufgaben (offen / in Arbeit / erledigt)</div>
        </div>
        <div class="surface">
          <div class="stat-num"><?= (int) $stats['room_bookings_total'] ?> / <?= (int) $stats['resources_published'] ?></div>
          <div class="stat-lbl">Raumbuchungen / veröffentlichte Ressourcen</div>
        </div>
      </div>
    <?php endif; ?>
  </section>

  <?php if ($canViewAudit): ?>
    <section class="section">
      <div class="section-head">
        <h2>Audit-Protokoll (letzte 30 Einträge)</h2>
        <p>Nachvollziehbare Protokollierung administrativer und sicherheitsrelevanter Aktionen.</p>
      </div>

      <div class="surface">
        <?php if (empty($auditRows)): ?>
          <p style="margin:0; color:var(--mosaic-muted);">Noch keine Audit-Einträge vorhanden.</p>
        <?php else: ?>
          <?php foreach ($auditRows as $ar): ?>
            <div class="event-card">
              <div class="event-top">
                <span class="tag"><?= ph((string) $ar['action_key']) ?></span>
                <small style="color:var(--mosaic-muted);"><?= ph((string) $ar['created_at']) ?></small>
              </div>
              <div>
                <strong><?= ph((string) $ar['actor_user']) ?></strong>
                <?php if ((string) $ar['target_type'] !== '' || (string) $ar['target_id'] !== ''): ?>
                  · <span><?= ph((string) $ar['target_type']) ?> <?= ph((string) $ar['target_id']) ?></span>
                <?php endif; ?>
              </div>
              <?php if ((string) $ar['details'] !== ''): ?>
                <div style="font-size:0.88rem; color:var(--mosaic-muted); margin-top:4px;"><?= ph((string) $ar['details']) ?></div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>
  <?php endif; ?>
</main>
</body>
</html>