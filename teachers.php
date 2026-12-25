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

function authenticateTeacher(string $username, string $password): ?string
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

    if (strtolower((string) ($row['role'] ?? '')) !== 'teacher') {
        return null;
    }

    return (string) $row['username'];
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
        $verifiedTeacher = authenticateTeacher($u, $p);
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

$currentTeacher = $_SESSION['mosaic_teacher_user'] ?? null;
if ($currentTeacher !== null && authenticateTeacher((string) $currentTeacher, '') === null) {
    $uStmt = $db->prepare("SELECT `role`, `active` FROM `mosaic_users` WHERE LOWER(`username`) = :u LIMIT 1");
    $uStmt->execute([':u' => strtolower((string) $currentTeacher)]);
    $uCheck = $uStmt->fetch();
    if (!$uCheck || (int) ($uCheck['active'] ?? 0) !== 1 || strtolower((string) ($uCheck['role'] ?? '')) !== 'teacher') {
        unset($_SESSION['mosaic_teacher_user']);
        $currentTeacher = null;
    }
}

if ($currentTeacher !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if (!verifyTeacherCsrf()) {
        $errors[] = 'Sicherheitstoken abgelaufen. Bitte Seite neu laden.';
    } else {
        try {
            if ($action === 'add_teacher_duty') {
                $person = trim((string) ($_POST['person_name'] ?? ''));
                $dutyDate = trim((string) ($_POST['duty_date'] ?? date('Y-m-d')));
                if ($person === '' || $dutyDate === '') {
                    $errors[] = 'Bitte Datum und Name der Lehrkraft angeben.';
                } else {
                    $did = 'brk_' . bin2hex(random_bytes(5));
                    $stmt = $db->prepare(
                        "INSERT INTO `mosaic_break_duty` (`id`, `duty_date`, `break_slot`, `person_name`, `person_role`, `room_or_area`, `notes`)
                         VALUES (:id, :d, :slot, :name, 'Lehrkraft', :room, :notes)"
                    );
                    $stmt->execute([
                        ':id' => $did,
                        ':d' => $dutyDate,
                        ':slot' => trim((string) ($_POST['break_slot'] ?? '1. Pause')) ?: '1. Pause',
                        ':name' => $person,
                        ':room' => trim((string) ($_POST['room_or_area'] ?? 'Mosaic-Raum')) ?: 'Mosaic-Raum',
                        ':notes' => trim((string) ($_POST['notes'] ?? '')),
                    ]);
                    mosaicWriteAuditLog($db, (string) $currentTeacher, 'duty.create', 'break_duty', $did, $person);
                    $notices[] = 'Pausen-Teilnahme eingetragen.';
                }
            } elseif ($action === 'delete_teacher_duty') {
                $did = (string) ($_POST['duty_id'] ?? '');
                $stmt = $db->prepare("DELETE FROM `mosaic_break_duty` WHERE `id` = :id");
                $stmt->execute([':id' => $did]);
                mosaicWriteAuditLog($db, (string) $currentTeacher, 'duty.delete', 'break_duty', $did, 'Eintrag gelöscht');
                $notices[] = 'Pausen-Eintrag gelöscht.';
            } elseif ($action === 'add_classbook_entry') {
                $topic = trim((string) ($_POST['topic_summary'] ?? ''));
                $entryDate = trim((string) ($_POST['entry_date'] ?? date('Y-m-d')));
                if ($topic === '' || $entryDate === '') {
                    $errors[] = 'Bitte Datum und Thema/Anlass für den Klassenbuch-Eintrag angeben.';
                } else {
                    $cbId = 'cb_' . bin2hex(random_bytes(5));
                    $attendees = array_values(array_filter(array_map(
                        static fn(string $s): string => trim($s),
                        explode(',', (string) ($_POST['attendees_csv'] ?? ''))
                    ), static fn(string $s): bool => $s !== ''));

                    $stmt = $db->prepare(
                        "INSERT INTO `mosaic_classbook_entries`
                          (`id`, `entry_date`, `slot_label`, `group_or_class`, `room_label`, `author_user`, `mood_tag`, `topic_summary`, `notes`, `follow_up`, `attendees_json`, `visible_to_students`, `visible_to_parents`)
                         VALUES
                          (:id, :d, :slot, :grp, :room, :auth, :mood, :topic, :notes, :follow, :att, :vis_s, :vis_p)"
                    );
                    $stmt->execute([
                        ':id' => $cbId,
                        ':d' => $entryDate,
                        ':slot' => trim((string) ($_POST['slot_label'] ?? '1. Pause')) ?: '1. Pause',
                        ':grp' => trim((string) ($_POST['group_or_class'] ?? 'Safe Space')) ?: 'Safe Space',
                        ':room' => trim((string) ($_POST['room_label'] ?? 'Mosaic-Raum')) ?: 'Mosaic-Raum',
                        ':auth' => (string) $currentTeacher,
                        ':mood' => trim((string) ($_POST['mood_tag'] ?? 'Ruhig & offen')) ?: 'Ruhig & offen',
                        ':topic' => $topic,
                        ':notes' => trim((string) ($_POST['notes'] ?? '')),
                        ':follow' => trim((string) ($_POST['follow_up'] ?? '')),
                        ':att' => json_encode($attendees, JSON_UNESCAPED_UNICODE),
                        ':vis_s' => !empty($_POST['visible_to_students']) ? 1 : 0,
                        ':vis_p' => !empty($_POST['visible_to_parents']) ? 1 : 0,
                    ]);
                    mosaicWriteAuditLog($db, (string) $currentTeacher, 'classbook.create', 'classbook', $cbId, $topic);
                    $notices[] = 'Safe-Space-Klassenbuch-Eintrag gespeichert.';
                }
            } elseif ($action === 'delete_classbook_entry') {
                $cbId = (string) ($_POST['entry_id'] ?? '');
                $stmt = $db->prepare("DELETE FROM `mosaic_classbook_entries` WHERE `id` = :id");
                $stmt->execute([':id' => $cbId]);
                mosaicWriteAuditLog($db, (string) $currentTeacher, 'classbook.delete', 'classbook', $cbId, 'Eintrag gelöscht');
                $notices[] = 'Klassenbuch-Eintrag gelöscht.';
            }
        } catch (Throwable $ex) {
            $errors[] = 'Datenbankfehler: ' . $ex->getMessage();
        }
    }
}

$duties = [];
$classbookEntries = [];
if ($currentTeacher !== null) {
    $duties = $db->query(
        "SELECT * FROM `mosaic_break_duty` ORDER BY `duty_date` DESC, `break_slot` ASC, `person_name` ASC"
    )->fetchAll();
    $classbookEntries = $db->query(
        "SELECT * FROM `mosaic_classbook_entries` ORDER BY `entry_date` DESC, `created_at` DESC"
    )->fetchAll();
}
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Mosaic – Lehrer-Portal (Pausen &amp; Safe-Space-Klassenbuch)</title>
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
    .duty-card {
      border: 1px solid var(--mosaic-line);
      border-radius: 12px;
      padding: 12px 14px;
      background: #fff;
      margin-bottom: 10px;
      min-width: 0;
      overflow-wrap: anywhere;
    }
  </style>
</head>
<body>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="index.php">
      <span class="brand-mark" aria-hidden="true">M</span>
      <span>
        Lehrer-Portal Mosaic
        <span class="brand-sub">Pausen-Teilnahmen &amp; Safe-Space-Klassenbuch</span>
      </span>
    </a>
    <nav aria-label="Navigation">
      <ul class="nav-list">
        <li><a href="index.php">Startseite</a></li>
        <li><a href="mosaic_hub.php">Hub</a></li>
        <li><a href="student_parent.php">Schüler &amp; Eltern</a></li>
        <li><a href="display.php">Monitor-Board</a></li>
        <?php if ($currentTeacher !== null): ?>
          <li><a class="nav-pill" href="teachers.php?logout=1">Logout (<?= th((string) $currentTeacher) ?>)</a></li>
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

  <?php if ($currentTeacher === null): ?>
    <div class="surface" style="max-width:440px; margin:40px auto;">
      <span class="tag">Getrennter Zugang</span>
      <h1 style="margin:10px 0 6px; font-size:1.35rem; color:var(--mosaic-plum);">Lehrer-Login</h1>
      <p style="margin:0 0 16px; color:var(--mosaic-muted); font-size:0.92rem;">
        Bitte mit einem Lehrkräfte-Account (Rolle <code>teacher</code>) anmelden. Team- und Admin-Zugänge sind von diesem Portal getrennt.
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
    <section class="section">
      <div class="section-head">
        <h2>Pausen-Teilnahmen eintragen &amp; einsehen</h2>
        <p>Lege fest, wann du oder andere Lehrkräfte im Safe Space / Mosaic-Bereich anwesend sind.</p>
      </div>

      <div class="grid-2">
        <div class="surface">
          <h3 style="margin:0 0 12px; font-size:1.1rem; color:var(--mosaic-plum);">Neue Pausen-Teilnahme</h3>
          <form method="post">
            <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
            <input type="hidden" name="action" value="add_teacher_duty">

            <div class="grid-2">
              <div class="t-field">
                <label for="td_date">Datum *</label>
                <input id="td_date" name="duty_date" type="date" required value="<?= th(date('Y-m-d')) ?>">
              </div>
              <div class="t-field">
                <label for="td_slot">Pause / Zeitfenster</label>
                <select id="td_slot" name="break_slot">
                  <option value="1. Pause">1. Pause</option>
                  <option value="2. Pause">2. Pause</option>
                  <option value="Mittagspause">Mittagspause</option>
                  <option value="Nachmittag">Nachmittag</option>
                </select>
              </div>
            </div>

            <div class="grid-2">
              <div class="t-field">
                <label for="td_person">Name der Lehrkraft *</label>
                <input id="td_person" name="person_name" type="text" required placeholder="z. B. Frau Wagner">
              </div>
              <div class="t-field">
                <label for="td_room">Raum / Bereich</label>
                <input id="td_room" name="room_or_area" type="text" value="Mosaic-Raum">
              </div>
            </div>

            <div class="t-field">
              <label for="td_notes">Hinweise (optional)</label>
              <textarea id="td_notes" name="notes" rows="2" placeholder="z. B. offene Gesprächsrunde, Spiele, Lernzeit"></textarea>
            </div>

            <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Pausen-Teilnahme speichern</button>
          </form>
        </div>

        <div class="surface">
          <h3 style="margin:0 0 12px; font-size:1.1rem; color:var(--mosaic-plum);">Eingetragene Pausen-Teilnahmen</h3>
          <?php if (empty($duties)): ?>
            <p style="margin:0; color:var(--mosaic-muted);">Noch keine Pausen-Teilnahmen hinterlegt.</p>
          <?php else: ?>
            <?php foreach ($duties as $d): ?>
              <div class="duty-card">
                <div class="event-top">
                  <div>
                    <span class="tag"><?= th((string) $d['break_slot']) ?></span>
                    <strong style="margin-left:6px;"><?= th((string) $d['person_name']) ?></strong>
                  </div>
                  <form method="post" onsubmit="return confirm('Pausen-Eintrag löschen?');">
                    <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
                    <input type="hidden" name="action" value="delete_teacher_duty">
                    <input type="hidden" name="duty_id" value="<?= th((string) $d['id']) ?>">
                    <button class="btn" style="padding:5px 10px; font-size:0.82rem; background:#fff1f2; color:#9f1239; border-color:#fecdd3;" type="submit">Löschen</button>
                  </form>
                </div>
                <div style="font-size:0.86rem; color:var(--mosaic-muted);">
                  <?= th((string) $d['duty_date']) ?> · <?= th((string) $d['room_or_area']) ?>
                </div>
                <?php if ((string) $d['notes'] !== ''): ?>
                  <div style="font-size:0.9rem; margin-top:4px;"><?= th((string) $d['notes']) ?></div>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>
    </section>

    <section class="section">
      <div class="section-head">
        <h2>Safe-Space-Klassenbuch</h2>
        <p>Dokumentation von Safe-Space-Runden, Stimmung, Themen, Nachfasspunkten und Sichtbarkeit für Schüler bzw. Eltern.</p>
      </div>

      <div class="grid-2">
        <div class="surface">
          <h3 style="margin:0 0 12px; font-size:1.1rem; color:var(--mosaic-plum);">Neuer Safe-Space-Eintrag</h3>
          <form method="post">
            <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
            <input type="hidden" name="action" value="add_classbook_entry">

            <div class="grid-3">
              <div class="t-field">
                <label for="tcb_date">Datum *</label>
                <input id="tcb_date" name="entry_date" type="date" required value="<?= th(date('Y-m-d')) ?>">
              </div>
              <div class="t-field">
                <label for="tcb_slot">Pause / Zeitfenster</label>
                <input id="tcb_slot" name="slot_label" type="text" value="1. Pause">
              </div>
              <div class="t-field">
                <label for="tcb_grp">Gruppe / Klasse</label>
                <input id="tcb_grp" name="group_or_class" type="text" value="Safe Space">
              </div>
            </div>

            <div class="grid-3">
              <div class="t-field">
                <label for="tcb_room">Raum</label>
                <input id="tcb_room" name="room_label" type="text" value="Mosaic-Raum">
              </div>
              <div class="t-field">
                <label for="tcb_mood">Stimmung</label>
                <input id="tcb_mood" name="mood_tag" type="text" value="Ruhig &amp; offen">
              </div>
              <div class="t-field">
                <label for="tcb_att">Teilnahme / Kürzel (kommagetrennt)</label>
                <input id="tcb_att" name="attendees_csv" type="text" placeholder="z. B. Leonie K., 7b-Runde">
              </div>
            </div>

            <div class="t-field">
              <label for="tcb_topic">Thema / Anlass *</label>
              <input id="tcb_topic" name="topic_summary" type="text" required placeholder="z. B. Rückzugszeit &amp; Gruppenregeln">
            </div>

            <div class="t-field">
              <label for="tcb_notes">Verlauf / Notizen</label>
              <textarea id="tcb_notes" name="notes" rows="2"></textarea>
            </div>

            <div class="t-field">
              <label for="tcb_follow">Nachfasspunkt</label>
              <textarea id="tcb_follow" name="follow_up" rows="2"></textarea>
            </div>

            <div style="display:flex; gap:16px; flex-wrap:wrap; margin-bottom:14px;">
              <label style="display:inline-flex; align-items:center; gap:6px; font-weight:600; font-size:0.88rem;">
                <input type="checkbox" name="visible_to_students" checked>
                Für Schüler sichtbar
              </label>
              <label style="display:inline-flex; align-items:center; gap:6px; font-weight:600; font-size:0.88rem;">
                <input type="checkbox" name="visible_to_parents">
                Für Eltern sichtbar
              </label>
            </div>

            <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Klassenbuch-Eintrag speichern</button>
          </form>
        </div>

        <div class="surface">
          <h3 style="margin:0 0 12px; font-size:1.1rem; color:var(--mosaic-plum);">Aktuelle Klassenbuch-Einträge</h3>
          <?php if (empty($classbookEntries)): ?>
            <p style="margin:0; color:var(--mosaic-muted);">Noch keine Einträge im Safe-Space-Klassenbuch vorhanden.</p>
          <?php else: ?>
            <?php foreach ($classbookEntries as $cb):
                $attList = json_decode((string) ($cb['attendees_json'] ?? '[]'), true);
            ?>
              <div class="duty-card">
                <div class="event-top">
                  <div>
                    <span class="tag"><?= th((string) $cb['entry_date']) ?> · <?= th((string) $cb['slot_label']) ?></span>
                    <span class="tag" style="margin-left:4px;"><?= th((string) $cb['mood_tag']) ?></span>
                  </div>
                  <form method="post" onsubmit="return confirm('Klassenbuch-Eintrag löschen?');">
                    <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
                    <input type="hidden" name="action" value="delete_classbook_entry">
                    <input type="hidden" name="entry_id" value="<?= th((string) $cb['id']) ?>">
                    <button class="btn" style="padding:5px 10px; font-size:0.82rem; background:#fff1f2; color:#9f1239; border-color:#fecdd3;" type="submit">Löschen</button>
                  </form>
                </div>
                <strong><?= th((string) $cb['topic_summary']) ?></strong>
                <div style="font-size:0.84rem; color:var(--mosaic-muted); margin-top:3px;">
                  <?= th((string) $cb['group_or_class']) ?> · <?= th((string) $cb['room_label']) ?> · Von: <?= th((string) $cb['author_user']) ?>
                  · Schüler: <?= (int) $cb['visible_to_students'] === 1 ? 'Ja' : 'Nein' ?>
                  · Eltern: <?= (int) $cb['visible_to_parents'] === 1 ? 'Ja' : 'Nein' ?>
                </div>
                <?php if (is_array($attList) && !empty($attList)): ?>
                  <div style="font-size:0.85rem; color:var(--mosaic-muted); margin-top:4px;">Teilnahme: <?= th(implode(', ', array_map('strval', $attList))) ?></div>
                <?php endif; ?>
                <?php if ((string) $cb['notes'] !== ''): ?>
                  <p style="margin:6px 0 0; font-size:0.9rem;"><?= nl2br(th((string) $cb['notes'])) ?></p>
                <?php endif; ?>
                <?php if ((string) $cb['follow_up'] !== ''): ?>
                  <p style="margin:4px 0 0; font-size:0.88rem; color:var(--mosaic-wine);"><strong>Nachfassen:</strong> <?= th((string) $cb['follow_up']) ?></p>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>
    </section>
  <?php endif; ?>
</main>
</body>
</html>