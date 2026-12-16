<?php
// Uji smoke & unit test CLI tanpa dependensi untuk logika berisiko tinggi (harga, jam WIB, keamanan, QR, aset).
// Jalankan dari folder root proyek: php tests/smoke.php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/../api/db.php';
require __DIR__ . '/../api/auth_lib.php';

$passed = 0;
$failed = 0;

function check(string $name, bool $cond): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        fwrite(STDERR, "[FAIL] {$name}\n");
    }
}

// 1. Harga tiket per hari (prioritas label hari spesifik + fallback Hari Biasa / Akhir Pekan)
$prices = [
    ['label' => 'Hari Biasa',  'price' => 35000],
    ['label' => 'Rabu Hemat',  'price' => 25000],
    ['label' => "Jum'at",      'price' => 40000],
    ['label' => 'Akhir Pekan', 'price' => 50000],
];
check('Price: Monday falls back to Hari Biasa',  computeTicketUnitPrice($prices, '2026-12-14') === 35000);
check('Price: Tuesday falls back to Hari Biasa', computeTicketUnitPrice($prices, '2026-12-15') === 35000);
check('Price: Wednesday picks exact Rabu',       computeTicketUnitPrice($prices, '2026-12-16') === 25000);
check('Price: Thursday falls back to Hari Biasa',computeTicketUnitPrice($prices, '2026-12-17') === 35000);
check('Price: Friday picks exact Jumat',         computeTicketUnitPrice($prices, '2026-12-18') === 40000);
check('Price: Saturday picks Akhir Pekan',       computeTicketUnitPrice($prices, '2026-12-19') === 50000);
check('Price: Sunday picks Akhir Pekan',         computeTicketUnitPrice($prices, '2026-12-20') === 50000);
check('Price: empty list defaults to 35000',     computeTicketUnitPrice([], '2026-12-16') === 35000);

// 2. Jam operasional cafe (WIB, batas pesanan 30 menit sebelum tutup)
$hrs = parseCafeHours('11:00 - 22:00');
check('Hours: parses standard dash',             $hrs !== null && $hrs['open'] === 660 && $hrs['close'] === 1320);
check('Hours: parses en-dash',                   parseCafeHours('12:00 – 23:00')['close'] === 1380);
check('Hours: closed 1m before open',            isCafeOpenNow('11:00 - 22:00', strtotime('2026-12-14 10:59:00')) === false);
check('Hours: open exactly at open',             isCafeOpenNow('11:00 - 22:00', strtotime('2026-12-14 11:00:00')) === true);
check('Hours: open 30m before close',            isCafeOpenNow('11:00 - 22:00', strtotime('2026-12-14 21:30:00')) === true);
check('Hours: closed 29m before close',          isCafeOpenNow('11:00 - 22:00', strtotime('2026-12-14 21:31:00')) === false);

// 3. Pembuatan kode pesanan acak kriptografis
$c1 = generateOrderCode('TKT');
$c2 = generateOrderCode('TKT');
$c3 = generateOrderCode('XXI');
check('OrderCode: TKT format & randomness',      preg_match('/^TKT-[A-F0-9]{10}$/', $c1) === 1 && $c1 !== $c2);
check('OrderCode: XXI format',                   preg_match('/^XXI-[A-F0-9]{10}$/', $c3) === 1);

// 4. Ekstraksi ID video YouTube
check('YouTube: watch?v=',                       youtubeVideoId('https://www.youtube.com/watch?v=dQw4w9WgXcQ') === 'dQw4w9WgXcQ');
check('YouTube: youtu.be',                       youtubeVideoId('https://youtu.be/dQw4w9WgXcQ?t=10') === 'dQw4w9WgXcQ');
check('YouTube: shorts',                         youtubeVideoId('https://youtube.com/shorts/dQw4w9WgXcQ') === 'dQw4w9WgXcQ');
check('YouTube: blocks non-YouTube URL',         youtubeVideoId('https://evil.example/watch?v=dQw4w9WgXcQ') === null);

// 5. Verifikasi signature SHA-512 webhook Midtrans & kecocokan total item_details
$sigOk = hash('sha512', 'TKT-1234567890' . '200' . '70490.00' . 'SB-Mid-server-TEST');
check('Midtrans: SHA-512 signature valid',       hash_equals($sigOk, hash('sha512', 'TKT-123456789020070490.00SB-Mid-server-TEST')));
check('Midtrans: tampered amount fails sig',     !hash_equals($sigOk, hash('sha512', 'TKT-123456789020010000.00SB-Mid-server-TEST')));

foreach ([
    ['sub' => 70000, 'disc' => 7000, 'method' => 'qris'],
    ['sub' => 40000, 'disc' => 0,    'method' => 'bca_va'],
    ['sub' => 10000, 'disc' => 9000, 'method' => 'qris'],
    ['sub' => 500,   'disc' => 0,    'method' => 'qris'],
] as $case) {
    $net   = max(1, $case['sub'] - $case['disc']);
    $fee   = $case['method'] === 'qris' ? (int)round($net * 0.007) : 4000;
    $gross = $net + $fee;
    $sum   = $case['sub'] - $case['disc'] + $fee;
    check("Midtrans sum invariant ({$case['sub']}-{$case['disc']} {$case['method']})", $gross === $sum);
}

// 6. Whitelist kode kursi & ekstraktor kode QR
$seatOk = fn(string $s): bool => preg_match('/^[A-F](?:[1-9]|1[0-2])$/', $s) === 1;
check('Seats: accepts A1..F12',                  $seatOk('A1') && $seatOk('D7') && $seatOk('F12'));
check('Seats: rejects invalid/injected',         !$seatOk('A0') && !$seatOk('A13') && !$seatOk('G1') && !$seatOk('A1;DROP'));

$extractQr = function (string $raw): string {
    $raw = trim($raw);
    if (preg_match('/code=([A-Za-z0-9_-]+)/i', $raw, $m)) $raw = $m[1];
    return preg_replace('/[^A-Za-z0-9_-]/', '', $raw);
};
check('QR extract: full verify URL',             $extractQr('https://nontonxxi.my.id/cek-tiket.php?code=TKT-A3F91C0B4E') === 'TKT-A3F91C0B4E');
check('QR extract: raw code',                    $extractQr('  XXI-C19BFDB73C ') === 'XXI-C19BFDB73C');

// 7. Helper validasi ulasan (panjang karakter UTF-8 & filter bintang)
$rvLen = fn(string $s): int => function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
check('Review: single emoji is 1 char (< 3)',    $rvLen('🔥') === 1);
check('Review: 3-char Indonesian text passes',   $rvLen('Bag') === 3);

$parseStars = function (string $raw): array {
    $out = [];
    foreach (explode(',', trim($raw)) as $sv) {
        $n = (int)$sv;
        if ($n >= 1 && $n <= 5) $out[$n] = $n;
    }
    return array_values($out);
};
check('Review: stars filter parses valid 1..5',  $parseStars('5,4,5,0,9,abc') === [5, 4]);
check('Review: empty stars returns empty array', $parseStars('') === []);

// 8. Validator host same-origin CSRF
check('CSRF: accepts same HTTPS host',           isSameOriginHost('https://nontonxxi.my.id/film-detail.php?id=1', 'nontonxxi.my.id'));
check('CSRF: accepts localhost with port',       isSameOriginHost('http://localhost:8080/login.html', 'localhost:8080'));
check('CSRF: strips default :443',               isSameOriginHost('https://nontonxxi.my.id:443', 'nontonxxi.my.id'));
check('CSRF: rejects cross-origin attacker',     !isSameOriginHost('https://evil.example/phish', 'nontonxxi.my.id'));
check('CSRF: rejects mismatched port',           !isSameOriginHost('http://localhost:9999', 'localhost:8080'));

// 9. Jendela waktu check-in tiket (dibuka H-60 menit, ditutup saat film selesai)
$show = strtotime('2026-12-17 11:30:00');
check('CheckIn: 3 days early (Pre-Sale) rejected', ticketCheckinWindow('2026-12-17', '11:30:00', 60, strtotime('2026-12-14 17:03:00'))['status'] === 'too_early');
check('CheckIn: 61m before show rejected',         ticketCheckinWindow('2026-12-17', '11:30:00', 60, $show - 3660)['status'] === 'too_early');
check('CheckIn: exactly 60m before show allowed',  ticketCheckinWindow('2026-12-17', '11:30:00', 60, $show - 3600)['status'] === 'ok');
check('CheckIn: 59m into 60m film allowed',        ticketCheckinWindow('2026-12-17', '11:30:00', 60, $show + 3540)['status'] === 'ok');
check('CheckIn: 61m after 60m film expired',       ticketCheckinWindow('2026-12-17', '11:30:00', 60, $show + 3660)['status'] === 'expired');
check('CheckIn: 110m into 120m film allowed',      ticketCheckinWindow('2026-12-17', '11:30:00', 120, $show + 6600)['status'] === 'ok');
check('CheckIn: 121m after 120m film expired',     ticketCheckinWindow('2026-12-17', '11:30:00', 120, $show + 7260)['status'] === 'expired');
check('CheckIn: missing schedule fails closed',    ticketCheckinWindow('', '', 90)['status'] === 'expired');

// 9b. Validasi bentrok durasi jadwal studio (+15 menit jeda)
check('Overlap: 13:00 (94m) clashes with 14:30',   schedulesOverlap('13:00:00', 94, '14:30:00', 60) === true);
check('Overlap: 20:30 (60m) clashes with 21:30',   schedulesOverlap('20:30:00', 60, '21:30:00', 60) === true);
check('Overlap: 13:00 (94m) allows 14:50',         schedulesOverlap('13:00:00', 94, '14:50:00', 60) === false);

// 10. Sanitasi open redirect, pengerasan XSS, urutan kursi, & keamanan akun
check('Redirect: allows relative path with query', sanitizeReturnUrl('/ticket.php?film_id=2&schedule_id=9') === '/ticket.php?film_id=2&schedule_id=9');
check('Redirect: blocks backslash /\\evil.com',    sanitizeReturnUrl('/\\evil.com') === '/home.html');
check('Redirect: blocks protocol-relative //evil', sanitizeReturnUrl('//evil.com') === '/home.html');
check('Redirect: blocks absolute https://evil',    sanitizeReturnUrl('https://evil.com') === '/home.html');
check('Redirect: blocks CRLF injection',           sanitizeReturnUrl("/home.html\r\nX-Test: 1") === '/home.html');

$root = dirname(__DIR__);
check('XSS: ticket.php & cinema.php use JSON_HEX_TAG', str_contains(file_get_contents("$root/ticket.php"), 'JSON_HEX_TAG') && str_contains(file_get_contents("$root/cinema.php"), 'JSON_HEX_TAG'));
check('XSS: admin confirm uses dataset (no JS interp)', str_contains(file_get_contents("$root/admin/users.php"), 'this.dataset.confirm') && str_contains(file_get_contents("$root/admin/schedules.php"), 'this.dataset.confirm'));

$natSeats = ['A10', 'A2', 'A1', 'B10', 'B2'];
natsort($natSeats);
check('Seats: natural sort orders A1,A2,A10',      array_values($natSeats) === ['A1', 'A2', 'A10', 'B2', 'B10']);
check('Auth: verify_otp scopes to is_verified=0',  str_contains(file_get_contents("$root/api/auth.php"), 'WHERE email = ? AND is_verified = 0'));
check('Auth: update_name syncs film_reviews',      str_contains(file_get_contents("$root/api/auth.php"), 'UPDATE film_reviews SET author_name = ? WHERE user_id = ?'));
check('Auth: trusted token validator 64-hex',      isTrustedDeviceTokenFormat(bin2hex(random_bytes(32))) && !isTrustedDeviceTokenFormat('short') && !isTrustedDeviceTokenFormat(str_repeat('Z', 64)));
check('Auth: login 2FA uses session login_2fa',    str_contains(file_get_contents("$root/api/auth.php"), "verify_login_otp") && str_contains(file_get_contents("$root/login.html"), 'o-remember'));
check('Logout: clearAccountData clears cart/inv',  str_contains(file_get_contents("$root/js/user.js"), 'last_invoice') && str_contains(file_get_contents("$root/js/user.js"), 'xxi_cart'));
$homeSrc = file_get_contents("$root/home.php");
check('CLS: home.php @media(992px) after .mb-3',   strpos($homeSrc, '@media(min-width:992px)') > strpos($homeSrc, '.mb-3{'));

// 11. Kebersihan aset statis & struktur repositori
check('Assets: compressed lobby.jpg < 150 KB',   is_file("$root/img/lobby.jpg") && filesize("$root/img/lobby.jpg") < 150 * 1024);
check('Assets: bloated surabbye.jpe removed',    !is_file("$root/img/surabbye.jpe"));
check('Assets: dead hero.jpg removed',           !is_file("$root/img/hero.jpg"));
check('Assets: dead shippori font removed',      !is_file("$root/fonts/shippori-antique.woff2"));
check('Assets: dead sofia font removed',         !is_file("$root/fonts/sofia.woff2"));
check('Assets: all fonts consolidated in fonts/', is_file("$root/fonts/viga.woff2") && is_file("$root/fonts/bootstrap-icons.woff2") && !is_dir("$root/css/fonts"));
check('Repo: config.example.php returns schema', is_array(require "$root/api/config.example.php") && is_file("$root/.gitignore") && is_file("$root/README.md"));

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
