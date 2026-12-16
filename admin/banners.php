<?php
if (empty($in)) { http_response_code(403); exit; }
try { $banners = db()->query('SELECT * FROM banners ORDER BY placement, id')->fetchAll(); }
catch (Throwable $e) { $banners = []; echo '<div class="alert alert-danger">Tabel banner belum siap. Import ulang db/schema.sql lewat phpMyAdmin.</div>'; }
$editBannerId = (int)($_GET['edit_banner'] ?? 0);
$editBanner = null;
foreach ($banners as $b) if ((int)$b['id'] === $editBannerId) $editBanner = $b;
$bv = ($err && in_array($_POST['action'] ?? '', ['banner_add', 'banner_update'], true))
    ? ['placement' => $_POST['placement'] ?? 'home', 'title' => $_POST['banner_title'] ?? '', 'image' => $_POST['banner_url'] ?? '', 'is_active' => isset($_POST['banner_active']) ? 1 : 0]
    : ($editBanner ?: ['placement' => 'home', 'title' => '', 'image' => '', 'is_active' => 1]);
?>
  <form method="post" action="index.php?tab=banners" enctype="multipart/form-data" class="card card-body mb-4">
    <input type="hidden" name="tab" value="banners">
    <input type="hidden" name="action" value="<?= $editBanner ? 'banner_update' : 'banner_add' ?>">
    <?php if ($editBanner): ?><input type="hidden" name="id" value="<?= (int)$editBanner['id'] ?>"><?php endif; ?>
    <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>">
    <h2 class="h6 mb-3"><?= $editBanner ? 'Edit banner' : 'Tambah banner baru' ?></h2>
    <div class="row g-3 align-items-end">
      <div class="col-md-3"><label class="form-label" for="placement">Penempatan</label>
        <select id="placement" name="placement" class="form-select" required>
          <option value="home"<?= $bv['placement'] === 'home' ? ' selected' : '' ?>>Homepage</option>
          <option value="foodies"<?= $bv['placement'] === 'foodies' ? ' selected' : '' ?>>Foodies (Cafe)</option>
        </select></div>
      <div class="col-md-6"><label class="form-label" for="banner_title">Judul / Teks Alt</label>
        <input id="banner_title" name="banner_title" class="form-control" maxlength="120" placeholder="Contoh: Promo Popcorn Caramel" value="<?= $h($bv['title']) ?>"></div>
      <div class="col-md-3"><div class="form-check form-switch mb-2">
        <input class="form-check-input" type="checkbox" role="switch" id="banner_active" name="banner_active" value="1"<?= $bv['is_active'] ? ' checked' : '' ?>>
        <label class="form-check-label" for="banner_active">Tampil</label></div></div>
      <div class="col-md-6"><label class="form-label" for="banner_image">Upload Gambar (JPG/PNG/WebP maks 2 MB)<?= $editBanner ? ', kosongkan untuk tetap' : '' ?></label>
        <div class="d-flex align-items-center gap-3">
          <?php if ($editBanner): ?><img src="<?= $h($imgSrc($editBanner['image'])) ?>" alt="" width="80" height="40" class="rounded object-fit-cover"><?php endif; ?>
          <input id="banner_image" name="banner_image" type="file" accept="image/jpeg,image/png,image/webp" class="form-control"></div></div>
      <div class="col-md-6"><label class="form-label" for="banner_url">Atau URL Gambar (opsional)</label>
        <input id="banner_url" name="banner_url" class="form-control" maxlength="255" placeholder="https://... atau img/banner-1.jpg" value="<?= $h($editBanner ? $bv['image'] : ($err ? $bv['image'] : '')) ?>"></div>
      <div class="col-12 d-flex gap-2">
        <button class="btn btn-warning rounded-pill px-4"><?= $editBanner ? 'Simpan perubahan' : 'Tambah banner' ?></button>
        <?php if ($editBanner): ?><a href="index.php?tab=banners" class="btn btn-outline-light rounded-pill px-4">Batal</a><?php endif; ?>
      </div>
    </div>
  </form>

  <div class="table-responsive">
    <table class="table align-middle">
      <thead><tr><th>Gambar</th><th>Penempatan</th><th>Judul</th><th>Status</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($banners as $b): ?>
        <tr>
          <td><img src="<?= $h($imgSrc($b['image'])) ?>" alt="" width="88" height="44" class="rounded object-fit-cover"></td>
          <td><?= $b['placement'] === 'home' ? 'Homepage' : 'Foodies' ?></td>
          <td><?= $h($b['title'] ?: '-') ?></td>
          <td><?= $b['is_active'] ? 'Tampil' : 'Disembunyikan' ?></td>
          <td class="text-nowrap text-end">
            <form method="post" action="index.php?tab=banners" class="d-inline">
              <input type="hidden" name="tab" value="banners">
              <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>"><input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
              <a href="?tab=banners&amp;edit_banner=<?= (int)$b['id'] ?>" class="btn btn-sm btn-outline-warning rounded-pill">Edit</a>
              <button name="action" value="banner_toggle" class="btn btn-sm btn-outline-light rounded-pill"><?= $b['is_active'] ? 'Sembunyikan' : 'Tampilkan' ?></button>
              <button name="action" value="banner_delete" class="btn btn-sm btn-outline-danger rounded-pill" onclick="return confirm('Hapus banner ini?')">Hapus</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$banners): ?><tr><td colspan="5" class="text-center text-body-secondary">Belum ada banner.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
