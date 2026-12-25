<?php
declare(strict_types=1);
http_response_code(404);

$hasIcon = is_file(__DIR__ . '/assets/mosaic-icon.png') && is_readable(__DIR__ . '/assets/mosaic-icon.png');
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Seite nicht gefunden | Mosaic</title>
  <?php if ($hasIcon): ?>
    <link rel="icon" type="image/png" href="assets/mosaic-icon.png">
  <?php endif; ?>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
  <main class="container" style="padding: 64px 20px;">
    <div class="card" style="max-width: 640px; margin: 0 auto; position: relative; overflow: hidden;">
      <div class="rainbow-bar" aria-hidden="true"></div>
      <h1 style="margin: 0 0 10px 0;">404 – Seite nicht gefunden</h1>
      <p style="color: var(--text-muted); margin-bottom: 20px;">
        Diese Seite gibt es hier leider nicht. Zurück zur Mosaic-Startseite gelangst du über den Button unten.
      </p>
      <a class="btn btn-primary" href="index.php">Zur Startseite</a>
    </div>
  </main>
</body>
</html>