<?php
// Publik: daftar kota dan cabang cafe/bioskop aktif untuk mfood.html & bioskop.html.
require __DIR__ . '/db.php';
header('Content-Type: application/json; charset=utf-8');
try {
    $pdo = db();
    echo json_encode([
        'cities' => $pdo->query('SELECT id, name FROM cities ORDER BY id')->fetchAll(),
        'cafes'  => $pdo->query('SELECT c.id, c.city_id, c.name, c.address, c.hours, ci.name AS city_name
                                 FROM cafes c JOIN cities ci ON ci.id = c.city_id
                                 WHERE c.is_active = 1 ORDER BY c.id')->fetchAll(),
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo '{"error":"database"}';
}
