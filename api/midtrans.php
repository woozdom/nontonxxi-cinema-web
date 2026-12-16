<?php
// GET mengembalikan URL Snap & client_key dinamis; POST memvalidasi seluruh data dari DB, mengunci kursi secara atomik, membuat order pending, lalu meminta token Snap Midtrans.
require __DIR__ . '/db.php';
require __DIR__ . '/auth_lib.php';
startUserSession();
$cfg = (require __DIR__ . '/config.php')['midtrans'] ?? [];
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $snapUrl = !empty($cfg['is_production'])
        ? 'https://app.midtrans.com/snap/snap.js'
        : 'https://app.sandbox.midtrans.com/snap/snap.js';
    echo json_encode([
        'client_key'    => trim((string)($cfg['client_key'] ?? '')),
        'snap_url'      => $snapUrl,
        'is_production' => !empty($cfg['is_production']),
    ]);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('{"error":"Method not allowed"}'); }
enforceSameOriginPost();
if (empty($_SESSION['user']['id'])) {
    http_response_code(401);
    exit(json_encode(['error' => 'Silakan masuk terlebih dahulu untuk melakukan pemesanan.', 'need_login' => true]));
}

$serverKey = trim((string)($cfg['server_key'] ?? ''));
if ($serverKey === '' || str_contains($serverKey, 'TEMPEL_SERVER_KEY')) {
    http_response_code(500);
    exit(json_encode(['error' => 'Midtrans Server Key belum diisi di api/config.php']));
}
if (!function_exists('curl_init')) {
    http_response_code(500);
    exit(json_encode(['error' => 'Ekstensi PHP curl belum aktif di cPanel (Select PHP Version → Extensions).']));
}

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$type     = ($in['type'] ?? 'food') === 'ticket' ? 'ticket' : 'food';
$method   = (string)($in['method'] ?? '');
$prevCode = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($in['prev_order_code'] ?? ''));

$payMap = [
    'qris'       => ['enabled' => ['other_qris', 'gopay'], 'label' => 'QRIS'],
    'bca_va'     => ['enabled' => ['bca_va'],              'label' => 'BCA Virtual Account'],
    'mandiri_va' => ['enabled' => ['echannel'],            'label' => 'Mandiri Virtual Account'],
];
if (!isset($payMap[$method])) {
    http_response_code(400);
    exit(json_encode(['error' => 'Pilih metode pembayaran yang valid.']));
}

$pdo = db();
ensureOrdersStatusColumn($pdo);
cleanupExpiredOrders($pdo);
syncFilmStatuses($pdo);

$items     = [];
$subtotal  = 0;
$schedId   = null;
$seatsList = [];
$seatsStr  = '';
$cafeLabel = '';
$itemsText = '';

if ($type === 'ticket') {
    $schedId = (int)($in['schedule_id'] ?? 0);
    $rawSeats = is_array($in['seats'] ?? null) ? $in['seats'] : [];
    foreach ($rawSeats as $s) {
        $s = strtoupper(trim((string)$s));
        if (preg_match('/^[A-F](?:[1-9]|1[0-2])$/', $s)) $seatsList[$s] = true;
    }
    $seatsList = array_keys($seatsList);
    natsort($seatsList);
    $seatsList = array_values($seatsList);
    if ($schedId <= 0 || !$seatsList || count($seatsList) > 8) {
        http_response_code(400);
        exit(json_encode(['error' => 'Data jadwal atau kursi tidak valid (maksimal 8 kursi).']));
    }

    // Validasi otoritatif dari DB: jadwal, film (sedang tayang atau pre-sale), dan bioskop harus aktif & belum lewat.
    $ss = $pdo->prepare(
        "SELECT s.id, s.film_id, s.cafe_id, s.studio, s.show_date, s.show_time,
                f.title AS film_title, c.name AS cafe_name
         FROM schedules s
         JOIN films f ON f.id = s.film_id
         JOIN cafes c ON c.id = s.cafe_id
         WHERE s.id = ? AND s.is_active = 1 AND f.is_active = 1 AND c.is_active = 1
           AND f.status IN ('now_playing', 'coming_soon')
           AND (s.show_date > CURDATE() OR (s.show_date = CURDATE() AND s.show_time >= CURTIME()))
         LIMIT 1"
    );
    $ss->execute([$schedId]);
    $sched = $ss->fetch();
    if (!$sched) {
        http_response_code(400);
        exit(json_encode(['error' => 'Jadwal tayang tidak ditemukan atau sudah dimulai.']));
    }

    $ps = $pdo->prepare('SELECT label, price FROM ticket_prices WHERE cafe_id = ? ORDER BY id');
    $ps->execute([(int)$sched['cafe_id']]);
    $unit = computeTicketUnitPrice($ps->fetchAll(), (string)$sched['show_date']);

    $qty       = count($seatsList);
    $subtotal  = $unit * $qty;
    $seatsStr  = implode(', ', $seatsList);
    $cafeLabel = $sched['cafe_name'] . ' (' . $sched['studio'] . ')';
    $dateNice  = date('d M Y', strtotime((string)$sched['show_date'])) . ', ' . substr((string)$sched['show_time'], 0, 5);
    $itemsText = "{$qty}x Tiket {$sched['film_title']} ({$seatsStr}) ({$sched['studio']} · {$dateNice})";
    $items[]   = ['id' => 'ticket_' . $sched['film_id'], 'price' => $unit, 'quantity' => $qty, 'name' => substr('Tiket ' . $sched['film_title'], 0, 50)];
} else {
    $cafeId   = (int)($in['cafe_id'] ?? 0);
    $reqItems = is_array($in['items'] ?? null) ? $in['items'] : [];
    if ($cafeId <= 0 || !$reqItems) {
        http_response_code(400);
        exit(json_encode(['error' => 'Data pesanan makanan tidak valid.']));
    }

    $cs = $pdo->prepare('SELECT id, name, hours FROM cafes WHERE id = ? AND is_active = 1 LIMIT 1');
    $cs->execute([$cafeId]);
    $cafe = $cs->fetch();
    if (!$cafe) {
        http_response_code(400);
        exit(json_encode(['error' => 'Cafe tidak ditemukan atau sedang nonaktif.']));
    }
    if (!isCafeOpenNow($cafe['hours'])) {
        http_response_code(400);
        exit(json_encode(['error' => 'Cafe sedang tutup. Pesanan Foodies diterima hingga 30 menit sebelum jam tutup (' . $cafe['hours'] . ' WIB).']));
    }

    // Validasi waktu pengambilan harus di hari ini (WIB) dan tidak melewati jam tutup cafe.
    $pickupRaw = trim((string)($in['pickup_at'] ?? ''));
    if ($pickupRaw !== '') {
        $pTs = strtotime($pickupRaw);
        $hrs = parseCafeHours($cafe['hours']);
        if ($pTs === false || date('Y-m-d', $pTs) !== date('Y-m-d')) {
            http_response_code(400);
            exit(json_encode(['error' => 'Waktu pengambilan harus di hari ini.']));
        }
        if ($pTs < time() - 60) {
            http_response_code(400);
            exit(json_encode(['error' => 'Waktu pengambilan sudah terlewat. Silakan pilih jam baru.']));
        }
        if ($hrs) {
            $pMins = (int)date('G', $pTs) * 60 + (int)date('i', $pTs);
            if ($pMins > $hrs['close']) {
                http_response_code(400);
                exit(json_encode(['error' => 'Waktu pengambilan melewati jam tutup cafe (' . $cafe['hours'] . ' WIB).']));
            }
        }
    }

    $ids = array_values(array_unique(array_filter(array_map(fn($i) => (int)($i['id'] ?? 0), $reqItems))));
    if (!$ids) { http_response_code(400); exit(json_encode(['error' => 'Item pesanan kosong.'])); }

    $ph = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT id, name, price FROM menu_items WHERE id IN ($ph) AND is_active = 1 AND (cafe_id IS NULL OR cafe_id = ?)");
    $stmt->execute([...$ids, $cafeId]);
    $byId = [];
    foreach ($stmt->fetchAll() as $r) $byId[(int)$r['id']] = $r;

    $textParts = [];
    foreach ($reqItems as $ri) {
        $id  = (int)($ri['id'] ?? 0);
        $qty = max(1, min(99, (int)($ri['qty'] ?? 0)));
        if (!isset($byId[$id])) continue;
        $price = (int)$byId[$id]['price'];
        $subtotal += $price * $qty;
        $note = trim(substr(preg_replace('/[\r\n]+/', ' ', (string)($ri['note'] ?? '')), 0, 200));
        $textParts[] = "{$qty}x {$byId[$id]['name']}" . ($note !== '' ? " ({$note})" : '');
        $items[] = [
            'id'       => (string)$id,
            'price'    => $price,
            'quantity' => $qty,
            'name'     => substr($byId[$id]['name'], 0, 50),
        ];
    }
    if ($subtotal <= 0) { http_response_code(400); exit(json_encode(['error' => 'Menu tidak ditemukan atau tidak tersedia di cafe ini.'])); }
    $cafeLabel = (string)$cafe['name'];
    $itemsText = implode(', ', $textParts);
}

// Kode promo opsional diverifikasi di sisi server.
$promoCode = trim((string)($in['promo_code'] ?? ''));
$discount  = 0;
if ($promoCode !== '') {
    $pr = computePromoDiscount($pdo, $promoCode, $subtotal);
    if (!$pr['ok']) {
        http_response_code(400);
        exit(json_encode(['error' => $pr['error']]));
    }
    $discount = (int)$pr['discount'];
    if ($discount > 0) {
        $items[] = ['id' => 'promo_' . $pr['code'], 'price' => -$discount, 'quantity' => 1, 'name' => substr('Diskon ' . $pr['code'], 0, 50)];
    }
}
$netSubtotal = max(1, $subtotal - $discount);

// Biaya layanan Midtrans: QRIS 0,7%, Virtual Account (BCA / Mandiri) Rp4.000.
$fee = $method === 'qris' ? (int)round($netSubtotal * 0.007) : 4000;
if ($fee > 0) {
    $items[] = ['id' => 'admin_fee', 'price' => $fee, 'quantity' => 1, 'name' => 'Admin Aplikasi'];
}
$gross = $netSubtotal + $fee;

$userId    = !empty($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null;
$orderCode = generateOrderCode($type === 'ticket' ? 'TKT' : 'XXI');
$holdMins    = 15;
$dbGraceMins = $holdMins + 2; // Tahan row DB 2 menit lebih lama dari batas Midtrans agar webhook yang terlambat tetap cocok.

// Sebelum mengganti draft lama (mis. ganti metode/promo), pastikan transaksi lama belum terlanjur dibayar di Midtrans.
if ($prevCode !== '' && !empty($_SESSION['draft_orders'][$prevCode])) {
    $psPrev = $pdo->prepare(
        'SELECT o.*, u.name AS user_name, u.email AS user_email, s.studio, s.show_date, s.show_time, f.title AS film_title
         FROM orders o
         LEFT JOIN users u ON u.id = o.user_id
         LEFT JOIN schedules s ON s.id = o.schedule_id
         LEFT JOIN films f ON f.id = s.film_id
         WHERE o.order_code = ? AND o.payment_status = \'pending\'
         LIMIT 1'
    );
    $psPrev->execute([$prevCode]);
    if ($prevOrd = $psPrev->fetch()) {
        $mtPrev  = midtransOrderStatus($prevCode);
        $txPrev  = (string)($mtPrev['transaction_status'] ?? '');
        $frPrev  = (string)($mtPrev['fraud_status'] ?? 'accept');
        $amtPrev = (int)round((float)($mtPrev['gross_amount'] ?? 0));
        if (($txPrev === 'settlement' || ($txPrev === 'capture' && $frPrev === 'accept')) && ($amtPrev <= 0 || $amtPrev === (int)$prevOrd['total'])) {
            $upd = $pdo->prepare("UPDATE orders SET payment_status = 'paid', expires_at = NULL, snap_token = NULL WHERE id = ? AND payment_status <> 'paid'");
            $upd->execute([(int)$prevOrd['id']]);
            if ($upd->rowCount() === 1 && !empty($prevOrd['user_email'])) {
                @sendPaidOrderEmail($pdo, $prevOrd, (string)($prevOrd['user_name'] ?: 'Pelanggan'), (string)$prevOrd['user_email']);
            }
            unset($_SESSION['draft_orders'][$prevCode]);
            http_response_code(409);
            exit(json_encode(['error' => "Pesanan sebelumnya ({$prevCode}) ternyata sudah dibayar! Buka halaman Pesanan Saya untuk melihat E-Ticket."]));
        }
    }
}

// Lepas draft pending sebelumnya milik pengguna ini, kunci & cek bentrok kursi secara atomik, lalu simpan draft order SEBELUM memanggil Midtrans.
try {
    $pdo->beginTransaction();

    if ($prevCode !== '' && !empty($_SESSION['draft_orders'][$prevCode])) {
        $pdo->prepare("DELETE FROM orders WHERE order_code = ? AND payment_status = 'pending'")->execute([$prevCode]);
        unset($_SESSION['draft_orders'][$prevCode]);
    }

    if ($type === 'ticket') {
        $st = $pdo->prepare(
            "SELECT seats FROM orders
             WHERE schedule_id = ? AND seats <> ''
               AND (payment_status = 'paid' OR expires_at IS NULL OR expires_at > NOW())
             FOR UPDATE"
        );
        $st->execute([$schedId]);
        $taken = [];
        foreach ($st->fetchAll() as $row) {
            foreach (explode(',', (string)$row['seats']) as $s) {
                $s = strtoupper(trim($s));
                if ($s !== '') $taken[$s] = true;
            }
        }
        $clash = array_values(array_filter($seatsList, fn($s) => isset($taken[$s])));
        if ($clash) {
            $pdo->rollBack();
            http_response_code(409);
            exit(json_encode(['error' => 'Kursi ' . implode(', ', $clash) . ' sudah dipesan atau sedang diproses orang lain. Silakan pilih kursi lain.']));
        }
    }

    $pdo->prepare(
        "INSERT INTO orders (user_id, order_code, order_type, schedule_id, seats, cafe_name, method, items_text, total, payment_status, expires_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', DATE_ADD(NOW(), INTERVAL {$dbGraceMins} MINUTE))"
    )->execute([
        $userId,
        $orderCode,
        $type,
        $schedId,
        substr($seatsStr, 0, 120),
        substr($cafeLabel, 0, 120),
        $payMap[$method]['label'],
        $itemsText,
        $gross,
    ]);
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    exit(json_encode(['error' => 'Gagal mengunci pesanan di database. Silakan coba lagi.']));
}

$endpoint = !empty($cfg['is_production'])
    ? 'https://app.midtrans.com/snap/v1/transactions'
    : 'https://app.sandbox.midtrans.com/snap/v1/transactions';

$payload = [
    'transaction_details' => ['order_id' => $orderCode, 'gross_amount' => $gross],
    'item_details'        => $items,
    'enabled_payments'    => $payMap[$method]['enabled'],
    'expiry'              => [
        'start_time' => date('Y-m-d H:i:s O'),
        'unit'       => 'minutes',
        'duration'   => $holdMins,
    ],
];
if (!empty($_SESSION['user'])) {
    $payload['customer_details'] = [
        'first_name' => substr((string)($_SESSION['user']['name'] ?? ''), 0, 50),
        'email'      => (string)($_SESSION['user']['email'] ?? ''),
    ];
}

$ch = curl_init($endpoint);
$opts = [
    CURLOPT_POST           => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/json',
        'Accept: application/json',
        'Authorization: Basic ' . base64_encode($serverKey . ':'),
    ],
    CURLOPT_POSTFIELDS     => json_encode($payload),
];
foreach (['C:/xampp/apache/bin/curl-ca-bundle.crt', 'C:/xampp/php/extras/ssl/cacert.pem'] as $ca) {
    if (is_file($ca)) { $opts[CURLOPT_CAINFO] = $ca; break; }
}
curl_setopt_array($ch, $opts);
$raw  = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$cerr = curl_error($ch);
curl_close($ch);

$res = $raw !== false ? json_decode($raw, true) : null;
if ($raw === false || $code >= 400 || empty($res['token'])) {
    // Segera lepas kursi yang ditahan jika Midtrans gagal membuat transaksi.
    try { $pdo->prepare("DELETE FROM orders WHERE order_code = ? AND payment_status = 'pending'")->execute([$orderCode]); } catch (Throwable $e) {}
    http_response_code(502);
    $msg = $raw === false
        ? 'Gagal menghubungi Midtrans: ' . $cerr
        : (is_array($res['error_messages'] ?? null) ? implode('; ', $res['error_messages']) : 'Gagal membuat transaksi Midtrans.');
    exit(json_encode(['error' => $msg]));
}

// Simpan token Snap untuk fitur lanjutkan pembayaran & catat kepemilikan draft pada sesi.
try {
    $pdo->prepare('UPDATE orders SET snap_token = ? WHERE order_code = ?')->execute([(string)$res['token'], $orderCode]);
} catch (Throwable $e) {}
$_SESSION['draft_orders'] = array_slice($_SESSION['draft_orders'] ?? [], -10, null, true);
$_SESSION['draft_orders'][$orderCode] = true;

echo json_encode([
    'token'         => $res['token'],
    'order_code'    => $orderCode,
    'redirect_url'  => $res['redirect_url'] ?? null,
    'gross_amount'  => $gross,
    'expires_at_ms' => (time() + $holdMins * 60) * 1000,
]);
