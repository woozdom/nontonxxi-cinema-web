<?php
// Publik: detail cafe, harga tiket, kategori, banner, dan menu aktif untuk foodies/cafe.html (/foodies/<id> atau ?cafe_id=N).
require __DIR__ . '/db.php';
header('Content-Type: application/json; charset=utf-8');
try {
    $pdo = db();
    $cafeId = (int)($_GET['cafe_id'] ?? 0);
    if ($cafeId > 0) {
        $s = $pdo->prepare('SELECT c.id, c.name, c.address, c.phone, c.hours, ci.name AS city_name
                            FROM cafes c JOIN cities ci ON ci.id = c.city_id
                            WHERE c.id = ? AND c.is_active = 1');
        $s->execute([$cafeId]);
        $cafe = $s->fetch();
        if (!$cafe) {
            http_response_code(404);
            echo json_encode(['error' => 'Cafe tidak ditemukan atau sedang tidak aktif.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    } else {
        $cafe = $pdo->query('SELECT c.id, c.name, c.address, c.phone, c.hours, ci.name AS city_name
                             FROM cafes c JOIN cities ci ON ci.id = c.city_id
                             WHERE c.is_active = 1 ORDER BY c.id LIMIT 1')->fetch() ?: null;
    }
    $cid = $cafe ? (int)$cafe['id'] : 0;
    $ms = $pdo->prepare('SELECT id, cafe_id, section, name, price, description, image
                         FROM menu_items
                         WHERE is_active = 1 AND (cafe_id IS NULL OR cafe_id = ?)
                         ORDER BY id');
    $ms->execute([$cid]);
    $tp = $pdo->prepare('SELECT id, label, price FROM ticket_prices WHERE cafe_id = ? ORDER BY id');
    $tp->execute([$cid]);
    $cats = $pdo->query('SELECT id, slug, name FROM categories ORDER BY id')->fetchAll();
    $bans = $pdo->query("SELECT id, title, image FROM banners WHERE placement = 'foodies' AND is_active = 1 ORDER BY id")->fetchAll();
    echo json_encode(['cafe' => $cafe, 'ticket_prices' => $tp->fetchAll(), 'categories' => $cats, 'banners' => $bans, 'items' => $ms->fetchAll()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo '{"error":"database"}';
}
