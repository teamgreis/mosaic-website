<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicStartSession();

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

function authenticateStudentOrParent(string $username, string $password): ?array
{
    $user = strtolower(trim($username));
    if ($user === '' || $password === '' || !verifyDbCredentials($user, $password)) {
        return null;
    }

    $stmt = mosaicDb()->prepare(
        "SELECT `username`, `role` FROM `mosaic_users` WHERE LOWER(`username`) = :u AND `active` = 1 LIMIT 1"
    );
    $stmt->execute([':u' => $user]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }

    $role = strtolower((string) ($row['role'] ?? ''));
    if (!in_array($role, ['student', 'parent'], true)) {
        return null;
    }

    return [
        'username' => strtolower((string) $row['username']),
        'role' => $role,
    ];
}

$db = mosaicDb();
$errors = [];

if (isset($_GET['logout'])) {
    if (!empty($_SESSION['mosaic_sp_user'])) {
        mosaicWriteAuditLog($db, (string) $_SESSION['mosaic_sp_user'], 'auth.sp_logout', 'session', '', 'Schüler/Eltern-Logout');
    }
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
        $acc = authenticateStudentOrParent($u, $p);
        if ($acc === null) {
            $errors[] = 'Login fehlgeschlagen. Dieser Bereich ist für Schüler*innen (student) und Eltern (parent) vorgesehen.';
        } else {
            session_regenerate_id(true);
            $_SESSION['mosaic_sp_user'] = $acc['username'];
            $_SESSION['mosaic_sp_role'] = $acc['role'];
            mosaicWriteAuditLog($db, $acc['username'], 'auth.sp_login', 'session', $acc['username'], 'Rolle: ' . $acc['role']);
            header('Location: student_parent.php');
            exit;
        }
    }
}

$spUser = isset($_SESSION['mosaic_sp_user']) && is_string($_SESSION['mosaic_sp_user']) && $_SESSION['mosaic_sp_user'] !== ''
    ? strtolower(trim($_SESSION['mosaic_sp_user']))
    : null;
$spRole = strtolower((string) ($_SESSION['mosaic_sp_role'] ?? ''));

if ($spUser !== null) {
    $uChk = $db->prepare("SELECT `role`, `active` FROM `mosaic_users` WHERE LOWER(`username`) = :u LIMIT 1");
    $uChk->execute([':u' => $spUser]);
    $uRow = $uChk->fetch();
    $dbRole = strtolower((string) ($uRow['role'] ?? ''));
    if (!$uRow || (int) ($uRow['active'] ?? 0) !== 1 || !in_array($dbRole, ['student', 'parent'], true)) {
        unset($_SESSION['mosaic_sp_user'], $_SESSION['mosaic_sp_role']);
        $spUser = null;
        $spRole = '';
    } else {
        $spRole = $dbRole;
    }
}

$linkedStudents = [];
$classbookEntries = [];

if ($spUser !== null) {
    if ($spRole === 'student') {
        $sStmt = $db->prepare(
            "SELECT * FROM `mosaic_students` WHERE LOWER(`username`) = :u AND `active` = 1"
        );
        $sStmt->execute([':u' => $spUser]);
        $linkedStudents = $sStmt->fetchAll();

        $cbStmt = $db->query(
            "SELECT * FROM `mosaic_classbook_entries`
             WHERE `visible_to_students` = 1
             ORDER BY `entry_date` DESC, `created_at` DESC"
        );
        $classbookEntries = $cbStmt->fetchAll();
    } elseif ($spRole === 'parent') {
        $pStmt = $db->prepare(
            "SELECT s.*, ps.relation_label
             FROM `mosaic_parent_students` ps
             INNER JOIN `mosaic_students` s ON s.id = ps.student_id
             WHERE LOWER(ps.parent_username) = :pu AND s.active = 1
             ORDER BY s.display_name ASC"
        );
        $pStmt->execute([':pu' => $spUser]);
        $linkedStudents = $pStmt->fetchAll();

        $cbStmt = $db->query(
            "SELECT * FROM `mosaic_classbook_entries`
             WHERE `visible_to_parents` = 1
             ORDER BY `entry_date` DESC, `created_at` DESC"
        );
        $classbookEntries = $cbStmt->fetchAll();
    }
}

$a11y = $_SESSION['mosaic_a11y'] ?? [];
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
  <title>Mosaic – Schüler- &amp; Elternbereich</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .sp-field { margin-bottom: 12px; min-width: 0; }
    .sp-field label { display: block; font-weight: 600; font-size: 0.88rem; margin-bottom: 4px; }
    .sp-field input {
      width: 100%;
      max-width: 100%;
      padding: 9px 11px;
      border: 1px solid #d5c7d0;
      border-radius: 10px;
      font-family: inherit;
      font-size: 0.94rem;
      background: #fff;
    }
    .sp-err {
      background: #fdecec;
      color: #8c1c23;
      border: 1px solid #f5c2c7;
      padding: 12px 14px;
      border-radius: 12px;
      margin-top: 14px;
      font-weight: 600;
      overflow-wrap: anywhere;
    }
    .sp-card {
      border: 1px solid var(--mosaic-line);
      border-radius: 12px;
      padding: 12px 14px;
      background: #fff;
      margin-bottom: 10px;
      min-width: 0;
      overflow-wrap: anywhere;
    }
    body.a11y-large-text { font-size: 1.12rem; }
    body.a11y-high-contrast .surface,
    body.a11y-high-contrast .sp-card {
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
  </style>
</head>
<body class="<?= sph(implode(' ', $bodyClasses)) ?>">
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="index.php">
      <span class="brand-mark" aria-hidden="true">M</span>
      <span>
        Mosaic – Schüler &amp; Eltern
        <span class="brand-sub">Profile &amp; freigegebene Safe-Space-Einträge</span>
      </span>
    </a>
    <nav aria-label="Navigation">
      <ul class="nav-list">
        <li><a href="index.php">Startseite</a></li>
        <li><a href="mosaic_hub.php">Hilfe &amp; Hub</a></li>
        <li><a href="portal_insights.php">Barrierefreiheit</a></li>
        <li><a href="teachers.php">Lehrer-Portal</a></li>
        <?php if ($spUser !== null): ?>
          <li><a class="nav-pill" href="student_parent.php?logout=1">Logout (<?= sph($spUser) ?>)</a></li>
        <?php endif; ?>
      </ul>
    </nav>
  </div>
</header>

<main class="container" style="padding-bottom:56px;">
  <?php foreach ($errors as $e): ?>
    <div class="sp-err"><?= sph($e) ?></div>
  <?php endforeach; ?>

  <?php if ($spUser === null): ?>
    <div class="surface" style="max-width:440px; margin:40px auto;">
      <span class="tag">Schüler- &amp; Elternbereich</span>
      <h1 style="margin:10px 0 6px; font-size:1.35rem; color:var(--mosaic-plum);">Anmeldung für Schüler*innen &amp; Eltern</h1>
      <p style="margin:0 0 16px; color:var(--mosaic-muted); font-size:0.92rem;">
        Melde dich mit deinem Schüler-Account (<code>student</code>) oder Eltern-Account (<code>parent</code>) an.
      </p>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= sph(spCsrfToken()) ?>">
        <input type="hidden" name="action" value="sp_login">
        <div class="sp-field">
          <label for="spu">Benutzername</label>
          <input id="spu" name="username" type="text" required autocomplete="username" autofocus>
        </div>
        <div class="sp-field">
          <label for="spp">Passwort</label>
          <input id="spp" name="password" type="password" required autocomplete="current-password">
        </div>
        <button class="btn" style="width:100%; justify-content:center; background:var(--mosaic-wine); color:#fff;" type="submit">
          Anmelden
        </button>
      </form>
    </div>
  <?php else: ?>
    <section class="section">
      <div class="section-head">
        <h2><?= $spRole === 'parent' ? 'Zugeordnete Kinder / Profile' : 'Mein Safe-Space-Profil' ?></h2>
        <p>Angemeldet als <strong><?= sph($spUser) ?></strong> (Rolle: <code><?= sph($spRole) ?></code>).</p>
      </div>

      <div class="surface">
        <?php if (empty($linkedStudents)): ?>
          <p style="margin:0; color:var(--mosaic-muted);">
            <?= $spRole === 'parent'
                ? 'Aktuell sind deinem Eltern-Account keine aktiven Schülerprofile zugeordnet.'
                : 'Aktuell ist deinem Account kein Schülerprofil direkt verknüpft.' ?>
          </p>
        <?php else: ?>
          <?php foreach ($linkedStudents as $st): ?>
            <div class="sp-card">
              <strong><?= sph((string) $st['display_name']) ?></strong>
              <span class="tag" style="margin-left:6px;"><?= sph((string) $st['group_tag']) ?></span>
              <div style="font-size:0.86rem; color:var(--mosaic-muted); margin-top:4px;">
                <?= (string) $st['class_label'] !== '' ? 'Klasse: ' . sph((string) $st['class_label']) : '' ?>
                <?php if ($spRole === 'parent' && !empty($st['relation_label'])): ?>
                  <?= (string) $st['class_label'] !== '' ? ' · ' : '' ?>Bezug: <?= sph((string) $st['relation_label']) ?>
                <?php endif; ?>
              </div>
              <?php if ($spRole === 'parent' && (int) ($st['share_with_parents'] ?? 0) === 1 && (string) ($st['support_note'] ?? '') !== ''): ?>
                <div style="font-size:0.9rem; margin-top:6px;"><?= sph((string) $st['support_note']) ?></div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>

    <section class="section">
      <div class="section-head">
        <h2>Freigegebene Safe-Space-Klassenbuch-Einträge</h2>
        <p>
          <?= $spRole === 'parent'
              ? 'Angezeigt werden ausschließlich Einträge, die für Eltern freigegeben sind.'
              : 'Angezeigt werden ausschließlich Einträge, die für Schüler*innen freigegeben sind.' ?>
        </p>
      </div>

      <div class="surface">
        <?php if (empty($classbookEntries)): ?>
          <p style="margin:0; color:var(--mosaic-muted);">Derzeit liegen keine freigegebenen Einträge vor.</p>
        <?php else: ?>
          <?php foreach ($classbookEntries as $cb):
              $attList = json_decode((string) ($cb['attendees_json'] ?? '[]'), true);
          ?>
            <article class="sp-card">
              <div class="event-top">
                <span class="tag"><?= sph((string) $cb['entry_date']) ?> · <?= sph((string) $cb['slot_label']) ?></span>
                <span class="tag"><?= sph((string) $cb['mood_tag']) ?></span>
              </div>
              <h3 style="margin:6px 0 4px; font-size:1.05rem;"><?= sph((string) $cb['topic_summary']) ?></h3>
              <div style="font-size:0.84rem; color:var(--mosaic-muted);">
                <?= sph((string) $cb['group_or_class']) ?> · <?= sph((string) $cb['room_label']) ?>
              </div>
              <?php if (is_array($attList) && !empty($attList)): ?>
                <div style="font-size:0.85rem; color:var(--mosaic-muted); margin-top:4px;">Teilnahme: <?= sph(implode(', ', array_map('strval', $attList))) ?></div>
              <?php endif; ?>
              <?php if ((string) $cb['notes'] !== ''): ?>
                <p style="margin:6px 0 0; font-size:0.92rem;"><?= nl2br(sph((string) $cb['notes'])) ?></p>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>
  <?php endif; ?>
</main>
</body>
</html>