cat <<'EOF' > /var/www/my_webapp__3/db_config.php
<?php
declare(strict_types=1);

const DB_HOST = '127.0.0.1';
const DB_NAME = 'mosaic';
const DB_USER = 'mosaic';
const DB_PASS = 'Fesaja21';

function mosaicDb(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function ensureMosaicSchema(): void
{
    static $initialized = false;
    if ($initialized) {
        return;
    }
    $initialized = true;

    $db = mosaicDb();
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

    // Standard-Meta nur anlegen, wenn noch nicht vorhanden
    $metaCount = (int) $db->query("SELECT COUNT(*) FROM `mosaic_meta`")->fetchColumn();
    if ($metaCount === 0) {
        $defaultsMeta = [
            'announcement' => json_encode([
                'enabled' => false,
                'level' => 'info',
                'title' => '',
                'text' => '',
                'cta_label' => '',
                'cta_url' => '',
            ], JSON_UNESCAPED_UNICODE),
            'settings' => json_encode([
                'site_title' => 'Mosaic – Safe Space',
                'school_line' => 'Carl-Krämer-Realschule Hilchenbach',
                'hero_eyebrow' => 'Safe Space · Schule · Gemeinschaft',
                'hero_title' => 'Ein geschützter Raum für dich im Schulalltag',
                'hero_lead' => 'Im Mosaic findest du Ruhe, offene Ohren, vertraulichen Austausch und gemeinsame Aktionen – respektvoll und ohne Druck.',
                'accent_primary' => '#6e1d36',
                'accent_secondary' => '#36163b',
                'legal_note' => 'Impressum & Datenschutz – Schulprojekt Mosaic (Carl-Krämer-Realschule Hilchenbach).',
            ], JSON_UNESCAPED_UNICODE),
        ];
        $stmt = $db->prepare("INSERT IGNORE INTO `mosaic_meta` (`meta_key`, `meta_value`) VALUES (:k, :v)");
        foreach ($defaultsMeta as $k => $v) {
            $stmt->execute([':k' => $k, ':v' => $v]);
        }
    }

    // Standard-Blöcke nur anlegen, wenn Tabelle komplett leer ist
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
EOF
chown my_webapp__3:my_webapp__3 /var/www/my_webapp__3/db_config.php && chmod 640 /var/www/my_webapp__3/db_config.php && systemctl reload php8.6-fpm