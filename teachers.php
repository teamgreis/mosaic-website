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

function th(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function tCsrfToken(): string
{
    if (empty($_SESSION['teacher_csrf_token'])) {
        $_SESSION['teacher_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['teacher_csrf_token'];
}

function verifyTeacherCsrf(): bool
{
    $token = $_POST['csrf_token'] ?? '';
    return is_string($token) && hash_equals(tCsrfToken(), $token);
}

$db = mosaicDb();
$notices = [];
$errors = [];

if (isset($_GET['logout'])) {
    unset($_SESSION['mosaic_teacher_user']);
    header('Location: teachers.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'teacher_login') {
    if (!verifyTeacherCsrf()) {
        $errors[] = 'Sicherheitstoken ungültig. Bitte Seite neu laden.';
    } else {
        $u = strtolower(trim((string) ($_POST['username'] ?? '')));
        $p = (string) ($_POST['password'] ?? '');

        if (!verifyDbCredentials($u, $p)) {
            $errors[] = 'Benutzername oder Passwort ungültig.';
        } else {
            $roleStmt = $db->prepare("SELECT `role` FROM `mosaic_users` WHERE LOWER(`username`) = :u AND `active` = 1 LIMIT 1");
            $roleStmt->execute([':u' => $u]);
            $role = strtolower((string) ($roleStmt->fetchColumn() ?? ''));

            if (!in_array($role, ['teacher', 'admin'], true)) {
                $errors[] = 'Dieser Account ist nicht für das Lehrer-Portal freigeschaltet.';
            } else {
                session_regenerate_id(true);
                $_SESSION['mosaic_teacher_user'] = $u;
                header('Location: teachers.php');
                exit;
            }
        }
    }
}

$teacherUser = $_SESSION['mosaic_teacher_user'] ?? null;

if ($teacherUser !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyTeacherCsrf()) {
        $errors[] = 'Sicherheitstoken abgelaufen.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        try {
            if ($action === 'add_duty') {
                $person = trim((string) ($_POST['person_name'] ?? ''));
                $dutyDate = trim((string) ($_POST['duty_date'] ?? date('Y-m-d')));
                if ($person === '' || $dutyDate === '') {
                    $errors[] = 'Bitte Datum und Name angeben.';
                } else {
                    $stmt = $db->prepare(
                        "INSERT INTO `mosaic_break_duty` (`id`, `duty_date`, `break_slot`, `person_name`, `person_role`, `room_or_area`, `notes`)
                         VALUES (:id, :d, :slot, :name, :role, :room, :notes)"
                    );
                    $stmt->execute([
                        ':id' => 'brk_' . bin2hex(random_bytes(5)),
                        ':d' => $dutyDate,
                        ':slot' => trim((string) ($_POST['break_slot'] ?? '1. Pause')) ?: '1. Pause',
                        ':name' => $person,
                        ':role' => trim((string) ($_POST['person_role'] ?? 'Lehrkraft')) ?: 'Lehrkraft',
                        ':room' => trim((string) ($_POST['room_or_area'] ?? 'Mosaic-Raum')) ?: 'Mosaic-Raum',
                        ':notes' => trim((string) ($_POST['notes'] ?? '')),
                    ]);
                    $notices[] = 'Pausen-Eintrag gespeichert.';
                }
            } elseif ($action === 'delete_duty') {
                $stmt = $db->prepare("DELETE FROM `mosaic_break_duty` WHERE `id` = :id");
                $stmt->execute([':id' => (string) ($_POST['duty_id'] ?? '')]);
                $notices[] = 'Pausen-Eintrag entfernt.';
            }
        } catch (Throwable $ex) {
            $errors[] = 'Fehler beim Speichern: ' . $ex->getMessage();
        }
    }
}

$duties = $teacherUser !== null
    ? $db->query("SELECT * FROM `mosaic_break_duty` ORDER BY `duty_date` DESC, `break_slot` ASC, `person_name` ASC")->fetchAll()
    : [];
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Mosaic – Lehrer-Portal</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .teacher-head {
      background: linear-gradient(135deg, var(--mosaic-plum), var(--mosaic-wine));
      color: #fff;
      padding: 18px 0;
    }
    .t-field { margin-bottom: 13px; }
    .t-field label { display: block; font-weight: 600; font-size: 0.9rem; margin-bottom: 5px; }
    .t-field input, .t-field select, .t-field textarea {
      width: 100%; padding: 10px 12px; border: 1px solid #d5c7d0;
      border-radius: 10px; font-family: inherit; font-size: 0.95rem; background: #fff;
    }
    .t-msg { padding: 12px 15px; border-radius: 12px; margin-top: 16px; font-weight: 600; }
    .t-msg--ok { background: #eaf7ef; color: #165b33; border: 1px solid #b7e4c7; }
    .t-msg--err { background: #fdecec; color: #8c1c23; border: 1px solid #f5c2c7; }
    .duty-card {
      display: flex; justify-content: space-between; align-items: flex-start; gap: 12px;
      padding: 14px; border: 1px solid var(--mosaic-line); border-radius: 12px;
      background: #fff; margin-bottom: 10px;
    }
  </style>
</head>
<body>
<header class="teacher-head">
  <div class="container header-inner" style="min-height:auto;">
    <div>
      <strong>Mosaic Lehrer-Portal</strong>
      <span class="brand-sub" style="color:rgba(255,255,255,0.85);">Pausenbesetzung &amp; Hinweise für Lehrkräfte</span>
    </div>
    <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
      <a class="btn btn-outline-light" style="padding:7px 12px; font-size:0.86rem;" href="index.php">Startseite</a>
      <?php if ($teacherUser !== null): ?>
        <span class="btn btn-outline-light" style="padding:7px 12px; font-size:0.86rem;"><?= th((string) $teacherUser) ?></span>
        <a class="btn btn-outline-light" style="padding:7px 12px; font-size:0.86rem;" href="teachers.php?logout=1">Logout</a>
      <?php endif; ?>
    </div>
  </div>
</header>

<main class="container" style="padding-bottom:56px;">
  <?php foreach ($notices as $n): ?>
    <div class="t-msg t-msg--ok"><?= th($n) ?></div>
  <?php endforeach; ?>
  <?php foreach ($errors as $e): ?>
    <div class="t-msg t-msg--err"><?= th($e) ?></div>
  <?php endforeach; ?>

  <?php if ($teacherUser === null): ?>
    <div class="surface" style="max-width:420px; margin:40px auto;">
      <h1 style="margin:0 0 6px; font-size:1.35rem; color:var(--mosaic-plum);">Lehrer-Login</h1>
      <p style="margin:0 0 16px; color:var(--mosaic-muted); font-size:0.92rem;">
        Eigener Zugang für Lehrkräfte zum Pausenplan.
      </p>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
        <input type="hidden" name="action" value="teacher_login">
        <div class="t-field">
          <label for="tu">Benutzername</label>
          <input id="tu" name="username" type="text" required autocomplete="username" autofocus>
        </div>
        <div class="t-field">
          <label for="tp">Passwort</label>
          <input id="tp" name="password" type="password" required autocomplete="current-password">
        </div>
        <button class="btn" style="width:100%; justify-content:center; background:var(--mosaic-wine); color:#fff;" type="submit">
          Im Lehrer-Portal anmelden
        </button>
      </form>
    </div>
  <?php else: ?>
    <div class="grid-2" style="margin-top:24px;">
      <div class="surface">
        <h1 style="margin:0 0 12px; font-size:1.25rem; color:var(--mosaic-plum);">Pausen-Teilnahme eintragen</h1>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
          <input type="hidden" name="action" value="add_duty">

          <div class="t-field">
            <label for="dd">Datum *</label>
            <input id="dd" name="duty_date" type="date" required value="<?= th(date('Y-m-d')) ?>">
          </div>
          <div class="t-field">
            <label for="bs">Pause / Zeitfenster</label>
            <select id="bs" name="break_slot">
              <option value="1. Pause">1. Pause</option>
              <option value="2. Pause">2. Pause</option>
              <option value="Mittagspause">Mittagspause</option>
              <option value="Nachmittag">Nachmittag</option>
            </select>
          </div>
          <div class="t-field">
            <label for="pn">Name *</label>
            <input id="pn" name="person_name" type="text" required placeholder="z. B. Frau Weber">
          </div>
          <div class="t-field">
            <label for="pr">Rolle</label>
            <select id="pr" name="person_role">
              <option value="Lehrkraft">Lehrkraft</option>
              <option value="Beratung">Beratung</option>
            </select>
          </div>
          <div class="t-field">
            <label for="ra">Raum / Bereich</label>
            <input id="ra" name="room_or_area" type="text" value="Mosaic-Raum">
          </div>
          <div class="t-field">
            <label for="nt">Hinweis</label>
            <textarea id="nt" name="notes" rows="3"></textarea>
          </div>
          <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Eintrag speichern</button>
        </form>
      </div>

      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Aktueller Pausenplan</h2>
        <?php if (empty($duties)): ?>
          <p style="margin:0; color:var(--mosaic-muted);">Noch keine Einträge vorhanden.</p>
        <?php else: ?>
          <?php foreach ($duties as $d): ?>
            <div class="duty-card">
              <div>
                <span class="tag"><?= th((string) $d['break_slot']) ?></span>
                <strong style="margin-left:6px;"><?= th((string) $d['person_name']) ?></strong>
                <div style="font-size:0.86rem; color:var(--mosaic-muted); margin-top:4px;">
                  <?= th((string) $d['duty_date']) ?> · <?= th((string) $d['person_role']) ?> · <?= th((string) $d['room_or_area']) ?>
                </div>
                <?php if ((string) $d['notes'] !== ''): ?>
                  <div style="font-size:0.9rem; margin-top:6px;"><?= th((string) $d['notes']) ?></div>
                <?php endif; ?>
              </div>
              <form method="post">
                <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
                <input type="hidden" name="action" value="delete_duty">
                <input type="hidden" name="duty_id" value="<?= th((string) $d['id']) ?>">
                <button class="btn" style="padding:6px 10px; font-size:0.82rem; background:#fff1f2; color:#9f1239; border-color:#fecdd3;" type="submit">Löschen</button>
              </form>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>
</main>
</body>
</html>