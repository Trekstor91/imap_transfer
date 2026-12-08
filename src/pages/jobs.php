<?php
declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete'])) {
    csrf_check();
    $id = (int)$_POST['delete'];
    $j = Db::one('SELECT status FROM {jobs} WHERE id = ?', [$id]);
    if ($j && !in_array($j['status'], ['pending', 'running'], true)) {
        Db::q('DELETE s FROM {job_seen} s JOIN {job_folders} f ON f.id = s.folder_id WHERE f.job_id = ?', [$id]);
        Db::q('DELETE FROM {job_folders} WHERE job_id = ?', [$id]);
        Db::q('DELETE FROM {job_log} WHERE job_id = ?', [$id]);
        Db::q('DELETE FROM {jobs} WHERE id = ?', [$id]);
        flash("Job #$id gelöscht.");
    } else {
        flash('Laufende Jobs müssen zuerst abgebrochen werden.', 'err');
    }
    redirect('jobs');
}

$jobs = Db::all('SELECT j.*, u.email AS user_email FROM {jobs} j LEFT JOIN {users} u ON u.id = j.user_id ORDER BY j.id DESC LIMIT 200');
$statusLabel = ['pending' => 'Wartet', 'running' => 'Läuft', 'done' => 'Fertig', 'failed' => 'Fehlgeschlagen', 'cancelled' => 'Abgebrochen'];

page_header('Jobs', 'jobs');
?>
<h1>Jobs</h1>
<div class="card">
<?php if (!$jobs): ?>
  <p class="muted">Noch keine Transfers. <a href="<?= url('transfer') ?>">Neuen Transfer starten</a></p>
<?php else: ?>
  <table class="tbl">
    <thead><tr><th>#</th><th>Von → Nach</th><th>Status</th><th>Fortschritt</th><th>Modus</th><th>Erstellt</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($jobs as $j):
        $proc = $j['done_msgs'] + $j['skipped_msgs'] + $j['error_msgs'];
        $pct = $j['status'] === 'done' ? 100 : ($j['total_msgs'] > 0 ? min(100, round($proc / $j['total_msgs'] * 100)) : 0); ?>
      <tr>
        <td><a href="<?= url('job', ['id' => $j['id']]) ?>"><?= (int)$j['id'] ?></a></td>
        <td><a href="<?= url('job', ['id' => $j['id']]) ?>"><?= h($j['src_label']) ?></a><br><span class="muted">→ <?= h($j['dst_label']) ?></span></td>
        <td><span class="status s-<?= h($j['status']) ?>"><?= h($statusLabel[$j['status']] ?? $j['status']) ?></span></td>
        <td><div class="bar small"><div style="width:<?= $pct ?>%"></div></div><span class="small"><?= $pct ?> % · <?= (int)$j['done_msgs'] ?> kopiert</span></td>
        <td><?= $j['mode'] === 'live' ? 'Live' : 'Hintergrund' ?></td>
        <td class="small"><?= fmt_time((int)$j['created_at']) ?><br><span class="muted"><?= h($j['user_email'] ?? '') ?></span></td>
        <td>
          <?php if (!in_array($j['status'], ['pending', 'running'], true)): ?>
          <form method="post" onsubmit="return confirm('Job #<?= (int)$j['id'] ?> inkl. Protokoll löschen?')">
            <?= csrf_field() ?><button class="btn small" name="delete" value="<?= (int)$j['id'] ?>">Löschen</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
</div>
<?php page_footer();
