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
], $metaMap['settings'] ?? []);

$announcement = array_merge([
    'enabled' => false,
    'level' => 'info',
    'title' => '',
    'text' => '',
], $metaMap['announcement'] ?? []);

$audience = strtolower((string) ($_GET['audience'] ?? 'all'));
if (!in_array($audience, ['all', 'public', 'teachers'], true)) {
    $audience = 'all';
}

$layout = strtolower((string) ($_GET['layout'] ?? 'split'));
if (!in_array($layout, ['split', 'grid'], true)) {
    $layout = 'split';
}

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
    }
    body.kiosk-body {
      background: #140b18;
      color: #fff;
      min-height: 100vh;
      display: flex;
      flex-direction: column;
    }
    .kiosk-top {
      background: linear-gradient(135deg, var(--mosaic-wine), var(--mosaic-plum));
      padding: 14px 0;
      border-bottom: 1px solid rgba(255,255,255,0.14);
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
      background: #211229;
      border: 1px solid rgba(255,255,255,0.15);
      border-radius: 20px;
      padding: 24px;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      min-height: 300px;
      min-width: 0;
      overflow-wrap: anywhere;
    }
    .slide-img {
      width: 100%;
      max-height: 240px;
      object-fit: contain;
      border-radius: 14px;
      margin: 14px 0;
      background: rgba(255,255,255,0.04);
    }
    .side-panel {
      background: #211229;
      border: 1px solid rgba(255,255,255,0.15);
      border-radius: 20px;
      padding: 20px;
      min-width: 0;
      overflow-wrap: anywhere;
    }
    .kiosk-ev {
      border-bottom: 1px solid rgba(255,255,255,0.1);
      padding: 10px 0;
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
      background: #1b0f22;
      border-top: 1px solid rgba(255,255,255,0.12);
      padding: 12px 0;
      font-size: 0.9rem;
    }
    .chip-link {
      color: #fff;
      text-decoration: none;
      font-size: 0.82rem;
      padding: 5px 10px;
      border-radius: 999px;
      border: 1px solid rgba(255,255,255,0.28);
      white-space: nowrap;
    }
    .chip-link.is-active {
      background: #fff;
      color: var(--mosaic-plum);
      font-weight: 700;
    }
  </style>
</head>
<body class="kiosk-body">
<header class="kiosk-top">
  <div class="container header-inner">
    <div style="min-width:0;">
      <strong><?= dh((string) $settings['site_title']) ?> – Monitor-Board</strong>
      <span class="brand-sub" style="color:rgba(255,255,255,0.82);"><?= dh((string) $settings['school_line']) ?></span>
    </div>
    <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
      <a class="chip-link <?= $layout === 'split' ? 'is-active' : '' ?>" href="?audience=<?= dh($audience) ?>&amp;layout=split">Rotation</a>
      <a class="chip-link <?= $layout === 'grid' ? 'is-active' : '' ?>" href="?audience=<?= dh($audience) ?>&amp;layout=grid">Alle Folien</a>
      <a class="chip-link <?= $audience === 'all' ? 'is-active' : '' ?>" href="?audience=all&amp;layout=<?= dh($layout) ?>">Alle</a>
      <a class="chip-link <?= $audience === 'public' ? 'is-active' : '' ?>" href="?audience=public&amp;layout=<?= dh($layout) ?>">Öffentlich</a>
      <a class="chip-link <?= $audience === 'teachers' ? 'is-active' : '' ?>" href="?audience=teachers&amp;layout=<?= dh($layout) ?>">Lehrer</a>
      <?php if ($layout === 'split'): ?>
        <button id="togglePauseBtn" class="chip-link" style="background:transparent; cursor:pointer;" type="button">Pause</button>
      <?php endif; ?>
      <strong id="kioskClock" style="font-variant-numeric:tabular-nums; margin-left:4px;"><?= dh(date('H:i')) ?></strong>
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
    <section class="slide-stage" aria-live="polite">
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
      <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-top:20px; font-size:0.85rem; opacity:0.75;">
        <span id="slideCounter">Folie 1 von <?= count($slidesPayload) ?></span>
        <span id="slideStatus">Automatische Rotation aktiv</span>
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
  <div class="container footer-inner" style="color:rgba(255,255,255,0.85);">
    <?php if (!empty($announcement['enabled']) && ((string) $announcement['title'] !== '' || (string) $announcement['text'] !== '')): ?>
      <span><strong><?= dh((string) $announcement['title']) ?>:</strong> <?= dh((string) $announcement['text']) ?></span>
    <?php else: ?>
      <span><?= dh((string) $settings['site_title']) ?> · <?= dh((string) $settings['school_line']) ?></span>
    <?php endif; ?>
    <a style="color:#fff;" href="index.php">Zur Startseite</a>
  </div>
</footer>

<script>
(function () {
  const clockEl = document.getElementById('kioskClock');
  function tickClock() {
    if (!clockEl) return;
    const now = new Date();
    clockEl.textContent = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  }
  tickClock();
  setInterval(tickClock, 15000);

  setInterval(function () {
    window.location.reload();
  }, 90000);

  const slides = <?= json_encode($slidesPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
  const isSplit = <?= $layout === 'split' ? 'true' : 'false' ?>;
  if (!isSplit || !Array.isArray(slides) || slides.length <= 1) return;

  let idx = 0;
  let paused = false;
  let timer = null;

  const badgeEl = document.getElementById('slideBadge');
  const titleEl = document.getElementById('slideTitle');
  const imgEl = document.getElementById('slideImage');
  const bodyEl = document.getElementById('slideBody');
  const counterEl = document.getElementById('slideCounter');
  const statusEl = document.getElementById('slideStatus');
  const pauseBtn = document.getElementById('togglePauseBtn');

  function renderSlide(i) {
    const s = slides[i];
    if (!s) return;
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
    if (paused) return;
    const durMs = Math.max(4, Math.min(120, Number(slides[idx]?.duration || 12))) * 1000;
    timer = setTimeout(function () {
      idx = (idx + 1) % slides.length;
      renderSlide(idx);
      scheduleNext();
    }, durMs);
  }

  if (pauseBtn) {
    pauseBtn.addEventListener('click', function () {
      paused = !paused;
      pauseBtn.textContent = paused ? 'Weiter' : 'Pause';
      if (statusEl) {
        statusEl.textContent = paused ? 'Rotation pausiert' : 'Automatische Rotation aktiv';
      }
      if (!paused) scheduleNext();
    });
  }

  scheduleNext();
})();
</script>
</body>
</html>