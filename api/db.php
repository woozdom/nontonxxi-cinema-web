<?php
date_default_timezone_set('Asia/Jakarta');

function db(): PDO {
    static $pdo;
    if (!$pdo) {
        $c = (require __DIR__ . '/config.php')['db'];
        $pdo = new PDO("mysql:host={$c['host']};dbname={$c['name']};charset=utf8mb4", $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        try { $pdo->exec("SET time_zone = '+07:00'"); } catch (Throwable $e) {}
    }
    return $pdo;
}

// Sinkronisasi otomatis films.status dari jadwal aktif (tanggal WIB); film tanpa jadwal mempertahankan status manualnya.
function syncFilmStatuses(?PDO $pdo = null): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo = $pdo ?: db();
        $today = date('Y-m-d');
        $pdo->prepare("
            UPDATE films f
            JOIN (
                SELECT film_id,
                       SUM(CASE WHEN show_date = ? THEN 1 ELSE 0 END) AS has_today,
                       SUM(CASE WHEN show_date > ? THEN 1 ELSE 0 END) AS has_future
                FROM schedules
                WHERE is_active = 1
                GROUP BY film_id
            ) s ON s.film_id = f.id
            SET f.status = CASE
                WHEN s.has_today > 0 THEN 'now_playing'
                WHEN s.has_future > 0 THEN 'coming_soon'
                ELSE 'ended'
            END
            WHERE f.status <> CASE
                WHEN s.has_today > 0 THEN 'now_playing'
                WHEN s.has_future > 0 THEN 'coming_soon'
                ELSE 'ended'
            END
        ")->execute([$today, $today]);
    } catch (Throwable $e) {
        // Abaikan jika tabel schedules belum dibuat.
    }
}

// Migrasi otomatis kolom payment_status, user_id, expires_at, snap_token, redeemed_at & indeks jadwal pada tabel orders.
function ensureOrdersStatusColumn(?PDO $pdo = null): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo = $pdo ?: db();
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'payment_status'")->fetch()) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN payment_status ENUM('paid','pending') NOT NULL DEFAULT 'paid' AFTER total");
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'user_id'")->fetch()) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN user_id INT UNSIGNED DEFAULT NULL AFTER id, ADD KEY idx_orders_user (user_id)");
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'expires_at'")->fetch()) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN expires_at DATETIME DEFAULT NULL AFTER payment_status");
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'snap_token'")->fetch()) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN snap_token VARCHAR(120) DEFAULT NULL AFTER expires_at");
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'redeemed_at'")->fetch()) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN redeemed_at DATETIME DEFAULT NULL AFTER snap_token");
        }
        if (!$pdo->query("SHOW INDEX FROM orders WHERE Key_name = 'idx_orders_sched'")->fetch()) {
            $pdo->exec("ALTER TABLE orders ADD KEY idx_orders_sched (schedule_id)");
        }
    } catch (Throwable $e) {}
}

// Melepas pesanan pending yang masa tahan kursinya sudah habis.
function cleanupExpiredOrders(?PDO $pdo = null): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        ($pdo ?: db())->exec("DELETE FROM orders WHERE payment_status = 'pending' AND expires_at IS NOT NULL AND expires_at < NOW()");
    } catch (Throwable $e) {}
}

// Mengurai format "HH:MM - HH:MM" menjadi menit sejak 00:00; null jika tidak valid.
function parseCafeHours(?string $str): ?array {
    if (!preg_match('/(\d{1,2}):(\d{2})\s*[-–]\s*(\d{1,2}):(\d{2})/u', (string)$str, $m)) return null;
    return ['open' => (int)$m[1] * 60 + (int)$m[2], 'close' => (int)$m[3] * 60 + (int)$m[4]];
}

// Bernilai true bila jam WIB saat ini masuk jam operasional cafe (hingga 30 menit sebelum tutup).
function isCafeOpenNow(?string $str, ?int $nowTs = null): bool {
    $h = parseCafeHours($str);
    if (!$h) return true;
    $ts = $nowTs ?? time();
    $mins = (int)date('G', $ts) * 60 + (int)date('i', $ts);
    return $mins >= $h['open'] && $mins <= $h['close'] - 30;
}

// Menentukan harga satuan tiket sesuai tanggal tayang (label hari spesifik diprioritaskan di atas Hari Biasa / Akhir Pekan).
function computeTicketUnitPrice(array $plist, string $dateIso): int {
    if (!$plist) return 35000;
    $dow = (int)date('w', strtotime($dateIso));
    $dayRe = [
        0 => '/minggu|sunday/i',
        1 => '/senin|monday/i',
        2 => '/selasa|tuesday/i',
        3 => '/rabu|wednesday/i',
        4 => '/kamis|thursday/i',
        5 => '/jum/i',
        6 => '/sabtu|saturday/i',
    ];
    $pick = function (string $re) use ($plist): ?int {
        foreach ($plist as $p) {
            if (preg_match($re, (string)$p['label'])) return (int)$p['price'];
        }
        return null;
    };
    if (isset($dayRe[$dow]) && ($exact = $pick($dayRe[$dow])) !== null) return $exact;
    if ($dow === 0 || $dow === 6) return $pick('/akhir\s*pekan|weekend|sabtu|minggu/i') ?? (int)end($plist)['price'];
    return $pick('/biasa|weekday/i') ?? (int)$plist[0]['price'];
}

// Membuat kode pesanan acak yang tidak mudah ditebak di sisi server (mis. TKT-A3F91C0B4E).
function generateOrderCode(string $prefix): string {
    return strtoupper($prefix) . '-' . strtoupper(bin2hex(random_bytes(5)));
}

// Menyusun & mengirim email konfirmasi lunas E-Ticket / Foodies (dipakai bersama oleh orders.php & webhook).
function sendPaidOrderEmail(PDO $pdo, array $ord, string $uName, string $uEmail): bool {
    if ($uEmail === '') return false;
    try {
        $code     = (string)$ord['order_code'];
        $isTicket = ($ord['order_type'] ?? 'food') === 'ticket';
        $scheme   = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == 443)) ? 'https' : 'http';
        $verifyUrl = "{$scheme}://{$_SERVER['HTTP_HOST']}/cek-tiket.php?code=" . rawurlencode($code);
        $rpTotal  = 'Rp ' . number_format((int)$ord['total'], 0, ',', '.') . ',-';

        $extra = '';
        if ($isTicket && !empty($ord['schedule_id'])) {
            $filmTitle = (string)($ord['film_title'] ?? '');
            $showDate  = (string)($ord['show_date'] ?? '');
            $showTime  = (string)($ord['show_time'] ?? '');
            $studio    = (string)($ord['studio'] ?? '');
            if ($filmTitle === '') {
                $ss = $pdo->prepare('SELECT s.studio, s.show_date, s.show_time, f.title FROM schedules s JOIN films f ON f.id = s.film_id WHERE s.id = ? LIMIT 1');
                $ss->execute([(int)$ord['schedule_id']]);
                if ($sr = $ss->fetch()) {
                    $filmTitle = (string)$sr['title'];
                    $showDate  = (string)$sr['show_date'];
                    $showTime  = (string)$sr['show_time'];
                    $studio    = (string)$sr['studio'];
                }
            }
            if ($filmTitle !== '') {
                $extra = "Judul Film : {$filmTitle}\n"
                       . "Jadwal     : " . date('d M Y', strtotime($showDate)) . ', ' . substr($showTime, 0, 5) . " WIB ({$studio})\n"
                       . "Kursi      : {$ord['seats']}\n";
            }
        }

        $titleLabel = $isTicket ? 'E-Ticket NontonXXI' : 'Bukti Pesanan XXI Foodies';
        $body = "Halo {$uName},\n\n"
              . "Terima kasih! Pembayaran kamu di NontonXXI telah LUNAS.\n\n"
              . "No. Invoice : {$code}\n"
              . ($isTicket ? "Bioskop     : {$ord['cafe_name']}\n" : "Lokasi Cafe : {$ord['cafe_name']}\n")
              . $extra
              . "Rincian     : {$ord['items_text']}\n"
              . "Metode      : {$ord['method']}\n"
              . "Total Bayar : {$rpTotal}\n\n"
              . "Buka / Tunjukkan E-Ticket & Verifikasi QR:\n{$verifyUrl}\n\n"
              . "Selamat menikmati layanan NontonXXI!";

        $cfg = require __DIR__ . '/config.php';
        $mail = sendSmtpMail($cfg['smtp'] ?? [], $uEmail, "[NontonXXI] {$titleLabel} - {$code}", $body);
        return !empty($mail['ok']);
    } catch (Throwable $e) {
        return false;
    }
}

// Migrasi otomatis kolom opsional trailer_url pada tabel films.
function ensureFilmsTrailerColumn(?PDO $pdo = null): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo = $pdo ?: db();
        if (!$pdo->query("SHOW COLUMNS FROM films LIKE 'trailer_url'")->fetch()) {
            $pdo->exec("ALTER TABLE films ADD COLUMN trailer_url VARCHAR(255) DEFAULT NULL AFTER poster");
        }
    } catch (Throwable $e) {}
}

// Mengambil ID video YouTube 11 karakter dari link standar, pendek, embed, atau shorts.
function youtubeVideoId(?string $url): ?string {
    $url = trim((string)$url);
    if ($url === '') return null;
    if (preg_match('#(?:youtu\.be/|youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/))([A-Za-z0-9_-]{11})#i', $url, $m)) {
        return $m[1];
    }
    return null;
}

// Membuat tabel promos otomatis (dan mengisi 1 kode contoh NONTON10 bila masih kosong).
function ensurePromosTable(?PDO $pdo = null): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo = $pdo ?: db();
        $pdo->exec("CREATE TABLE IF NOT EXISTS promos (
            id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            code           VARCHAR(30) NOT NULL UNIQUE,
            discount_type  ENUM('percent','fixed') NOT NULL DEFAULT 'percent',
            discount_value INT UNSIGNED NOT NULL,
            min_subtotal   INT UNSIGNED NOT NULL DEFAULT 0,
            max_discount   INT UNSIGNED NOT NULL DEFAULT 0,
            expires_at     DATE DEFAULT NULL,
            is_active      TINYINT(1) NOT NULL DEFAULT 1,
            created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");
        if ((int)$pdo->query('SELECT COUNT(*) FROM promos')->fetchColumn() === 0) {
            $pdo->exec("INSERT INTO promos (code, discount_type, discount_value, min_subtotal, max_discount, is_active) VALUES ('NONTON10', 'percent', 10, 20000, 25000, 1)");
        }
    } catch (Throwable $e) {}
}

// Sumber tunggal validasi promo & hitung diskon (dipakai oleh api/promo.php & api/midtrans.php).
function computePromoDiscount(PDO $pdo, string $rawCode, int $subtotal): array {
    $code = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', trim($rawCode)));
    if ($code === '') return ['ok' => false, 'error' => 'Masukkan kode promo.'];
    ensurePromosTable($pdo);
    $st = $pdo->prepare('SELECT * FROM promos WHERE UPPER(code) = ? AND is_active = 1 LIMIT 1');
    $st->execute([$code]);
    $p = $st->fetch();
    if (!$p) return ['ok' => false, 'error' => 'Kode promo tidak ditemukan atau sudah tidak aktif.'];
    if (!empty($p['expires_at']) && $p['expires_at'] < date('Y-m-d')) {
        return ['ok' => false, 'error' => 'Kode promo sudah kedaluwarsa.'];
    }
    $min = (int)$p['min_subtotal'];
    if ($subtotal < $min) {
        return ['ok' => false, 'error' => 'Minimal transaksi Rp ' . number_format($min, 0, ',', '.') . ' untuk memakai kode ini.'];
    }
    $val = (int)$p['discount_value'];
    if ($p['discount_type'] === 'percent') {
        $disc = (int)round($subtotal * min(90, $val) / 100);
        $maxD = (int)$p['max_discount'];
        if ($maxD > 0 && $disc > $maxD) $disc = $maxD;
        $label = "Diskon {$val}%" . ($maxD > 0 ? ' (maks Rp ' . number_format($maxD, 0, ',', '.') . ')' : '');
    } else {
        $disc = $val;
        $label = 'Potongan Rp ' . number_format($val, 0, ',', '.');
    }
    $disc = max(0, min($disc, max(0, $subtotal - 1000)));
    return ['ok' => true, 'code' => $p['code'], 'discount' => $disc, 'label' => $label];
}

// Mengambil status transaksi terkini dari Midtrans v2 Status API.
function midtransOrderStatus(string $orderCode): ?array {
    $cfg = (require __DIR__ . '/config.php')['midtrans'] ?? [];
    $serverKey = trim((string)($cfg['server_key'] ?? ''));
    if ($serverKey === '' || str_contains($serverKey, 'TEMPEL_SERVER_KEY') || !function_exists('curl_init')) return null;
    $base = !empty($cfg['is_production']) ? 'https://api.midtrans.com' : 'https://api.sandbox.midtrans.com';
    $ch = curl_init($base . '/v2/' . rawurlencode($orderCode) . '/status');
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'Authorization: Basic ' . base64_encode($serverKey . ':'),
        ],
    ];
    foreach (['C:/xampp/apache/bin/curl-ca-bundle.crt', 'C:/xampp/php/extras/ssl/cacert.pem'] as $ca) {
        if (is_file($ca)) { $opts[CURLOPT_CAINFO] = $ca; break; }
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    curl_close($ch);
    return $raw ? json_decode($raw, true) : null;
}

// Jendela check-in tiket: dibuka 60 menit sebelum tayang dan ditutup saat film selesai (tayang + durasi); jadwal kosong otomatis ditolak.
function ticketCheckinWindow(string $showDate, string $showTime, int $durationMin, ?int $now = null): array {
    $showDate = trim($showDate);
    if ($showDate === '') return ['status' => 'expired', 'open_at' => null, 'close_at' => null];
    $showTs = strtotime($showDate . ' ' . ($showTime !== '' ? $showTime : '00:00:00'));
    if ($showTs === false) return ['status' => 'expired', 'open_at' => null, 'close_at' => null];
    $dur     = $durationMin > 0 ? $durationMin : 90;
    $openTs  = $showTs - 3600;
    $closeTs = $showTs + ($dur * 60);
    $ts      = $now ?? time();
    if ($ts < $openTs)  return ['status' => 'too_early', 'open_at' => $openTs, 'close_at' => $closeTs];
    if ($ts > $closeTs) return ['status' => 'expired',   'open_at' => $openTs, 'close_at' => $closeTs];
    return ['status' => 'ok', 'open_at' => $openTs, 'close_at' => $closeTs];
}

// Bernilai true bila dua jam tayang di studio yang sama saling beririsan (termasuk jeda bersih-bersih studio).
function schedulesOverlap(string $timeA, int $durA, string $timeB, int $durB, int $bufferMin = 15): bool {
    [$ah, $am] = array_map('intval', explode(':', $timeA) + [0, 0]);
    [$bh, $bm] = array_map('intval', explode(':', $timeB) + [0, 0]);
    $startA = $ah * 60 + $am;
    $startB = $bh * 60 + $bm;
    $endA   = $startA + ($durA > 0 ? $durA : 90) + $bufferMin;
    $endB   = $startB + ($durB > 0 ? $durB : 90) + $bufferMin;
    return $startA < $endB && $startB < $endA;
}
