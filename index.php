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

function safeUrl(string $url): ?string
{
    $u = trim($url);
    if ($u === '') {
        return null;
    }
    if (preg_match('/[\x00-\x1F\x7F]/', $u)) {
        return null;
    }
    if (str_starts_with($u, '#')) {
        return $u;
    }
    if (str_starts_with($u, '/') && !str_starts_with($u, '//')) {
        return $u;
    }
    if (str_starts_with($u, './')) {
        return $u;
    }
    $parts = parse_url($u);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    return in_array($scheme, ['http', 'https'], true) ? $u : null;
}

function resolveSafeAssetPath(string $rawPath): ?string
{
    $p = trim($rawPath);
    if ($p === '') {
        return null;
    }
    if (preg_match('/[\x00-\x1F\x7F]/', $p) || preg_match('#^(https?:)?//#i', $p) || str_contains($p, '..') || str_contains($p, '\\')) {
        return null;
    }
    $clean = ltrim($p, '/');
    if ($clean === '') {
        return null;
    }
    $baseReal = realpath(__DIR__);
    $fullReal = realpath(__DIR__ . '/' . $clean);
    if ($baseReal === false || $fullReal === false || !str_starts_with($fullReal, $baseReal . DIRECTORY_SEPARATOR) || !is_file($fullReal)) {
        return null;
    }
    return $clean;
}

function resolveBrandIcon(): ?string
{
    $candidates = [
        'assets/mosaic-icon.png',
        'assets/mosaic-badge.png',
        'assets/mosaic-banner.png',
        'assets/mosaic-og.png',
    ];
    foreach ($candidates as $rel) {
        if (is_file(__DIR__ . '/' . $rel)) {
            return $rel;
        }
    }
    return null;
}

function resolveSchoolLogo(): ?string
{
    return is_file(__DIR__ . '/assets/ckr-logo.jpg') ? 'assets/ckr-logo.jpg' : null;
}

function resolveSocialImage(): ?string
{
    $candidates = [
        'assets/mosaic-og.png',
        'assets/mosaic-banner.png',
        'assets/mosaic-badge.png',
        'assets/mosaic-icon.png',
    ];
    foreach ($candidates as $rel) {
        if (is_file(__DIR__ . '/' . $rel)) {
            return $rel;
        }
    }
    return null;
}

$db = mosaicDb();
$savedAppVersion = mosaicSyncAppVersion($db, MOSAIC_APP_VERSION);

$metaRows = $db->query("SELECT `meta_key`, `meta_value` FROM `mosaic_meta`")->fetchAll();
$metaMap = [];
foreach ($metaRows as $r) {
    $decoded = json_decode((string) $r['meta_value'], true);
    $metaMap[(string) $r['meta_key']] = is_array($decoded) ? $decoded : [];
}

$settings = array_merge([
    'site_title' => 'Mosaic – Safe Space',
    'school_line' => 'Carl-Krämer-Realschule Hilchenbach',
    'hero_eyebrow' => 'Safe Space · Schule · Gemeinschaft',
    'hero_title' => 'Ein geschützter Raum für dich im Schulalltag',
    'hero_lead' => 'Im Mosaic findest du Ruhe, offene Ohren und gemeinsame Aktionen.',
    'accent_primary' => '#6e1d36',
    'accent_secondary' => '#36163b',
    'legal_note' => 'Impressum & Datenschutz – Schulprojekt Mosaic (Carl-Krämer-Realschule Hilchenbach).',
    'logo_mode' => 'both',
    'own_logo_path' => resolveBrandIcon() ?? '',
    'own_logo_label' => 'Mosaic',
    'school_logo_path' => resolveSchoolLogo() ?? '',
    'school_logo_label' => 'Schule',
], $metaMap['settings'] ?? []);

$logoMode = in_array((string) ($settings['logo_mode'] ?? 'both'), ['both', 'own', 'school', 'none'], true)
    ? (string) $settings['logo_mode']
    : 'both';
$ownLogoFile = resolveSafeAssetPath((string) ($settings['own_logo_path'] ?? '')) ?? resolveBrandIcon();
$schoolLogoFile = resolveSafeAssetPath((string) ($settings['school_logo_path'] ?? '')) ?? resolveSchoolLogo();
$showOwnLogo = ($logoMode === 'both' || $logoMode === 'own') && $ownLogoFile !== null;
$showSchoolLogo = ($logoMode === 'both' || $logoMode === 'school') && $schoolLogoFile !== null;

$announcement = array_merge([
    'enabled' => false,
    'level' => 'info',
    'title' => '',
    'text' => '',
    'cta_label' => '',
    'cta_url' => '',
], $metaMap['announcement'] ?? []);

$blocks = $db->query(
    "SELECT `id`, `block_type`, `title`, `subtitle`, `body`, `items_json`
     FROM `mosaic_blocks`
     WHERE `visible` = 1
     ORDER BY `sort_order` ASC, `id` ASC"
)->fetchAll();

$events = $db->query(
    "SELECT `id`, `title`, `event_date`, `start_time`, `end_time`, `location`, `category`, `description`
     FROM `mosaic_events`
     ORDER BY `event_date` ASC, `start_time` ASC"
)->fetchAll();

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

$eventDatesSet = [];
foreach ($events as $ev) {
    $eventDatesSet[(string) $ev['event_date']] = true;
}

$p1 = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $settings['accent_primary']) ? (string) $settings['accent_primary'] : '#6e1d36';
$p2 = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $settings['accent_secondary']) ? (string) $settings['accent_secondary'] : '#36163b';
$ctaHref = safeUrl((string) ($announcement['cta_url'] ?? ''));
$faviconPath = $ownLogoFile ?? $schoolLogoFile;
$socialImage = resolveSocialImage();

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
  <title><?= h((string) $settings['site_title']) ?> (v<?= h($savedAppVersion) ?>)</title>
  <meta name="description" content="<?= h((string) $settings['hero_lead']) ?>">
  <meta property="og:title" content="<?= h((string) $settings['site_title']) ?>">
  <meta property="og:description" content="<?= h((string) $settings['hero_lead']) ?>">
  <?php if ($socialImage !== null): ?>
    <meta property="og:image" content="<?= h($socialImage) ?>">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:image" content="<?= h($socialImage) ?>">
  <?php endif; ?>
  <link rel="stylesheet" href="assets/style.css">
  <?php if ($faviconPath !== null): ?>
    <link rel="icon" href="<?= h($faviconPath) ?>">
    <link rel="apple-touch-icon" href="<?= h($faviconPath) ?>">
  <?php endif; ?>
  <style>
    :root {
      --mosaic-wine: <?= h($p1) ?>;
      --mosaic-plum: <?= h($p2) ?>;
    }
    body.a11y-large-text { font-size: 1.12rem; }
    body.a11y-high-contrast .surface,
    body.a11y-high-contrast .event-card,
    body.a11y-high-contrast .info-card,
    body.a11y-high-contrast .faq-item {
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
<body class="<?= h(implode(' ', $bodyClasses)) ?>">
<header class="site-header">
  <div class="container header-inner">
    <div class="brand-cluster">
      <a class="brand-link" href="index.php">
        <?php if ($showOwnLogo): ?>
          <img class="brand-img" src="<?= h($ownLogoFile) ?>" alt="<?= h((string) $settings['own_logo_label']) ?>" width="42" height="42">
        <?php elseif ($logoMode === 'none' || (!$showOwnLogo && !$showSchoolLogo)): ?>
          <span class="brand-mark" aria-hidden="true">M</span>
        <?php endif; ?>
        <span>
          <?= h((string) $settings['site_title']) ?> <span class="version-pill">v<?= h($savedAppVersion) ?></span>
          <span class="brand-sub"><?= h((string) $settings['school_line']) ?></span>
        </span>
      </a>
      <?php if ($showSchoolLogo): ?>
        <span class="brand-logo-badge">
          <img src="<?= h($schoolLogoFile) ?>" alt="<?= h((string) $settings['school_logo_label']) ?>" width="30" height="30">
          <span><?= h((string) $settings['school_logo_label']) ?></span>
        </span>
      <?php endif; ?>
    </div>
    <nav aria-label="Hauptnavigation">
      <ul class="nav-list">
        <li><a href="#kalender">Kalender &amp; Termine</a></li>
        <?php foreach ($blocks as $b): ?>
          <li><a href="#block-<?= h((string) $b['id']) ?>"><?= h((string) $b['title']) ?></a></li>
        <?php endforeach; ?>
        <li><a href="mosaic_hub.php">Hilfe &amp; Hub</a></li>
        <li><a href="student_parent.php">Schüler &amp; Eltern</a></li>
        <li><a href="teachers.php">Lehrer-Portal</a></li>
        <li><a href="display.php">Monitor-Board</a></li>
        <li><a class="nav-pill" href="admin.php">Team-Studio</a></li>
      </ul>
    </nav>
  </div>
</header>

<main class="container">
  <?php if (!empty($announcement['enabled']) && ((string) $announcement['title'] !== '' || (string) $announcement['text'] !== '')):
      $lvl = in_array($announcement['level'] ?? '', ['info', 'warning', 'urgent'], true) ? (string) $announcement['level'] : 'info';
  ?>
    <aside class="announcement announcement--<?= h($lvl) ?>" aria-label="Sonderankündigung">
      <div style="min-width:0;">
        <?php if ((string) $announcement['title'] !== ''): ?>
          <strong><?= h((string) $announcement['title']) ?></strong>
        <?php endif; ?>
        <?php if ((string) $announcement['text'] !== ''): ?>
          <div><?= nl2br(h((string) $announcement['text'])) ?></div>
        <?php endif; ?>
      </div>
      <?php if ($ctaHref !== null && (string) ($announcement['cta_label'] ?? '') !== ''): ?>
        <a class="btn btn-light" href="<?= h($ctaHref) ?>"><?= h((string) $announcement['cta_label']) ?></a>
      <?php endif; ?>
    </aside>
  <?php endif; ?>

  <section class="hero">
    <div class="hero-card">
      <span class="hero-eyebrow"><?= h((string) $settings['hero_eyebrow']) ?> · v<?= h($savedAppVersion) ?></span>
      <h1><?= h((string) $settings['hero_title']) ?></h1>
      <p><?= h((string) $settings['hero_lead']) ?></p>
      <div style="display:flex; gap:10px; flex-wrap:wrap;">
        <a class="btn btn-light" href="#kalender">Termine ansehen</a>
        <a class="btn btn-outline-light" href="mosaic_hub.php">Hilfe &amp; Gesprächsanfrage</a>
        <a class="btn btn-outline-light" href="student_parent.php">Schüler- &amp; Elternbereich</a>
      </div>
    </div>
  </section>

  <section id="kalender" class="section">
    <div class="section-head">
      <h2>Kalender &amp; Termine</h2>
      <p>Kommende Treffen und Aktionen im Safe Space (automatisch aktuell).</p>
    </div>

    <div class="calendar-layout">
      <div class="surface">
        <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap;">
          <strong><?= h(mosaicFormatMonthYear($firstTs)) ?></strong>
          <div style="display:flex; gap:6px;">
            <a class="btn btn-outline-light" style="color:var(--mosaic-ink); border-color:var(--mosaic-line); padding:5px 10px;" href="?ym=<?= h($prevYm) ?>#kalender">←</a>
            <a class="btn btn-outline-light" style="color:var(--mosaic-ink); border-color:var(--mosaic-line); padding:5px 10px;" href="?ym=<?= h(date('Y-m')) ?>#kalender">Heute</a>
            <a class="btn btn-outline-light" style="color:var(--mosaic-ink); border-color:var(--mosaic-line); padding:5px 10px;" href="?ym=<?= h($nextYm) ?>#kalender">→</a>
          </div>
        </div>

        <div class="mini-cal-grid">
          <?php foreach (['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'] as $dow): ?>
            <div class="mini-cal-dow"><?= h($dow) ?></div>
          <?php endforeach; ?>
          <?php for ($i = 1; $i < $startWeekday; $i++): ?>
            <div class="mini-cal-day mini-cal-day--muted"></div>
          <?php endfor; ?>
          <?php for ($day = 1; $day <= $daysInMonth; $day++):
              $dStr = sprintf('%04d-%02d-%02d', $year, $month, $day);
              $hasEv = isset($eventDatesSet[$dStr]);
          ?>
            <div class="mini-cal-day <?= $hasEv ? 'mini-cal-day--event' : '' ?>" title="<?= $hasEv ? 'Termin am ' . h($dStr) : h($dStr) ?>">
              <?= $day ?>
            </div>
          <?php endfor; ?>
        </div>
      </div>

      <div style="min-width:0;">
        <?php if (empty($events)): ?>
          <div class="surface">
            <p style="margin:0; color:var(--mosaic-muted);">Aktuell sind keine Termine eingetragen.</p>
          </div>
        <?php else: ?>
          <?php foreach ($events as $ev): ?>
            <article class="event-card">
              <div class="event-top">
                <span class="tag"><?= h((string) $ev['category']) ?></span>
                <small style="color:var(--mosaic-muted); font-weight:600;">
                  <?= h((string) $ev['event_date']) ?>
                  <?php if ((string) $ev['start_time'] !== ''): ?>
                    · <?= h((string) $ev['start_time']) ?><?= (string) $ev['end_time'] !== '' ? '–' . h((string) $ev['end_time']) : '' ?>
                  <?php endif; ?>
                </small>
              </div>
              <h3 style="margin:0 0 4px; font-size:1.1rem;"><?= h((string) $ev['title']) ?></h3>
              <?php if ((string) $ev['location'] !== ''): ?>
                <div style="font-size:0.88rem; color:var(--mosaic-muted); margin-bottom:6px;">Ort: <?= h((string) $ev['location']) ?></div>
              <?php endif; ?>
              <?php if ((string) $ev['description'] !== ''): ?>
                <p style="margin:0; font-size:0.95rem;"><?= nl2br(h((string) $ev['description'])) ?></p>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <?php foreach ($blocks as $blk):
      $items = json_decode((string) ($blk['items_json'] ?? '[]'), true);
      if (!is_array($items)) {
          $items = [];
      }
      $bType = (string) ($blk['block_type'] ?? 'text');
  ?>
    <section id="block-<?= h((string) $blk['id']) ?>" class="section">
      <div class="section-head">
        <h2><?= h((string) $blk['title']) ?></h2>
        <?php if ((string) $blk['subtitle'] !== ''): ?>
          <p><?= h((string) $blk['subtitle']) ?></p>
        <?php endif; ?>
      </div>

      <?php if ((string) $blk['body'] !== ''): ?>
        <div class="surface" style="margin-bottom:16px;">
          <p style="margin:0;"><?= nl2br(h((string) $blk['body'])) ?></p>
        </div>
      <?php endif; ?>

      <?php if ($bType === 'cards' && !empty($items)): ?>
        <div class="cards-grid">
          <?php foreach ($items as $it): ?>
            <div class="info-card">
              <h3><?= h((string) ($it['title'] ?? '')) ?></h3>
              <?php if ((string) ($it['meta'] ?? '') !== ''): ?>
                <div class="card-meta"><?= h((string) ($it['meta'] ?? '')) ?></div>
              <?php endif; ?>
              <?php if ((string) ($it['text'] ?? '') !== ''): ?>
                <p style="margin:0; font-size:0.95rem;"><?= nl2br(h((string) ($it['text'] ?? ''))) ?></p>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      <?php elseif ($bType === 'faq' && !empty($items)): ?>
        <div class="faq-list">
          <?php foreach ($items as $it): ?>
            <details class="faq-item">
              <summary><?= h((string) ($it['title'] ?? '')) ?></summary>
              <div style="margin-top:8px; color:var(--mosaic-muted);">
                <?= nl2br(h((string) ($it['text'] ?? $it['meta'] ?? ''))) ?>
              </div>
            </details>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
  <?php endforeach; ?>
</main>

<footer class="site-footer">
  <div class="container footer-inner">
    <span><?= h((string) $settings['legal_note']) ?> · Version <?= h($savedAppVersion) ?></span>
    <div style="display:flex; gap:14px; flex-wrap:wrap;">
      <a href="mosaic_hub.php">Hilfe &amp; Hub</a>
      <a href="portal_insights.php">Barrierefreiheit &amp; Kennzahlen</a>
      <a href="student_parent.php">Schüler &amp; Eltern</a>
      <a href="teachers.php">Lehrer-Portal</a>
      <a href="display.php">Monitor-Board</a>
      <a href="admin.php">Team-Login</a>
    </div>
  </div>
</footer>
<?= mosaicRenderAutoSyncScript('api_sync.php', 15000, true) ?>
</body>
</html>