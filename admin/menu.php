<?php
if (empty($in)) { http_response_code(403); exit; }
try {
    $cats     = db()->query('SELECT ca.*, COUNT(m.id) AS menu_count FROM categories ca LEFT JOIN menu_items m ON m.section = ca.slug GROUP BY ca.id ORDER BY ca.id')->fetchAll();
    $items    = db()->query('SELECT m.*, c.name AS cafe_name, ca.name AS cat_name FROM menu_items m LEFT JOIN cafes c ON c.id = m.cafe_id LEFT JOIN categories ca ON ca.slug = m.section ORDER BY m.section, m.id')->fetchAll();
    $cafeOpts = db()->query('SELECT c.id, c.name, ci.name AS city_name FROM cafes c JOIN cities ci ON ci.id = c.city_id ORDER BY ci.id, c.id')->fetchAll();
} catch (Throwable $e) {
    $cats = $items = $cafeOpts = [];
    echo '<div class="alert alert-danger">Database belum siap. Import db/schema.sql lewat phpMyAdmin.</div>';
}
$editCatId = (int)($_GET['edit_cat'] ?? 0);
$editCat = null;
foreach ($cats as $ca) if ((int)$ca['id'] === $editCatId) $editCat = $ca;
$catVal = ($err && in_array($_POST['action'] ?? '', ['cat_add', 'cat_update'], true))
    ? ($_POST['cat_name'] ?? '') : ($editCat['name'] ?? '');

$editId = (int)($_GET['edit'] ?? 0);
$row = null;
foreach ($items as $i) if ((int)$i['id'] === $editId) $row = $i;
$v = ($err && in_array($_POST['action'] ?? '', ['add', 'update'], true))
    ? ['cafe_id' => $_POST['cafe_id'] ?? '', 'section' => $_POST['section'] ?? ($cats[0]['slug'] ?? ''), 'name' => $_POST['name'] ?? '',
       'price' => $_POST['price'] ?? '', 'description' => $_POST['description'] ?? '', 'is_active' => isset($_POST['is_active']) ? 1 : 0]
    : ($row ?: ['cafe_id' => '', 'section' => ($cats[0]['slug'] ?? ''), 'name' => '', 'price' => '', 'description' => '', 'is_active' => 1]);
?>
  <!-- Bagian 1: Kategori Menu -->
  <section class="mb-5">
    <h2 class="h5 mb-3">Kategori Menu</h2>
    <form method="post" action="index.php?tab=menu" class="card card-body mb-3">
      <input type="hidden" name="tab" value="menu">
      <input type="hidden" name="action" value="<?= $editCat ? 'cat_update' : 'cat_add' ?>">
      <?php if ($editCat): ?><input type="hidden" name="id" value="<?= (int)$editCat['id'] ?>"><?php endif; ?>
      <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>">
      <div class="row g-3 align-items-end">
        <div class="col-md-7"><label class="form-label" for="cat_name"><?= $editCat ? 'Edit nama kategori' : 'Tambah kategori baru' ?></label>
          <input id="cat_name" name="cat_name" class="form-control" maxlength="60" placeholder="Contoh: Popcorn, Fritters, Minuman" value="<?= $h($catVal) ?>" required></div>
        <div class="col-md-5 d-flex gap-2">
          <button class="btn btn-warning rounded-pill px-4"><?= $editCat ? 'Simpan' : 'Tambah kategori' ?></button>
          <?php if ($editCat): ?><a href="index.php?tab=menu" class="btn btn-outline-light rounded-pill px-4">Batal</a><?php endif; ?>
        </div>
      </div>
    </form>

    <div class="table-responsive">
      <table class="table align-middle">
        <thead><tr><th>Nama Kategori</th><th class="text-end">Jumlah Menu</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($cats as $ca): ?>
          <tr>
            <td><?= $h($ca['name']) ?></td>
            <td class="text-end"><?= (int)$ca['menu_count'] ?></td>
            <td class="text-nowrap text-end">
              <form method="post" action="index.php?tab=menu" class="d-inline">
                <input type="hidden" name="tab" value="menu">
                <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>"><input type="hidden" name="id" value="<?= (int)$ca['id'] ?>">
                <a href="?tab=menu&amp;edit_cat=<?= (int)$ca['id'] ?>" class="btn btn-sm btn-outline-warning rounded-pill">Edit</a>
                <button name="action" value="cat_delete" class="btn btn-sm btn-outline-danger rounded-pill" onclick="return confirm('Hapus kategori ini?')">Hapus</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$cats): ?><tr><td colspan="3" class="text-center text-body-secondary">Belum ada kategori.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>

  <!-- Bagian 2: Daftar Menu -->
  <h2 class="h5 mb-3">Daftar Menu</h2>
  <form method="post" action="index.php?tab=menu" enctype="multipart/form-data" class="card card-body mb-4">
    <input type="hidden" name="tab" value="menu">
    <input type="hidden" name="action" value="<?= $row ? 'update' : 'add' ?>">
    <?php if ($row): ?><input type="hidden" name="id" value="<?= (int)$row['id'] ?>"><?php endif; ?>
    <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>">
    <h3 class="h6 mb-3"><?= $row ? 'Edit menu' : 'Tambah menu baru' ?></h3>
    <div class="row g-3">
      <div class="col-md-3"><label class="form-label" for="cafe_id">Berlaku di Cafe</label>
        <select id="cafe_id" name="cafe_id" class="form-select">
          <option value=""<?= (string)$v['cafe_id'] === '' ? ' selected' : '' ?>>Semua Cafe</option>
          <?php foreach ($cafeOpts as $co): ?>
            <option value="<?= (int)$co['id'] ?>"<?= (string)$v['cafe_id'] === (string)$co['id'] ? ' selected' : '' ?>><?= $h($co['name'] . ' (' . $co['city_name'] . ')') ?></option>
          <?php endforeach; ?>
        </select></div>
      <div class="col-md-2"><label class="form-label" for="section">Kategori</label>
        <select id="section" name="section" class="form-select" required>
          <?php foreach ($cats as $ca): ?>
            <option value="<?= $h($ca['slug']) ?>"<?= $v['section'] === $ca['slug'] ? ' selected' : '' ?>><?= $h($ca['name']) ?></option>
          <?php endforeach; ?>
        </select></div>
      <div class="col-md-4"><label class="form-label" for="name">Nama</label>
        <input id="name" name="name" class="form-control" maxlength="100" value="<?= $h($v['name']) ?>" required></div>
      <div class="col-md-3"><label class="form-label" for="price">Harga (Rp)</label>
        <input id="price" name="price" type="number" min="1" max="10000000" class="form-control" value="<?= $h($v['price']) ?>" required></div>
      <div class="col-12"><label class="form-label" for="description">Deskripsi</label>
        <textarea id="description" name="description" rows="2" class="form-control" required><?= $h($v['description']) ?></textarea></div>
      <div class="col-md-6"><label class="form-label" for="image">Upload Gambar (opsional, JPG/PNG/WebP maks 2 MB)<?= $row ? ', kosongkan untuk tetap' : '' ?></label>
        <div class="d-flex align-items-center gap-3">
          <?php if ($row): ?><img src="<?= $h($imgSrc($row['image'])) ?>" alt="Gambar saat ini" width="48" height="48" class="rounded object-fit-cover"><?php endif; ?>
          <input id="image" name="image" type="file" accept="image/jpeg,image/png,image/webp" class="form-control"></div></div>
      <div class="col-md-4"><label class="form-label" for="image_url">Atau URL Gambar (opsional)</label>
        <input id="image_url" name="image_url" class="form-control" maxlength="255" placeholder="https://... atau img/combo.jpg" value="<?= $h($row ? $row['image'] : ($err ? ($_POST['image_url'] ?? '') : '')) ?>"></div>
      <div class="col-md-2 d-flex align-items-end"><div class="form-check form-switch mb-2">
        <input class="form-check-input" type="checkbox" role="switch" id="is_active" name="is_active" value="1"<?= $v['is_active'] ? ' checked' : '' ?>>
        <label class="form-check-label" for="is_active">Tampil</label></div></div>
      <div class="col-12 d-flex gap-2">
        <button class="btn btn-warning rounded-pill px-4"><?= $row ? 'Simpan perubahan' : 'Tambah' ?></button>
        <?php if ($row): ?><a href="index.php?tab=menu" class="btn btn-outline-light rounded-pill px-4">Batal</a><?php endif; ?>
      </div>
    </div>
  </form>

  <div class="table-responsive">
    <table class="table align-middle">
      <thead><tr><th></th><th>Nama</th><th>Cafe</th><th>Kategori</th><th class="text-end">Harga</th><th>Status</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($items as $i): ?>
        <tr>
          <td><img src="<?= $h($imgSrc($i['image'])) ?>" alt="" width="48" height="48" class="rounded object-fit-cover"></td>
          <td><?= $h($i['name']) ?></td>
          <td><?= $h($i['cafe_name'] ?: 'Semua Cafe') ?></td>
          <td><?= $h($i['cat_name'] ?: $i['section']) ?></td>
          <td class="text-end">Rp<?= number_format((int)$i['price'], 0, ',', '.') ?></td>
          <td><?= $i['is_active'] ? 'Tampil' : 'Disembunyikan' ?></td>
          <td class="text-nowrap text-end">
            <form method="post" action="index.php?tab=menu" class="d-inline">
              <input type="hidden" name="tab" value="menu">
              <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>"><input type="hidden" name="id" value="<?= (int)$i['id'] ?>">
              <a href="?tab=menu&amp;edit=<?= (int)$i['id'] ?>" class="btn btn-sm btn-outline-warning rounded-pill">Edit</a>
              <button name="action" value="toggle" class="btn btn-sm btn-outline-light rounded-pill"><?= $i['is_active'] ? 'Sembunyikan' : 'Tampilkan' ?></button>
              <button name="action" value="delete" class="btn btn-sm btn-outline-danger rounded-pill" onclick="return confirm('Hapus menu ini?')">Hapus</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$items): ?><tr><td colspan="7" class="text-center text-body-secondary">Belum ada menu.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
