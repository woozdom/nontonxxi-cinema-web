<?php
// Menangani callback Google OAuth 2.0, membuat/menautkan akun terverifikasi, dan membuka sesi PHP.
require __DIR__ . '/db.php';
require __DIR__ . '/auth_lib.php';
startUserSession();

$fail = function (string $msg) {
    $ret = $_SESSION['oauth_return'] ?? '/home.html';
    unset($_SESSION['oauth_state'], $_SESSION['oauth_return']);
    $sep = str_contains($ret, '?') ? '&' : '?';
    header('Location: ' . $ret . $sep . 'auth_err=' . urlencode($msg));
    exit;
};

if (!empty($_GET['error'])) $fail('Login Google dibatalkan.');

$state = (string)($_GET['state'] ?? '');
$code  = (string)($_GET['code'] ?? '');
if ($code === '' || empty($_SESSION['oauth_state']) || !hash_equals((string)$_SESSION['oauth_state'], $state)) {
    $fail('Sesi login Google tidak valid. Silakan coba lagi.');
}

$cfg = (require __DIR__ . '/config.php')['google'] ?? [];
$clientId     = trim((string)($cfg['client_id'] ?? ''));
$clientSecret = trim((string)($cfg['client_secret'] ?? ''));
$scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == 443)) ? 'https' : 'http';
$redirectUri = trim((string)($cfg['redirect_uri'] ?? '')) ?: "{$scheme}://{$_SERVER['HTTP_HOST']}/api/google-callback.php";

$curlCall = function (string $url, array $opts) {
    $ch = curl_init($url);
    foreach (['C:/xampp/apache/bin/curl-ca-bundle.crt', 'C:/xampp/php/extras/ssl/cacert.pem'] as $ca) {
        if (is_file($ca)) { $opts[CURLOPT_CAINFO] = $ca; break; }
    }
    curl_setopt_array($ch, $opts + [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    $raw = curl_exec($ch);
    curl_close($ch);
    return $raw ? json_decode($raw, true) : null;
};

$tokenRes = $curlCall('https://oauth2.googleapis.com/token', [
    CURLOPT_POST       => true,
    CURLOPT_POSTFIELDS => http_build_query([
        'code'          => $code,
        'client_id'     => $clientId,
        'client_secret' => $clientSecret,
        'redirect_uri'  => $redirectUri,
        'grant_type'    => 'authorization_code',
    ]),
]);
$accessToken = (string)($tokenRes['access_token'] ?? '');
if ($accessToken === '') $fail('Gagal menukar token Google.');

$info = $curlCall('https://www.googleapis.com/oauth2/v2/userinfo', [
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken],
]);
$email    = strtolower(trim((string)($info['email'] ?? '')));
$googleId = trim((string)($info['id'] ?? ''));
$name     = trim(substr((string)($info['name'] ?? explode('@', $email)[0]), 0, 80));
$verified = ($info['verified_email'] ?? $info['email_verified'] ?? false);
if ($email === '' || $googleId === '') $fail('Gagal mengambil profil Google.');
if ($verified !== true && $verified !== 'true' && $verified !== 1) {
    $fail('Email akun Google kamu belum terverifikasi.');
}

try {
    $pdo = db();
    ensureUsersTable($pdo);
    $st = $pdo->prepare('SELECT id, name, email, is_verified FROM users WHERE email = ? OR google_id = ? LIMIT 1');
    $st->execute([$email, $googleId]);
    $u = $st->fetch();

    if ($u) {
        if ((int)$u['is_verified'] === 0) {
            // Akun lama belum terverifikasi: hapus password & nama bawaan untuk mencegah pembajakan akun sebelum verifikasi.
            $pdo->prepare('UPDATE users SET name = ?, password_hash = NULL, google_id = ?, is_verified = 1, otp_code = NULL, otp_expires_at = NULL, otp_attempts = 0 WHERE id = ?')
                ->execute([$name, $googleId, (int)$u['id']]);
            $user = ['id' => (int)$u['id'], 'name' => $name, 'email' => $u['email']];
        } else {
            $pdo->prepare('UPDATE users SET google_id = ?, otp_code = NULL, otp_expires_at = NULL, otp_attempts = 0 WHERE id = ?')
                ->execute([$googleId, (int)$u['id']]);
            $user = ['id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email']];
        }
    } else {
        $pdo->prepare('INSERT INTO users (name, email, google_id, is_verified) VALUES (?, ?, ?, 1)')
            ->execute([$name, $email, $googleId]);
        $user = ['id' => (int)$pdo->lastInsertId(), 'name' => $name, 'email' => $email];
    }

    session_regenerate_id(true);
    $_SESSION['user'] = $user;
    $ret = $_SESSION['oauth_return'] ?? '/home.html';
    unset($_SESSION['oauth_state'], $_SESSION['oauth_return']);
    header('Location: ' . $ret);
    exit;
} catch (Throwable $e) {
    $fail('Gagal menyimpan akun Google.');
}
