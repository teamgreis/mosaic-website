<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicSendSecurityHeaders();

if (!ensureMosaicConfiguredOrRenderSetup()) {
    exit;
}

function dh(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function resolveSafeDisplayImage(string $rawPath): ?string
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

function resolveDefaultOwnLogo(): ?string
{
    foreach (['assets/mosaic-icon.png', 'assets/mosaic-badge.png', 'assets/mosaic-banner.png'] as $cand) {
        $safe = resolveSafeDisplayImage($cand);
        if ($safe !== null) {
            return $safe;
        }
    }
    return null;
}

function resolveDefaultSchoolLogo(): ?string
{
    foreach (['assets/ckr-logo.jpg'] as $cand) {
        $safe = resolveSafeDisplayImage($cand);
        if ($safe !== null) {
            return $safe;
        }
    }
    return null;
}

$db = mosaicDb();

$metaRows = $db->query("SELECT `meta_key`, `meta_value` FROM `mosaic_meta`")->fetchAll();
$metaMap = [];
foreach ($metaRows as $r) {
    $decoded = json_decode((string) $r['meta_value'], true);
    $metaMap[(string) $r['meta_key']] = is_array($decoded) ? $decoded : [];
}

$settings = array_merge([
    'site_title' => 'Mosaic – Safe Space',
    'school_line' => 'Carl-Krämer-Realschule Hilchenbach',
    'accent_primary' => '#6e1d36',
    'accent_secondary' => '#36163b',
    'logo_mode' => 'both',
    'own_logo_path' => resolveDefaultOwnLogo() ?? '',
    'own_logo_label' => 'Mosaic',
    'school_logo_path' => resolveDefaultSchoolLogo() ?? '',
    'school_logo_label' => 'Schule',
], $metaMap['settings'] ?? []);

$logoMode = in_array((string) ($settings['logo_mode'] ?? 'both'), ['both', 'own', 'school', 'none'], true)
    ? (string) $settings['logo_mode']
    : 'both';
$ownLogoImg = resolveSafeDisplayImage((string) ($settings['own_logo_path'] ?? '')) ?? resolveDefaultOwnLogo();
$schoolLogoImg = resolveSafeDisplayImage((string) ($settings['school_logo_path'] ?? '')) ?? resolveDefaultSchoolLogo();
$showOwnLogo = ($logoMode === 'both' || $logoMode === 'own') && $ownLogoImg !== null;
$showSchoolLogo = ($logoMode === 'both' || $logoMode === 'school') && $schoolLogoImg !== null;

$announcement = array_merge([
    'enabled' => false,
    'show_on_index' => null,
    'show_on_display' => null,
    'level' => 'info',
    'title' => '',
    'text' => '',
], $metaMap['announcement'] ?? []);

$showDisplayBanner = array_key_exists('show_on_display', $announcement) && $announcement['show_on_display'] !== null
    ? !empty($announcement['show_on_display'])
    : !empty($announcement['enabled']);

$hasAnnouncement = $showDisplayBanner && (trim((string) $announcement['title']) !== '' || trim((string) $announcement['text']) !== '');
$tickerText = '';
if ($hasAnnouncement) {
    $tTitle = trim((string) $announcement['title']);
    $tBody = preg_replace('/\s+/', ' ', trim((string) $announcement['text'])) ?? '';
    $tickerText = ($tTitle !== '' ? $tTitle . ': ' : '') . $tBody;
}

$tickerParam = $_GET['ticker'] ?? null;
$initialTickerEnabled = $tickerParam === null ? null : ($tickerParam !== '0' && strtolower((string) $tickerParam) !== 'false');

$tickerSpeedParam = isset($_GET['ticker_speed']) && is_numeric($_GET['ticker_speed'])
    ? max(6, min(120, (int) $_GET['ticker_speed']))
    : null;

$audience = strtolower((string) ($_GET['audience'] ?? 'all'));
if (!in_array($audience, ['all', 'public', 'teachers'], true)) {
    $audience = 'all';
}

$layout = strtolower((string) ($_GET['layout'] ?? 'split'));
if (!in_array($layout, ['split', 'grid'], true)) {
    $layout = 'split';
}

$autoRotateParam = $_GET['autorotate'] ?? null;
$initialAutoRotate = $autoRotateParam === null ? null : ($autoRotateParam !== '0' && strtolower((string) $autoRotateParam) !== 'false');

$sql = "SELECT * FROM `mosaic_slides` WHERE `visible` = 1";
$params = [];
if ($audience === 'public') {
    $sql .= " AND `audience` IN ('both', 'public')";
} elseif ($audience === 'teachers') {
    $sql .= " AND `audience` IN ('both', 'teachers')";
}
$sql .= " ORDER BY `sort_order` ASC, `id` ASC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$slides = $stmt->fetchAll();

$evStmt = $db->prepare(
    "SELECT `id`, `title`, `event_date`, `start_time`, `end_time`, `location`, `category`
     FROM `mosaic_events`
     WHERE `event_date` >= :today
     ORDER BY `event_date` ASC, `start_time` ASC
     LIMIT 6"
);
$evStmt->execute([':today' => date('Y-m-d')]);
$upcomingEvents = $evStmt->fetchAll();

$p1 = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $settings['accent_primary']) ? (string) $settings['accent_primary'] : '#6e1d36';
$p2 = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $settings['accent_secondary']) ? (string) $settings['accent_secondary'] : '#36163b';

$weekdaysDe = [
    1 => 'Montag',
    2 => 'Dienstag',
    3 => 'Mittwoch',
    4 => 'Donnerstag',
    5 => 'Freitag',
    6 => 'Samstag',
    7 => 'Sonntag',
];
$monthsDe = [
    1 => 'Januar',
    2 => 'Februar',
    3 => 'März',
    4 => 'April',
    5 => 'Mai',
    6 => 'Juni',
    7 => 'Juli',
    8 => 'August',
    9 => 'September',
    10 => 'Oktober',
    11 => 'November',
    12 => 'Dezember',
];
$nowTs = time();
$initialWeekday = $weekdaysDe[(int) date('N', $nowTs)] ?? '';
$initialDay = (int) date('j', $nowTs);
$initialMonth = $monthsDe[(int) date('n', $nowTs)] ?? '';
$initialYear = date('Y', $nowTs);
$initialFullDate = sprintf('%s, %d. %s %s', $initialWeekday, $initialDay, $initialMonth, $initialYear);
$initialClockSec = date('H:i:s', $nowTs);

$slidesPayload = [];
foreach ($slides as $sl) {
    $slidesPayload[] = [
        'id' => (string) $sl['id'],
        'title' => (string) $sl['title'],
        'badge' => (string) $sl['badge'],
        'body' => (string) $sl['body'],
        'image' => resolveSafeDisplayImage((string) ($sl['image_url'] ?? '')),
        'duration' => max(4, min(120, (int) ($sl['duration_sec'] ?? 12))),
        'audience' => (string) $sl['audience'],
    ];
}
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Monitor-Board – <?= dh((string) $settings['site_title']) ?></title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    :root {
      --mosaic-wine: <?= dh($p1) ?>;
      --mosaic-plum: <?= dh($p2) ?>;
      --ticker-duration: 24s;
    }
    body.kiosk-body {
      position: relative;
      background: radial-gradient(circle at 15% 15%, rgba(110, 29, 54, 0.28), transparent 45%),
                  radial-gradient(circle at 85% 80%, rgba(184, 59, 101, 0.2), transparent 48%),
                  #120916;
      color: #fff;
      min-height: 100vh;
      display: flex;
      flex-direction: column;
      overflow-x: hidden;
    }
    .kiosk-ambient {
      position: fixed;
      inset: 0;
      z-index: 0;
      pointer-events: none;
      overflow: hidden;
    }
    .kiosk-orb {
      position: absolute;
      border-radius: 999px;
      filter: blur(70px);
      opacity: 0.36;
      animation: kioskFloat 16s ease-in-out infinite alternate;
    }
    .kiosk-orb--1 {
      width: 380px;
      height: 380px;
      top: -90px;
      left: -60px;
      background: radial-gradient(circle, var(--mosaic-wine), transparent 72%);
    }
    .kiosk-orb--2 {
      width: 420px;
      height: 420px;
      bottom: -110px;
      right: -70px;
      background: radial-gradient(circle, #9d2b58, transparent 72%);
      animation-delay: -6s;
      animation-duration: 21s;
    }
    @keyframes kioskFloat {
      0% { transform: translate3d(0, 0, 0) scale(1); }
      50% { transform: translate3d(32px, -24px, 0) scale(1.08); }
      100% { transform: translate3d(-24px, 28px, 0) scale(0.96); }
    }
    .kiosk-top,
    .kiosk-main,
    .kiosk-footer {
      position: relative;
      z-index: 1;
    }
    .kiosk-top {
      background: linear-gradient(135deg, var(--mosaic-wine), var(--mosaic-plum));
      padding: 14px 0;
      border-bottom: 1px solid rgba(255,255,255,0.16);
      box-shadow: 0 10px 30px rgba(0, 0, 0, 0.28);
    }
    .kiosk-logos {
      display: inline-flex;
      align-items: center;
      gap: 10px;
      flex-wrap: wrap;
    }
    .kiosk-logo-chip {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      padding: 4px 10px 4px 5px;
      border-radius: 12px;
      background: rgba(255, 255, 255, 0.14);
      border: 1px solid rgba(255, 255, 255, 0.25);
      font-size: 0.8rem;
      font-weight: 700;
    }
    .kiosk-logo-chip img {
      width: 30px;
      height: 30px;
      border-radius: 8px;
      object-fit: contain;
      background: #fff;
      padding: 2px;
    }
    .kiosk-datetime {
      display: flex;
      flex-direction: column;
      align-items: flex-end;
      line-height: 1.2;
      margin-left: 4px;
      text-align: right;
    }
    .kiosk-clock-sec {
      font-size: 1.05rem;
      font-weight: 800;
      font-variant-numeric: tabular-nums;
      letter-spacing: 0.02em;
    }
    .kiosk-full-date {
      font-size: 0.78rem;
      opacity: 0.9;
      white-space: nowrap;
    }
    .kiosk-main {
      flex: 1;
      display: grid;
      grid-template-columns: minmax(0, 1fr);
      gap: 20px;
      padding-top: 22px;
      padding-bottom: 24px;
    }
    @media (min-width: 960px) {
      .kiosk-main--split {
        grid-template-columns: minmax(0, 1.55fr) minmax(280px, 1fr);
      }
    }
    .slide-stage {
      position: relative;
      overflow: hidden;
      background: linear-gradient(155deg, rgba(40, 21, 51, 0.92), rgba(24, 12, 33, 0.94));
      backdrop-filter: blur(12px);
      border: 1px solid rgba(255,255,255,0.18);
      border-radius: 22px;
      padding: 26px;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      min-height: 320px;
      min-width: 0;
      overflow-wrap: anywhere;
      box-shadow: 0 20px 48px rgba(0, 0, 0, 0.35);
    }
    .slide-stage.is-animating {
      animation: slideFadeIn 0.55s cubic-bezier(0.22, 1, 0.36, 1);
    }
    @keyframes slideFadeIn {
      from { opacity: 0; transform: translateY(14px) scale(0.99); }
      to { opacity: 1; transform: translateY(0) scale(1); }
    }
    .slide-img {
      width: 100%;
      max-height: 250px;
      object-fit: contain;
      border-radius: 14px;
      margin: 14px 0;
      background: rgba(255,255,255,0.06);
      padding: 6px;
    }
    .kiosk-progress {
      position: relative;
      height: 4px;
      width: 100%;
      background: rgba(255, 255, 255, 0.14);
      border-radius: 999px;
      overflow: hidden;
      margin-top: 14px;
    }
    .kiosk-progress-bar {
      height: 100%;
      width: 0%;
      background: linear-gradient(90deg, #ff8fb1, #ffffff);
      transition: width linear;
    }
    .side-panel {
      background: linear-gradient(155deg, rgba(40, 21, 51, 0.9), rgba(24, 12, 33, 0.92));
      backdrop-filter: blur(12px);
      border: 1px solid rgba(255,255,255,0.16);
      border-radius: 22px;
      padding: 22px;
      min-width: 0;
      overflow-wrap: anywhere;
      box-shadow: 0 20px 48px rgba(0, 0, 0, 0.3);
    }
    .kiosk-ev {
      border-bottom: 1px solid rgba(255,255,255,0.12);
      padding: 10px 0;
      transition: transform 0.2s ease;
    }
    .kiosk-ev:hover {
      transform: translateX(3px);
    }
    .kiosk-ev:last-child { border-bottom: none; }
    .kiosk-grid {
      display: grid;
      grid-template-columns: minmax(0, 1fr);
      gap: 16px;
    }
    @media (min-width: 768px) {
      .kiosk-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
      }
    }
    .kiosk-footer {
      background: #0c0610;
      border-top: 2px solid rgba(255,255,255,0.16);
      padding: 0;
      font-size: 0.95rem;
    }
    .kiosk-ticker-bar {
      display: flex;
      align-items: stretch;
      min-height: 48px;
      overflow: hidden;
      background: #142240;
      border-top: 1px solid rgba(255,255,255,0.18);
    }
    .kiosk-ticker-bar--warning { background: #3b2a00; }
    .kiosk-ticker-bar--urgent { background: #5a0e1d; }
    .kiosk-ticker-label {
      flex-shrink: 0;
      display: inline-flex;
      align-items: center;
      padding: 0 16px;
      font-weight: 800;
      font-size: 0.82rem;
      letter-spacing: 0.08em;
      text-transform: uppercase;
      background: rgba(0, 0, 0, 0.35);
      color: #ffde59;
      border-right: 1px solid rgba(255,255,255,0.2);
      z-index: 2;
    }
    .kiosk-ticker-viewport {
      flex: 1;
      overflow: hidden;
      display: flex;
      align-items: center;
      white-space: nowrap;
    }
    .kiosk-ticker-track {
      display: inline-flex;
      align-items: center;
      gap: 48px;
      padding-left: 100%;
      font-size: 1.08rem;
      font-weight: 600;
      color: #ffffff;
      animation: dbTickerScroll var(--ticker-duration, 24s) linear infinite;
    }
    .kiosk-ticker-bar:hover .kiosk-ticker-track {
      animation-play-state: paused;
    }
    @keyframes dbTickerScroll {
      0% { transform: translateX(0); }
      100% { transform: translateX(-100%); }
    }
    .kiosk-footer-meta {
      padding: 10px 0;
    }
    .chip-link,
    .chip-select {
      color: #fff;
      text-decoration: none;
      font-size: 0.82rem;
      padding: 5px 10px;
      border-radius: 999px;
      border: 1px solid rgba(255,255,255,0.28);
      white-space: nowrap;
      background: rgba(0, 0, 0, 0.18);
      transition: background-color 0.16s ease, color 0.16s ease;
    }
    .chip-select {
      cursor: pointer;
      font-family: inherit;
    }
    .chip-select option {
      background: #1d1026;
      color: #fff;
    }
    .chip-link.is-active {
      background: #fff;
      color: var(--mosaic-plum);
      font-weight: 700;
    }
    .slide-nav-btn {
      background: rgba(255,255,255,0.1);
      color: #fff;
      border: 1px solid rgba(255,255,255,0.26);
      border-radius: 8px;
      padding: 4px 10px;
      font-size: 0.84rem;
      cursor: pointer;
    }
    .slide-nav-btn:hover {
      background: rgba(255,255,255,0.2);
    }
    @media (prefers-reduced-motion: reduce) {
      .kiosk-orb,
      .slide-stage.is-animating {
        animation: none !important;
      }
      .kiosk-ticker-track {
        animation: none !important;
        padding-left: 16px;
        white-space: normal;
      }
    }
  </style>
</head>
<body class="kiosk-body">
<div class="kiosk-ambient" aria-hidden="true">
  <span class="kiosk-orb kiosk-orb--1"></span>
  <span class="kiosk-orb kiosk-orb--2"></span>
</div>

<header class="kiosk-top">
  <div class="container header-inner">
    <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap; min-width:0;">
      <?php if ($showOwnLogo || $showSchoolLogo): ?>
        <div class="kiosk-logos">
          <?php if ($showOwnLogo): ?>
            <span class="kiosk-logo-chip">
              <img src="<?= dh($ownLogoImg) ?>" alt="<?= dh((string) $settings['own_logo_label']) ?>">
              <span><?= dh((string) $settings['own_logo_label']) ?></span>
            </span>
          <?php endif; ?>
          <?php if ($showSchoolLogo): ?>
            <span class="kiosk-logo-chip">
              <img src="<?= dh($schoolLogoImg) ?>" alt="<?= dh((string) $settings['school_logo_label']) ?>">
              <span><?= dh((string) $settings['school_logo_label']) ?></span>
            </span>
          <?php endif; ?>
        </div>
      <?php endif; ?>
      <div style="min-width:0;">
        <strong><?= dh((string) $settings['site_title']) ?> – Monitor-Board</strong>
        <span class="brand-sub" style="color:rgba(255,255,255,0.82);"><?= dh((string) $settings['school_line']) ?></span>
      </div>
    </div>
    <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
      <a class="chip-link <?= $layout === 'split' ? 'is-active' : '' ?>" href="?audience=<?= dh($audience) ?>&amp;layout=split">Rotation</a>
      <a class="chip-link <?= $layout === 'grid' ? 'is-active' : '' ?>" href="?audience=<?= dh($audience) ?>&amp;layout=grid">Alle Folien</a>
      <a class="chip-link <?= $audience === 'all' ? 'is-active' : '' ?>" href="?audience=all&amp;layout=<?= dh($layout) ?>">Alle</a>
      <a class="chip-link <?= $audience === 'public' ? 'is-active' : '' ?>" href="?audience=public&amp;layout=<?= dh($layout) ?>">Öffentlich</a>
      <a class="chip-link <?= $audience === 'teachers' ? 'is-active' : '' ?>" href="?audience=teachers&amp;layout=<?= dh($layout) ?>">Lehrer</a>
      <?php if ($layout === 'split'): ?>
        <button id="toggleAutoRotateBtn" class="chip-link" style="background:transparent; cursor:pointer;" type="button">Auto-Rotation: An</button>
      <?php endif; ?>
      <?php if ($hasAnnouncement): ?>
        <button id="toggleTickerBtn" class="chip-link" style="background:transparent; cursor:pointer;" type="button">Lauftext: An</button>
        <label for="tickerSpeedSelect" class="sr-only" style="position:absolute; width:1px; height:1px; overflow:hidden; clip:rect(0,0,0,0);">Lauftext-Geschwindigkeit</label>
        <select id="tickerSpeedSelect" class="chip-select" title="Lauftext-Geschwindigkeit">
          <option value="40">Lauftext: Langsam</option>
          <option value="24" selected>Lauftext: Normal</option>
          <option value="15">Lauftext: Schneller</option>
          <option value="9">Lauftext: Sehr schnell</option>
        </select>
      <?php endif; ?>
      <div class="kiosk-datetime" aria-live="off">
        <strong id="kioskClock" class="kiosk-clock-sec"><?= dh($initialClockSec) ?></strong>
        <span id="kioskFullDate" class="kiosk-full-date"><?= dh($initialFullDate) ?></span>
      </div>
    </div>
  </div>
</header>

<main class="container <?= $layout === 'split' ? 'kiosk-main kiosk-main--split' : 'kiosk-main' ?>">
  <?php if (empty($slidesPayload)): ?>
    <div class="slide-stage">
      <div>
        <span class="tag">Hinweis</span>
        <h1 style="margin:12px 0 8px;">Aktuell keine aktiven Folien</h1>
        <p style="opacity:0.85;">Im Team-Studio unter <strong>Monitor-Board</strong> können Folien angelegt und aktiviert werden.</p>
      </div>
    </div>
  <?php elseif ($layout === 'grid'): ?>
    <div class="kiosk-grid">
      <?php foreach ($slidesPayload as $sl): ?>
        <article class="slide-stage" style="min-height:auto;">
          <div>
            <span class="tag"><?= dh($sl['badge']) ?></span>
            <h2 style="margin:10px 0 6px; font-size:1.35rem;"><?= dh($sl['title']) ?></h2>
            <?php if ($sl['image'] !== null): ?>
              <img class="slide-img" src="<?= dh($sl['image']) ?>" alt="<?= dh($sl['title']) ?>">
            <?php endif; ?>
            <?php if ($sl['body'] !== ''): ?>
              <p style="margin:0; font-size:1rem; opacity:0.92;"><?= nl2br(dh($sl['body'])) ?></p>
            <?php endif; ?>
          </div>
          <div style="margin-top:14px; font-size:0.8rem; opacity:0.7;">
            Zielgruppe: <?= dh($sl['audience']) ?> · <?= (int) $sl['duration'] ?>s
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php else: ?>
    <section id="slideStage" class="slide-stage is-animating" aria-live="polite">
      <div>
        <span id="slideBadge" class="tag"><?= dh($slidesPayload[0]['badge']) ?></span>
        <h1 id="slideTitle" style="margin:14px 0 10px; font-size:clamp(1.5rem, 3.4vw, 2.4rem); line-height:1.15;">
          <?= dh($slidesPayload[0]['title']) ?>
        </h1>
        <img id="slideImage"
             class="slide-img"
             src="<?= dh($slidesPayload[0]['image'] ?? '') ?>"
             alt="<?= dh($slidesPayload[0]['title']) ?>"
             style="<?= $slidesPayload[0]['image'] !== null ? '' : 'display:none;' ?>">
        <p id="slideBody" style="margin:0; font-size:1.1rem; line-height:1.55; opacity:0.92;">
          <?= nl2br(dh($slidesPayload[0]['body'])) ?>
        </p>
      </div>
      <div>
        <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-top:20px; font-size:0.85rem; opacity:0.82;">
          <span id="slideCounter">Folie 1 von <?= count($slidesPayload) ?></span>
          <div style="display:flex; align-items:center; gap:8px;">
            <?php if (count($slidesPayload) > 1): ?>
              <button id="prevSlideBtn" class="slide-nav-btn" type="button" aria-label="Vorherige Folie">← Zurück</button>
              <button id="nextSlideBtn" class="slide-nav-btn" type="button" aria-label="Nächste Folie">Weiter →</button>
            <?php endif; ?>
            <span id="slideStatus">Automatische Rotation aktiv</span>
          </div>
        </div>
        <div class="kiosk-progress" aria-hidden="true">
          <div id="kioskProgressBar" class="kiosk-progress-bar"></div>
        </div>
      </div>
    </section>

    <aside class="side-panel">
      <h2 style="margin:0 0 12px; font-size:1.15rem;">Nächste Termine</h2>
      <?php if (empty($upcomingEvents)): ?>
        <p style="margin:0; opacity:0.75; font-size:0.92rem;">Keine anstehenden Termine eingetragen.</p>
      <?php else: ?>
        <?php foreach ($upcomingEvents as $ev): ?>
          <div class="kiosk-ev">
            <div style="font-size:0.8rem; opacity:0.75;">
              <?= dh((string) $ev['event_date']) ?>
              <?= (string) $ev['start_time'] !== '' ? ' · ' . dh((string) $ev['start_time']) : '' ?>
            </div>
            <strong><?= dh((string) $ev['title']) ?></strong>
            <?php if ((string) $ev['location'] !== ''): ?>
              <div style="font-size:0.84rem; opacity:0.8;"><?= dh((string) $ev['location']) ?></div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </aside>
  <?php endif; ?>
</main>

<footer class="kiosk-footer">
  <?php if ($hasAnnouncement):
      $annLevel = in_array($announcement['level'] ?? 'info', ['info', 'warning', 'urgent'], true)
          ? (string) $announcement['level']
          : 'info';
      $badgeLabel = $annLevel === 'urgent' ? 'WICHTIG' : ($annLevel === 'warning' ? 'HINWEIS' : 'INFO');
  ?>
    <div id="kioskTickerBar" class="kiosk-ticker-bar kiosk-ticker-bar--<?= dh($annLevel) ?>" role="marquee" aria-label="Ankündigung">
      <span class="kiosk-ticker-label">+++ <?= dh($badgeLabel) ?> +++</span>
      <div class="kiosk-ticker-viewport">
        <div id="kioskTickerTrack" class="kiosk-ticker-track">
          <span><?= dh($tickerText) ?></span>
          <span>+++ <?= dh($tickerText) ?></span>
        </div>
      </div>
    </div>
  <?php endif; ?>
  <div class="container footer-inner kiosk-footer-meta" style="color:rgba(255,255,255,0.85);">
    <span><?= dh((string) $settings['site_title']) ?> · <?= dh((string) $settings['school_line']) ?></span>
    <a style="color:#fff;" href="index.php">Zur Startseite</a>
  </div>
</footer>

<script>
(function () {
  const clockEl = document.getElementById('kioskClock');
  const fullDateEl = document.getElementById('kioskFullDate');
  const weekdaysDe = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
  const monthsDe = [
    'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni',
    'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'
  ];

  function pad2(n) {
    return String(n).padStart(2, '0');
  }

  function tickClock() {
    const now = new Date();
    if (clockEl) {
      clockEl.textContent =
        pad2(now.getHours()) + ':' + pad2(now.getMinutes()) + ':' + pad2(now.getSeconds());
    }
    if (fullDateEl) {
      fullDateEl.textContent =
        (weekdaysDe[now.getDay()] || '') + ', ' +
        now.getDate() + '. ' +
        (monthsDe[now.getMonth()] || '') + ' ' +
        now.getFullYear();
    }
  }
  tickClock();
  setInterval(tickClock, 1000);

  setInterval(function () {
    window.location.reload();
  }, 90000);

  // Lauftext ein/aus & Geschwindigkeit
  const tickerBar = document.getElementById('kioskTickerBar');
  const tickerTrack = document.getElementById('kioskTickerTrack');
  const toggleTickerBtn = document.getElementById('toggleTickerBtn');
  const tickerSpeedSelect = document.getElementById('tickerSpeedSelect');

  if (tickerBar) {
    const TICKER_ENABLED_KEY = 'mosaic_kiosk_ticker_enabled';
    const TICKER_SPEED_KEY = 'mosaic_kiosk_ticker_speed';
    const tickerUrlOverride = <?= $initialTickerEnabled === null ? 'null' : ($initialTickerEnabled ? 'true' : 'false') ?>;
    const speedUrlOverride = <?= $tickerSpeedParam === null ? 'null' : (int) $tickerSpeedParam ?>;

    let tickerEnabled = true;
    if (tickerUrlOverride !== null) {
      tickerEnabled = tickerUrlOverride;
      try { localStorage.setItem(TICKER_ENABLED_KEY, tickerEnabled ? '1' : '0'); } catch (e) {}
    } else {
      try {
        if (localStorage.getItem(TICKER_ENABLED_KEY) === '0') tickerEnabled = false;
      } catch (e) {}
    }

    let tickerSpeedSec = 24;
    if (speedUrlOverride !== null) {
      tickerSpeedSec = speedUrlOverride;
      try { localStorage.setItem(TICKER_SPEED_KEY, String(tickerSpeedSec)); } catch (e) {}
    } else {
      try {
        const savedSpeed = Number(localStorage.getItem(TICKER_SPEED_KEY) || '');
        if (savedSpeed >= 6 && savedSpeed <= 120) tickerSpeedSec = savedSpeed;
      } catch (e) {}
    }

    function applyTickerState() {
      tickerBar.style.display = tickerEnabled ? '' : 'none';
      if (toggleTickerBtn) {
        toggleTickerBtn.textContent = tickerEnabled ? 'Lauftext: An' : 'Lauftext: Aus';
        toggleTickerBtn.classList.toggle('is-active', !tickerEnabled);
      }
      if (tickerSpeedSelect) {
        const opts = Array.from(tickerSpeedSelect.options).map((o) => Number(o.value));
        let closest = opts[1] || 24;
        let bestDiff = Infinity;
        for (const v of opts) {
          const diff = Math.abs(v - tickerSpeedSec);
          if (diff < bestDiff) {
            bestDiff = diff;
            closest = v;
          }
        }
        tickerSpeedSelect.value = String(closest);
      }
      if (tickerTrack) {
        tickerTrack.style.setProperty('--ticker-duration', tickerSpeedSec + 's');
      }
    }

    if (toggleTickerBtn) {
      toggleTickerBtn.addEventListener('click', function () {
        tickerEnabled = !tickerEnabled;
        try { localStorage.setItem(TICKER_ENABLED_KEY, tickerEnabled ? '1' : '0'); } catch (e) {}
        applyTickerState();
      });
    }

    if (tickerSpeedSelect) {
      tickerSpeedSelect.addEventListener('change', function () {
        const val = Number(tickerSpeedSelect.value);
        if (val >= 6 && val <= 120) {
          tickerSpeedSec = val;
          try { localStorage.setItem(TICKER_SPEED_KEY, String(tickerSpeedSec)); } catch (e) {}
          applyTickerState();
        }
      });
    }

    applyTickerState();
  }

  // Folien-Rotation
  const slides = <?= json_encode($slidesPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
  const isSplit = <?= $layout === 'split' ? 'true' : 'false' ?>;
  if (!isSplit || !Array.isArray(slides) || slides.length <= 1) return;

  const STORAGE_KEY = 'mosaic_kiosk_autorotate';
  const urlOverride = <?= $initialAutoRotate === null ? 'null' : ($initialAutoRotate ? 'true' : 'false') ?>;

  let autoRotate = true;
  if (urlOverride !== null) {
    autoRotate = urlOverride;
    try { localStorage.setItem(STORAGE_KEY, autoRotate ? '1' : '0'); } catch (e) {}
  } else {
    try {
      const saved = localStorage.getItem(STORAGE_KEY);
      if (saved === '0') autoRotate = false;
    } catch (e) {}
  }

  let idx = 0;
  let timer = null;

  const stageEl = document.getElementById('slideStage');
  const badgeEl = document.getElementById('slideBadge');
  const titleEl = document.getElementById('slideTitle');
  const imgEl = document.getElementById('slideImage');
  const bodyEl = document.getElementById('slideBody');
  const counterEl = document.getElementById('slideCounter');
  const statusEl = document.getElementById('slideStatus');
  const progressBar = document.getElementById('kioskProgressBar');
  const toggleBtn = document.getElementById('toggleAutoRotateBtn');
  const prevBtn = document.getElementById('prevSlideBtn');
  const nextBtn = document.getElementById('nextSlideBtn');

  function updateAutoRotateUI() {
    if (toggleBtn) {
      toggleBtn.textContent = autoRotate ? 'Auto-Rotation: An' : 'Auto-Rotation: Aus';
      toggleBtn.classList.toggle('is-active', !autoRotate);
    }
    if (statusEl) {
      statusEl.textContent = autoRotate ? 'Automatische Rotation aktiv' : 'Automatische Rotation aus';
    }
  }

  function animateProgress(durMs) {
    if (!progressBar) return;
    progressBar.style.transition = 'none';
    progressBar.style.width = '0%';
    void progressBar.offsetWidth;
    if (autoRotate) {
      progressBar.style.transition = 'width ' + durMs + 'ms linear';
      progressBar.style.width = '100%';
    }
  }

  function renderSlide(i) {
    const s = slides[i];
    if (!s) return;
    if (stageEl) {
      stageEl.classList.remove('is-animating');
      void stageEl.offsetWidth;
      stageEl.classList.add('is-animating');
    }
    if (badgeEl) badgeEl.textContent = s.badge || 'Info';
    if (titleEl) titleEl.textContent = s.title || '';
    if (bodyEl) bodyEl.textContent = s.body || '';
    if (imgEl) {
      if (s.image) {
        imgEl.src = s.image;
        imgEl.alt = s.title || '';
        imgEl.style.display = '';
      } else {
        imgEl.style.display = 'none';
      }
    }
    if (counterEl) counterEl.textContent = 'Folie ' + (i + 1) + ' von ' + slides.length;
  }

  function scheduleNext() {
    if (timer) clearTimeout(timer);
    const durMs = Math.max(4, Math.min(120, Number(slides[idx]?.duration || 12))) * 1000;
    animateProgress(durMs);
    if (!autoRotate) return;
    timer = setTimeout(function () {
      idx = (idx + 1) % slides.length;
      renderSlide(idx);
      scheduleNext();
    }, durMs);
  }

  if (toggleBtn) {
    toggleBtn.addEventListener('click', function () {
      autoRotate = !autoRotate;
      try { localStorage.setItem(STORAGE_KEY, autoRotate ? '1' : '0'); } catch (e) {}
      updateAutoRotateUI();
      scheduleNext();
    });
  }

  if (prevBtn) {
    prevBtn.addEventListener('click', function () {
      idx = (idx - 1 + slides.length) % slides.length;
      renderSlide(idx);
      scheduleNext();
    });
  }

  if (nextBtn) {
    nextBtn.addEventListener('click', function () {
      idx = (idx + 1) % slides.length;
      renderSlide(idx);
      scheduleNext();
    });
  }

  updateAutoRotateUI();
  scheduleNext();
})();
</script>
</body>
</html>