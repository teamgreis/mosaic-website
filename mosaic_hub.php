<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicStartSession();

if (!ensureMosaicConfiguredOrRenderSetup()) {
    exit;
}

function mh(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function mCsrfToken(): string
{
    if (empty($_SESSION['hub_csrf_token'])) {
        $_SESSION['hub_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['hub_csrf_token'];
}

function verifyHubCsrf(): bool
{
    $token = $_POST['csrf_token'] ?? '';
    return is_string($token) && hash_equals(mCsrfToken(), $token);
}

function isHubValidId(string $id): bool
{
    return (bool) preg_match('/^[a-zA-Z0-9_-]{1,40}$/', $id);
}

$db = mosaicDb();
$notices = [];
$errors = [];

if (isset($_GET['logout'])) {
    if (!empty($_SESSION['mosaic_hub_user'])) {
        mosaicWriteAuditLog($db, (string) $_SESSION['mosaic_hub_user'], 'auth.hub_logout', 'session', '', 'Logout im Mosaic-Hub');
    }
    unset($_SESSION['mosaic_hub_user'], $_SESSION['mosaic_hub_role']);
    header('Location: mosaic_hub.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'hub_login') {
    if (!verifyHubCsrf()) {
        $errors[] = 'Sicherheitstoken ungültig. Bitte Seite neu laden.';
    } else {
        $u = strtolower(trim((string) ($_POST['username'] ?? '')));
        $p = (string) ($_POST['password'] ?? '');
        if (!verifyDbCredentials($u, $p)) {
            $errors[] = 'Benutzername oder Passwort ungültig.';
        } else {
            $rStmt = $db->prepare("SELECT `role` FROM `mosaic_users` WHERE LOWER(`username`) = :u AND `active` = 1 LIMIT 1");
            $rStmt->execute([':u' => $u]);
            $role = strtolower((string) ($rStmt->fetchColumn() ?? ''));
            session_regenerate_id(true);
            $_SESSION['mosaic_hub_user'] = $u;
            $_SESSION['mosaic_hub_role'] = $role !== '' ? $role : 'student';
            mosaicWriteAuditLog($db, $u, 'auth.hub_login', 'session', $u, 'Login im Mosaic-Hub');
            header('Location: mosaic_hub.php');
            exit;
        }
    }
}

$hubUser = isset($_SESSION['mosaic_hub_user']) && is_string($_SESSION['mosaic_hub_user']) && $_SESSION['mosaic_hub_user'] !== ''
    ? strtolower(trim($_SESSION['mosaic_hub_user']))
    : null;
$hubRole = strtolower((string) ($_SESSION['mosaic_hub_role'] ?? ''));
$isStaff = $hubUser !== null && in_array($hubRole, ['admin', 'editor', 'teacher'], true);

$section = (string) ($_GET['sec'] ?? 'resources');
$allowedSections = ['resources', 'support', 'tasks', 'messages', 'rooms'];
if (!in_array($section, $allowedSections, true)) {
    $section = 'resources';
}

if ($hubUser !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $section = in_array($_POST['sec'] ?? '', $allowedSections, true) ? (string) $_POST['sec'] : $section;
    if (!verifyHubCsrf()) {
        $errors[] = 'Sicherheitstoken abgelaufen.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        try {
            if ($action === 'add_resource') {
                if (!$isStaff || !mosaicHasPermission($db, $hubUser, 'system.manage') && !in_array($hubRole, ['admin', 'editor', 'teacher'], true)) {
                    $errors[] = 'Keine Berechtigung zum Anlegen von Ressourcen.';
                } else {
                    $title = trim((string) ($_POST['res_title'] ?? ''));
                    if ($title === '') {
                        $errors[] = 'Bitte einen Titel für den Ressourcen-Eintrag angeben.';
                    } else {
                        $id = 'res_' . bin2hex(random_bytes(5));
                        $db->prepare(
                            "INSERT INTO `mosaic_resources` (`id`, `category`, `title`, `summary`, `contact_info`, `audience`, `published`)
                             VALUES (:id, :cat, :title, :sum, :cnt, :aud, 1)"
                        )->execute([
                            ':id' => $id,
                            ':cat' => trim((string) ($_POST['res_cat'] ?? 'Hilfe & Beratung')) ?: 'Hilfe & Beratung',
                            ':title' => $title,
                            ':sum' => trim((string) ($_POST['res_summary'] ?? '')),
                            ':cnt' => trim((string) ($_POST['res_contact'] ?? '')),
                            ':aud' => in_array($_POST['res_aud'] ?? 'all', ['all', 'students', 'parents', 'staff'], true)
                                ? (string) $_POST['res_aud'] : 'all',
                        ]);
                        mosaicWriteAuditLog($db, $hubUser, 'resource.create', 'resource', $id, $title);
                        $notices[] = 'Ressource gespeichert.';
                    }
                }
            } elseif ($action === 'create_support_request') {
                $msg = trim((string) ($_POST['sr_message'] ?? ''));
                if ($msg === '') {
                    $errors[] = 'Bitte kurz beschreiben, worum es bei deiner Gesprächsanfrage geht.';
                } else {
                    $anon = !empty($_POST['sr_anon']) ? 1 : 0;
                    $id = 'sr_' . bin2hex(random_bytes(5));
                    $db->prepare(
                        "INSERT INTO `mosaic_support_requests` (`id`, `requester_user`, `is_anonymous`, `assigned_to`, `topic_category`, `message`, `status`)
                         VALUES (:id, :req, :anon, :ass, :cat, :msg, 'open')"
                    )->execute([
                        ':id' => $id,
                        ':req' => $anon === 1 ? null : $hubUser,
                        ':anon' => $anon,
                        ':ass' => strtolower(trim((string) ($_POST['sr_assigned'] ?? ''))),
                        ':cat' => trim((string) ($_POST['sr_cat'] ?? 'Vertrauliches Gespräch')) ?: 'Vertrauliches Gespräch',
                        ':msg' => $msg,
                    ]);
                    mosaicWriteAuditLog($db, $hubUser, 'support.create', 'support_request', $id, 'Anonyme Anfrage: ' . $anon);
                    $notices[] = 'Gesprächsanfrage vertraulich gespeichert.';
                }
            } elseif ($action === 'update_support_status') {
                $srId = (string) ($_POST['sr_id'] ?? '');
                if (!$isStaff || !mosaicHasPermission($db, $hubUser, 'requests.manage_assigned')) {
                    $errors[] = 'Keine Berechtigung zum Aktualisieren von Gesprächsanfragen.';
                } elseif (!isHubValidId($srId)) {
                    $errors[] = 'Ungültige Anfrage-ID.';
                } else {
                    $nextStatus = in_array($_POST['sr_status'] ?? '', ['open', 'in_progress', 'closed'], true)
                        ? (string) $_POST['sr_status'] : 'open';
                    $db->prepare(
                        "UPDATE `mosaic_support_requests` SET `status` = :st WHERE `id` = :id"
                    )->execute([':st' => $nextStatus, ':id' => $srId]);
                    mosaicWriteAuditLog($db, $hubUser, 'support.status', 'support_request', $srId, $nextStatus);
                    $notices[] = 'Status der Gesprächsanfrage aktualisiert.';
                }
            } elseif ($action === 'add_task') {
                if (!$isStaff) {
                    $errors[] = 'Keine Berechtigung zum Anlegen von Aufgaben.';
                } else {
                    $title = trim((string) ($_POST['task_title'] ?? ''));
                    if ($title === '') {
                        $errors[] = 'Bitte einen Aufgabentitel angeben.';
                    } else {
                        $id = 'tsk_' . bin2hex(random_bytes(5));
                        $due = trim((string) ($_POST['task_due'] ?? ''));
                        $validDue = ($due !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) ? $due : null;
                        $db->prepare(
                            "INSERT INTO `mosaic_tasks` (`id`, `title`, `project_area`, `priority`, `status`, `assignee_user`, `due_date`, `description`)
                             VALUES (:id, :title, :area, :prio, 'open', :ass, :due, :desc)"
                        )->execute([
                            ':id' => $id,
                            ':title' => $title,
                            ':area' => trim((string) ($_POST['task_area'] ?? 'Safe Space')) ?: 'Safe Space',
                            ':prio' => in_array($_POST['task_prio'] ?? 'normal', ['low', 'normal', 'high', 'urgent'], true)
                                ? (string) $_POST['task_prio'] : 'normal',
                            ':ass' => strtolower(trim((string) ($_POST['task_assignee'] ?? $hubUser))),
                            ':due' => $validDue,
                            ':desc' => trim((string) ($_POST['task_desc'] ?? '')),
                        ]);
                        $notices[] = 'Aufgabe angelegt.';
                    }
                }
            } elseif ($action === 'update_task_status') {
                $tid = (string) ($_POST['task_id'] ?? '');
                if (!$isStaff) {
                    $errors[] = 'Keine Berechtigung zum Ändern des Aufgabenstatus.';
                } elseif (!isHubValidId($tid)) {
                    $errors[] = 'Ungültige Aufgaben-ID.';
                } else {
                    $st = in_array($_POST['task_status'] ?? '', ['open', 'in_progress', 'done'], true)
                        ? (string) $_POST['task_status'] : 'open';
                    $db->prepare("UPDATE `mosaic_tasks` SET `status` = :st WHERE `id` = :id")->execute([':st' => $st, ':id' => $tid]);
                    $notices[] = 'Aufgabenstatus aktualisiert.';
                }
            } elseif ($action === 'send_message') {
                if (!$isStaff) {
                    $errors[] = 'Keine Berechtigung zum Senden interner Mitteilungen.';
                } else {
                    $rec = strtolower(trim((string) ($_POST['msg_to'] ?? '')));
                    $subj = trim((string) ($_POST['msg_subject'] ?? ''));
                    $body = trim((string) ($_POST['msg_body'] ?? ''));
                    if ($rec === '' || $subj === '' || $body === '') {
                        $errors[] = 'Bitte Empfänger, Betreff und Nachricht ausfüllen.';
                    } else {
                        $id = 'msg_' . bin2hex(random_bytes(5));
                        $db->prepare(
                            "INSERT INTO `mosaic_messages` (`id`, `sender_user`, `recipient_user`, `subject`, `body`)
                             VALUES (:id, :snd, :rec, :subj, :body)"
                        )->execute([
                            ':id' => $id,
                            ':snd' => $hubUser,
                            ':rec' => $rec,
                            ':subj' => $subj,
                            ':body' => $body,
                        ]);
                        $notices[] = 'Interne Nachricht gesendet.';
                    }
                }
            } elseif ($action === 'book_room') {
                if (!$isStaff) {
                    $errors[] = 'Keine Berechtigung zum Reservieren von Räumen.';
                } else {
                    $roomId = trim((string) ($_POST['room_id'] ?? ''));
                    $bDate = trim((string) ($_POST['booking_date'] ?? date('Y-m-d')));
                    $startT = trim((string) ($_POST['start_time'] ?? '13:15'));
                    $endT = trim((string) ($_POST['end_time'] ?? '14:00'));
                    $purpose = trim((string) ($_POST['purpose'] ?? ''));
                    if (!isHubValidId($roomId) || $purpose === '') {
                        $errors[] = 'Bitte gültigen Raum und Zweck angeben.';
                    } elseif ($startT !== '' && $endT !== '' && $endT <= $startT) {
                        $errors[] = 'Die Endzeit muss nach der Startzeit liegen.';
                    } else {
                        $confStmt = $db->prepare(
                            "SELECT COUNT(*) FROM `mosaic_room_bookings`
                             WHERE `room_id` = :rid AND `booking_date` = :bdate
                               AND NOT (`end_time` <= :st OR `start_time` >= :et)"
                        );
                        $confStmt->execute([':rid' => $roomId, ':bdate' => $bDate, ':st' => $startT, ':et' => $endT]);
                        if ((int) $confStmt->fetchColumn() > 0) {
                            $errors[] = 'Konflikt: Für diesen Raum und Zeitraum besteht bereits eine Buchung.';
                        } else {
                            $id = 'rb_' . bin2hex(random_bytes(5));
                            $db->prepare(
                                "INSERT INTO `mosaic_room_bookings` (`id`, `room_id`, `booking_date`, `start_time`, `end_time`, `purpose`, `booked_by`)
                                 VALUES (:id, :rid, :bdate, :st, :et, :purp, :by)"
                            )->execute([
                                ':id' => $id,
                                ':rid' => $roomId,
                                ':bdate' => $bDate,
                                ':st' => $startT,
                                ':et' => $endT,
                                ':purp' => $purpose,
                                ':by' => $hubUser,
                            ]);
                            $notices[] = 'Raumbuchung eingetragen.';
                        }
                    }
                }
            } elseif ($action === 'add_room') {
                if (!$isStaff) {
                    $errors[] = 'Keine Berechtigung zum Anlegen von Räumen.';
                } else {
                    $rName = trim((string) ($_POST['room_name'] ?? ''));
                    if ($rName !== '') {
                        $id = 'rm_' . bin2hex(random_bytes(4));
                        $db->prepare(
                            "INSERT INTO `mosaic_rooms` (`id`, `name`, `location`, `capacity`, `equipment`, `active`)
                             VALUES (:id, :n, :loc, :cap, :eq, 1)"
                        )->execute([
                            ':id' => $id,
                            ':n' => $rName,
                            ':loc' => trim((string) ($_POST['room_location'] ?? '')),
                            ':cap' => max(1, (int) ($_POST['room_capacity'] ?? 10)),
                            ':eq' => trim((string) ($_POST['room_equipment'] ?? '')),
                        ]);
                        $notices[] = 'Raum angelegt.';
                    }
                }
            }
        } catch (Throwable $ex) {
            $errors[] = 'Fehler beim Speichern: ' . $ex->getMessage();
        }
    }
}

$resources = $db->query("SELECT * FROM `mosaic_resources` WHERE `published` = 1 ORDER BY `category` ASC, `title` ASC")->fetchAll();
$supportRequests = [];
if ($hubUser !== null) {
    if ($isStaff && mosaicHasPermission($db, $hubUser, 'requests.view_assigned')) {
        $supportRequests = $db->query("SELECT * FROM `mosaic_support_requests` ORDER BY `created_at` DESC LIMIT 30")->fetchAll();
    } else {
        $srStmt = $db->prepare(
            "SELECT `id`, `topic_category`, `status`, `created_at`
             FROM `mosaic_support_requests`
             WHERE `requester_user` = :u
             ORDER BY `created_at` DESC LIMIT 15"
        );
        $srStmt->execute([':u' => $hubUser]);
        $supportRequests = $srStmt->fetchAll();
    }
}
$tasks = $isStaff ? $db->query("SELECT * FROM `mosaic_tasks` ORDER BY `status` ASC, `due_date` ASC LIMIT 30")->fetchAll() : [];
$messages = [];
if ($hubUser !== null && $isStaff) {
    $mStmt = $db->prepare(
        "SELECT * FROM `mosaic_messages`
         WHERE `recipient_user` = :u1 OR `sender_user` = :u2
         ORDER BY `created_at` DESC LIMIT 25"
    );
    $mStmt->execute([':u1' => $hubUser, ':u2' => $hubUser]);
    $messages = $mStmt->fetchAll();
}
$rooms = $db->query("SELECT * FROM `mosaic_rooms` WHERE `active` = 1 ORDER BY `name` ASC")->fetchAll();
$bookings = $db->query(
    "SELECT rb.*, r.name AS room_name
     FROM `mosaic_room_bookings` rb
     LEFT JOIN `mosaic_rooms` r ON r.id = rb.room_id
     ORDER BY rb.booking_date DESC, rb.start_time ASC LIMIT 25"
)->fetchAll();
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Mosaic – Beratung, Ressourcen, Aufgaben &amp; Räume</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .hub-nav {
      display: flex;
      gap: 8px;
      overflow-x: auto;
      -webkit-overflow-scrolling: touch;
      background: #fff;
      border: 1px solid var(--mosaic-line);
      border-radius: 14px;
      padding: 8px;
      margin: 20px 0;
    }
    .hub-tab {
      flex: 0 0 auto;
      white-space: nowrap;
      padding: 8px 13px;
      border-radius: 10px;
      text-decoration: none;
      font-weight: 600;
      font-size: 0.9rem;
      color: var(--mosaic-muted);
    }
    .hub-tab.is-active {
      background: var(--mosaic-wine);
      color: #fff;
    }
    .h-field { margin-bottom: 12px; }
    .h-field label { display: block; font-weight: 600; font-size: 0.88rem; margin-bottom: 4px; }
    .h-field input, .h-field select, .h-field textarea {
      width: 100%;
      padding: 9px 11px;
      border: 1px solid #d5c7d0;
      border-radius: 10px;
      font-family: inherit;
      font-size: 0.94rem;
      background: #fff;
    }
    .h-alert { padding: 12px 14px; border-radius: 12px; margin-top: 14px; font-weight: 600; }
    .h-alert--ok { background: #eaf7ef; color: #165b33; border: 1px solid #b7e4c7; }
    .h-alert--err { background: #fdecec; color: #8c1c23; border: 1px solid #f5c2c7; }
    .emergency-box {
      background: #fff5f7;
      border: 1px solid #f3c6d0;
      border-left: 5px solid var(--mosaic-wine);
      border-radius: 14px;
      padding: 14px 16px;
      margin-bottom: 18px;
      font-size: 0.92rem;
    }
  </style>
</head>
<body>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="index.php">
      <span class="brand-mark" aria-hidden="true">M</span>
      <span>
        Mosaic Hub
        <span class="brand-sub">Unterstützung, Ressourcen &amp; Organisation</span>
      </span>
    </a>
    <nav aria-label="Bereichswechsel">
      <ul class="nav-list">
        <li><a href="index.php">Startseite</a></li>
        <li><a href="student_parent.php">Schüler &amp; Eltern</a></li>
        <li><a href="teachers.php">Lehrer-Portal</a></li>
        <li><a class="nav-pill" href="admin.php">Team-Studio</a></li>
        <?php if ($hubUser !== null): ?>
          <li><a href="mosaic_hub.php?logout=1">Logout (<?= mh($hubUser) ?>)</a></li>
        <?php endif; ?>
      </ul>
    </nav>
  </div>
</header>

<main class="container" style="padding-bottom:56px;">
  <?php foreach ($notices as $n): ?>
    <div class="h-alert h-alert--ok"><?= mh($n) ?></div>
  <?php endforeach; ?>
  <?php foreach ($errors as $e): ?>
    <div class="h-alert h-alert--err"><?= mh($e) ?></div>
  <?php endforeach; ?>

  <div class="emergency-box" style="margin-top:18px;">
    <strong>Wichtiger Hinweis bei akuter Belastung oder Notfällen:</strong>
    Wende dich im Schulalltag direkt an eine Lehrkraft, Schulsozialarbeit oder eine Vertrauensperson – und in akuten Krisen rund um die Uhr an professionelle Hilfsangebote wie die TelefonSeelsorge (<strong>0800 111 0 111</strong> / <strong>0800 111 0 222</strong>) oder den Notruf (<strong>112</strong>).
  </div>

  <?php if ($hubUser === null): ?>
    <div class="surface" style="max-width:440px; margin:28px auto;">
      <h1 style="margin:0 0 6px; font-size:1.3rem; color:var(--mosaic-plum);">Anmeldung für vertrauliche &amp; interne Bereiche</h1>
      <p style="margin:0 0 16px; color:var(--mosaic-muted); font-size:0.92rem;">
        Mit deinem Account kannst du Gesprächsanfragen stellen oder als Team/Lehrkraft Aufgaben, Nachrichten und Räume verwalten. Öffentliche Hilfsangebote sind auch ohne Login sichtbar.
      </p>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= mh(mCsrfToken()) ?>">
        <input type="hidden" name="action" value="hub_login">
        <div class="h-field">
          <label for="hu">Benutzername</label>
          <input id="hu" name="username" type="text" required autocomplete="username">
        </div>
        <div class="h-field">
          <label for="hp">Passwort</label>
          <input id="hp" name="password" type="password" required autocomplete="current-password">
        </div>
        <button class="btn" style="width:100%; justify-content:center; background:var(--mosaic-wine); color:#fff;" type="submit">Anmelden</button>
      </form>
    </div>
  <?php endif; ?>

  <nav class="hub-nav" aria-label="Hub-Module">
    <a class="hub-tab <?= $section === 'resources' ? 'is-active' : '' ?>" href="?sec=resources">Ressourcen &amp; Hilfe</a>
    <a class="hub-tab <?= $section === 'support' ? 'is-active' : '' ?>" href="?sec=support">Gesprächsanfragen</a>
    <?php if ($isStaff): ?>
      <a class="hub-tab <?= $section === 'tasks' ? 'is-active' : '' ?>" href="?sec=tasks">Aufgaben</a>
      <a class="hub-tab <?= $section === 'messages' ? 'is-active' : '' ?>" href="?sec=messages">Nachrichten</a>
      <a class="hub-tab <?= $section === 'rooms' ? 'is-active' : '' ?>" href="?sec=rooms">Räume</a>
    <?php endif; ?>
  </nav>

  <?php if ($section === 'resources'): ?>
    <div class="<?= $isStaff ? 'grid-2' : 'grid-1' ?>">
      <?php if ($isStaff): ?>
        <div class="surface">
          <h2 style="margin:0 0 12px; font-size:1.15rem; color:var(--mosaic-plum);">Neue Ressource / Anlaufstelle</h2>
          <form method="post">
            <input type="hidden" name="csrf_token" value="<?= mh(mCsrfToken()) ?>">
            <input type="hidden" name="sec" value="resources">
            <input type="hidden" name="action" value="add_resource">
            <div class="h-field">
              <label for="res_cat">Kategorie</label>
              <input id="res_cat" name="res_cat" type="text" value="Hilfe &amp; Beratung">
            </div>
            <div class="h-field">
              <label for="res_title">Titel *</label>
              <input id="res_title" name="res_title" type="text" required>
            </div>
            <div class="h-field">
              <label for="res_contact">Kontakt / Ort / Hinweis</label>
              <input id="res_contact" name="res_contact" type="text">
            </div>
            <div class="h-field">
              <label for="res_aud">Zielgruppe</label>
              <select id="res_aud" name="res_aud">
                <option value="all">Alle</option>
                <option value="students">Schüler*innen</option>
                <option value="parents">Eltern</option>
                <option value="staff">Team &amp; Lehrkräfte</option>
              </select>
            </div>
            <div class="h-field">
              <label for="res_summary">Beschreibung</label>
              <textarea id="res_summary" name="res_summary" rows="3"></textarea>
            </div>
            <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Ressource speichern</button>
          </form>
        </div>
      <?php endif; ?>

      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.15rem; color:var(--mosaic-plum);">Ressourcen- &amp; Hilfeverzeichnis</h2>
        <?php if (empty($resources)): ?>
          <p style="margin:0; color:var(--mosaic-muted);">Noch keine Ressourcen veröffentlicht.</p>
        <?php else: ?>
          <?php foreach ($resources as $r): ?>
            <article class="event-card">
              <div class="event-top">
                <span class="tag"><?= mh((string) $r['category']) ?></span>
                <small style="color:var(--mosaic-muted);"><?= mh((string) $r['audience']) ?></small>
              </div>
              <h3 style="margin:0 0 4px; font-size:1.05rem;"><?= mh((string) $r['title']) ?></h3>
              <?php if ((string) $r['contact_info'] !== ''): ?>
                <div style="font-size:0.86rem; color:var(--mosaic-wine); margin-bottom:4px;"><?= mh((string) $r['contact_info']) ?></div>
              <?php endif; ?>
              <?php if ((string) $r['summary'] !== ''): ?>
                <p style="margin:0; font-size:0.92rem;"><?= nl2br(mh((string) $r['summary'])) ?></p>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>

  <?php elseif ($section === 'support' && $hubUser !== null): ?>
    <div class="grid-2">
      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.15rem; color:var(--mosaic-plum);">Vertrauliche Gesprächsanfrage stellen</h2>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= mh(mCsrfToken()) ?>">
          <input type="hidden" name="sec" value="support">
          <input type="hidden" name="action" value="create_support_request">
          <div class="h-field">
            <label for="sr_cat">Themenbereich</label>
            <input id="sr_cat" name="sr_cat" type="text" value="Vertrauliches Gespräch">
          </div>
          <div class="h-field">
            <label for="sr_assigned">Gewünschte Ansprechperson (optional, Benutzername)</label>
            <input id="sr_assigned" name="sr_assigned" type="text">
          </div>
          <div class="h-field">
            <label for="sr_message">Kurze Nachricht *</label>
            <textarea id="sr_message" name="sr_message" rows="3" required placeholder="Bitte nur das Nötigste schreiben."></textarea>
          </div>
          <div class="h-field">
            <label style="display:inline-flex; align-items:center; gap:8px;">
              <input type="checkbox" name="sr_anon">
              Ohne Verknüpfung zu meinem Benutzernamen speichern (sofern kein Login-Bezug nötig)
            </label>
          </div>
          <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Anfrage absenden</button>
        </form>
      </div>

      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.15rem; color:var(--mosaic-plum);">
          <?= ($isStaff && mosaicHasPermission($db, $hubUser, 'requests.view_assigned')) ? 'Zugewiesene / aktuelle Anfragen' : 'Meine Anfragen' ?>
        </h2>
        <?php if (empty($supportRequests)): ?>
          <p style="margin:0; color:var(--mosaic-muted);">Keine Anfragen vorhanden.</p>
        <?php else: ?>
          <?php foreach ($supportRequests as $sr): ?>
            <div class="event-card">
              <div class="event-top">
                <span class="tag"><?= mh((string) $sr['status']) ?></span>
                <small style="color:var(--mosaic-muted);"><?= mh((string) $sr['created_at']) ?></small>
              </div>
              <strong><?= mh((string) $sr['topic_category']) ?></strong>
              <?php if ($isStaff && isset($sr['message'])): ?>
                <p style="margin:6px 0; font-size:0.92rem;"><?= nl2br(mh((string) $sr['message'])) ?></p>
                <?php if (mosaicHasPermission($db, $hubUser, 'requests.manage_assigned')): ?>
                  <form method="post" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <input type="hidden" name="csrf_token" value="<?= mh(mCsrfToken()) ?>">
                    <input type="hidden" name="sec" value="support">
                    <input type="hidden" name="action" value="update_support_status">
                    <input type="hidden" name="sr_id" value="<?= mh((string) $sr['id']) ?>">
                    <select name="sr_status" style="max-width:200px;">
                      <option value="open" <?= $sr['status'] === 'open' ? 'selected' : '' ?>>offen</option>
                      <option value="in_progress" <?= $sr['status'] === 'in_progress' ? 'selected' : '' ?>>in Bearbeitung</option>
                      <option value="closed" <?= $sr['status'] === 'closed' ? 'selected' : '' ?>>abgeschlossen</option>
                    </select>
                    <button class="btn" style="padding:6px 12px; font-size:0.84rem; background:var(--mosaic-wine); color:#fff;" type="submit">Status speichern</button>
                  </form>
                <?php endif; ?>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>

  <?php elseif ($section === 'tasks' && $isStaff): ?>
    <div class="grid-2">
      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.15rem; color:var(--mosaic-plum);">Neue Aufgabe anlegen</h2>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= mh(mCsrfToken()) ?>">
          <input type="hidden" name="sec" value="tasks">
          <input type="hidden" name="action" value="add_task">
          <div class="h-field">
            <label for="task_title">Titel *</label>
            <input id="task_title" name="task_title" type="text" required>
          </div>
          <div class="grid-2">
            <div class="h-field">
              <label for="task_area">Projektbereich</label>
              <input id="task_area" name="task_area" type="text" value="Safe Space">
            </div>
            <div class="h-field">
              <label for="task_prio">Priorität</label>
              <select id="task_prio" name="task_prio">
                <option value="low">niedrig</option>
                <option value="normal" selected>normal</option>
                <option value="high">hoch</option>
                <option value="urgent">dringend</option>
              </select>
            </div>
          </div>
          <div class="grid-2">
            <div class="h-field">
              <label for="task_assignee">Verantwortlich (Benutzername)</label>
              <input id="task_assignee" name="task_assignee" type="text" value="<?= mh($hubUser) ?>">
            </div>
            <div class="h-field">
              <label for="task_due">Fällig am</label>
              <input id="task_due" name="task_due" type="date">
            </div>
          </div>
          <div class="h-field">
            <label for="task_desc">Details</label>
            <textarea id="task_desc" name="task_desc" rows="2"></textarea>
          </div>
          <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Aufgabe speichern</button>
        </form>
      </div>

      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.15rem; color:var(--mosaic-plum);">Aufgabenübersicht</h2>
        <?php foreach ($tasks as $t): ?>
          <div class="event-card">
            <div class="event-top">
              <span class="tag"><?= mh((string) $t['priority']) ?> · <?= mh((string) $t['project_area']) ?></span>
              <small style="color:var(--mosaic-muted);"><?= mh((string) ($t['due_date'] ?? 'kein Datum')) ?></small>
            </div>
            <strong><?= mh((string) $t['title']) ?></strong>
            <div style="font-size:0.84rem; color:var(--mosaic-muted); margin:4px 0 8px;">Zuständig: <?= mh((string) $t['assignee_user']) ?></div>
            <form method="post" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
              <input type="hidden" name="csrf_token" value="<?= mh(mCsrfToken()) ?>">
              <input type="hidden" name="sec" value="tasks">
              <input type="hidden" name="action" value="update_task_status">
              <input type="hidden" name="task_id" value="<?= mh((string) $t['id']) ?>">
              <select name="task_status" style="max-width:190px;">
                <option value="open" <?= $t['status'] === 'open' ? 'selected' : '' ?>>offen</option>
                <option value="in_progress" <?= $t['status'] === 'in_progress' ? 'selected' : '' ?>>in Bearbeitung</option>
                <option value="done" <?= $t['status'] === 'done' ? 'selected' : '' ?>>erledigt</option>
              </select>
              <button class="btn" style="padding:6px 12px; font-size:0.84rem; background:var(--mosaic-wine); color:#fff;" type="submit">Status setzen</button>
            </form>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

  <?php elseif ($section === 'messages' && $isStaff): ?>
    <div class="grid-2">
      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.15rem; color:var(--mosaic-plum);">Interne Mitteilung senden</h2>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= mh(mCsrfToken()) ?>">
          <input type="hidden" name="sec" value="messages">
          <input type="hidden" name="action" value="send_message">
          <div class="h-field">
            <label for="msg_to">Empfänger (Benutzername) *</label>
            <input id="msg_to" name="msg_to" type="text" required>
          </div>
          <div class="h-field">
            <label for="msg_subject">Betreff *</label>
            <input id="msg_subject" name="msg_subject" type="text" required>
          </div>
          <div class="h-field">
            <label for="msg_body">Nachricht *</label>
            <textarea id="msg_body" name="msg_body" rows="3" required></textarea>
          </div>
          <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Senden</button>
        </form>
      </div>

      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.15rem; color:var(--mosaic-plum);">Nachrichtenverlauf</h2>
        <?php foreach ($messages as $m): ?>
          <div class="event-card">
            <div class="event-top">
              <span class="tag"><?= mh((string) $m['sender_user']) ?> → <?= mh((string) $m['recipient_user']) ?></span>
              <small style="color:var(--mosaic-muted);"><?= mh((string) $m['created_at']) ?></small>
            </div>
            <strong><?= mh((string) $m['subject']) ?></strong>
            <p style="margin:6px 0 0; font-size:0.92rem;"><?= nl2br(mh((string) $m['body'])) ?></p>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

  <?php elseif ($section === 'rooms' && $isStaff): ?>
    <div class="grid-2">
      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.15rem; color:var(--mosaic-plum);">Raum anlegen &amp; reservieren</h2>
        <form method="post" style="margin-bottom:20px;">
          <input type="hidden" name="csrf_token" value="<?= mh(mCsrfToken()) ?>">
          <input type="hidden" name="sec" value="rooms">
          <input type="hidden" name="action" value="add_room">
          <div class="h-field">
            <label for="room_name">Raumname *</label>
            <input id="room_name" name="room_name" type="text" required placeholder="z. B. Mosaic-Raum">
          </div>
          <div class="grid-2">
            <div class="h-field">
              <label for="room_location">Standort</label>
              <input id="room_location" name="room_location" type="text">
            </div>
            <div class="h-field">
              <label for="room_capacity">Kapazität</label>
              <input id="room_capacity" name="room_capacity" type="number" min="1" value="10">
            </div>
          </div>
          <div class="h-field">
            <label for="room_equipment">Ausstattung</label>
            <input id="room_equipment" name="room_equipment" type="text">
          </div>
          <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Raum anlegen</button>
        </form>

        <hr style="border:none; border-top:1px solid var(--mosaic-line); margin:16px 0;">

        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= mh(mCsrfToken()) ?>">
          <input type="hidden" name="sec" value="rooms">
          <input type="hidden" name="action" value="book_room">
          <div class="h-field">
            <label for="room_id">Raum *</label>
            <select id="room_id" name="room_id" required>
              <?php foreach ($rooms as $rm): ?>
                <option value="<?= mh((string) $rm['id']) ?>"><?= mh((string) $rm['name']) ?> (max. <?= (int) $rm['capacity'] ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="grid-3">
            <div class="h-field">
              <label for="booking_date">Datum</label>
              <input id="booking_date" name="booking_date" type="date" value="<?= mh(date('Y-m-d')) ?>">
            </div>
            <div class="h-field">
              <label for="start_time">Von</label>
              <input id="start_time" name="start_time" type="time" value="13:15">
            </div>
            <div class="h-field">
              <label for="end_time">Bis</label>
              <input id="end_time" name="end_time" type="time" value="14:00">
            </div>
          </div>
          <div class="h-field">
            <label for="purpose">Zweck *</label>
            <input id="purpose" name="purpose" type="text" required>
          </div>
          <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Raum reservieren</button>
        </form>
      </div>

      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.15rem; color:var(--mosaic-plum);">Raumbuchungen</h2>
        <?php foreach ($bookings as $b): ?>
          <div class="event-card">
            <div class="event-top">
              <span class="tag"><?= mh((string) ($b['room_name'] ?? $b['room_id'])) ?></span>
              <small style="color:var(--mosaic-muted);"><?= mh((string) $b['booking_date']) ?> · <?= mh((string) $b['start_time']) ?>–<?= mh((string) $b['end_time']) ?></small>
            </div>
            <strong><?= mh((string) $b['purpose']) ?></strong>
            <div style="font-size:0.84rem; color:var(--mosaic-muted);">Gebucht von: <?= mh((string) $b['booked_by']) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endif; ?>
</main>
</body>
</html>