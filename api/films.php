<?php
require __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    $pdo = db();
    syncFilmStatuses($pdo);
    try {
        $films = $pdo->query("
            SELECT f.*, ROUND(AVG(r.rating), 1) AS avg_rating, COUNT(r.id) AS review_count,
                   (SELECT COUNT(*) FROM schedules s JOIN cafes c ON c.id = s.cafe_id
                    WHERE s.film_id = f.id AND s.is_active = 1 AND c.is_active = 1
                      AND (s.show_date > CURDATE() OR (s.show_date = CURDATE() AND s.show_time >= CURTIME()))) AS upcoming_schedules
            FROM films f
            LEFT JOIN film_reviews r ON r.film_id = f.id
            WHERE f.is_active = 1 AND f.status IN ('now_playing', 'coming_soon')
            GROUP BY f.id
            ORDER BY f.id DESC
        ")->fetchAll();
    } catch (Throwable $e) {
        $films = $pdo->query("SELECT * FROM films WHERE is_active = 1 AND status IN ('now_playing', 'coming_soon') ORDER BY id DESC")->fetchAll();
    }
    echo json_encode($films, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Gagal Mengambil Data Film']);
}
