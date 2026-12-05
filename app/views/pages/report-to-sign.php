<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <?php // The browser offers the title as the PDF's file name. ?>
  <title>Community Service Report - <?= e($owner['name']) ?> - <?= e($report['title']) ?></title>
  <link rel="icon" type="image/png" href="assets/favicon.png" />
  <link rel="stylesheet" href="report-to-sign.css" />
</head>
<body>
<?php
  $word = fn($n) => $n . ' ' . ($n == 1 ? 'hour' : 'hours');
  $isImage = fn($f) => str_starts_with($f['mimetype'], 'image/');
  $photos = fn($section) => array_values(array_filter($report['evidence'], fn($f) => $f['section'] === $section && $isImage($f)));
  $files = fn($section) => array_values(array_filter($report['evidence'], fn($f) => $f['section'] === $section && !$isImage($f)));
?>
  <div class="bar">
    <a href="/service-hours">Back to Service Hours</a>
    <button type="button" id="print-btn">Save as PDF or print</button>
  </div>
  <main class="paper">
    <header class="head">
      <img src="assets/kpis-logo.png" alt="" />
      <div><h1>Community Service Project Report</h1><p>KPIS International School</p></div>
      <div class="status status-<?= e($report['status']) ?>">
        <b><?= e($statusLabel) ?>: <?= e($word($report['hours'])) ?></b>
        <?php if ($report['status'] !== 'pending' && $reviewedOn): ?>by <?= e($reviewer) ?><br /><?= e($reviewedOn) ?><?php endif ?>
      </div>
    </header>

    <table class="facts">
      <tr>
        <td><span>Student</span><b><?= e($owner['name']) ?></b></td>
        <td><span>Email</span><b><?= e($owner['email']) ?></b></td>
        <td><span>Grade when done</span><b><?= e($report['grade'] ? "Grade {$report['grade']}" : '-') ?></b></td>
      </tr>
      <tr>
        <td><span>Project title</span><b><?= e($report['title']) ?></b></td>
        <td><span>Club or organization</span><b><?= e(($report['clubName'] ?: $report['organization']) ?: 'Own project') ?></b></td>
        <td><span>Project date</span><b><?= e($dates) ?></b></td>
      </tr>
    </table>

    <?php if ($report['sdgs']): ?>
    <h2>Causes (UN goals)</h2>
    <div class="causes"><?php foreach ($report['sdgs'] as $g): if ($g['url']): ?><img src="<?= e($g['url']) ?>" alt="" /><?php endif; endforeach ?><span><?= e(implode(', ', array_column($report['sdgs'], 'name'))) ?></span></div>
    <?php endif ?>

    <?php foreach ([
      ['What is the need in the community?', $report['need']],
      ['Investigation summary', $report['planned'] ? $report['investigationSummary'] : ''],
      ['Investigation evidence', $report['planned'] ? $report['investigationEvidence'] : ''],
      ['Planning summary', $report['planned'] ? $report['planningSummary'] : ''],
    ] as [$title, $body]): if ($body): ?><h2><?= e($title) ?></h2><p class="text"><?= e($body) ?></p><?php endif; endforeach ?>
    <?= $include('partials/report-evidence', ['title' => 'Planning evidence', 'photos' => $photos('planning'), 'files' => $files('planning'), 'links' => []]) ?>

    <h2>What they did</h2><p class="text"><?= e($report['actionSummary']) ?></p>
    <?= $include('partials/report-evidence', ['title' => 'Evidence', 'photos' => $photos('action'), 'files' => $files('action'), 'links' => $report['links']]) ?>

    <h2>Reflection</h2><p class="text"><?= e($report['reflection']) ?></p>

    <div class="keep">
      <h2>Hours by task</h2>
      <table class="tasks">
        <?php foreach ($report['tasks'] as $t): ?><tr><td><?= e($t['task']) ?></td><td><?= e($word($t['hours'])) ?></td></tr><?php endforeach ?>
        <tr><td>Total</td><td><?= e($word($report['hours'])) ?></td></tr>
      </table>
    </div>

    <?php // Kept together, so the signature is never alone on its own sheet. ?>
    <div class="keep">
    <?php if ($report['advisorName']): ?><h2>Advisor</h2><p class="text"><?= e(implode(' - ', array_filter([$report['advisorName'], $report['advisorContact']]))) ?></p><?php endif ?>
    <?php if ($report['note'] && $report['status'] !== 'pending'): ?><h2>Feedback from the <?= e($reviewer) ?></h2><p class="text"><?= e($report['note']) ?></p><?php endif ?>

    <section class="sign">
      <h2>Signature</h2>
      <p><?= e($report['status'] === 'rejected' ? "I have reviewed this report by {$owner['name']}. The hours were not approved." : "I have reviewed this report by {$owner['name']} and confirm the hours above.") ?></p>
      <div class="sign-row">
        <b>Community Service Coordinator</b>
        <div class="line">Signature</div>
        <div class="line">Date</div>
      </div>
    </section>
    </div>
  </main>
  <script src="report-to-sign.js"></script>
</body>
</html>
