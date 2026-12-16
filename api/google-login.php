<?php
// Memulai alur login Google OAuth 2.0.
require __DIR__ . '/auth_lib.php';
startUserSession();

$cfg = (require __DIR__ . '/config.php')['google'] ?? [];
$clientId = trim((string)($cfg['client_id'] ?? ''));
if ($clientId === '') {
    http_response_code(500);
    exit('Google OAuth belum dikonfigurasi di api/config.php.');
}

$scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == 443)) ? 'https' : 'http';
$redirectUri = trim((string)($cfg['redirect_uri'] ?? '')) ?: "{$scheme}://{$_SERVER['HTTP_HOST']}/api/google-callback.php";

$return = sanitizeReturnUrl((string)($_GET['return'] ?? '/home.html'));

$state = bin2hex(random_bytes(16));
$_SESSION['oauth_state']  = $state;
$_SESSION['oauth_return'] = $return;

$url = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
    'client_id'     => $clientId,
    'redirect_uri'  => $redirectUri,
    'response_type' => 'code',
    'scope'         => 'openid email profile',
    'state'         => $state,
    'prompt'        => 'select_account',
]);
header('Location: ' . $url);
exit;
