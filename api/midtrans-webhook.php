<?php
// Webhook notifikasi pembayaran Midtrans server-to-server (memverifikasi signature_key SHA-512).
require __DIR__ . '/db.php';
require __DIR__ . '/auth_lib.php';

header('Content-Type: application/json; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('{"error":"Method not allowed"}'); }

$cfgAll    = require __DIR__ . '/config.php';
$serverKey = trim((string)($cfgAll['midtrans']['server_key'] ?? ''));
$in        = json_decode(file_get_contents('php://input'), true) ?: [];

$orderId     = (string)($in['order_id'] ?? '');
$statusCode  = (string)($in['status_code'] ?? '');
$grossAmount = (string)($in['gross_amount'] ?? '');
$signature   = (string)($in['signature_key'] ?? '');
$txStatus    = (string)($in['transaction_status'] ?? '');
$fraudStatus = (string)($in['fraud_status'] ?? 'accept');

if ($orderId === '' || $serverKey === '' || $signature === '') {
    http_response_code(400);
    exit('{"error":"Payload tidak valid"}');
}

// Verifikasi signature SHA-512 resmi Midtrans: sha512(order_id + status_code + gross_amount + ServerKey).
$expected = hash('sha512', $orderId . $statusCode . $grossAmount . $serverKey);
if (!hash_equals($expected, $signature)) {
    http_response_code(403);
    exit('{"error":"Invalid signature"}');
}

try {
    $pdo = db();
    ensureOrdersStatusColumn($pdo);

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
    $st->execute([$orderId]);
    $ord = $st->fetch();
    if (!$ord) {
        echo '{"ok":true,"note":"order not found"}';
        exit;
    }

    $isPaid   = $txStatus === 'settlement' || ($txStatus === 'capture' && $fraudStatus === 'accept');
    $isFail   = in_array($txStatus, ['cancel', 'deny', 'expire'], true);
    $mtAmount = (int)round((float)$grossAmount);

    if ($isPaid && ($mtAmount <= 0 || $mtAmount === (int)$ord['total'])) {
        // Ubah status secara atomik agar callback browser + webhook yang bersamaan tidak mengirim email ganda.
        $upd = $pdo->prepare("UPDATE orders SET payment_status = 'paid', expires_at = NULL, snap_token = NULL WHERE id = ? AND payment_status <> 'paid'");
        $upd->execute([(int)$ord['id']]);
        if ($upd->rowCount() === 1 && !empty($ord['user_email'])) {
            @sendPaidOrderEmail($pdo, $ord, (string)($ord['user_name'] ?: 'Pelanggan'), (string)$ord['user_email']);
        }
    } elseif ($txStatus === 'pending' && ($ord['payment_status'] ?? 'pending') === 'pending') {
        // Pertahankan masa tahan singkat awal (sinkron expiry Midtrans 15m + grace 2m) agar VA belum bayar tidak mengunci kursi 24 jam.
        $pdo->prepare("UPDATE orders SET expires_at = COALESCE(expires_at, DATE_ADD(NOW(), INTERVAL 17 MINUTE)) WHERE id = ? AND payment_status = 'pending'")
            ->execute([(int)$ord['id']]);
    } elseif ($isFail && ($ord['payment_status'] ?? 'pending') === 'pending') {
        // Lepas kursi otomatis jika transaksi pending kedaluwarsa atau dibatalkan.
        $pdo->prepare("DELETE FROM orders WHERE id = ? AND payment_status = 'pending'")->execute([(int)$ord['id']]);
    }

    echo '{"ok":true}';
} catch (Throwable $e) {
    http_response_code(500);
    echo '{"error":"Webhook error"}';
}
