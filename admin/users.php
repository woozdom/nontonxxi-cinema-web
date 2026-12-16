<?php
if (empty($in)) { http_response_code(403); exit; }
try {
  $allUsers = db()->query(
    'SELECT u.id, u.name, u.email, u.google_id, u.is_verified, u.created_at,
            (SELECT COUNT(*) FROM orders o WHERE o.user_id = u.id) AS order_cnt
     FROM users u
     ORDER BY u.id DESC'
  )->fetchAll();
} catch (Throwable $e) {
  $allUsers = [];
}
$verCnt = 0; $gooCnt = 0;
foreach ($allUsers as $uu) {
  if ((int)$uu['is_verified'] === 1) $verCnt++;
  if (!empty($uu['google_id'])) $gooCnt++;
}
?>
  <div class="row g-3 mb-4">
    <div class="col-4"><div class="stat-card" style="min-height:110px"><div class="stat-label">Total Akun</div><div class="stat-val"><?= count($allUsers) ?></div></div></div>
    <div class="col-4"><div class="stat-card" style="min-height:110px"><div class="stat-label">Terverifikasi</div><div class="stat-val"><?= $verCnt ?></div></div></div>
    <div class="col-4"><div class="stat-card" style="min-height:110px"><div class="stat-label">Akun Google</div><div class="stat-val"><?= $gooCnt ?></div></div></div>
  </div>
  <div class="table-responsive">
    <table class="table table-dark table-striped align-middle">
      <thead>
        <tr>
          <th>Nama</th>
          <th>Email</th>
          <th>Status &amp; Metode</th>
          <th class="text-center">Transaksi</th>
          <th>Terdaftar</th>
          <th class="text-end">Aksi</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($allUsers as $uu): ?>
        <tr>
          <td class="small fw-semibold"><?= $h($uu['name']) ?></td>
          <td class="small"><?= $h($uu['email']) ?></td>
          <td class="small text-nowrap">
            <span class="badge rounded-pill <?= (int)$uu['is_verified'] === 1 ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= (int)$uu['is_verified'] === 1 ? 'Terverifikasi' : 'Belum OTP' ?></span>
            <?php if (!empty($uu['google_id'])): ?><span class="badge rounded-pill text-bg-warning ms-1"><i class="bi bi-google me-1"></i>Google</span><?php endif; ?>
          </td>
          <td class="small text-center"><?= (int)$uu['order_cnt'] ?></td>
          <td class="small text-nowrap"><?= $h(date('d/m/Y H:i', strtotime($uu['created_at']))) ?></td>
          <td class="text-nowrap text-end">
            <form method="post" action="index.php?tab=users" class="d-inline">
              <input type="hidden" name="tab" value="users">
              <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>">
              <input type="hidden" name="id" value="<?= (int)$uu['id'] ?>">
              <button name="action" value="user_delete" class="btn btn-sm btn-outline-danger rounded-pill" data-confirm="<?= $h('Hapus akun ' . $uu['name'] . ' (' . $uu['email'] . ')?') ?>" onclick="return confirm(this.dataset.confirm)">Hapus</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$allUsers): ?><tr><td colspan="6" class="text-center text-body-secondary">Belum ada pengguna terdaftar.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
