<?php
if (empty($in)) { http_response_code(403); exit; }
ensurePromosTable();
try { $promos = db()->query('SELECT * FROM promos ORDER BY id DESC')->fetchAll(); }
catch (Throwable $e) { $promos = []; }
$editPromoId = (int)($_GET['edit_promo'] ?? 0);
$editPromo = null;
foreach ($promos as $pr) if ((int)$pr['id'] === $editPromoId) $editPromo = $pr;
$pv = ($err && in_array($_POST['action'] ?? '', ['promo_add', 'promo_update'], true))
    ? ['code' => $_POST['promo_code'] ?? '', 'discount_type' => $_POST['promo_type'] ?? 'percent', 'discount_value' => (int)($_POST['promo_value'] ?? 10),
       'min_subtotal' => (int)($_POST['promo_min'] ?? 0), 'max_discount' => (int)($_POST['promo_max'] ?? 0),
       'expires_at' => $_POST['promo_exp'] ?? '', 'is_active' => isset($_POST['promo_active']) ? 1 : 0]
    : ($editPromo ?: ['code' => '', 'discount_type' => 'percent', 'discount_value' => 10, 'min_subtotal' => 20000, 'max_discount' => 25000, 'expires_at' => '', 'is_active' => 1]);
?>
  <form method="post" action="index.php?tab=promos" class="card card-body mb-4">
    <input type="hidden" name="tab" value="promos">
    <input type="hidden" name="action" value="<?= $editPromo ? 'promo_update' : 'promo_add' ?>">
    <?php if ($editPromo): ?><input type="hidden" name="id" value="<?= (int)$editPromo['id'] ?>"><?php endif; ?>
    <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>">
    <h2 class="h6 mb-3"><?= $editPromo ? 'Edit kode promo' : 'Tambah kode promo baru' ?></h2>
    <div class="row g-3 align-items-end">
      <div class="col-md-3"><label class="form-label" for="promo_code">Kode Promo</label>
        <input id="promo_code" name="promo_code" class="form-control text-uppercase" maxlength="30" placeholder="NONTON10" value="<?= $h($pv['code']) ?>" required></div>
      <div class="col-md-3"><label class="form-label" for="promo_type">Jenis Diskon</label>
        <select id="promo_type" name="promo_type" class="form-select">
          <option value="percent"<?= $pv['discount_type'] === 'percent' ? ' selected' : '' ?>>Persen (%)</option>
          <option value="fixed"<?= $pv['discount_type'] === 'fixed' ? ' selected' : '' ?>>Nominal (Rp)</option>
        </select></div>
      <div class="col-md-2"><label class="form-label" for="promo_value">Nilai</label>
        <input id="promo_value" name="promo_value" type="number" min="1" class="form-control" value="<?= (int)$pv['discount_value'] ?>" required></div>
      <div class="col-md-2"><label class="form-label" for="promo_min">Min. Belanja (Rp)</label>
        <input id="promo_min" name="promo_min" type="number" min="0" class="form-control" value="<?= (int)$pv['min_subtotal'] ?>"></div>
      <div class="col-md-2"><label class="form-label" for="promo_max">Maks. Diskon (Rp)</label>
        <input id="promo_max" name="promo_max" type="number" min="0" class="form-control" value="<?= (int)$pv['max_discount'] ?>"></div>
      <div class="col-md-4"><label class="form-label" for="promo_exp">Berlaku Sampai <small class="text-body-secondary">(opsional)</small></label>
        <input id="promo_exp" name="promo_exp" type="date" class="form-control" value="<?= $h($pv['expires_at'] ?? '') ?>"></div>
      <div class="col-md-4"><div class="form-check form-switch mb-2">
        <input class="form-check-input" type="checkbox" role="switch" id="promo_active" name="promo_active" value="1"<?= $pv['is_active'] ? ' checked' : '' ?>>
        <label class="form-check-label" for="promo_active">Aktif dipakai di pembayaran</label></div></div>
      <div class="col-12 d-flex gap-2">
        <button class="btn btn-warning rounded-pill px-4"><?= $editPromo ? 'Simpan perubahan' : 'Tambah promo' ?></button>
        <?php if ($editPromo): ?><a href="index.php?tab=promos" class="btn btn-outline-light rounded-pill px-4">Batal</a><?php endif; ?>
      </div>
    </div>
  </form>
  <div class="table-responsive">
    <table class="table table-dark table-striped align-middle">
      <thead><tr><th>Kode</th><th>Diskon</th><th>Min. Belanja</th><th>Maks. Diskon</th><th>Kedaluwarsa</th><th>Status</th><th class="text-end">Aksi</th></tr></thead>
      <tbody>
      <?php foreach ($promos as $pr): ?>
        <tr>
          <td class="fw-bold text-warning"><?= $h($pr['code']) ?></td>
          <td class="small"><?= $pr['discount_type'] === 'percent' ? (int)$pr['discount_value'] . '%' : 'Rp ' . number_format((int)$pr['discount_value'], 0, ',', '.') ?></td>
          <td class="small">Rp <?= number_format((int)$pr['min_subtotal'], 0, ',', '.') ?></td>
          <td class="small"><?= (int)$pr['max_discount'] > 0 ? 'Rp ' . number_format((int)$pr['max_discount'], 0, ',', '.') : 'Tanpa batas' ?></td>
          <td class="small text-nowrap"><?= !empty($pr['expires_at']) ? $h(date('d/m/Y', strtotime($pr['expires_at']))) : 'Selamanya' ?></td>
          <td class="small"><span class="badge rounded-pill <?= $pr['is_active'] ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $pr['is_active'] ? 'Aktif' : 'Nonaktif' ?></span></td>
          <td class="text-nowrap text-end">
            <form method="post" action="index.php?tab=promos" class="d-inline">
              <input type="hidden" name="tab" value="promos">
              <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>">
              <input type="hidden" name="id" value="<?= (int)$pr['id'] ?>">
              <a href="?tab=promos&amp;edit_promo=<?= (int)$pr['id'] ?>" class="btn btn-sm btn-outline-warning rounded-pill">Edit</a>
              <button name="action" value="promo_toggle" class="btn btn-sm btn-outline-light rounded-pill"><?= $pr['is_active'] ? 'Nonaktifkan' : 'Aktifkan' ?></button>
              <button name="action" value="promo_delete" class="btn btn-sm btn-outline-danger rounded-pill" data-confirm="<?= $h('Hapus kode promo ' . $pr['code'] . '?') ?>" onclick="return confirm(this.dataset.confirm)">Hapus</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$promos): ?><tr><td colspan="7" class="text-center text-body-secondary">Belum ada kode promo.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
