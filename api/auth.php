<?php
// API autentikasi pengguna: daftar + OTP email 6 digit (rate-limit DB), login 2FA + ingat perangkat 30 hari, lupa password, ganti nama/password, & hapus akun.
require __DIR__ . '/db.php';
require __DIR__ . '/auth_lib.php';

startUserSession();
header('Content-Type: application/json; charset=utf-8');
$cfg = require __DIR__ . '/config.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $g = $cfg['google'] ?? [];
    if (empty($_SESSION['user_csrf'])) $_SESSION['user_csrf'] = bin2hex(random_bytes(16));
    $user = $_SESSION['user'] ?? null;
    $hasPassword = false;
    $hasGoogle = false;
    if ($user && !empty($user['id'])) {
        try {
            $pdo = db();
            ensureUsersTable($pdo);
            $st = $pdo->prepare('SELECT name, email, password_hash, google_id FROM users WHERE id = ? LIMIT 1');
            $st->execute([(int)$user['id']]);
            $row = $st->fetch();
            if ($row) {
                $user = ['id' => (int)$user['id'], 'name' => $row['name'], 'email' => $row['email']];
                $_SESSION['user'] = $user;
                $hasPassword = !empty($row['password_hash']);
                $hasGoogle   = !empty($row['google_id']);
            } else {
                unset($_SESSION['user']);
                $user = null;
            }
        } catch (Throwable $e) {}
    }
    echo json_encode([
        'user'           => $user,
        'has_password'   => $hasPassword,
        'has_google'     => $hasGoogle,
        'csrf'           => $_SESSION['user_csrf'],
        'google_enabled' => !empty($g['client_id']) && !empty($g['client_secret']),
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('{"error":"Method not allowed"}');
}
enforceSameOriginPost();

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$action = (string)($in['action'] ?? '');

    if ($action === 'logout') {
        if (!empty($_SESSION['user_csrf']) && !hash_equals((string)$_SESSION['user_csrf'], (string)($in['csrf'] ?? ''))) {
            http_response_code(403);
            exit('{"error":"Sesi tidak valid. Muat ulang halaman."}');
        }
        unset($_SESSION['user'], $_SESSION['login_2fa']);
        session_regenerate_id(true);
        echo json_encode(['ok' => true]);
        exit;
    }

try {
    $pdo = db();
    ensureUsersTable($pdo);
    $ip = clientIp();

    $otpCooldownLeft = function (?string $sentAt): int {
        if (!$sentAt) return 0;
        $left = 60 - (time() - strtotime($sentAt));
        return $left > 0 ? $left : 0;
    };

    if ($action === 'register') {
        $name  = trim(substr((string)($in['name'] ?? ''), 0, 80));
        $email = strtolower(trim((string)($in['email'] ?? '')));
        $pass  = (string)($in['password'] ?? '');

        if (strlen($name) < 2) { http_response_code(400); exit('{"error":"Nama minimal 2 huruf."}'); }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) { http_response_code(400); exit('{"error":"Format email tidak valid."}'); }
        if (strlen($pass) < 6) { http_response_code(400); exit('{"error":"Password minimal 6 karakter."}'); }

        $ipKey = 'otp_ip:' . $ip;
        if (($lock = checkRateLimit($pdo, $ipKey)) > 0) {
            http_response_code(429);
            exit(json_encode(['error' => 'Terlalu banyak permintaan OTP dari jaringan ini. Coba lagi dalam ' . ceil($lock / 60) . ' menit.']));
        }

        $st = $pdo->prepare('SELECT id, is_verified, otp_sent_at FROM users WHERE email = ?');
        $st->execute([$email]);
        $existing = $st->fetch();
        if ($existing && (int)$existing['is_verified'] === 1) {
            http_response_code(409);
            exit('{"error":"Email sudah terdaftar. Silakan masuk."}');
        }

        // Cek duplikat nama tanpa membedakan huruf besar/kecil (mis. Arip == ARIP).
        $dupName = $pdo->prepare('SELECT id FROM users WHERE LOWER(TRIM(name)) = LOWER(?) AND email <> ? AND is_verified = 1 LIMIT 1');
        $dupName->execute([$name, $email]);
        if ($dupName->fetchColumn()) {
            http_response_code(409);
            exit('{"error":"Nama tersebut sudah digunakan akun lain. Silakan pakai nama lain."}');
        }

        // Jeda 60 detik per email tersimpan di DB (kebal hapus cookie).
        if ($existing && ($wait = $otpCooldownLeft($existing['otp_sent_at'] ?? null)) > 0) {
            http_response_code(429);
            exit(json_encode(['error' => "Tunggu {$wait} detik sebelum mengirim OTP lagi."]));
        }

        $otp  = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $exp  = date('Y-m-d H:i:s', time() + 600);
        $now  = date('Y-m-d H:i:s');
        $hash = password_hash($pass, PASSWORD_DEFAULT);

        if ($existing) {
            $pdo->prepare('UPDATE users SET name = ?, password_hash = ?, otp_code = ?, otp_expires_at = ?, otp_attempts = 0, otp_sent_at = ? WHERE id = ?')
                ->execute([$name, $hash, $otp, $exp, $now, (int)$existing['id']]);
        } else {
            $pdo->prepare('INSERT INTO users (name, email, password_hash, otp_code, otp_expires_at, otp_attempts, otp_sent_at) VALUES (?, ?, ?, ?, ?, 0, ?)')
                ->execute([$name, $email, $hash, $otp, $exp, $now]);
        }

        $mail = sendSmtpMail(
            $cfg['smtp'] ?? [],
            $email,
            'Kode Verifikasi OTP NontonXXI',
            "Halo {$name},\n\nKode verifikasi akun NontonXXI kamu adalah:\n\n{$otp}\n\nKode berlaku selama 10 menit. Jangan bagikan kode ini kepada siapa pun."
        );
        if (!$mail['ok']) {
            http_response_code(502);
            exit(json_encode(['error' => 'Gagal mengirim email OTP: ' . $mail['error']]));
        }
        recordRateLimitHit($pdo, $ipKey, 10, 900, 900);

        echo json_encode(['ok' => true, 'need_otp' => true, 'email' => $email]);
        exit;
    }

    if ($action === 'resend_otp') {
        $ipKey = 'otp_ip:' . $ip;
        if (($lock = checkRateLimit($pdo, $ipKey)) > 0) {
            http_response_code(429);
            exit(json_encode(['error' => 'Terlalu banyak permintaan OTP. Coba lagi dalam ' . ceil($lock / 60) . ' menit.']));
        }
        $email = strtolower(trim((string)($in['email'] ?? '')));
        $st = $pdo->prepare('SELECT id, name, is_verified, otp_sent_at FROM users WHERE email = ?');
        $st->execute([$email]);
        $u = $st->fetch();
        if (!$u || (int)$u['is_verified'] === 1) {
            http_response_code(400);
            exit('{"error":"Akun tidak ditemukan atau sudah terverifikasi."}');
        }
        if (($wait = $otpCooldownLeft($u['otp_sent_at'] ?? null)) > 0) {
            http_response_code(429);
            exit(json_encode(['error' => "Tunggu {$wait} detik sebelum mengirim ulang OTP."]));
        }
        $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $exp = date('Y-m-d H:i:s', time() + 600);
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('UPDATE users SET otp_code = ?, otp_expires_at = ?, otp_attempts = 0, otp_sent_at = ? WHERE id = ?')
            ->execute([$otp, $exp, $now, (int)$u['id']]);

        $mail = sendSmtpMail(
            $cfg['smtp'] ?? [],
            $email,
            'Kode Verifikasi OTP NontonXXI',
            "Halo {$u['name']},\n\nKode OTP baru kamu adalah:\n\n{$otp}\n\nKode berlaku selama 10 menit."
        );
        if (!$mail['ok']) {
            http_response_code(502);
            exit(json_encode(['error' => 'Gagal mengirim ulang OTP: ' . $mail['error']]));
        }
        recordRateLimitHit($pdo, $ipKey, 10, 900, 900);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'verify_otp') {
        $email = strtolower(trim((string)($in['email'] ?? '')));
        $otp   = preg_replace('/\D/', '', (string)($in['otp'] ?? ''));
        if ($email === '' || strlen($otp) !== 6) {
            http_response_code(400);
            exit('{"error":"Masukkan 6 digit kode OTP."}');
        }
        // Hanya akun baru (belum terverifikasi) yang boleh memakai verify_otp agar OTP reset password tidak bisa dipakai login langsung.
        $st = $pdo->prepare('SELECT id, name, email, otp_code, otp_expires_at, otp_attempts FROM users WHERE email = ? AND is_verified = 0');
        $st->execute([$email]);
        $u = $st->fetch();
        if (!$u || empty($u['otp_code']) || !hash_equals((string)$u['otp_code'], $otp)) {
            if ($u && !empty($u['otp_code'])) {
                $tries = (int)$u['otp_attempts'] + 1;
                if ($tries >= 5) {
                    $pdo->prepare('UPDATE users SET otp_code = NULL, otp_expires_at = NULL, otp_attempts = 0 WHERE id = ?')->execute([(int)$u['id']]);
                    http_response_code(429);
                    exit('{"error":"Terlalu banyak percobaan OTP salah. Silakan kirim ulang kode OTP baru."}');
                }
                $pdo->prepare('UPDATE users SET otp_attempts = ? WHERE id = ?')->execute([$tries, (int)$u['id']]);
            }
            http_response_code(400);
            exit('{"error":"Kode OTP salah."}');
        }
        if (strtotime((string)$u['otp_expires_at']) < time()) {
            http_response_code(400);
            exit('{"error":"Kode OTP sudah kedaluwarsa. Klik kirim ulang OTP."}');
        }
        $pdo->prepare('UPDATE users SET is_verified = 1, otp_code = NULL, otp_expires_at = NULL, otp_attempts = 0 WHERE id = ?')
            ->execute([(int)$u['id']]);
        if (!empty($in['remember_device'])) {
            issueTrustedDevice($pdo, (int)$u['id'], 30);
        }

        session_regenerate_id(true);
        $_SESSION['user'] = ['id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email']];
        echo json_encode(['ok' => true, 'user' => $_SESSION['user']]);
        exit;
    }

    if ($action === 'verify_login_otp') {
        $pending = $_SESSION['login_2fa'] ?? null;
        $otp     = preg_replace('/\D/', '', (string)($in['otp'] ?? ''));
        if (!$pending || empty($pending['user_id']) || empty($pending['otp_hash'])) {
            http_response_code(400);
            exit('{"error":"Sesi verifikasi login sudah habis. Silakan masuk ulang."}');
        }
        if (strlen($otp) !== 6) {
            http_response_code(400);
            exit('{"error":"Masukkan 6 digit kode OTP."}');
        }
        if (time() > (int)($pending['exp'] ?? 0)) {
            http_response_code(400);
            exit('{"error":"Kode OTP login sudah kedaluwarsa. Klik kirim ulang OTP."}');
        }
        if (!hash_equals((string)$pending['otp_hash'], hash('sha256', $otp))) {
            $tries = (int)($pending['attempts'] ?? 0) + 1;
            if ($tries >= 5) {
                unset($_SESSION['login_2fa']);
                http_response_code(429);
                exit('{"error":"Terlalu banyak percobaan OTP salah. Silakan masukkan email & password ulang."}');
            }
            $_SESSION['login_2fa']['attempts'] = $tries;
            http_response_code(400);
            exit('{"error":"Kode OTP salah."}');
        }

        $uid = (int)$pending['user_id'];
        $st  = $pdo->prepare('SELECT id, name, email FROM users WHERE id = ? AND is_verified = 1 LIMIT 1');
        $st->execute([$uid]);
        $u = $st->fetch();
        unset($_SESSION['login_2fa']);
        if (!$u) {
            http_response_code(404);
            exit('{"error":"Akun tidak ditemukan."}');
        }
        if (!empty($in['remember_device'])) {
            issueTrustedDevice($pdo, (int)$u['id'], 30);
        }
        session_regenerate_id(true);
        $_SESSION['user'] = ['id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email']];
        echo json_encode(['ok' => true, 'user' => $_SESSION['user']]);
        exit;
    }

    if ($action === 'resend_login_otp') {
        $pending = $_SESSION['login_2fa'] ?? null;
        if (!$pending || empty($pending['user_id']) || empty($pending['email'])) {
            http_response_code(400);
            exit('{"error":"Sesi verifikasi login tidak ditemukan. Silakan masuk ulang."}');
        }
        $ipKey = 'otp_ip:' . $ip;
        if (($lock = checkRateLimit($pdo, $ipKey)) > 0) {
            http_response_code(429);
            exit(json_encode(['error' => 'Terlalu banyak permintaan OTP. Coba lagi dalam ' . ceil($lock / 60) . ' menit.']));
        }
        $wait = 60 - (time() - (int)($pending['sent_at'] ?? 0));
        if ($wait > 0) {
            http_response_code(429);
            exit(json_encode(['error' => "Tunggu {$wait} detik sebelum mengirim ulang OTP."]));
        }
        $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $mail = sendSmtpMail(
            $cfg['smtp'] ?? [],
            (string)$pending['email'],
            'Kode OTP Login NontonXXI',
            "Halo {$pending['name']},\n\nKode verifikasi login NontonXXI kamu adalah:\n\n{$otp}\n\nKode berlaku selama 10 menit. Jika bukan kamu yang mencoba masuk, segera ganti password akunmu."
        );
        if (!$mail['ok']) {
            http_response_code(502);
            exit(json_encode(['error' => 'Gagal mengirim ulang OTP login: ' . $mail['error']]));
        }
        $_SESSION['login_2fa']['otp_hash'] = hash('sha256', $otp);
        $_SESSION['login_2fa']['exp']      = time() + 600;
        $_SESSION['login_2fa']['attempts'] = 0;
        $_SESSION['login_2fa']['sent_at']  = time();
        recordRateLimitHit($pdo, $ipKey, 10, 900, 900);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'forgot_request') {
        $email = strtolower(trim((string)($in['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            http_response_code(400);
            exit('{"error":"Masukkan alamat email yang valid."}');
        }
        $ipKey = 'otp_ip:' . $ip;
        if (($lock = checkRateLimit($pdo, $ipKey)) > 0) {
            http_response_code(429);
            exit(json_encode(['error' => 'Terlalu banyak permintaan reset. Coba lagi dalam ' . ceil($lock / 60) . ' menit.']));
        }
        $st = $pdo->prepare('SELECT id, name, email, is_verified, otp_sent_at FROM users WHERE email = ? LIMIT 1');
        $st->execute([$email]);
        $u = $st->fetch();
        $generic = ['ok' => true, 'email' => $email, 'message' => 'Jika email terdaftar dan terverifikasi, kode reset 6 digit telah dikirim ke inbox/spam emailmu.'];
        if (!$u || (int)$u['is_verified'] !== 1) {
            recordRateLimitHit($pdo, $ipKey, 10, 900, 900);
            echo json_encode($generic);
            exit;
        }
        if (($wait = $otpCooldownLeft($u['otp_sent_at'] ?? null)) > 0) {
            // Tetap balas 200 generik selama masa jeda agar keberadaan email terdaftar tidak bocor lewat error 429.
            recordRateLimitHit($pdo, $ipKey, 10, 900, 900);
            echo json_encode($generic);
            exit;
        }
        $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $exp = date('Y-m-d H:i:s', time() + 600);
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('UPDATE users SET otp_code = ?, otp_expires_at = ?, otp_attempts = 0, otp_sent_at = ? WHERE id = ?')
            ->execute([$otp, $exp, $now, (int)$u['id']]);

        $mail = sendSmtpMail(
            $cfg['smtp'] ?? [],
            $email,
            'Kode Reset Password NontonXXI',
            "Halo {$u['name']},\n\nKami menerima permintaan reset password untuk akun NontonXXI kamu.\nKode OTP reset password kamu adalah:\n\n{$otp}\n\nKode berlaku selama 10 menit. Jika kamu tidak meminta reset password, abaikan email ini."
        );
        if (!$mail['ok']) {
            http_response_code(502);
            exit(json_encode(['error' => 'Gagal mengirim email reset password: ' . $mail['error']]));
        }
        recordRateLimitHit($pdo, $ipKey, 10, 900, 900);
        echo json_encode($generic);
        exit;
    }

    if ($action === 'forgot_reset') {
        $email   = strtolower(trim((string)($in['email'] ?? '')));
        $otp     = preg_replace('/\D/', '', (string)($in['otp'] ?? ''));
        $newPass = (string)($in['new_password'] ?? '');
        $cfmPass = (string)($in['confirm_password'] ?? '');

        if ($email === '' || strlen($otp) !== 6) {
            http_response_code(400);
            exit('{"error":"Masukkan email dan 6 digit kode OTP reset."}');
        }
        if (strlen($newPass) < 6) {
            http_response_code(400);
            exit('{"error":"Password baru minimal 6 karakter."}');
        }
        if (!hash_equals($newPass, $cfmPass)) {
            http_response_code(400);
            exit('{"error":"Konfirmasi password baru tidak cocok."}');
        }

        $st = $pdo->prepare('SELECT id, otp_code, otp_expires_at, otp_attempts FROM users WHERE email = ? AND is_verified = 1 LIMIT 1');
        $st->execute([$email]);
        $u = $st->fetch();
        if (!$u || empty($u['otp_code']) || !hash_equals((string)$u['otp_code'], $otp)) {
            if ($u && !empty($u['otp_code'])) {
                $tries = (int)$u['otp_attempts'] + 1;
                if ($tries >= 5) {
                    $pdo->prepare('UPDATE users SET otp_code = NULL, otp_expires_at = NULL, otp_attempts = 0 WHERE id = ?')->execute([(int)$u['id']]);
                    http_response_code(429);
                    exit('{"error":"Terlalu banyak percobaan OTP salah. Silakan minta kode reset baru."}');
                }
                $pdo->prepare('UPDATE users SET otp_attempts = ? WHERE id = ?')->execute([$tries, (int)$u['id']]);
            }
            http_response_code(400);
            exit('{"error":"Kode OTP reset tidak valid."}');
        }
        if (strtotime((string)$u['otp_expires_at']) < time()) {
            http_response_code(400);
            exit('{"error":"Kode OTP reset sudah kedaluwarsa. Minta kode baru."}');
        }

        $pdo->prepare('UPDATE users SET password_hash = ?, otp_code = NULL, otp_expires_at = NULL, otp_attempts = 0 WHERE id = ?')
            ->execute([password_hash($newPass, PASSWORD_DEFAULT), (int)$u['id']]);
        revokeTrustedDevices($pdo, (int)$u['id']);
        clearRateLimit($pdo, 'user:' . hash('sha256', $email . '|' . $ip));
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'login') {
        $email = strtolower(trim((string)($in['email'] ?? '')));
        $pass  = (string)($in['password'] ?? '');
        if ($email === '' || $pass === '') {
            http_response_code(400);
            exit('{"error":"Email dan password wajib diisi."}');
        }
        $rlKey = 'user:' . hash('sha256', $email . '|' . $ip);
        if (($lock = checkRateLimit($pdo, $rlKey)) > 0) {
            http_response_code(429);
            exit(json_encode(['error' => 'Terlalu banyak percobaan login gagal. Coba lagi dalam ' . ceil($lock / 60) . ' menit.']));
        }
        $st = $pdo->prepare('SELECT id, name, email, password_hash, is_verified FROM users WHERE email = ?');
        $st->execute([$email]);
        $u = $st->fetch();
        if (!$u || empty($u['password_hash']) || !password_verify($pass, (string)$u['password_hash'])) {
            $locked = recordRateLimitHit($pdo, $rlKey, 5, 900, 900);
            http_response_code($locked ? 429 : 401);
            exit(json_encode(['error' => $locked
                ? 'Terlalu banyak percobaan login gagal. Akun dikunci sementara 15 menit.'
                : 'Email atau password salah.']));
        }
        if ((int)$u['is_verified'] !== 1) {
            http_response_code(403);
            exit(json_encode(['need_otp' => true, 'email' => $u['email'], 'error' => 'Email belum diverifikasi. Masukkan kode OTP yang dikirim ke emailmu.']));
        }
        clearRateLimit($pdo, $rlKey);
        if (isTrustedDevice($pdo, (int)$u['id'])) {
            unset($_SESSION['login_2fa']);
            session_regenerate_id(true);
            $_SESSION['user'] = ['id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email']];
            echo json_encode(['ok' => true, 'user' => $_SESSION['user']]);
            exit;
        }

        // Perangkat belum dipercaya: wajib verifikasi OTP email 6 digit sebelum membuka sesi login.
        $ipKey = 'otp_ip:' . $ip;
        if (($lock = checkRateLimit($pdo, $ipKey)) > 0) {
            http_response_code(429);
            exit(json_encode(['error' => 'Terlalu banyak permintaan OTP dari jaringan ini. Coba lagi dalam ' . ceil($lock / 60) . ' menit.']));
        }
        $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $mail = sendSmtpMail(
            $cfg['smtp'] ?? [],
            (string)$u['email'],
            'Kode OTP Login NontonXXI',
            "Halo {$u['name']},\n\nKami mendeteksi login dari perangkat baru pada akun NontonXXI kamu.\nKode OTP login kamu adalah:\n\n{$otp}\n\nKode berlaku selama 10 menit. Jika bukan kamu yang mencoba masuk, segera ganti password akunmu."
        );
        if (!$mail['ok']) {
            http_response_code(502);
            exit(json_encode(['error' => 'Gagal mengirim kode OTP login: ' . $mail['error']]));
        }
        $_SESSION['login_2fa'] = [
            'user_id'  => (int)$u['id'],
            'name'     => (string)$u['name'],
            'email'    => (string)$u['email'],
            'otp_hash' => hash('sha256', $otp),
            'exp'      => time() + 600,
            'attempts' => 0,
            'sent_at'  => time(),
        ];
        recordRateLimitHit($pdo, $ipKey, 10, 900, 900);
        echo json_encode(['ok' => true, 'need_login_otp' => true, 'email' => $u['email']]);
        exit;
    }

    if ($action === 'update_name') {
        if (empty($_SESSION['user']['id'])) { http_response_code(401); exit('{"error":"Silakan masuk terlebih dahulu."}'); }
        if (empty($_SESSION['user_csrf']) || !hash_equals((string)$_SESSION['user_csrf'], (string)($in['csrf'] ?? ''))) {
            http_response_code(403); exit('{"error":"Sesi tidak valid. Muat ulang halaman."}');
        }
        $uid  = (int)$_SESSION['user']['id'];
        $name = trim(preg_replace('/\s+/', ' ', (string)($in['name'] ?? '')));
        $len  = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
        if ($len < 2 || $len > 80) {
            http_response_code(400);
            exit('{"error":"Nama harus antara 2 sampai 80 karakter."}');
        }

        $dup = $pdo->prepare('SELECT id FROM users WHERE LOWER(TRIM(name)) = LOWER(?) AND id <> ? AND is_verified = 1 LIMIT 1');
        $dup->execute([$name, $uid]);
        if ($dup->fetchColumn()) {
            http_response_code(409);
            exit('{"error":"Nama tersebut sudah digunakan akun lain. Silakan pakai nama lain."}');
        }

        $pdo->beginTransaction();
        $pdo->prepare('UPDATE users SET name = ? WHERE id = ?')->execute([$name, $uid]);
        $revUpdated = 0;
        try {
            $rvUpd = $pdo->prepare('UPDATE film_reviews SET author_name = ? WHERE user_id = ?');
            $rvUpd->execute([$name, $uid]);
            $revUpdated = $rvUpd->rowCount();
        } catch (Throwable $e) {
            // Abaikan jika tabel film_reviews belum dibuat pada instalasi baru.
        }
        $pdo->commit();

        $_SESSION['user']['name'] = $name;
        echo json_encode(['ok' => true, 'user' => $_SESSION['user'], 'reviews_updated' => $revUpdated], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'change_password') {
        if (empty($_SESSION['user']['id'])) { http_response_code(401); exit('{"error":"Silakan masuk terlebih dahulu."}'); }
        if (empty($_SESSION['user_csrf']) || !hash_equals((string)$_SESSION['user_csrf'], (string)($in['csrf'] ?? ''))) {
            http_response_code(403); exit('{"error":"Sesi tidak valid. Muat ulang halaman."}');
        }
        $curPass = (string)($in['current_password'] ?? '');
        $newPass = (string)($in['new_password'] ?? '');
        $cfmPass = (string)($in['confirm_password'] ?? '');
        if (strlen($newPass) < 6) { http_response_code(400); exit('{"error":"Password baru minimal 6 karakter."}'); }
        if (!hash_equals($newPass, $cfmPass)) { http_response_code(400); exit('{"error":"Konfirmasi password baru tidak cocok."}'); }

        $st = $pdo->prepare('SELECT id, password_hash FROM users WHERE id = ? LIMIT 1');
        $st->execute([(int)$_SESSION['user']['id']]);
        $u = $st->fetch();
        if (!$u) { http_response_code(404); exit('{"error":"Akun tidak ditemukan."}'); }

        if (!empty($u['password_hash'])) {
            if ($curPass === '' || !password_verify($curPass, (string)$u['password_hash'])) {
                http_response_code(400); exit('{"error":"Password saat ini salah."}');
            }
            if (password_verify($newPass, (string)$u['password_hash'])) {
                http_response_code(400); exit('{"error":"Password baru tidak boleh sama dengan password lama."}');
            }
        }

        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($newPass, PASSWORD_DEFAULT), (int)$u['id']]);
        revokeTrustedDevices($pdo, (int)$u['id'], true);
        session_regenerate_id(true);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'delete_account') {
        if (empty($_SESSION['user']['id'])) { http_response_code(401); exit('{"error":"Silakan masuk terlebih dahulu."}'); }
        if (empty($_SESSION['user_csrf']) || !hash_equals((string)$_SESSION['user_csrf'], (string)($in['csrf'] ?? ''))) {
            http_response_code(403); exit('{"error":"Sesi tidak valid. Muat ulang halaman."}');
        }
        if (strtoupper(trim((string)($in['confirm_text'] ?? ''))) !== 'HAPUS') {
            http_response_code(400); exit('{"error":"Ketik HAPUS untuk mengonfirmasi penghapusan akun."}');
        }

        $st = $pdo->prepare('SELECT id, email, password_hash FROM users WHERE id = ? LIMIT 1');
        $st->execute([(int)$_SESSION['user']['id']]);
        $u = $st->fetch();
        if (!$u) { http_response_code(404); exit('{"error":"Akun tidak ditemukan."}'); }

        if (!empty($u['password_hash'])) {
            $pass = (string)($in['password'] ?? '');
            if ($pass === '' || !password_verify($pass, (string)$u['password_hash'])) {
                http_response_code(400); exit('{"error":"Password salah. Penghapusan akun dibatalkan."}');
            }
        } else {
            $confEmail = strtolower(trim((string)($in['confirm_email'] ?? '')));
            if ($confEmail !== strtolower((string)$u['email'])) {
                http_response_code(400); exit('{"error":"Email konfirmasi tidak sesuai dengan akun ini."}');
            }
        }

        ensureOrdersStatusColumn($pdo);
        revokeTrustedDevices($pdo, (int)$u['id'], true);
        $pdo->prepare("DELETE FROM orders WHERE user_id = ? AND payment_status = 'pending'")->execute([(int)$u['id']]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([(int)$u['id']]);
        unset($_SESSION['user'], $_SESSION['login_2fa']);
        session_regenerate_id(true);
        echo json_encode(['ok' => true]);
        exit;
    }

    http_response_code(400);
    echo '{"error":"Aksi tidak dikenal."}';
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    echo '{"error":"Terjadi kesalahan pada server."}';
}
