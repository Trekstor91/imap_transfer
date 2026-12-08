<?php
declare(strict_types=1);

$id = (int)($_GET['id'] ?? 0);
$job = Db::one('SELECT * FROM {jobs} WHERE id = ?', [$id]);
if (!$job) {
    flash('Job nicht gefunden.', 'err');
    redirect('jobs');
}

page_header('Job #' . $id, 'jobs');
?>
<h1>Transfer #<?= $id ?></h1>
<div class="card" id="job" data-id="<?= $id ?>" data-live="<?= isset($_GET['live']) ? '1' : '0' ?>">
  <p><strong>Von:</strong> <?= h($job['src_label']) ?><br><strong>Nach:</strong> <?= h($job['dst_label']) ?>
    <?php if ($job['notify_email']): ?><br><strong>Benachrichtigung:</strong> <?= h($job['notify_email']) ?><?php endif; ?></p>

  <div class="row-between">
    <span class="status" id="j-status">…</span>
    <span id="j-mode" class="muted"></span>
  </div>
  <div class="bar big"><div id="j-bar" style="width:0"></div><span id="j-pct">0 %</span></div>
  <p class="stats" id="j-stats"></p>
  <p class="muted" id="j-current"></p>
  <p id="j-message"></p>

  <p class="actions">
    <button class="btn primary hidden" id="b-live">Live fortsetzen</button>
    <button class="btn hidden" id="b-bg">In den Hintergrund verschieben</button>
    <button class="btn danger hidden" id="b-cancel">Abbrechen</button>
  </p>
  <p class="small muted hidden" id="j-bginfo">Dieser Job läuft über den Cronjob im Hintergrund weiter. Das Fenster kann geschlossen werden.</p>
</div>

<div class="card">
  <h2>Ordner</h2>
  <table class="tbl">
    <thead><tr><th>Ordner</th><th>Status</th><th class="num">Gesamt</th><th class="num">Kopiert</th><th class="num">Übersprungen</th><th class="num">Fehler</th></tr></thead>
    <tbody id="j-folders"></tbody>
  </table>
</div>

<div class="card">
  <h2>Protokoll</h2>
  <div class="log" id="j-log"></div>
</div>
<?php page_footer(['app.js', 'job.js']);
