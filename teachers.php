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
    if (empty($_SESSION['t_csrf_token'])) {
        $_SESSION['t_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['t_csrf_token'];
}

function verifyTCsrf(): bool
{
    $token = $_POST['csrf_token'] ?? '';
    return is_string($token) && hash_equals(tCsrfToken(), $token);
}

$db = mosaicDb();
$notices = [];
$errors = [];
$disambiguationPrompt = null;

if (isset($_GET['logout'])) {
    if (!empty($_SESSION['mosaic_teacher_user'])) {
        mosaicWriteAuditLog($db, (string) $_SESSION['mosaic_teacher_user'], 'auth.teacher_logout', 'session', '', 'Logout Lehrer-Portal');
    }
    unset($_SESSION['mosaic_teacher_user'], $_SESSION['mosaic_teacher_role']);
    header('Location: teachers.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'teacher_login') {
    if (!verifyTCsrf()) {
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
            if (!in_array($role, ['admin', 'editor', 'teacher'], true)) {
                $errors[] = 'Dieser Account hat keinen Zugang zum Lehrer-Portal.';
            } else {
                session_regenerate_id(true);
                $_SESSION['mosaic_teacher_user'] = $u;
                $_SESSION['mosaic_teacher_role'] = $role;
                mosaicWriteAuditLog($db, $u, 'auth.teacher_login', 'session', $u, 'Login Lehrer-Portal');
                header('Location: teachers.php');
                exit;
            }
        }
    }
}

$tUser = isset($_SESSION['mosaic_teacher_user']) && is_string($_SESSION['mosaic_teacher_user']) && $_SESSION['mosaic_teacher_user'] !== ''
    ? strtolower(trim($_SESSION['mosaic_teacher_user']))
    : null;

$allStudents = $tUser !== null
    ? $db->query("SELECT `id`, `first_name`, `last_name`, `display_name`, `class_label` FROM `mosaic_students` WHERE `active` = 1 ORDER BY `class_label` ASC, `last_name` ASC, `first_name` ASC")->fetchAll()
    : [];
$allClasses = $tUser !== null
    ? $db->query("SELECT * FROM `mosaic_classes` ORDER BY `sort_order` ASC, `class_name` ASC")->fetchAll()
    : [];

if ($tUser !== null && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'quick_classbook') {
    if (!verifyTCsrf()) {
        $errors[] = 'Sicherheitstoken abgelaufen.';
    } elseif (!mosaicHasPermission($db, $tUser, 'classbook.create')) {
        $errors[] = 'Keine Berechtigung zum Anlegen von Klassenbuch-Einträgen.';
    } else {
        $topic = trim((string) ($_POST['topic_summary'] ?? ''));
        $eDate = trim((string) ($_POST['entry_date'] ?? date('Y-m-d')));
        if ($topic === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $eDate)) {
            $errors[] = 'Bitte ein gültiges Datum und ein Thema angeben.';
        } else {
            $byId = [];
            foreach ($allStudents as $stRow) {
                $byId[(string) $stRow['id']] = $stRow;
            }

            $selectedStudentIds = [];
            if (!empty($_POST['selected_student_ids']) && is_array($_POST['selected_student_ids'])) {
                foreach ($_POST['selected_student_ids'] as $rawSid) {
                    $sid = trim((string) $rawSid);
                    if ($sid !== '' && isset($byId[$sid])) {
                        $selectedStudentIds[$sid] = $sid;
                    }
                }
            }

            $selectedClasses = [];
            if (!empty($_POST['selected_classes']) && is_array($_POST['selected_classes'])) {
                foreach ($_POST['selected_classes'] as $rawCls) {
                    $cVal = trim((string) $rawCls);
                    if ($cVal !== '') {
                        $selectedClasses[$cVal] = $cVal;
                    }
                }
            }

            $rawTokens = array_values(array_filter(array_map(
                static fn(string $s): string => trim($s),
                explode(',', (string) ($_POST['attendees_csv'] ?? ''))
            ), static fn(string $s): bool => $s !== ''));

            $resolved = mosaicResolveStudentMentions($rawTokens, $allStudents);
            foreach ($resolved['resolved_student_ids'] as $rSid) {
                if (isset($byId[$rSid])) {
                    $selectedStudentIds[$rSid] = $rSid;
                }
            }

            $forceSave = !empty($_POST['force_save_ambiguity']);

            if (!empty($resolved['ambiguous_groups']) && !$forceSave) {
                $disambiguationPrompt = [
                    'form_data' => [
                        'entry_date' => $eDate,
                        'slot_label' => trim((string) ($_POST['slot_label'] ?? '1. Pause')) ?: '1. Pause',
                        'group_or_class' => trim((string) ($_POST['group_or_class'] ?? 'Safe Space')) ?: 'Safe Space',
                        'room_label' => trim((string) ($_POST['room_label'] ?? 'Mosaic-Raum')) ?: 'Mosaic-Raum',
                        'mood_tag' => trim((string) ($_POST['mood_tag'] ?? 'Ruhig & offen')) ?: 'Ruhig & offen',
                        'topic_summary' => $topic,
                        'notes' => trim((string) ($_POST['notes'] ?? '')),
                        'follow_up' => trim((string) ($_POST['follow_up'] ?? '')),
                        'attendees_csv' => (string) ($_POST['attendees_csv'] ?? ''),
                        'selected_student_ids' => array_values($selectedStudentIds),
                        'selected_classes' => array_values($selectedClasses),
                        'visible_to_students' => !empty($_POST['visible_to_students']) ? 1 : 0,
                        'visible_to_parents' => !empty($_POST['visible_to_parents']) ? 1 : 0,
                    ],
                    'ambiguous_groups' => $resolved['ambiguous_groups'],
                ];
            } else {
                $attendeeLabels = [];
                foreach ($selectedClasses as $cLbl) {
                    $attendeeLabels[] = 'Klasse ' . $cLbl;
                }
                foreach ($selectedStudentIds as $sid) {
                    $stInfo = $byId[$sid];
                    $clsPart = trim((string) ($stInfo['class_label'] ?? ''));
                    $attendeeLabels[] = (string) $stInfo['display_name'] . ($clsPart !== '' ? ' (' . $clsPart . ')' : '');
                }
                foreach ($resolved['matched_labels'] as $mLbl) {
                    if (!in_array($mLbl, $attendeeLabels, true)) {
                        $attendeeLabels[] = $mLbl;
                    }
                }

                $groupOrClass = trim((string) ($_POST['group_or_class'] ?? ''));
                if ($groupOrClass === '' || $groupOrClass === 'Safe Space') {
                    if (!empty($selectedClasses)) {
                        $groupOrClass = implode(', ', array_values($selectedClasses));
                    } elseif (!empty($selectedStudentIds)) {
                        $clsSet = [];
                        foreach ($selectedStudentIds as $sid) {
                            $cL = trim((string) ($byId[$sid]['class_label'] ?? ''));
                            if ($cL !== '') {
                                $clsSet[$cL] = $cL;
                            }
                        }
                        $groupOrClass = !empty($clsSet) ? implode(', ', array_keys($clsSet)) : 'Safe Space';
                    } else {
                        $groupOrClass = 'Safe Space';
                    }
                }

                $cbId = 'cb_' . bin2hex(random_bytes(5));
                $db->prepare(
                    "INSERT INTO `mosaic_classbook_entries`
                      (`id`, `entry_date`, `slot_label`, `group_or_class`, `room_label`, `author_user`, `mood_tag`, `topic_summary`, `notes`, `follow_up`, `attendees_json`, `student_ids_json`, `visible_to_students`, `visible_to_parents`)
                     VALUES
                      (:id, :d, :slot, :grp, :room, :auth, :mood, :topic, :notes, :follow, :att, :sids, :vis_s, :vis_p)"
                )->execute([
                    ':id' => $cbId,
                    ':d' => $eDate,
                    ':slot' => trim((string) ($_POST['slot_label'] ?? '1. Pause')) ?: '1. Pause',
                    ':grp' => $groupOrClass,
                    ':room' => trim((string) ($_POST['room_label'] ?? 'Mosaic-Raum')) ?: 'Mosaic-Raum',
                    ':auth' => $tUser,
                    ':mood' => trim((string) ($_POST['mood_tag'] ?? 'Ruhig & offen')) ?: 'Ruhig & offen',
                    ':topic' => $topic,
                    ':notes' => trim((string) ($_POST['notes'] ?? '')),
                    ':follow' => trim((string) ($_POST['follow_up'] ?? '')),
                    ':att' => json_encode(array_values(array_unique($attendeeLabels)), JSON_UNESCAPED_UNICODE),
                    ':sids' => json_encode(array_values($selectedStudentIds), JSON_UNESCAPED_UNICODE),
                    ':vis_s' => !empty($_POST['visible_to_students']) ? 1 : 0,
                    ':vis_p' => !empty($_POST['visible_to_parents']) ? 1 : 0,
                ]);
                mosaicWriteAuditLog($db, $tUser, 'classbook.create', 'classbook', $cbId, $topic);
                $notices[] = 'Klassenbuch-Eintrag gespeichert & zugeordnet.';
            }
        }
    }
}

$duties = $tUser !== null
    ? $db->query("SELECT * FROM `mosaic_break_duty` ORDER BY `duty_date` DESC, `break_slot` ASC, `person_name` ASC LIMIT 30")->fetchAll()
    : [];
$recentClassbook = $tUser !== null
    ? $db->query("SELECT * FROM `mosaic_classbook_entries` ORDER BY `entry_date` DESC, `created_at` DESC LIMIT 20")->fetchAll()
    : [];

$qForm = $disambiguationPrompt['form_data'] ?? [
    'entry_date' => date('Y-m-d'),
    'slot_label' => '1. Pause',
    'group_or_class' => 'Safe Space',
    'room_label' => 'Mosaic-Raum',
    'mood_tag' => 'Ruhig & offen',
    'topic_summary' => '',
    'notes' => '',
    'follow_up' => '',
    'attendees_csv' => '',
    'selected_student_ids' => [],
    'selected_classes' => [],
    'visible_to_students' => 1,
    'visible_to_parents' => 0,
];
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Mosaic – Lehrer-Portal</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .t-field { margin-bottom: 12px; }
    .t-field label { display: block; font-weight: 600; font-size: 0.88rem; margin-bottom: 4px; }
    .t-field input, .t-field select, .t-field textarea {
      width: 100%;
      padding: 9px 11px;
      border: 1px solid #d5c7d0;
      border-radius: 10px;
      font-family: inherit;
      font-size: 0.94rem;
      background: #fff;
    }
    .t-alert { padding: 12px 14px; border-radius: 12px; margin-top: 14px; font-weight: 600; }
    .t-alert--ok { background: #eaf7ef; color: #165b33; border: 1px solid #b7e4c7; }
    .t-alert--err { background: #fdecec; color: #8c1c23; border: 1px solid #f5c2c7; }
    .t-picker {
      border: 1px solid var(--mosaic-line);
      border-radius: 12px;
      padding: 10px;
      background: #fcf9fb;
      max-height: 185px;
      overflow-y: auto;
    }
    .t-picker label {
      display: flex;
      align-items: center;
      gap: 8px;
      padding: 4px 2px;
      font-size: 0.88rem;
      font-weight: 500;
      cursor: pointer;
    }
    .modal-backdrop {
      position: fixed;
      inset: 0;
      z-index: 60;
      background: rgba(24, 10, 28, 0.65);
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 16px;
    }
    .modal-card {
      background: #fff;
      border-radius: 20px;
      max-width: 560px;
      width: 100%;
      max-height: 88dvh;
      overflow-y: auto;
      padding: 22px;
      box-shadow: 0 24px 60px rgba(0, 0, 0, 0.35);
    }
  </style>
</head>
<body>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="index.php">
      <span class="brand-mark" aria-hidden="true">M</span>
      <span>
        Mosaic Lehrer-Portal
        <span class="brand-sub">Pausenplan &amp; Safe-Space-Klassenbuch</span>
      </span>
    </a>
    <nav aria-label="Navigation">
      <ul class="nav-list">
        <li><a href="index.php">Startseite</a></li>
        <li><a href="mosaic_hub.php">Mosaic Hub</a></li>
        <li><a href="display.php?audience=teachers">Lehrer-Monitor</a></li>
        <li><a class="nav-pill" href="admin.php">Team-Studio</a></li>
        <?php if ($tUser !== null): ?>
          <li><a href="teachers.php?logout=1">Logout (<?= th($tUser) ?>)</a></li>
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

  <?php if ($tUser === null): ?>
    <div class="surface" style="max-width:440px; margin:36px auto;">
      <h1 style="margin:0 0 6px; font-size:1.3rem; color:var(--mosaic-plum);">Lehrer- &amp; Team-Login</h1>
      <p style="margin:0 0 16px; color:var(--mosaic-muted); font-size:0.92rem;">
        Zugang für Lehrkräfte, Redaktion und Administration.
      </p>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
        <input type="hidden" name="action" value="teacher_login">
        <div class="t-field">
          <label for="tu">Benutzername</label>
          <input id="tu" name="username" type="text" required autocomplete="username">
        </div>
        <div class="t-field">
          <label for="tp">Passwort</label>
          <input id="tp" name="password" type="password" required autocomplete="current-password">
        </div>
        <button class="btn" style="width:100%; justify-content:center; background:var(--mosaic-wine); color:#fff;" type="submit">Einloggen</button>
      </form>
    </div>
  <?php else: ?>
    <div class="grid-2" style="margin-top:20px;">
      <section class="surface">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Schnelleintrag ins Klassenbuch</h2>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
          <input type="hidden" name="action" value="quick_classbook">
          <div class="grid-3">
            <div class="t-field">
              <label for="q_date">Datum *</label>
              <input id="q_date" name="entry_date" type="date" required value="<?= th((string) $qForm['entry_date']) ?>">
            </div>
            <div class="t-field">
              <label for="q_slot">Pause</label>
              <input id="q_slot" name="slot_label" type="text" value="<?= th((string) $qForm['slot_label']) ?>">
            </div>
            <div class="t-field">
              <label for="q_grp">Gruppe / Klasse</label>
              <input id="q_grp" name="group_or_class" type="text" value="<?= th((string) $qForm['group_or_class']) ?>">
            </div>
          </div>

          <div class="grid-2">
            <div class="t-field">
              <label>Klassen auswählen</label>
              <div class="t-picker">
                <?php foreach ($allClasses as $cl):
                    $cName = (string) $cl['class_name'];
                ?>
                  <label>
                    <input type="checkbox" name="selected_classes[]" value="<?= th($cName) ?>" <?= in_array($cName, $qForm['selected_classes'] ?? [], true) ? 'checked' : '' ?>>
                    <span>Klasse <?= th($cName) ?></span>
                  </label>
                <?php endforeach; ?>
              </div>
            </div>
            <div class="t-field">
              <label>Schüler*innen auswählen</label>
              <div class="t-picker">
                <?php foreach ($allStudents as $st):
                    $sid = (string) $st['id'];
                ?>
                  <label>
                    <input type="checkbox" name="selected_student_ids[]" value="<?= th($sid) ?>" <?= in_array($sid, $qForm['selected_student_ids'] ?? [], true) ? 'checked' : '' ?>>
                    <span><?= th((string) $st['display_name']) ?> <?= (string) $st['class_label'] !== '' ? '(' . th((string) $st['class_label']) . ')' : '' ?></span>
                  </label>
                <?php endforeach; ?>
              </div>
            </div>
          </div>

          <div class="grid-2">
            <div class="t-field">
              <label for="q_room">Raum</label>
              <input id="q_room" name="room_label" type="text" value="<?= th((string) $qForm['room_label']) ?>">
            </div>
            <div class="t-field">
              <label for="q_mood">Stimmung</label>
              <input id="q_mood" name="mood_tag" type="text" value="<?= th((string) $qForm['mood_tag']) ?>">
            </div>
          </div>
          <div class="t-field">
            <label for="q_att">Name/Kürzel (z. B. felix, felix g, Felix Greis)</label>
            <input id="q_att" name="attendees_csv" type="text" value="<?= th((string) $qForm['attendees_csv']) ?>" placeholder="z. B. felix g oder Felix Greis">
          </div>
          <div class="t-field">
            <label for="q_topic">Thema *</label>
            <input id="q_topic" name="topic_summary" type="text" required value="<?= th((string) $qForm['topic_summary']) ?>">
          </div>
          <div class="t-field">
            <label for="q_notes">Notizen</label>
            <textarea id="q_notes" name="notes" rows="2"><?= th((string) $qForm['notes']) ?></textarea>
          </div>
          <div class="t-field">
            <label for="q_follow">Nachfassen</label>
            <input id="q_follow" name="follow_up" type="text" value="<?= th((string) $qForm['follow_up']) ?>">
          </div>
          <div style="display:flex; gap:16px; flex-wrap:wrap; margin-bottom:14px;">
            <label style="display:inline-flex; align-items:center; gap:6px; font-weight:600; font-size:0.9rem;">
              <input type="checkbox" name="visible_to_students" <?= !empty($qForm['visible_to_students']) ? 'checked' : '' ?>>
              Für Schüler sichtbar
            </label>
            <label style="display:inline-flex; align-items:center; gap:6px; font-weight:600; font-size:0.9rem;">
              <input type="checkbox" name="visible_to_parents" <?= !empty($qForm['visible_to_parents']) ? 'checked' : '' ?>>
              Für Eltern sichtbar
            </label>
          </div>
          <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Eintrag speichern</button>
        </form>
      </section>

      <section class="surface">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Klassen &amp; zuständige Lehrkräfte</h2>
        <?php if (empty($allClasses)): ?>
          <p style="margin:0 0 14px; color:var(--mosaic-muted); font-size:0.9rem;">Noch keine Klassen hinterlegt.</p>
        <?php else: ?>
          <?php foreach ($allClasses as $cl): ?>
            <div class="event-card">
              <strong>Klasse <?= th((string) $cl['class_name']) ?></strong>
              <div style="font-size:0.86rem; color:var(--mosaic-muted);">
                Lehrkraft 1: <?= th((string) ($cl['teacher_1'] !== '' ? $cl['teacher_1'] : '–')) ?>
                · Lehrkraft 2: <?= th((string) ($cl['teacher_2'] !== '' ? $cl['teacher_2'] : '–')) ?>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>

        <h2 style="margin:18px 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Pausenplan</h2>
        <?php if (empty($duties)): ?>
          <p style="margin:0; color:var(--mosaic-muted);">Keine Pausen-Einträge vorhanden.</p>
        <?php else: ?>
          <?php foreach ($duties as $d): ?>
            <div class="event-card">
              <div class="event-top">
                <span class="tag"><?= th((string) $d['break_slot']) ?></span>
                <small style="color:var(--mosaic-muted);"><?= th((string) $d['duty_date']) ?></small>
              </div>
              <strong><?= th((string) $d['person_name']) ?></strong>
              <div style="font-size:0.84rem; color:var(--mosaic-muted);">
                <?= th((string) $d['person_role']) ?> · <?= th((string) $d['room_or_area']) ?>
              </div>
              <?php if ((string) $d['notes'] !== ''): ?>
                <div style="font-size:0.88rem; margin-top:4px;"><?= th((string) $d['notes']) ?></div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>

        <h3 style="margin:18px 0 10px; font-size:1.05rem; color:var(--mosaic-plum);">Aktuelle Klassenbuch-Einträge</h3>
        <?php if (empty($recentClassbook)): ?>
          <p style="margin:0; color:var(--mosaic-muted); font-size:0.9rem;">Keine Einträge vorhanden.</p>
        <?php else: ?>
          <?php foreach ($recentClassbook as $cb):
              $attList = json_decode((string) ($cb['attendees_json'] ?? '[]'), true);
          ?>
            <div class="event-card">
              <div class="event-top">
                <span class="tag"><?= th((string) $cb['entry_date']) ?> · <?= th((string) $cb['slot_label']) ?></span>
                <small style="color:var(--mosaic-muted);"><?= th((string) $cb['author_user']) ?></small>
              </div>
              <strong><?= th((string) $cb['topic_summary']) ?></strong>
              <?php if (is_array($attList) && !empty($attList)): ?>
                <div style="font-size:0.84rem; color:var(--mosaic-wine); margin-top:3px;">Zugeordnet: <?= th(implode(', ', array_map('strval', $attList))) ?></div>
              <?php endif; ?>
              <?php if ((string) $cb['notes'] !== ''): ?>
                <div style="font-size:0.88rem; margin-top:4px;"><?= nl2br(th((string) $cb['notes'])) ?></div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>
    </div>
  <?php endif; ?>

  <?php if ($disambiguationPrompt !== null && $tUser !== null):
      $qf = $disambiguationPrompt['form_data'];
  ?>
    <div class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="tDisambigTitle">
      <div class="modal-card">
        <span class="tag">Mehrere Treffer gefunden</span>
        <h2 id="tDisambigTitle" style="margin:10px 0 6px; font-size:1.2rem; color:var(--mosaic-plum);">Bitte Schüler*in auswählen</h2>
        <p style="margin:0 0 12px; font-size:0.88rem; color:var(--mosaic-muted);">
          Zu einer Eingabe gibt es mehrere passende Schüler*innen. Bitte die gewünschte Person auswählen:
        </p>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
          <input type="hidden" name="action" value="quick_classbook">
          <input type="hidden" name="force_save_ambiguity" value="1">
          <input type="hidden" name="entry_date" value="<?= th((string) $qf['entry_date']) ?>">
          <input type="hidden" name="slot_label" value="<?= th((string) $qf['slot_label']) ?>">
          <input type="hidden" name="group_or_class" value="<?= th((string) $qf['group_or_class']) ?>">
          <input type="hidden" name="room_label" value="<?= th((string) $qf['room_label']) ?>">
          <input type="hidden" name="mood_tag" value="<?= th((string) $qf['mood_tag']) ?>">
          <input type="hidden" name="topic_summary" value="<?= th((string) $qf['topic_summary']) ?>">
          <input type="hidden" name="notes" value="<?= th((string) $qf['notes']) ?>">
          <input type="hidden" name="follow_up" value="<?= th((string) $qf['follow_up']) ?>">
          <input type="hidden" name="attendees_csv" value="<?= th((string) $qf['attendees_csv']) ?>">
          <?php if (!empty($qf['visible_to_students'])): ?><input type="hidden" name="visible_to_students" value="1"><?php endif; ?>
          <?php if (!empty($qf['visible_to_parents'])): ?><input type="hidden" name="visible_to_parents" value="1"><?php endif; ?>
          <?php foreach (($qf['selected_classes'] ?? []) as $sc): ?>
            <input type="hidden" name="selected_classes[]" value="<?= th((string) $sc) ?>">
          <?php endforeach; ?>
          <?php foreach (($qf['selected_student_ids'] ?? []) as $ssid): ?>
            <input type="hidden" name="selected_student_ids[]" value="<?= th((string) $ssid) ?>">
          <?php endforeach; ?>

          <?php foreach ($disambiguationPrompt['ambiguous_groups'] as $grp): ?>
            <div style="border:1px solid var(--mosaic-line); border-radius:12px; padding:10px; margin-bottom:10px; background:#fcf9fb;">
              <div style="font-weight:700; margin-bottom:6px;">Eingabe: „<?= th((string) $grp['query']) ?>“</div>
              <?php foreach (($grp['candidates'] ?? []) as $cand): ?>
                <label style="display:flex; align-items:center; gap:8px; padding:4px 0; cursor:pointer;">
                  <input type="checkbox" name="selected_student_ids[]" value="<?= th((string) $cand['id']) ?>" checked>
                  <span><strong><?= th((string) $cand['display_name']) ?></strong> <?= (string) ($cand['class_label'] ?? '') !== '' ? '· Klasse ' . th((string) $cand['class_label']) : '' ?></span>
                </label>
              <?php endforeach; ?>
            </div>
          <?php endforeach; ?>

          <div style="display:flex; gap:8px; justify-content:flex-end; flex-wrap:wrap;">
            <a class="btn" style="border:1px solid var(--mosaic-line); padding:8px 12px;" href="teachers.php">Abbrechen</a>
            <button class="btn" style="background:var(--mosaic-wine); color:#fff; padding:8px 14px;" type="submit">Übernehmen &amp; speichern</button>
          </div>
        </form>
      </div>
    </div>
  <?php endif; ?>
</main>
</body>
</html>