<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicStartSession();

if (!ensureMosaicConfiguredOrRenderSetup()) {
    exit;
}

function h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrf(): bool
{
    $token = $_POST['csrf_token'] ?? '';
    return is_string($token) && hash_equals(csrfToken(), $token);
}

function getMeta(string $key, array $fallback): array
{
    $stmt = mosaicDb()->prepare("SELECT `meta_value` FROM `mosaic_meta` WHERE `meta_key` = :k LIMIT 1");
    $stmt->execute([':k' => $key]);
    $raw = $stmt->fetchColumn();
    if (!is_string($raw) || $raw === '') {
        return $fallback;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? array_merge($fallback, $decoded) : $fallback;
}

function setMeta(string $key, array $value): void
{
    $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    $stmt = mosaicDb()->prepare(
        "INSERT INTO `mosaic_meta` (`meta_key`, `meta_value`) VALUES (:k, :v)
         ON DUPLICATE KEY UPDATE `meta_value` = VALUES(`meta_value`)"
    );
    $stmt->execute([':k' => $key, ':v' => $json !== false ? $json : '{}']);
}

function parseLinesToItems(string $raw): array
{
    $lines = preg_split('/\r\n|\r|\n/', trim($raw)) ?: [];
    $items = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $parts = explode('|', $line, 3);
        $items[] = [
            'title' => trim($parts[0] ?? ''),
            'meta' => trim($parts[1] ?? ''),
            'text' => trim($parts[2] ?? ''),
        ];
    }
    return $items;
}

function isValidIsoDate(string $d): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
        return false;
    }
    [$y, $m, $day] = array_map('intval', explode('-', $d));
    return checkdate($m, $day, $y);
}

function isValidId(string $id): bool
{
    return (bool) preg_match('/^[a-zA-Z0-9_-]{1,40}$/', $id);
}

$db = mosaicDb();
$savedAppVersion = mosaicSyncAppVersion($db, MOSAIC_APP_VERSION);
$notices = [];
$errors = [];
$disambiguationPrompt = null;

if (isset($_GET['logout'])) {
    if (!empty($_SESSION['mosaic_db_user'])) {
        mosaicWriteAuditLog($db, (string) $_SESSION['mosaic_db_user'], 'auth.logout', 'session', '', 'Admin-Logout');
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            (bool) $params['secure'],
            (bool) $params['httponly']
        );
    }
    session_destroy();
    header('Location: admin.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
    if (!verifyCsrf()) {
        $errors[] = 'Sicherheitstoken ungültig. Bitte Seite neu laden.';
    } else {
        $u = strtolower(trim((string) ($_POST['username'] ?? '')));
        $p = (string) ($_POST['password'] ?? '');
        if (!verifyDbCredentials($u, $p)) {
            $errors[] = 'Benutzername oder Passwort ungültig (oder Account inaktiv).';
        } else {
            session_regenerate_id(true);
            $_SESSION['mosaic_db_user'] = $u;
            mosaicWriteAuditLog($db, $u, 'auth.login', 'session', $u, 'Admin-Login');
            header('Location: admin.php');
            exit;
        }
    }
}

$currentUser = isset($_SESSION['mosaic_db_user']) && is_string($_SESSION['mosaic_db_user']) && $_SESSION['mosaic_db_user'] !== ''
    ? strtolower(trim($_SESSION['mosaic_db_user']))
    : null;

if ($currentUser !== null) {
    $uChk = $db->prepare("SELECT `active` FROM `mosaic_users` WHERE LOWER(`username`) = :u LIMIT 1");
    $uChk->execute([':u' => $currentUser]);
    if ((int) $uChk->fetchColumn() !== 1) {
        unset($_SESSION['mosaic_db_user']);
        $currentUser = null;
    }
}

$canManageSystem = $currentUser !== null && mosaicHasPermission($db, $currentUser, 'system.manage');
$canManageTeam = $currentUser !== null && mosaicHasPermission($db, $currentUser, 'team.manage');

if ($currentUser !== null && ($_GET['export'] ?? '') === 'json') {
    if (!$canManageSystem) {
        http_response_code(403);
        $errors[] = 'Keine Berechtigung für den JSON-Export (system.manage erforderlich).';
    } else {
        $exportTables = [
            'meta' => "SELECT `meta_key`, `meta_value` FROM `mosaic_meta`",
            'events' => "SELECT * FROM `mosaic_events`",
            'blocks' => "SELECT * FROM `mosaic_blocks`",
            'break_duty' => "SELECT * FROM `mosaic_break_duty`",
            'slides' => "SELECT * FROM `mosaic_slides`",
            'classes' => "SELECT * FROM `mosaic_classes`",
            'students' => "SELECT * FROM `mosaic_students`",
            'parent_students' => "SELECT * FROM `mosaic_parent_students`",
            'classbook_entries' => "SELECT * FROM `mosaic_classbook_entries`",
            'tasks' => "SELECT * FROM `mosaic_tasks`",
            'resources' => "SELECT * FROM `mosaic_resources`",
            'rooms' => "SELECT * FROM `mosaic_rooms`",
            'room_bookings' => "SELECT * FROM `mosaic_room_bookings`",
        ];
        $snapshot = [
            'exported_at' => date('c'),
            'app_version' => mosaicSyncAppVersion($db, MOSAIC_APP_VERSION),
            'schema_version' => mosaicGetSchemaVersion($db),
        ];
        foreach ($exportTables as $key => $sql) {
            $snapshot[$key] = $db->query($sql)->fetchAll();
        }
        mosaicWriteAuditLog($db, $currentUser, 'system.export_json', 'snapshot', '', 'JSON-Backup exportiert');
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="mosaic-backup-' . date('Y-m-d-His') . '.json"');
        echo json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }
}

$activeTab = $_GET['tab'] ?? 'calendar';
$validTabs = [
    'overview',
    'calendar',
    'teachers',
    'students',
    'classbook',
    'monitors',
    'announcement',
    'builder',
    'settings',
    'team',
    'system',
];
if (!in_array($activeTab, $validTabs, true)) {
    $activeTab = 'calendar';
}

if ($currentUser !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $activeTab = in_array($_POST['tab'] ?? '', $validTabs, true) ? (string) $_POST['tab'] : $activeTab;

    if (!verifyCsrf()) {
        $errors[] = 'Sicherheitstoken abgelaufen.';
    } else {
        try {
            if ($action === 'save_display_config') {
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Ändern der Monitor-Board-Einstellungen.';
                } else {
                    $dLayout = in_array($_POST['disp_layout'] ?? 'split', ['split', 'grid'], true) ? (string) $_POST['disp_layout'] : 'split';
                    $dAudience = in_array($_POST['disp_audience'] ?? 'all', ['all', 'public', 'teachers'], true) ? (string) $_POST['disp_audience'] : 'all';
                    $dSpeed = max(6, min(120, (int) ($_POST['disp_ticker_speed'] ?? 24)));
                    setMeta('display_config', [
                        'layout' => $dLayout,
                        'audience' => $dAudience,
                        'auto_rotate' => !empty($_POST['disp_auto_rotate']),
                        'ticker_enabled' => !empty($_POST['disp_ticker_enabled']),
                        'ticker_speed' => $dSpeed,
                    ]);
                    mosaicWriteAuditLog($db, $currentUser, 'display_config.save', 'meta', 'display_config', 'Monitor-Einstellungen gespeichert');
                    $notices[] = 'Monitor-Board-Einstellungen gespeichert (werden auf display.php automatisch übernommen).';
                }
            } elseif ($action === 'save_announcement') {
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Ändern der Sonderankündigung.';
                } else {
                    setMeta('announcement', [
                        'enabled' => !empty($_POST['ann_enabled']),
                        'level' => in_array($_POST['ann_level'] ?? '', ['info', 'warning', 'urgent'], true) ? $_POST['ann_level'] : 'info',
                        'title' => trim((string) ($_POST['ann_title'] ?? '')),
                        'text' => trim((string) ($_POST['ann_text'] ?? '')),
                        'cta_label' => trim((string) ($_POST['ann_cta_label'] ?? '')),
                        'cta_url' => trim((string) ($_POST['ann_cta_url'] ?? '')),
                    ]);
                    mosaicWriteAuditLog($db, $currentUser, 'announcement.save', 'meta', 'announcement', 'Sonderankündigung gespeichert');
                    $notices[] = 'Sonderankündigung gespeichert.';
                }
            } elseif ($action === 'delete_announcement') {
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Löschen der Sonderankündigung.';
                } else {
                    setMeta('announcement', [
                        'enabled' => false,
                        'level' => 'info',
                        'title' => '',
                        'text' => '',
                        'cta_label' => '',
                        'cta_url' => '',
                    ]);
                    mosaicWriteAuditLog($db, $currentUser, 'announcement.delete', 'meta', 'announcement', 'Sonderankündigung gelöscht');
                    $notices[] = 'Sonderankündigung gelöscht.';
                }
            } elseif ($action === 'save_event') {
                $id = trim((string) ($_POST['event_id'] ?? ''));
                $title = trim((string) ($_POST['ev_title'] ?? ''));
                $date = trim((string) ($_POST['ev_date'] ?? ''));
                $isUpdate = ($id !== '');

                if ($isUpdate && !mosaicHasPermission($db, $currentUser, 'calendar.edit')) {
                    $errors[] = 'Keine Berechtigung zum Bearbeiten von Terminen.';
                } elseif (!$isUpdate && !mosaicHasPermission($db, $currentUser, 'calendar.create')) {
                    $errors[] = 'Keine Berechtigung zum Anlegen von Terminen.';
                } elseif ($title === '' || !isValidIsoDate($date)) {
                    $errors[] = 'Bitte einen gültigen Titel und ein gültiges Datum (JJJJ-MM-TT) angeben.';
                } elseif ($isUpdate && !isValidId($id)) {
                    $errors[] = 'Ungültige Termin-ID.';
                } else {
                    $eventId = $isUpdate ? $id : 'ev_' . bin2hex(random_bytes(5));
                    $stmt = $db->prepare(
                        "INSERT INTO `mosaic_events` (`id`, `title`, `event_date`, `start_time`, `end_time`, `location`, `category`, `description`)
                         VALUES (:id, :title, :ev_date, :st, :et, :loc, :cat, :desc)
                         ON DUPLICATE KEY UPDATE
                           `title` = VALUES(`title`),
                           `event_date` = VALUES(`event_date`),
                           `start_time` = VALUES(`start_time`),
                           `end_time` = VALUES(`end_time`),
                           `location` = VALUES(`location`),
                           `category` = VALUES(`category`),
                           `description` = VALUES(`description`)"
                    );
                    $stmt->execute([
                        ':id' => $eventId,
                        ':title' => $title,
                        ':ev_date' => $date,
                        ':st' => trim((string) ($_POST['ev_start'] ?? '')),
                        ':et' => trim((string) ($_POST['ev_end'] ?? '')),
                        ':loc' => trim((string) ($_POST['ev_location'] ?? '')),
                        ':cat' => trim((string) ($_POST['ev_category'] ?? 'Offener Treff')) ?: 'Offener Treff',
                        ':desc' => trim((string) ($_POST['ev_description'] ?? '')),
                    ]);
                    mosaicWriteAuditLog($db, $currentUser, $isUpdate ? 'event.update' : 'event.create', 'event', $eventId, $title);
                    $notices[] = $isUpdate ? 'Termin aktualisiert.' : 'Termin gespeichert.';
                }
            } elseif ($action === 'delete_event') {
                $delId = (string) ($_POST['event_id'] ?? '');
                if (!mosaicHasPermission($db, $currentUser, 'calendar.delete')) {
                    $errors[] = 'Keine Berechtigung zum Löschen von Terminen.';
                } elseif (!isValidId($delId)) {
                    $errors[] = 'Ungültige Termin-ID.';
                } else {
                    $stmt = $db->prepare("DELETE FROM `mosaic_events` WHERE `id` = :id");
                    $stmt->execute([':id' => $delId]);
                    mosaicWriteAuditLog($db, $currentUser, 'event.delete', 'event', $delId, 'Termin gelöscht');
                    $notices[] = 'Termin gelöscht.';
                }
            } elseif ($action === 'add_duty') {
                $person = trim((string) ($_POST['person_name'] ?? ''));
                $dutyDate = trim((string) ($_POST['duty_date'] ?? date('Y-m-d')));
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Pflegen des Pausenplans.';
                } elseif ($person === '' || !isValidIsoDate($dutyDate)) {
                    $errors[] = 'Bitte ein gültiges Datum und einen Namen angeben.';
                } else {
                    $did = 'brk_' . bin2hex(random_bytes(5));
                    $stmt = $db->prepare(
                        "INSERT INTO `mosaic_break_duty` (`id`, `duty_date`, `break_slot`, `person_name`, `person_role`, `room_or_area`, `notes`)
                         VALUES (:id, :d, :slot, :name, :role, :room, :notes)"
                    );
                    $stmt->execute([
                        ':id' => $did,
                        ':d' => $dutyDate,
                        ':slot' => trim((string) ($_POST['break_slot'] ?? '1. Pause')) ?: '1. Pause',
                        ':name' => $person,
                        ':role' => trim((string) ($_POST['person_role'] ?? 'Lehrkraft')) ?: 'Lehrkraft',
                        ':room' => trim((string) ($_POST['room_or_area'] ?? 'Mosaic-Raum')) ?: 'Mosaic-Raum',
                        ':notes' => trim((string) ($_POST['notes'] ?? '')),
                    ]);
                    mosaicWriteAuditLog($db, $currentUser, 'duty.create', 'break_duty', $did, $person);
                    $notices[] = 'Pausen-/Lehrer-Eintrag gespeichert.';
                }
            } elseif ($action === 'delete_duty') {
                $dutyId = (string) ($_POST['duty_id'] ?? '');
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Löschen von Pausen-Einträgen.';
                } elseif (!isValidId($dutyId)) {
                    $errors[] = 'Ungültige Eintrags-ID.';
                } else {
                    $stmt = $db->prepare("DELETE FROM `mosaic_break_duty` WHERE `id` = :id");
                    $stmt->execute([':id' => $dutyId]);
                    mosaicWriteAuditLog($db, $currentUser, 'duty.delete', 'break_duty', $dutyId, 'Pausen-Eintrag entfernt');
                    $notices[] = 'Eintrag entfernt.';
                }
            } elseif ($action === 'save_class') {
                if (!mosaicHasPermission($db, $currentUser, 'students.edit')) {
                    $errors[] = 'Keine Berechtigung zum Anlegen oder Bearbeiten von Klassen.';
                } else {
                    $className = trim((string) ($_POST['class_name'] ?? ''));
                    $t1 = trim((string) ($_POST['teacher_1'] ?? ''));
                    $t2 = trim((string) ($_POST['teacher_2'] ?? ''));
                    $gradeLbl = trim((string) ($_POST['grade_label'] ?? ''));
                    $cNotes = trim((string) ($_POST['class_notes'] ?? ''));
                    if ($className === '') {
                        $errors[] = 'Bitte einen Klassennamen (z. B. 9a) angeben.';
                    } else {
                        $cid = 'cls_' . substr(md5(mb_strtolower($className)), 0, 12);
                        $stmt = $db->prepare(
                            "INSERT INTO `mosaic_classes` (`id`, `class_name`, `grade_label`, `teacher_1`, `teacher_2`, `notes`, `sort_order`)
                             VALUES (:id, :cname, :glabel, :t1, :t2, :notes, 0)
                             ON DUPLICATE KEY UPDATE
                               `grade_label` = VALUES(`grade_label`),
                               `teacher_1` = VALUES(`teacher_1`),
                               `teacher_2` = VALUES(`teacher_2`),
                               `notes` = VALUES(`notes`)"
                        );
                        $stmt->execute([
                            ':id' => $cid,
                            ':cname' => $className,
                            ':glabel' => $gradeLbl !== '' ? $gradeLbl : (preg_replace('/[^0-9]/', '', $className) ?? ''),
                            ':t1' => $t1,
                            ':t2' => $t2,
                            ':notes' => $cNotes,
                        ]);
                        mosaicWriteAuditLog($db, $currentUser, 'class.save', 'class', $cid, $className . ' (' . $t1 . ' / ' . $t2 . ')');
                        $notices[] = 'Klasse "' . $className . '" mit zuständigen Lehrkräften gespeichert.';
                    }
                }
            } elseif ($action === 'delete_class') {
                $cid = (string) ($_POST['class_id'] ?? '');
                if (!mosaicHasPermission($db, $currentUser, 'students.edit')) {
                    $errors[] = 'Keine Berechtigung zum Löschen von Klassen.';
                } elseif (!isValidId($cid)) {
                    $errors[] = 'Ungültige Klassen-ID.';
                } else {
                    $db->prepare("DELETE FROM `mosaic_classes` WHERE `id` = :id")->execute([':id' => $cid]);
                    mosaicWriteAuditLog($db, $currentUser, 'class.delete', 'class', $cid, 'Klasse entfernt');
                    $notices[] = 'Klasse entfernt.';
                }
            } elseif ($action === 'add_student') {
                $firstName = trim((string) ($_POST['first_name'] ?? ''));
                $lastName = trim((string) ($_POST['last_name'] ?? ''));
                $classLabel = trim((string) ($_POST['class_label'] ?? ''));
                if (!mosaicHasPermission($db, $currentUser, 'students.create')) {
                    $errors[] = 'Keine Berechtigung zum Anlegen von Schülerprofilen.';
                } elseif ($firstName === '' || $lastName === '') {
                    $errors[] = 'Bitte Vor- und Nachnamen für den Schülerprofil-Eintrag angeben.';
                } else {
                    $sid = 'stu_' . bin2hex(random_bytes(5));
                    $stuUser = strtolower(trim((string) ($_POST['student_username'] ?? '')));
                    $fullName = trim($firstName . ' ' . $lastName);

                    if ($classLabel !== '') {
                        $cId = 'cls_' . substr(md5(mb_strtolower($classLabel)), 0, 12);
                        $db->prepare(
                            "INSERT IGNORE INTO `mosaic_classes` (`id`, `class_name`, `grade_label`, `teacher_1`, `teacher_2`, `notes`, `sort_order`)
                             VALUES (:id, :cname, :glabel, '', '', '', 0)"
                        )->execute([
                            ':id' => $cId,
                            ':cname' => $classLabel,
                            ':glabel' => preg_replace('/[^0-9]/', '', $classLabel) ?? '',
                        ]);
                    }

                    $stmt = $db->prepare(
                        "INSERT INTO `mosaic_students` (`id`, `username`, `first_name`, `last_name`, `display_name`, `class_label`, `group_tag`, `support_note`, `share_with_parents`, `active`)
                         VALUES (:id, :u, :fn, :ln, :name, :cls, :grp, :note, :share_p, 1)"
                    );
                    $stmt->execute([
                        ':id' => $sid,
                        ':u' => $stuUser !== '' ? $stuUser : null,
                        ':fn' => $firstName,
                        ':ln' => $lastName,
                        ':name' => $fullName,
                        ':cls' => $classLabel,
                        ':grp' => trim((string) ($_POST['group_tag'] ?? 'Offener Raum')) ?: 'Offener Raum',
                        ':note' => trim((string) ($_POST['support_note'] ?? '')),
                        ':share_p' => !empty($_POST['share_with_parents']) ? 1 : 0,
                    ]);
                    mosaicWriteAuditLog($db, $currentUser, 'student.create', 'student', $sid, $fullName . ' (' . $classLabel . ')');
                    $notices[] = 'Schülerprofil "' . $fullName . '" gespeichert.';
                }
            } elseif ($action === 'link_parent_student') {
                $parentUser = strtolower(trim((string) ($_POST['parent_username'] ?? '')));
                $studentId = trim((string) ($_POST['student_id'] ?? ''));
                if (!mosaicHasPermission($db, $currentUser, 'students.edit')) {
                    $errors[] = 'Keine Berechtigung zum Verknüpfen von Elternprofilen.';
                } elseif ($parentUser === '' || !isValidId($studentId)) {
                    $errors[] = 'Bitte Eltern-Account und gültiges Schülerprofil auswählen.';
                } else {
                    $stmt = $db->prepare(
                        "INSERT IGNORE INTO `mosaic_parent_students` (`parent_username`, `student_id`, `relation_label`)
                         VALUES (:pu, :sid, :rel)"
                    );
                    $stmt->execute([
                        ':pu' => $parentUser,
                        ':sid' => $studentId,
                        ':rel' => trim((string) ($_POST['relation_label'] ?? 'Erziehungsberechtigte/r')) ?: 'Erziehungsberechtigte/r',
                    ]);
                    mosaicWriteAuditLog($db, $currentUser, 'parent_student.link', 'student', $studentId, $parentUser);
                    $notices[] = 'Eltern-Zuordnung gespeichert.';
                }
            } elseif ($action === 'delete_student') {
                $sid = (string) ($_POST['student_id'] ?? '');
                if (!mosaicHasPermission($db, $currentUser, 'students.edit')) {
                    $errors[] = 'Keine Berechtigung zum Löschen von Schülerprofilen.';
                } elseif (!isValidId($sid)) {
                    $errors[] = 'Ungültige Schüler-ID.';
                } else {
                    $db->prepare("DELETE FROM `mosaic_parent_students` WHERE `student_id` = :id")->execute([':id' => $sid]);
                    $db->prepare("DELETE FROM `mosaic_students` WHERE `id` = :id")->execute([':id' => $sid]);
                    mosaicWriteAuditLog($db, $currentUser, 'student.delete', 'student', $sid, 'Schülerprofil entfernt');
                    $notices[] = 'Schülerprofil entfernt.';
                }
            } elseif ($action === 'add_classbook') {
                $topic = trim((string) ($_POST['topic_summary'] ?? ''));
                $entryDate = trim((string) ($_POST['entry_date'] ?? date('Y-m-d')));
                if (!mosaicHasPermission($db, $currentUser, 'classbook.create')) {
                    $errors[] = 'Keine Berechtigung zum Anlegen von Klassenbuch-Einträgen.';
                } elseif ($topic === '' || !isValidIsoDate($entryDate)) {
                    $errors[] = 'Bitte ein gültiges Datum und ein Thema für den Klassenbuch-Eintrag angeben.';
                } else {
                    $allStudentsForMatch = $db->query(
                        "SELECT `id`, `first_name`, `last_name`, `display_name`, `class_label`
                         FROM `mosaic_students` WHERE `active` = 1"
                    )->fetchAll();
                    $byId = [];
                    foreach ($allStudentsForMatch as $stRow) {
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

                    $resolved = mosaicResolveStudentMentions($rawTokens, $allStudentsForMatch);
                    foreach ($resolved['resolved_student_ids'] as $rSid) {
                        if (isset($byId[$rSid])) {
                            $selectedStudentIds[$rSid] = $rSid;
                        }
                    }

                    $forceSaveDespiteAmbiguity = !empty($_POST['force_save_ambiguity']);

                    if (!empty($resolved['ambiguous_groups']) && !$forceSaveDespiteAmbiguity) {
                        $disambiguationPrompt = [
                            'form_data' => [
                                'entry_date' => $entryDate,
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
                        $stmt = $db->prepare(
                            "INSERT INTO `mosaic_classbook_entries`
                              (`id`, `entry_date`, `slot_label`, `group_or_class`, `room_label`, `author_user`, `mood_tag`, `topic_summary`, `notes`, `follow_up`, `attendees_json`, `student_ids_json`, `visible_to_students`, `visible_to_parents`)
                             VALUES
                              (:id, :d, :slot, :grp, :room, :auth, :mood, :topic, :notes, :follow, :att, :sids, :vis_s, :vis_p)"
                        );
                        $stmt->execute([
                            ':id' => $cbId,
                            ':d' => $entryDate,
                            ':slot' => trim((string) ($_POST['slot_label'] ?? '1. Pause')) ?: '1. Pause',
                            ':grp' => $groupOrClass,
                            ':room' => trim((string) ($_POST['room_label'] ?? 'Mosaic-Raum')) ?: 'Mosaic-Raum',
                            ':auth' => $currentUser,
                            ':mood' => trim((string) ($_POST['mood_tag'] ?? 'Ruhig & offen')) ?: 'Ruhig & offen',
                            ':topic' => $topic,
                            ':notes' => trim((string) ($_POST['notes'] ?? '')),
                            ':follow' => trim((string) ($_POST['follow_up'] ?? '')),
                            ':att' => json_encode(array_values(array_unique($attendeeLabels)), JSON_UNESCAPED_UNICODE),
                            ':sids' => json_encode(array_values($selectedStudentIds), JSON_UNESCAPED_UNICODE),
                            ':vis_s' => !empty($_POST['visible_to_students']) ? 1 : 0,
                            ':vis_p' => !empty($_POST['visible_to_parents']) ? 1 : 0,
                        ]);
                        mosaicWriteAuditLog($db, $currentUser, 'classbook.create', 'classbook', $cbId, $topic);
                        $notices[] = 'Safe-Space-Klassenbuch-Eintrag gespeichert & zugeordnet.';
                    }
                }
            } elseif ($action === 'delete_classbook') {
                $cbDel = (string) ($_POST['entry_id'] ?? '');
                if (!mosaicHasPermission($db, $currentUser, 'classbook.edit')) {
                    $errors[] = 'Keine Berechtigung zum Löschen von Klassenbuch-Einträgen.';
                } elseif (!isValidId($cbDel)) {
                    $errors[] = 'Ungültige Eintrags-ID.';
                } else {
                    $stmt = $db->prepare("DELETE FROM `mosaic_classbook_entries` WHERE `id` = :id");
                    $stmt->execute([':id' => $cbDel]);
                    mosaicWriteAuditLog($db, $currentUser, 'classbook.delete', 'classbook', $cbDel, 'Klassenbuch-Eintrag gelöscht');
                    $notices[] = 'Klassenbuch-Eintrag gelöscht.';
                }
            } elseif ($action === 'add_slide') {
                $title = trim((string) ($_POST['slide_title'] ?? ''));
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Verwalten der Monitor-Folien.';
                } elseif ($title === '') {
                    $errors[] = 'Bitte einen Titel für die Monitor-Folie angeben.';
                } else {
                    $maxOrd = (int) $db->query("SELECT COALESCE(MAX(`sort_order`), 0) FROM `mosaic_slides`")->fetchColumn();
                    $sldId = 'sld_' . bin2hex(random_bytes(4));
                    $dur = max(4, min(120, (int) ($_POST['slide_duration'] ?? 12)));
                    $aud = in_array($_POST['slide_audience'] ?? 'both', ['both', 'public', 'teachers'], true)
                        ? (string) $_POST['slide_audience']
                        : 'both';
                    $stmt = $db->prepare(
                        "INSERT INTO `mosaic_slides` (`id`, `sort_order`, `title`, `badge`, `body`, `image_url`, `duration_sec`, `audience`, `visible`)
                         VALUES (:id, :ord, :title, :badge, :body, :img, :dur, :aud, 1)"
                    );
                    $stmt->execute([
                        ':id' => $sldId,
                        ':ord' => $maxOrd + 1,
                        ':title' => $title,
                        ':badge' => trim((string) ($_POST['slide_badge'] ?? 'Info')) ?: 'Info',
                        ':body' => trim((string) ($_POST['slide_body'] ?? '')),
                        ':img' => trim((string) ($_POST['slide_image'] ?? '')),
                        ':dur' => $dur,
                        ':aud' => $aud,
                    ]);
                    mosaicWriteAuditLog($db, $currentUser, 'slide.create', 'slide', $sldId, $title);
                    $notices[] = 'Monitor-Folie hinzugefügt.';
                }
            } elseif ($action === 'toggle_slide') {
                $sid = (string) ($_POST['slide_id'] ?? '');
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Umschalten von Monitor-Folien.';
                } elseif (!isValidId($sid)) {
                    $errors[] = 'Ungültige Folien-ID.';
                } else {
                    $stmt = $db->prepare("UPDATE `mosaic_slides` SET `visible` = IF(`visible` = 1, 0, 1) WHERE `id` = :id");
                    $stmt->execute([':id' => $sid]);
                    mosaicWriteAuditLog($db, $currentUser, 'slide.toggle', 'slide', $sid, 'Folie umgeschaltet');
                    $notices[] = 'Sichtbarkeit der Folie geändert.';
                }
            } elseif ($action === 'delete_slide') {
                $sid = (string) ($_POST['slide_id'] ?? '');
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Löschen von Monitor-Folien.';
                } elseif (!isValidId($sid)) {
                    $errors[] = 'Ungültige Folien-ID.';
                } else {
                    $stmt = $db->prepare("DELETE FROM `mosaic_slides` WHERE `id` = :id");
                    $stmt->execute([':id' => $sid]);
                    mosaicWriteAuditLog($db, $currentUser, 'slide.delete', 'slide', $sid, 'Folie gelöscht');
                    $notices[] = 'Monitor-Folie gelöscht.';
                }
            } elseif ($action === 'add_block') {
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Anlegen von Baukasten-Blöcken.';
                } else {
                    $maxOrd = (int) $db->query("SELECT COALESCE(MAX(`sort_order`), 0) FROM `mosaic_blocks`")->fetchColumn();
                    $blkId = 'blk_' . bin2hex(random_bytes(4));
                    $bType = in_array($_POST['block_type'] ?? '', ['text', 'cards', 'faq'], true) ? $_POST['block_type'] : 'text';
                    $items = ($bType !== 'text') ? parseLinesToItems((string) ($_POST['block_items_raw'] ?? '')) : [];
                    $stmt = $db->prepare(
                        "INSERT INTO `mosaic_blocks` (`id`, `sort_order`, `block_type`, `title`, `subtitle`, `body`, `items_json`, `visible`)
                         VALUES (:id, :ord, :type, :title, :sub, :body, :items, 1)"
                    );
                    $stmt->execute([
                        ':id' => $blkId,
                        ':ord' => $maxOrd + 1,
                        ':type' => $bType,
                        ':title' => trim((string) ($_POST['block_title'] ?? 'Neuer Abschnitt')) ?: 'Neuer Abschnitt',
                        ':sub' => trim((string) ($_POST['block_subtitle'] ?? '')),
                        ':body' => trim((string) ($_POST['block_body'] ?? '')),
                        ':items' => json_encode($items, JSON_UNESCAPED_UNICODE),
                    ]);
                    mosaicWriteAuditLog($db, $currentUser, 'block.create', 'block', $blkId, $bType);
                    $notices[] = 'Baukasten-Block hinzugefügt.';
                }
            } elseif ($action === 'update_block') {
                $id = (string) ($_POST['block_id'] ?? '');
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Bearbeiten von Baukasten-Blöcken.';
                } elseif (!isValidId($id)) {
                    $errors[] = 'Ungültige Block-ID.';
                } else {
                    $curStmt = $db->prepare("SELECT `block_type`, `items_json` FROM `mosaic_blocks` WHERE `id` = :id LIMIT 1");
                    $curStmt->execute([':id' => $id]);
                    $cur = $curStmt->fetch();
                    if ($cur) {
                        $itemsJson = isset($_POST['blk_items_raw'])
                            ? json_encode(parseLinesToItems((string) $_POST['blk_items_raw']), JSON_UNESCAPED_UNICODE)
                            : (string) $cur['items_json'];

                        $upd = $db->prepare(
                            "UPDATE `mosaic_blocks`
                             SET `title` = :title, `subtitle` = :sub, `body` = :body, `items_json` = :items, `visible` = :vis
                             WHERE `id` = :id"
                        );
                        $upd->execute([
                            ':id' => $id,
                            ':title' => trim((string) ($_POST['blk_title'] ?? '')),
                            ':sub' => trim((string) ($_POST['blk_subtitle'] ?? '')),
                            ':body' => trim((string) ($_POST['blk_body'] ?? '')),
                            ':items' => $itemsJson,
                            ':vis' => !empty($_POST['blk_visible']) ? 1 : 0,
                        ]);
                        mosaicWriteAuditLog($db, $currentUser, 'block.update', 'block', $id, 'Block aktualisiert');
                        $notices[] = 'Block aktualisiert.';
                    }
                }
            } elseif ($action === 'move_block') {
                $id = (string) ($_POST['block_id'] ?? '');
                $dir = (string) ($_POST['dir'] ?? 'up');
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Sortieren von Blöcken.';
                } elseif (isValidId($id)) {
                    $all = $db->query("SELECT `id`, `sort_order` FROM `mosaic_blocks` ORDER BY `sort_order` ASC, `id` ASC")->fetchAll();
                    foreach ($all as $i => $row) {
                        if ((string) $row['id'] === $id) {
                            $swap = $dir === 'up' ? $i - 1 : $i + 1;
                            if (isset($all[$swap])) {
                                $ordA = (int) $all[$i]['sort_order'];
                                $ordB = (int) $all[$swap]['sort_order'];
                                if ($ordA === $ordB) {
                                    $ordA = $i + 1;
                                    $ordB = $swap + 1;
                                }
                                $u = $db->prepare("UPDATE `mosaic_blocks` SET `sort_order` = :o WHERE `id` = :id");
                                $u->execute([':o' => $ordB, ':id' => $all[$i]['id']]);
                                $u->execute([':o' => $ordA, ':id' => $all[$swap]['id']]);
                            }
                            break;
                        }
                    }
                    $notices[] = 'Reihenfolge aktualisiert.';
                }
            } elseif ($action === 'delete_block') {
                $blkDel = (string) ($_POST['block_id'] ?? '');
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Löschen von Blöcken.';
                } elseif (!isValidId($blkDel)) {
                    $errors[] = 'Ungültige Block-ID.';
                } else {
                    $stmt = $db->prepare("DELETE FROM `mosaic_blocks` WHERE `id` = :id");
                    $stmt->execute([':id' => $blkDel]);
                    mosaicWriteAuditLog($db, $currentUser, 'block.delete', 'block', $blkDel, 'Block entfernt');
                    $notices[] = 'Block entfernt.';
                }
            } elseif ($action === 'save_settings') {
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Ändern der Systemeinstellungen.';
                } else {
                    $curSettings = getMeta('settings', []);
                    $p1 = trim((string) ($_POST['accent_primary'] ?? '#6e1d36'));
                    $p2 = trim((string) ($_POST['accent_secondary'] ?? '#36163b'));
                    $logoMode = in_array($_POST['logo_mode'] ?? 'both', ['both', 'own', 'school', 'none'], true)
                        ? (string) $_POST['logo_mode']
                        : 'both';
                    $curSettings['site_title'] = trim((string) ($_POST['site_title'] ?? 'Mosaic – Safe Space'));
                    $curSettings['school_line'] = trim((string) ($_POST['school_line'] ?? ''));
                    $curSettings['hero_eyebrow'] = trim((string) ($_POST['hero_eyebrow'] ?? ''));
                    $curSettings['hero_title'] = trim((string) ($_POST['hero_title'] ?? ''));
                    $curSettings['hero_lead'] = trim((string) ($_POST['hero_lead'] ?? ''));
                    $curSettings['accent_primary'] = preg_match('/^#[0-9a-fA-F]{6}$/', $p1) ? $p1 : '#6e1d36';
                    $curSettings['accent_secondary'] = preg_match('/^#[0-9a-fA-F]{6}$/', $p2) ? $p2 : '#36163b';
                    $curSettings['logo_mode'] = $logoMode;
                    $curSettings['own_logo_path'] = trim((string) ($_POST['own_logo_path'] ?? 'assets/mosaic-icon.png'));
                    $curSettings['own_logo_label'] = trim((string) ($_POST['own_logo_label'] ?? 'Mosaic')) ?: 'Mosaic';
                    $curSettings['school_logo_path'] = trim((string) ($_POST['school_logo_path'] ?? 'assets/ckr-logo.jpg'));
                    $curSettings['school_logo_label'] = trim((string) ($_POST['school_logo_label'] ?? 'Schule')) ?: 'Schule';
                    $curSettings['legal_note'] = trim((string) ($_POST['legal_note'] ?? ''));
                    $curSettings['app_version'] = MOSAIC_APP_VERSION;
                    setMeta('settings', $curSettings);
                    mosaicSyncAppVersion($db, MOSAIC_APP_VERSION);
                    mosaicWriteAuditLog($db, $currentUser, 'settings.save', 'meta', 'settings', 'Einstellungen & Logos gespeichert');
                    $notices[] = 'Einstellungen & Logo-Auswahl gespeichert (Version ' . MOSAIC_APP_VERSION . ').';
                }
            } elseif ($action === 'add_user') {
                if (!$canManageTeam) {
                    $errors[] = 'Keine Berechtigung zum Anlegen von Accounts (team.manage erforderlich).';
                } else {
                    $newUser = strtolower(trim((string) ($_POST['new_username'] ?? '')));
                    $newPass = (string) ($_POST['new_password'] ?? '');
                    $allowedRoles = ['admin', 'editor', 'teacher', 'student', 'parent'];
                    $newRole = in_array($_POST['new_role'] ?? '', $allowedRoles, true) ? (string) $_POST['new_role'] : 'editor';
                    if (!preg_match('/^[a-z0-9_.-]{2,64}$/', $newUser) || strlen($newPass) < 8) {
                        $errors[] = 'Gültigen Benutzernamen (2–64 Zeichen: a-z, 0-9, _, ., -) und Passwort mit mindestens 8 Zeichen angeben.';
                    } else {
                        $ins = $db->prepare(
                            "INSERT INTO `mosaic_users` (`username`, `password_hash`, `role`, `active`)
                             VALUES (:u, :h, :r, 1)"
                        );
                        $ins->execute([
                            ':u' => $newUser,
                            ':h' => password_hash($newPass, PASSWORD_DEFAULT),
                            ':r' => $newRole,
                        ]);
                        mosaicWriteAuditLog($db, $currentUser, 'user.create', 'user', $newUser, 'Rolle: ' . $newRole);
                        $notices[] = 'Account angelegt (' . $newRole . ').';
                    }
                }
            } elseif ($action === 'toggle_user') {
                if (!$canManageTeam) {
                    $errors[] = 'Keine Berechtigung zum Ändern von Accounts (team.manage erforderlich).';
                } else {
                    $uid = (int) ($_POST['user_id'] ?? 0);
                    $uStmt = $db->prepare("SELECT `id`, `username`, `active` FROM `mosaic_users` WHERE `id` = :id LIMIT 1");
                    $uStmt->execute([':id' => $uid]);
                    $uRow = $uStmt->fetch();
                    if ($uRow) {
                        if (strtolower((string) $uRow['username']) === $currentUser && (int) $uRow['active'] === 1) {
                            $errors[] = 'Du kannst deinen aktuell eingeloggten Account nicht deaktivieren.';
                        } else {
                            $nextActive = ((int) $uRow['active'] === 1) ? 0 : 1;
                            $upd = $db->prepare("UPDATE `mosaic_users` SET `active` = :a WHERE `id` = :id");
                            $upd->execute([':a' => $nextActive, ':id' => $uid]);
                            mosaicWriteAuditLog($db, $currentUser, 'user.toggle', 'user', (string) $uRow['username'], 'Aktiv=' . $nextActive);
                            $notices[] = 'Account-Status aktualisiert.';
                        }
                    }
                }
            } elseif ($action === 'run_migrations') {
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Ausführen von Migrationen (system.manage erforderlich).';
                } else {
                    runMosaicMigrations($db);
                    $verAfter = mosaicGetSchemaVersion($db);
                    $appVerAfter = mosaicSyncAppVersion($db, MOSAIC_APP_VERSION);
                    mosaicWriteAuditLog($db, $currentUser, 'system.migrate', 'schema', (string) $verAfter, 'Migration geprüft · v' . $appVerAfter);
                    $notices[] = 'Migrationen geprüft (Schema-Version ' . $verAfter . ', App-Version v' . $appVerAfter . ').';
                }
            }
        } catch (Throwable $ex) {
            $errors[] = 'Datenbankfehler beim Speichern: ' . $ex->getMessage();
        }
    }
}

$settings = getMeta('settings', [
    'site_title' => 'Mosaic – Safe Space',
    'school_line' => 'Carl-Krämer-Realschule Hilchenbach',
    'hero_eyebrow' => 'Safe Space · Schule · Gemeinschaft',
    'hero_title' => 'Ein geschützter Raum für dich im Schulalltag',
    'hero_lead' => 'Im Mosaic findest du Ruhe, offene Ohren und gemeinsame Aktionen.',
    'accent_primary' => '#6e1d36',
    'accent_secondary' => '#36163b',
    'logo_mode' => 'both',
    'own_logo_path' => 'assets/mosaic-icon.png',
    'own_logo_label' => 'Mosaic',
    'school_logo_path' => 'assets/ckr-logo.jpg',
    'school_logo_label' => 'Schule',
    'app_version' => MOSAIC_APP_VERSION,
    'legal_note' => 'Impressum & Datenschutz – Schulprojekt Mosaic (Carl-Krämer-Realschule Hilchenbach).',
]);

$displayConfig = getMeta('display_config', [
    'layout' => 'split',
    'audience' => 'all',
    'auto_rotate' => true,
    'ticker_enabled' => true,
    'ticker_speed' => 24,
]);

$announcement = getMeta('announcement', [
    'enabled' => false,
    'level' => 'info',
    'title' => '',
    'text' => '',
    'cta_label' => '',
    'cta_url' => '',
]);

$events = $db->query("SELECT * FROM `mosaic_events` ORDER BY `event_date` ASC, `start_time` ASC")->fetchAll();
$blocks = $db->query("SELECT * FROM `mosaic_blocks` ORDER BY `sort_order` ASC, `id` ASC")->fetchAll();
$duties = $db->query("SELECT * FROM `mosaic_break_duty` ORDER BY `duty_date` DESC, `break_slot` ASC, `person_name` ASC")->fetchAll();
$classes = $db->query("SELECT * FROM `mosaic_classes` ORDER BY `sort_order` ASC, `class_name` ASC")->fetchAll();
$students = $db->query("SELECT * FROM `mosaic_students` ORDER BY `class_label` ASC, `last_name` ASC, `first_name` ASC, `display_name` ASC")->fetchAll();
$studentsByClass = [];
foreach ($students as $st) {
    $cKey = trim((string) ($st['class_label'] ?? '')) ?: 'Ohne Klasse';
    $studentsByClass[$cKey][] = $st;
}
$parentLinks = $db->query(
    "SELECT ps.*, s.display_name, s.class_label
     FROM `mosaic_parent_students` ps
     LEFT JOIN `mosaic_students` s ON s.id = ps.student_id
     ORDER BY ps.parent_username ASC, s.display_name ASC"
)->fetchAll();
$classbook = $db->query("SELECT * FROM `mosaic_classbook_entries` ORDER BY `entry_date` DESC, `created_at` DESC")->fetchAll();
$slides = $db->query("SELECT * FROM `mosaic_slides` ORDER BY `sort_order` ASC, `id` ASC")->fetchAll();
$users = $canManageTeam
    ? $db->query("SELECT `id`, `username`, `role`, `active`, `created_at` FROM `mosaic_users` ORDER BY `id` ASC")->fetchAll()
    : [];
$openTasksCount = (int) $db->query("SELECT COUNT(*) FROM `mosaic_tasks` WHERE `status` != 'done'")->fetchColumn();
$openSupportCount = (int) $db->query("SELECT COUNT(*) FROM `mosaic_support_requests` WHERE `status` != 'closed'")->fetchColumn();
$schemaVer = mosaicGetSchemaVersion($db);

$ym = (string) ($_GET['ym'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
    $ym = date('Y-m');
}
$firstTs = strtotime($ym . '-01') ?: strtotime(date('Y-m-01'));
$year = (int) date('Y', $firstTs);
$month = (int) date('n', $firstTs);
$daysInMonth = (int) date('t', $firstTs);
$startWeekday = (int) date('N', $firstTs);
$prevYm = date('Y-m', strtotime('-1 month', $firstTs));
$nextYm = date('Y-m', strtotime('+1 month', $firstTs));

$eventsByDate = [];
foreach ($events as $ev) {
    $eventsByDate[(string) $ev['event_date']][] = $ev;
}

$editEvent = null;
if (!empty($_GET['edit_event'])) {
    foreach ($events as $ev) {
        if ((string) $ev['id'] === (string) $_GET['edit_event']) {
            $editEvent = $ev;
            break;
        }
    }
}

$cbForm = $disambiguationPrompt['form_data'] ?? [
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
  <title>Mosaic Studio (v<?= h($savedAppVersion) ?>) – Klassen, Schüler, Klassenbuch &amp; Baukasten</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    :root {
      --mosaic-wine: <?= h((string) $settings['accent_primary']) ?>;
      --mosaic-plum: <?= h((string) $settings['accent_secondary']) ?>;
    }
    .studio-bar {
      background: linear-gradient(135deg, var(--mosaic-wine), var(--mosaic-plum));
      color: #fff;
      padding: 16px 0;
    }
    .studio-tabs {
      display: flex;
      gap: 8px;
      overflow-x: auto;
      -webkit-overflow-scrolling: touch;
      background: #fff;
      border: 1px solid var(--mosaic-line);
      border-radius: 16px;
      padding: 8px;
      margin: 22px 0;
    }
    .studio-tab {
      flex: 0 0 auto;
      padding: 9px 14px;
      border-radius: 11px;
      text-decoration: none;
      font-weight: 600;
      color: var(--mosaic-muted);
      font-size: 0.9rem;
      white-space: nowrap;
    }
    .studio-tab.is-active {
      background: var(--mosaic-wine);
      color: #fff;
    }
    .field { margin-bottom: 13px; min-width: 0; }
    .field label { display: block; font-weight: 600; font-size: 0.88rem; margin-bottom: 5px; }
    .field input[type="text"],
    .field input[type="password"],
    .field input[type="number"],
    .field input[type="date"],
    .field input[type="time"],
    .field input[type="color"],
    .field select,
    .field textarea {
      width: 100%;
      max-width: 100%;
      padding: 9px 11px;
      border: 1px solid #d5c7d0;
      border-radius: 10px;
      font-family: inherit;
      font-size: 0.94rem;
      background: #fff;
    }
    .field textarea { min-height: 82px; }
    .notice { padding: 12px 16px; border-radius: 12px; margin-top: 16px; font-weight: 600; overflow-wrap: anywhere; }
    .notice--ok { background: #eaf7ef; color: #165b33; border: 1px solid #b7e4c7; }
    .notice--err { background: #fdecec; color: #8c1c23; border: 1px solid #f5c2c7; }
    .cal-admin-grid { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 6px; margin-top: 10px; }
    .cal-admin-cell { min-height: 76px; min-width: 0; border: 1px solid var(--mosaic-line); border-radius: 10px; padding: 6px; background: #fff; font-size: 0.8rem; }
    .cal-admin-cell.has-ev { border-color: var(--mosaic-wine); background: #fdf6fa; }
    .cal-chip { display: block; background: var(--mosaic-wine); color: #fff; border-radius: 6px; padding: 2px 6px; margin-top: 3px; font-size: 0.72rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .btn-sm { padding: 6px 11px; font-size: 0.84rem; border-radius: 9px; }
    .btn-danger { background: #fff1f2; color: #9f1239; border-color: #fecdd3; }
    .user-row { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; padding: 12px 14px; border: 1px solid var(--mosaic-line); border-radius: 12px; background: #fff; margin-bottom: 10px; min-width: 0; overflow-wrap: anywhere; }
    .picker-box {
      border: 1px solid var(--mosaic-line);
      border-radius: 12px;
      padding: 12px;
      background: #fcf9fb;
      max-height: 220px;
      overflow-y: auto;
    }
    .picker-item {
      display: flex;
      align-items: center;
      gap: 8px;
      padding: 5px 4px;
      font-size: 0.9rem;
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
      color: var(--mosaic-ink);
      border-radius: 20px;
      max-width: 580px;
      width: 100%;
      max-height: 88dvh;
      overflow-y: auto;
      padding: 22px;
      box-shadow: 0 24px 60px rgba(0, 0, 0, 0.35);
    }
  </style>
</head>
<body>
<header class="studio-bar">
  <div class="container header-inner" style="min-height:auto;">
    <div style="min-width:0;">
      <strong>Mosaic Studio · v<?= h($savedAppVersion) ?></strong>
      <span class="brand-sub" style="color:rgba(255,255,255,0.85);">Team- &amp; Admin-Bereich · <?= h((string) $settings['school_line']) ?></span>
    </div>
    <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
      <a class="btn btn-outline-light btn-sm" href="index.php" target="_blank" rel="noopener">Live-Seite</a>
      <a class="btn btn-outline-light btn-sm" href="mosaic_hub.php" target="_blank" rel="noopener">Hub</a>
      <a class="btn btn-outline-light btn-sm" href="portal_insights.php" target="_blank" rel="noopener">Kennzahlen &amp; A11y</a>
      <a class="btn btn-outline-light btn-sm" href="teachers.php" target="_blank" rel="noopener">Lehrer-Portal</a>
      <a class="btn btn-outline-light btn-sm" href="student_parent.php" target="_blank" rel="noopener">Schüler &amp; Eltern</a>
      <a class="btn btn-outline-light btn-sm" href="display.php" target="_blank" rel="noopener">Monitor-Board</a>
      <?php if ($currentUser !== null): ?>
        <span class="btn btn-outline-light btn-sm"><?= h($currentUser) ?></span>
        <a class="btn btn-outline-light btn-sm" href="?logout=1">Logout</a>
      <?php endif; ?>
    </div>
  </div>
</header>

<main class="container" style="padding-bottom:64px;">
  <?php foreach ($notices as $n): ?>
    <div class="notice notice--ok"><?= h($n) ?></div>
  <?php endforeach; ?>
  <?php foreach ($errors as $e): ?>
    <div class="notice notice--err"><?= h($e) ?></div>
  <?php endforeach; ?>

  <?php if ($currentUser === null): ?>
    <div class="surface" style="max-width:420px; margin:44px auto;">
      <h1 style="margin:0 0 6px; font-size:1.4rem; color:var(--mosaic-plum);">Team-Login · v<?= h($savedAppVersion) ?></h1>
      <p style="margin:0 0 18px; color:var(--mosaic-muted); font-size:0.92rem;">Anmeldung über die Datenbank-Tabelle <code>mosaic_users</code>.</p>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
        <input type="hidden" name="action" value="login">
        <div class="field">
          <label for="u">Benutzername</label>
          <input id="u" name="username" type="text" required autocomplete="username" autofocus>
        </div>
        <div class="field">
          <label for="p">Passwort</label>
          <input id="p" name="password" type="password" required autocomplete="current-password">
        </div>
        <button class="btn" style="width:100%; justify-content:center; background:var(--mosaic-wine); color:#fff;" type="submit">Einloggen</button>
      </form>
    </div>
  <?php else: ?>
    <nav class="studio-tabs" aria-label="Studio-Bereiche">
      <?php
      $tabs = [
          'overview' => 'Übersicht',
          'calendar' => 'Kalender',
          'teachers' => 'Pausenplan',
          'students' => 'Klassen & Schüler',
          'classbook' => 'Klassenbuch',
          'monitors' => 'Monitor-Board',
          'announcement' => 'Ankündigung',
          'builder' => 'Baukasten',
          'settings' => 'Design & Texte',
          'team' => 'Accounts',
          'system' => 'Backup & Migration',
      ];
      foreach ($tabs as $k => $lbl):
      ?>
        <a class="studio-tab <?= $activeTab === $k ? 'is-active' : '' ?>" href="?tab=<?= h($k) ?>"><?= h($lbl) ?></a>
      <?php endforeach; ?>
    </nav>

    <?php if ($activeTab === 'overview'): ?>
      <div class="grid-3">
        <div class="surface">
          <div style="color:var(--mosaic-muted); font-size:0.88rem;">Klassen / Schülerprofile</div>
          <div style="font-size:2rem; font-weight:800; color:var(--mosaic-wine);"><?= count($classes) ?> / <?= count($students) ?></div>
        </div>
        <div class="surface">
          <div style="color:var(--mosaic-muted); font-size:0.88rem;">Offene Aufgaben / Anfragen</div>
          <div style="font-size:2rem; font-weight:800; color:var(--mosaic-wine);"><?= $openTasksCount ?> / <?= $openSupportCount ?></div>
        </div>
        <div class="surface">
          <div style="color:var(--mosaic-muted); font-size:0.88rem;">App-Version / Schema</div>
          <div style="font-size:1.6rem; font-weight:800; color:var(--mosaic-wine);">v<?= h($savedAppVersion) ?> · Schema <?= $schemaVer ?></div>
        </div>
      </div>

      <div class="surface" style="margin-top:18px;">
        <h2 style="margin:0 0 8px; font-size:1.15rem; color:var(--mosaic-plum);">Weitere Arbeitsbereiche (Version v<?= h($savedAppVersion) ?>)</h2>
        <p style="margin:0 0 12px; color:var(--mosaic-muted); font-size:0.92rem;">
          Aufgaben, interne Nachrichten, Ressourcen, Räume sowie vertrauliche Gesprächsanfragen pflegst du im <strong>Mosaic Hub</strong>, Kennzahlen und Audit-Protokolle unter <strong>Kennzahlen &amp; A11y</strong>.
        </p>
        <div style="display:flex; gap:10px; flex-wrap:wrap;">
          <a class="btn" style="background:var(--mosaic-wine); color:#fff;" href="mosaic_hub.php?sec=tasks">Aufgaben öffnen</a>
          <a class="btn" style="background:var(--mosaic-wine); color:#fff;" href="mosaic_hub.php?sec=support">Gesprächsanfragen</a>
          <a class="btn" style="border:1px solid var(--mosaic-line);" href="portal_insights.php">Kennzahlen &amp; Audit-Log</a>
        </div>
      </div>

    <?php elseif ($activeTab === 'monitors'): ?>
      <div class="surface" style="margin-bottom:18px;">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Monitor-Board Einstellungen (nur im Studio sichtbar)</h2>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
          <input type="hidden" name="tab" value="monitors">
          <input type="hidden" name="action" value="save_display_config">

          <div class="grid-3">
            <div class="field">
              <label for="disp_layout">Ansichtsmodus auf display.php</label>
              <?php $curDispLayout = (string) ($displayConfig['layout'] ?? 'split'); ?>
              <select id="disp_layout" name="disp_layout">
                <option value="split" <?= $curDispLayout === 'split' ? 'selected' : '' ?>>Rotation + Termine (Split)</option>
                <option value="grid" <?= $curDispLayout === 'grid' ? 'selected' : '' ?>>Alle Folien (Grid)</option>
              </select>
            </div>
            <div class="field">
              <label for="disp_audience">Zielgruppe</label>
              <?php $curDispAud = (string) ($displayConfig['audience'] ?? 'all'); ?>
              <select id="disp_audience" name="disp_audience">
                <option value="all" <?= $curDispAud === 'all' ? 'selected' : '' ?>>Alle</option>
                <option value="public" <?= $curDispAud === 'public' ? 'selected' : '' ?>>Öffentlich</option>
                <option value="teachers" <?= $curDispAud === 'teachers' ? 'selected' : '' ?>>Lehrer</option>
              </select>
            </div>
            <div class="field">
              <label for="disp_ticker_speed">Lauftext-Dauer (Sek. pro Durchlauf)</label>
              <input id="disp_ticker_speed" name="disp_ticker_speed" type="number" min="6" max="120" value="<?= (int) ($displayConfig['ticker_speed'] ?? 24) ?>">
            </div>
          </div>

          <div style="display:flex; gap:18px; flex-wrap:wrap; margin-bottom:14px;">
            <label style="display:inline-flex; align-items:center; gap:8px; font-weight:600; font-size:0.92rem;">
              <input type="checkbox" name="disp_auto_rotate" <?= !empty($displayConfig['auto_rotate']) ? 'checked' : '' ?>>
              Auto-Rotation der Folien aktiv
            </label>
            <label style="display:inline-flex; align-items:center; gap:8px; font-weight:600; font-size:0.92rem;">
              <input type="checkbox" name="disp_ticker_enabled" <?= !empty($displayConfig['ticker_enabled']) ? 'checked' : '' ?>>
              Lauftext unten bei Sonderankündigung anzeigen
            </label>
          </div>

          <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Monitor-Einstellungen speichern</button>
        </form>
      </div>

      <div class="grid-2">
        <div class="surface">
          <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Neue Monitor-Folie anlegen</h2>
          <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
            <input type="hidden" name="tab" value="monitors">
            <input type="hidden" name="action" value="add_slide">

            <div class="field">
              <label for="slide_title">Titel *</label>
              <input id="slide_title" name="slide_title" type="text" required>
            </div>
            <div class="grid-3">
              <div class="field">
                <label for="slide_badge">Badge / Label</label>
                <input id="slide_badge" name="slide_badge" type="text" value="Info">
              </div>
              <div class="field">
                <label for="slide_duration">Dauer (Sek.)</label>
                <input id="slide_duration" name="slide_duration" type="number" min="4" max="120" value="12">
              </div>
              <div class="field">
                <label for="slide_audience">Zielgruppe</label>
                <select id="slide_audience" name="slide_audience">
                  <option value="both">Öffentlich &amp; Lehrer</option>
                  <option value="public">Nur Flur / Öffentlich</option>
                  <option value="teachers">Lehrerzimmer</option>
                </select>
              </div>
            </div>
            <div class="field">
              <label for="slide_image">Bildpfad (optional, z. B. assets/mosaic-banner.png)</label>
              <input id="slide_image" name="slide_image" type="text" placeholder="assets/mosaic-banner.png">
            </div>
            <div class="field">
              <label for="slide_body">Text</label>
              <textarea id="slide_body" name="slide_body"></textarea>
            </div>
            <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Folie anlegen</button>
          </form>
        </div>

        <div class="surface">
          <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Monitor-Folien</h2>
          <?php foreach ($slides as $sl): ?>
            <div class="user-row">
              <div>
                <span class="tag"><?= h((string) $sl['badge']) ?></span>
                <strong style="margin-left:6px;"><?= h((string) $sl['title']) ?></strong>
                <div style="font-size:0.82rem; color:var(--mosaic-muted);">
                  <?= (int) $sl['duration_sec'] ?>s · <?= h((string) $sl['audience']) ?> · <?= (int) $sl['visible'] === 1 ? 'Aktiv' : 'Ausgeblendet' ?>
                </div>
              </div>
              <div style="display:flex; gap:6px; flex-wrap:wrap;">
                <form method="post">
                  <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                  <input type="hidden" name="tab" value="monitors">
                  <input type="hidden" name="action" value="toggle_slide">
                  <input type="hidden" name="slide_id" value="<?= h((string) $sl['id']) ?>">
                  <button class="btn btn-sm" style="border:1px solid var(--mosaic-line);" type="submit">
                    <?= (int) $sl['visible'] === 1 ? 'Ausblenden' : 'Einblenden' ?>
                  </button>
                </form>
                <form method="post" onsubmit="return confirm('Folie löschen?');">
                  <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                  <input type="hidden" name="tab" value="monitors">
                  <input type="hidden" name="action" value="delete_slide">
                  <input type="hidden" name="slide_id" value="<?= h((string) $sl['id']) ?>">
                  <button class="btn btn-sm btn-danger" type="submit">Löschen</button>
                </form>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>

    <?php elseif ($activeTab === 'students'): ?>
      <div class="grid-2">
        <div class="surface">
          <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">1. Klasse anlegen (mit 2 zuständigen Lehrkräften)</h2>
          <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
            <input type="hidden" name="tab" value="students">
            <input type="hidden" name="action" value="save_class">

            <div class="grid-2">
              <div class="field">
                <label for="class_name">Klassenname *</label>
                <input id="class_name" name="class_name" type="text" required placeholder="z. B. 9a">
              </div>
              <div class="field">
                <label for="grade_label">Jahrgang (optional)</label>
                <input id="grade_label" name="grade_label" type="text" placeholder="z. B. 9">
              </div>
            </div>
            <div class="grid-2">
              <div class="field">
                <label for="teacher_1">1. zuständige Lehrkraft</label>
                <input id="teacher_1" name="teacher_1" type="text" placeholder="z. B. Frau Schneider">
              </div>
              <div class="field">
                <label for="teacher_2">2. zuständige Lehrkraft</label>
                <input id="teacher_2" name="teacher_2" type="text" placeholder="z. B. Herr Becker">
              </div>
            </div>
            <div class="field">
              <label for="class_notes">Hinweise zur Klasse (optional)</label>
              <input id="class_notes" name="class_notes" type="text" placeholder="z. B. Klassenraum / Besonderheiten">
            </div>
            <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Klasse speichern</button>
          </form>

          <hr style="border:none; border-top:1px solid var(--mosaic-line); margin:22px 0;">

          <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">2. Schüler*in mit Vor- &amp; Nachnamen anlegen</h2>
          <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
            <input type="hidden" name="tab" value="students">
            <input type="hidden" name="action" value="add_student">

            <div class="grid-2">
              <div class="field">
                <label for="first_name">Vorname *</label>
                <input id="first_name" name="first_name" type="text" required placeholder="z. B. Felix">
              </div>
              <div class="field">
                <label for="last_name">Nachname *</label>
                <input id="last_name" name="last_name" type="text" required placeholder="z. B. Greis">
              </div>
            </div>
            <div class="grid-2">
              <div class="field">
                <label for="class_label">Klasse *</label>
                <select id="class_label" name="class_label" required>
                  <option value="">Klasse wählen…</option>
                  <?php foreach ($classes as $cl): ?>
                    <option value="<?= h((string) $cl['class_name']) ?>"><?= h((string) $cl['class_name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="field">
                <label for="group_tag">Safe-Space-Gruppe</label>
                <input id="group_tag" name="group_tag" type="text" value="Offener Raum">
              </div>
            </div>
            <div class="field">
              <label for="student_username">Verknüpfter Schüler-Account (optional)</label>
              <input id="student_username" name="student_username" type="text" placeholder="Benutzername aus mosaic_users">
            </div>
            <div class="field">
              <label for="support_note">Hinweise / Begleitung</label>
              <textarea id="support_note" name="support_note" rows="2"></textarea>
            </div>
            <div class="field">
              <label style="display:inline-flex; align-items:center; gap:8px;">
                <input type="checkbox" name="share_with_parents">
                Für zugeordnete Eltern freigeben
              </label>
            </div>
            <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Schülerprofil speichern</button>
          </form>

          <hr style="border:none; border-top:1px solid var(--mosaic-line); margin:22px 0;">

          <h2 style="margin:0 0 12px; font-size:1.15rem; color:var(--mosaic-plum);">Eltern mit Schüler verknüpfen</h2>
          <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
            <input type="hidden" name="tab" value="students">
            <input type="hidden" name="action" value="link_parent_student">

            <div class="field">
              <label for="parent_username">Eltern-Benutzername *</label>
              <input id="parent_username" name="parent_username" type="text" required placeholder="z. B. eltern_greis">
            </div>
            <div class="field">
              <label for="student_id">Schülerprofil *</label>
              <select id="student_id" name="student_id" required>
                <option value="">Bitte wählen…</option>
                <?php foreach ($students as $st): ?>
                  <option value="<?= h((string) $st['id']) ?>">
                    <?= h((string) $st['display_name']) ?> <?= (string) $st['class_label'] !== '' ? '(' . h((string) $st['class_label']) . ')' : '' ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field">
              <label for="relation_label">Bezug / Rolle</label>
              <input id="relation_label" name="relation_label" type="text" value="Erziehungsberechtigte/r">
            </div>
            <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Verknüpfung speichern</button>
          </form>
        </div>

        <div class="surface">
          <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Angelegte Klassen (mit 2 Lehrkräften)</h2>
          <?php if (empty($classes)): ?>
            <p style="margin:0 0 16px; color:var(--mosaic-muted);">Noch keine Klassen angelegt.</p>
          <?php else: ?>
            <?php foreach ($classes as $cl): ?>
              <div class="user-row">
                <div>
                  <span class="tag">Klasse <?= h((string) $cl['class_name']) ?></span>
                  <strong style="margin-left:6px;">
                    <?= h((string) ($cl['teacher_1'] !== '' ? $cl['teacher_1'] : 'Lehrkraft 1 offen')) ?>
                    &amp;
                    <?= h((string) ($cl['teacher_2'] !== '' ? $cl['teacher_2'] : 'Lehrkraft 2 offen')) ?>
                  </strong>
                  <?php if ((string) $cl['notes'] !== ''): ?>
                    <div style="font-size:0.84rem; color:var(--mosaic-muted); margin-top:3px;"><?= h((string) $cl['notes']) ?></div>
                  <?php endif; ?>
                </div>
                <form method="post" onsubmit="return confirm('Klasse wirklich entfernen?');">
                  <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                  <input type="hidden" name="tab" value="students">
                  <input type="hidden" name="action" value="delete_class">
                  <input type="hidden" name="class_id" value="<?= h((string) $cl['id']) ?>">
                  <button class="btn btn-sm btn-danger" type="submit">Löschen</button>
                </form>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>

          <h2 style="margin:20px 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Schüler*innen nach Klassen gruppiert</h2>
          <?php if (empty($studentsByClass)): ?>
            <p style="margin:0 0 16px; color:var(--mosaic-muted);">Noch keine Schülerprofile angelegt.</p>
          <?php else: ?>
            <?php foreach ($studentsByClass as $grpClass => $grpStudents): ?>
              <div style="margin-bottom:16px;">
                <div style="font-weight:700; color:var(--mosaic-wine); margin-bottom:6px;">
                  Klasse <?= h($grpClass) ?> (<?= count($grpStudents) ?>)
                </div>
                <?php foreach ($grpStudents as $st): ?>
                  <div class="user-row">
                    <div>
                      <strong><?= h((string) $st['display_name']) ?></strong>
                      <span class="tag" style="margin-left:6px;"><?= h((string) $st['group_tag']) ?></span>
                      <div style="font-size:0.84rem; color:var(--mosaic-muted);">
                        Klasse: <?= h((string) $st['class_label']) ?>
                        <?= (string) ($st['username'] ?? '') !== '' ? ' · Account: ' . h((string) $st['username']) : '' ?>
                        · Eltern-Freigabe: <?= (int) $st['share_with_parents'] === 1 ? 'Ja' : 'Nein' ?>
                      </div>
                    </div>
                    <form method="post" onsubmit="return confirm('Schülerprofil löschen?');">
                      <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                      <input type="hidden" name="tab" value="students">
                      <input type="hidden" name="action" value="delete_student">
                      <input type="hidden" name="student_id" value="<?= h((string) $st['id']) ?>">
                      <button class="btn btn-sm btn-danger" type="submit">Löschen</button>
                    </form>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>

          <h3 style="margin:18px 0 10px; font-size:1.05rem; color:var(--mosaic-plum);">Aktive Eltern-Zuordnungen</h3>
          <?php if (empty($parentLinks)): ?>
            <p style="margin:0; color:var(--mosaic-muted); font-size:0.9rem;">Keine Eltern-Zuordnungen hinterlegt.</p>
          <?php else: ?>
            <?php foreach ($parentLinks as $pl): ?>
              <div class="user-row">
                <div>
                  <strong><?= h((string) $pl['parent_username']) ?></strong>
                  <span style="color:var(--mosaic-muted);">→</span>
                  <strong><?= h((string) ($pl['display_name'] ?? $pl['student_id'])) ?></strong>
                  <div style="font-size:0.82rem; color:var(--mosaic-muted);">
                    <?= h((string) $pl['relation_label']) ?>
                    <?= (string) ($pl['class_label'] ?? '') !== '' ? ' · Klasse ' . h((string) $pl['class_label']) : '' ?>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>

    <?php elseif ($activeTab === 'classbook'): ?>
      <div class="surface" style="margin-bottom:18px;">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Safe-Space-Klassenbuch – Neuer Eintrag &amp; Zuordnung</h2>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
          <input type="hidden" name="tab" value="classbook">
          <input type="hidden" name="action" value="add_classbook">

          <div class="grid-3">
            <div class="field">
              <label for="cb_date">Datum *</label>
              <input id="cb_date" name="entry_date" type="date" required value="<?= h((string) $cbForm['entry_date']) ?>">
            </div>
            <div class="field">
              <label for="cb_slot">Pause / Zeitfenster</label>
              <input id="cb_slot" name="slot_label" type="text" value="<?= h((string) $cbForm['slot_label']) ?>">
            </div>
            <div class="field">
              <label for="cb_grp">Gruppe / Klasse</label>
              <input id="cb_grp" name="group_or_class" type="text" value="<?= h((string) $cbForm['group_or_class']) ?>">
            </div>
          </div>

          <div class="grid-2">
            <div class="field">
              <label>Direkte Klassen-Auswahl (optional)</label>
              <div class="picker-box">
                <?php if (empty($classes)): ?>
                  <span style="font-size:0.86rem; color:var(--mosaic-muted);">Noch keine Klassen angelegt.</span>
                <?php else: ?>
                  <?php foreach ($classes as $cl):
                      $cName = (string) $cl['class_name'];
                      $checkedC = in_array($cName, $cbForm['selected_classes'] ?? [], true);
                  ?>
                    <label class="picker-item">
                      <input type="checkbox" name="selected_classes[]" value="<?= h($cName) ?>" <?= $checkedC ? 'checked' : '' ?>>
                      <span>Klasse <?= h($cName) ?></span>
                    </label>
                  <?php endforeach; ?>
                <?php endif; ?>
              </div>
            </div>

            <div class="field">
              <label>Direkte Schüler-Auswahl nach Klassen (optional)</label>
              <div class="picker-box">
                <?php if (empty($studentsByClass)): ?>
                  <span style="font-size:0.86rem; color:var(--mosaic-muted);">Noch keine Schüler*innen angelegt.</span>
                <?php else: ?>
                  <?php foreach ($studentsByClass as $grpClass => $grpStudents): ?>
                    <div style="font-size:0.78rem; font-weight:700; color:var(--mosaic-wine); margin-top:6px;">Klasse <?= h($grpClass) ?></div>
                    <?php foreach ($grpStudents as $st):
                        $sid = (string) $st['id'];
                        $checkedS = in_array($sid, $cbForm['selected_student_ids'] ?? [], true);
                    ?>
                      <label class="picker-item">
                        <input type="checkbox" name="selected_student_ids[]" value="<?= h($sid) ?>" <?= $checkedS ? 'checked' : '' ?>>
                        <span><?= h((string) $st['display_name']) ?></span>
                      </label>
                    <?php endforeach; ?>
                  <?php endforeach; ?>
                <?php endif; ?>
              </div>
            </div>
          </div>

          <div class="grid-3">
            <div class="field">
              <label for="cb_room">Raum</label>
              <input id="cb_room" name="room_label" type="text" value="<?= h((string) $cbForm['room_label']) ?>">
            </div>
            <div class="field">
              <label for="cb_mood">Stimmung / Atmosphäre</label>
              <input id="cb_mood" name="mood_tag" type="text" value="<?= h((string) $cbForm['mood_tag']) ?>">
            </div>
            <div class="field">
              <label for="cb_att">Namen/Kürzel (z. B. felix, felix g, Felix Greis)</label>
              <input id="cb_att" name="attendees_csv" type="text" value="<?= h((string) $cbForm['attendees_csv']) ?>" placeholder="z. B. felix g oder Felix Greis">
            </div>
          </div>

          <div class="field">
            <label for="cb_topic">Thema / Anlass *</label>
            <input id="cb_topic" name="topic_summary" type="text" required value="<?= h((string) $cbForm['topic_summary']) ?>" placeholder="z. B. Offener Austausch &amp; Wünsche">
          </div>
          <div class="grid-2">
            <div class="field">
              <label for="cb_notes">Notizen / Verlauf</label>
              <textarea id="cb_notes" name="notes" rows="2"><?= h((string) $cbForm['notes']) ?></textarea>
            </div>
            <div class="field">
              <label for="cb_follow">Nachfasspunkt</label>
              <textarea id="cb_follow" name="follow_up" rows="2"><?= h((string) $cbForm['follow_up']) ?></textarea>
            </div>
          </div>
          <div style="display:flex; gap:18px; flex-wrap:wrap; margin-bottom:14px;">
            <label style="display:inline-flex; align-items:center; gap:6px; font-weight:600; font-size:0.9rem;">
              <input type="checkbox" name="visible_to_students" <?= !empty($cbForm['visible_to_students']) ? 'checked' : '' ?>>
              Für Schüler sichtbar
            </label>
            <label style="display:inline-flex; align-items:center; gap:6px; font-weight:600; font-size:0.9rem;">
              <input type="checkbox" name="visible_to_parents" <?= !empty($cbForm['visible_to_parents']) ? 'checked' : '' ?>>
              Für Eltern sichtbar
            </label>
          </div>
          <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Eintrag speichern &amp; zuordnen</button>
        </form>
      </div>

      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.15rem; color:var(--mosaic-plum);">Klassenbuch-Protokolle</h2>
        <?php if (empty($classbook)): ?>
          <p style="margin:0; color:var(--mosaic-muted);">Noch keine Klassenbuch-Einträge vorhanden.</p>
        <?php else: ?>
          <?php foreach ($classbook as $cb):
              $attList = json_decode((string) ($cb['attendees_json'] ?? '[]'), true);
          ?>
            <div class="user-row">
              <div>
                <span class="tag"><?= h((string) $cb['entry_date']) ?> · <?= h((string) $cb['slot_label']) ?></span>
                <span class="tag" style="margin-left:4px;"><?= h((string) $cb['mood_tag']) ?></span>
                <strong style="margin-left:6px;"><?= h((string) $cb['topic_summary']) ?></strong>
                <div style="font-size:0.84rem; color:var(--mosaic-muted); margin-top:4px;">
                  <?= h((string) $cb['group_or_class']) ?> · <?= h((string) $cb['room_label']) ?> · Autor: <?= h((string) $cb['author_user']) ?>
                  · Schüler: <?= (int) $cb['visible_to_students'] === 1 ? 'Ja' : 'Nein' ?>
                  · Eltern: <?= (int) $cb['visible_to_parents'] === 1 ? 'Ja' : 'Nein' ?>
                </div>
                <?php if (is_array($attList) && !empty($attList)): ?>
                  <div style="font-size:0.85rem; color:var(--mosaic-muted); margin-top:4px;">Zugeordnet: <?= h(implode(', ', array_map('strval', $attList))) ?></div>
                <?php endif; ?>
                <?php if ((string) $cb['notes'] !== ''): ?>
                  <div style="font-size:0.9rem; margin-top:6px;"><?= nl2br(h((string) $cb['notes'])) ?></div>
                <?php endif; ?>
                <?php if ((string) $cb['follow_up'] !== ''): ?>
                  <div style="font-size:0.88rem; color:var(--mosaic-wine); margin-top:4px;"><strong>Nachfassen:</strong> <?= h((string) $cb['follow_up']) ?></div>
                <?php endif; ?>
              </div>
              <form method="post" onsubmit="return confirm('Klassenbuch-Eintrag löschen?');">
                <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                <input type="hidden" name="tab" value="classbook">
                <input type="hidden" name="action" value="delete_classbook">
                <input type="hidden" name="entry_id" value="<?= h((string) $cb['id']) ?>">
                <button class="btn btn-sm btn-danger" type="submit">Löschen</button>
              </form>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>

    <?php elseif ($activeTab === 'teachers'): ?>
      <div class="grid-2">
        <div class="surface">
          <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Wer kommt in welcher Pause?</h2>
          <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
            <input type="hidden" name="tab" value="teachers">
            <input type="hidden" name="action" value="add_duty">

            <div class="grid-2">
              <div class="field">
                <label for="duty_date">Datum *</label>
                <input id="duty_date" name="duty_date" type="date" required value="<?= h(date('Y-m-d')) ?>">
              </div>
              <div class="field">
                <label for="break_slot">Pause / Zeitfenster</label>
                <select id="break_slot" name="break_slot">
                  <option value="1. Pause">1. Pause</option>
                  <option value="2. Pause">2. Pause</option>
                  <option value="Mittagspause">Mittagspause</option>
                  <option value="Nachmittag">Nachmittag</option>
                </select>
              </div>
            </div>
            <div class="grid-2">
              <div class="field">
                <label for="person_name">Lehrkraft / Name *</label>
                <input id="person_name" name="person_name" type="text" required placeholder="z. B. Frau Müller">
              </div>
              <div class="field">
                <label for="person_role">Rolle</label>
                <select id="person_role" name="person_role">
                  <option value="Lehrkraft">Lehrkraft</option>
                  <option value="Beratung">Beratung / Schulsozialarbeit</option>
                  <option value="Team">Mosaic-Team</option>
                </select>
              </div>
            </div>
            <div class="field">
              <label for="room_or_area">Ort / Bereich</label>
              <input id="room_or_area" name="room_or_area" type="text" value="Mosaic-Raum">
            </div>
            <div class="field">
              <label for="notes">Hinweise</label>
              <textarea id="notes" name="notes"></textarea>
            </div>
            <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Eintrag speichern</button>
          </form>
        </div>

        <div class="surface">
          <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Pausen-Übersicht</h2>
          <?php if (empty($duties)): ?>
            <p style="margin:0; color:var(--mosaic-muted);">Noch keine Pausen-Einträge vorhanden.</p>
          <?php else: ?>
            <?php foreach ($duties as $d): ?>
              <div class="user-row">
                <div>
                  <span class="tag"><?= h((string) $d['break_slot']) ?></span>
                  <strong style="margin-left:6px;"><?= h((string) $d['person_name']) ?></strong>
                  <div style="font-size:0.85rem; color:var(--mosaic-muted);">
                    <?= h((string) $d['duty_date']) ?> · <?= h((string) $d['person_role']) ?> · <?= h((string) $d['room_or_area']) ?>
                  </div>
                  <?php if ((string) $d['notes'] !== ''): ?>
                    <div style="font-size:0.88rem; margin-top:4px;"><?= h((string) $d['notes']) ?></div>
                  <?php endif; ?>
                </div>
                <form method="post" onsubmit="return confirm('Eintrag löschen?');">
                  <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                  <input type="hidden" name="tab" value="teachers">
                  <input type="hidden" name="action" value="delete_duty">
                  <input type="hidden" name="duty_id" value="<?= h((string) $d['id']) ?>">
                  <button class="btn btn-sm btn-danger" type="submit">Löschen</button>
                </form>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>

    <?php elseif ($activeTab === 'system'): ?>
      <div class="grid-2">
        <div class="surface">
          <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">App-Version &amp; Datenbank-Migration</h2>
          <p style="color:var(--mosaic-muted); font-size:0.92rem;">
            App-Version: <strong>v<?= h($savedAppVersion) ?></strong> · Schema-Version: <strong><?= $schemaVer ?></strong> (Zielversion: <strong><?= MOSAIC_LATEST_SCHEMA_VERSION ?></strong>)
          </p>
          <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
            <input type="hidden" name="tab" value="system">
            <input type="hidden" name="action" value="run_migrations">
            <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Version &amp; Migrationen prüfen</button>
          </form>
        </div>

        <div class="surface">
          <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Backup &amp; Export</h2>
          <p style="color:var(--mosaic-muted); font-size:0.92rem;">
            Lade einen JSON-Snapshot aller Klassen, Termine, Pausen-Einträge, Schülerprofile, Klassenbuch-Einträge, Folien, Blöcke, Aufgaben, Ressourcen, Räume und Einstellungen (inkl. App-Version) herunter.
          </p>
          <a class="btn" style="background:var(--mosaic-wine); color:#fff;" href="admin.php?export=json">JSON-Snapshot herunterladen</a>
        </div>
      </div>

    <?php elseif ($activeTab === 'calendar'): ?>
      <div class="grid-2">
        <div class="surface">
          <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap;">
            <h2 style="margin:0; font-size:1.2rem; color:var(--mosaic-plum);"><?= h(mosaicFormatMonthYear($firstTs)) ?></h2>
            <div style="display:flex; gap:6px;">
              <a class="btn btn-sm" style="border:1px solid var(--mosaic-line);" href="?tab=calendar&amp;ym=<?= h($prevYm) ?>">←</a>
              <a class="btn btn-sm" style="border:1px solid var(--mosaic-line);" href="?tab=calendar&amp;ym=<?= h(date('Y-m')) ?>">Heute</a>
              <a class="btn btn-sm" style="border:1px solid var(--mosaic-line);" href="?tab=calendar&amp;ym=<?= h($nextYm) ?>">→</a>
            </div>
          </div>

          <div class="cal-admin-grid">
            <?php foreach (['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'] as $d): ?>
              <div class="mini-cal-dow"><?= h($d) ?></div>
            <?php endforeach; ?>
            <?php for ($i = 1; $i < $startWeekday; $i++): ?>
              <div class="cal-admin-cell mini-cal-day--muted"></div>
            <?php endfor; ?>
            <?php for ($day = 1; $day <= $daysInMonth; $day++):
                $dStr = sprintf('%04d-%02d-%02d', $year, $month, $day);
                $dayEvs = $eventsByDate[$dStr] ?? [];
            ?>
              <div class="cal-admin-cell <?= !empty($dayEvs) ? 'has-ev' : '' ?>">
                <strong><?= $day ?></strong>
                <?php foreach (array_slice($dayEvs, 0, 2) as $dev): ?>
                  <span class="cal-chip"><?= h((string) $dev['title']) ?></span>
                <?php endforeach; ?>
              </div>
            <?php endfor; ?>
          </div>
        </div>

        <div class="surface">
          <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);"><?= $editEvent ? 'Termin bearbeiten' : 'Neuer Termin' ?></h2>
          <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
            <input type="hidden" name="tab" value="calendar">
            <input type="hidden" name="action" value="save_event">
            <input type="hidden" name="event_id" value="<?= h((string) ($editEvent['id'] ?? '')) ?>">

            <div class="field">
              <label for="ev_title">Titel *</label>
              <input id="ev_title" name="ev_title" type="text" required value="<?= h((string) ($editEvent['title'] ?? '')) ?>">
            </div>
            <div class="grid-3">
              <div class="field">
                <label for="ev_date">Datum *</label>
                <input id="ev_date" name="ev_date" type="date" required value="<?= h((string) ($editEvent['event_date'] ?? date('Y-m-d'))) ?>">
              </div>
              <div class="field">
                <label for="ev_start">Von</label>
                <input id="ev_start" name="ev_start" type="time" value="<?= h((string) ($editEvent['start_time'] ?? '13:15')) ?>">
              </div>
              <div class="field">
                <label for="ev_end">Bis</label>
                <input id="ev_end" name="ev_end" type="time" value="<?= h((string) ($editEvent['end_time'] ?? '14:00')) ?>">
              </div>
            </div>
            <div class="grid-2">
              <div class="field">
                <label for="ev_location">Ort / Raum</label>
                <input id="ev_location" name="ev_location" type="text" value="<?= h((string) ($editEvent['location'] ?? 'Mosaic-Raum')) ?>">
              </div>
              <div class="field">
                <label for="ev_category">Kategorie</label>
                <input id="ev_category" name="ev_category" type="text" value="<?= h((string) ($editEvent['category'] ?? 'Offener Treff')) ?>">
              </div>
            </div>
            <div class="field">
              <label for="ev_description">Beschreibung</label>
              <textarea id="ev_description" name="ev_description"><?= h((string) ($editEvent['description'] ?? '')) ?></textarea>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
              <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit"><?= $editEvent ? 'Änderungen speichern' : 'Termin anlegen' ?></button>
              <?php if ($editEvent): ?>
                <a class="btn" style="border:1px solid var(--mosaic-line);" href="?tab=calendar">Abbrechen</a>
              <?php endif; ?>
            </div>
          </form>
        </div>
      </div>

      <div class="surface" style="margin-top:18px;">
        <h2 style="margin:0 0 12px; font-size:1.15rem; color:var(--mosaic-plum);">Geplante Termine</h2>
        <?php if (empty($events)): ?>
          <p style="margin:0; color:var(--mosaic-muted);">Noch keine Termine vorhanden.</p>
        <?php else: ?>
          <?php foreach ($events as $ev): ?>
            <div class="event-card">
              <div class="event-top">
                <div>
                  <span class="tag"><?= h((string) $ev['category']) ?></span>
                  <strong style="margin-left:6px;"><?= h((string) $ev['title']) ?></strong>
                </div>
                <div style="display:flex; gap:6px; flex-wrap:wrap;">
                  <a class="btn btn-sm" style="border:1px solid var(--mosaic-line);" href="?tab=calendar&amp;edit_event=<?= urlencode((string) $ev['id']) ?>">Bearbeiten</a>
                  <form method="post" onsubmit="return confirm('Termin löschen?');">
                    <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                    <input type="hidden" name="tab" value="calendar">
                    <input type="hidden" name="action" value="delete_event">
                    <input type="hidden" name="event_id" value="<?= h((string) $ev['id']) ?>">
                    <button class="btn btn-sm btn-danger" type="submit">Löschen</button>
                  </form>
                </div>
              </div>
              <div style="font-size:0.88rem; color:var(--mosaic-muted);">
                <?= h((string) $ev['event_date']) ?>
                <?= (string) $ev['start_time'] !== '' ? ' · ' . h((string) $ev['start_time']) : '' ?>
                <?= (string) $ev['end_time'] !== '' ? '–' . h((string) $ev['end_time']) : '' ?>
                <?= (string) $ev['location'] !== '' ? ' · ' . h((string) $ev['location']) : '' ?>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>

    <?php elseif ($activeTab === 'announcement'): ?>
      <div class="surface">
        <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:12px;">
          <h2 style="margin:0; font-size:1.2rem; color:var(--mosaic-plum);">Sonderankündigung</h2>
          <form method="post" onsubmit="return confirm('Sonderankündigung wirklich löschen und deaktivieren?');">
            <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
            <input type="hidden" name="tab" value="announcement">
            <input type="hidden" name="action" value="delete_announcement">
            <button class="btn btn-sm btn-danger" type="submit">Ankündigung löschen</button>
          </form>
        </div>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
          <input type="hidden" name="tab" value="announcement">
          <input type="hidden" name="action" value="save_announcement">

          <div class="field">
            <label style="display:inline-flex; align-items:center; gap:8px;">
              <input type="checkbox" name="ann_enabled" <?= !empty($announcement['enabled']) ? 'checked' : '' ?>>
              Banner auf der Startseite aktivieren
            </label>
          </div>
          <div class="grid-2">
            <div class="field">
              <label for="ann_title">Titel</label>
              <input id="ann_title" name="ann_title" type="text" value="<?= h((string) ($announcement['title'] ?? '')) ?>">
            </div>
            <div class="field">
              <label for="ann_level">Stil</label>
              <?php $lvl = (string) ($announcement['level'] ?? 'info'); ?>
              <select id="ann_level" name="ann_level">
                <option value="info" <?= $lvl === 'info' ? 'selected' : '' ?>>Info</option>
                <option value="warning" <?= $lvl === 'warning' ? 'selected' : '' ?>>Hinweis</option>
                <option value="urgent" <?= $lvl === 'urgent' ? 'selected' : '' ?>>Wichtig</option>
              </select>
            </div>
          </div>
          <div class="field">
            <label for="ann_text">Text</label>
            <textarea id="ann_text" name="ann_text"><?= h((string) ($announcement['text'] ?? '')) ?></textarea>
          </div>
          <div class="grid-2">
            <div class="field">
              <label for="ann_cta_label">Button-Beschriftung (optional)</label>
              <input id="ann_cta_label" name="ann_cta_label" type="text" value="<?= h((string) ($announcement['cta_label'] ?? '')) ?>">
            </div>
            <div class="field">
              <label for="ann_cta_url">Button-Ziel (optional)</label>
              <input id="ann_cta_url" name="ann_cta_url" type="text" value="<?= h((string) ($announcement['cta_url'] ?? '')) ?>">
            </div>
          </div>
          <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Ankündigung speichern</button>
        </form>
      </div>

    <?php elseif ($activeTab === 'builder'): ?>
      <div class="surface" style="margin-bottom:18px;">
        <h2 style="margin:0 0 6px; font-size:1.2rem; color:var(--mosaic-plum);">Neuen Block hinzufügen</h2>
        <p style="margin:0 0 14px; color:var(--mosaic-muted); font-size:0.9rem;">Für <strong>Karten</strong> oder <strong>FAQ</strong> pro Zeile schreiben: <code>Titel | Meta | Text</code></p>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
          <input type="hidden" name="tab" value="builder">
          <input type="hidden" name="action" value="add_block">

          <div class="grid-2">
            <div class="field">
              <label for="block_type">Typ</label>
              <select id="block_type" name="block_type">
                <option value="text">Textabschnitt</option>
                <option value="cards">Karten-Raster</option>
                <option value="faq">FAQ (Aufklappbar)</option>
              </select>
            </div>
            <div class="field">
              <label for="block_title">Titel *</label>
              <input id="block_title" name="block_title" type="text" required>
            </div>
          </div>
          <div class="field">
            <label for="block_subtitle">Untertitel</label>
            <input id="block_subtitle" name="block_subtitle" type="text">
          </div>
          <div class="field">
            <label for="block_body">Text</label>
            <textarea id="block_body" name="block_body"></textarea>
          </div>
          <div class="field">
            <label for="block_items_raw">Einträge für Karten / FAQ (Titel | Meta | Text)</label>
            <textarea id="block_items_raw" name="block_items_raw"></textarea>
          </div>
          <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Block hinzufügen</button>
        </form>
      </div>

      <?php foreach ($blocks as $i => $blk):
          $decodedItems = json_decode((string) ($blk['items_json'] ?? '[]'), true);
          $lines = [];
          if (is_array($decodedItems)) {
              foreach ($decodedItems as $it) {
                  $lines[] = ($it['title'] ?? '') . ' | ' . ($it['meta'] ?? '') . ' | ' . ($it['text'] ?? '');
              }
          }
      ?>
        <div class="surface" style="margin-bottom:14px;">
          <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:12px;">
            <div>
              <span class="tag"><?= h((string) $blk['block_type']) ?></span>
              <strong style="margin-left:6px;"><?= h((string) $blk['title']) ?></strong>
            </div>
            <div style="display:flex; gap:6px; flex-wrap:wrap;">
              <form method="post">
                <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                <input type="hidden" name="tab" value="builder">
                <input type="hidden" name="action" value="move_block">
                <input type="hidden" name="block_id" value="<?= h((string) $blk['id']) ?>">
                <input type="hidden" name="dir" value="up">
                <button class="btn btn-sm" style="border:1px solid var(--mosaic-line);" type="submit" <?= $i === 0 ? 'disabled' : '' ?>>↑</button>
              </form>
              <form method="post">
                <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                <input type="hidden" name="tab" value="builder">
                <input type="hidden" name="action" value="move_block">
                <input type="hidden" name="block_id" value="<?= h((string) $blk['id']) ?>">
                <input type="hidden" name="dir" value="down">
                <button class="btn btn-sm" style="border:1px solid var(--mosaic-line);" type="submit" <?= $i === count($blocks) - 1 ? 'disabled' : '' ?>>↓</button>
              </form>
              <form method="post" onsubmit="return confirm('Block entfernen?');">
                <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                <input type="hidden" name="tab" value="builder">
                <input type="hidden" name="action" value="delete_block">
                <input type="hidden" name="block_id" value="<?= h((string) $blk['id']) ?>">
                <button class="btn btn-sm btn-danger" type="submit">Löschen</button>
              </form>
            </div>
          </div>

          <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
            <input type="hidden" name="tab" value="builder">
            <input type="hidden" name="action" value="update_block">
            <input type="hidden" name="block_id" value="<?= h((string) $blk['id']) ?>">

            <div class="field">
              <label style="display:inline-flex; align-items:center; gap:8px;">
                <input type="checkbox" name="blk_visible" <?= !empty($blk['visible']) ? 'checked' : '' ?>>
                Sichtbar auf Startseite
              </label>
            </div>
            <div class="grid-2">
              <div class="field">
                <label>Titel</label>
                <input name="blk_title" type="text" value="<?= h((string) $blk['title']) ?>">
              </div>
              <div class="field">
                <label>Untertitel</label>
                <input name="blk_subtitle" type="text" value="<?= h((string) $blk['subtitle']) ?>">
              </div>
            </div>
            <div class="field">
              <label>Text</label>
              <textarea name="blk_body"><?= h((string) $blk['body']) ?></textarea>
            </div>
            <?php if ((string) $blk['block_type'] !== 'text'): ?>
              <div class="field">
                <label>Einträge (Titel | Meta | Text)</label>
                <textarea name="blk_items_raw"><?= h(implode("\n", $lines)) ?></textarea>
              </div>
            <?php endif; ?>
            <button class="btn btn-sm" style="background:var(--mosaic-wine); color:#fff;" type="submit">Block speichern</button>
          </form>
        </div>
      <?php endforeach; ?>

    <?php elseif ($activeTab === 'settings'): ?>
      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Design, Logos &amp; Startseiten-Texte (v<?= h($savedAppVersion) ?>)</h2>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
          <input type="hidden" name="tab" value="settings">
          <input type="hidden" name="action" value="save_settings">

          <?php $curLogoMode = (string) ($settings['logo_mode'] ?? 'both'); ?>
          <div class="field">
            <label for="logo_mode">Logo-Anzeige (Eigenes Logo &amp; Schullogo)</label>
            <select id="logo_mode" name="logo_mode">
              <option value="both" <?= $curLogoMode === 'both' ? 'selected' : '' ?>>Beide Logos (Eigenes Logo + Schullogo)</option>
              <option value="own" <?= $curLogoMode === 'own' ? 'selected' : '' ?>>Nur eigenes Logo</option>
              <option value="school" <?= $curLogoMode === 'school' ? 'selected' : '' ?>>Nur Schullogo</option>
              <option value="none" <?= $curLogoMode === 'none' ? 'selected' : '' ?>>Gar kein Logo</option>
            </select>
          </div>

          <div class="grid-2">
            <div class="field">
              <label for="own_logo_path">Eigenes Logo (Bildpfad in assets/)</label>
              <input id="own_logo_path" name="own_logo_path" type="text" value="<?= h((string) ($settings['own_logo_path'] ?? 'assets/mosaic-icon.png')) ?>">
            </div>
            <div class="field">
              <label for="own_logo_label">Label eigenes Logo</label>
              <input id="own_logo_label" name="own_logo_label" type="text" value="<?= h((string) ($settings['own_logo_label'] ?? 'Mosaic')) ?>">
            </div>
          </div>

          <div class="grid-2">
            <div class="field">
              <label for="school_logo_path">Schullogo (Bildpfad in assets/)</label>
              <input id="school_logo_path" name="school_logo_path" type="text" value="<?= h((string) ($settings['school_logo_path'] ?? 'assets/ckr-logo.jpg')) ?>">
            </div>
            <div class="field">
              <label for="school_logo_label">Label Schullogo</label>
              <input id="school_logo_label" name="school_logo_label" type="text" value="<?= h((string) ($settings['school_logo_label'] ?? 'Schule')) ?>">
            </div>
          </div>

          <div class="grid-2">
            <div class="field">
              <label for="site_title">Seitentitel</label>
              <input id="site_title" name="site_title" type="text" value="<?= h((string) $settings['site_title']) ?>">
            </div>
            <div class="field">
              <label for="school_line">Schulzeile</label>
              <input id="school_line" name="school_line" type="text" value="<?= h((string) $settings['school_line']) ?>">
            </div>
          </div>
          <div class="grid-2">
            <div class="field">
              <label for="hero_eyebrow">Hero-Badge</label>
              <input id="hero_eyebrow" name="hero_eyebrow" type="text" value="<?= h((string) $settings['hero_eyebrow']) ?>">
            </div>
            <div class="field">
              <label for="hero_title">Hero-Überschrift</label>
              <input id="hero_title" name="hero_title" type="text" value="<?= h((string) $settings['hero_title']) ?>">
            </div>
          </div>
          <div class="field">
            <label for="hero_lead">Hero-Einleitung</label>
            <textarea id="hero_lead" name="hero_lead"><?= h((string) $settings['hero_lead']) ?></textarea>
          </div>
          <div class="grid-2">
            <div class="field">
              <label for="accent_primary">Primärfarbe</label>
              <input id="accent_primary" name="accent_primary" type="color" value="<?= h((string) $settings['accent_primary']) ?>">
            </div>
            <div class="field">
              <label for="accent_secondary">Sekundärfarbe</label>
              <input id="accent_secondary" name="accent_secondary" type="color" value="<?= h((string) $settings['accent_secondary']) ?>">
            </div>
          </div>
          <div class="field">
            <label for="legal_note">Footer / Rechtlicher Hinweis</label>
            <input id="legal_note" name="legal_note" type="text" value="<?= h((string) $settings['legal_note']) ?>">
          </div>
          <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Einstellungen speichern</button>
        </form>
      </div>

    <?php elseif ($activeTab === 'team'): ?>
      <?php if (!$canManageTeam): ?>
        <div class="surface">
          <p style="margin:0; color:var(--mosaic-muted);">Für die Account-Verwaltung wird die Berechtigung <code>team.manage</code> benötigt.</p>
        </div>
      <?php else: ?>
        <div class="grid-2">
          <div class="surface">
            <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Neuen Account anlegen</h2>
            <form method="post">
              <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
              <input type="hidden" name="tab" value="team">
              <input type="hidden" name="action" value="add_user">

              <div class="field">
                <label for="new_username">Benutzername *</label>
                <input id="new_username" name="new_username" type="text" required>
              </div>
              <div class="field">
                <label for="new_password">Passwort (mind. 8 Zeichen) *</label>
                <input id="new_password" name="new_password" type="password" required minlength="8" autocomplete="new-password">
              </div>
              <div class="field">
                <label for="new_role">Rolle</label>
                <select id="new_role" name="new_role">
                  <option value="editor">Editor (Team-Studio)</option>
                  <option value="admin">Admin (Team-Studio)</option>
                  <option value="teacher">Lehrkraft (Lehrer-Portal)</option>
                  <option value="student">Schüler*in (Schüler- &amp; Elternbereich)</option>
                  <option value="parent">Eltern (Schüler- &amp; Elternbereich)</option>
                </select>
              </div>
              <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Account anlegen</button>
            </form>
          </div>

          <div class="surface">
            <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Vorhandene Accounts</h2>
            <?php foreach ($users as $u): ?>
              <div class="user-row">
                <div>
                  <strong><?= h((string) $u['username']) ?></strong>
                  <span class="tag" style="margin-left:6px;"><?= h((string) $u['role']) ?></span>
                  <div style="font-size:0.82rem; color:var(--mosaic-muted);">
                    Status: <?= (int) $u['active'] === 1 ? 'Aktiv' : 'Deaktiviert' ?>
                  </div>
                </div>
                <form method="post">
                  <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                  <input type="hidden" name="tab" value="team">
                  <input type="hidden" name="action" value="toggle_user">
                  <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                  <button class="btn btn-sm" style="border:1px solid var(--mosaic-line);" type="submit">
                    <?= (int) $u['active'] === 1 ? 'Deaktivieren' : 'Aktivieren' ?>
                  </button>
                </form>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  <?php endif; ?>

  <?php if ($disambiguationPrompt !== null && $currentUser !== null):
      $f = $disambiguationPrompt['form_data'];
  ?>
    <div class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="disambigTitle">
      <div class="modal-card">
        <span class="tag">Mehrere Treffer gefunden</span>
        <h2 id="disambigTitle" style="margin:10px 0 6px; font-size:1.25rem; color:var(--mosaic-plum);">Bitte Schüler*in auswählen</h2>
        <p style="margin:0 0 14px; font-size:0.9rem; color:var(--mosaic-muted);">
          Für mindestens einen eingetragenen Namen gibt es mehrere passende Schüler*innen. Wähle aus, wer gemeint ist:
        </p>

        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
          <input type="hidden" name="tab" value="classbook">
          <input type="hidden" name="action" value="add_classbook">
          <input type="hidden" name="force_save_ambiguity" value="1">
          <input type="hidden" name="entry_date" value="<?= h((string) $f['entry_date']) ?>">
          <input type="hidden" name="slot_label" value="<?= h((string) $f['slot_label']) ?>">
          <input type="hidden" name="group_or_class" value="<?= h((string) $f['group_or_class']) ?>">
          <input type="hidden" name="room_label" value="<?= h((string) $f['room_label']) ?>">
          <input type="hidden" name="mood_tag" value="<?= h((string) $f['mood_tag']) ?>">
          <input type="hidden" name="topic_summary" value="<?= h((string) $f['topic_summary']) ?>">
          <input type="hidden" name="notes" value="<?= h((string) $f['notes']) ?>">
          <input type="hidden" name="follow_up" value="<?= h((string) $f['follow_up']) ?>">
          <input type="hidden" name="attendees_csv" value="<?= h((string) $f['attendees_csv']) ?>">
          <?php if (!empty($f['visible_to_students'])): ?>
            <input type="hidden" name="visible_to_students" value="1">
          <?php endif; ?>
          <?php if (!empty($f['visible_to_parents'])): ?>
            <input type="hidden" name="visible_to_parents" value="1">
          <?php endif; ?>
          <?php foreach (($f['selected_classes'] ?? []) as $sc): ?>
            <input type="hidden" name="selected_classes[]" value="<?= h((string) $sc) ?>">
          <?php endforeach; ?>
          <?php foreach (($f['selected_student_ids'] ?? []) as $ssid): ?>
            <input type="hidden" name="selected_student_ids[]" value="<?= h((string) $ssid) ?>">
          <?php endforeach; ?>

          <?php foreach ($disambiguationPrompt['ambiguous_groups'] as $grp): ?>
            <div style="border:1px solid var(--mosaic-line); border-radius:12px; padding:12px; margin-bottom:12px; background:#fcf9fb;">
              <div style="font-weight:700; margin-bottom:8px;">Eingabe: „<?= h((string) $grp['query']) ?>“</div>
              <?php foreach (($grp['candidates'] ?? []) as $cand): ?>
                <label class="picker-item">
                  <input type="checkbox" name="selected_student_ids[]" value="<?= h((string) $cand['id']) ?>" checked>
                  <span>
                    <strong><?= h((string) $cand['display_name']) ?></strong>
                    <?= (string) ($cand['class_label'] ?? '') !== '' ? ' · Klasse ' . h((string) $cand['class_label']) : '' ?>
                  </span>
                </label>
              <?php endforeach; ?>
            </div>
          <?php endforeach; ?>

          <div style="display:flex; gap:10px; justify-content:flex-end; flex-wrap:wrap;">
            <a class="btn btn-sm" style="border:1px solid var(--mosaic-line);" href="?tab=classbook">Abbrechen</a>
            <button class="btn btn-sm" style="background:var(--mosaic-wine); color:#fff;" type="submit">Auswahl übernehmen &amp; speichern</button>
          </div>
        </form>
      </div>
    </div>
  <?php endif; ?>
</main>
<?= mosaicRenderAutoSyncScript('api_sync.php', 20000, false) ?>
</body>
</html>