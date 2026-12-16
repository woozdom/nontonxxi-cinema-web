<?php
require __DIR__. '/api/db.php';

$h = fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

$film = false;
$hasUpcomingSched = false;
$error = '';

if(!$id) {
    http_response_code(404);
    $error = 'Film tidak ditemukan';
} else {
    try {
        $pdo = db();
        syncFilmStatuses($pdo);
        $stmt = $pdo->prepare("SELECT * FROM films WHERE id = ? AND is_active = 1 AND status IN ('now_playing', 'coming_soon', 'ended')");
        $stmt->execute([$id]);
        $film = $stmt->fetch(PDO::FETCH_ASSOC);
        if(!$film) {
            http_response_code(404);
            $error = 'film tidak ditemukan atau sudah tidak tersedia';
        } else {
            $sc = $pdo->prepare("SELECT 1 FROM schedules s JOIN cafes c ON c.id = s.cafe_id WHERE s.film_id = ? AND s.is_active = 1 AND c.is_active = 1 AND (s.show_date > CURDATE() OR (s.show_date = CURDATE() AND s.show_time >= CURTIME())) LIMIT 1");
            $sc->execute([$id]);
            $hasUpcomingSched = (bool)$sc->fetchColumn();
        }
    } catch(Throwable $e){
        http_response_code(500);
        $error = 'Gagal memuat informasi film.';
    }
}

$info = fn($key) => trim((string)($film[$key] ?? '')) ?: 'Belum ada informasi.';
$credits = ['Produser' => 'producer', 'Sutradara' => 'director', 'Penulis' => 'writer', 'Production' => 'production'];
$ytId = $film ? youtubeVideoId($film['trailer_url'] ?? '') : null;
$dur  = $film ? floor((int)$film['duration'] / 60) . 'j ' . ((int)$film['duration'] % 60) . 'm' : '';
$scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == 443)) ? 'https' : 'http';
$ogDesc = $film ? trim(preg_replace('/\s+/', ' ', substr((string)($film['synopsis'] ?? ''), 0, 160))) : 'Detail film dan jadwal tayang di NontonXXI.';
$ogImg  = '';
if ($film && !empty($film['poster'])) {
    $p = (string)$film['poster'];
    $ogImg = preg_match('#^https?://#i', $p) ? $p : "{$scheme}://{$_SERVER['HTTP_HOST']}/" . ltrim($p, '/');
}
?>

<!DOCTYPE html>
<html lang="id" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $h($film ? $film['title'] : 'Detail Film')?> - NontonXXI</title>
    <meta name="description" content="<?= $h($ogDesc) ?>">
    <meta property="og:type" content="video.movie">
    <meta property="og:title" content="<?= $h($film ? $film['title'] . ' – NontonXXI' : 'Detail Film – NontonXXI') ?>">
    <meta property="og:description" content="<?= $h($ogDesc) ?>">
    <?php if ($ogImg): ?><meta property="og:image" content="<?= $h($ogImg) ?>"><?php endif; ?>
    <link href="/css/bootstrap.min.css" rel="stylesheet">
    <link href="/css/bootstrap-icons.min.css?v=2" rel="stylesheet">
    <link href="css/style.css?v=7" rel="stylesheet">
    <link href="css/film-detail.css?v=8" rel="stylesheet">
  <link rel="icon" type="image/svg+xml" href="/favicon.svg">
</head>
<body class="film-detail-page">
    <nav class="top-nav">
        <div class="container detail-container py-2 d-flex justify-content-between align-items-center gap-2">
            <a href="/home.html" class="logo-nonton text-decoration-none"><span class="script">Nonton</span>XXI</a>
            <div class="nav-user"></div>
        </div>
    </nav>
    <main class="container detail-container py-4 py-lg-5">

        <a href="home.html" class="detail-back d-inline-flex align-items-center gap-2 text-decoration-none mb-3"><i class="bi bi-arrow-left" aria-hidden="true"></i><span>Kembali ke Beranda</span></a>
        <?php if(!$film): ?>
            <div class="alert alert-warning" role="alert">
                <?= $h($error) ?>
            </div>
        <?php else: ?>
            <div class="row g-4 g-lg-5 align-items-start">
                <aside class="col-md-4">
                    <img src="<?= $h($film['poster']) ?>" alt="Poster <?= $h($film['title']) ?>" class="detail-poster img-fluid w-100 mb-4">
                    <section class="mb-3">
                        <h2 class="detail-heading">Pemeran</h2>
                        <p class="detail-copy mb-0"><?= nl2br($h($info('actors'))) ?></p>
                    </section>
                    <div class="d-flex flex-wrap gap-2">
                        <?php if($film['status'] === 'now_playing'): ?>
                            <a href="ticket.php?film_id=<?= (int)$film['id'] ?>" class="btn btn-detail-ticket rounded-pill px-4 py-2">Beli Tiket <i class="bi bi-ticket-perforated ms-2"></i></a>
                        <?php elseif ($hasUpcomingSched): ?>
                            <a href="ticket.php?film_id=<?= (int)$film['id'] ?>" class="btn btn-detail-ticket rounded-pill px-4 py-2">Pre-Sale Tiket <i class="bi bi-ticket-perforated ms-2"></i></a>
                        <?php elseif ($film['status'] === 'ended'): ?>
                            <span class="btn btn-outline-secondary rounded-pill px-4 py-2 disabled">Penayangan Selesai</span>
                        <?php else: ?>
                            <span class="btn btn-outline-warning rounded-pill px-4 py-2">Segera Tayang</span>
                        <?php endif; ?>
                        <?php if ($ytId): ?>
                            <button type="button" class="btn btn-outline-light rounded-pill px-4 py-2" data-bs-toggle="modal" data-bs-target="#trailer-modal"><i class="bi bi-play-circle-fill text-warning me-2"></i>Tonton Trailer</button>
                        <?php endif; ?>
                    </div>
                </aside>
                <article class="col-md-8">
                    <h1 class="detail-title mb-2"><?= $h($film['title'])?></h1>
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                        <span class="badge text-bg-warning text-dark fw-semibold"><?= $h($film['age_rating']) ?></span>
                        <span class="badge text-bg-secondary"><?= $h($film['format']) ?></span>
                        <span class="badge text-bg-dark border border-secondary"><?= $h($dur) ?></span>
                        <span class="detail-genre mb-0 ms-1"><?= $h($film['genre']) ?></span>
                    </div>
                    <section class="mb-4">
                        <h2 class="detail-heading">Sinopsis</h2>
                        <p class="detail-copy mb-0"><?= nl2br($h($info('synopsis'))) ?></p>
                    </section>
                    <div class="row g-4 align-items-start">
                        <div class="col-lg-5">
                            <?php foreach ($credits as $label => $key): ?>
                                <section class="mb-4">
                                    <h2 class="detail-heading"><?= $h($label) ?></h2>
                                    <p class="detail-copy mb-0"><?= nl2br($h($info($key))) ?></p>
                                </section>
                            <?php endforeach; ?>
                        </div>
                        <div class="col-lg-7">
                            <div id="rv-breakdown" class="rv-box"></div>
                        </div>
                    </div>
                </article>
            </div>

            <section id="reviews-section" class="mt-5 pt-4 border-top border-secondary-subtle" data-film-id="<?= (int)$film['id'] ?>">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <h2 class="detail-heading mb-0">Ulasan Penonton</h2>
                    <div id="rv-summary" class="d-flex align-items-baseline gap-2"></div>
                </div>

                <div id="rv-login-prompt" class="rv-box d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4" hidden>
                    <span class="small text-body-secondary">Masuk terlebih dahulu untuk memberi rating dan ulasan.</span>
                    <button type="button" id="rv-login-btn" class="btn btn-detail-ticket btn-sm rounded-pill px-4">Masuk</button>
                </div>

                <div id="rv-elig-msg" class="rv-box small text-body-secondary mb-4" hidden></div>

                <form id="rv-form" class="rv-box mb-4" hidden>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <div>
                            <label class="form-label small text-body-secondary d-block mb-1">Beri Rating</label>
                            <div class="rv-stars" role="radiogroup" aria-label="Pilih rating bintang">
                                <?php for ($s = 1; $s <= 5; $s++): ?>
                                    <button type="button" class="rv-star" role="radio" aria-checked="false" aria-label="<?= $s ?> bintang"><i class="bi bi-star"></i></button>
                                <?php endfor; ?>
                            </div>
                        </div>
                        <span id="rv-author-label" class="small text-body-secondary"></span>
                    </div>
                    <div class="mb-2">
                        <textarea id="rv-comment" class="form-control bg-dark text-white border-secondary" rows="3" placeholder="Tulis ulasan singkat tentang film ini (minimal 3 karakter)..." minlength="3" maxlength="1000" required></textarea>
                    </div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <label class="form-check form-check-inline m-0 d-inline-flex align-items-center gap-2" style="cursor:pointer">
                            <input class="form-check-input m-0" type="checkbox" id="rv-spoiler" value="1">
                            <span class="small text-body-secondary"><i class="bi bi-eye-slash me-1"></i>Mengandung spoiler</span>
                        </label>
                        <small id="rv-char-count" class="text-body-secondary">0 / 1000</small>
                    </div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <span id="rv-msg" class="small text-warning"></span>
                        <div class="d-flex gap-2 ms-auto">
                            <button type="button" id="rv-cancel-edit" class="btn btn-outline-light rounded-pill px-3 d-none">Batal</button>
                            <button type="submit" id="rv-submit-btn" class="btn btn-detail-ticket rounded-pill px-4">Kirim Ulasan</button>
                        </div>
                    </div>
                </form>

                <div id="rv-controls" class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 d-none">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span id="rv-filter-info" class="small text-body-secondary"></span>
                        <button type="button" id="rv-reset-filter" class="btn btn-outline-warning btn-sm rounded-pill px-3 d-none">Reset filter</button>
                    </div>
                    <div class="d-flex align-items-center gap-2 ms-auto">
                        <label for="rv-sort" class="small text-body-secondary text-nowrap mb-0">Urutkan:</label>
                        <select id="rv-sort" class="form-select form-select-sm bg-dark text-white border-secondary" style="width:auto">
                            <option value="newest">Terbaru</option>
                            <option value="helpful">Paling Membantu</option>
                            <option value="highest">Rating Tertinggi</option>
                            <option value="lowest">Rating Terendah</option>
                        </select>
                    </div>
                </div>

                <div id="rv-list" class="d-grid gap-3"></div>
                <div id="rv-more-wrap" class="text-center mt-3 d-none">
                    <button type="button" id="rv-more-btn" class="btn btn-outline-warning btn-sm rounded-pill px-4">Muat lebih banyak</button>
                </div>
            </section>

            <div class="modal fade" id="rv-report-modal" tabindex="-1" aria-labelledby="rv-report-title" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <form id="rv-report-form" class="modal-content" style="background:#141414;border:1px solid #cfa11c;border-radius:1rem">
                        <div class="modal-header border-secondary-subtle">
                            <h3 id="rv-report-title" class="modal-title fs-5 text-white"><i class="bi bi-flag-fill text-danger me-2"></i>Laporkan Ulasan</h3>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Tutup"></button>
                        </div>
                        <div class="modal-body">
                            <p class="small text-body-secondary mb-2">Pilih alasan melaporkan ulasan ini:</p>
                            <div class="d-grid gap-2 mb-3">
                                <?php foreach (['Kata kasar / tidak pantas', 'Spam / promosi', 'Spoiler film', 'Lainnya'] as $idx => $opt): ?>
                                    <label class="form-check p-2 px-3 rounded-3 border border-secondary-subtle d-flex align-items-center gap-2 m-0" style="cursor:pointer;background:#1b1b1b">
                                        <input class="form-check-input m-0" type="radio" name="rv_reason_opt" value="<?= $h($opt) ?>"<?= $idx === 0 ? ' checked' : '' ?>>
                                        <span class="small text-white"><?= $h($opt) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <input id="rv-report-note" type="text" class="form-control bg-dark text-white border-secondary" placeholder="Catatan tambahan (opsional)" maxlength="200">
                            <div id="rv-report-err" class="small text-danger mt-2"></div>
                        </div>
                        <div class="modal-footer border-secondary-subtle">
                            <button type="button" class="btn btn-outline-light btn-sm rounded-pill px-3" data-bs-dismiss="modal">Batal</button>
                            <button type="submit" class="btn btn-danger btn-sm rounded-pill px-4 fw-semibold">Kirim Laporan</button>
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    </main>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <?php if ($ytId): ?>
    <div class="modal fade" id="trailer-modal" tabindex="-1" aria-labelledby="trailer-title" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content" style="background:#141414;border:1px solid #cfa11c;border-radius:1rem;overflow:hidden">
                <div class="modal-header border-secondary-subtle">
                    <h3 id="trailer-title" class="modal-title fs-5 text-white"><i class="bi bi-play-circle-fill text-warning me-2"></i>Trailer – <?= $h($film['title']) ?></h3>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body p-0">
                    <div class="ratio ratio-16x9 bg-black">
                        <iframe id="trailer-frame" src="" title="Trailer <?= $h($film['title']) ?>" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <script>
        (() => {
            const m = document.getElementById("trailer-modal");
            const f = document.getElementById("trailer-frame");
            const src = "https://www.youtube.com/embed/<?= $h($ytId) ?>?autoplay=1&rel=0";
            m.addEventListener("show.bs.modal", () => { f.src = src; });
            m.addEventListener("hidden.bs.modal", () => { f.src = ""; });
        })();
    </script>
    <?php endif; ?>
    <script src="/js/user.js?v=6"></script>
    <script src="/js/reviews.js?v=7"></script>
</body>
</html>