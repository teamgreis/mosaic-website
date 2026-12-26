<?php
declare(strict_types=1);

const MOSAIC_DATA_DIR = __DIR__ . '/data';
const MOSAIC_CONFIG_FILE = MOSAIC_DATA_DIR . '/config.php';
const MOSAIC_LEGACY_CONTENT_FILE = MOSAIC_DATA_DIR . '/content.json';
const MOSAIC_LATEST_SCHEMA_VERSION = 5;
const MOSAIC_APP_VERSION = '1.2.0';

function mosaicSendSecurityHeaders(): void
{
    if (headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

function mosaicStartSession(): void
{
    mosaicSendSecurityHeaders();
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => $isHttps,
    ]);
    session_start();
}

function mosaicFormatMonthYear(int $timestamp): string
{
    if (class_exists('IntlDateFormatter')) {
        $fmt = new IntlDateFormatter(
            'de_DE',
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            date_default_timezone_get(),
            IntlDateFormatter::GREGORIAN,
            'MMMM yyyy'
        );
        $formatted = $fmt->format($timestamp);
        if (is_string($formatted) && $formatted !== '') {
            return $formatted;
        }
    }

    $months = [
        1 => 'Januar', 2 => 'Februar', 3 => 'März', 4 => 'April',
        5 => 'Mai', 6 => 'Juni', 7 => 'Juli', 8 => 'August',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Dezember',
    ];
    $m = (int) date('n', $timestamp);
    $y = (int) date('Y', $timestamp);
    return ($months[$m] ?? date('F', $timestamp)) . ' ' . $y;
}

function mosaicLoadConfig(): ?array
{
    $envHost = getenv('MOSAIC_DB_HOST');
    $envName = getenv('MOSAIC_DB_NAME');
    $envUser = getenv('MOSAIC_DB_USER');
    $envPass = getenv('MOSAIC_DB_PASS');

    if (
        is_string($envHost) && $envHost !== '' &&
        is_string($envName) && $envName !== '' &&
        is_string($envUser) && $envUser !== ''
    ) {
        return [
            'host' => $envHost,
            'name' => $envName,
            'user' => $envUser,
            'pass' => is_string($envPass) ? $envPass : '',
        ];
    }

    if (is_file(MOSAIC_CONFIG_FILE) && is_readable(MOSAIC_CONFIG_FILE)) {
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate(MOSAIC_CONFIG_FILE, true);
        }
        $cfg = require MOSAIC_CONFIG_FILE;
        if (is_array($cfg) && !empty($cfg['host']) && !empty($cfg['name']) && !empty($cfg['user'])) {
            return [
                'host' => (string) $cfg['host'],
                'name' => (string) $cfg['name'],
                'user' => (string) $cfg['user'],
                'pass' => (string) ($cfg['pass'] ?? ''),
            ];
        }
    }

    return null;
}

function mosaicSaveConfig(array $cfg): void
{
    if (!is_dir(MOSAIC_DATA_DIR) && !@mkdir(MOSAIC_DATA_DIR, 0770, true) && !is_dir(MOSAIC_DATA_DIR)) {
        throw new RuntimeException('Verzeichnis data/ konnte nicht angelegt werden.');
    }
    @chmod(MOSAIC_DATA_DIR, 0770);

    if (!is_writable(MOSAIC_DATA_DIR)) {
        throw new RuntimeException('Verzeichnis data/ ist für den PHP-Prozess nicht beschreibbar.');
    }

    $export = var_export([
        'host' => (string) $cfg['host'],
        'name' => (string) $cfg['name'],
        'user' => (string) $cfg['user'],
        'pass' => (string) ($cfg['pass'] ?? ''),
    ], true);

    $php = "<?php\ndeclare(strict_types=1);\n\nreturn " . $export . ";\n";
    $tmpFile = MOSAIC_CONFIG_FILE . '.tmp.' . bin2hex(random_bytes(4));

    if (@file_put_contents($tmpFile, $php, LOCK_EX) === false) {
        throw new RuntimeException('Konfigurationsdatei data/config.php konnte nicht geschrieben werden.');
    }

    @chmod($tmpFile, 0660);

    if (!@rename($tmpFile, MOSAIC_CONFIG_FILE)) {
        @unlink($tmpFile);
        if (@file_put_contents(MOSAIC_CONFIG_FILE, $php, LOCK_EX) === false) {
            throw new RuntimeException('Konfigurationsdatei data/config.php konnte nicht finalisiert werden.');
        }
    }

    @chmod(MOSAIC_CONFIG_FILE, 0660);

    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate(MOSAIC_CONFIG_FILE, true);
    }

    if (mosaicLoadConfig() === null) {
        throw new RuntimeException('Konfigurationsdatei data/config.php wurde geschrieben, ist aber nicht lesbar.');
    }
}

function mosaicCreatePdo(array $cfg, bool $includeDbName = true): PDO
{
    $host = trim((string) ($cfg['host'] ?? ''));
    $port = null;
    if (preg_match('/^\[([^\]]+)\]:(\d+)$/', $host, $m)) {
        $host = $m[1];
        $port = (int) $m[2];
    } elseif (substr_count($host, ':') === 1 && preg_match('/^([^:]+):(\d+)$/', $host, $m)) {
        $host = $m[1];
        $port = (int) $m[2];
    }

    $dsn = 'mysql:host=' . $host;
    if ($port !== null && $port > 0 && $port <= 65535) {
        $dsn .= ';port=' . $port;
    }
    $dsn .= ';charset=utf8mb4';
    if ($includeDbName) {
        $dsn .= ';dbname=' . $cfg['name'];
    }

    return new PDO($dsn, (string) $cfg['user'], (string) ($cfg['pass'] ?? ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function mosaicDb(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $cfg = mosaicLoadConfig();
    if ($cfg === null) {
        throw new RuntimeException('Datenbank ist noch nicht konfiguriert.');
    }

    $pdo = mosaicCreatePdo($cfg, true);
    return $pdo;
}

function mosaicGetSchemaVersion(PDO $db): int
{
    $stmt = $db->prepare("SELECT `meta_value` FROM `mosaic_meta` WHERE `meta_key` = 'schema_version' LIMIT 1");
    $stmt->execute();
    $val = $stmt->fetchColumn();
    return is_string($val) && ctype_digit(trim($val)) ? (int) trim($val) : 0;
}

function mosaicSetSchemaVersion(PDO $db, int $version): void
{
    $stmt = $db->prepare(
        "INSERT INTO `mosaic_meta` (`meta_key`, `meta_value`) VALUES ('schema_version', :v)
         ON DUPLICATE KEY UPDATE `meta_value` = VALUES(`meta_value`)"
    );
    $stmt->execute([':v' => (string) $version]);
}

function mosaicGetSavedAppVersion(PDO $db): string
{
    $stmt = $db->prepare("SELECT `meta_value` FROM `mosaic_meta` WHERE `meta_key` = 'app_version' LIMIT 1");
    $stmt->execute();
    $val = $stmt->fetchColumn();
    if (!is_string($val) || trim($val) === '') {
        return MOSAIC_APP_VERSION;
    }
    $decoded = json_decode($val, true);
    if (is_array($decoded) && !empty($decoded['version'])) {
        return (string) $decoded['version'];
    }
    return trim($val, "\" \t\n\r");
}

function mosaicSyncAppVersion(PDO $db, string $version = MOSAIC_APP_VERSION): string
{
    $ver = trim($version) !== '' ? trim($version) : MOSAIC_APP_VERSION;
    $payload = json_encode([
        'version' => $ver,
        'schema_version' => MOSAIC_LATEST_SCHEMA_VERSION,
        'updated_at' => date('c'),
    ], JSON_UNESCAPED_UNICODE);

    $stmt = $db->prepare(
        "INSERT INTO `mosaic_meta` (`meta_key`, `meta_value`) VALUES ('app_version', :v)
         ON DUPLICATE KEY UPDATE `meta_value` = VALUES(`meta_value`)"
    );
    $stmt->execute([':v' => $payload !== false ? $payload : $ver]);

    $sStmt = $db->prepare("SELECT `meta_value` FROM `mosaic_meta` WHERE `meta_key` = 'settings' LIMIT 1");
    $sStmt->execute();
    $rawSettings = $sStmt->fetchColumn();
    if (is_string($rawSettings) && $rawSettings !== '') {
        $dec = json_decode($rawSettings, true);
        if (is_array($dec) && (($dec['app_version'] ?? '') !== $ver)) {
            $dec['app_version'] = $ver;
            $uStmt = $db->prepare("UPDATE `mosaic_meta` SET `meta_value` = :v WHERE `meta_key` = 'settings'");
            $uStmt->execute([':v' => json_encode($dec, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?: $rawSettings]);
        }
    }

    return $ver;
}

function mosaicGetDataFingerprint(PDO $db): string
{
    $parts = [
        MOSAIC_APP_VERSION,
        (string) mosaicGetSchemaVersion($db),
    ];

    $queries = [
        "SELECT COALESCE(GROUP_CONCAT(CONCAT(`meta_key`, ':', MD5(`meta_value`)) ORDER BY `meta_key` SEPARATOR '|'), '') FROM `mosaic_meta`",
        "SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(`id`), '')) FROM `mosaic_events`",
        "SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(`id`), ''), ':', COALESCE(SUM(`visible`), 0)) FROM `mosaic_slides`",
        "SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(`id`), ''), ':', COALESCE(SUM(`visible`), 0)) FROM `mosaic_blocks`",
        "SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(`id`), '')) FROM `mosaic_break_duty`",
        "SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(`id`), '')) FROM `mosaic_classbook_entries`",
        "SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(`id`), '')) FROM `mosaic_students`",
        "SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(`id`), '')) FROM `mosaic_classes`",
        "SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(`id`), '')) FROM `mosaic_tasks`",
        "SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(`id`), '')) FROM `mosaic_messages`",
        "SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(`id`), '')) FROM `mosaic_room_bookings`",
        "SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(`id`), '')) FROM `mosaic_support_requests`",
    ];

    foreach ($queries as $sql) {
        try {
            $parts[] = (string) $db->query($sql)->fetchColumn();
        } catch (Throwable $e) {
            $parts[] = 'err';
        }
    }

    return sha1(implode('||', $parts));
}

function mosaicRenderAutoSyncScript(string $pollUrl = 'api_sync.php', int $intervalMs = 15000, bool $autoReload = true): string
{
    $verEsc = htmlspecialchars(MOSAIC_APP_VERSION, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $urlJson = json_encode($pollUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
    $ms = max(5000, min(120000, $intervalMs));
    $reloadBool = $autoReload ? 'true' : 'false';

    return <<<HTML
<script>
(function () {
  const POLL_URL = {$urlJson};
  const INTERVAL_MS = {$ms};
  const AUTO_RELOAD = {$reloadBool};
  const CLIENT_VERSION = "{$verEsc}";
  let lastFingerprint = null;
  let syncing = false;

  async function checkUpdates(forceReloadIfChanged) {
    if (syncing || document.hidden) return;
    syncing = true;
    try {
      const sep = POLL_URL.includes('?') ? '&' : '?';
      const res = await fetch(POLL_URL + sep + '_t=' + Date.now(), {
        cache: 'no-store',
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' }
      });
      if (!res.ok) return;
      const data = await res.json();
      if (!data || !data.ok) return;

      const fp = String(data.fingerprint || '');
      const srvVer = String(data.app_version || CLIENT_VERSION);

      if (lastFingerprint === null) {
        lastFingerprint = fp;
        return;
      }

      if (fp !== lastFingerprint || srvVer !== CLIENT_VERSION) {
        lastFingerprint = fp;
        window.dispatchEvent(new CustomEvent('mosaic:data-updated', { detail: data }));
        if (AUTO_RELOAD || forceReloadIfChanged) {
          window.location.reload();
        }
      }
    } catch (err) {
      // Stiller Fallback bei Netzwerkunterbrechung
    } finally {
      syncing = false;
    }
  }

  checkUpdates(false);
  setInterval(function () {
    checkUpdates(false);
  }, INTERVAL_MS);

  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) {
      checkUpdates(false);
    }
  });
})();
</script>
HTML;
}

function mosaicHasColumn(PDO $db, string $table, string $column): bool
{
    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
         WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = :t AND `COLUMN_NAME` = :c"
    );
    $stmt->execute([':t' => $table, ':c' => $column]);
    return (int) $stmt->fetchColumn() > 0;
}

function runMosaicMigrations(PDO $db): void
{
    $current = mosaicGetSchemaVersion($db);

    if ($current < 1) {
        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_users` (
              `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `username` VARCHAR(64) NOT NULL,
              `password_hash` VARCHAR(255) NOT NULL,
              `role` VARCHAR(32) NOT NULL DEFAULT 'editor',
              `active` TINYINT(1) NOT NULL DEFAULT 1,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_username` (`username`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_events` (
              `id` VARCHAR(40) NOT NULL,
              `title` VARCHAR(200) NOT NULL,
              `event_date` DATE NOT NULL,
              `start_time` VARCHAR(10) NOT NULL DEFAULT '',
              `end_time` VARCHAR(10) NOT NULL DEFAULT '',
              `location` VARCHAR(150) NOT NULL DEFAULT '',
              `category` VARCHAR(80) NOT NULL DEFAULT 'Offener Treff',
              `description` TEXT NOT NULL,
              PRIMARY KEY (`id`),
              KEY `idx_event_date` (`event_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_blocks` (
              `id` VARCHAR(40) NOT NULL,
              `sort_order` INT NOT NULL DEFAULT 0,
              `block_type` VARCHAR(20) NOT NULL DEFAULT 'text',
              `title` VARCHAR(200) NOT NULL,
              `subtitle` VARCHAR(255) NOT NULL DEFAULT '',
              `body` TEXT NOT NULL,
              `items_json` LONGTEXT NOT NULL,
              `visible` TINYINT(1) NOT NULL DEFAULT 1,
              PRIMARY KEY (`id`),
              KEY `idx_sort` (`sort_order`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_meta` (
              `meta_key` VARCHAR(64) NOT NULL,
              `meta_value` LONGTEXT NOT NULL,
              PRIMARY KEY (`meta_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        mosaicSetSchemaVersion($db, 1);
        $current = 1;
    }

    if ($current < 2) {
        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_break_duty` (
              `id` VARCHAR(40) NOT NULL,
              `duty_date` DATE NOT NULL,
              `break_slot` VARCHAR(60) NOT NULL DEFAULT '1. Pause',
              `person_name` VARCHAR(120) NOT NULL,
              `person_role` VARCHAR(60) NOT NULL DEFAULT 'Lehrkraft',
              `room_or_area` VARCHAR(120) NOT NULL DEFAULT 'Mosaic-Raum',
              `notes` TEXT NOT NULL,
              PRIMARY KEY (`id`),
              KEY `idx_duty_date_slot` (`duty_date`, `break_slot`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_slides` (
              `id` VARCHAR(40) NOT NULL,
              `sort_order` INT NOT NULL DEFAULT 0,
              `title` VARCHAR(200) NOT NULL,
              `badge` VARCHAR(80) NOT NULL DEFAULT 'Info',
              `body` TEXT NOT NULL,
              `image_url` VARCHAR(255) NOT NULL DEFAULT '',
              `duration_sec` INT NOT NULL DEFAULT 12,
              `audience` VARCHAR(30) NOT NULL DEFAULT 'both',
              `visible` TINYINT(1) NOT NULL DEFAULT 1,
              PRIMARY KEY (`id`),
              KEY `idx_slide_order` (`sort_order`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $slideCount = (int) $db->query("SELECT COUNT(*) FROM `mosaic_slides`")->fetchColumn();
        if ($slideCount === 0) {
            $sStmt = $db->prepare(
                "INSERT INTO `mosaic_slides` (`id`, `sort_order`, `title`, `badge`, `body`, `image_url`, `duration_sec`, `audience`, `visible`)
                 VALUES (:id, :ord, :title, :badge, :body, :img, :dur, :aud, 1)"
            );
            $sStmt->execute([
                ':id' => 'sld_welcome',
                ':ord' => 1,
                ':title' => 'Willkommen im Mosaic Safe Space',
                ':badge' => 'Safe Space',
                ':body' => 'Ruhe, offene Ohren und gemeinsame Aktionen an der Carl-Krämer-Realschule Hilchenbach.',
                ':img' => 'assets/mosaic-banner.png',
                ':dur' => 12,
                ':aud' => 'both',
            ]);
            $sStmt->execute([
                ':id' => 'sld_team',
                ':ord' => 2,
                ':title' => 'Pausen- & Team-Infos',
                ':badge' => 'Pausen',
                ':body' => 'Aktuelle Pausenbesetzung und Hinweise für Lehrkräfte und Team im geschützten Bereich.',
                ':img' => 'assets/mosaic-badge.png',
                ':dur' => 12,
                ':aud' => 'teachers',
            ]);
        }

        mosaicSetSchemaVersion($db, 2);
        $current = 2;
    }

    if ($current < 3) {
        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_students` (
              `id` VARCHAR(40) NOT NULL,
              `username` VARCHAR(64) DEFAULT NULL,
              `first_name` VARCHAR(80) NOT NULL DEFAULT '',
              `last_name` VARCHAR(80) NOT NULL DEFAULT '',
              `display_name` VARCHAR(140) NOT NULL,
              `class_label` VARCHAR(60) NOT NULL DEFAULT '',
              `group_tag` VARCHAR(80) NOT NULL DEFAULT 'Offener Raum',
              `support_note` TEXT NOT NULL,
              `share_with_parents` TINYINT(1) NOT NULL DEFAULT 0,
              `active` TINYINT(1) NOT NULL DEFAULT 1,
              PRIMARY KEY (`id`),
              KEY `idx_student_class` (`class_label`),
              KEY `idx_student_user` (`username`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_parent_students` (
              `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `parent_username` VARCHAR(64) NOT NULL,
              `student_id` VARCHAR(40) NOT NULL,
              `relation_label` VARCHAR(60) NOT NULL DEFAULT 'Erziehungsberechtigte/r',
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_parent_student` (`parent_username`, `student_id`),
              KEY `idx_parent_user` (`parent_username`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_classbook_entries` (
              `id` VARCHAR(40) NOT NULL,
              `entry_date` DATE NOT NULL,
              `slot_label` VARCHAR(60) NOT NULL DEFAULT '1. Pause',
              `group_or_class` VARCHAR(100) NOT NULL DEFAULT 'Safe Space',
              `room_label` VARCHAR(100) NOT NULL DEFAULT 'Mosaic-Raum',
              `author_user` VARCHAR(64) NOT NULL DEFAULT '',
              `mood_tag` VARCHAR(60) NOT NULL DEFAULT 'Ruhig & offen',
              `topic_summary` VARCHAR(220) NOT NULL,
              `notes` TEXT NOT NULL,
              `follow_up` TEXT NOT NULL,
              `attendees_json` LONGTEXT NOT NULL,
              `student_ids_json` LONGTEXT NOT NULL,
              `visible_to_students` TINYINT(1) NOT NULL DEFAULT 1,
              `visible_to_parents` TINYINT(1) NOT NULL DEFAULT 0,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_cb_date` (`entry_date`),
              KEY `idx_cb_group` (`group_or_class`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        mosaicSetSchemaVersion($db, 3);
        $current = 3;
    }

    if ($current < 4) {
        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_permissions` (
              `perm_key` VARCHAR(80) NOT NULL,
              `description` VARCHAR(200) NOT NULL DEFAULT '',
              PRIMARY KEY (`perm_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_role_permissions` (
              `role` VARCHAR(32) NOT NULL,
              `perm_key` VARCHAR(80) NOT NULL,
              PRIMARY KEY (`role`, `perm_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_user_permissions` (
              `user_id` INT UNSIGNED NOT NULL,
              `perm_key` VARCHAR(80) NOT NULL,
              `allowed` TINYINT(1) NOT NULL DEFAULT 1,
              PRIMARY KEY (`user_id`, `perm_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_audit_logs` (
              `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              `actor_user` VARCHAR(64) NOT NULL DEFAULT '',
              `action_key` VARCHAR(80) NOT NULL,
              `target_type` VARCHAR(60) NOT NULL DEFAULT '',
              `target_id` VARCHAR(80) NOT NULL DEFAULT '',
              `details` VARCHAR(255) NOT NULL DEFAULT '',
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_audit_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_notifications` (
              `id` VARCHAR(40) NOT NULL,
              `recipient_user` VARCHAR(64) NOT NULL,
              `title` VARCHAR(180) NOT NULL,
              `body` TEXT NOT NULL,
              `link_url` VARCHAR(255) NOT NULL DEFAULT '',
              `is_read` TINYINT(1) NOT NULL DEFAULT 0,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_notif_user_read` (`recipient_user`, `is_read`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_messages` (
              `id` VARCHAR(40) NOT NULL,
              `sender_user` VARCHAR(64) NOT NULL,
              `recipient_user` VARCHAR(64) NOT NULL,
              `subject` VARCHAR(180) NOT NULL,
              `body` TEXT NOT NULL,
              `read_at` TIMESTAMP NULL DEFAULT NULL,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_msg_recipient` (`recipient_user`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_tasks` (
              `id` VARCHAR(40) NOT NULL,
              `title` VARCHAR(200) NOT NULL,
              `project_area` VARCHAR(80) NOT NULL DEFAULT 'Safe Space',
              `priority` VARCHAR(20) NOT NULL DEFAULT 'normal',
              `status` VARCHAR(24) NOT NULL DEFAULT 'open',
              `assignee_user` VARCHAR(64) NOT NULL DEFAULT '',
              `due_date` DATE DEFAULT NULL,
              `description` TEXT NOT NULL,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_task_status` (`status`, `priority`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_task_comments` (
              `id` VARCHAR(40) NOT NULL,
              `task_id` VARCHAR(40) NOT NULL,
              `author_user` VARCHAR(64) NOT NULL,
              `comment_text` TEXT NOT NULL,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_tc_task` (`task_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_resources` (
              `id` VARCHAR(40) NOT NULL,
              `category` VARCHAR(80) NOT NULL DEFAULT 'Allgemein',
              `title` VARCHAR(200) NOT NULL,
              `summary` TEXT NOT NULL,
              `contact_info` VARCHAR(200) NOT NULL DEFAULT '',
              `audience` VARCHAR(30) NOT NULL DEFAULT 'all',
              `published` TINYINT(1) NOT NULL DEFAULT 1,
              `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_res_cat` (`category`, `published`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_rooms` (
              `id` VARCHAR(40) NOT NULL,
              `name` VARCHAR(120) NOT NULL,
              `location` VARCHAR(120) NOT NULL DEFAULT '',
              `capacity` INT NOT NULL DEFAULT 10,
              `equipment` VARCHAR(255) NOT NULL DEFAULT '',
              `active` TINYINT(1) NOT NULL DEFAULT 1,
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_room_bookings` (
              `id` VARCHAR(40) NOT NULL,
              `room_id` VARCHAR(40) NOT NULL,
              `booking_date` DATE NOT NULL,
              `start_time` VARCHAR(10) NOT NULL,
              `end_time` VARCHAR(10) NOT NULL,
              `purpose` VARCHAR(200) NOT NULL,
              `booked_by` VARCHAR(64) NOT NULL DEFAULT '',
              PRIMARY KEY (`id`),
              KEY `idx_rb_room_date` (`room_id`, `booking_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_event_registrations` (
              `id` VARCHAR(40) NOT NULL,
              `event_id` VARCHAR(40) NOT NULL,
              `participant_label` VARCHAR(140) NOT NULL,
              `status` VARCHAR(24) NOT NULL DEFAULT 'registered',
              `notes` VARCHAR(255) NOT NULL DEFAULT '',
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_er_event` (`event_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_support_requests` (
              `id` VARCHAR(40) NOT NULL,
              `requester_user` VARCHAR(64) DEFAULT NULL,
              `is_anonymous` TINYINT(1) NOT NULL DEFAULT 0,
              `assigned_to` VARCHAR(64) NOT NULL DEFAULT '',
              `topic_category` VARCHAR(80) NOT NULL DEFAULT 'Allgemein',
              `message` TEXT NOT NULL,
              `status` VARCHAR(24) NOT NULL DEFAULT 'open',
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_sr_status` (`status`, `assigned_to`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_appointments` (
              `id` VARCHAR(40) NOT NULL,
              `request_id` VARCHAR(40) DEFAULT NULL,
              `counselor_user` VARCHAR(64) NOT NULL,
              `appt_date` DATE NOT NULL,
              `start_time` VARCHAR(10) NOT NULL,
              `end_time` VARCHAR(10) NOT NULL,
              `status` VARCHAR(24) NOT NULL DEFAULT 'available',
              `notes` VARCHAR(255) NOT NULL DEFAULT '',
              PRIMARY KEY (`id`),
              KEY `idx_appt_date_status` (`appt_date`, `status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $perms = [
            ['dashboard.view', 'Übersicht und Kennzahlen einsehen'],
            ['calendar.view', 'Kalender einsehen'],
            ['calendar.create', 'Termine anlegen'],
            ['calendar.edit', 'Termine bearbeiten'],
            ['calendar.delete', 'Termine löschen'],
            ['students.view', 'Schülerprofile einsehen'],
            ['students.create', 'Schülerprofile anlegen'],
            ['students.edit', 'Schülerprofile und Zuordnungen pflegen'],
            ['classbook.view', 'Klassenbuch einsehen'],
            ['classbook.create', 'Klassenbucheinträge erstellen'],
            ['classbook.edit', 'Klassenbucheinträge bearbeiten'],
            ['classbook.export', 'Klassenbuch exportieren'],
            ['requests.view_assigned', 'Zugewiesene Gesprächsanfragen einsehen'],
            ['requests.manage_assigned', 'Zugewiesene Gesprächsanfragen bearbeiten'],
            ['team.manage', 'Team- und Nutzerkonten verwalten'],
            ['system.manage', 'Systemeinstellungen, Migrationen und Backups verwalten'],
            ['audit.view', 'Audit-Protokoll einsehen'],
        ];
        $pStmt = $db->prepare(
            "INSERT IGNORE INTO `mosaic_permissions` (`perm_key`, `description`) VALUES (:k, :d)"
        );
        foreach ($perms as [$pk, $pd]) {
            $pStmt->execute([':k' => $pk, ':d' => $pd]);
        }

        $rolePerms = [
            'admin' => array_column($perms, 0),
            'editor' => ['dashboard.view', 'calendar.view', 'calendar.create', 'calendar.edit', 'students.view', 'students.create', 'students.edit', 'classbook.view', 'classbook.create', 'classbook.edit'],
            'teacher' => ['dashboard.view', 'calendar.view', 'students.view', 'classbook.view', 'classbook.create', 'requests.view_assigned', 'requests.manage_assigned'],
            'student' => ['calendar.view', 'classbook.view'],
            'parent' => ['calendar.view', 'classbook.view'],
        ];
        $rpStmt = $db->prepare(
            "INSERT IGNORE INTO `mosaic_role_permissions` (`role`, `perm_key`) VALUES (:r, :k)"
        );
        foreach ($rolePerms as $rName => $rList) {
            foreach ($rList as $pk) {
                $rpStmt->execute([':r' => $rName, ':k' => $pk]);
            }
        }

        mosaicSetSchemaVersion($db, 4);
        $current = 4;
    }

    if ($current < 5) {
        $db->exec(
            "CREATE TABLE IF NOT EXISTS `mosaic_classes` (
              `id` VARCHAR(40) NOT NULL,
              `class_name` VARCHAR(60) NOT NULL,
              `grade_label` VARCHAR(40) NOT NULL DEFAULT '',
              `teacher_1` VARCHAR(120) NOT NULL DEFAULT '',
              `teacher_2` VARCHAR(120) NOT NULL DEFAULT '',
              `notes` VARCHAR(255) NOT NULL DEFAULT '',
              `sort_order` INT NOT NULL DEFAULT 0,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_class_name` (`class_name`),
              KEY `idx_class_sort` (`sort_order`, `class_name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        if (!mosaicHasColumn($db, 'mosaic_students', 'first_name')) {
            $db->exec("ALTER TABLE `mosaic_students` ADD COLUMN `first_name` VARCHAR(80) NOT NULL DEFAULT '' AFTER `username`");
        }
        if (!mosaicHasColumn($db, 'mosaic_students', 'last_name')) {
            $db->exec("ALTER TABLE `mosaic_students` ADD COLUMN `last_name` VARCHAR(80) NOT NULL DEFAULT '' AFTER `first_name`");
        }
        if (!mosaicHasColumn($db, 'mosaic_classbook_entries', 'student_ids_json')) {
            $db->exec("ALTER TABLE `mosaic_classbook_entries` ADD COLUMN `student_ids_json` LONGTEXT NOT NULL AFTER `attendees_json`");
        }

        $existingStudents = $db->query("SELECT `id`, `first_name`, `last_name`, `display_name` FROM `mosaic_students`")->fetchAll();
        $updStudent = $db->prepare(
            "UPDATE `mosaic_students` SET `first_name` = :fn, `last_name` = :ln, `display_name` = :dn WHERE `id` = :id"
        );
        foreach ($existingStudents as $st) {
            $fn = trim((string) ($st['first_name'] ?? ''));
            $ln = trim((string) ($st['last_name'] ?? ''));
            $dn = trim((string) ($st['display_name'] ?? ''));
            if ($fn === '' && $ln === '' && $dn !== '') {
                $parts = preg_split('/\s+/', $dn, 2) ?: [$dn];
                $fn = trim($parts[0] ?? '');
                $ln = trim($parts[1] ?? '');
            }
            $finalDn = trim($fn . ' ' . $ln) ?: $dn;
            $updStudent->execute([
                ':id' => (string) $st['id'],
                ':fn' => $fn,
                ':ln' => $ln,
                ':dn' => $finalDn,
            ]);
        }

        $existingClasses = $db->query("SELECT DISTINCT TRIM(`class_label`) AS c FROM `mosaic_students` WHERE TRIM(`class_label`) != ''")->fetchAll();
        $insClass = $db->prepare(
            "INSERT IGNORE INTO `mosaic_classes` (`id`, `class_name`, `grade_label`, `teacher_1`, `teacher_2`, `notes`, `sort_order`)
             VALUES (:id, :cname, :glabel, '', '', '', :ord)"
        );
        $ord = 1;
        foreach ($existingClasses as $cRow) {
            $cName = (string) ($cRow['c'] ?? '');
            if ($cName !== '') {
                $insClass->execute([
                    ':id' => 'cls_' . substr(md5(mb_strtolower($cName)), 0, 12),
                    ':cname' => $cName,
                    ':glabel' => preg_replace('/[^0-9]/', '', $cName) ?? '',
                    ':ord' => $ord++,
                ]);
            }
        }

        mosaicSetSchemaVersion($db, 5);
        $current = 5;
    }

    mosaicSyncAppVersion($db, MOSAIC_APP_VERSION);
}

function mosaicHasPermission(PDO $db, string $username, string $permKey): bool
{
    $u = strtolower(trim($username));
    if ($u === '' || $permKey === '') {
        return false;
    }

    $uStmt = $db->prepare("SELECT `id`, `role`, `active` FROM `mosaic_users` WHERE LOWER(`username`) = :u LIMIT 1");
    $uStmt->execute([':u' => $u]);
    $userRow = $uStmt->fetch();
    if (!$userRow || (int) ($userRow['active'] ?? 0) !== 1) {
        return false;
    }

    $uid = (int) $userRow['id'];
    $role = strtolower((string) ($userRow['role'] ?? ''));

    $upStmt = $db->prepare("SELECT `allowed` FROM `mosaic_user_permissions` WHERE `user_id` = :uid AND `perm_key` = :pk LIMIT 1");
    $upStmt->execute([':uid' => $uid, ':pk' => $permKey]);
    $override = $upStmt->fetchColumn();
    if ($override !== false) {
        return (int) $override === 1;
    }

    if ($role === 'admin') {
        return true;
    }

    $rpStmt = $db->prepare("SELECT 1 FROM `mosaic_role_permissions` WHERE `role` = :r AND `perm_key` = :pk LIMIT 1");
    $rpStmt->execute([':r' => $role, ':pk' => $permKey]);
    return (bool) $rpStmt->fetchColumn();
}

function mosaicWriteAuditLog(
    PDO $db,
    string $actorUser,
    string $actionKey,
    string $targetType = '',
    string $targetId = '',
    string $details = ''
): void {
    $stmt = $db->prepare(
        "INSERT INTO `mosaic_audit_logs` (`actor_user`, `action_key`, `target_type`, `target_id`, `details`)
         VALUES (:act, :key, :ttype, :tid, :det)"
    );
    $stmt->execute([
        ':act' => strtolower(trim($actorUser)),
        ':key' => $actionKey,
        ':ttype' => $targetType,
        ':tid' => $targetId,
        ':det' => mb_substr($details, 0, 250),
    ]);
}

function mosaicNormalizeToken(string $val): string
{
    $s = mb_strtolower(trim($val), 'UTF-8');
    $s = str_replace(['ä', 'ö', 'ü', 'ß'], ['ae', 'oe', 'ue', 'ss'], $s);
    $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? $s;
    return trim(preg_replace('/\s+/', ' ', $s) ?? $s);
}

function mosaicResolveStudentMentions(array $rawTokens, array $students): array
{
    $normStudents = [];
    foreach ($students as $st) {
        $id = (string) ($st['id'] ?? '');
        $fn = trim((string) ($st['first_name'] ?? ''));
        $ln = trim((string) ($st['last_name'] ?? ''));
        $dn = trim((string) ($st['display_name'] ?? ''));
        if ($fn === '' && $ln === '' && $dn !== '') {
            $parts = preg_split('/\s+/', $dn, 2) ?: [$dn];
            $fn = trim($parts[0] ?? '');
            $ln = trim($parts[1] ?? '');
        }
        $fullDisplay = trim($fn . ' ' . $ln) ?: $dn;
        $nFirst = mosaicNormalizeToken($fn);
        $nLast = mosaicNormalizeToken($ln);
        $nFull = mosaicNormalizeToken($fullDisplay);
        $firstInitial = $nFirst !== '' ? mb_substr($nFirst, 0, 1, 'UTF-8') : '';
        $lastInitial = $nLast !== '' ? mb_substr($nLast, 0, 1, 'UTF-8') : '';

        $normStudents[] = [
            'id' => $id,
            'first_name' => $fn,
            'last_name' => $ln,
            'display_name' => $fullDisplay,
            'class_label' => trim((string) ($st['class_label'] ?? '')),
            'n_first' => $nFirst,
            'n_last' => $nLast,
            'n_full' => $nFull,
            'n_first_last_init' => ($nFirst !== '' && $lastInitial !== '') ? ($nFirst . ' ' . $lastInitial) : '',
            'n_last_first_init' => ($nLast !== '' && $firstInitial !== '') ? ($nLast . ' ' . $firstInitial) : '',
            'n_first_init_last' => ($firstInitial !== '' && $nLast !== '') ? ($firstInitial . ' ' . $nLast) : '',
        ];
    }

    $resolvedIds = [];
    $matchedLabels = [];
    $ambiguousGroups = [];

    foreach ($rawTokens as $raw) {
        $qOrig = trim((string) $raw);
        if ($qOrig === '') {
            continue;
        }
        $q = mosaicNormalizeToken($qOrig);
        if ($q === '') {
            continue;
        }

        $exactFull = array_values(array_filter(
            $normStudents,
            static fn(array $s): bool => $s['n_full'] !== '' && $s['n_full'] === $q
        ));
        if (count($exactFull) === 1) {
            $sid = $exactFull[0]['id'];
            $resolvedIds[$sid] = $sid;
            $matchedLabels[$sid] = $exactFull[0]['display_name'];
            continue;
        }
        if (count($exactFull) > 1) {
            $ambiguousGroups[] = ['query' => $qOrig, 'candidates' => $exactFull];
            continue;
        }

        $parts = explode(' ', $q);
        if (count($parts) === 2) {
            [$p0, $p1] = $parts;
            $initMatches = array_values(array_filter(
                $normStudents,
                static function (array $s) use ($q, $p0, $p1): bool {
                    if ($s['n_first_last_init'] === $q || $s['n_last_first_init'] === $q || $s['n_first_init_last'] === $q) {
                        return true;
                    }
                    if ($s['n_first'] === $p0 && $s['n_last'] !== '' && str_starts_with($s['n_last'], $p1)) {
                        return true;
                    }
                    if ($s['n_last'] === $p0 && $s['n_first'] !== '' && str_starts_with($s['n_first'], $p1)) {
                        return true;
                    }
                    return false;
                }
            ));
            if (count($initMatches) === 1) {
                $sid = $initMatches[0]['id'];
                $resolvedIds[$sid] = $sid;
                $matchedLabels[$sid] = $initMatches[0]['display_name'];
                continue;
            }
            if (count($initMatches) > 1) {
                $ambiguousGroups[] = ['query' => $qOrig, 'candidates' => $initMatches];
                continue;
            }
        }

        if (count($parts) === 1) {
            $singleMatches = array_values(array_filter(
                $normStudents,
                static fn(array $s): bool => ($s['n_first'] !== '' && $s['n_first'] === $q)
                    || ($s['n_last'] !== '' && $s['n_last'] === $q)
            ));
            if (count($singleMatches) === 1) {
                $sid = $singleMatches[0]['id'];
                $resolvedIds[$sid] = $sid;
                $matchedLabels[$sid] = $singleMatches[0]['display_name'];
                continue;
            }
            if (count($singleMatches) > 1) {
                $ambiguousGroups[] = ['query' => $qOrig, 'candidates' => $singleMatches];
                continue;
            }
        }

        $matchedLabels['free_' . md5($q)] = $qOrig;
    }

    return [
        'resolved_student_ids' => array_values($resolvedIds),
        'matched_labels' => array_values($matchedLabels),
        'ambiguous_groups' => $ambiguousGroups,
    ];
}

function ensureMosaicSchema(): void
{
    static $initialized = false;
    if ($initialized) {
        return;
    }

    $db = mosaicDb();
    $initialized = true;

    runMosaicMigrations($db);

    $defaultAnnouncement = [
        'enabled' => false,
        'level' => 'info',
        'title' => '',
        'text' => '',
        'cta_label' => '',
        'cta_url' => '',
    ];
    $defaultEvents = [];

    if (is_file(MOSAIC_LEGACY_CONTENT_FILE)) {
        $rawJson = @file_get_contents(MOSAIC_LEGACY_CONTENT_FILE);
        if (is_string($rawJson) && $rawJson !== '') {
            $decoded = json_decode($rawJson, true);
            if (is_array($decoded)) {
                if (isset($decoded['announcement']) && is_array($decoded['announcement'])) {
                    $defaultAnnouncement = array_merge($defaultAnnouncement, $decoded['announcement']);
                }
                if (isset($decoded['events']) && is_array($decoded['events'])) {
                    $defaultEvents = $decoded['events'];
                }
            }
        }
    }

    $metaCount = (int) $db->query("SELECT COUNT(*) FROM `mosaic_meta` WHERE `meta_key` NOT IN ('schema_version', 'app_version')")->fetchColumn();
    if ($metaCount === 0) {
        $defaultsMeta = [
            'announcement' => json_encode($defaultAnnouncement, JSON_UNESCAPED_UNICODE),
            'display_config' => json_encode([
                'layout' => 'split',
                'audience' => 'all',
                'auto_rotate' => true,
                'ticker_enabled' => true,
                'ticker_speed' => 24,
            ], JSON_UNESCAPED_UNICODE),
            'settings' => json_encode([
                'site_title' => 'Mosaic – Safe Space',
                'school_line' => 'Carl-Krämer-Realschule Hilchenbach',
                'hero_eyebrow' => 'Safe Space · Schule · Gemeinschaft',
                'hero_title' => 'Ein geschützter Raum für dich im Schulalltag',
                'hero_lead' => 'Im Mosaic findest du Ruhe, offene Ohren, vertraulichen Austausch und gemeinsame Aktionen – respektvoll und ohne Druck.',
                'accent_primary' => '#6e1d36',
                'accent_secondary' => '#36163b',
                'app_version' => MOSAIC_APP_VERSION,
                'legal_note' => 'Impressum & Datenschutz – Schulprojekt Mosaic (Carl-Krämer-Realschule Hilchenbach).',
            ], JSON_UNESCAPED_UNICODE),
        ];
        $stmt = $db->prepare("INSERT IGNORE INTO `mosaic_meta` (`meta_key`, `meta_value`) VALUES (:k, :v)");
        foreach ($defaultsMeta as $k => $v) {
            $stmt->execute([':k' => $k, ':v' => $v]);
        }
    } else {
        $db->prepare(
            "INSERT IGNORE INTO `mosaic_meta` (`meta_key`, `meta_value`) VALUES ('display_config', :v)"
        )->execute([
            ':v' => json_encode([
                'layout' => 'split',
                'audience' => 'all',
                'auto_rotate' => true,
                'ticker_enabled' => true,
                'ticker_speed' => 24,
            ], JSON_UNESCAPED_UNICODE),
        ]);
    }

    mosaicSyncAppVersion($db, MOSAIC_APP_VERSION);

    $eventCount = (int) $db->query("SELECT COUNT(*) FROM `mosaic_events`")->fetchColumn();
    if ($eventCount === 0 && !empty($defaultEvents)) {
        $evStmt = $db->prepare(
            "INSERT IGNORE INTO `mosaic_events` (`id`, `title`, `event_date`, `start_time`, `end_time`, `location`, `category`, `description`)
             VALUES (:id, :title, :ev_date, :st, :et, :loc, :cat, :desc)"
        );
        foreach ($defaultEvents as $idx => $ev) {
            if (!is_array($ev) || empty($ev['title']) || empty($ev['event_date'])) {
                continue;
            }
            $evStmt->execute([
                ':id' => (string) ($ev['id'] ?? ('ev_mig_' . ($idx + 1))),
                ':title' => (string) $ev['title'],
                ':ev_date' => (string) $ev['event_date'],
                ':st' => (string) ($ev['start_time'] ?? ''),
                ':et' => (string) ($ev['end_time'] ?? ''),
                ':loc' => (string) ($ev['location'] ?? ''),
                ':cat' => (string) ($ev['category'] ?? 'Offener Treff'),
                ':desc' => (string) ($ev['description'] ?? ''),
            ]);
        }
    }

    $blockCount = (int) $db->query("SELECT COUNT(*) FROM `mosaic_blocks`")->fetchColumn();
    if ($blockCount === 0) {
        $stmt = $db->prepare(
            "INSERT INTO `mosaic_blocks` (`id`, `sort_order`, `block_type`, `title`, `subtitle`, `body`, `items_json`, `visible`)
             VALUES (:id, :ord, :type, :title, :sub, :body, :items, :vis)"
        );
        $stmt->execute([
            ':id' => 'blk_welcome',
            ':ord' => 1,
            ':type' => 'text',
            ':title' => 'Willkommen im Mosaic',
            ':sub' => 'Unser Safe Space an der Carl-Krämer-Realschule Hilchenbach',
            ':body' => "Ein geschützter Ort zum Durchatmen, Reden, Zuhören und Gemeinschaft erleben.\nAlle Gespräche bleiben vertraulich, respektvoll und wertschätzend.",
            ':items' => '[]',
            ':vis' => 1,
        ]);
        $stmt->execute([
            ':id' => 'blk_offers',
            ':ord' => 2,
            ':type' => 'cards',
            ':title' => 'Was dich im Mosaic erwartet',
            ':sub' => 'Angebote für Austausch, Ruhe und Miteinander',
            ':body' => '',
            ':items' => json_encode([
                ['title' => 'Offener Raum', 'meta' => 'Ruhe & Ankommen', 'text' => 'Ein sicherer Rückzugsort mit entspannter Atmosphäre im Schulalltag.'],
                ['title' => 'Gespräche & Ideen', 'meta' => 'Vertraulich & offen', 'text' => 'Raum für Fragen, Themenrunden und gemeinsame Projekte aus der Schülerschaft.'],
            ], JSON_UNESCAPED_UNICODE),
            ':vis' => 1,
        ]);
    }
}

function ensureMosaicConfiguredOrRenderSetup(): bool
{
    mosaicSendSecurityHeaders();
    $cfg = mosaicLoadConfig();

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['setup_action'] ?? '') === 'init_mosaic') {
        $host = trim((string) ($_POST['db_host'] ?? '127.0.0.1'));
        $rawName = trim((string) ($_POST['db_name'] ?? 'mosaic'));
        $name = preg_replace('/[^a-zA-Z0-9_]/', '', $rawName) ?: 'mosaic';
        $user = trim((string) ($_POST['db_user'] ?? 'mosaic'));
        $pass = (string) ($_POST['db_pass'] ?? '');
        $adminUser = strtolower(trim((string) ($_POST['admin_user'] ?? '')));
        $adminPass = (string) ($_POST['admin_pass'] ?? '');

        $setupErrors = [];
        if ($host === '' || $name === '' || $user === '') {
            $setupErrors[] = 'Bitte Host, Datenbankname und Benutzername angeben.';
        }

        if (empty($setupErrors)) {
            try {
                $candidate = [
                    'host' => $host,
                    'name' => $name,
                    'user' => $user,
                    'pass' => $pass,
                ];

                $dbConnectError = null;
                try {
                    mosaicCreatePdo($candidate, true);
                } catch (PDOException $ex) {
                    $dbConnectError = $ex->getMessage();
                    try {
                        $serverPdo = mosaicCreatePdo($candidate, false);
                        $quotedDb = '`' . str_replace('`', '``', $name) . '`';
                        $serverPdo->exec(
                            "CREATE DATABASE IF NOT EXISTS " . $quotedDb . " CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
                        );
                        mosaicCreatePdo($candidate, true);
                        $dbConnectError = null;
                    } catch (PDOException $ex2) {
                        $dbConnectError = $ex2->getMessage();
                    }
                }

                if ($dbConnectError !== null) {
                    throw new RuntimeException('Datenbankverbindung fehlgeschlagen: ' . $dbConnectError);
                }

                mosaicSaveConfig($candidate);
                ensureMosaicSchema();

                $db = mosaicDb();
                $existingUsers = (int) $db->query("SELECT COUNT(*) FROM `mosaic_users`")->fetchColumn();
                if ($existingUsers === 0) {
                    if ($adminUser === '' || strlen($adminPass) < 8) {
                        $setupErrors[] = 'Für den ersten Admin-Account bitte einen Benutzernamen und ein Passwort mit mindestens 8 Zeichen angeben.';
                    } else {
                        $ins = $db->prepare(
                            "INSERT INTO `mosaic_users` (`username`, `password_hash`, `role`, `active`)
                             VALUES (:u, :h, 'admin', 1)"
                        );
                        $ins->execute([
                            ':u' => $adminUser,
                            ':h' => password_hash($adminPass, PASSWORD_DEFAULT),
                        ]);
                        mosaicWriteAuditLog($db, $adminUser, 'setup.init_admin', 'user', $adminUser, 'Initialer Admin-Account angelegt');
                    }
                }

                if (empty($setupErrors)) {
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        session_regenerate_id(true);
                        $_SESSION['mosaic_db_user'] = $adminUser !== '' ? $adminUser : 'admin';
                    }
                    $target = (basename((string) ($_SERVER['PHP_SELF'] ?? '')) === 'admin.php') ? 'admin.php' : 'index.php';
                    header('Location: ' . $target);
                    exit;
                }
            } catch (Throwable $e) {
                $setupErrors[] = 'Einrichtung fehlgeschlagen: ' . $e->getMessage();
            }
        }

        renderMosaicSetupPage(
            $setupErrors,
            $host,
            $name,
            $user,
            $adminUser
        );
        return false;
    }

    if ($cfg === null) {
        renderMosaicSetupPage([], '127.0.0.1', 'mosaic', 'mosaic', 'admin');
        return false;
    }

    try {
        ensureMosaicSchema();
        $db = mosaicDb();
        $userCount = (int) $db->query("SELECT COUNT(*) FROM `mosaic_users`")->fetchColumn();
        if ($userCount === 0) {
            renderMosaicSetupPage(
                ['Datenbank ist bereit – bitte jetzt den ersten Team-Account anlegen.'],
                $cfg['host'],
                $cfg['name'],
                $cfg['user'],
                'admin',
                true
            );
            return false;
        }
    } catch (Throwable $e) {
        renderMosaicSetupPage(
            ['Datenbankverbindung noch nicht aktiv: ' . $e->getMessage()],
            $cfg['host'],
            $cfg['name'],
            $cfg['user'],
            'admin'
        );
        return false;
    }

    return true;
}

function renderMosaicSetupPage(
    array $errors,
    string $host,
    string $name,
    string $user,
    string $adminUser,
    bool $onlyAdminStep = false
): void {
    http_response_code(200);
    $esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    ?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Mosaic v<?= $esc(MOSAIC_APP_VERSION) ?> – Automatische Ersteinrichtung</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .setup-wrap { max-width: 560px; margin: 48px auto; }
    .setup-field { margin-bottom: 14px; }
    .setup-field label { display: block; font-weight: 600; font-size: 0.9rem; margin-bottom: 5px; }
    .setup-field input {
      width: 100%; padding: 10px 12px; border: 1px solid #d5c7d0;
      border-radius: 10px; font-size: 0.95rem; font-family: inherit; background: #fff;
    }
    .setup-err {
      background: #fdecec; color: #8c1c23; border: 1px solid #f5c2c7;
      padding: 12px 14px; border-radius: 12px; margin-bottom: 16px; font-weight: 600;
    }
  </style>
</head>
<body>
<main class="container setup-wrap">
  <div class="surface">
    <span class="tag">Erststart · v<?= $esc(MOSAIC_APP_VERSION) ?></span>
    <h1 style="margin:10px 0 6px; color:var(--mosaic-plum); font-size:1.5rem;">Mosaic automatisch einrichten</h1>
    <p style="margin:0 0 18px; color:var(--mosaic-muted); font-size:0.94rem;">
      Beim ersten Start legt PHP die Konfiguration, Tabellen und Standardinhalte automatisch an.
    </p>

    <?php foreach ($errors as $err): ?>
      <div class="setup-err"><?= $esc($err) ?></div>
    <?php endforeach; ?>

    <form method="post">
      <input type="hidden" name="setup_action" value="init_mosaic">

      <?php if (!$onlyAdminStep): ?>
        <div class="setup-field">
          <label for="db_host">Datenbank-Host</label>
          <input id="db_host" name="db_host" type="text" required value="<?= $esc($host) ?>">
        </div>
        <div class="setup-field">
          <label for="db_name">Datenbankname</label>
          <input id="db_name" name="db_name" type="text" required value="<?= $esc($name) ?>">
        </div>
        <div class="setup-field">
          <label for="db_user">Datenbank-Benutzer</label>
          <input id="db_user" name="db_user" type="text" required value="<?= $esc($user) ?>">
        </div>
        <div class="setup-field">
          <label for="db_pass">Datenbank-Passwort</label>
          <input id="db_pass" name="db_pass" type="password" autocomplete="new-password">
        </div>
      <?php else: ?>
        <input type="hidden" name="db_host" value="<?= $esc($host) ?>">
        <input type="hidden" name="db_name" value="<?= $esc($name) ?>">
        <input type="hidden" name="db_user" value="<?= $esc($user) ?>">
        <input type="hidden" name="db_pass" value="<?= $esc((string) (mosaicLoadConfig()['pass'] ?? '')) ?>">
      <?php endif; ?>

      <hr style="border:none; border-top:1px solid var(--mosaic-line); margin:18px 0;">
      <div class="setup-field">
        <label for="admin_user">Erster Team-Benutzername</label>
        <input id="admin_user" name="admin_user" type="text" required value="<?= $esc($adminUser) ?>">
      </div>
      <div class="setup-field">
        <label for="admin_pass">Erstes Team-Passwort (mind. 8 Zeichen)</label>
        <input id="admin_pass" name="admin_pass" type="password" required minlength="8" autocomplete="new-password">
      </div>

      <button class="btn" style="width:100%; justify-content:center; background:var(--mosaic-wine); color:#fff;" type="submit">
        Jetzt automatisch einrichten
      </button>
    </form>
  </div>
</main>
</body>
</html>
    <?php
}

function verifyDbCredentials(string $username, string $password): bool
{
    ensureMosaicSchema();
    $user = strtolower(trim($username));
    if ($user === '' || $password === '') {
        return false;
    }

    $stmt = mosaicDb()->prepare(
        "SELECT `password_hash`, `active` FROM `mosaic_users` WHERE LOWER(`username`) = :u LIMIT 1"
    );
    $stmt->execute([':u' => $user]);
    $row = $stmt->fetch();
    if (!$row || (int) ($row['active'] ?? 0) !== 1) {
        return false;
    }
    return password_verify($password, (string) $row['password_hash']);
}