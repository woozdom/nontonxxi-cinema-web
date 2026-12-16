<?php
// API Pesanan: GET mengembalikan riwayat pesanan akun yang login; POST memverifikasi draft pesanan ke Midtrans dan menandainya lunas secara atomik.
require __DIR__ . '/db.php';
require __DIR__ . '/auth_lib.php';

startUserSession();
header('Content-Type: application/json; charset=utf-8');

$pdo = db();
ensureOrdersStatusColumn($pdo);
cleanupExpiredOrders($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (empty($_SESSION['user']['id'])) {
        echo '[]';
        exit;
    }
    try {
        $st = $pdo->prepare(
            'SELECT o.order_code, o.order_type, o.schedule_id, o.seats, o.cafe_name, o.method, o.items_text,
                    o.total, o.payment_status, o.expires_at, o.snap_token, o.redeemed_at, o.created_at,
                    s.film_id, s.studio, s.show_date, s.show_time, f.title AS film_title
             FROM orders o
             LEFT JOIN schedules s ON s.id = o.schedule_id
             LEFT JOIN films f ON f.id = s.film_id
             WHERE o.user_id = ?
             ORDER BY o.id DESC
             LIMIT 50'
        );
        $st->execute([(int)$_SESSION['user']['id']]);
        $rows = $st->fetchAll();
        $reviewed = [];
        try {
            $rv = $pdo->prepare('SELECT film_id FROM film_reviews WHERE user_id = ?');
            $rv->execute([(int)$_SESSION['user']['id']]);
            foreach ($rv->fetchAll(PDO::FETCH_COLUMN) as $fid) $reviewed[(int)$fid] = true;
        } catch (Throwable $e) {}
        foreach ($rows as &$r) {
            $r['has_reviewed'] = !empty($r['film_id']) && !empty($reviewed[(int)$r['film_id']]) ? 1 : 0;
        }
        unset($r);
        echo json_encode($rows, JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        echo '[]';
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('{"error":"Method not allowed"}'); }
enforceSameOriginPost();
if (empty($_SESSION['user']['id'])) {
    http_response_code(401);
    exit('{"error":"Silakan masuk terlebih dahulu untuk memverifikasi pesanan."}');
}

$d    = json_decode(file_get_contents('php://input'), true) ?: [];
$code = preg_replace('/[^A-Za-z0-9_-]/', '', trim((string)($d['order_code'] ?? '')));
if ($code === '' || strlen($code) > 40) {
    http_response_code(400);
    exit('{"error":"Kode pesanan tidak valid."}');
}

// 1. Pesanan WAJIB sudah dibuat secara otoritatif oleh server di api/midtrans.php (mencegah manipulasi item/kursi/total).
$st = $pdo->prepare(
    'SELECT o.*, u.name AS user_name, u.email AS user_email,
            s.studio, s.show_date, s.show_time, f.title AS film_title
     FROM orders o
     LEFT JOIN users u ON u.id = o.user_id
     LEFT JOIN schedules s ON s.id = o.schedule_id
     LEFT JOIN films f ON f.id = s.film_id
     WHERE o.order_code = ?
     LIMIT 1'
);
$st->execute([$code]);
$ord = $st->fetch();
if (!$ord) {
    http_response_code(404);
    exit('{"error":"Pesanan tidak ditemukan atau batas waktu kursi sudah habis. Silakan buat pesanan baru."}');
}
if (!empty($ord['user_id']) && (int)$ord['user_id'] !== (int)$_SESSION['user']['id']) {
    http_response_code(403);
    exit('{"error":"Pesanan ini bukan milik akun kamu."}');
}

// Sudah terkonfirmasi lunas sebelumnya (mis. oleh webhook Midtrans sesaat sebelumnya).
if (($ord['payment_status'] ?? '') === 'paid') {
    echo json_encode(['status' => 'success', 'payment_status' => 'paid', 'email_sent' => false]);
    exit;
}

// 2. Verifikasi status transaksi & nominal asli langsung ke Midtrans v2 Status API.
$mt          = midtransOrderStatus($code);
$txStatus    = (string)($mt['transaction_status'] ?? '');
$fraudStatus = (string)($mt['fraud_status'] ?? 'accept');
$mtAmount    = (int)round((float)($mt['gross_amount'] ?? 0));

$isPaid = $txStatus === 'settlement' || ($txStatus === 'capture' && $fraudStatus === 'accept');
$isFail = in_array($txStatus, ['cancel', 'deny', 'expire'], true);

if ($isFail) {
    $pdo->prepare("DELETE FROM orders WHERE id = ? AND payment_status = 'pending'")->execute([(int)$ord['id']]);
    unset($_SESSION['draft_orders'][$code]);
    http_response_code(402);
    exit('{"error":"Transaksi dibatalkan atau kedaluwarsa di Midtrans."}');
}
if (!$isPaid && $txStatus !== 'pending') {
    http_response_code(402);
    exit('{"error":"Transaksi belum terverifikasi di Midtrans."}');
}
if ($mtAmount > 0 && $mtAmount !== (int)$ord['total']) {
    http_response_code(400);
    exit('{"error":"Nominal pembayaran Midtrans tidak sesuai dengan pesanan."}');
}

$userId      = !empty($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null;
$payStatus   = $isPaid ? 'paid' : 'pending';
$shouldEmail = false;

try {
    if ($isPaid) {
        // Transisi atomik: hanya request yang mengubah pending -> paid yang mengirim email E-Ticket (anti email dobel dengan webhook).
        $upd = $pdo->prepare("UPDATE orders SET payment_status = 'paid', expires_at = NULL, snap_token = NULL, user_id = COALESCE(user_id, ?) WHERE id = ? AND payment_status <> 'paid'");
        $upd->execute([$userId, (int)$ord['id']]);
        $shouldEmail = $upd->rowCount() === 1;
        unset($_SESSION['draft_orders'][$code]);
    } else {
        // Pertahankan masa tahan singkat awal (sinkron expiry Midtrans 15m + grace 2m) agar VA belum bayar tidak mengunci kursi 24 jam.
        $pdo->prepare("UPDATE orders SET expires_at = COALESCE(expires_at, DATE_ADD(NOW(), INTERVAL 17 MINUTE)), user_id = COALESCE(user_id, ?) WHERE id = ? AND payment_status = 'pending'")
            ->execute([$userId, (int)$ord['id']]);
    }
} catch (Throwable $e) {
    http_response_code(500);
    exit('{"error":"Gagal memperbarui status pesanan."}');
}

$emailSent = false;
if ($shouldEmail) {
    $uName  = (string)($_SESSION['user']['name'] ?? $ord['user_name'] ?? 'Pelanggan');
    $uEmail = (string)($_SESSION['user']['email'] ?? $ord['user_email'] ?? '');
    $emailSent = sendPaidOrderEmail($pdo, $ord, $uName, $uEmail);
}

echo json_encode(['status' => 'success', 'payment_status' => $payStatus, 'email_sent' => $emailSent]);
