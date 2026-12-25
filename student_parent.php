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

function sph(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function spCsrfToken(): string
{
    if (empty($_SESSION['sp_csrf_token'])) {
        $_SESSION['sp_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['sp_csrf_token'];
}

function verifySpCsrf(): bool
{
    $token = $_POST['csrf_token'] ?? '';
    return is_string($token) && hash_equals(spCsrfToken(), $token);
}

$db = mosaicDb();
$errors = [];

if (isset($_GET['logout'])) {
    unset($_SESSION['mosaic_sp_user'], $_SESSION['mosaic_sp_role']);
    header('Location: student_parent.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sp_login') {
    if (!verifySpCsrf()) {
        $errors[] = 'Sicherheitstoken ungültig. Bitte Seite neu laden.';
    } else {
        $u = strtolower(trim((string) ($_POST['username'] ?? '')));
        $p = (string) ($_POST['password'] ?? '');

        if (!verifyDbCredentials($u, $p)) {
            $errors[] = 'Benutzername oder Passwort ungültig.';
        } else {
            $stmt = $db->prepare("SELECT `role` FROM `mosaic_users` WHERE LOWER(`username`) = :u AND `active` = 1 LIMIT 1");
            $stmt->execute([':u' => $u]);
            $role = strtolower((string) ($stmt->fetchColumn() ?? ''));

            if (!in_array($role, ['student', 'parent'], true)) {
                $errors[] = 'Dieser Login ist ausschließlich für Schüler- und Eltern-Accounts (student / parent) gedacht.';
            } else {
                session_regenerate_id(true);
                $_SESSION['mosaic_sp_user'] = $u;
                $_SESSION['mosaic_sp_role'] = $role;
                header('Location: student_parent.php');
                exit;
            }
        }
    }
}

$spUser = $_SESSION['mosaic_sp_user'] ?? null;
$spRole = $_SESSION['mosaic_sp_role'] ?? null;

$students = [];
$cbRows = [];
if ($spUser !== null && $spRole === 'student') {
    $st = $db->prepare("SELECT * FROM `mosaic_students` WHERE LOWER(`username`) = :u AND `active` = 1");
    $st->execute([':u' => (string) $spUser]);
    $students = $st->fetchAll();
    $cbRows = $db->query(
        "SELECT * FROM `mosaic_classbook_entries`
         WHERE `visible_to_students` = 1
         ORDER BY `entry_date` DESC, `created_at` DESC
         LIMIT 15"
    )->fetchAll();
} elseif ($spUser !== null && $spRole === 'parent') {
    $st = $db->prepare(
        "SELECT s.*, ps.relation_label
         FROM `mosaic_parent_students` ps
         INNER JOIN `mosaic_students` s ON s.id = ps.student_id
         WHERE LOWER(ps.parent_username) = :u AND s.active = 1"
    );
    $st->execute([':u' => (string) $spUser]);
    $students = $st->fetchAll();
    $cbRows = $db->query(
        "SELECT * FROM `mosaic_classbook_entries`
         WHERE `visible_to_parents` = 1
         ORDER BY `entry_date` DESC, `created_at` DESC
         LIMIT 15"
    )->fetchAll();
}
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Mosaic – Schüler- &amp; Elternbereich</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .sp-head {
      background: linear-gradient(135deg, var(--mosaic-wine), var(--mosaic-plum));
      color: #fff;
      padding: 18px 0;
    }
    .sp-field { margin-bottom: 13px; }
    .sp-field label { display: block; font-weight: 600; font-size: 0.9rem; margin-bottom: 5px; }
    .sp-field input {
      width: 100%; padding: 10px 12px; border: 1px solid #d5c7d0;
      border-radius: 10px; font-family: inherit; font-size: 0.95rem; background: #fff;
    }
    .sp-err {
      background: #fdecec; color: #8c1c23; border: 1px solid #f5c2c7;
      padding: 12px 15px; border-radius: 12px; margin-top: 16px; font-weight: 600;
    }
  </style>
</head>
<body>
<header class="sp-head">
  <div class="container header-inner" style="min-height:auto;">
    <div>
      <strong>Mosaic Schüler- &amp; Elternbereich</strong>
      <span class="brand-sub" style="color:rgba(255,255,255,0.85);">Safe-Space-Infos, Zuordnungen &amp; freigegebene Runden</span>
    </div>
    <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
      <a class="btn btn-outline-light" style="padding:7px 12px; font-size:0.86rem;" href="index.php">Startseite</a>
      <a class="btn btn-outline-light" style="padding:7px 12px; font-size:0.86rem;" href="teachers.php">Lehrer-Portal</a>
      <?php if ($spUser !== null): ?>
        <span class="btn btn-outline-light" style="padding:7px 12px; font-size:0.86rem;"><?= sph((string) $spUser) ?> (<?= sph((string) $spRole) ?>)</span>
        <a class="btn btn-outline-light" style="padding:7px 12px; font-size:0.86rem;" href="student_parent.php?logout=1">Logout</a>
      <?php endif; ?>
    </div>
  </div>
</header>

<main class="container" style="padding-bottom:56px;">
  <?php foreach ($errors as $e): ?>
    <div class="sp-err"><?= sph($e) ?></div>
  <?php endforeach; ?>

  <?php if ($spUser === null): ?>
    <div class="surface" style="max-width:420px; margin:40px auto;">
      <h1 style="margin:0 0 6px; font-size:1.35rem; color:var(--mosaic-plum);">Schüler- &amp; Eltern-Login</h1>
      <p style="margin:0 0 16px; color:var(--mosaic-muted); font-size:0.92rem;">
        Anmeldung für Schüler*innen (<code>student</code>) und Eltern (<code>parent</code>).
      </p>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= sph(spCsrfToken()) ?>">
        <input type="hidden" name="action" value="sp_login">
        <div class="sp-field">
          <label for="su">Benutzername</label>
          <input id="su" name="username" type="text" required autocomplete="username" autofocus>
        </div>
        <div class="sp-field">
          <label for="sp">Passwort</label>
          <input id="sp" name="password" type="password" required autocomplete="current-password">
        </div>
        <button class="btn" style="width:100%; justify-content:center; background:var(--mosaic-wine); color:#fff;" type="submit">
          Anmelden
        </button>
      </form>
    </div>
  <?php else: ?>
    <section class="surface" style="margin-top:24px;">
      <h1 style="margin:0 0 12px; font-size:1.25rem; color:var(--mosaic-plum);">
        <?= $spRole === 'parent' ? 'Zugeordnete Kinder / Profile' : 'Mein Safe-Space-Profil' ?>
      </h1>
      <?php if (empty($students)): ?>
        <p style="margin:0; color:var(--mosaic-muted);">Aktuell sind keine Schülerprofile verknüpft.</p>
      <?php else: ?>
        <div class="cards-grid">
          <?php foreach ($students as $st): ?>
            <div class="info-card">
              <h3><?= sph((string) $st['display_name']) ?></h3>
              <div class="card-meta">
                <?= sph((string) $st['class_label']) ?> · <?= sph((string) $st['group_tag']) ?>
                <?= isset($st['relation_label']) ? ' · ' . sph((string) $st['relation_label']) : '' ?>
              </div>
              <?php if ((string) $st['support_note'] !== ''): ?>
                <p style="margin:0; font-size:0.92rem;"><?= nl2br(sph((string) $st['support_note'])) ?></p>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <section class="surface" style="margin-top:20px;">
      <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Freigegebene Safe-Space-Klassenbuch-Einträge</h2>
      <?php if (empty($cbRows)): ?>
        <p style="margin:0; color:var(--mosaic-muted);">Aktuell sind keine Einträge für diese Ansicht freigegeben.</p>
      <?php else: ?>
        <?php foreach ($cbRows as $cb): ?>
          <article class="event-card">
            <div class="event-top">
              <span class="tag"><?= sph((string) $cb['entry_date']) ?> · <?= sph((string) $cb['slot_label']) ?></span>
              <small style="color:var(--mosaic-muted); font-weight:600;"><?= sph((string) $cb['group_or_class']) ?> · <?= sph((string) $cb['room_label']) ?></small>
            </div>
            <h3 style="margin:0 0 4px; font-size:1.05rem;"><?= sph((string) $cb['topic_summary']) ?></h3>
            <?php if ((string) $cb['notes'] !== ''): ?>
              <p style="margin:0; font-size:0.94rem;"><?= nl2br(sph((string) $cb['notes'])) ?></p>
            <?php endif; ?>
          </article>
        <?php endforeach; ?>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</main>
</body>
</html>