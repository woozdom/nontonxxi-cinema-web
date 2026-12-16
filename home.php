<?php
// Beranda dirender di server (SSR) agar poster LCP langsung ditemukan, CSS tidak memblokir render, dan CLS ~0.00.
// Sengaja tidak memanggil session_start() agar bfcache tetap aktif; sinkronisasi login ditangani js/user.js.
require __DIR__ . '/api/db.php';

$h   = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$dur = fn($m) => floor((int)$m / 60) . 'j ' . ((int)$m % 60) . 'm';

$films = [];
$banners = [
    ['image' => 'img/banner-1.jpg', 'title' => 'Super delicious food menu'],
    ['image' => 'img/banner-2.jpg', 'title' => 'Great deal 10K off'],
    ['image' => 'img/banner-3.jpg', 'title' => 'Special food menu'],
];
$ssrOk = false;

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
    try {
        $bRows = $pdo->query("SELECT title, image FROM banners WHERE placement = 'home' AND is_active = 1 ORDER BY id")->fetchAll();
        if ($bRows) $banners = $bRows;
    } catch (Throwable $e) {}
    $ssrOk = true;
} catch (Throwable $e) {
    // Fallback aman: js/home.js akan otomatis memuat data lewat fetch('api/films.php').
}

$nowPlaying = array_values(array_filter($films, fn($f) => ($f['status'] ?? '') === 'now_playing'));
$heroPool   = array_slice($nowPlaying ?: $films, 0, 5);
$hero       = $heroPool[0] ?? null;
$heroPoster = ($hero && !empty($hero['poster'])) ? (string)$hero['poster'] : 'img/makan.jpg';
$heroCanPre = $hero && ($hero['status'] ?? '') === 'coming_soon' && (int)($hero['upcoming_schedules'] ?? 0) > 0;

$heroEyebrow = $hero
    ? (($hero['status'] ?? '') === 'now_playing' ? 'SEDANG TAYANG PILIHAN' : ($heroCanPre ? 'PRE-SALE DIBUKA' : 'SEGERA TAYANG'))
    : 'SEDANG TAYANG PILIHAN';
$heroTitle   = $hero ? (string)$hero['title'] : 'Film Pilihan Hari Ini';
$heroSyn     = ($hero && trim((string)($hero['synopsis'] ?? '')) !== '')
    ? (string)$hero['synopsis']
    : 'Pesan tiket bioskop, pilih kursi favoritmu, dan nikmati camilan XXI Foodies tanpa antre.';
$heroDetail  = $hero ? ('film-detail.php?id=' . (int)$hero['id']) : '/film.html';
if ($hero && ($hero['status'] ?? '') === 'now_playing') {
    $heroTicketHref = 'ticket.php?film_id=' . (int)$hero['id'];
    $heroTicketLbl  = '<i class="bi bi-ticket-perforated me-2"></i>Beli Tiket';
} elseif ($heroCanPre) {
    $heroTicketHref = 'ticket.php?film_id=' . (int)$hero['id'];
    $heroTicketLbl  = '<i class="bi bi-ticket-perforated me-2"></i>Pre-Sale Tiket';
} else {
    $heroTicketHref = $hero ? $heroDetail : '/bioskop.html';
    $heroTicketLbl  = $hero ? 'Lihat Info' : '<i class="bi bi-ticket-perforated me-2"></i>Beli Tiket';
}

$posterOrigin = '';
if (preg_match('#^(https?://[^/]+)#i', $heroPoster, $pm)) {
    $posterOrigin = $pm[1];
}
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
?><!doctype html>
<html lang="id" data-bs-theme="dark">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>NontonXXI – Beranda</title>
  <meta name="description" content="Pesan tiket bioskop dan makanan NontonXXI. Lihat film sedang tayang, jadwal bioskop, dan menu foodies.">
  <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
<?php if ($posterOrigin !== ''): ?>
  <link rel="preconnect" href="<?= $h($posterOrigin) ?>" crossorigin>
<?php endif; ?>
  <link rel="preload" as="font" href="/fonts/sen.woff2" type="font/woff2" crossorigin>
  <link rel="preload" as="font" href="/fonts/taviraj.woff2" type="font/woff2" crossorigin>
  <link rel="preload" as="font" href="/fonts/style-script.woff2" type="font/woff2" crossorigin>
  <link rel="preload" as="font" href="/fonts/viga.woff2" type="font/woff2" crossorigin>
  <link rel="preload" as="image" href="<?= $h($heroPoster) ?>" fetchpriority="high">
  <style>
    @font-face{font-family:"Sen";src:url("/fonts/sen.woff2") format("woff2");font-display:optional}
    @font-face{font-family:"Taviraj";src:url("/fonts/taviraj.woff2") format("woff2");font-display:swap}
    @font-face{font-family:"Style Script";src:url("/fonts/style-script.woff2") format("woff2");font-display:swap}
    @font-face{font-family:"Viga";src:url("/fonts/viga.woff2") format("woff2");font-display:optional}
    :root{--gold:#cfa11c;--ink:#0d0d0d;--font-body:"Sen",system-ui,sans-serif;--font-heading:"Sen",system-ui,sans-serif;--bs-secondary-color:rgba(222,226,230,.75)}
    *,::after,::before{box-sizing:border-box}
    body{margin:0;min-height:100vh;font-family:var(--font-body);font-size:1rem;line-height:1.5;color:#fff;background:#0d0d0d;-webkit-text-size-adjust:100%}
    h1,h2,h3{margin-top:0;margin-bottom:.5rem;font-weight:500;line-height:1.2}p{margin-top:0;margin-bottom:1rem}a{color:inherit}
    .bi{display:inline-block;width:1em;height:1em;line-height:1;vertical-align:-.125em}
    .top-nav{position:sticky;top:0;z-index:1030;background:rgba(13,13,13,.88);backdrop-filter:blur(10px);border-bottom:1px solid rgba(255,255,255,.08)}
    .top-nav>.container{min-height:54px}
    .logo-nonton{font-family:"Taviraj",serif;font-size:1.5rem;color:var(--gold);text-decoration:none}
    .script{font-family:"Style Script",cursive}
    .nav-user{display:flex;align-items:center;gap:1rem;min-height:32px}
    .nav-user-link{display:inline-flex;align-items:center;gap:.4rem;background:none;border:0;padding:.25rem .4rem;color:#e6e6e6;font-size:.88rem;text-decoration:none;cursor:pointer}
    .container{width:100%;padding-right:.75rem;padding-left:.75rem;margin-right:auto;margin-left:auto}.container.v2-wrap{max-width:1152px}
    .row{--bs-gutter-x:1.5rem;--bs-gutter-y:0;display:flex;flex-wrap:wrap;margin-top:calc(-1 * var(--bs-gutter-y));margin-right:calc(-.5 * var(--bs-gutter-x));margin-left:calc(-.5 * var(--bs-gutter-x))}
    .row>*{flex-shrink:0;width:100%;max-width:100%;padding-right:calc(var(--bs-gutter-x) * .5);padding-left:calc(var(--bs-gutter-x) * .5);margin-top:var(--bs-gutter-y)}
    .g-3{--bs-gutter-x:1rem;--bs-gutter-y:1rem}.g-4{--bs-gutter-x:1.5rem;--bs-gutter-y:1.5rem}
    .row-cols-2>*{flex:0 0 auto;width:50%}.col{flex:1 0 0%}
    .order-1{order:1}.order-2{order:2}
    .d-flex{display:flex!important}.d-none{display:none!important}.flex-wrap{flex-wrap:wrap!important}.flex-grow-1{flex-grow:1!important}.justify-content-between{justify-content:space-between!important}.align-items-center{align-items:center!important}
    .gap-2{gap:.5rem!important}.gap-3{gap:1rem!important}.py-2{padding-top:.5rem!important;padding-bottom:.5rem!important}.py-3{padding-top:1rem!important;padding-bottom:1rem!important}.py-4{padding-top:1.5rem!important;padding-bottom:1.5rem!important}.px-4{padding-right:1.5rem!important;padding-left:1.5rem!important}
    .mt-2{margin-top:.5rem!important}.mt-auto{margin-top:auto!important}.mb-0{margin-bottom:0!important}.mb-2{margin-bottom:.5rem!important}.mb-3{margin-bottom:1rem!important}.mb-4{margin-bottom:1.5rem!important}.mb-5{margin-bottom:3rem!important}.me-1{margin-right:.25rem!important}.me-2{margin-right:.5rem!important}
    @media(min-width:576px){.d-sm-inline{display:inline!important}}
    @media(min-width:768px){.d-md-none{display:none!important}.row-cols-md-3>*{flex:0 0 auto;width:33.333333%}.g-md-4{--bs-gutter-x:1.5rem;--bs-gutter-y:1.5rem}}
    @media(min-width:992px){.col-lg-7{flex:0 0 auto;width:58.333333%}.col-lg-5{flex:0 0 auto;width:41.666667%}.row-cols-lg-4>*{flex:0 0 auto;width:25%}.order-lg-1{order:1}.order-lg-2{order:2}.py-lg-4{padding-top:1.5rem!important;padding-bottom:1.5rem!important}.mb-lg-4{margin-bottom:1.5rem!important}}
    .text-center{text-align:center!important}.text-decoration-none{text-decoration:none!important}.text-warning{color:#ffc107!important}.text-body-secondary{color:var(--bs-secondary-color)!important}
    .h6{font-size:1rem}.small{font-size:.875em}.fw-bold{font-weight:700!important}.rounded-pill{border-radius:50rem!important}
    .btn{display:inline-block;padding:.375rem .75rem;font-size:1rem;line-height:1.5;text-align:center;text-decoration:none;border:1px solid transparent;cursor:pointer}.btn-sm{padding:.25rem .5rem;font-size:.875rem}
    .form-control{display:block;width:100%;font-family:inherit;font-size:1rem;line-height:1.5;color:#fff;appearance:none;border-radius:.375rem}
    .v2-hero{background:radial-gradient(ellipse 70% 60% at 75% 35%,rgba(231,195,1,.16),transparent 70%),#0d0d0d;border-bottom:1px solid #222}
    .v2-tagline{font-family:var(--font-heading);font-size:clamp(1.2rem,2.2vw,1.55rem);color:var(--gold);letter-spacing:.01em}
    .v2-eyebrow{display:inline-flex;align-items:center;gap:.45rem;padding:.25rem .8rem;border:1px solid rgba(231,195,1,.5);border-radius:2rem;background:rgba(231,195,1,.1);color:#e7c301;font-size:.75rem;font-weight:700;letter-spacing:.04em}
    .v2-hero-title{font-family:'Viga',var(--font-heading),sans-serif;font-size:clamp(2rem,4.5vw,3.4rem);font-weight:400;line-height:1.1;color:#fff;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
    .v2-meta{display:flex;flex-wrap:wrap;gap:.5rem;min-height:1.85rem;align-items:center}
    .v2-meta span{padding:.2rem .65rem;border-radius:.45rem;font-size:.78rem;background:#1a1a1a;border:1px solid #2c2c2c;color:#e0e0e0}
    .v2-meta .gold{background:#e7c301;border-color:#e7c301;color:#0d0d0d;font-weight:700}
    .v2-synopsis{color:#bdbdbd;font-size:.96rem;line-height:1.5;max-width:54ch;min-height:4.35rem;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
    .v2-btn-gold{background:#e7c301;color:#0d0d0d;border:1px solid #e7c301;font-weight:700}
    .v2-btn-outline{background:transparent;color:#e7c301;border:1px solid #cfa11c;font-weight:600}
    .v2-poster-frame{max-width:280px;margin-inline:auto;padding:.45rem;border:1px solid #cfa11c;border-radius:1.25rem;background:#141414;box-shadow:0 20px 50px rgba(0,0,0,.65)}
    .v2-poster-frame img{width:100%;height:auto;aspect-ratio:2/3;object-fit:cover;border-radius:.9rem;display:block}
    .v2-dots{display:flex;justify-content:center;align-items:center;gap:.25rem;margin-top:.45rem;min-height:28px}
    .v2-dot{display:inline-flex;align-items:center;justify-content:center;min-width:28px;height:28px;padding:0;border:0;background:transparent;cursor:pointer}
    .v2-dot::before{content:"";width:.55rem;height:.55rem;border-radius:99px;background:#3a3a3a;transition:width .2s,background .2s}
    .v2-dot.active::before{width:1.6rem;background:#e7c301}
    .v2-actions{display:grid;grid-template-columns:repeat(3,1fr);gap:.75rem;max-width:640px;margin-inline:auto}
    .v2-bento{display:flex;align-items:center;justify-content:space-between;gap:.65rem;height:100%;padding:.7rem .95rem;border:1px solid rgba(207,161,28,.55);border-radius:.9rem;background:#141414;color:#fff;text-decoration:none}
    .v2-bento-ico{width:2.2rem;height:2.2rem;flex-shrink:0;display:grid;place-items:center;border-radius:.6rem;background:rgba(231,195,1,.14);color:#e7c301;font-size:1.1rem}
    @media(max-width:575.98px){.v2-actions{gap:.5rem}.v2-bento{justify-content:center;padding:.65rem .4rem;text-align:center}.v2-bento>div{flex-direction:column;gap:.35rem!important}}
    .v2-panel{border:1px solid rgba(207,161,28,.65);border-radius:1rem;background:#141414;padding:.85rem 1rem}
    .v2-promo-stage{position:relative}.v2-promo-track{display:flex;gap:.75rem;overflow-x:auto;scroll-snap-type:x mandatory;scrollbar-width:none;min-height:150px}.v2-promo-track::-webkit-scrollbar{display:none}
    .v2-promo-item{flex:0 0 100%;min-width:0;height:auto;aspect-ratio:2/1;object-fit:cover;border-radius:.7rem;display:block;scroll-snap-align:start;background:#1c1c1c}
    @media(min-width:768px){.v2-promo-item{flex:0 0 calc((100% - 1.5rem) / 3)}}
    .v2-promo-btn{position:absolute;top:50%;transform:translateY(-50%);width:2rem;height:2rem;display:grid;place-items:center;border:1px solid rgba(231,195,1,.65);border-radius:50%;background:rgba(13,13,13,.82);color:#e7c301}
    .v2-promo-btn.prev{left:.45rem}.v2-promo-btn.next{right:.45rem}
    .v2-heading{font-family:'Viga',var(--font-heading),sans-serif;font-size:1.65rem;margin:0}
    .v2-tabs{display:inline-flex;padding:.25rem;border:1px solid #2c2c2c;border-radius:2rem;background:#141414}
    .v2-tab{border:0;background:transparent;color:#aaa;padding:.35rem 1.1rem;border-radius:2rem;font-size:.85rem;font-weight:600;cursor:pointer}
    .v2-tab.active{background:#e7c301;color:#0d0d0d}
    .v2-search{position:relative;width:100%;max-width:280px}.v2-search .bi{position:absolute;left:.9rem;top:50%;transform:translateY(-50%);color:#888}
    .v2-search input{padding:.45rem 1rem .45rem 2.3rem;background:#141414;border:1px solid #333;color:#fff;font-size:.88rem}
    .v2-movie{display:flex;flex-direction:column;height:100%;border:1px solid #242424;border-radius:1rem;background:#141414;overflow:hidden}
    .v2-movie-poster{position:relative;aspect-ratio:2/3;background:#1c1c1c;overflow:hidden;display:block}
    .v2-movie-poster img{width:100%;height:100%;object-fit:cover;display:block}
    .v2-movie-badge{position:absolute;top:.6rem;left:.6rem;padding:.15rem .55rem;border-radius:.4rem;background:rgba(13,13,13,.85);border:1px solid rgba(231,195,1,.6);color:#e7c301;font-size:.7rem;font-weight:700}
    .v2-movie-rating{position:absolute;top:.6rem;right:.6rem;display:inline-flex;align-items:center;gap:.25rem;padding:.15rem .45rem;border-radius:.4rem;background:rgba(13,13,13,.85);border:1px solid rgba(231,195,1,.6);color:#e7c301;font-size:.72rem;font-weight:700}
    .v2-movie-body{display:flex;flex-direction:column;flex:1;padding:.9rem;gap:.35rem}
    .v2-movie-title{font-size:.95rem;font-weight:700;color:#fff;margin:0;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
    .bottom-nav{position:fixed;inset:auto 0 0 0;z-index:1030;display:flex;background:#141414;border-top:1px solid #2a2a2a}
    .bottom-nav a{flex:1;display:flex;flex-direction:column;align-items:center;gap:.15rem;padding:.5rem 0;color:#979797;font-size:.7rem;text-decoration:none}
    .bottom-nav a .bi{font-size:1.3rem}.bottom-nav a.active{color:var(--gold)}
    @media(max-width:767.98px){.v2-page{padding-bottom:4.5rem}}
  </style>
  <link rel="preload" as="style" href="/css/bootstrap.min.css">
  <link href="/css/bootstrap.min.css" rel="stylesheet" media="print" onload="this.media='all'">
  <noscript><link href="/css/bootstrap.min.css" rel="stylesheet"></noscript>
  <link href="/css/style.css?v=8" rel="stylesheet" media="print" onload="this.media='all'">
  <noscript><link href="/css/style.css?v=8" rel="stylesheet"></noscript>
  <link href="/css/home.css?v=10" rel="stylesheet" media="print" onload="this.media='all'">
  <noscript><link href="/css/home.css?v=10" rel="stylesheet"></noscript>
  <link href="/css/bootstrap-icons.min.css?v=2" rel="stylesheet" media="print" onload="this.media='all'">
  <noscript><link href="/css/bootstrap-icons.min.css?v=2" rel="stylesheet"></noscript>
  <link rel="icon" type="image/svg+xml" href="/favicon.svg">
</head>
<body class="v2-page">
  <nav class="top-nav">
    <div class="container v2-wrap py-2 d-flex justify-content-between align-items-center gap-3">
      <div class="d-flex align-items-center gap-3">
        <a class="logo-nonton" href="home.html"><span class="script">Nonton</span>XXI</a>
        <div class="nav-loc"></div>
      </div>
      <div class="nav-user"></div>
    </div>
  </nav>

  <!-- Hero Spotlight Film Unggulan (diisi SSR untuk LCP instan & CLS 0) -->
  <header class="v2-hero py-3 py-lg-4">
    <div class="container v2-wrap">
      <h1 class="v2-tagline text-center mb-3 mb-lg-4">Pilih Filmnya, Nikmati Momennya</h1>
      <div class="row g-4 align-items-center">
        <div class="col-lg-7 order-2 order-lg-1">
          <span id="hero-eyebrow" class="v2-eyebrow mb-3"><i class="bi bi-stars"></i><?= $h($heroEyebrow) ?></span>
          <h2 id="hero-title" class="v2-hero-title mb-3"><?= $h($heroTitle) ?></h2>
          <div id="hero-meta" class="v2-meta mb-3">
<?php if ($hero): ?>
            <span class="gold"><?= $h($hero['age_rating']) ?></span>
            <span><?= $h($hero['format']) ?></span>
            <span><?= $h($dur($hero['duration'] ?? 0)) ?></span>
            <span><?= $h($hero['genre']) ?></span>
<?php if ((int)($hero['review_count'] ?? 0) > 0): ?>
            <span><i class="bi bi-star-fill text-warning me-1"></i><?= number_format((float)$hero['avg_rating'], 1) ?></span>
<?php endif; ?>
<?php endif; ?>
          </div>
          <p id="hero-synopsis" class="v2-synopsis mb-4"><?= $h($heroSyn) ?></p>
          <div class="d-flex flex-wrap gap-2">
            <a id="hero-ticket" href="<?= $h($heroTicketHref) ?>" class="btn v2-btn-gold rounded-pill px-4 py-2"><?= $heroTicketLbl ?></a>
            <a id="hero-detail" href="<?= $h($heroDetail) ?>" class="btn v2-btn-outline rounded-pill px-4 py-2">Detail Film</a>
          </div>
        </div>
        <div class="col-lg-5 order-1 order-lg-2">
          <div class="v2-poster-frame">
            <img id="hero-poster" src="<?= $h($heroPoster) ?>" alt="<?= $h($heroTitle) ?>" width="264" height="396" fetchpriority="high" decoding="async">
          </div>
          <div id="hero-dots" class="v2-dots" aria-label="Pilih film unggulan">
<?php foreach ($heroPool as $di => $_): ?>
            <button type="button" class="v2-dot<?= $di === 0 ? ' active' : '' ?>" aria-label="Slide <?= $di + 1 ?>"></button>
<?php endforeach; ?>
          </div>
        </div>
      </div>
    </div>
  </header>

  <main class="container v2-wrap py-4">
    <!-- 3 Tombol Aksi Cepat: Bioskop | Film | XXI Foodies -->
    <section class="v2-actions mb-4" aria-label="Akses cepat">
      <a href="/bioskop.html" class="v2-bento">
        <div class="d-flex align-items-center gap-2">
          <span class="v2-bento-ico"><i class="bi bi-camera-reels"></i></span>
          <span class="fw-bold small">Bioskop</span>
        </div>
        <i class="bi bi-arrow-right text-warning d-none d-sm-inline"></i>
      </a>
      <a href="/film.html" class="v2-bento">
        <div class="d-flex align-items-center gap-2">
          <span class="v2-bento-ico"><i class="bi bi-film"></i></span>
          <span class="fw-bold small">Film</span>
        </div>
        <i class="bi bi-arrow-right text-warning d-none d-sm-inline"></i>
      </a>
      <a href="/mfood.html" class="v2-bento">
        <div class="d-flex align-items-center gap-2">
          <span class="v2-bento-ico"><i class="bi bi-cup-straw"></i></span>
          <span class="fw-bold small">XXI Foodies</span>
        </div>
        <i class="bi bi-arrow-right text-warning d-none d-sm-inline"></i>
      </a>
    </section>

    <!-- Carousel 3 Banner Promo Lebar Penuh -->
    <section class="v2-panel mb-4" aria-label="Promo terbaru">
      <div class="d-flex justify-content-between align-items-center mb-2">
        <h2 class="h6 fw-bold mb-0">Promo &amp; Info Terbaru</h2>
        <span id="promo-idx" class="small text-body-secondary">1 / <?= count($banners) ?></span>
      </div>
      <div id="v2-promo-stage" class="v2-promo-stage">
        <div id="promo-track" class="v2-promo-track">
<?php foreach ($banners as $bi => $b): ?>
          <img class="v2-promo-item" src="<?= $h($b['image']) ?>" alt="<?= $h($b['title'] ?: 'Promo NontonXXI') ?>" width="340" height="170"<?= $bi > 2 ? ' loading="lazy"' : '' ?> decoding="async">
<?php endforeach; ?>
        </div>
        <button type="button" class="v2-promo-btn prev" id="promo-prev" aria-label="Sebelumnya"><i class="bi bi-chevron-left"></i></button>
        <button type="button" class="v2-promo-btn next" id="promo-next" aria-label="Berikutnya"><i class="bi bi-chevron-right"></i></button>
      </div>
    </section>

    <!-- Daftar Film dengan Tab & Pencarian -->
    <section class="mb-5">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div class="d-flex flex-wrap align-items-center gap-3">
          <h2 class="v2-heading">Daftar Film</h2>
          <div class="v2-tabs" role="tablist" aria-label="Filter status film">
            <button type="button" class="v2-tab active" role="tab" aria-selected="true" data-status="now_playing">Sedang Tayang</button>
            <button type="button" class="v2-tab" role="tab" aria-selected="false" data-status="coming_soon">Segera Tayang</button>
          </div>
          <a id="v2-see-all" href="/film.html?tab=now_playing" class="small link-warning text-decoration-none">Lihat semua <i class="bi bi-chevron-right"></i></a>
        </div>
        <div class="v2-search">
          <i class="bi bi-search"></i>
          <input id="v2-q" type="search" class="form-control rounded-pill" placeholder="Cari judul atau genre..." aria-label="Cari judul atau genre">
        </div>
      </div>
      <div id="v2-grid" class="row row-cols-2 row-cols-md-3 row-cols-lg-4 g-3 g-md-4">
<?php if ($nowPlaying): foreach ($nowPlaying as $f): ?>
        <div class="col">
          <article class="v2-movie">
            <a href="film-detail.php?id=<?= (int)$f['id'] ?>" class="v2-movie-poster">
              <img src="<?= $h($f['poster']) ?>" alt="<?= $h($f['title']) ?>" width="260" height="390" loading="lazy" decoding="async">
              <span class="v2-movie-badge"><?= $h($f['age_rating']) ?> · <?= $h($f['format']) ?></span>
<?php if ((int)($f['review_count'] ?? 0) > 0): ?>
              <span class="v2-movie-rating"><i class="bi bi-star-fill"></i><?= number_format((float)$f['avg_rating'], 1) ?></span>
<?php endif; ?>
            </a>
            <div class="v2-movie-body">
              <a href="film-detail.php?id=<?= (int)$f['id'] ?>" class="text-decoration-none"><h3 class="v2-movie-title"><?= $h($f['title']) ?></h3></a>
              <div class="small text-body-secondary mb-2"><?= $h($f['genre']) ?> · <?= $h($dur($f['duration'] ?? 0)) ?></div>
              <div class="mt-auto d-flex gap-2">
                <a href="ticket.php?film_id=<?= (int)$f['id'] ?>" class="btn v2-btn-gold btn-sm rounded-pill flex-grow-1">Beli Tiket</a>
              </div>
            </div>
          </article>
        </div>
<?php endforeach; elseif ($ssrOk): ?>
        <div class="col-12"><p class="text-body-secondary">Belum ada film sedang tayang.</p></div>
<?php endif; ?>
      </div>
    </section>
  </main>

  <!-- Navigasi bawah khusus tampilan mobile -->
  <nav class="bottom-nav d-md-none" aria-label="Navigasi bawah">
    <a href="home.html" class="active"><i class="bi bi-house-fill"></i>Home</a>
    <a href="/orders.html"><i class="bi bi-receipt"></i>Pesanan Saya</a>
    <a href="#" onclick="XXIUser.openAuth();return false"><i class="bi bi-person-circle"></i>Akun Saya</a>
  </nav>

  <footer class="border-top border-secondary-subtle text-center small text-body-secondary py-4">
    <a class="logo-nonton" href="home.html"><span class="script">Nonton</span>XXI</a>
    <p class="mt-2 mb-0">© 2026 Kelompok 2 TIB25 Pemrograman Berbasis Platform.</p>
  </footer>

<?php if ($ssrOk): ?>
  <script>window.__HOME_DATA__=<?= json_encode(['films' => $films, 'banners' => $banners], $jsonFlags) ?>;</script>
<?php endif; ?>
  <script defer src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" crossorigin></script>
  <script defer src="/js/user.js?v=6"></script>
  <script defer src="/js/home.js?v=11"></script>
</body>
</html>
