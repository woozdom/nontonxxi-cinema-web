
<?php
if (empty($in)) {
    http_response_code(403);
    exit;
}

try {
    $films = db()->query(
        'SELECT * FROM films ORDER BY id DESC'
    )->fetchAll();
} catch (PDOException $e) {
    $films = [];
    echo '<div class="alert alert-danger">
        Gagal mengambil data film.
    </div>';
}

$statusLabels = [
    'now_playing' => 'Sedang Tayang',
    'coming_soon' => 'Akan Tayang',
    'ended' => 'Selesai Tayang'
];

// Mencari film yang akan diedit
$editId = (int)($_GET['edit'] ?? 0);
$editFilm = null;

foreach ($films as $film) {
    if ((int)$film['id'] === $editId) {
        $editFilm = $film;
        break;
    }
}

// Nilai default pada form
$v = $editFilm ?: [
    'title' => '',
    'genre' => '',
    'duration' => '',
    'age_rating' => 'SU',
    'format' => '2D',
    'release_date' => '',
    'status' => 'now_playing',
    'synopsis' => '',
    'actors' => '',
    'producer' => '',
    'director' => '',
    'writer' => '',
    'production' => '',
    'trailer_url' => '',
    'is_active' => 1
];

// Pertahankan input jika validasi gagal
if ($err && in_array(
    $_POST['action'] ?? '',
    ['film_add', 'film_update'],
    true
)) {
    $v = array_replace(
        $v,
        array_intersect_key($_POST, $v)
    );

    $v['is_active'] = isset($_POST['is_active']) ? 1 : 0;
}
?>

<form method="post"
      action="index.php?tab=films"
      enctype="multipart/form-data"
      class="card card-body mb-4">

    <input type="hidden" name="tab" value="films">

    <input type="hidden" name="action"
           value="<?= $editFilm ? 'film_update' : 'film_add' ?>">

    <input type="hidden" name="csrf"
           value="<?= $h($_SESSION['csrf']) ?>">

    <?php if ($editFilm): ?>
        <input type="hidden" name="id"
               value="<?= (int)$editFilm['id'] ?>">
    <?php endif; ?>

    <h2 class="h5 mb-3">
        <?= $editFilm ? 'Edit Film' : 'Tambah Film Baru' ?>
    </h2>

    <div class="row g-3">

        <div class="col-md-6">
            <label class="form-label">Judul Film</label>
            <input type="text" name="title"
                   class="form-control"
                   maxlength="150"
                   value="<?= $h($v['title']) ?>" required>
        </div>

        <div class="col-md-6">
            <label class="form-label">Genre</label>
            <input type="text" name="genre"
                   class="form-control"
                   maxlength="100"
                   value="<?= $h($v['genre']) ?>" required>
        </div>

        <div class="col-md-4">
            <label class="form-label">Durasi (Menit)</label>
            <input type="number" name="duration"
                   class="form-control" min="1"
                   value="<?= $h($v['duration']) ?>" required>
        </div>

        <div class="col-md-4">
            <label class="form-label">Rating Usia</label>

            <select name="age_rating" class="form-select">

                <?php foreach (['SU', 'R13', 'D17', 'D21'] as $rating): ?>

                    <option value="<?= $rating ?>"
                        <?= $v['age_rating'] === $rating ? 'selected' : '' ?>>
                        <?= $rating ?>
                    </option>

                <?php endforeach; ?>

            </select>
        </div>

        <div class="col-md-4">
            <label class="form-label">Format Film</label>

            <select name="format" class="form-select">

                <?php foreach (['2D', '3D'] as $format): ?>

                    <option value="<?= $format ?>"
                        <?= $v['format'] === $format ? 'selected' : '' ?>>
                        <?= $format ?>
                    </option>

                <?php endforeach; ?>

            </select>
        </div>

        <div class="col-md-6">
            <label class="form-label">Tanggal Rilis</label>
            <input type="date" name="release_date"
                   class="form-control"
                   value="<?= $h($v['release_date']) ?>" required>
        </div>

        <div class="col-md-6">
            <label class="form-label">Status Film</label>

            <select name="status" class="form-select">

                <?php foreach ($statusLabels as $key => $label): ?>

                    <option value="<?= $key ?>"
                        <?= $v['status'] === $key ? 'selected' : '' ?>>
                        <?= $label ?>
                    </option>

                <?php endforeach; ?>

            </select>
        </div>

        <div class="col-12">
            <label class="form-label">Sinopsis</label>
            <textarea name="synopsis" class="form-control" rows="4" required><?= $h($v['synopsis']) ?></textarea>
        </div>
        <div class="col-12">
            <label class="form-label">Pemeran</label>
            <textarea name="actors" rows="3" class="form-control" maxlength="10000"><?= $h($v['actors'] ?? '') ?></textarea>
        </div>
        <div class="col-md-6">
            <label class="form-label">Produser</label>
            <input type="text" name="producer" class="form-control" maxlength="255" value="<?= $h($v['producer'] ?? '')?>">
        </div>
        <div class="col-md-6">
            <label class="form-label">Sutradara</label>
            <input type="text" name="director" class="form-control" maxlength="255" value="<?= $h($v['director'] ?? '')?>">
        </div>
        <div class="col-md-6">
            <label class="form-label">Penulis</label>
            <input type="text" name="writer" class="form-control" maxlength="255" value="<?= $h($v['writer'] ?? '')?>">
        </div>
        <div class="col-md-6">
            <label class="form-label">Rumah Produksi</label>
            <input type="text" name="production" class="form-control" maxlength="255" value="<?= $h($v['production'] ?? '')?>">
        </div>
        <div class="col-md-8">
            <label class="form-label">Poster Film</label>
            <div class="d-flex align-items-center gap-3">
                <?php if ($editFilm): ?>
                    <img src="<?= $h($imgSrc($editFilm['poster'])) ?>" width="65" height="95" class="rounded object-fit-cover" alt="Poster saat ini">
                <?php endif; ?>
                <input type="file" name="poster" class="form-control" accept="image/jpeg,image/png,image/webp">
            </div>

            <small class="text-body-secondary">
                JPG, PNG, atau WebP, maksimal 2 MB.
                <?= $editFilm ? 'Kosongkan jika tidak ingin mengganti poster.' : '' ?>
            </small>
        </div>

        <div class="col-md-4">
            <label class="form-label" for="poster_url">Atau URL Poster (opsional)</label>
            <input id="poster_url" type="text" name="poster_url" class="form-control" maxlength="255" placeholder="https://... atau img/films/..." value="<?= $h($editFilm ? ($editFilm['poster'] ?? '') : ($err ? ($_POST['poster_url'] ?? '') : '')) ?>">
        </div>

        <div class="col-12">
            <label class="form-label" for="trailer_url">Link Trailer YouTube (opsional)</label>
            <input id="trailer_url" type="url" name="trailer_url" class="form-control" maxlength="255" placeholder="https://youtu.be/... atau https://www.youtube.com/watch?v=..." value="<?= $h($v['trailer_url'] ?? '') ?>">
            <small class="text-body-secondary">Jika diisi, tombol <strong>Tonton Trailer</strong> otomatis muncul di halaman detail film.</small>
        </div>

        <div class="col-12">

            <div class="form-check form-switch">

                <input type="checkbox"
                       name="is_active"
                       id="film_active"
                       value="1"
                       class="form-check-input"
                       <?= $v['is_active'] ? 'checked' : '' ?>>

                <label class="form-check-label" for="film_active">
                    Tampilkan di halaman pengguna
                </label>

            </div>

        </div>

        <div class="col-12 d-flex gap-2">

            <button type="submit"
                    class="btn btn-warning rounded-pill px-4">

                <?= $editFilm ? 'Simpan Perubahan' : 'Tambah Film' ?>

            </button>

            <?php if ($editFilm): ?>

                <a href="index.php?tab=films"
                   class="btn btn-outline-light rounded-pill px-4">
                    Batal
                </a>

            <?php endif; ?>

        </div>

    </div>

</form>

<!-- Tabel daftar film -->

<h2 class="h5 mb-3">Daftar Film</h2>

<div class="table-responsive">

    <table class="table align-middle">

        <thead>
            <tr>
                <th>No</th>
                <th>Poster</th>
                <th>Judul Film</th>
                <th>Genre</th>
                <th>Durasi</th>
                <th>Rating</th>
                <th>Format</th>
                <th>Status</th>
                <th>Visibilitas</th>
                <th>Aksi</th>
            </tr>
        </thead>

        <tbody>

            <?php $no = 1; ?>

            <?php foreach ($films as $film): ?>

                <tr>

                    <td><?= $no++ ?></td>

                    <td>
                        <img src="<?= $h($imgSrc($film['poster'])) ?>"
                             alt="<?= $h($film['title']) ?>"
                             width="65" height="95"
                             class="rounded object-fit-cover">
                    </td>

                    <td><?= $h($film['title']) ?></td>

                    <td><?= $h($film['genre']) ?></td>

                    <td><?= (int)$film['duration'] ?> menit</td>

                    <td><?= $h($film['age_rating']) ?></td>

                    <td><?= $h($film['format']) ?></td>

                    <td>
                        <?= $h($statusLabels[$film['status']] ?? $film['status']) ?>
                    </td>

                    <td>

                        <?php if ($film['is_active']): ?>

                            <span class="badge bg-success">
                                Tampil
                            </span>

                        <?php else: ?>

                            <span class="badge bg-secondary">
                                Disembunyikan
                            </span>

                        <?php endif; ?>

                    </td>

                    <td class="text-nowrap">

                        <form method="post"
                              action="index.php?tab=films"
                              class="d-inline">

                            <input type="hidden"
                                   name="tab" value="films">

                            <input type="hidden"
                                   name="csrf"
                                   value="<?= $h($_SESSION['csrf']) ?>">

                            <input type="hidden"
                                   name="id"
                                   value="<?= (int)$film['id'] ?>">

                            <a href="?tab=films&amp;edit=<?= (int)$film['id'] ?>"
                               class="btn btn-sm btn-outline-warning rounded-pill">
                                Edit
                            </a>

                            <button name="action"
                                    value="film_toggle"
                                    class="btn btn-sm btn-outline-light rounded-pill">

                                <?= $film['is_active']
                                    ? 'Sembunyikan'
                                    : 'Tampilkan' ?>

                            </button>

                            <button name="action"
                                    value="film_delete"
                                    class="btn btn-sm btn-outline-danger rounded-pill"
                                    onclick="return confirm('Yakin ingin menghapus film ini?')">

                                Hapus

                            </button>

                        </form>

                    </td>

                </tr>

            <?php endforeach; ?>

            <?php if (!$films): ?>

                <tr>
                    <td colspan="10"
                        class="text-center text-body-secondary py-4">
                        Belum ada data film.
                    </td>
                </tr>

            <?php endif; ?>

        </tbody>

    </table>

</div>
