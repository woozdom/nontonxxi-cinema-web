<?php
// Publik: memvalidasi kode promo terhadap subtotal dan mengembalikan pratinjau diskon.
require __DIR__ . '/db.php';
header('Content-Type: application/json; charset=utf-8');

$code = (string)($_GET['code'] ?? '');
$subtotal = (int)($_GET['subtotal'] ?? 0);
if ($subtotal <= 0) {
    http_response_code(400);
    exit('{"error":"Subtotal tidak valid."}');
}
try {
    $res = computePromoDiscount(db(), $code, $subtotal);
    if (!$res['ok']) http_response_code(400);
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo '{"error":"Gagal memeriksa kode promo."}';
}
