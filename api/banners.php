<?php
// Publik: daftar banner aktif berdasarkan penempatan (?placement=home|foodies).
require __DIR__ . '/db.php';
header('Content-Type: application/json; charset=utf-8');
$p = ($_GET['placement'] ?? 'home') === 'foodies' ? 'foodies' : 'home';
try {
    $s = db()->prepare('SELECT id, title, image FROM banners WHERE placement = ? AND is_active = 1 ORDER BY id');
    $s->execute([$p]);
    echo json_encode($s->fetchAll(), JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo '{"error":"database"}';
}
