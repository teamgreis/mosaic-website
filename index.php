<?php
declare(strict_types=1);

$dataFile = __DIR__ . '/data/content.json';
$data = [
    'announcement' => [
        'enabled' => false,
        'title' => '',
        'text' => '',
        'level' => 'info',
    ],
    'events' => [],
];

if (is_readable($dataFile)) {
    $raw = file_get_contents($dataFile);
    $decoded = json_decode((string)$raw, true);
    if (is_array($decoded)) {
        if (isset($decoded['announcement']) && is_array($decoded['announcement'])) {
            $data['announcement'] = array_merge($data['announcement'], $decoded['announcement']);
        }
        if (isset($decoded['events']) && is_array($decoded['events'])) {
            $data['events'] = $decoded['events'];
        }
    }
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function asset_exists(string $relativePath): bool
{
    $fullPath = __DIR__ . '/' . ltrim($relativePath, '/');
    return is_file($fullPath) && is_readable($fullPath);
}

$hasBanner = asset_exists('assets/mosaic-banner.png');
$hasIcon = asset_exists('assets/mosaic-icon.png');
$hasOg = asset_exists('assets/mosaic-og.png');

$announcement = $data['announcement'];
$hasAnnouncement = !empty($announcement['enabled'])
    && (trim((string)($announcement['title'] ?? '')) !== '' || trim((string)($announcement['text'] ?? '')) !== '');
$level = in_array($announcement['level'] ?? 'info', ['info', 'positive', 'urgent'], true)
    ? (string)$announcement['level']
    : 'info';
$badgeText = match ($level) {
    'positive' => 'Neuigkeit',
    'urgent' => 'Wichtige Ankündigung',
    default => 'Sonderankündigung',
};
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Mosaic – Ein Safe Space für alle | Carl-Krämer-Realschule Hilchenbach</title>
  <meta name="description" content="Mosaic ist ein offener Treffpunkt und Safe Space an der Carl-Krämer-Realschule Hilchenbach – für alle Schülerinnen und Schüler. Jeden Montag in der zweiten Pause in Raum 106.">
  <meta property="og:title" content="Mosaic – Ein Safe Space für alle">
  <meta property="og:description" content="Offener Treffpunkt und Safe Space an der Carl-Krämer-Realschule Hilchenbach. Mosaic ist für alle da.">
  <meta property="og:type" content="website">
  <?php if ($hasOg): ?>
    <meta property="og:image" content="assets/mosaic-og.png">
  <?php elseif ($hasBanner): ?>
    <meta property="og:image" content="assets/mosaic-banner.png">
  <?php endif; ?>
  <?php if ($hasIcon): ?>
    <link rel="icon" type="image/png" href="assets/mosaic-icon.png">
    <link rel="apple-touch-icon" href="assets/mosaic-icon.png">
  <?php endif; ?>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
  <a class="skip-link" href="#hauptinhalt">Zum Hauptinhalt springen</a>

  <header class="site-header">
    <div class="container header-inner">
      <a class="brand" href="#start">
        <?php if ($hasIcon): ?>
          <img class="brand-icon" src="assets/mosaic-icon.png" alt="Mosaic Symbol" width="34" height="34">
        <?php endif; ?>
        <span>Mosaic</span>
      </a>
      <nav class="nav" aria-label="Hauptnavigation">
        <a href="#ueber-mosaic">Über Mosaic</a>
        <a href="#fuer-wen">Für wen?</a>
        <a href="#regeln">Unsere Regeln</a>
        <a href="#treffen-aktivitaeten">Treffen &amp; Aktivitäten</a>
        <a href="#leitung">Projektleitung</a>
        <a href="#weitere-unterstuetzung">Weitere Unterstützung</a>
        <a href="#kontakt">Kontakt</a>
        <a class="nav-admin" href="admin.php">Team-Admin</a>
      </nav>
    </div>
  </header>

  <main id="hauptinhalt">
    <?php if ($hasAnnouncement): ?>
      <div class="container">
        <aside class="announcement is-<?= e($level) ?>" aria-live="polite">
          <span class="announcement-badge"><?= e($badgeText) ?></span>
          <?php if (trim((string)($announcement['title'] ?? '')) !== ''): ?>
            <h2><?= e((string)$announcement['title']) ?></h2>
          <?php endif; ?>
          <?php if (trim((string)($announcement['text'] ?? '')) !== ''): ?>
            <p><?= nl2br(e((string)$announcement['text'])) ?></p>
          <?php endif; ?>
        </aside>
      </div>
    <?php endif; ?>

    <!-- Startseite -->
    <section id="start" class="hero">
      <div class="container">
        <div class="hero-card">
          <div class="rainbow-bar" aria-hidden="true"></div>
          <?php if ($hasBanner): ?>
            <img class="hero-logo" src="assets/mosaic-banner.png" alt="Mosaic – Safe Space, Vielfalt, Miteinander – Carl-Kraemer-Realschule Hilchenbach">
          <?php endif; ?>
          <h1 class="hero-claim">Ein Safe Space für alle.</h1>
          <p class="hero-lead">
            Mosaic ist ein offener Treffpunkt und Safe Space an der <strong>Carl-Krämer-Realschule Hilchenbach</strong>.
            Hier kannst du dich austauschen, neue Menschen kennenlernen, über persönliche Themen sprechen,
            Unterstützung finden oder einfach gemeinsam Zeit verbringen. Mosaic richtet sich an
            <strong>alle Schülerinnen und Schüler</strong> – du musst nicht queer sein oder dich einer bestimmten Gruppe
            zuordnen, um dabei zu sein. Schön, dass du da bist!
          </p>

          <div class="hero-actions">
            <a class="btn btn-primary" href="#ueber-mosaic">Was ist Mosaic?</a>
            <a class="btn btn-secondary" href="#regeln">Unsere Regeln</a>
            <a class="btn btn-secondary" href="#kontakt">Kontakt</a>
          </div>

          <div class="meeting-highlight" aria-label="Regelmäßiges Treffen">
            <div class="meeting-item">
              <div class="meeting-icon" aria-hidden="true">📅</div>
              <div>
                <strong>Wann</strong>
                <span>Jeden Montag während der zweiten Pause</span>
              </div>
            </div>
            <div class="meeting-item">
              <div class="meeting-icon" aria-hidden="true">📍</div>
              <div>
                <strong>Wo</strong>
                <span>Raum 106 (neben den beiden Hauswirtschaftsräumen)</span>
              </div>
            </div>
            <div class="meeting-item">
              <div class="meeting-icon" aria-hidden="true">💬</div>
              <div>
                <strong>Mitmachen</strong>
                <span>Freiwillig, offen und ohne Verpflichtung, dich zu erklären</span>
              </div>
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- Über Mosaic -->
    <section id="ueber-mosaic">
      <div class="container">
        <div class="section-header">
          <h2>Über Mosaic</h2>
          <p>Ein schülergeführtes Projekt im institutionellen Rahmen der Carl-Krämer-Realschule Hilchenbach.</p>
        </div>

        <div class="grid-2">
          <article class="card">
            <h3>Projektidee, Entstehung &amp; Schule</h3>
            <p>
              Mosaic wurde von <strong>Felix Greis</strong> initiiert und wird gemeinsam mit der
              <strong>Carl-Krämer-Realschule Hilchenbach</strong> umgesetzt. Die Schulleiterin
              <strong>Frau Schwenke</strong> hat das Projekt im Oktober 2026 grundsätzlich befürwortet.
            </p>
            <p style="margin-bottom: 0;">
              Der Safe-Space-Gedanke bedeutet: ein geschützter, respektvoller Raum, in dem alle willkommen sind,
              Vielfalt gelebt wird und niemand abgewertet wird.
            </p>
          </article>

          <article class="card">
            <h3>Ziele, Werte &amp; Einordnung</h3>
            <p>
              Wir möchten Gemeinschaft, Vertrauen, gegenseitige Unterstützung und Selbstbestimmung im Schulalltag stärken.
            </p>
            <div class="tag-list">
              <span class="tag">Respekt</span>
              <span class="tag">Zusammenhalt</span>
              <span class="tag">Vielfalt</span>
              <span class="tag">Offenheit</span>
              <span class="tag">Akzeptanz</span>
              <span class="tag">Vertrauen</span>
              <span class="tag">Gemeinschaft</span>
              <span class="tag">Selbstbestimmung</span>
            </div>
            <div class="note-box">
              <strong>Wichtiger Hinweis:</strong> Mosaic ist ein schulbezogenes Angebot und kein eigenständiger Verein,
              keine kommerzielle Organisation und keine professionelle Beratungs- oder Therapieeinrichtung.
            </div>
          </article>
        </div>
      </div>
    </section>

    <!-- Für wen ist Mosaic? -->
    <section id="fuer-wen">
      <div class="container">
        <div class="section-header">
          <h2>Für wen ist Mosaic?</h2>
          <p>Mosaic ist für alle Schülerinnen und Schüler der Carl-Krämer-Realschule Hilchenbach da.</p>
        </div>

        <div class="grid-2">
          <article class="card">
            <h3>Alle sind willkommen</h3>
            <p>
              Du musst keine bestimmten Probleme haben und nicht queer sein, um zu Mosaic zu kommen.
              Insbesondere willkommen sind:
            </p>
            <ul class="clean-list">
              <li>LGBTQIA+-Schülerinnen und -Schüler</li>
              <li>Menschen, die sich noch nicht sicher sind, wie sie sich identifizieren</li>
              <li>Menschen, die Fragen zu Identität oder Orientierung haben</li>
              <li>Menschen, die Unterstützung oder ein offenes Ohr suchen</li>
              <li>Menschen, die neue Kontakte knüpfen möchten</li>
              <li>Menschen, die sich für Vielfalt und gegenseitigen Respekt einsetzen</li>
              <li>Menschen, die einfach einen angenehmen Ort zum Austausch suchen</li>
            </ul>
          </article>

          <article class="card">
            <h3>Freiwillig und ohne Druck</h3>
            <p>
              Die Teilnahme an Mosaic ist <strong>freiwillig</strong>. Du entscheidest selbst, was du erzählen möchtest.
            </p>
            <ul class="clean-list">
              <li><strong>Du musst dich nicht erklären.</strong></li>
              <li><strong>Niemand muss sich outen</strong> oder persönliche Erfahrungen teilen.</li>
              <li>Du darfst hier einfach du selbst sein.</li>
            </ul>
          </article>
        </div>
      </div>
    </section>

    <!-- Unsere Regeln -->
    <section id="regeln">
      <div class="container">
        <div class="section-header">
          <h2>Unsere Regeln – Die zehn Mosaic-Raumregeln</h2>
          <p>Diese zehn Regeln bilden die Grundlage für ein respektvolles, sicheres und offenes Miteinander.</p>
        </div>

        <ol class="rules-list">
          <li class="rule-card">
            <h3>Respekt steht an erster Stelle</h3>
            <p>Jeder Mensch wird respektvoll behandelt – unabhängig von Identität, Aussehen, Herkunft, Religion, Orientierung oder Meinung.</p>
          </li>
          <li class="rule-card">
            <h3>Keine Diskriminierung</h3>
            <p>Beleidigungen, Mobbing, Ausgrenzung, Hassrede und absichtliche Provokationen haben bei Mosaic keinen Platz.</p>
          </li>
          <li class="rule-card">
            <h3>Niemand muss sich erklären</h3>
            <p>Jeder entscheidet selbst, was er erzählen möchte. Niemand muss persönliche Erfahrungen, Gefühle oder seine Identität offenlegen.</p>
          </li>
          <li class="rule-card">
            <h3>Vertraulichkeit</h3>
            <p>Persönliche Gespräche und Erzählungen werden nicht einfach weitererzählt. Niemand wird gegen seinen Willen geoutet.</p>
          </li>
          <li class="rule-card">
            <h3>Keine Fotos oder Aufnahmen</h3>
            <p>Fotos, Videos und Tonaufnahmen sind nur mit ausdrücklicher Zustimmung aller Betroffenen erlaubt.</p>
          </li>
          <li class="rule-card">
            <h3>Grenzen werden respektiert</h3>
            <p>Ein Nein ist ein Nein. Niemand wird zu Gesprächen, Umarmungen, Aktivitäten oder persönlichen Aussagen gedrängt.</p>
          </li>
          <li class="rule-card">
            <h3>Wir hören einander zu</h3>
            <p>Jeder darf seine Meinung äußern. Wir lassen andere ausreden und versuchen, unterschiedliche Perspektiven zu verstehen.</p>
          </li>
          <li class="rule-card">
            <h3>Gemeinsame Verantwortung</h3>
            <p>Wir halten den Raum sauber, gehen sorgfältig mit Materialien um und hinterlassen alles ordentlich.</p>
          </li>
          <li class="rule-card">
            <h3>Der Raum ist für alle da</h3>
            <p>Niemand darf andere ausschließen oder bestimmen, wer teilnehmen darf. Mosaic ist ein offenes Angebot.</p>
          </li>
          <li class="rule-card">
            <h3>Sicherheit geht vor</h3>
            <p>Die Tür und der Fluchtweg bleiben frei. Bei Problemen, Konflikten oder Situationen, in denen jemand Hilfe benötigt, wenden wir uns an die zuständigen Ansprechpersonen.</p>
          </li>
        </ol>

        <div class="grid-2" style="margin-top: 18px;">
          <div class="note-box" style="margin-top: 0;">
            <h3>Hinweis zur Vertraulichkeit</h3>
            <p style="margin: 0;">
              Vertraulichkeit kann nicht absolut garantiert werden. Bei akuter Gefahr oder notwendigen
              Schutzmaßnahmen müssen zuständige Personen Hilfe holen.
            </p>
          </div>

          <div class="note-box" style="margin-top: 0;">
            <h3>Umgang mit Regelverstößen</h3>
            <ol style="margin: 0; padding-left: 20px;">
              <li>Freundliche Erinnerung bei kleineren Verstößen.</li>
              <li>Persönliches Gespräch bei wiederholten Verstößen.</li>
              <li>Klare Intervention bei Beleidigungen, Mobbing oder Diskriminierung.</li>
              <li>Bei schweren oder wiederholten Verstößen kann die Teilnahme nach gemeinsamer Entscheidung der Projektleitung und der betreuenden Lehrkraft eingeschränkt werden.</li>
              <li>Bei akuter Gefährdung werden sofort notwendige Schutzmaßnahmen eingeleitet.</li>
            </ol>
          </div>
        </div>
      </div>
    </section>

    <!-- Treffen & Aktivitäten -->
    <section id="treffen-aktivitaeten">
      <div class="container">
        <div class="section-header">
          <h2>Treffen &amp; Aktivitäten</h2>
          <p>Regelmäßige Treffen an der Schule sowie geplante Themen, Workshops und aktuelle Ankündigungen.</p>
        </div>

        <div class="card" style="margin-bottom: 18px;">
          <h3>Regelmäßiges Treffen</h3>
          <p style="margin: 0;">
            <strong>Wann:</strong> Jeden Montag während der zweiten Pause.<br>
            <strong>Wo:</strong> Raum 106 (alternativ bzw. zur Orientierung: der Raum neben den beiden Hauswirtschaftsräumen).
          </p>
        </div>

        <?php if (!empty($data['events'])): ?>
          <h3 style="margin: 0 0 12px 0;">Veröffentlichte Termine &amp; Veranstaltungen</h3>
          <div class="grid-2" style="margin-bottom: 22px;">
            <?php foreach ($data['events'] as $ev): ?>
              <?php if (!is_array($ev)) continue; ?>
              <article class="event-card">
                <?php
                $metaParts = array_filter([
                    trim((string)($ev['date'] ?? '')),
                    trim((string)($ev['time'] ?? '')),
                    trim((string)($ev['place'] ?? '')),
                ]);
                ?>
                <?php if (!empty($metaParts)): ?>
                  <div class="event-meta"><?= e(implode(' · ', $metaParts)) ?></div>
                <?php endif; ?>
                <h3><?= e((string)($ev['title'] ?? 'Termin')) ?></h3>
                <?php if (trim((string)($ev['description'] ?? '')) !== ''): ?>
                  <p><?= nl2br(e((string)$ev['description'])) ?></p>
                <?php endif; ?>
                <?php if (trim((string)($ev['participation'] ?? '')) !== ''): ?>
                  <p style="margin-top: 8px; font-size: 0.9rem;"><strong>Teilnahme:</strong> <?= e((string)$ev['participation']) ?></p>
                <?php endif; ?>
              </article>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <div class="card">
          <h3>Mögliche Themen &amp; Workshopideen</h3>
          <p>
            Neben dem offenen Austausch sind gemeinsame Aktivitäten und Workshops vorgesehen.
            Die folgenden Punkte sind Themen- und Workshopideen – noch keine verbindlich festgelegten Termine:
          </p>
          <div class="tag-list">
            <span class="tag">Vielfalt und Respekt</span>
            <span class="tag">Vorurteile erkennen</span>
            <span class="tag">Zivilcourage: Nicht wegsehen!</span>
            <span class="tag">Grenzen setzen und Grenzen respektieren</span>
            <span class="tag">Coming-out und Unterstützung</span>
            <span class="tag">Kreativ-Workshops</span>
            <span class="tag">Gefühle, Stress und Selbstfürsorge</span>
            <span class="tag">Sicher im Internet</span>
            <span class="tag">Queere Geschichte und Sichtbarkeit</span>
            <span class="tag">Gemeinsam stark</span>
            <span class="tag">Anonyme Fragerunden</span>
            <span class="tag">Eigene Themen und Ideen der Schülerinnen und Schüler</span>
          </div>
        </div>
      </div>
    </section>

    <!-- Projektleitung & Ansprechpartner -->
    <section id="leitung">
      <div class="container">
        <div class="section-header">
          <h2>Projektleitung &amp; Ansprechpartner</h2>
          <p>Du kannst mit Felix Greis, Frau Barth oder der Schulsozialarbeit sprechen. Niemand muss mit einer bestimmten Person sprechen – du entscheidest selbst, an wen du dich wenden möchtest.</p>
        </div>

        <div class="grid-3">
          <article class="card">
            <h3>Felix Greis</h3>
            <p><strong>Gemeinsame Projektleitung</strong></p>
            <ul class="clean-list">
              <li>Initiator des Projekts</li>
              <li>Ansprechpartner für Schülerinnen und Schüler</li>
              <li>Ebenfalls in der Sozialarbeit tätig</li>
            </ul>
          </article>

          <article class="card">
            <h3>Frau Barth</h3>
            <p><strong>Gemeinsame Projektleitung</strong></p>
            <ul class="clean-list">
              <li>Betreuende Lehrkraft</li>
              <li>Zentrale Ansprechpartnerin</li>
              <li>Gemeinsame Entscheidungsfindung mit Felix Greis</li>
            </ul>
          </article>

          <article class="card">
            <h3>Frau Heinrich &amp; Schulsozialarbeit</h3>
            <p><strong>Weitere schulische Unterstützung</strong></p>
            <ul class="clean-list">
              <li><strong>Frau Heinrich:</strong> Unterstützung im schulischen Kontext und Verbindung zur Schülervertretung (SV)</li>
              <li><strong>Schulsozialarbeit:</strong> Zusätzliche Anlaufstelle bei persönlichen Problemen, Konflikten oder Gesprächsbedarf</li>
            </ul>
          </article>
        </div>
      </div>
    </section>

    <!-- Unterstützung außerhalb von Mosaic -->
    <section id="weitere-unterstuetzung">
      <div class="container">
        <div class="section-header">
          <h2>Unterstützung außerhalb von Mosaic</h2>
          <p>Mosaic steht im Austausch mit dem Angebot andersROOM in Siegen. Puzzles ist ein eigenes Angebot von andersROOM und nicht Teil des schulischen Mosaic-Treffens.</p>
        </div>

        <div class="grid-2">
          <article class="card">
            <h3>andersROOM</h3>
            <p>
              andersROOM in Siegen ist eine Anlaufstelle und ein Unterstützungsangebot für queere Menschen.
            </p>
            <p style="margin: 0;">
              <strong>Ansprechpartner:</strong> Björn Phillip Trapp<br>
              <strong>E-Mail:</strong> <a href="mailto:beratung@andersroom.de">beratung@andersroom.de</a>
            </p>
          </article>

          <article class="card">
            <h3>Puzzles (Jugendtreff von andersROOM)</h3>
            <p>
              Puzzles ist der Jugendtreff von andersROOM – ein eigenständiges Angebot außerhalb des schulischen Mosaic-Treffens.
            </p>
            <p style="margin: 0;">
              <strong>Öffnungszeiten:</strong><br>
              Dienstag: 16:00–20:00 Uhr<br>
              Mittwoch: 16:00–20:00 Uhr<br>
              Freitag: 16:00–20:00 Uhr
            </p>
          </article>
        </div>
      </div>
    </section>

    <!-- Kontakt -->
    <section id="kontakt">
      <div class="container">
        <div class="section-header">
          <h2>Kontakt</h2>
          <p>Wenn du Fragen hast, Unterstützung suchst oder ein Gespräch möchtest, kannst du dich melden.</p>
        </div>

        <div class="grid-2">
          <article class="card">
            <h3>Kontaktwege zur Projektleitung</h3>
            <p>
              <strong>Offizielle Mosaic-E-Mail:</strong><br>
              <a href="mailto:mosaic.beratung@icloud.com">mosaic.beratung@icloud.com</a>
            </p>
            <p>
              <strong>Weitere Projektkontaktadresse:</strong><br>
              <a href="mailto:team.greis@icloud.com">team.greis@icloud.com</a>
            </p>
            <p style="margin: 0; color: var(--text-soft); font-size: 0.92rem;">
              Bitte schicke keine vertraulichen Krisen- oder Beratungsdetails über unverschlüsselte öffentliche Formulare.
            </p>
          </article>

          <article class="card">
            <h3>Persönliche Gespräche an der Schule</h3>
            <p>
              Du kannst dich bei Fragen, Problemen oder Gesprächsbedarf an <strong>Felix Greis</strong>,
              <strong>Frau Barth</strong> oder die <strong>Schulsozialarbeit</strong> wenden – oder montags in der
              zweiten Pause in <strong>Raum 106</strong> vorbeischauen.
            </p>
            <p style="margin: 0;">
              Du entscheidest selbst, an wen du dich wendest und wie viel du erzählen möchtest.
            </p>
          </article>
        </div>
      </div>
    </section>

    <!-- Zentrale Botschaften -->
    <section aria-label="Zentrale Botschaften">
      <div class="container">
        <div class="messages-strip">
          <span class="message-chip">Mosaic ist für alle da.</span>
          <span class="message-chip">Du musst dich nicht erklären.</span>
          <span class="message-chip">Du entscheidest selbst, was du erzählen möchtest.</span>
          <span class="message-chip">Respekt, Zusammenhalt und Vielfalt gehören zusammen.</span>
          <span class="message-chip">Du darfst hier du selbst sein.</span>
          <span class="message-chip">Schön, dass du da bist!</span>
        </div>
      </div>
    </section>
  </main>

  <footer class="site-footer">
    <div class="container">
      <div>
        <strong>Mosaic</strong> – Schülergeführtes Safe-Space-Projekt an der Carl-Krämer-Realschule Hilchenbach.
      </div>
      <div style="margin-top: 6px;">
        <strong>Impressum &amp; Datenschutz:</strong> Rechtliche Angaben, verantwortliche Stellen, offizielle Schuladresse,
        freigegebene Kontaktdaten sowie Bilder/Logos sind noch mit den zuständigen schulischen Verantwortlichen abzustimmen und zu ergänzen.
      </div>
      <div class="footer-links">
        <a href="#ueber-mosaic">Über Mosaic</a>
        <a href="#regeln">Raumregeln</a>
        <a href="#kontakt">Kontakt</a>
        <a href="#impressum-hinweis">Impressum &amp; Datenschutz (in Vorbereitung)</a>
        <a href="admin.php">Team-Admin</a>
      </div>
      <div id="impressum-hinweis" style="margin-top: 12px; color: var(--text-soft);">
        Hinweis zu Datenschutz und Impressum: Diese Website sammelt keine unnötigen personenbezogenen Daten,
        setzt keine Besucher-Registrierung voraus und verwendet kein externes Tracking. Offizielle Impressums- und
        Datenschutztexte werden vor endgültiger Freigabe ergänzt.
      </div>
    </div>
  </footer>
</body>
</html>