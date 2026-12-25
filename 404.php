<?php
declare(strict_types=1);
http_response_code(404);
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Seite nicht gefunden – Mosaic</title>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<main class="container" style="padding:72px 20px;">
  <div class="surface" style="max-width:560px; margin:0 auto; text-align:center;">
    <span class="tag">404</span>
    <h1 style="margin:12px 0 8px; color:var(--mosaic-plum);">Diese Seite gibt es hier nicht</h1>
    <p style="color:var(--mosaic-muted); margin:0 0 22px;">
      Der aufgerufene Link ist veraltet oder falsch geschrieben. Zurück zum Mosaic Safe Space kommst du über die Startseite.
    </p>
    <a class="btn btn-primary" style="background:var(--mosaic-wine); color:#fff;" href="index.php">Zur Startseite</a>
  </div>
</main>
</body>
</html>