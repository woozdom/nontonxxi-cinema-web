<?php
// Router utama panel admin: autentikasi, penguncian brute-force, CSRF, helper bersama, export CSV, dan pemuatan tab.
require __DIR__ . '/../api/db.php';
require __DIR__ . '/../api/auth_lib.php';
startUserSession();
$cfg = require __DIR__ . '/../api/config.php';

$h      = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
$rp     = fn($n) => 'Rp ' . number_format((int)$n, 0, ',', '.') . ',-';
$imgSrc = fn($s) => preg_match('#^https?://#i', (string)$s) ? (string)$s : '../' . (string)$s;
$validImgUrl = function (string $u): bool {
    if (preg_match('#^https?://#i', $u)) {
        return (bool)filter_var($u, FILTER_VALIDATE_URL) && !preg_match('/[\r\n<>"\s]/', $u);
    }
    return !str_contains($u, '..') && preg_match('#^img/[a-zA-Z0-9/_.-]+\.(jpg|jpeg|png|webp|jpe)$#i', $u) === 1;
};
$uploadAdminImage = function (array $file, string $subDir): array {
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $ext = ($file['error'] === UPLOAD_ERR_OK && $file['size'] <= 2 * 1024 * 1024)
        ? ($allowed[(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name'])] ?? null)
        : null;
    if (!$ext) return ['path' => null, 'err' => 'Gambar harus JPG, PNG, atau WebP, maksimal 2 MB.'];
    $dir = __DIR__ . "/../img/{$subDir}";
    is_dir($dir) || mkdir($dir, 0775, true);
    $name = bin2hex(random_bytes(8)) . ".{$ext}";
    return move_uploaded_file($file['tmp_name'], "{$dir}/{$name}")
        ? ['path' => "img/{$subDir}/{$name}", 'err' => '']
        : ['path' => null, 'err' => 'Gagal menyimpan file gambar.'];
};

$msg = $err = '';
if (isset($_SESSION['admin_flash'])) {
    $msg = $_SESSION['admin_flash'];
    unset($_SESSION['admin_flash']);
}

$tabs = [
    'dashboard' => 'Dashboard',
    'scan'      => 'Scan QR Check-In',
    'films'     => 'Manajemen Film',
    'menu'      => 'Manajemen Makanan',
    'locations' => 'Kota &amp; Cafe',
    'banners'   => 'Kelola Banner',
    'schedules' => 'Kelola Jadwal Tayang',
    'promos'    => 'Kode Promo',
    'reviews'   => 'Ulasan &amp; Laporan',
    'users'     => 'Manajemen Pengguna',
    'finance'   => 'Laporan Keuangan',
];
$tabRaw = $_POST['tab'] ?? $_GET['tab'] ?? 'dashboard';
$tab    = isset($tabs[$tabRaw]) ? $tabRaw : 'dashboard';

if (isset($_POST['logout'])) {
    if (empty($_SESSION['csrf']) || hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        unset($_SESSION['admin'], $_SESSION['csrf']);
        session_regenerate_id(true);
    }
    header('Location: index.php');
    exit;
}

if (isset($_POST['password'])) {
    $rlKey   = 'admin:' . clientIp();
    $pdoAuth = null;
    try { $pdoAuth = db(); } catch (Throwable $e) {}
    $lock = $pdoAuth ? checkRateLimit($pdoAuth, $rlKey) : 0;
    if ($lock > 0) {
        $err = 'Terlalu banyak percobaan gagal. Coba lagi dalam ' . ceil($lock / 60) . ' menit.';
    } else {
        $pwIn   = (string)$_POST['password'];
        $stored = (string)($cfg['admin_password'] ?? '');
        $pwOk   = preg_match('/^\$(2[aby]|argon2)/', $stored)
            ? password_verify($pwIn, $stored)
            : ($stored !== '' && hash_equals($stored, $pwIn));
        if ($pwOk) {
            if ($pdoAuth) clearRateLimit($pdoAuth, $rlKey);
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
            $_SESSION['csrf']  = bin2hex(random_bytes(16));
            header('Location: index.php');
            exit;
        }
        $locked = $pdoAuth ? recordRateLimitHit($pdoAuth, $rlKey, 5, 900, 900) : 0;
        $err    = $locked ? 'Terlalu banyak percobaan salah. Login admin dikunci 15 menit.' : 'Password salah.';
    }
}

$in = !empty($_SESSION['admin']);

if (!$in && ($_POST['action'] ?? '') === 'scan_checkin') {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(401);
    exit(json_encode(['status' => 'error', 'title' => 'SESI ADMIN HABIS', 'message' => 'Silakan login ulang ke Dashboard Admin.']));
}

if ($in && isset($_POST['action'])) {
    require __DIR__ . '/actions.php';
}

// Penyusun query filter keuangan (dipakai bersama oleh tab keuangan, total SQL terpisah, dan export CSV penuh)
$buildFinanceQuery = function (): array {
    $range  = in_array($_GET['f_range'] ?? 'all', ['all', 'today', '7d', '30d'], true) ? ($_GET['f_range'] ?? 'all') : 'all';
    $status = in_array($_GET['f_status'] ?? 'all', ['all', 'paid', 'pending'], true) ? ($_GET['f_status'] ?? 'all') : 'all';
    $type   = in_array($_GET['f_type'] ?? 'all', ['all', 'ticket', 'food'], true) ? ($_GET['f_type'] ?? 'all') : 'all';
    $q      = trim((string)($_GET['f_q'] ?? ''));
    $baseWhere  = [];
    $baseParams = [];
    if ($range === 'today') { $baseWhere[] = 'DATE(created_at) = CURDATE()'; }
    elseif ($range === '7d') { $baseWhere[] = 'created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)'; }
    elseif ($range === '30d') { $baseWhere[] = 'created_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)'; }
    if ($status !== 'all') { $baseWhere[] = 'payment_status = ?'; $baseParams[] = $status; }
    if ($q !== '') {
        $baseWhere[] = '(order_code LIKE ? OR cafe_name LIKE ? OR items_text LIKE ? OR method LIKE ?)';
        $like = '%' . $q . '%';
        array_push($baseParams, $like, $like, $like, $like);
    }
    $where  = $baseWhere;
    $params = $baseParams;
    if ($type === 'ticket') { $where[] = "order_type = 'ticket'"; }
    elseif ($type === 'food') { $where[] = "order_type <> 'ticket'"; }
    $baseWhereSql = $baseWhere ? ' WHERE ' . implode(' AND ', $baseWhere) : '';
    $whereSql     = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    return [$whereSql, $params, $baseWhereSql, $baseParams, $range, $status, $type, $q];
};

$reportedCount = 0;
if ($in) {
    syncFilmStatuses();
    ensureFilmsTrailerColumn();
    ensureOrdersStatusColumn();
    cleanupExpiredOrders();

    // Export CSV/Excel Laporan Keuangan (header harus dikirim sebelum output HTML)
    if ($tab === 'finance' && ($_GET['export'] ?? '') === 'csv') {
        [$whereSql, $params, , , , , $csvType] = $buildFinanceQuery();
        $st = db()->prepare("SELECT * FROM orders{$whereSql} ORDER BY id DESC");
        $st->execute($params);
        $rows = $st->fetchAll();
        $safeCsv = fn($v) => preg_match('/^[=+\-@]/', (string)$v) ? "'" . $v : (string)$v;
        $typeSuffix = $csvType === 'ticket' ? '-tiket' : ($csvType === 'food' ? '-foodies' : '');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="laporan-keuangan' . $typeSuffix . '-' . date('Y-m-d') . '.csv"');
        echo "\xEF\xBB\xBF";
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Tanggal', 'Kode Pesanan', 'Tipe', 'Lokasi', 'Metode Bayar', 'Pesanan', 'Status Bayar', 'Status Check-In', 'Total (Rp)']);
        foreach ($rows as $r) {
            $isTkt = ($r['order_type'] ?? 'food') === 'ticket';
            $isPd  = ($r['payment_status'] ?? 'paid') === 'paid';
            $ciTxt = !$isPd ? '-' : (!empty($r['redeemed_at'])
                ? ($isTkt ? 'Sudah Check-In' : 'Sudah Diambil') . ' (' . date('d/m H:i', strtotime((string)$r['redeemed_at'])) . ')'
                : ($isTkt ? 'Belum Check-In' : 'Belum Diambil'));
            fputcsv($out, [
                date('Y-m-d H:i', strtotime($r['created_at'])),
                $safeCsv($r['order_code']),
                $isTkt ? 'Tiket' : 'Foodies',
                $safeCsv($r['cafe_name']),
                $safeCsv($r['method']),
                $safeCsv($r['items_text']),
                $isPd ? 'Lunas' : 'Pending',
                $ciTxt,
                (int)$r['total'],
            ]);
        }
        fclose($out);
        exit;
    }

    try {
        $reportedCount = (int)db()->query('SELECT COUNT(*) FROM film_reviews WHERE report_count > 0')->fetchColumn();
    } catch (Throwable $e) {
        $reportedCount = 0;
    }
}
?><!doctype html>
<html lang="id" data-bs-theme="dark">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Admin – NontonXXI</title>
  <link href="/css/bootstrap.min.css" rel="stylesheet">
  <link href="/css/bootstrap-icons.min.css?v=2" rel="stylesheet">
  <link href="../css/style.css?v=7" rel="stylesheet">
  <link href="../css/admin.css?v=7" rel="stylesheet">
  <link rel="icon" type="image/svg+xml" href="/favicon.svg">
</head>
<body>
<?php if (!$in): ?>
<div class="admin-login">
  <div class="w-100" style="max-width: 380px">
    <div class="text-center mb-4"><a class="logo-nonton" href="../home.html" style="font-size: 2.2rem"><span class="script">Nonton</span>XXI</a></div>
    <?php if ($err): ?><div class="alert alert-danger"><?= $h($err) ?></div><?php endif; ?>
    <form method="post" class="admin-panel">
      <h1 class="h5 mb-3">Login Admin</h1>
      <label class="form-label" for="pw">Password admin</label>
      <input id="pw" name="password" type="password" class="form-control mb-3" required autofocus>
      <button class="btn btn-warning rounded-pill w-100">Masuk</button>
    </form>
  </div>
</div>
<?php else: ?>
<div class="admin-shell">
  <aside class="admin-sidebar">
    <div class="admin-brand"><a class="logo-nonton" href="../home.html"><span class="script">Nonton</span>XXI</a></div>
    <nav class="admin-nav" aria-label="Menu admin">
      <a href="index.php?tab=dashboard" class="<?= $tab === 'dashboard' ? 'active' : '' ?>"><img class="nav-ico" src="../img/admin/dashboard.png" alt="">Dashboard</a>
      <a href="index.php?tab=scan" class="<?= $tab === 'scan' ? 'active' : '' ?>"><i class="bi bi-qr-code-scan"></i>Scan QR Check-In</a>
      <a href="index.php?tab=films" class="<?= $tab === 'films' ? 'active' : '' ?>"><img class="nav-ico" src="../img/admin/film.png" alt="">Manajemen Film</a>
      <a href="index.php?tab=menu" class="<?= $tab === 'menu' ? 'active' : '' ?>"><img class="nav-ico" src="../img/admin/food.png" alt="">Manajemen Makanan</a>
      <a href="index.php?tab=locations" class="<?= $tab === 'locations' ? 'active' : '' ?>"><i class="bi bi-geo-alt-fill"></i>Kota &amp; Cafe</a>
      <a href="index.php?tab=banners" class="<?= $tab === 'banners' ? 'active' : '' ?>"><i class="bi bi-images"></i>Kelola Banner</a>
      <a href="index.php?tab=schedules" class="<?= $tab === 'schedules' ? 'active' : '' ?>"><img class="nav-ico" src="../img/admin/schedule.png" alt="">Kelola Jadwal Tayang</a>
      <a href="index.php?tab=promos" class="<?= $tab === 'promos' ? 'active' : '' ?>"><i class="bi bi-ticket-detailed-fill"></i>Kode Promo</a>
      <a href="index.php?tab=reviews" class="<?= $tab === 'reviews' ? 'active' : '' ?>"><i class="bi bi-flag-fill"></i>Ulasan &amp; Laporan<?php if ($reportedCount > 0): ?><span class="badge rounded-pill text-bg-danger ms-auto"><?= $reportedCount ?></span><?php endif; ?></a>
      <a href="index.php?tab=users" class="<?= $tab === 'users' ? 'active' : '' ?>"><i class="bi bi-people-fill"></i>Manajemen Pengguna</a>
      <a href="index.php?tab=finance" class="<?= $tab === 'finance' ? 'active' : '' ?>"><img class="nav-ico" src="../img/admin/finance.png" alt="">Laporan Keuangan</a>
    </nav>
    <div class="admin-profile">
      <div class="d-flex align-items-center gap-3 mb-3">
        <div class="admin-avatar" aria-hidden="true"><i class="bi bi-person-fill"></i></div>
        <div class="lh-sm">
          <div class="fw-bold text-white">Halo, Admin</div>
          <small class="text-body-secondary">Administrator</small>
        </div>
      </div>
      <form method="post"><input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>"><button name="logout" value="1" class="btn btn-sm btn-outline-light rounded-pill w-100">Keluar</button></form>
    </div>
  </aside>

  <main class="admin-main">
    <h1 class="admin-title"><?= $tabs[$tab] ?></h1>
    <?php if ($msg): ?><div class="alert alert-success no-print"><?= $h($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="alert alert-danger no-print"><?= $h($err) ?></div><?php endif; ?>
    <?php if ($tab === 'dashboard' && $reportedCount > 0): ?>
      <div class="alert alert-danger d-flex flex-wrap justify-content-between align-items-center gap-2 no-print">
        <span><i class="bi bi-bell-fill me-2"></i><strong>Notifikasi Laporan:</strong> Ada <strong><?= $reportedCount ?> ulasan</strong> yang dilaporkan pengguna.</span>
        <a href="index.php?tab=reviews" class="btn btn-sm btn-danger rounded-pill px-3">Lihat &amp; Moderasi</a>
      </div>
    <?php endif; ?>

<?php if (in_array($tab, ['dashboard', 'finance'], true)): ?>
  <?php require __DIR__ . "/{$tab}.php"; ?>
<?php else: ?>
    <div class="admin-panel">
      <?php require __DIR__ . "/{$tab}.php"; ?>
    </div>
<?php endif; ?>
  </main>
</div>
<?php endif; ?>
</body>
</html>
