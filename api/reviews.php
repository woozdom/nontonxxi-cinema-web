<?php
// API rating & ulasan film: khusus penonton terverifikasi sudah check-in (maks 1/akun/film), edit/hapus, spoiler, urutkan, pagination, serta vote & laporan berbasis DB.
require __DIR__ . '/db.php';
require __DIR__ . '/auth_lib.php';
startUserSession();
header('Content-Type: application/json; charset=utf-8');

function reviewStrLen(string $s): int {
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

function reviewStrCut(string $s, int $max): string {
    return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
}

function ensureReviewsTable(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS film_reviews (
        id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        film_id       INT NOT NULL,
        user_id       INT UNSIGNED DEFAULT NULL,
        author_name   VARCHAR(80) NOT NULL,
        rating        TINYINT UNSIGNED NOT NULL,
        comment       TEXT NOT NULL,
        is_spoiler    TINYINT(1) NOT NULL DEFAULT 0,
        upvotes       INT UNSIGNED NOT NULL DEFAULT 0,
        downvotes     INT UNSIGNED NOT NULL DEFAULT 0,
        report_count  INT UNSIGNED NOT NULL DEFAULT 0,
        report_reason VARCHAR(255) NOT NULL DEFAULT '',
        created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at    DATETIME DEFAULT NULL,
        KEY idx_reviews_film (film_id),
        UNIQUE KEY uq_reviews_film_user (film_id, user_id),
        CONSTRAINT fk_review_film FOREIGN KEY (film_id) REFERENCES films(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
    if (!$pdo->query("SHOW COLUMNS FROM film_reviews LIKE 'report_count'")->fetch()) {
        $pdo->exec("ALTER TABLE film_reviews ADD COLUMN report_count INT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN report_reason VARCHAR(255) NOT NULL DEFAULT ''");
    }
    if (!$pdo->query("SHOW COLUMNS FROM film_reviews LIKE 'user_id'")->fetch()) {
        $pdo->exec("ALTER TABLE film_reviews ADD COLUMN user_id INT UNSIGNED DEFAULT NULL AFTER film_id, ADD KEY idx_reviews_film_user (film_id, user_id)");
    }
    if (!$pdo->query("SHOW COLUMNS FROM film_reviews LIKE 'is_spoiler'")->fetch()) {
        $pdo->exec("ALTER TABLE film_reviews ADD COLUMN is_spoiler TINYINT(1) NOT NULL DEFAULT 0 AFTER comment");
    }
    if (!$pdo->query("SHOW COLUMNS FROM film_reviews LIKE 'updated_at'")->fetch()) {
        $pdo->exec("ALTER TABLE film_reviews ADD COLUMN updated_at DATETIME DEFAULT NULL AFTER created_at");
    }
    if (!$pdo->query("SHOW INDEX FROM film_reviews WHERE Key_name = 'uq_reviews_film_user'")->fetch()) {
        try {
            $pdo->exec("ALTER TABLE film_reviews ADD UNIQUE KEY uq_reviews_film_user (film_id, user_id)");
        } catch (Throwable $e) {
            // Tetap berjalan jika data duplikat lama sudah ada; validasi kelayakan di server tetap memblokir duplikat baru.
        }
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS review_votes (
        review_id  INT UNSIGNED NOT NULL,
        user_id    INT UNSIGNED NOT NULL,
        dir        ENUM('up','down') NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (review_id, user_id),
        CONSTRAINT fk_rv_vote_review FOREIGN KEY (review_id) REFERENCES film_reviews(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS review_reports (
        review_id  INT UNSIGNED NOT NULL,
        user_id    INT UNSIGNED NOT NULL,
        reason     VARCHAR(255) NOT NULL DEFAULT '',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (review_id, user_id),
        CONSTRAINT fk_rv_rep_review FOREIGN KEY (review_id) REFERENCES film_reviews(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
}

// Syarat ulasan: wajib login, punya tiket lunas & sudah check-in untuk film ini, dan belum pernah mengulas film ini.
function reviewEligibility(PDO $pdo, int $filmId, ?int $userId): array {
    if (!$userId) return ['can_review' => false, 'reason' => 'login'];

    $dup = $pdo->prepare('SELECT 1 FROM film_reviews WHERE film_id = ? AND user_id = ? LIMIT 1');
    $dup->execute([$filmId, $userId]);
    if ($dup->fetchColumn()) {
        return ['can_review' => false, 'reason' => 'already_reviewed'];
    }

    ensureOrdersStatusColumn($pdo);
    $st = $pdo->prepare(
        "SELECT
            COALESCE(MAX(CASE WHEN o.payment_status = 'paid' THEN 1 ELSE 0 END), 0) AS has_paid,
            COALESCE(MAX(CASE WHEN o.payment_status = 'paid' AND o.redeemed_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS has_checked_in
         FROM orders o
         JOIN schedules s ON s.id = o.schedule_id
         WHERE o.user_id = ? AND o.order_type = 'ticket' AND s.film_id = ?"
    );
    $st->execute([$userId, $filmId]);
    $row = $st->fetch() ?: ['has_paid' => 0, 'has_checked_in' => 0];

    if ((int)$row['has_checked_in'] === 1) return ['can_review' => true, 'reason' => 'ok'];
    if ((int)$row['has_paid'] === 1) return ['can_review' => false, 'reason' => 'not_checked_in'];
    return ['can_review' => false, 'reason' => 'no_ticket'];
}

try {
    $pdo = db();
    ensureReviewsTable($pdo);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $filmId = filter_input(INPUT_GET, 'film_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$filmId) { http_response_code(400); exit('{"error":"film_id tidak valid"}'); }

        $sortRaw = (string)($_GET['sort'] ?? 'newest');
        $sortMap = [
            'newest'  => 'id DESC',
            'helpful' => '(CAST(upvotes AS SIGNED) - CAST(downvotes AS SIGNED)) DESC, upvotes DESC, id DESC',
            'highest' => 'rating DESC, id DESC',
            'lowest'  => 'rating ASC, id DESC',
        ];
        $orderSql = $sortMap[$sortRaw] ?? $sortMap['newest'];

        $limit  = max(1, min(50, (int)($_GET['limit'] ?? 10)));
        $offset = max(0, (int)($_GET['offset'] ?? 0));

        $starsRaw = trim((string)($_GET['stars'] ?? ''));
        $stars = [];
        if ($starsRaw !== '') {
            foreach (explode(',', $starsRaw) as $sv) {
                $n = (int)$sv;
                if ($n >= 1 && $n <= 5) $stars[$n] = $n;
            }
            $stars = array_values($stars);
        }

        // Breakdown bintang & rata-rata akurat dari SELURUH ulasan (tidak terpotong pagination).
        $counts = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        $brk = $pdo->prepare('SELECT rating, COUNT(*) AS c FROM film_reviews WHERE film_id = ? GROUP BY rating');
        $brk->execute([$filmId]);
        $totalAll = 0;
        $sumStars = 0;
        foreach ($brk->fetchAll() as $br) {
            $k = (int)$br['rating'];
            $c = (int)$br['c'];
            if (isset($counts[$k])) {
                $counts[$k] = $c;
                $totalAll  += $c;
                $sumStars  += $k * $c;
            }
        }
        $avgRating = $totalAll > 0 ? round($sumStars / $totalAll, 1) : 0.0;

        $uid = !empty($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null;

        $whereSql = 'film_id = ?';
        $params   = [$filmId];
        if ($stars) {
            $whereSql .= ' AND rating IN (' . implode(',', array_fill(0, count($stars), '?')) . ')';
            array_push($params, ...$stars);
        }

        $cntSt = $pdo->prepare("SELECT COUNT(*) FROM film_reviews WHERE {$whereSql}");
        $cntSt->execute($params);
        $filteredTotal = (int)$cntSt->fetchColumn();

        $mineExpr  = $uid ? 'COALESCE(user_id = ?, 0)' : '0';
        $selParams = $uid ? [$uid, ...$params] : $params;
        $st = $pdo->prepare(
            "SELECT id, author_name, rating, comment, is_spoiler, upvotes, downvotes,
                    (user_id IS NOT NULL) AS verified, {$mineExpr} AS is_mine, created_at, updated_at
             FROM film_reviews
             WHERE {$whereSql}
             ORDER BY is_mine DESC, {$orderSql}
             LIMIT {$limit} OFFSET {$offset}"
        );
        $st->execute($selParams);
        $reviews = $st->fetchAll();

        $elig      = reviewEligibility($pdo, $filmId, $uid);
        $myVotes   = [];
        $myReports = [];
        if ($uid && $reviews) {
            $rids = array_map(fn($r) => (int)$r['id'], $reviews);
            $ph   = implode(',', array_fill(0, count($rids), '?'));
            $vs   = $pdo->prepare("SELECT review_id, dir FROM review_votes WHERE user_id = ? AND review_id IN ($ph)");
            $vs->execute([$uid, ...$rids]);
            foreach ($vs->fetchAll() as $vr) $myVotes[(string)$vr['review_id']] = $vr['dir'];

            $rs = $pdo->prepare("SELECT review_id FROM review_reports WHERE user_id = ? AND review_id IN ($ph)");
            $rs->execute([$uid, ...$rids]);
            foreach ($rs->fetchAll() as $rr) $myReports[(string)$rr['review_id']] = true;
        }

        echo json_encode([
            'avg'            => $avgRating,
            'count'          => $totalAll,
            'counts'         => $counts,
            'filtered_total' => $filteredTotal,
            'has_more'       => ($offset + count($reviews)) < $filteredTotal,
            'reviews'        => $reviews,
            'can_review'     => $elig['can_review'],
            'review_reason'  => $elig['reason'],
            'my_votes'       => (object)$myVotes,
            'my_reports'     => (object)$myReports,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit('{"error":"Method not allowed"}');
    }
    enforceSameOriginPost();

    $in  = json_decode(file_get_contents('php://input'), true) ?: [];
    $act = (string)($in['action'] ?? '');

    // Upvote / downvote berbasis server (maks 1 vote per pengguna login per ulasan; menolak vote ulasan sendiri).
    if ($act === 'vote') {
        if (empty($_SESSION['user']['id'])) {
            http_response_code(401);
            exit('{"error":"Silakan masuk terlebih dahulu untuk memberi vote.","need_login":true}');
        }
        $uid = (int)$_SESSION['user']['id'];
        $id  = (int)($in['id'] ?? 0);
        $dir = (string)($in['dir'] ?? '');
        if ($id <= 0 || !in_array($dir, ['up', 'down', ''], true)) {
            http_response_code(400);
            exit('{"error":"Data vote tidak valid"}');
        }

        $pdo->beginTransaction();
        $chk = $pdo->prepare('SELECT id, user_id FROM film_reviews WHERE id = ? FOR UPDATE');
        $chk->execute([$id]);
        $rev = $chk->fetch();
        if (!$rev) {
            $pdo->rollBack();
            http_response_code(404);
            exit('{"error":"Ulasan tidak ditemukan"}');
        }
        if ((int)($rev['user_id'] ?? 0) === $uid) {
            $pdo->rollBack();
            http_response_code(403);
            exit('{"error":"Kamu tidak dapat memberi vote pada ulasanmu sendiri."}');
        }
        $curSt = $pdo->prepare('SELECT dir FROM review_votes WHERE review_id = ? AND user_id = ?');
        $curSt->execute([$id, $uid]);
        $prev = (string)($curSt->fetchColumn() ?: '');
        $next = ($dir === '' || $dir === $prev) ? '' : $dir;

        if ($next === '') {
            $pdo->prepare('DELETE FROM review_votes WHERE review_id = ? AND user_id = ?')->execute([$id, $uid]);
        } else {
            $pdo->prepare('INSERT INTO review_votes (review_id, user_id, dir) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE dir = VALUES(dir)')
                ->execute([$id, $uid, $next]);
        }
        $dUp   = ($next === 'up' ? 1 : 0) - ($prev === 'up' ? 1 : 0);
        $dDown = ($next === 'down' ? 1 : 0) - ($prev === 'down' ? 1 : 0);
        if ($dUp !== 0 || $dDown !== 0) {
            $pdo->prepare('UPDATE film_reviews SET upvotes = GREATEST(0, CAST(upvotes AS SIGNED) + ?), downvotes = GREATEST(0, CAST(downvotes AS SIGNED) + ?) WHERE id = ?')
                ->execute([$dUp, $dDown, $id]);
        }
        $st = $pdo->prepare('SELECT id, upvotes, downvotes FROM film_reviews WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        $pdo->commit();

        echo json_encode($row + ['my_vote' => $next]);
        exit;
    }

    // Laporan ulasan berbasis server (maks 1 laporan per pengguna login per ulasan; menolak lapor ulasan sendiri).
    if ($act === 'report') {
        if (empty($_SESSION['user']['id'])) {
            http_response_code(401);
            exit('{"error":"Silakan masuk terlebih dahulu untuk melaporkan ulasan.","need_login":true}');
        }
        $uid    = (int)$_SESSION['user']['id'];
        $id     = (int)($in['id'] ?? 0);
        $reason = trim(reviewStrCut((string)($in['reason'] ?? ''), 255)) ?: 'Dilaporkan pengguna';
        if ($id <= 0) { http_response_code(400); exit('{"error":"ID ulasan tidak valid"}'); }

        $chk = $pdo->prepare('SELECT id, user_id FROM film_reviews WHERE id = ?');
        $chk->execute([$id]);
        $rev = $chk->fetch();
        if (!$rev) { http_response_code(404); exit('{"error":"Ulasan tidak ditemukan"}'); }
        if ((int)($rev['user_id'] ?? 0) === $uid) {
            http_response_code(403);
            exit('{"error":"Kamu tidak dapat melaporkan ulasanmu sendiri."}');
        }

        try {
            $pdo->prepare('INSERT INTO review_reports (review_id, user_id, reason) VALUES (?, ?, ?)')->execute([$id, $uid, $reason]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                http_response_code(409);
                exit('{"error":"Kamu sudah melaporkan ulasan ini sebelumnya."}');
            }
            throw $e;
        }
        $pdo->prepare('UPDATE film_reviews SET report_count = report_count + 1, report_reason = ? WHERE id = ?')
            ->execute([$reason, $id]);
        $st = $pdo->prepare('SELECT id, report_count FROM film_reviews WHERE id = ?');
        $st->execute([$id]);
        echo json_encode(['ok' => true] + $st->fetch());
        exit;
    }

    // Edit ulasan sendiri.
    if ($act === 'update') {
        if (empty($_SESSION['user']['id'])) {
            http_response_code(401);
            exit('{"error":"Silakan masuk terlebih dahulu."}');
        }
        $uid       = (int)$_SESSION['user']['id'];
        $id        = (int)($in['id'] ?? 0);
        $rating    = (int)($in['rating'] ?? 0);
        $comment   = trim(reviewStrCut((string)($in['comment'] ?? ''), 1000));
        $isSpoiler = !empty($in['is_spoiler']) ? 1 : 0;

        if ($id <= 0 || $rating < 1 || $rating > 5 || reviewStrLen($comment) < 3) {
            http_response_code(400);
            exit(json_encode(['error' => 'Pilih rating 1–5 bintang dan tulis ulasan (min. 3 karakter).']));
        }
        $chk = $pdo->prepare('SELECT id FROM film_reviews WHERE id = ? AND user_id = ?');
        $chk->execute([$id, $uid]);
        if (!$chk->fetchColumn()) {
            http_response_code(403);
            exit('{"error":"Ulasan tidak ditemukan atau bukan milikmu."}');
        }
        $pdo->prepare('UPDATE film_reviews SET rating = ?, comment = ?, is_spoiler = ?, updated_at = NOW() WHERE id = ? AND user_id = ?')
            ->execute([$rating, $comment, $isSpoiler, $id, $uid]);
        $st = $pdo->prepare('SELECT id, author_name, rating, comment, is_spoiler, upvotes, downvotes, 1 AS verified, 1 AS is_mine, created_at, updated_at FROM film_reviews WHERE id = ?');
        $st->execute([$id]);
        echo json_encode($st->fetch(), JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Hapus ulasan sendiri.
    if ($act === 'delete') {
        if (empty($_SESSION['user']['id'])) {
            http_response_code(401);
            exit('{"error":"Silakan masuk terlebih dahulu."}');
        }
        $uid = (int)$_SESSION['user']['id'];
        $id  = (int)($in['id'] ?? 0);
        if ($id <= 0) { http_response_code(400); exit('{"error":"ID ulasan tidak valid"}'); }

        $del = $pdo->prepare('DELETE FROM film_reviews WHERE id = ? AND user_id = ?');
        $del->execute([$id, $uid]);
        if ($del->rowCount() === 0) {
            http_response_code(403);
            exit('{"error":"Ulasan tidak ditemukan atau bukan milikmu."}');
        }
        echo json_encode(['ok' => true]);
        exit;
    }

    // Tambah ulasan: wajib sesi PHP login SERTA tiket lunas + sudah check-in untuk film ini (maks 1 ulasan/akun/film).
    if (empty($_SESSION['user']['id']) || empty($_SESSION['user']['name'])) {
        http_response_code(401);
        exit('{"error":"Silakan masuk terlebih dahulu untuk memberi ulasan."}');
    }
    $userId    = (int)$_SESSION['user']['id'];
    $filmId    = (int)($in['film_id'] ?? 0);
    $author    = trim(reviewStrCut((string)$_SESSION['user']['name'], 80));
    $rating    = (int)($in['rating'] ?? 0);
    $comment   = trim(reviewStrCut((string)($in['comment'] ?? ''), 1000));
    $isSpoiler = !empty($in['is_spoiler']) ? 1 : 0;

    if ($filmId <= 0 || $rating < 1 || $rating > 5 || reviewStrLen($author) < 2 || reviewStrLen($comment) < 3) {
        http_response_code(400);
        exit(json_encode(['error' => 'Pilih rating 1–5 bintang dan tulis ulasan (min. 3 karakter).']));
    }

    $chk = $pdo->prepare('SELECT 1 FROM films WHERE id = ? AND is_active = 1');
    $chk->execute([$filmId]);
    if (!$chk->fetchColumn()) {
        http_response_code(404);
        exit('{"error":"Film tidak ditemukan"}');
    }

    $elig = reviewEligibility($pdo, $filmId, $userId);
    if (!$elig['can_review']) {
        if ($elig['reason'] === 'already_reviewed') {
            http_response_code(409);
            exit('{"error":"Kamu sudah memberikan ulasan untuk film ini."}');
        }
        http_response_code(403);
        $errMsg = $elig['reason'] === 'not_checked_in'
            ? 'Tiketmu sudah lunas, namun ulasan baru bisa dikirim setelah tiket di-check-in petugas saat masuk studio.'
            : 'Hanya penonton yang sudah membeli tiket dan check-in untuk film ini yang dapat memberi ulasan.';
        exit(json_encode(['error' => $errMsg]));
    }

    try {
        $ins = $pdo->prepare('INSERT INTO film_reviews (film_id, user_id, author_name, rating, comment, is_spoiler) VALUES (?, ?, ?, ?, ?, ?)');
        $ins->execute([$filmId, $userId, $author, $rating, $comment, $isSpoiler]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            http_response_code(409);
            exit('{"error":"Kamu sudah memberikan ulasan untuk film ini."}');
        }
        throw $e;
    }
    $newId = (int)$pdo->lastInsertId();

    $st = $pdo->prepare('SELECT id, author_name, rating, comment, is_spoiler, upvotes, downvotes, 1 AS verified, 1 AS is_mine, created_at, updated_at FROM film_reviews WHERE id = ?');
    $st->execute([$newId]);
    http_response_code(201);
    echo json_encode($st->fetch(), JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    echo json_encode(['error' => 'Gagal memproses ulasan.']);
}
