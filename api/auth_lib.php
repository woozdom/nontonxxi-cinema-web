<?php
// Helper bersama untuk sesi aman, migrasi otomatis tabel users/rate-limit/trusted_devices, SMTP TLS native, dan validasi CSRF/redirect.

function startUserSession(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == 443);
    session_set_cookie_params([
        'lifetime' => 86400 * 7,
        'path'     => '/',
        'secure'   => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function clientIp(): string {
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
    return $ip !== '' ? substr($ip, 0, 45) : '0.0.0.0';
}

function ensureUsersTable(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name           VARCHAR(80) NOT NULL,
        email          VARCHAR(150) NOT NULL UNIQUE,
        password_hash  VARCHAR(255) DEFAULT NULL,
        google_id      VARCHAR(64) DEFAULT NULL,
        is_verified    TINYINT(1) NOT NULL DEFAULT 0,
        otp_code       VARCHAR(10) DEFAULT NULL,
        otp_expires_at DATETIME DEFAULT NULL,
        otp_attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
        otp_sent_at    DATETIME DEFAULT NULL,
        created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_users_google (google_id)
    ) ENGINE=InnoDB");
    try {
        if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'otp_attempts'")->fetch()) {
            $pdo->exec("ALTER TABLE users ADD COLUMN otp_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER otp_expires_at");
        }
        if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'otp_sent_at'")->fetch()) {
            $pdo->exec("ALTER TABLE users ADD COLUMN otp_sent_at DATETIME DEFAULT NULL AFTER otp_attempts");
        }
    } catch (Throwable $e) {}
}

function ensureRateLimitTable(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        k            VARCHAR(100) PRIMARY KEY,
        attempts     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        locked_until DATETIME DEFAULT NULL,
        updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");
}

function ensureTrustedDevicesTable(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS trusted_devices (
        id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id    INT UNSIGNED NOT NULL,
        token_hash CHAR(64) NOT NULL UNIQUE,
        expires_at DATETIME NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_td_user (user_id),
        KEY idx_td_exp (expires_at)
    ) ENGINE=InnoDB");
}

function isTrustedDeviceTokenFormat(string $token): bool {
    return preg_match('/^[a-f0-9]{64}$/', $token) === 1;
}

function isTrustedDevice(PDO $pdo, int $userId, ?string $rawToken = null): bool {
    $token = $rawToken ?? (string)($_COOKIE['xxi_trust'] ?? '');
    if ($userId <= 0 || !isTrustedDeviceTokenFormat($token)) return false;
    try {
        ensureTrustedDevicesTable($pdo);
        $st = $pdo->prepare('SELECT 1 FROM trusted_devices WHERE user_id = ? AND token_hash = ? AND expires_at > NOW() LIMIT 1');
        $st->execute([$userId, hash('sha256', $token)]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function issueTrustedDevice(PDO $pdo, int $userId, int $days = 30): void {
    if ($userId <= 0) return;
    try {
        ensureTrustedDevicesTable($pdo);
        $pdo->exec('DELETE FROM trusted_devices WHERE expires_at <= NOW()');
        $raw  = bin2hex(random_bytes(32));
        $hash = hash('sha256', $raw);
        $exp  = date('Y-m-d H:i:s', time() + 86400 * $days);
        $pdo->prepare('INSERT INTO trusted_devices (user_id, token_hash, expires_at) VALUES (?, ?, ?)')->execute([$userId, $hash, $exp]);
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == 443);
        setcookie('xxi_trust', $raw, [
            'expires'  => time() + 86400 * $days,
            'path'     => '/',
            'secure'   => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    } catch (Throwable $e) {}
}

function revokeTrustedDevices(PDO $pdo, int $userId, bool $clearCookie = false): void {
    if ($userId <= 0) return;
    try {
        ensureTrustedDevicesTable($pdo);
        $pdo->prepare('DELETE FROM trusted_devices WHERE user_id = ?')->execute([$userId]);
    } catch (Throwable $e) {}
    if ($clearCookie) {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == 443);
        setcookie('xxi_trust', '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'secure'   => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}

// Mengembalikan sisa detik penguncian (0 jika tidak terkunci).
function checkRateLimit(PDO $pdo, string $key): int {
    try {
        ensureRateLimitTable($pdo);
        $st = $pdo->prepare('SELECT locked_until FROM login_attempts WHERE k = ? LIMIT 1');
        $st->execute([$key]);
        $until = $st->fetchColumn();
        if (!$until) return 0;
        $left = strtotime((string)$until) - time();
        return $left > 0 ? $left : 0;
    } catch (Throwable $e) {
        return 0;
    }
}

// Mencatat percobaan gagal; mengunci selama $lockSec detik jika mencapai $max kali dalam $windowSec detik.
function recordRateLimitHit(PDO $pdo, string $key, int $max = 5, int $lockSec = 900, int $windowSec = 900): int {
    try {
        ensureRateLimitTable($pdo);
        $st = $pdo->prepare('SELECT attempts, UNIX_TIMESTAMP(updated_at) AS upd FROM login_attempts WHERE k = ? LIMIT 1');
        $st->execute([$key]);
        $row = $st->fetch();
        $cnt = ($row && (time() - (int)$row['upd']) <= $windowSec) ? (int)$row['attempts'] + 1 : 1;
        $lockedUntil = $cnt >= $max ? date('Y-m-d H:i:s', time() + $lockSec) : null;
        $pdo->prepare(
            'INSERT INTO login_attempts (k, attempts, locked_until) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE attempts = VALUES(attempts), locked_until = VALUES(locked_until)'
        )->execute([$key, $cnt, $lockedUntil]);
        return $lockedUntil ? $lockSec : 0;
    } catch (Throwable $e) {
        return 0;
    }
}

function clearRateLimit(PDO $pdo, string $key): void {
    try {
        ensureRateLimitTable($pdo);
        $pdo->prepare('DELETE FROM login_attempts WHERE k = ?')->execute([$key]);
    } catch (Throwable $e) {}
}

function smtpRead($fp): string {
    $out = '';
    while (($line = fgets($fp, 515)) !== false) {
        $out .= $line;
        if (strlen($line) < 4 || $line[3] === ' ') break;
    }
    return $out;
}

function smtpCmd($fp, string $cmd, array $okCodes): array {
    fwrite($fp, $cmd . "\r\n");
    $res = smtpRead($fp);
    $code = (int)substr($res, 0, 3);
    return in_array($code, $okCodes, true)
        ? ['ok' => true, 'res' => $res]
        : ['ok' => false, 'error' => trim($res) ?: 'SMTP tidak merespon'];
}

// Pengirim email SMTP native ringan (port 465 SSL atau 587 STARTTLS) dengan verifikasi sertifikat TLS.
function sendSmtpMail(array $smtp, string $to, string $subject, string $body): array {
    $host = trim((string)($smtp['host'] ?? ''));
    $port = (int)($smtp['port'] ?? 465);
    $user = trim((string)($smtp['user'] ?? ''));
    $pass = (string)($smtp['pass'] ?? '');
    $from = trim((string)($smtp['from'] ?? $user));
    $fromName = trim((string)($smtp['from_name'] ?? 'NontonXXI'));

    if ($host === '' || $user === '' || $pass === '') {
        return ['ok' => false, 'error' => 'Konfigurasi SMTP belum diisi di api/config.php.'];
    }

    $sslOpts = [
        'verify_peer'       => true,
        'verify_peer_name'  => true,
        'allow_self_signed' => false,
        'peer_name'         => $host,
    ];
    foreach (['C:/xampp/apache/bin/curl-ca-bundle.crt', 'C:/xampp/php/extras/ssl/cacert.pem'] as $ca) {
        if (is_file($ca)) { $sslOpts['cafile'] = $ca; break; }
    }

    $target = ($port === 465 ? 'ssl://' : '') . $host;
    $ctx = stream_context_create(['ssl' => $sslOpts]);
    $fp = @stream_socket_client("{$target}:{$port}", $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return ['ok' => false, 'error' => "Koneksi SMTP gagal: {$errstr}"];
    stream_set_timeout($fp, 15);

    $greet = smtpRead($fp);
    if ((int)substr($greet, 0, 3) !== 220) { fclose($fp); return ['ok' => false, 'error' => 'Server SMTP menolak koneksi.']; }

    $ehloHost = preg_replace('/[^a-zA-Z0-9.-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
    $r = smtpCmd($fp, "EHLO {$ehloHost}", [250]);
    if (!$r['ok']) { fclose($fp); return $r; }

    if ($port === 587) {
        $r = smtpCmd($fp, 'STARTTLS', [220]);
        if (!$r['ok']) { fclose($fp); return $r; }
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            fclose($fp);
            return ['ok' => false, 'error' => 'Gagal mengaktifkan TLS SMTP.'];
        }
        $r = smtpCmd($fp, "EHLO {$ehloHost}", [250]);
        if (!$r['ok']) { fclose($fp); return $r; }
    }

    foreach ([
        ['AUTH LOGIN', [334]],
        [base64_encode($user), [334]],
        [base64_encode($pass), [235]],
        ["MAIL FROM:<{$from}>", [250]],
        ["RCPT TO:<{$to}>", [250, 251]],
        ['DATA', [354]],
    ] as [$cmd, $codes]) {
        $r = smtpCmd($fp, $cmd, $codes);
        if (!$r['ok']) { fclose($fp); return $r; }
    }

    $headers = [
        "From: {$fromName} <{$from}>",
        "To: <{$to}>",
        'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Date: ' . date('r'),
    ];
    $safeBody = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $body));
    $payload = implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n", "\r\n", $safeBody) . "\r\n.";
    $r = smtpCmd($fp, $payload, [250]);
    smtpCmd($fp, 'QUIT', [221]);
    fclose($fp);
    return $r;
}

// Lapisan proteksi CSRF tambahan untuk POST API browser: memastikan Origin/Referer cocok dengan host saat ini.
function isSameOriginHost(string $url, string $httpHost): bool {
    $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?? ''));
    if ($host === '') return false;
    $port   = parse_url($url, PHP_URL_PORT);
    $origin = preg_replace('/:(80|443)$/', '', $port ? "{$host}:{$port}" : $host);
    $target = preg_replace('/:(80|443)$/', '', strtolower(trim($httpHost)));
    return $origin === $target;
}

function enforceSameOriginPost(): void {
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '') return;
    $src = (string)($_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '');
    if ($src !== '' && !isSameOriginHost($src, $host)) {
        http_response_code(403);
        exit('{"error":"Permintaan lintas origin ditolak."}');
    }
}

// Hanya izinkan path relatif satu garis miring di origin yang sama (memblokir //evil.com, /\evil.com, URL skema lain, dan CRLF).
function sanitizeReturnUrl(string $raw): string {
    $raw = trim($raw);
    return (preg_match('#^/[^/\\\\]#', $raw) && !preg_match('/[\r\n]/', $raw)) ? $raw : '/home.html';
}
