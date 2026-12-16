<?php
require __DIR__ . '/api/db.php';
require __DIR__ . '/api/auth_lib.php';
startUserSession();

$isAdmin = !empty($_SESSION['admin']) && !empty($_SESSION['csrf']);
$code    = trim((string)($_POST['code'] ?? $_GET['code'] ?? ''));
$order   = null;
$dbErr   = null;
$flash   = '';

// Check-in satu kali khusus Admin (mencegah screenshot QR dipakai berulang).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'checkin') {
    if (!$isAdmin || !hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Akses check-in hanya untuk admin yang sedang login.');
    }
    if ($code !== '') {
        try {
            $pdo = db();
            ensureOrdersStatusColumn($pdo);
            $chk = $pdo->prepare(
                'SELECT o.order_type, s.show_date, s.show_time, f.duration AS film_duration
                 FROM orders o
                 LEFT JOIN schedules s ON s.id = o.schedule_id
                 LEFT JOIN films f ON f.id = s.film_id
                 WHERE o.order_code = ?
                 ORDER BY o.id DESC
                 LIMIT 1'
            );
            $chk->execute([$code]);
            $meta = $chk->fetch();
            if ($meta && ($meta['order_type'] ?? '') === 'ticket') {
                $win = ticketCheckinWindow((string)($meta['show_date'] ?? ''), (string)($meta['show_time'] ?? ''), (int)($meta['film_duration'] ?? 0));
                if ($win['status'] === 'too_early') {
                    header('Location: cek-tiket.php?code=' . rawurlencode($code) . '&early=1');
                    exit;
                }
                if ($win['status'] === 'expired') {
                    header('Location: cek-tiket.php?code=' . rawurlencode($code) . '&expired=1');
                    exit;
                }
            }
            $st = $pdo->prepare("UPDATE orders SET redeemed_at = NOW() WHERE order_code = ? AND payment_status = 'paid' AND redeemed_at IS NULL");
            $st->execute([$code]);
            $flag = $st->rowCount() === 1 ? 'checked=1' : 'already=1';
            header('Location: cek-tiket.php?code=' . rawurlencode($code) . '&' . $flag);
            exit;
        } catch (Throwable $e) {
            $dbErr = 'Gagal memproses check-in tiket.';
        }
    }
}

if ($code !== '' && !$dbErr) {
    try {
        $pdo = db();
        ensureOrdersStatusColumn($pdo);
        cleanupExpiredOrders($pdo);
        $stmt = $pdo->prepare(
            'SELECT o.*, u.name AS user_name, u.email AS user_email,
                    s.studio, s.show_date, s.show_time, f.title AS film_title, f.poster AS film_poster, f.format AS film_format, f.age_rating, f.duration AS film_duration
             FROM orders o
             LEFT JOIN users u ON u.id = o.user_id
             LEFT JOIN schedules s ON s.id = o.schedule_id
             LEFT JOIN films f ON f.id = s.film_id
             WHERE o.order_code = ?
             ORDER BY o.id DESC
             LIMIT 1'
        );
        $stmt->execute([$code]);
        $order = $stmt->fetch() ?: null;
        // Cek ulang status Midtrans secara live bila pesanan masih pending agar pembayaran Simulator otomatis terbarui.
        if ($order && ($order['payment_status'] ?? 'paid') === 'pending') {
            $mt  = midtransOrderStatus((string)$order['order_code']);
            $tx  = (string)($mt['transaction_status'] ?? '');
            $fr  = (string)($mt['fraud_status'] ?? 'accept');
            $amt = (int)round((float)($mt['gross_amount'] ?? 0));
            if (($tx === 'settlement' || ($tx === 'capture' && $fr === 'accept')) && ($amt <= 0 || $amt === (int)$order['total'])) {
                $upd = $pdo->prepare("UPDATE orders SET payment_status = 'paid', expires_at = NULL, snap_token = NULL WHERE id = ? AND payment_status <> 'paid'");
                $upd->execute([(int)$order['id']]);
                if ($upd->rowCount() === 1 && !empty($order['user_email'])) {
                    @sendPaidOrderEmail($pdo, $order, (string)($order['user_name'] ?: 'Pelanggan'), (string)$order['user_email']);
                }
                $order['payment_status'] = 'paid';
            } elseif (in_array($tx, ['cancel', 'deny', 'expire'], true)) {
                $pdo->prepare("DELETE FROM orders WHERE id = ? AND payment_status = 'pending'")->execute([(int)$order['id']]);
                $order = null;
            }
        }
    } catch (Throwable $e) {
        $dbErr = 'Gagal terhubung ke database.';
    }
}

if (!empty($_GET['checked'])) $flash = 'Check-in berhasil dicatat! QR tiket ini kini berstatus SUDAH DIGUNAKAN.';
elseif (!empty($_GET['already'])) $flash = 'Tiket ini sudah pernah di-check-in sebelumnya atau belum lunas.';
elseif (!empty($_GET['early'])) $flash = 'Check-in ditolak: belum waktunya masuk studio (check-in dibuka 1 jam sebelum jam tayang).';
elseif (!empty($_GET['expired'])) $flash = 'Check-in ditolak: jam tayang film untuk tiket ini telah selesai.';

$h          = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$rp         = fn($n) => 'Rp ' . number_format((int)$n, 0, ',', '.') . ',-';
$isTicket   = $order && ($order['order_type'] ?? '') === 'ticket';
$isPaid     = $order && ($order['payment_status'] ?? 'paid') === 'paid';
$isRedeemed = $order && !empty($order['redeemed_at']);
$ciWin      = ($isTicket && $isPaid && !$isRedeemed)
    ? ticketCheckinWindow((string)($order['show_date'] ?? ''), (string)($order['show_time'] ?? ''), (int)($order['film_duration'] ?? 0))
    : ['status' => 'ok', 'open_at' => null, 'close_at' => null];
$isTooEarly = $ciWin['status'] === 'too_early';
$isExpired  = $ciWin['status'] === 'expired';
?>
<!doctype html>
<html lang="id" data-bs-theme="dark">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Verifikasi Tiket – NontonXXI</title>
  <link href="/css/bootstrap.min.css" rel="stylesheet">
  <link href="/css/bootstrap-icons.min.css?v=2" rel="stylesheet">
  <link href="/css/style.css?v=7" rel="stylesheet">
  <link rel="icon" type="image/svg+xml" href="/favicon.svg">
</head>
<body>
  <nav class="top-nav no-print">
    <div class="container py-2 d-flex justify-content-between align-items-center gap-2" style="max-width: 680px">
      <a class="logo-nonton" href="/home.html"><span class="script">Nonton</span>XXI</a>
      <div class="d-flex gap-2">
        <?php if ($isAdmin): ?><a href="/admin/index.php?tab=finance" class="btn btn-outline-warning btn-sm rounded-pill px-3">Admin</a><?php endif; ?>
        <a href="/home.html" class="btn btn-outline-light btn-sm rounded-pill px-3">Beranda</a>
      </div>
    </div>
  </nav>

  <main class="container py-4 pb-5" style="max-width: 600px">
    <h1 class="h4 text-center mb-3 no-print" style="font-family: var(--font-heading)">Verifikasi Tiket &amp; Pesanan</h1>

    <form method="get" class="input-group mb-4 no-print">
      <input type="text" name="code" class="form-control" placeholder="Masukkan Kode Booking (misal TKT-... atau XXI-...)" value="<?= $h($code) ?>" required>
      <button class="btn btn-warning fw-semibold px-4" type="submit">Cek</button>
    </form>

    <?php if ($flash): ?>
      <div class="alert <?= !empty($_GET['checked']) ? 'alert-success' : 'alert-warning' ?> small no-print"><?= $h($flash) ?></div>
    <?php endif; ?>

    <?php if ($dbErr): ?>
      <div class="alert alert-danger"><?= $h($dbErr) ?></div>
    <?php elseif ($order): ?>
      <article class="invoice-card">
        <div class="d-flex justify-content-between align-items-center gap-2 mb-3">
          <div class="d-flex align-items-center gap-2">
            <?php if ($isRedeemed): ?>
              <i class="bi bi-check2-all fs-3 text-info"></i>
              <div>
                <div class="fw-bold text-info">SUDAH DIGUNAKAN (CHECK-IN)</div>
                <div class="small text-body-secondary">Dicatat masuk pada <?= $h(date('d M Y, H:i', strtotime((string)$order['redeemed_at']))) ?> WIB</div>
              </div>
            <?php elseif ($isExpired): ?>
              <i class="bi bi-clock-history fs-3 text-secondary"></i>
              <div>
                <div class="fw-bold text-secondary">JADWAL SUDAH BERLALU</div>
                <div class="small text-body-secondary">Lunas, namun jam tayang studio telah lewat</div>
              </div>
            <?php elseif ($isPaid): ?>
              <i class="bi bi-patch-check-fill fs-3 text-success"></i>
              <div>
                <div class="fw-bold text-success"><?= $isTicket ? 'TIKET VALID' : 'PESANAN VALID' ?></div>
                <div class="small text-body-secondary">Lunas &amp; siap digunakan di sistem NontonXXI</div>
              </div>
            <?php else: ?>
              <i class="bi bi-hourglass-split fs-3 text-warning"></i>
              <div>
                <div class="fw-bold text-warning">MENUNGGU PEMBAYARAN</div>
                <div class="small text-body-secondary">Belum dilunasi — selesaikan pembayaran di Midtrans</div>
              </div>
            <?php endif; ?>
          </div>
          <span class="badge rounded-pill <?= $isRedeemed ? 'text-bg-info' : ($isPaid ? 'text-bg-warning' : 'text-bg-secondary') ?> px-3 py-2"><?= $isTicket ? 'E-TICKET' : 'FOODIES' ?></span>
        </div>

        <?php if ($isAdmin && $isPaid && !$isRedeemed && !$isExpired): ?>
          <?php if ($isTooEarly): ?>
            <div class="p-3 rounded-3 mb-3 small no-print" style="background:rgba(207,161,28,.1);border:1px solid rgba(207,161,28,.4)">
              <strong class="text-warning"><i class="bi bi-clock-history me-1"></i>Belum Waktunya Check-In</strong>
              <div class="text-body-secondary">Pintu check-in dibuka mulai <strong class="text-white"><?= $h(date('d M Y, H:i', $ciWin['open_at'])) ?> WIB</strong> (1 jam sebelum jadwal tayang).</div>
            </div>
          <?php else: ?>
            <form method="post" action="cek-tiket.php" class="p-3 rounded-3 mb-3 d-flex flex-wrap justify-content-between align-items-center gap-2 no-print" style="background:rgba(207,161,28,.12);border:1px solid rgba(207,161,28,.45)">
              <input type="hidden" name="action" value="checkin">
              <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>">
              <input type="hidden" name="code" value="<?= $h($order['order_code']) ?>">
              <div class="small"><strong class="text-warning"><i class="bi bi-shield-check me-1"></i>Mode Petugas Admin</strong><div class="text-body-secondary">Konfirmasi agar QR tidak bisa dipakai ulang.</div></div>
              <button type="submit" class="btn btn-success btn-sm rounded-pill px-3 fw-semibold" onclick="return confirm('Tandai <?= $isTicket ? 'tiket ini sudah masuk studio' : 'pesanan Foodies ini sudah diambil' ?>?')"><i class="bi bi-check-circle me-1"></i><?= $isTicket ? 'Tandai Sudah Masuk' : 'Tandai Sudah Diambil' ?></button>
            </form>
          <?php endif; ?>
        <?php endif; ?>

        <?php if ($isTicket && !empty($order['film_title'])): ?>
          <div class="d-flex gap-3 align-items-center p-2 rounded-3 mb-3" style="background: rgba(255,255,255,.04)">
            <?php if (!empty($order['film_poster'])): ?>
              <img src="<?= $h($order['film_poster']) ?>" alt="<?= $h($order['film_title']) ?>" width="56" height="84" style="object-fit:cover;border-radius:.5rem">
            <?php endif; ?>
            <div>
              <div class="fw-bold"><?= $h($order['film_title']) ?></div>
              <div class="small text-body-secondary">
                <?= $h($order['studio'] ?: 'Studio 1') ?>
                <?php if (!empty($order['show_date'])): ?>
                  · <?= $h(date('d M Y', strtotime($order['show_date']))) ?> <?= $h(substr((string)$order['show_time'], 0, 5)) ?>
                <?php endif; ?>
              </div>
              <?php if (!empty($order['film_format']) || !empty($order['age_rating'])): ?>
                <div class="small mt-1" style="color: var(--gold)"><?= $h(trim(($order['film_format'] ?? '') . ' · ' . ($order['age_rating'] ?? ''), ' ·')) ?></div>
              <?php endif; ?>
            </div>
          </div>
        <?php endif; ?>

        <hr class="inv-dash">
        <dl class="inv-rows">
          <div><dt>Kode Booking</dt><dd class="fw-semibold"><?= $h($order['order_code']) ?></dd></div>
          <div><dt><?= $isTicket ? 'Bioskop' : 'Lokasi Cafe' ?></dt><dd><?= $h($order['cafe_name']) ?></dd></div>
          <?php if ($isTicket && !empty($order['seats'])): ?>
            <div><dt>Nomor Kursi</dt><dd class="fw-bold" style="color: var(--gold)"><?= $h($order['seats']) ?></dd></div>
          <?php endif; ?>
          <div><dt>Rincian</dt><dd><?= $h($order['items_text']) ?></dd></div>
          <div><dt>Metode Bayar</dt><dd><?= $h($order['method']) ?></dd></div>
          <div><dt>Waktu Transaksi</dt><dd><?= $h(date('d M Y, H:i', strtotime($order['created_at']))) ?></dd></div>
          <div class="fs-5 fw-bold mt-2"><dt class="text-white">Total Bayar</dt><dd style="color: var(--gold)"><?= $rp($order['total']) ?></dd></div>
        </dl>
      </article>
      <div class="text-center mt-3 no-print">
        <button type="button" class="btn btn-warning rounded-pill px-4 fw-semibold" onclick="window.print()"><i class="bi bi-printer me-1"></i>Cetak Invoice</button>
      </div>
    <?php elseif ($code !== ''): ?>
      <div class="invoice-card text-center py-4">
        <i class="bi bi-x-circle-fill fs-1 text-danger d-block mb-2"></i>
        <h2 class="h5 mb-1">Kode Tidak Ditemukan</h2>
        <p class="small text-body-secondary mb-0">Kode <strong><?= $h($code) ?></strong> tidak terdaftar atau sudah kedaluwarsa di database NontonXXI.</p>
      </div>
    <?php endif; ?>
  </main>
</body>
</html>
