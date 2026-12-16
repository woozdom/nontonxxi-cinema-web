<?php
if (empty($in)) { http_response_code(403); exit; }
try {
    ensureOrdersStatusColumn();
    $foodTotal   = (int)db()->query("SELECT COALESCE(SUM(total), 0) FROM orders WHERE order_type = 'food' AND payment_status = 'paid'")->fetchColumn();
    $ticketTotal = (int)db()->query("SELECT COALESCE(SUM(total), 0) FROM orders WHERE order_type = 'ticket' AND payment_status = 'paid'")->fetchColumn();
    $daily       = db()->query("SELECT DATE(created_at) AS d, SUM(total) AS s FROM orders WHERE payment_status = 'paid' AND created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) GROUP BY DATE(created_at)")->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (Throwable $e) {
    $foodTotal = $ticketTotal = 0; $daily = [];
    echo '<div class="alert alert-danger">Tabel orders belum siap. Import ulang db/schema.sql lewat phpMyAdmin.</div>';
}
try {
    $filmTotal = (int)db()->query("SELECT COUNT(*) FROM films WHERE status = 'now_playing' AND is_active")->fetchColumn();
} catch (PDOException $e) {
    $filmTotal = null;
}
$allTotal = $foodTotal + $ticketTotal;
$days = [];
for ($k = 6; $k >= 0; $k--) {
    $dt = new DateTime("-$k days");
    $key = $dt->format('Y-m-d');
    $days[] = ['label' => $dt->format('d/m'), 'val' => (int)($daily[$key] ?? 0)];
}
$maxDay = max(1, ...array_column($days, 'val'));
?>
    <div class="row g-3 mb-4">
      <div class="col-6 col-xl-3"><div class="stat-card"><div class="stat-label">Total Pendapatan</div><div class="stat-val"><?= $rp($foodTotal + $ticketTotal) ?></div></div></div>
      <div class="col-6 col-xl-3"><div class="stat-card"><div class="stat-label">Total Penjualan Tiket</div><div class="stat-val"><?= $rp($ticketTotal) ?></div></div></div>
      <div class="col-6 col-xl-3"><div class="stat-card"><div class="stat-label">Total Penjualan Makanan</div><div class="stat-val"><?= $rp($foodTotal) ?></div></div></div>
      <div class="col-6 col-xl-3">
        <div class="stat-card">
          <div class="stat-label">Jumlah Film Sedang Tayang</div>
          <div class="stat-val"><?= $filmTotal ?? '-' ?></div>
        </div>
      </div>
    </div>

    <h2 class="h5 fw-bold text-white mb-3">Grafik Pendapatan</h2>
    <div class="admin-panel">
      <?php if ($allTotal === 0): ?>
        <p class="text-center text-body-secondary my-5">Belum ada transaksi pendapatan dalam 7 hari terakhir.</p>
      <?php else: ?>
        <div class="rev-chart" aria-label="Grafik pendapatan 7 hari terakhir">
          <?php foreach ($days as $d): $pct = $d['val'] ? max(6, round($d['val'] / $maxDay * 100)) : 2; ?>
            <div class="rev-col">
              <span class="rev-amt"><?= $d['val'] ? 'Rp' . number_format($d['val'] / 1000, 0, ',', '.') . 'rb' : '' ?></span>
              <div class="rev-bar" style="height: <?= $pct ?>%" title="<?= $h($d['label'] . ': ' . $rp($d['val'])) ?>"></div>
              <span class="rev-day"><?= $h($d['label']) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
