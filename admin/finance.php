<?php
if (empty($in)) { http_response_code(403); exit; }
[$fWhere, $fParams, $fBaseWhere, $fBaseParams, $fRange, $fStatus, $fType, $fQ] = $buildFinanceQuery();
$ticketSum = $foodSum = $ticketCnt = $foodCnt = 0;
try {
    ensureOrdersStatusColumn();
    $fSt = db()->prepare("SELECT * FROM orders{$fWhere} ORDER BY id DESC LIMIT 500");
    $fSt->execute($fParams);
    $orders = $fSt->fetchAll();
    // Satu query SQL untuk total terpisah (Tiket vs Foodies) yang akurat dari seluruh transaksi yang cocok.
    $aggSt = db()->prepare(
        "SELECT
            COALESCE(SUM(CASE WHEN order_type = 'ticket' THEN 1 ELSE 0 END), 0) AS ticket_cnt,
            COALESCE(SUM(CASE WHEN order_type = 'ticket' AND payment_status = 'paid' THEN total ELSE 0 END), 0) AS ticket_sum,
            COALESCE(SUM(CASE WHEN order_type <> 'ticket' THEN 1 ELSE 0 END), 0) AS food_cnt,
            COALESCE(SUM(CASE WHEN order_type <> 'ticket' AND payment_status = 'paid' THEN total ELSE 0 END), 0) AS food_sum
         FROM orders{$fBaseWhere}"
    );
    $aggSt->execute($fBaseParams);
    $agg = $aggSt->fetch() ?: [];
    $ticketCnt = (int)($agg['ticket_cnt'] ?? 0);
    $ticketSum = (int)($agg['ticket_sum'] ?? 0);
    $foodCnt   = (int)($agg['food_cnt'] ?? 0);
    $foodSum   = (int)($agg['food_sum'] ?? 0);
} catch (Throwable $e) {
    $orders = [];
    echo '<div class="alert alert-danger">Tabel orders belum siap. Import ulang db/schema.sql lewat phpMyAdmin.</div>';
}
$allCnt    = $ticketCnt + $foodCnt;
$allSum    = $ticketSum + $foodSum;
$totalRows = $fType === 'ticket' ? $ticketCnt : ($fType === 'food' ? $foodCnt : $allCnt);
$sum       = $fType === 'ticket' ? $ticketSum : ($fType === 'food' ? $foodSum : $allSum);
$finUrl    = fn(array $ov = []) => 'index.php?' . http_build_query(array_merge([
    'tab' => 'finance', 'f_range' => $fRange, 'f_status' => $fStatus, 'f_type' => $fType, 'f_q' => $fQ,
], $ov));
$csvUrl    = $finUrl(['export' => 'csv']);
$sumLabel  = $fType === 'ticket' ? 'Total Pendapatan Tiket Film (Lunas)' : ($fType === 'food' ? 'Total Pendapatan Foodies (Lunas)' : 'Total Pendapatan (Lunas)');
?>
    <div class="row g-3 mb-3">
      <div class="col-md-4">
        <a href="<?= $h($finUrl(['f_type' => 'all'])) ?>" class="text-decoration-none d-block stat-card<?= $fType === 'all' ? ' border-warning' : '' ?>">
          <div class="stat-label d-flex justify-content-between"><span>Total Pendapatan (Lunas)</span><span><?= $allCnt ?> trx</span></div>
          <div class="stat-val"><?= $rp($allSum) ?></div>
        </a>
      </div>
      <div class="col-md-4">
        <a href="<?= $h($finUrl(['f_type' => 'ticket'])) ?>" class="text-decoration-none d-block stat-card<?= $fType === 'ticket' ? ' border-warning' : '' ?>">
          <div class="stat-label d-flex justify-content-between"><span><i class="bi bi-ticket-perforated-fill text-warning me-1"></i>Tiket Film (Lunas)</span><span><?= $ticketCnt ?> trx</span></div>
          <div class="stat-val"><?= $rp($ticketSum) ?></div>
        </a>
      </div>
      <div class="col-md-4">
        <a href="<?= $h($finUrl(['f_type' => 'food'])) ?>" class="text-decoration-none d-block stat-card<?= $fType === 'food' ? ' border-warning' : '' ?>">
          <div class="stat-label d-flex justify-content-between"><span><i class="bi bi-cup-straw text-info me-1"></i>Foodies / Makanan (Lunas)</span><span><?= $foodCnt ?> trx</span></div>
          <div class="stat-val"><?= $rp($foodSum) ?></div>
        </a>
      </div>
    </div>

    <form method="get" action="index.php" class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 no-print">
      <input type="hidden" name="tab" value="finance">
      <input type="hidden" name="f_range" value="<?= $h($fRange) ?>">
      <input type="hidden" name="f_type" value="<?= $h($fType) ?>">
      <div class="d-flex flex-wrap gap-2">
        <div class="btn-group btn-group-sm" role="group" aria-label="Filter tipe transaksi">
          <?php foreach (['all' => 'Semua', 'ticket' => 'Tiket Film', 'food' => 'Foodies'] as $tk => $tl): ?>
            <a href="<?= $h($finUrl(['f_type' => $tk])) ?>" class="btn <?= $fType === $tk ? 'btn-warning fw-semibold' : 'btn-outline-secondary text-light' ?>"><?= $tl ?></a>
          <?php endforeach; ?>
        </div>
        <div class="btn-group btn-group-sm" role="group" aria-label="Filter rentang waktu">
          <?php foreach (['all' => 'Semua', 'today' => 'Hari Ini', '7d' => '7 Hari', '30d' => '30 Hari'] as $rk => $rl): ?>
            <a href="<?= $h($finUrl(['f_range' => $rk])) ?>" class="btn <?= $fRange === $rk ? 'btn-warning fw-semibold' : 'btn-outline-secondary text-light' ?>"><?= $rl ?></a>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="d-flex flex-wrap gap-2">
        <select name="f_status" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
          <option value="all"<?= $fStatus === 'all' ? ' selected' : '' ?>>Semua Status</option>
          <option value="paid"<?= $fStatus === 'paid' ? ' selected' : '' ?>>Lunas</option>
          <option value="pending"<?= $fStatus === 'pending' ? ' selected' : '' ?>>Pending</option>
        </select>
        <input name="f_q" type="search" class="form-control form-control-sm" style="width:200px" placeholder="Cari kode / lokasi..." value="<?= $h($fQ) ?>">
        <button class="btn btn-outline-warning btn-sm rounded-pill px-3" type="submit">Cari</button>
      </div>
    </form>

    <div class="admin-panel">
      <div class="table-responsive">
        <table class="table align-middle">
          <thead><tr><th>Tanggal</th><th>Kode</th><th>Lokasi</th><th>Metode</th><th>Pesanan</th><th>Status</th><th class="text-end">Total</th><th class="text-end no-print">Invoice</th></tr></thead>
          <tbody>
          <?php foreach ($orders as $o):
            $paidRow  = ($o['payment_status'] ?? 'paid') === 'paid';
            $isTktRow = ($o['order_type'] ?? 'food') === 'ticket';
            $isRedRow = !empty($o['redeemed_at']);
          ?>
            <tr>
              <td class="small text-nowrap"><?= $h(date('d/m/Y H:i', strtotime($o['created_at']))) ?></td>
              <td class="small text-nowrap">
                <div class="fw-semibold"><?= $h($o['order_code']) ?></div>
                <span class="badge rounded-pill <?= $isTktRow ? 'text-bg-warning text-dark' : 'text-bg-info text-dark' ?>" style="font-size:.64rem"><?= $isTktRow ? 'Tiket' : 'Foodies' ?></span>
              </td>
              <td class="small"><?= $h($o['cafe_name']) ?></td>
              <td class="small"><?= $h($o['method']) ?></td>
              <td class="small"><?= $h($o['items_text']) ?></td>
              <td class="small text-nowrap">
                <span class="badge rounded-pill <?= $paidRow ? 'text-bg-success' : 'text-bg-warning' ?>"><?= $paidRow ? 'Lunas' : 'Pending' ?></span>
                <?php if ($paidRow): ?>
                  <span class="badge rounded-pill <?= $isRedRow ? 'text-bg-info' : 'text-bg-secondary' ?> ms-1"<?= $isRedRow ? ' title="Check-in: ' . $h(date('d/m/Y H:i', strtotime((string)$o['redeemed_at']))) . ' WIB"' : '' ?>><?= $isRedRow ? ($isTktRow ? 'Sudah Check-In' : 'Sudah Diambil') : ($isTktRow ? 'Belum Check-In' : 'Belum Diambil') ?></span>
                <?php endif; ?>
              </td>
              <td class="text-end text-nowrap"><?= $rp($o['total']) ?></td>
              <td class="text-end text-nowrap no-print">
                <a href="../cek-tiket.php?code=<?= urlencode((string)$o['order_code']) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-warning rounded-pill">Lihat Invoice</a>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$orders): ?><tr><td colspan="8" class="text-center text-body-secondary py-5">Belum ada catatan keuangan untuk filter ini.</td></tr><?php endif; ?>
          </tbody>
          <?php if ($orders): ?>
          <tfoot><tr class="fw-bold"><td colspan="6" class="text-end"><?= $sumLabel ?></td><td class="text-end text-nowrap"><?= $rp($sum) ?></td><td class="no-print"></td></tr></tfoot>
          <?php endif; ?>
        </table>
      </div>
    </div>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3 no-print">
      <small class="text-body-secondary"><?= $totalRows > 500 ? "Menampilkan 500 transaksi terbaru dari {$totalRows} transaksi (Total &amp; Export CSV mencakup semua)." : "Total {$totalRows} transaksi." ?></small>
      <div class="d-flex flex-wrap gap-2">
        <a href="<?= $h($csvUrl) ?>" class="btn btn-outline-success rounded-pill px-4 fw-semibold"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Export CSV / Excel</a>
        <button type="button" class="btn btn-warning rounded-pill px-4 fw-semibold" onclick="window.print()"><i class="bi bi-printer me-1"></i>Cetak Laporan</button>
      </div>
    </div>
