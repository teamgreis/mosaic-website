<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
if (!ensureMosaicConfiguredOrRenderSetup()) {
    exit;
}

function h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$mode = ($_GET['mode'] ?? 'ads') === 'static' ? 'static' : 'ads';
$audience = in_array($_GET['audience'] ?? 'public', ['public', 'teachers', 'all'], true)
    ? (string) $_GET['audience']
    : 'public';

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

$today = date('Y-m-d');
$evStmt = $db->prepare(
    "SELECT `title`, `event_date`, `start_time`, `end_time`, `location`, `category`
     FROM `mosaic_events`
     WHERE `event_date` >= :today
     ORDER BY `event_date` ASC, `start_time` ASC
     LIMIT 6"
);
$evStmt->execute([':today' => $today]);
$upcomingEvents = $evStmt->fetchAll();

$slideRows = $db->query(
    "SELECT `id`, `title`, `badge`, `body`, `image_url`, `duration_sec`, `audience`
     FROM `mosaic_slides`
     WHERE `visible` = 1
     ORDER BY `sort_order` ASC, `id` ASC"
)->fetchAll();

$slides = array_values(array_filter($slideRows, static function (array $s) use ($audience): bool {
    $aud = (string) ($s['audience'] ?? 'both');
    if ($audience === 'all') {
        return true;
    }
    if ($audience === 'teachers') {
        return in_array($aud, ['teachers', 'both', 'public'], true);
    }
    return in_array($aud, ['public', 'both'], true);
}));

if (empty($slides)) {
    $slides[] = [
        'id' => 'fallback',
        'title' => (string) $settings['site_title'],
        'badge' => 'Info',
        'body' => (string) $settings['school_line'],
        'image_url' => is_file(__DIR__ . '/assets/mosaic-banner.png') ? 'assets/mosaic-banner.png' : '',
        'duration_sec' => 12,
        'audience' => 'both',
    ];
}

$p1 = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $settings['accent_primary']) ? (string) $settings['accent_primary'] : '#6e1d36';
$p2 = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $settings['accent_secondary']) ? (string) $settings['accent_secondary'] : '#36163b';
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta http-equiv="refresh" content="90">
  <title><?= h((string) $settings['site_title']) ?> – Monitor</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    :root {
      --mosaic-wine: <?= h($p1) ?>;
      --mosaic-plum: <?= h($p2) ?>;
    }
    body.kiosk {
      margin: 0;
      min-height: 100vh;
      background: #140914;
      color: #fff;
      display: flex;
      flex-direction: column;
      overflow: hidden;
    }
    .kiosk-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      padding: 18px 28px;
      background: linear-gradient(135deg, var(--mosaic-wine), var(--mosaic-plum));
      gap: 16px;
    }
    .kiosk-clock {
      font-size: clamp(1.3rem, 2.4vw, 2.2rem);
      font-weight: 800;
      letter-spacing: 0.03em;
    }
    .kiosk-main {
      flex: 1;
      display: grid;
      grid-template-columns: minmax(0, 1.6fr) minmax(300px, 1fr);
      gap: 24px;
      padding: 24px 28px;
    }
    .kiosk-main.is-static {
      grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
    }
    .slide-stage {
      position: relative;
      background: rgba(255, 255, 255, 0.06);
      border: 1px solid rgba(255, 255, 255, 0.14);
      border-radius: 20px;
      padding: 28px;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
    }
    .slide-panel { display: none; }
    .slide-panel.is-active { display: block; }
    .slide-img {
      max-height: 280px;
      width: 100%;
      object-fit: cover;
      border-radius: 14px;
      margin-bottom: 18px;
    }
    .side-board {
      background: rgba(255, 255, 255, 0.06);
      border: 1px solid rgba(255, 255, 255, 0.14);
      border-radius: 20px;
      padding: 22px;
    }
    .board-item {
      padding: 12px 0;
      border-bottom: 1px solid rgba(255, 255, 255, 0.12);
    }
    .board-item:last-child { border-bottom: none; }
    .ticker {
      background: var(--mosaic-wine);
      padding: 10px 28px;
      font-size: 0.95rem;
      display: flex;
      justify-content: space-between;
      gap: 16px;
    }
  </style>
</head>
<body class="kiosk">
  <header class="kiosk-top">
    <div>
      <strong style="font-size:1.25rem;"><?= h((string) $settings['site_title']) ?></strong>
      <div style="font-size:0.9rem; opacity:0.9;"><?= h((string) $settings['school_line']) ?> · Modus: <?= h(strtoupper($mode)) ?></div>
    </div>
    <div class="kiosk-clock" id="kiosk-clock"><?= h(date('H:i')) ?></div>
  </header>

  <main class="kiosk-main <?= $mode === 'static' ? 'is-static' : '' ?>">
    <?php if ($mode === 'ads'): ?>
      <section class="slide-stage" aria-live="polite">
        <?php foreach ($slides as $idx => $sl):
            $dur = max(4, min(120, (int) ($sl['duration_sec'] ?? 12)));
            $img = trim((string) ($sl['image_url'] ?? ''));
            $safeImg = ($img !== '' && !str_contains($img, '..') && is_file(__DIR__ . '/' . $img)) ? $img : '';
        ?>
          <article class="slide-panel <?= $idx === 0 ? 'is-active' : '' ?>" data-duration="<?= $dur ?>">
            <?php if ($safeImg !== ''): ?>
              <img class="slide-img" src="<?= h($safeImg) ?>" alt="">
            <?php endif; ?>
            <span class="tag"><?= h((string) ($sl['badge'] ?? 'Info')) ?></span>
            <h1 style="margin:12px 0 10px; font-size:clamp(1.6rem, 3vw, 2.5rem); color:#fff;">
              <?= h((string) ($sl['title'] ?? '')) ?>
            </h1>
            <p style="font-size:clamp(1.05rem, 1.7vw, 1.35rem); line-height:1.5; color:rgba(255,255,255,0.9); margin:0;">
              <?= nl2br(h((string) ($sl['body'] ?? ''))) ?>
            </p>
          </article>
        <?php endforeach; ?>
      </section>
    <?php else: ?>
      <?php foreach ($slides as $sl): ?>
        <section class="slide-stage">
          <div>
            <span class="tag"><?= h((string) ($sl['badge'] ?? 'Info')) ?></span>
            <h2 style="margin:10px 0 8px; color:#fff;"><?= h((string) ($sl['title'] ?? '')) ?></h2>
            <p style="margin:0; color:rgba(255,255,255,0.88);"><?= nl2br(h((string) ($sl['body'] ?? ''))) ?></p>
          </div>
        </section>
      <?php endforeach; ?>
    <?php endif; ?>

    <aside class="side-board">
      <h2 style="margin:0 0 12px; font-size:1.2rem; color:#fff;">Nächste Termine</h2>
      <?php if (empty($upcomingEvents)): ?>
        <p style="margin:0; color:rgba(255,255,255,0.75);">Aktuell keine kommenden Termine eingetragen.</p>
      <?php else: ?>
        <?php foreach ($upcomingEvents as $ev): ?>
          <div class="board-item">
            <div style="font-weight:700;"><?= h((string) $ev['title']) ?></div>
            <div style="font-size:0.88rem; color:rgba(255,255,255,0.78);">
              <?= h((string) $ev['event_date']) ?>
              <?= (string) $ev['start_time'] !== '' ? ' · ' . h((string) $ev['start_time']) : '' ?>
              <?= (string) $ev['location'] !== '' ? ' · ' . h((string) $ev['location']) : '' ?>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </aside>
  </main>

  <footer class="ticker">
    <span>
      <?php if (!empty($announcement['enabled']) && ((string) $announcement['title'] !== '' || (string) $announcement['text'] !== '')): ?>
        <strong><?= h((string) $announcement['title']) ?>:</strong> <?= h((string) $announcement['text']) ?>
      <?php else: ?>
        Mosaic Safe Space · <?= h((string) $settings['school_line']) ?>
      <?php endif; ?>
    </span>
    <span><?= h(date('d.m.Y')) ?></span>
  </footer>

  <script>
    (function () {
      const clockEl = document.getElementById('kiosk-clock');
      function tickClock() {
        const now = new Date();
        clockEl.textContent = now.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' });
      }
      tickClock();
      setInterval(tickClock, 15000);

      const panels = Array.from(document.querySelectorAll('.slide-panel'));
      if (panels.length > 1) {
        let idx = 0;
        function scheduleNext() {
          const durSec = parseInt(panels[idx].dataset.duration || '12', 10);
          setTimeout(() => {
            panels[idx].classList.remove('is-active');
            idx = (idx + 1) % panels.length;
            panels[idx].classList.add('is-active');
            scheduleNext();
          }, durSec * 1000);
        }
        scheduleNext();
      }
    })();
  </script>
</body>
</html>