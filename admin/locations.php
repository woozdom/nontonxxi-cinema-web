<?php
if (empty($in)) { http_response_code(403); exit; }
try {
    $cities  = db()->query('SELECT ci.*, COUNT(c.id) AS cafe_count FROM cities ci LEFT JOIN cafes c ON c.city_id = ci.id GROUP BY ci.id ORDER BY ci.id')->fetchAll();
    $cafes   = db()->query('SELECT c.*, ci.name AS city_name FROM cafes c JOIN cities ci ON ci.id = c.city_id ORDER BY ci.id, c.id')->fetchAll();
    $tickets = db()->query('SELECT t.*, c.name AS cafe_name FROM ticket_prices t JOIN cafes c ON c.id = t.cafe_id ORDER BY c.id, t.id')->fetchAll();
} catch (Throwable $e) {
    $cities = $cafes = $tickets = [];
    echo '<div class="alert alert-danger">Tabel kota, cafe, atau harga tiket belum siap. Import ulang db/schema.sql lewat phpMyAdmin.</div>';
}
$editCityId = (int)($_GET['edit_city'] ?? 0);
$editCity = null;
foreach ($cities as $c) if ((int)$c['id'] === $editCityId) $editCity = $c;
$cv = ($err && in_array($_POST['action'] ?? '', ['city_add', 'city_update'], true))
    ? ($_POST['city_name'] ?? '') : ($editCity['name'] ?? '');

$editCafeId = (int)($_GET['edit_cafe'] ?? 0);
$editCafe = null;
foreach ($cafes as $c) if ((int)$c['id'] === $editCafeId) $editCafe = $c;
$fv = ($err && in_array($_POST['action'] ?? '', ['cafe_add', 'cafe_update'], true))
    ? ['city_id' => (int)($_POST['city_id'] ?? 0), 'name' => $_POST['cafe_name'] ?? '', 'address' => $_POST['cafe_address'] ?? '',
       'phone' => $_POST['cafe_phone'] ?? '', 'hours' => $_POST['cafe_hours'] ?? '12:00 - 23:00', 'is_active' => isset($_POST['cafe_active']) ? 1 : 0]
    : ($editCafe ?: ['city_id' => (int)($cities[0]['id'] ?? 0), 'name' => '', 'address' => '', 'phone' => '', 'hours' => '12:00 - 23:00', 'is_active' => 1]);

$editTicketId = (int)($_GET['edit_ticket'] ?? 0);
$editTicket = null;
foreach ($tickets as $t) if ((int)$t['id'] === $editTicketId) $editTicket = $t;
$tv = ($err && in_array($_POST['action'] ?? '', ['ticket_add', 'ticket_update'], true))
    ? ['cafe_id' => (int)($_POST['ticket_cafe_id'] ?? 0), 'label' => $_POST['ticket_label'] ?? '', 'price' => $_POST['ticket_price'] ?? '']
    : ($editTicket ?: ['cafe_id' => (int)($cafes[0]['id'] ?? 0), 'label' => '', 'price' => '']);
?>
  <!-- Bagian 1: Kategori Kota -->
  <section class="mb-5">
    <h2 class="h5 mb-3">Kategori Kota</h2>
    <form method="post" action="index.php?tab=locations" class="card card-body mb-3">
      <input type="hidden" name="tab" value="locations">
      <input type="hidden" name="action" value="<?= $editCity ? 'city_update' : 'city_add' ?>">
      <?php if ($editCity): ?><input type="hidden" name="id" value="<?= (int)$editCity['id'] ?>"><?php endif; ?>
      <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>">
      <div class="row g-3 align-items-end">
        <div class="col-md-7"><label class="form-label" for="city_name"><?= $editCity ? 'Edit nama kota' : 'Tambah kategori kota' ?></label>
          <input id="city_name" name="city_name" class="form-control" maxlength="80" placeholder="Contoh: Surabaya, Malang, Sidoarjo" value="<?= $h($cv) ?>" required></div>
        <div class="col-md-5 d-flex gap-2">
          <button class="btn btn-warning rounded-pill px-4"><?= $editCity ? 'Simpan' : 'Tambah kota' ?></button>
          <?php if ($editCity): ?><a href="index.php?tab=locations" class="btn btn-outline-light rounded-pill px-4">Batal</a><?php endif; ?>
        </div>
      </div>
    </form>

    <div class="table-responsive">
      <table class="table align-middle">
        <thead><tr><th>Nama Kota</th><th class="text-end">Jumlah Cafe</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($cities as $ci): ?>
          <tr>
            <td><?= $h($ci['name']) ?></td>
            <td class="text-end"><?= (int)$ci['cafe_count'] ?></td>
            <td class="text-nowrap text-end">
              <form method="post" action="index.php?tab=locations" class="d-inline">
                <input type="hidden" name="tab" value="locations">
                <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>"><input type="hidden" name="id" value="<?= (int)$ci['id'] ?>">
                <a href="?tab=locations&amp;edit_city=<?= (int)$ci['id'] ?>" class="btn btn-sm btn-outline-warning rounded-pill">Edit</a>
                <button name="action" value="city_delete" class="btn btn-sm btn-outline-danger rounded-pill" onclick="return confirm('Hapus kota ini?')">Hapus</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$cities): ?><tr><td colspan="3" class="text-center text-body-secondary">Belum ada kategori kota.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>

  <!-- Bagian 2: Tempat Cafe -->
  <section class="mb-5">
    <h2 class="h5 mb-3">Tempat Cafe / Bioskop</h2>
    <form method="post" action="index.php?tab=locations" class="card card-body mb-3">
      <input type="hidden" name="tab" value="locations">
      <input type="hidden" name="action" value="<?= $editCafe ? 'cafe_update' : 'cafe_add' ?>">
      <?php if ($editCafe): ?><input type="hidden" name="id" value="<?= (int)$editCafe['id'] ?>"><?php endif; ?>
      <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>">
      <h3 class="h6 mb-3"><?= $editCafe ? 'Edit tempat cafe' : 'Tambah tempat cafe baru' ?></h3>
      <div class="row g-3 align-items-end">
        <div class="col-md-3"><label class="form-label" for="city_id">Kota</label>
          <select id="city_id" name="city_id" class="form-select" required>
            <?php foreach ($cities as $ci): ?>
              <option value="<?= (int)$ci['id'] ?>"<?= (int)$fv['city_id'] === (int)$ci['id'] ? ' selected' : '' ?>><?= $h($ci['name']) ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="col-md-5"><label class="form-label" for="cafe_name">Nama tempat cafe</label>
          <input id="cafe_name" name="cafe_name" class="form-control" maxlength="120" placeholder="Contoh: Tunjungan Plaza XXI" value="<?= $h($fv['name']) ?>" required></div>
        <div class="col-md-4"><label class="form-label" for="cafe_hours">Jam operasional</label>
          <input id="cafe_hours" name="cafe_hours" class="form-control" maxlength="40" placeholder="12:00 - 23:00" value="<?= $h($fv['hours']) ?>" required></div>
        <div class="col-md-5"><label class="form-label" for="cafe_address">Alamat</label>
          <input id="cafe_address" name="cafe_address" class="form-control" maxlength="200" placeholder="Contoh: Jl. Basuki Rahmat No. 8-12" value="<?= $h($fv['address']) ?>"></div>
        <div class="col-md-4"><label class="form-label" for="cafe_phone">Nomor telepon</label>
          <input id="cafe_phone" name="cafe_phone" class="form-control" maxlength="40" placeholder="Contoh: (031) 532 6621" value="<?= $h($fv['phone']) ?>"></div>
        <div class="col-md-3"><div class="form-check form-switch mb-2">
          <input class="form-check-input" type="checkbox" role="switch" id="cafe_active" name="cafe_active" value="1"<?= $fv['is_active'] ? ' checked' : '' ?>>
          <label class="form-check-label" for="cafe_active">Tampil di foodies</label></div></div>
        <div class="col-12 d-flex gap-2">
          <button class="btn btn-warning rounded-pill px-4"<?= !$cities ? ' disabled' : '' ?>><?= $editCafe ? 'Simpan perubahan' : 'Tambah cafe' ?></button>
          <?php if ($editCafe): ?><a href="index.php?tab=locations" class="btn btn-outline-light rounded-pill px-4">Batal</a><?php endif; ?>
        </div>
      </div>
    </form>

    <div class="table-responsive">
      <table class="table align-middle">
        <thead><tr><th>Nama Tempat</th><th>Kota</th><th>Alamat &amp; Telepon</th><th>Jam</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($cafes as $cf): ?>
          <tr>
            <td><?= $h($cf['name']) ?></td>
            <td><?= $h($cf['city_name']) ?></td>
            <td class="small"><?= $h($cf['address'] ?: '-') ?><div class="text-body-secondary"><?= $h($cf['phone'] ?: '-') ?></div></td>
            <td class="small text-nowrap"><?= $h($cf['hours']) ?></td>
            <td><?= $cf['is_active'] ? 'Tampil' : 'Disembunyikan' ?></td>
            <td class="text-nowrap text-end">
              <form method="post" action="index.php?tab=locations" class="d-inline">
                <input type="hidden" name="tab" value="locations">
                <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>"><input type="hidden" name="id" value="<?= (int)$cf['id'] ?>">
                <a href="?tab=locations&amp;edit_cafe=<?= (int)$cf['id'] ?>" class="btn btn-sm btn-outline-warning rounded-pill">Edit</a>
                <button name="action" value="cafe_toggle" class="btn btn-sm btn-outline-light rounded-pill"><?= $cf['is_active'] ? 'Sembunyikan' : 'Tampilkan' ?></button>
                <button name="action" value="cafe_delete" class="btn btn-sm btn-outline-danger rounded-pill" onclick="return confirm('Hapus tempat cafe ini?')">Hapus</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$cafes): ?><tr><td colspan="6" class="text-center text-body-secondary">Belum ada tempat cafe.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>

  <!-- Bagian 3: Harga Tiket Masuk (Custom per Cafe) -->
  <section>
    <h2 class="h5 mb-3">Harga Tiket Masuk (Custom)</h2>
    <form method="post" action="index.php?tab=locations" class="card card-body mb-3">
      <input type="hidden" name="tab" value="locations">
      <input type="hidden" name="action" value="<?= $editTicket ? 'ticket_update' : 'ticket_add' ?>">
      <?php if ($editTicket): ?><input type="hidden" name="id" value="<?= (int)$editTicket['id'] ?>"><?php endif; ?>
      <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>">
      <h3 class="h6 mb-3"><?= $editTicket ? 'Edit harga tiket' : 'Tambah harga tiket custom' ?></h3>
      <div class="row g-3 align-items-end">
        <div class="col-md-4"><label class="form-label" for="ticket_cafe_id">Bioskop / Cafe</label>
          <select id="ticket_cafe_id" name="ticket_cafe_id" class="form-select" required>
            <?php foreach ($cafes as $cf): ?>
              <option value="<?= (int)$cf['id'] ?>"<?= (int)$tv['cafe_id'] === (int)$cf['id'] ? ' selected' : '' ?>><?= $h($cf['name']) ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="col-md-5"><label class="form-label" for="ticket_label">Label hari / jenis</label>
          <input id="ticket_label" name="ticket_label" class="form-control" maxlength="60" placeholder="Contoh: Senin, Jum'at, Hari Biasa, Akhir Pekan" value="<?= $h($tv['label']) ?>" required></div>
        <div class="col-md-3"><label class="form-label" for="ticket_price">Harga (Rp)</label>
          <input id="ticket_price" name="ticket_price" type="number" min="1" max="10000000" class="form-control" value="<?= $h($tv['price']) ?>" required></div>
        <div class="col-12 d-flex gap-2">
          <button class="btn btn-warning rounded-pill px-4"<?= !$cafes ? ' disabled' : '' ?>><?= $editTicket ? 'Simpan perubahan' : 'Tambah harga' ?></button>
          <?php if ($editTicket): ?><a href="index.php?tab=locations" class="btn btn-outline-light rounded-pill px-4">Batal</a><?php endif; ?>
        </div>
      </div>
    </form>

    <div class="table-responsive">
      <table class="table align-middle">
        <thead><tr><th>Bioskop / Cafe</th><th>Label</th><th class="text-end">Harga</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($tickets as $tk): ?>
          <tr>
            <td><?= $h($tk['cafe_name']) ?></td>
            <td><?= $h($tk['label']) ?></td>
            <td class="text-end">Rp<?= number_format((int)$tk['price'], 0, ',', '.') ?></td>
            <td class="text-nowrap text-end">
              <form method="post" action="index.php?tab=locations" class="d-inline">
                <input type="hidden" name="tab" value="locations">
                <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>"><input type="hidden" name="id" value="<?= (int)$tk['id'] ?>">
                <a href="?tab=locations&amp;edit_ticket=<?= (int)$tk['id'] ?>" class="btn btn-sm btn-outline-warning rounded-pill">Edit</a>
                <button name="action" value="ticket_delete" class="btn btn-sm btn-outline-danger rounded-pill" onclick="return confirm('Hapus harga tiket ini?')">Hapus</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$tickets): ?><tr><td colspan="4" class="text-center text-body-secondary">Belum ada harga tiket.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>
