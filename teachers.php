<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicStartSession();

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

function isTeacherValidId(string $id): bool
{
    return (bool) preg_match('/^[a-zA-Z0-9_-]{1,40}$/', $id);
}

function isTeacherValidDate(string $d): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
        return false;
    }
    [$y, $m, $day] = array_map('intval', explode('-', $d));
    return checkdate($m, $day, $y);
}

function isActiveTeacher(PDO $db, string $username): ?string
{
    $user = strtolower(trim($username));
    if ($user === '') {
        return null;
    }
    $stmt = $db->prepare(
        "SELECT `username`, `role`, `active` FROM `mosaic_users` WHERE LOWER(`username`) = :u LIMIT 1"
    );
    $stmt->execute([':u' => $user]);
    $row = $stmt->fetch();
    if (!$row || (int) ($row['active'] ?? 0) !== 1 || strtolower((string) ($row['role'] ?? '')) !== 'teacher') {
        return null;
    }
    return strtolower((string) $row['username']);
}

function authenticateTeacher(PDO $db, string $username, string $password): ?string
{
    $user = strtolower(trim($username));
    if ($user === '' || $password === '' || !verifyDbCredentials($user, $password)) {
        return null;
    }
    return isActiveTeacher($db, $user);
}

$db = mosaicDb();
$notices = [];
$errors = [];

if (isset($_GET['logout'])) {
    if (!empty($_SESSION['mosaic_teacher_user'])) {
        mosaicWriteAuditLog($db, (string) $_SESSION['mosaic_teacher_user'], 'auth.teacher_logout', 'session', '', 'Lehrer-Logout');
    }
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
        $verifiedTeacher = authenticateTeacher($db, $u, $p);
        if ($verifiedTeacher === null) {
            $errors[] = 'Login fehlgeschlagen. Dieses Portal ist ausschließlich für Lehrkräfte (Rolle: teacher) freigeschaltet.';
        } else {
            session_regenerate_id(true);
            $_SESSION['mosaic_teacher_user'] = $verifiedTeacher;
            mosaicWriteAuditLog($db, $verifiedTeacher, 'auth.teacher_login', 'session', $verifiedTeacher, 'Lehrer-Login');
            header('Location: teachers.php');
            exit;
        }
    }
}

$teacherUser = null;
if (!empty($_SESSION['mosaic_teacher_user']) && is_string($_SESSION['mosaic_teacher_user'])) {
    $teacherUser = isActiveTeacher($db, $_SESSION['mosaic_teacher_user']);
    if ($teacherUser === null) {
        unset($_SESSION['mosaic_teacher_user']);
    }
}

$allowedSlots = ['1. Pause', '2. Pause', 'Mittagspause', 'Nachmittag'];

if ($teacherUser !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if (!verifyTeacherCsrf()) {
        $errors[] = 'Sicherheitstoken abgelaufen. Bitte erneut versuchen.';
    } else {
        try {
            if ($action === 'teacher_add_duty') {
                $dutyDate = trim((string) ($_POST['duty_date'] ?? date('Y-m-d')));
                $slot = trim((string) ($_POST['break_slot'] ?? '1. Pause'));
                $personName = trim((string) ($_POST['person_name'] ?? ''));
                $roomOrArea = trim((string) ($_POST['room_or_area'] ?? 'Mosaic-Raum'));
                $notes = trim((string) ($_POST['notes'] ?? ''));

                if (!isTeacherValidDate($dutyDate) || $personName === '') {
                    $errors[] = 'Bitte ein gültiges Datum (JJJJ-MM-TT) und deinen Namen/Kürzel angeben.';
                } else {
                    if (!in_array($slot, $allowedSlots, true)) {
                        $slot = '1. Pause';
                    }
                    $did = 'brk_' . bin2hex(random_bytes(5));
                    $stmt = $db->prepare(
                        "INSERT INTO `mosaic_break_duty` (`id`, `duty_date`, `break_slot`, `person_name`, `person_role`, `room_or_area`, `notes`)
                         VALUES (:id, :d, :slot, :name, 'Lehrkraft', :room, :notes)"
                    );
                    $stmt->execute([
                        ':id' => $did,
                        ':d' => $dutyDate,
                        ':slot' => $slot,
                        ':name' => $personName,
                        ':room' => $roomOrArea !== '' ? $roomOrArea : 'Mosaic-Raum',
                        ':notes' => $notes,
                    ]);
                    mosaicWriteAuditLog($db, $teacherUser, 'teacher.duty.create', 'break_duty', $did, $slot . ' – ' . $personName);
                    $notices[] = 'Pausen-Eintrag gespeichert.';
                }
            } elseif ($action === 'teacher_delete_duty') {
                $dutyId = (string) ($_POST['duty_id'] ?? '');
                if (!isTeacherValidId($dutyId)) {
                    $errors[] = 'Ungültige Eintrags-ID.';
                } else {
                    $stmt = $db->prepare("DELETE FROM `mosaic_break_duty` WHERE `id` = :id");
                    $stmt->execute([':id' => $dutyId]);
                    mosaicWriteAuditLog($db, $teacherUser, 'teacher.duty.delete', 'break_duty', $dutyId, 'Pausen-Eintrag entfernt');
                    $notices[] = 'Pausen-Eintrag entfernt.';
                }
            } elseif ($action === 'teacher_add_classbook') {
                $entryDate = trim((string) ($_POST['entry_date'] ?? date('Y-m-d')));
                $slotLabel = trim((string) ($_POST['slot_label'] ?? '1. Pause'));
                $groupOrClass = trim((string) ($_POST['group_or_class'] ?? 'Safe Space'));
                $roomLabel = trim((string) ($_POST['room_label'] ?? 'Mosaic-Raum'));
                $moodTag = trim((string) ($_POST['mood_tag'] ?? 'Ruhig & offen'));
                $topicSummary = trim((string) ($_POST['topic_summary'] ?? ''));
                $notes = trim((string) ($_POST['notes'] ?? ''));
                $followUp = trim((string) ($_POST['follow_up'] ?? ''));

                if (!mosaicHasPermission($db, $teacherUser, 'classbook.create')) {
                    $errors[] = 'Keine Berechtigung zum Erstellen von Klassenbucheinträgen.';
                } elseif (!isTeacherValidDate($entryDate) || $topicSummary === '') {
                    $errors[] = 'Bitte ein gültiges Datum (JJJJ-MM-TT) und ein Thema für den Klassenbuch-Eintrag angeben.';
                } else {
                    $attendees = array_values(array_filter(array_map(
                        static fn(string $s): string => trim($s),
                        explode(',', (string) ($_POST['attendees_csv'] ?? ''))
                    ), static fn(string $s): bool => $s !== ''));

                    $cbId = 'cb_' . bin2hex(random_bytes(5));
                    $stmt = $db->prepare(
                        "INSERT INTO `mosaic_classbook_entries`
                          (`id`, `entry_date`, `slot_label`, `group_or_class`, `room_label`, `author_user`, `mood_tag`, `topic_summary`, `notes`, `follow_up`, `attendees_json`, `visible_to_students`, `visible_to_parents`)
                         VALUES
                          (:id, :d, :slot, :grp, :room, :auth, :mood, :topic, :notes, :follow, :att, :vis_s, :vis_p)"
                    );
                    $stmt->execute([
                        ':id' => $cbId,
                        ':d' => $entryDate,
                        ':slot' => $slotLabel !== '' ? $slotLabel : '1. Pause',
                        ':grp' => $groupOrClass !== '' ? $groupOrClass : 'Safe Space',
                        ':room' => $roomLabel !== '' ? $roomLabel : 'Mosaic-Raum',
                        ':auth' => $teacherUser,
                        ':mood' => $moodTag !== '' ? $moodTag : 'Ruhig & offen',
                        ':topic' => $topicSummary,
                        ':notes' => $notes,
                        ':follow' => $followUp,
                        ':att' => json_encode($attendees, JSON_UNESCAPED_UNICODE),
                        ':vis_s' => !empty($_POST['visible_to_students']) ? 1 : 0,
                        ':vis_p' => !empty($_POST['visible_to_parents']) ? 1 : 0,
                    ]);
                    mosaicWriteAuditLog($db, $teacherUser, 'teacher.classbook.create', 'classbook', $cbId, $topicSummary);
                    $notices[] = 'Safe-Space-Klassenbuch-Eintrag gespeichert.';
                }
            }
        } catch (Throwable $ex) {
            $errors[] = 'Fehler beim Speichern: ' . $ex->getMessage();
        }
    }
}

$duties = [];
$classbookEntries = [];
if ($teacherUser !== null) {
    $duties = $db->query("SELECT * FROM `mosaic_break_duty` ORDER BY `duty_date` DESC, `break_slot` ASC, `person_name` ASC")->fetchAll();
    if (mosaicHasPermission($db, $teacherUser, 'classbook.view')) {
        $classbookEntries = $db->query("SELECT * FROM `mosaic_classbook_entries` ORDER BY `entry_date` DESC, `created_at` DESC LIMIT 25")->fetchAll();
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
  <title>Mosaic – Lehrer-Portal (Pausen &amp; Klassenbuch)</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .t-field { margin-bottom: 12px; min-width: 0; }
    .t-field label { display: block; font-weight: 600; font-size: 0.88rem; margin-bottom: 4px; }
    .t-field input, .t-field select, .t-field textarea {
      width: 100%;
      max-width: 100%;
      padding: 9px 11px;
      border: 1px solid #d5c7d0;
      border-radius: 10px;
      font-family: inherit;
      font-size: 0.94rem;
      background: #fff;
    }
    .t-alert { padding: 12px 14px; border-radius: 12px; margin-top: 14px; font-weight: 600; overflow-wrap: anywhere; }
    .t-alert--ok { background: #eaf7ef; color: #165b33; border: 1px solid #b7e4c7; }
    .t-alert--err { background: #fdecec; color: #8c1c23; border: 1px solid #f5c2c7; }
    .duty-item {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 12px;
      flex-wrap: wrap;
      padding: 12px 14px;
      border: 1px solid var(--mosaic-line);
      border-radius: 12px;
      background: #fff;
      margin-bottom: 10px;
      min-width: 0;
      overflow-wrap: anywhere;
    }
    body.a11y-large-text { font-size: 1.12rem; }
    body.a11y-high-contrast .surface,
    body.a11y-high-contrast .duty-item {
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
<body class="<?= th(implode(' ', $bodyClasses)) ?>">
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="index.php">
      <span class="brand-mark" aria-hidden="true">M</span>
      <span>
        Mosaic – Lehrer-Portal
        <span class="brand-sub">Pausenbesetzung &amp; Safe-Space-Klassenbuch</span>
      </span>
    </a>
    <nav aria-label="Navigation">
      <ul class="nav-list">
        <li><a href="index.php">Startseite</a></li>
        <li><a href="mosaic_hub.php">Hilfe &amp; Hub</a></li>
        <li><a href="portal_insights.php">Barrierefreiheit</a></li>
        <li><a href="student_parent.php">Schüler &amp; Eltern</a></li>
        <li><a href="display.php">Monitor-Board</a></li>
        <?php if ($teacherUser !== null): ?>
          <li><a class="nav-pill" href="teachers.php?logout=1">Logout (<?= th($teacherUser) ?>)</a></li>
        <?php endif; ?>
      </ul>
    </nav>
  </div>
</header>

<main class="container" style="padding-bottom:56px;">
  <?php foreach ($notices as $n): ?>
    <div class="t-alert t-alert--ok"><?= th($n) ?></div>
  <?php endforeach; ?>
  <?php foreach ($errors as $e): ?>
    <div class="t-alert t-alert--err"><?= th($e) ?></div>
  <?php endforeach; ?>

  <?php if ($teacherUser === null): ?>
    <div class="surface" style="max-width:440px; margin:40px auto;">
      <span class="tag">Geschützter Lehrerbereich</span>
      <h1 style="margin:10px 0 6px; font-size:1.35rem; color:var(--mosaic-plum);">Lehrer-Login</h1>
      <p style="margin:0 0 16px; color:var(--mosaic-muted); font-size:0.92rem;">
        Nur Accounts mit der Rolle <code>teacher</code> haben Zugriff auf den Pausenplan und das Safe-Space-Klassenbuch.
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
          Als Lehrkraft einloggen
        </button>
      </form>
    </div>
  <?php else: ?>
    <section class="section">
      <div class="grid-2">
        <div class="surface">
          <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Pausen-Anwesenheit eintragen</h2>
          <form method="post">
            <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
            <input type="hidden" name="action" value="teacher_add_duty">

            <div class="grid-2">
              <div class="t-field">
                <label for="t_duty_date">Datum *</label>
                <input id="t_duty_date" name="duty_date" type="date" required value="<?= th(date('Y-m-d')) ?>">
              </div>
              <div class="t-field">
                <label for="t_break_slot">Pause</label>
                <select id="t_break_slot" name="break_slot">
                  <?php foreach ($allowedSlots as $sl): ?>
                    <option value="<?= th($sl) ?>"><?= th($sl) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>
            <div class="grid-2">
              <div class="t-field">
                <label for="t_person_name">Lehrkraft / Name *</label>
                <input id="t_person_name" name="person_name" type="text" required placeholder="z. B. Frau Müller">
              </div>
              <div class="t-field">
                <label for="t_room">Bereich / Raum</label>
                <input id="t_room" name="room_or_area" type="text" value="Mosaic-Raum">
              </div>
            </div>
            <div class="t-field">
              <label for="t_notes">Hinweise</label>
              <textarea id="t_notes" name="notes" rows="2"></textarea>
            </div>
            <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Pausen-Eintrag speichern</button>
          </form>
        </div>

        <div class="surface">
          <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Aktuelle Pausenbesetzung</h2>
          <?php if (empty($duties)): ?>
            <p style="margin:0; color:var(--mosaic-muted);">Noch keine Pausen-Einträge vorhanden.</p>
          <?php else: ?>
            <?php foreach ($duties as $d): ?>
              <div class="duty-item">
                <div>
                  <span class="tag"><?= th((string) $d['break_slot']) ?></span>
                  <strong style="margin-left:6px;"><?= th((string) $d['person_name']) ?></strong>
                  <div style="font-size:0.84rem; color:var(--mosaic-muted);">
                    <?= th((string) $d['duty_date']) ?> · <?= th((string) $d['room_or_area']) ?>
                  </div>
                  <?php if ((string) $d['notes'] !== ''): ?>
                    <div style="font-size:0.88rem; margin-top:4px;"><?= th((string) $d['notes']) ?></div>
                  <?php endif; ?>
                </div>
                <form method="post" onsubmit="return confirm('Eintrag entfernen?');">
                  <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
                  <input type="hidden" name="action" value="teacher_delete_duty">
                  <input type="hidden" name="duty_id" value="<?= th((string) $d['id']) ?>">
                  <button class="btn" style="padding:6px 11px; font-size:0.84rem; background:#fff1f2; color:#9f1239; border-color:#fecdd3;" type="submit">
                    Entfernen
                  </button>
                </form>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>
    </section>

    <?php if (mosaicHasPermission($db, $teacherUser, 'classbook.create')): ?>
      <section class="section">
        <div class="surface">
          <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Safe-Space-Klassenbuch – Neuer Eintrag</h2>
          <form method="post">
            <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
            <input type="hidden" name="action" value="teacher_add_classbook">

            <div class="grid-3">
              <div class="t-field">
                <label for="t_cb_date">Datum *</label>
                <input id="t_cb_date" name="entry_date" type="date" required value="<?= th(date('Y-m-d')) ?>">
              </div>
              <div class="t-field">
                <label for="t_cb_slot">Pause / Zeitfenster</label>
                <input id="t_cb_slot" name="slot_label" type="text" value="1. Pause">
              </div>
              <div class="t-field">
                <label for="t_cb_grp">Gruppe / Klasse</label>
                <input id="t_cb_grp" name="group_or_class" type="text" value="Safe Space">
              </div>
            </div>
            <div class="grid-3">
              <div class="t-field">
                <label for="t_cb_room">Raum</label>
                <input id="t_cb_room" name="room_label" type="text" value="Mosaic-Raum">
              </div>
              <div class="t-field">
                <label for="t_cb_mood">Stimmung / Atmosphäre</label>
                <input id="t_cb_mood" name="mood_tag" type="text" value="Ruhig &amp; offen">
              </div>
              <div class="t-field">
                <label for="t_cb_att">Teilnehmende / Kürzel (kommagetrennt)</label>
                <input id="t_cb_att" name="attendees_csv" type="text" placeholder="z. B. 7b-Runde, Leonie K.">
              </div>
            </div>
            <div class="t-field">
              <label for="t_cb_topic">Thema / Anlass *</label>
              <input id="t_cb_topic" name="topic_summary" type="text" required placeholder="z. B. Offene Gesprächsrunde">
            </div>
            <div class="grid-2">
              <div class="t-field">
                <label for="t_cb_notes">Notizen / Verlauf</label>
                <textarea id="t_cb_notes" name="notes" rows="2"></textarea>
              </div>
              <div class="t-field">
                <label for="t_cb_follow">Nachfasspunkt</label>
                <textarea id="t_cb_follow" name="follow_up" rows="2"></textarea>
              </div>
            </div>
            <div style="display:flex; gap:18px; flex-wrap:wrap; margin-bottom:14px;">
              <label style="display:inline-flex; align-items:center; gap:6px; font-weight:600; font-size:0.9rem;">
                <input type="checkbox" name="visible_to_students" checked>
                Für Schüler*innen sichtbar
              </label>
              <label style="display:inline-flex; align-items:center; gap:6px; font-weight:600; font-size:0.9rem;">
                <input type="checkbox" name="visible_to_parents">
                Für Eltern sichtbar
              </label>
            </div>
            <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Klassenbuch-Eintrag speichern</button>
          </form>
        </div>
      </section>
    <?php endif; ?>

    <?php if (mosaicHasPermission($db, $teacherUser, 'classbook.view')): ?>
      <section class="section">
        <div class="surface">
          <h2 style="margin:0 0 12px; font-size:1.15rem; color:var(--mosaic-plum);">Aktuelle Klassenbuch-Protokolle</h2>
          <?php if (empty($classbookEntries)): ?>
            <p style="margin:0; color:var(--mosaic-muted);">Noch keine Klassenbuch-Einträge vorhanden.</p>
          <?php else: ?>
            <?php foreach ($classbookEntries as $cb):
                $attList = json_decode((string) ($cb['attendees_json'] ?? '[]'), true);
            ?>
              <div class="duty-item">
                <div>
                  <span class="tag"><?= th((string) $cb['entry_date']) ?> · <?= th((string) $cb['slot_label']) ?></span>
                  <span class="tag" style="margin-left:4px;"><?= th((string) $cb['mood_tag']) ?></span>
                  <strong style="margin-left:6px;"><?= th((string) $cb['topic_summary']) ?></strong>
                  <div style="font-size:0.84rem; color:var(--mosaic-muted); margin-top:4px;">
                    <?= th((string) $cb['group_or_class']) ?> · <?= th((string) $cb['room_label']) ?> · Autor: <?= th((string) $cb['author_user']) ?>
                  </div>
                  <?php if (is_array($attList) && !empty($attList)): ?>
                    <div style="font-size:0.85rem; color:var(--mosaic-muted); margin-top:4px;">Teilnahme: <?= th(implode(', ', array_map('strval', $attList))) ?></div>
                  <?php endif; ?>
                  <?php if ((string) $cb['notes'] !== ''): ?>
                    <div style="font-size:0.9rem; margin-top:6px;"><?= nl2br(th((string) $cb['notes'])) ?></div>
                  <?php endif; ?>
                  <?php if ((string) $cb['follow_up'] !== ''): ?>
                    <div style="font-size:0.88rem; color:var(--mosaic-wine); margin-top:4px;"><strong>Nachfassen:</strong> <?= th((string) $cb['follow_up']) ?></div>
                  <?php endif; ?>
                </div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </section>
    <?php endif; ?>
  <?php endif; ?>
</main>
</body>
</html>