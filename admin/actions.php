<?php
// Seluruh handler mutasi POST Admin yang terautentikasi + endpoint AJAX check-in QR scanner.
if (empty($in)) { http_response_code(403); exit; }

if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
    http_response_code(400);
    exit('Sesi tidak valid, muat ulang halaman.');
}

$pdo = db();
$id  = (int)($_POST['id'] ?? 0);
$act = $_POST['action'];

// Endpoint AJAX JSON untuk check-in otomatis dari QR Scanner Admin
if ($act === 'scan_checkin') {
    header('Content-Type: application/json; charset=utf-8');
    ensureOrdersStatusColumn($pdo);
    cleanupExpiredOrders($pdo);
    $rawCode = trim((string)($_POST['code'] ?? ''));
    if (preg_match('/code=([A-Za-z0-9_-]+)/i', $rawCode, $m)) $rawCode = $m[1];
    $code = preg_replace('/[^A-Za-z0-9_-]/', '', $rawCode);
    if ($code === '') {
        echo json_encode(['status' => 'not_found', 'title' => 'KODE TIDAK VALID', 'message' => 'Format QR / kode booking tidak dikenali.']);
        exit;
    }
    $st = $pdo->prepare(
        'SELECT o.*, u.name AS user_name, u.email AS user_email,
                s.studio, s.show_date, s.show_time, f.title AS film_title, f.duration AS film_duration
         FROM orders o
         LEFT JOIN users u ON u.id = o.user_id
         LEFT JOIN schedules s ON s.id = o.schedule_id
         LEFT JOIN films f ON f.id = s.film_id
         WHERE o.order_code = ?
         ORDER BY o.id DESC
         LIMIT 1'
    );
    $st->execute([$code]);
    $ord = $st->fetch();
    if (!$ord) {
        echo json_encode(['status' => 'not_found', 'title' => 'KODE TIDAK DITEMUKAN', 'message' => "Kode {$code} tidak terdaftar atau sudah kedaluwarsa."]);
        exit;
    }
    if (($ord['payment_status'] ?? 'paid') === 'pending') {
        $mt  = midtransOrderStatus((string)$ord['order_code']);
        $tx  = (string)($mt['transaction_status'] ?? '');
        $fr  = (string)($mt['fraud_status'] ?? 'accept');
        $amt = (int)round((float)($mt['gross_amount'] ?? 0));
        if (($tx === 'settlement' || ($tx === 'capture' && $fr === 'accept')) && ($amt <= 0 || $amt === (int)$ord['total'])) {
            $upd = $pdo->prepare("UPDATE orders SET payment_status = 'paid', expires_at = NULL, snap_token = NULL WHERE id = ? AND payment_status <> 'paid'");
            $upd->execute([(int)$ord['id']]);
            if ($upd->rowCount() === 1 && !empty($ord['user_email'])) {
                @sendPaidOrderEmail($pdo, $ord, (string)($ord['user_name'] ?: 'Pelanggan'), (string)$ord['user_email']);
            }
            $ord['payment_status'] = 'paid';
        }
    }
    $isTicket = ($ord['order_type'] ?? 'food') === 'ticket';
    $schedLabel = !empty($ord['show_date'])
        ? date('d M Y', strtotime((string)$ord['show_date'])) . ', ' . substr((string)$ord['show_time'], 0, 5) . ' WIB (' . ($ord['studio'] ?: 'Studio 1') . ')'
        : '';
    $info = [
        'order_code'  => $ord['order_code'],
        'order_type'  => $ord['order_type'] ?? 'food',
        'user_name'   => $ord['user_name'] ?? '',
        'cafe_name'   => $ord['cafe_name'],
        'film_title'  => $ord['film_title'] ?? '',
        'schedule'    => $schedLabel,
        'seats'       => $ord['seats'] ?? '',
        'items_text'  => $ord['items_text'],
        'total'       => (int)$ord['total'],
        'redeemed_at' => !empty($ord['redeemed_at']) ? date('d M Y, H:i', strtotime((string)$ord['redeemed_at'])) : null,
    ];
    if (($ord['payment_status'] ?? 'paid') !== 'paid') {
        echo json_encode(['status' => 'unpaid', 'title' => 'BELUM LUNAS', 'message' => 'Pesanan ini masih menunggu pembayaran di Midtrans.', 'order' => $info], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!empty($ord['redeemed_at'])) {
        echo json_encode([
            'status'  => 'already',
            'title'   => $isTicket ? 'TIKET SUDAH DIGUNAKAN' : 'PESANAN SUDAH DIAMBIL',
            'message' => 'Ditolak — QR ini sudah pernah di-check-in pada ' . $info['redeemed_at'] . ' WIB.',
            'order'   => $info,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($isTicket) {
        $win = ticketCheckinWindow((string)($ord['show_date'] ?? ''), (string)($ord['show_time'] ?? ''), (int)($ord['film_duration'] ?? 0));
        if ($win['status'] === 'too_early') {
            echo json_encode([
                'status'  => 'too_early',
                'title'   => 'BELUM WAKTUNYA CHECK-IN',
                'message' => 'Ditolak — check-in dibuka mulai ' . date('d M Y, H:i', $win['open_at']) . ' WIB (1 jam sebelum tayang).',
                'order'   => $info,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($win['status'] === 'expired') {
            echo json_encode([
                'status'  => 'expired',
                'title'   => 'JADWAL SUDAH BERLALU',
                'message' => !empty($win['close_at'])
                    ? 'Ditolak — film untuk tiket ini telah selesai pada ' . date('H:i', $win['close_at']) . ' WIB.'
                    : 'Ditolak — jadwal tayang untuk tiket ini sudah tidak tersedia atau telah berlalu.',
                'order'   => $info,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
    $upd = $pdo->prepare("UPDATE orders SET redeemed_at = NOW() WHERE id = ? AND payment_status = 'paid' AND redeemed_at IS NULL");
    $upd->execute([(int)$ord['id']]);
    if ($upd->rowCount() !== 1) {
        $cur = $pdo->prepare('SELECT redeemed_at FROM orders WHERE id = ? LIMIT 1');
        $cur->execute([(int)$ord['id']]);
        $rAt = $cur->fetchColumn();
        $info['redeemed_at'] = $rAt ? date('d M Y, H:i', strtotime((string)$rAt)) : date('d M Y, H:i');
        echo json_encode([
            'status'  => 'already',
            'title'   => $isTicket ? 'TIKET SUDAH DIGUNAKAN' : 'PESANAN SUDAH DIAMBIL',
            'message' => 'Ditolak — QR ini sudah pernah di-check-in pada ' . $info['redeemed_at'] . ' WIB.',
            'order'   => $info,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $info['redeemed_at'] = date('d M Y, H:i');
    echo json_encode([
        'status'  => 'ok',
        'title'   => $isTicket ? 'CHECK-IN BERHASIL' : 'PENGAMBILAN BERHASIL',
        'message' => $isTicket ? 'Tiket valid & telah ditandai masuk studio.' : 'Pesanan Foodies valid & telah ditandai sudah diambil.',
        'order'   => $info,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// --- Manajemen Film ---
if (in_array($act, ['film_add', 'film_update'], true)) {
    $upd = $act === 'film_update';
    $title = trim($_POST['title'] ?? '');
    $genre = trim($_POST['genre'] ?? '');
    $duration = (int)($_POST['duration'] ?? 0);
    $ageRating = $_POST['age_rating'] ?? '';
    $format = $_POST['format'] ?? '';
    $releaseDate = $_POST['release_date'] ?? '';
    $status = $_POST['status'] ?? '';
    $synopsis = trim($_POST['synopsis'] ?? '');
    $actors = trim($_POST['actors'] ?? '');
    $producer = trim($_POST['producer'] ?? '');
    $director = trim($_POST['director'] ?? '');
    $writer = trim($_POST['writer'] ?? '');
    $production = trim($_POST['production'] ?? '');
    $trailerUrl = trim($_POST['trailer_url'] ?? '');
    $active = isset($_POST['is_active']) ? 1 : 0;
    ensureFilmsTrailerColumn($pdo);

    $old = false;
    if ($upd) {
        $stmt = $pdo->prepare('SELECT poster FROM films WHERE id = ?');
        $stmt->execute([$id]);
        $old = $stmt->fetchColumn();
    }

    $posterUrl = trim($_POST['poster_url'] ?? '');
    $poster = $posterUrl !== '' ? $posterUrl : ($old ?: '');
    $replaced = $posterUrl !== '' && $posterUrl !== $old;
    $date = DateTime::createFromFormat('!Y-m-d', $releaseDate);

    if ($upd && $old === false) $err = 'Film tidak ditemukan.';
    elseif ($title === '' || strlen($title) > 150) $err = 'Judul film tidak valid.';
    elseif ($genre === '' || strlen($genre) > 100) $err = 'Genre tidak valid.';
    elseif ($duration <= 0) $err = 'Durasi film tidak valid.';
    elseif (!in_array($ageRating, ['SU', 'R13', 'D17', 'D21'], true)) $err = 'Rating usia tidak valid.';
    elseif (!in_array($format, ['2D', '3D'], true)) $err = 'Format film tidak valid.';
    elseif (!$date || $date->format('Y-m-d') !== $releaseDate) $err = 'Tanggal rilis tidak valid.';
    elseif (!in_array($status, ['now_playing', 'coming_soon', 'ended'], true)) $err = 'Status film tidak valid.';
    elseif ($synopsis === '') $err = 'Sinopsis wajib diisi.';
    elseif (strlen($actors) > 10000 || strlen($producer) > 255 || strlen($director) > 255 || strlen($writer) > 255 || strlen($production) > 255 || strlen($trailerUrl) > 255) $err = 'Informasi terlalu panjang.';
    elseif ($trailerUrl !== '' && !youtubeVideoId($trailerUrl)) $err = 'Link trailer harus berupa URL YouTube yang valid (misal https://youtu.be/...).';
    elseif ($posterUrl !== '' && !$validImgUrl($posterUrl)) $err = 'URL poster harus berupa link https:// atau path img/... yang valid.';

    if (!$err) {
        $file = $_FILES['poster'] ?? null;
        if ($file && $file['error'] !== UPLOAD_ERR_NO_FILE) {
            $up = $uploadAdminImage($file, 'films');
            if ($up['err']) $err = $up['err'];
            else { $poster = $up['path']; $replaced = true; }
        } elseif (!$poster || strlen($poster) > 255) {
            $err = 'Unggah poster film atau isi URL poster (maks 255 karakter).';
        }
    }

    if (!$err) {
        try {
            if ($upd) {
                $sql = 'UPDATE films SET title = ?, genre = ?, duration = ?, age_rating = ?, format = ?, release_date = ?, status = ?, synopsis = ?, actors = ?, producer = ?, director = ?, writer = ?, production = ?, poster = ?, trailer_url = ?, is_active = ? WHERE id = ?';
                $pdo->prepare($sql)->execute([$title, $genre, $duration, $ageRating, $format, $releaseDate, $status, $synopsis, $actors, $producer, $director, $writer, $production, $poster, ($trailerUrl ?: null), $active, $id]);
                if ($replaced && preg_match('#^img/films/[0-9a-f]{16}\.(jpg|png|webp)$#', (string)$old)) {
                    $path = __DIR__ . '/../' . $old;
                    if (is_file($path)) unlink($path);
                }
                $msg = 'Film "' . $title . '" berhasil diperbarui.';
            } else {
                $sql = 'INSERT INTO films (title, genre, duration, age_rating, format, release_date, status, synopsis, actors, producer, director, writer, production, poster, trailer_url, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
                $pdo->prepare($sql)->execute([$title, $genre, $duration, $ageRating, $format, $releaseDate, $status, $synopsis, $actors, $producer, $director, $writer, $production, $poster, ($trailerUrl ?: null), $active]);
                $msg = 'Film "' . $title . '" berhasil ditambahkan.';
            }
        } catch (PDOException $e) {
            if ($replaced && preg_match('#^img/films/[0-9a-f]{16}\.(jpg|png|webp)$#', (string)$poster)) {
                @unlink(__DIR__ . '/../' . $poster);
            }
            $err = 'Gagal menyimpan data film.';
        }
    }
    if ($err && $upd) $_GET['edit'] = $id;
} elseif ($act === 'film_delete') {
    try {
        $stmt = $pdo->prepare('SELECT poster FROM films WHERE id = ?');
        $stmt->execute([$id]);
        $poster = $stmt->fetchColumn();
        if ($poster === false) {
            $err = 'Film tidak ditemukan.';
        } else {
            ensureOrdersStatusColumn($pdo);
            $chk = $pdo->prepare("SELECT COUNT(*) FROM orders o JOIN schedules s ON s.id = o.schedule_id WHERE s.film_id = ? AND o.payment_status = 'paid'");
            $chk->execute([$id]);
            $paidCnt = (int)$chk->fetchColumn();
            if ($paidCnt > 0) {
                $err = "Film tidak bisa dihapus karena masih terhubung ke {$paidCnt} transaksi tiket lunas. Gunakan tombol Sembunyikan atau ubah status menjadi Penayangan Selesai agar E-Ticket & ulasan tetap valid.";
            } else {
                $pdo->prepare('DELETE FROM films WHERE id = ?')->execute([$id]);
                if (preg_match('#^img/films/[0-9a-f]{16}\.(jpg|png|webp)$#', (string)$poster)) {
                    $path = __DIR__ . '/../' . $poster;
                    if (is_file($path)) unlink($path);
                }
                $msg = 'Film berhasil dihapus.';
            }
        }
    } catch (PDOException $e) {
        $err = 'Film tidak dapat dihapus.';
    }
} elseif ($act === 'film_toggle') {
    $pdo->prepare('UPDATE films SET is_active = 1 - is_active WHERE id = ?')->execute([$id]);
    $msg = 'Visibilitas film berhasil diubah.';

// --- Manajemen Makanan & Kategori ---
} elseif ($act === 'delete') {
    $pdo->prepare('DELETE FROM menu_items WHERE id = ?')->execute([$id]);
    $msg = 'Menu dihapus.';
} elseif ($act === 'toggle') {
    $pdo->prepare('UPDATE menu_items SET is_active = 1 - is_active WHERE id = ?')->execute([$id]);
    $msg = 'Status menu diubah.';
} elseif (in_array($act, ['add', 'update'], true)) {
    $upd = $act === 'update';
    $cafeId = ($_POST['cafe_id'] ?? '') === '' ? null : (int)$_POST['cafe_id'];
    $section = $_POST['section'] ?? '';
    $name = trim($_POST['name'] ?? '');
    $desc = trim($_POST['description'] ?? '');
    $price = filter_var($_POST['price'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000000]]);
    $active = isset($_POST['is_active']) ? 1 : 0;
    $old = false;
    if ($upd) { $s = $pdo->prepare('SELECT image FROM menu_items WHERE id = ?'); $s->execute([$id]); $old = $s->fetchColumn(); }
    $urlIn = trim($_POST['image_url'] ?? '');
    $image = $urlIn !== '' ? $urlIn : ($old ?: 'img/combo.jpg');
    $replaced = $urlIn !== '' && $urlIn !== $old;

    $cafeOk = true;
    if ($cafeId !== null) { $c = $pdo->prepare('SELECT 1 FROM cafes WHERE id = ?'); $c->execute([$cafeId]); $cafeOk = (bool)$c->fetchColumn(); }
    $catOk = $pdo->prepare('SELECT 1 FROM categories WHERE slug = ?');
    $catOk->execute([$section]);

    if ($upd && $old === false) $err = 'Menu tidak ditemukan.';
    elseif (!$cafeOk) $err = 'Pilih cafe yang valid.';
    elseif (!$catOk->fetchColumn()) $err = 'Pilih kategori menu yang valid.';
    elseif ($name === '' || strlen($name) > 100) $err = 'Nama wajib diisi (maks 100 karakter).';
    elseif ($price === false) $err = 'Harga harus angka rupiah 1 - 10.000.000.';
    elseif ($desc === '') $err = 'Deskripsi wajib diisi.';
    elseif (strlen($image) > 255) $err = 'URL gambar maksimal 255 karakter.';
    elseif ($urlIn !== '' && !$validImgUrl($urlIn)) $err = 'URL gambar menu harus berupa link https:// atau path img/... yang valid.';
    elseif (!empty($_FILES['image']['name'])) {
        $up = $uploadAdminImage($_FILES['image'], 'menu');
        if ($up['err']) $err = $up['err'];
        else { $image = $up['path']; $replaced = true; }
    }
    if (!$err) {
        if ($upd) {
            $pdo->prepare('UPDATE menu_items SET cafe_id = ?, section = ?, name = ?, price = ?, description = ?, image = ?, is_active = ? WHERE id = ?')
                ->execute([$cafeId, $section, $name, $price, $desc, $image, $active, $id]);
            if ($replaced && preg_match('#^img/menu/[0-9a-f]{16}\.(jpg|png|webp)$#', (string)$old)) @unlink(__DIR__ . '/../' . $old);
        } else {
            $pdo->prepare('INSERT INTO menu_items (cafe_id, section, name, price, description, image, is_active) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$cafeId, $section, $name, $price, $desc, $image, $active]);
        }
        $msg = 'Menu "' . $name . '" ' . ($upd ? 'diperbarui.' : 'ditambahkan.');
    } elseif ($upd) {
        $_GET['edit'] = $id;
    }
} elseif (in_array($act, ['cat_add', 'cat_update'], true)) {
    $upd = $act === 'cat_update';
    $name = trim($_POST['cat_name'] ?? '');
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
    if ($name === '' || strlen($name) > 60 || $slug === '') $err = 'Nama kategori wajib diisi (maks 60 karakter).';
    else {
        try {
            if ($upd) { $pdo->prepare('UPDATE categories SET slug = ?, name = ? WHERE id = ?')->execute([$slug, $name, $id]); }
            else { $pdo->prepare('INSERT INTO categories (slug, name) VALUES (?, ?)')->execute([$slug, $name]); }
            $msg = 'Kategori "' . $name . '" ' . ($upd ? 'diperbarui.' : 'ditambahkan.');
        } catch (PDOException $e) {
            $err = $e->getCode() === '23000' ? 'Nama kategori sudah ada.' : 'Gagal menyimpan kategori.';
        }
    }
    if ($err && $upd) $_GET['edit_cat'] = $id;
} elseif ($act === 'cat_delete') {
    try {
        $pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$id]);
        $msg = 'Kategori dihapus.';
    } catch (PDOException $e) {
        $err = $e->getCode() === '23000' ? 'Kategori tidak bisa dihapus karena masih digunakan oleh menu.' : 'Gagal menghapus kategori.';
    }

// --- Kota, Cafe & Harga Tiket ---
} elseif (in_array($act, ['city_add', 'city_update'], true)) {
    $upd = $act === 'city_update';
    $name = trim($_POST['city_name'] ?? '');
    if ($name === '' || strlen($name) > 80) $err = 'Nama kota wajib diisi (maks 80 karakter).';
    else {
        try {
            if ($upd) { $pdo->prepare('UPDATE cities SET name = ? WHERE id = ?')->execute([$name, $id]); }
            else { $pdo->prepare('INSERT INTO cities (name) VALUES (?)')->execute([$name]); }
            $msg = 'Kota "' . $name . '" ' . ($upd ? 'diperbarui.' : 'ditambahkan.');
        } catch (PDOException $e) {
            $err = $e->getCode() === '23000' ? 'Nama kota sudah ada.' : 'Gagal menyimpan kota.';
        }
    }
    if ($err && $upd) $_GET['edit_city'] = $id;
} elseif ($act === 'city_delete') {
    try {
        $pdo->prepare('DELETE FROM cities WHERE id = ?')->execute([$id]);
        $msg = 'Kota dihapus.';
    } catch (PDOException $e) {
        $err = $e->getCode() === '23000' ? 'Kota tidak bisa dihapus karena masih memiliki tempat cafe.' : 'Gagal menghapus kota.';
    }
} elseif (in_array($act, ['cafe_add', 'cafe_update'], true)) {
    $upd = $act === 'cafe_update';
    $cityId = (int)($_POST['city_id'] ?? 0);
    $name = trim($_POST['cafe_name'] ?? '');
    $address = trim($_POST['cafe_address'] ?? '');
    $phone = trim($_POST['cafe_phone'] ?? '');
    $hours = trim($_POST['cafe_hours'] ?? '') ?: '12:00 - 23:00';
    $active = isset($_POST['cafe_active']) ? 1 : 0;
    $cCheck = $pdo->prepare('SELECT 1 FROM cities WHERE id = ?');
    $cCheck->execute([$cityId]);
    if (!$cCheck->fetchColumn()) $err = 'Pilih kategori kota yang valid.';
    elseif ($name === '' || strlen($name) > 120) $err = 'Nama tempat cafe wajib diisi (maks 120 karakter).';
    elseif (strlen($address) > 200) $err = 'Alamat maksimal 200 karakter.';
    elseif (strlen($phone) > 40) $err = 'Nomor telepon maksimal 40 karakter.';
    elseif (strlen($hours) > 40) $err = 'Jam operasional maksimal 40 karakter.';
    else {
        if ($upd) {
            $pdo->prepare('UPDATE cafes SET city_id = ?, name = ?, address = ?, phone = ?, hours = ?, is_active = ? WHERE id = ?')
                ->execute([$cityId, $name, $address, $phone, $hours, $active, $id]);
        } else {
            $pdo->prepare('INSERT INTO cafes (city_id, name, address, phone, hours, is_active) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$cityId, $name, $address, $phone, $hours, $active]);
        }
        $msg = 'Tempat cafe "' . $name . '" ' . ($upd ? 'diperbarui.' : 'ditambahkan.');
    }
    if ($err && $upd) $_GET['edit_cafe'] = $id;
} elseif ($act === 'cafe_toggle') {
    $pdo->prepare('UPDATE cafes SET is_active = 1 - is_active WHERE id = ?')->execute([$id]);
    $msg = 'Status tempat cafe diubah.';
} elseif ($act === 'cafe_delete') {
    try {
        ensureOrdersStatusColumn($pdo);
        $chk = $pdo->prepare("SELECT COUNT(*) FROM orders o JOIN schedules s ON s.id = o.schedule_id WHERE s.cafe_id = ? AND o.payment_status = 'paid'");
        $chk->execute([$id]);
        $paidCnt = (int)$chk->fetchColumn();
        if ($paidCnt > 0) {
            $err = "Tempat cafe/bioskop tidak bisa dihapus karena terhubung ke {$paidCnt} transaksi tiket lunas. Nonaktifkan statusnya saja agar E-Ticket pelanggan tetap valid.";
        } else {
            $pdo->prepare('DELETE FROM cafes WHERE id = ?')->execute([$id]);
            $msg = 'Tempat cafe dihapus.';
        }
    } catch (PDOException $e) {
        $err = $e->getCode() === '23000' ? 'Tempat cafe tidak bisa dihapus karena masih memiliki menu khusus.' : 'Gagal menghapus tempat cafe.';
    }
} elseif (in_array($act, ['ticket_add', 'ticket_update'], true)) {
    $upd = $act === 'ticket_update';
    $cafeId = (int)($_POST['ticket_cafe_id'] ?? 0);
    $label = trim($_POST['ticket_label'] ?? '');
    $price = filter_var($_POST['ticket_price'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000000]]);
    $cCheck = $pdo->prepare('SELECT 1 FROM cafes WHERE id = ?');
    $cCheck->execute([$cafeId]);
    if (!$cCheck->fetchColumn()) $err = 'Pilih bioskop/cafe yang valid.';
    elseif ($label === '' || strlen($label) > 60) $err = 'Label hari/jenis tiket wajib diisi (maks 60 karakter).';
    elseif ($price === false) $err = 'Harga tiket harus angka rupiah 1 - 10.000.000.';
    else {
        if ($upd) { $pdo->prepare('UPDATE ticket_prices SET cafe_id = ?, label = ?, price = ? WHERE id = ?')->execute([$cafeId, $label, $price, $id]); }
        else { $pdo->prepare('INSERT INTO ticket_prices (cafe_id, label, price) VALUES (?, ?, ?)')->execute([$cafeId, $label, $price]); }
        $msg = 'Harga tiket "' . $label . '" ' . ($upd ? 'diperbarui.' : 'ditambahkan.');
    }
    if ($err && $upd) $_GET['edit_ticket'] = $id;
} elseif ($act === 'ticket_delete') {
    $pdo->prepare('DELETE FROM ticket_prices WHERE id = ?')->execute([$id]);
    $msg = 'Harga tiket dihapus.';

// --- Kelola Banner ---
} elseif (in_array($act, ['banner_add', 'banner_update'], true)) {
    $upd = $act === 'banner_update';
    $placement = $_POST['placement'] ?? '';
    $title = trim($_POST['banner_title'] ?? '');
    $urlIn = trim($_POST['banner_url'] ?? '');
    $active = isset($_POST['banner_active']) ? 1 : 0;
    $old = false;
    if ($upd) { $s = $pdo->prepare('SELECT image FROM banners WHERE id = ?'); $s->execute([$id]); $old = $s->fetchColumn(); }
    $image = $urlIn !== '' ? $urlIn : ($old ?: '');
    $replaced = $urlIn !== '' && $urlIn !== $old;

    if ($upd && $old === false) $err = 'Banner tidak ditemukan.';
    elseif (!in_array($placement, ['home', 'foodies'], true)) $err = 'Pilih penempatan Homepage atau Foodies.';
    elseif (strlen($title) > 120) $err = 'Judul banner maksimal 120 karakter.';
    elseif ($urlIn !== '' && !$validImgUrl($urlIn)) $err = 'URL gambar banner harus berupa link https:// atau path img/... yang valid.';
    elseif (!empty($_FILES['banner_image']['name'])) {
        $up = $uploadAdminImage($_FILES['banner_image'], 'banners');
        if ($up['err']) $err = $up['err'];
        else { $image = $up['path']; $replaced = true; }
    } elseif ($image === '' || strlen($image) > 255) {
        $err = 'Unggah file gambar atau isi URL gambar banner (maks 255 karakter).';
    }
    if (!$err) {
        if ($upd) {
            $pdo->prepare('UPDATE banners SET placement = ?, title = ?, image = ?, is_active = ? WHERE id = ?')
                ->execute([$placement, $title, $image, $active, $id]);
            if ($replaced && preg_match('#^img/banners/[0-9a-f]{16}\.(jpg|png|webp)$#', (string)$old)) @unlink(__DIR__ . '/../' . $old);
        } else {
            $pdo->prepare('INSERT INTO banners (placement, title, image, is_active) VALUES (?, ?, ?, ?)')
                ->execute([$placement, $title, $image, $active]);
        }
        $msg = 'Banner ' . ($upd ? 'diperbarui.' : 'ditambahkan.');
    } elseif ($upd) {
        $_GET['edit_banner'] = $id;
    }
} elseif ($act === 'banner_toggle') {
    $pdo->prepare('UPDATE banners SET is_active = 1 - is_active WHERE id = ?')->execute([$id]);
    $msg = 'Status banner diubah.';
} elseif ($act === 'banner_delete') {
    $s = $pdo->prepare('SELECT image FROM banners WHERE id = ?');
    $s->execute([$id]);
    $old = $s->fetchColumn();
    $pdo->prepare('DELETE FROM banners WHERE id = ?')->execute([$id]);
    if (preg_match('#^img/banners/[0-9a-f]{16}\.(jpg|png|webp)$#', (string)$old)) @unlink(__DIR__ . '/../' . $old);
    $msg = 'Banner dihapus.';

// --- Kelola Jadwal Tayang ---
} elseif (in_array($act, ['sched_add', 'sched_update'], true)) {
    $upd = $act === 'sched_update';
    $filmId = (int)($_POST['sched_film_id'] ?? 0);
    $cafeId = (int)($_POST['sched_cafe_id'] ?? 0);
    $studio = trim($_POST['sched_studio'] ?? '') ?: 'Studio 1';
    $sDate  = trim($_POST['sched_date'] ?? '');
    $eDate  = trim($_POST['sched_date_end'] ?? '');
    $active = isset($_POST['sched_active']) ? 1 : 0;
    $fOk = $pdo->prepare('SELECT duration FROM films WHERE id = ?'); $fOk->execute([$filmId]);
    $filmDurRaw = $fOk->fetchColumn();
    $filmDur = $filmDurRaw !== false ? (int)$filmDurRaw : 0;
    $cOk = $pdo->prepare('SELECT 1 FROM cafes WHERE id = ?'); $cOk->execute([$cafeId]);
    $dStart = DateTime::createFromFormat('!Y-m-d', $sDate);

    if ($filmDurRaw === false) $err = 'Pilih film yang valid.';
    elseif (!$cOk->fetchColumn()) $err = 'Pilih bioskop yang valid.';
    elseif (strlen($studio) > 40) $err = 'Nama studio maksimal 40 karakter.';
    elseif (!$dStart || $dStart->format('Y-m-d') !== $sDate) $err = 'Tanggal tayang tidak valid.';
    elseif ($upd) {
        $sTime = trim($_POST['sched_time'] ?? '');
        if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $sTime)) {
            $err = 'Jam tayang tidak valid.';
        } else {
            $normTime = strlen($sTime) === 5 ? $sTime . ':00' : $sTime;
            $slotSt = $pdo->prepare('SELECT s.id, s.show_time, f.duration, f.title FROM schedules s JOIN films f ON f.id = s.film_id WHERE s.cafe_id = ? AND LOWER(s.studio) = LOWER(?) AND s.show_date = ? AND s.id <> ?');
            $slotSt->execute([$cafeId, $studio, $sDate, $id]);
            $clash = null;
            foreach ($slotSt->fetchAll() as $ex) {
                if (schedulesOverlap($normTime, $filmDur, (string)$ex['show_time'], (int)$ex['duration'])) { $clash = $ex; break; }
            }
            if ($clash) {
                $err = 'Jadwal bentrok di ' . $studio . ': beririsan dengan "' . $clash['title'] . '" pukul ' . substr((string)$clash['show_time'], 0, 5) . ' (durasi ' . (int)$clash['duration'] . ' mnt + jeda 15 mnt).';
            } else {
                $pdo->prepare('UPDATE schedules SET film_id = ?, cafe_id = ?, studio = ?, show_date = ?, show_time = ?, is_active = ? WHERE id = ?')
                    ->execute([$filmId, $cafeId, $studio, $sDate, $normTime, $active, $id]);
                $msg = 'Jadwal tayang diperbarui.';
            }
        }
    } else {
        $dEnd = $eDate !== '' ? DateTime::createFromFormat('!Y-m-d', $eDate) : clone $dStart;
        if (!$dEnd || ($eDate !== '' && $dEnd->format('Y-m-d') !== $eDate) || $dEnd < $dStart) {
            $err = 'Rentang tanggal tidak valid (Sampai Tanggal harus >= Dari Tanggal).';
        } elseif ((int)$dStart->diff($dEnd)->days > 30) {
            $err = 'Rentang tanggal maksimal 31 hari sekaligus.';
        } else {
            $rawTimes = is_array($_POST['sched_times'] ?? null) ? $_POST['sched_times'] : [];
            $extra = trim((string)($_POST['sched_times_extra'] ?? ''));
            if ($extra !== '') {
                foreach (preg_split('/[\s,;]+/', $extra) as $et) if ($et !== '') $rawTimes[] = $et;
            }
            $times = [];
            foreach ($rawTimes as $t) {
                $t = trim((string)$t);
                if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) $times[$t] = $t . ':00';
                elseif ($t !== '') { $err = "Format jam tidak valid: {$t} (gunakan HH:MM, misal 14:30)."; break; }
            }
            ksort($times);
            if (!$err && !$times) $err = 'Pilih minimal 1 jam tayang.';
            if (!$err) {
                $slotSt = $pdo->prepare('SELECT s.show_time, f.duration FROM schedules s JOIN films f ON f.id = s.film_id WHERE s.cafe_id = ? AND LOWER(s.studio) = LOWER(?) AND s.show_date = ?');
                $ins = $pdo->prepare('INSERT INTO schedules (film_id, cafe_id, studio, show_date, show_time, is_active) VALUES (?, ?, ?, ?, ?, ?)');
                $added = 0; $skipped = 0;
                for ($cur = clone $dStart; $cur <= $dEnd; $cur->modify('+1 day')) {
                    $dayStr = $cur->format('Y-m-d');
                    $slotSt->execute([$cafeId, $studio, $dayStr]);
                    $daySlots = $slotSt->fetchAll();
                    foreach ($times as $normTime) {
                        $clash = false;
                        foreach ($daySlots as $ex) {
                            if (schedulesOverlap($normTime, $filmDur, (string)$ex['show_time'], (int)$ex['duration'])) { $clash = true; break; }
                        }
                        if ($clash) { $skipped++; continue; }
                        $ins->execute([$filmId, $cafeId, $studio, $dayStr, $normTime, $active]);
                        $daySlots[] = ['show_time' => $normTime, 'duration' => $filmDur];
                        $added++;
                    }
                }
                if ($added === 0 && $skipped > 0) $err = "Semua {$skipped} slot bentrok dengan jadwal/durasi film lain di {$studio} (termasuk jeda 15 menit).";
                else $msg = "{$added} jadwal tayang ditambahkan" . ($skipped ? " ({$skipped} slot dilewati karena bentrok durasi di {$studio})." : '.');
            }
        }
    }
    if ($err && $upd) $_GET['edit_sched'] = $id;
} elseif ($act === 'sched_toggle') {
    $pdo->prepare('UPDATE schedules SET is_active = 1 - is_active WHERE id = ?')->execute([$id]);
    $msg = 'Status jadwal tayang diubah.';
} elseif ($act === 'sched_delete') {
    ensureOrdersStatusColumn($pdo);
    $chk = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE schedule_id = ? AND payment_status = 'paid'");
    $chk->execute([$id]);
    $paidCnt = (int)$chk->fetchColumn();
    if ($paidCnt > 0) {
        $err = "Jadwal tidak bisa dihapus karena sudah ada {$paidCnt} transaksi tiket lunas. Gunakan tombol Sembunyikan (ikon mata) agar E-Ticket & hak ulasan pelanggan tetap valid.";
    } else {
        $pdo->prepare('DELETE FROM schedules WHERE id = ?')->execute([$id]);
        $msg = 'Jadwal tayang dihapus.';
    }
} elseif ($act === 'sched_delete_group') {
    $gf = (int)($_POST['g_film'] ?? 0);
    $gc = (int)($_POST['g_cafe'] ?? 0);
    $gs = trim((string)($_POST['g_studio'] ?? ''));
    $gd = trim((string)($_POST['g_date'] ?? ''));
    if ($gf > 0 && $gc > 0 && $gs !== '' && $gd !== '') {
        ensureOrdersStatusColumn($pdo);
        $chk = $pdo->prepare("SELECT COUNT(*) FROM orders o JOIN schedules s ON s.id = o.schedule_id WHERE s.film_id = ? AND s.cafe_id = ? AND LOWER(s.studio) = LOWER(?) AND s.show_date = ? AND o.payment_status = 'paid'");
        $chk->execute([$gf, $gc, $gs, $gd]);
        $paidCnt = (int)$chk->fetchColumn();
        if ($paidCnt > 0) {
            $err = "Grup jadwal hari tersebut tidak bisa dihapus karena sudah ada {$paidCnt} transaksi tiket lunas.";
        } else {
            $st = $pdo->prepare('DELETE FROM schedules WHERE film_id = ? AND cafe_id = ? AND LOWER(studio) = LOWER(?) AND show_date = ?');
            $st->execute([$gf, $gc, $gs, $gd]);
            $msg = $st->rowCount() . ' jadwal pada hari tersebut dihapus.';
        }
    }
} elseif ($act === 'sched_delete_past') {
    ensureOrdersStatusColumn($pdo);
    $st = $pdo->prepare("DELETE s FROM schedules s WHERE s.show_date < ? AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.schedule_id = s.id AND o.payment_status = 'paid')");
    $st->execute([date('Y-m-d')]);
    $msg = $st->rowCount() . ' jadwal lampau tanpa transaksi lunas berhasil dibersihkan.';

// --- Ulasan & Laporan ---
} elseif ($act === 'review_delete') {
    $pdo->prepare('DELETE FROM film_reviews WHERE id = ?')->execute([$id]);
    $msg = 'Ulasan berhasil dihapus.';
} elseif ($act === 'review_dismiss') {
    $pdo->prepare("UPDATE film_reviews SET report_count = 0, report_reason = '' WHERE id = ?")->execute([$id]);
    try { $pdo->prepare('DELETE FROM review_reports WHERE review_id = ?')->execute([$id]); } catch (Throwable $e) {}
    $msg = 'Laporan ulasan diabaikan.';

// --- Manajemen Pengguna ---
} elseif ($act === 'user_delete') {
    ensureOrdersStatusColumn($pdo);
    revokeTrustedDevices($pdo, $id);
    $pdo->prepare("DELETE FROM orders WHERE user_id = ? AND payment_status = 'pending'")->execute([$id]);
    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    $msg = 'Akun pengguna berhasil dihapus.';

// --- Kode Promo ---
} elseif (in_array($act, ['promo_add', 'promo_update'], true)) {
    ensurePromosTable($pdo);
    $upd   = $act === 'promo_update';
    $pCode = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', trim((string)($_POST['promo_code'] ?? ''))));
    $pType = ($_POST['promo_type'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent';
    $pVal  = (int)($_POST['promo_value'] ?? 0);
    $pMin  = max(0, (int)($_POST['promo_min'] ?? 0));
    $pMax  = max(0, (int)($_POST['promo_max'] ?? 0));
    $pExp  = trim((string)($_POST['promo_exp'] ?? ''));
    $pAct  = isset($_POST['promo_active']) ? 1 : 0;
    if ($pCode === '' || strlen($pCode) > 30) $err = 'Kode promo wajib diisi (maks 30 huruf/angka).';
    elseif ($pVal <= 0 || ($pType === 'percent' && $pVal > 90)) $err = $pType === 'percent' ? 'Diskon persen harus 1–90%.' : 'Nominal potongan harus > 0.';
    elseif ($pExp !== '' && !DateTime::createFromFormat('!Y-m-d', $pExp)) $err = 'Tanggal berlaku tidak valid.';
    else {
        try {
            if ($upd) {
                $pdo->prepare('UPDATE promos SET code = ?, discount_type = ?, discount_value = ?, min_subtotal = ?, max_discount = ?, expires_at = ?, is_active = ? WHERE id = ?')
                    ->execute([$pCode, $pType, $pVal, $pMin, $pMax, ($pExp ?: null), $pAct, $id]);
                $msg = "Kode promo {$pCode} diperbarui.";
            } else {
                $pdo->prepare('INSERT INTO promos (code, discount_type, discount_value, min_subtotal, max_discount, expires_at, is_active) VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$pCode, $pType, $pVal, $pMin, $pMax, ($pExp ?: null), $pAct]);
                $msg = "Kode promo {$pCode} ditambahkan.";
            }
        } catch (PDOException $e) {
            $err = 'Kode promo sudah terdaftar. Gunakan kode lain.';
        }
    }
    if ($err && $upd) $_GET['edit_promo'] = $id;
} elseif ($act === 'promo_toggle') {
    $pdo->prepare('UPDATE promos SET is_active = 1 - is_active WHERE id = ?')->execute([$id]);
    $msg = 'Status kode promo diubah.';
} elseif ($act === 'promo_delete') {
    $pdo->prepare('DELETE FROM promos WHERE id = ?')->execute([$id]);
    $msg = 'Kode promo dihapus.';
}

// Pola Post/Redirect/Get untuk semua aksi sukses agar menekan F5 tidak membuat data ganda.
if (!$err && $msg !== '') {
    $_SESSION['admin_flash'] = $msg;
    header('Location: index.php?tab=' . urlencode($tab));
    exit;
}
