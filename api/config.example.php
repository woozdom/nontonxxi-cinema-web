<?php
// Salin file ini menjadi `api/config.php` lalu isi kredensial sesuai lingkungan lokal/server.
// JANGAN pernah meng-commit `api/config.php` ke repositori publik.
return [
    // Password login Dashboard Admin (/admin/). Disarankan memakai hash bcrypt dari password_hash().
    'admin_password' => 'GANTI_DENGAN_PASSWORD_ADMIN',

    // Koneksi database MySQL / MariaDB
    'db' => [
        'host' => '127.0.0.1',
        'name' => 'surabaya_xxi',
        'user' => 'root',
        'pass' => '',
    ],

    // Payment Gateway Midtrans (Sandbox atau Production)
    'midtrans' => [
        'server_key'    => 'SB-Mid-server-TEMPEL_SERVER_KEY_DI_SINI',
        'client_key'    => 'SB-Mid-client-TEMPEL_CLIENT_KEY_DI_SINI',
        'is_production' => false,
    ],

    // Login Google OAuth 2.0 (opsional — biarkan kosong jika tidak digunakan)
    'google' => [
        'client_id'     => '',
        'client_secret' => '',
        'redirect_uri'  => 'http://localhost:8080/api/google-callback.php',
    ],

    // SMTP Email untuk OTP verifikasi, lupa password, dan E-Ticket otomatis (mis. Gmail App Password)
    'smtp' => [
        'host'      => 'smtp.gmail.com',
        'port'      => 465,
        'user'      => '',
        'pass'      => '',
        'from'      => '',
        'from_name' => 'NontonXXI',
    ],
];
