<?php
require __DIR__ . '/api/db.php';
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$cafeId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

$cinema = false;
$schedules = [];
$err = '';

if (!$cafeId) {
    http_response_code(404);
    $err = 'Bioskop tidak ditemukan.';
} else {
    try {
        $pdo = db();
        syncFilmStatuses($pdo);
        ensureOrdersStatusColumn($pdo);
        cleanupExpiredOrders($pdo);
        $s = $pdo->prepare('SELECT c.*, ci.name AS city_name FROM cafes c JOIN cities ci ON ci.id = c.city_id WHERE c.id = ? AND c.is_active = 1');
        $s->execute([$cafeId]);
        $cinema = $s->fetch();
        if (!$cinema) {
            http_response_code(404);
            $err = 'Bioskop tidak ditemukan atau sedang tidak aktif.';
        } else {
            $q = $pdo->prepare("SELECT s.id, s.studio, s.show_date, DATE_FORMAT(s.show_time, '%H:%i') AS show_time,
                                       f.id AS film_id, f.title, f.genre, f.duration, f.age_rating, f.format, f.poster
                                FROM schedules s
                                JOIN films f ON f.id = s.film_id
                                WHERE s.cafe_id = ? AND s.is_active = 1 AND f.is_active = 1
                                  AND f.status IN ('now_playing', 'coming_soon')
                                  AND (s.show_date > CURDATE() OR (s.show_date = CURDATE() AND s.show_time >= CURTIME()))
                                ORDER BY s.show_date, f.title, s.show_time");
            $q->execute([$cafeId]);
            $schedules = $q->fetchAll();
            if ($schedules) {
                $sids = array_map(fn($x) => (int)$x['id'], $schedules);
                $ph = implode(',', array_fill(0, count($sids), '?'));
                $bs = $pdo->prepare("SELECT schedule_id, seats FROM orders WHERE schedule_id IN ($ph) AND seats <> '' AND (payment_status = 'paid' OR expires_at IS NULL OR expires_at > NOW())");
                $bs->execute($sids);
                $bookedSet = [];
                foreach ($bs->fetchAll() as $row) {
                    $sid = (int)$row['schedule_id'];
                    foreach (explode(',', (string)$row['seats']) as $st) {
                        $st = strtoupper(trim($st));
                        if ($st !== '') $bookedSet[$sid][$st] = true;
                    }
                }
                foreach ($schedules as &$scRow) {
                    $scRow['seats_left'] = max(0, 72 - count($bookedSet[(int)$scRow['id']] ?? []));
                }
                unset($scRow);
            }
        }
    } catch (Throwable $e) {
        http_response_code(500);
        $err = 'Gagal memuat jadwal bioskop.';
    }
}
?><!doctype html>
<html lang="id" data-bs-theme="dark">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $cinema ? $h($cinema['name']) . ' – Jadwal Tayang' : 'Bioskop' ?> – NontonXXI</title>
  <link href="/css/bootstrap.min.css" rel="stylesheet">
  <link href="/css/bootstrap-icons.min.css?v=2" rel="stylesheet">
  <link href="/css/style.css?v=7" rel="stylesheet">
  <link href="/css/ticket.css?v=6" rel="stylesheet">
  <link rel="icon" type="image/svg+xml" href="/favicon.svg">
</head>
<body>
  <nav class="top-nav">
    <div class="container py-2 d-flex justify-content-between align-items-center gap-2" style="max-width: 960px">
      <a class="logo-nonton" href="/home.html"><span class="script">Nonton</span>XXI</a>
      <div class="nav-user"></div>
    </div>
  </nav>

  <main class="container py-4 pb-5" style="max-width: 960px">
    <nav aria-label="breadcrumb" class="mb-3">
      <ol class="breadcrumb small mb-0">
        <li class="breadcrumb-item"><a href="/home.html">Beranda</a></li>
        <li class="breadcrumb-item"><a href="/bioskop.html">Bioskop</a></li>
        <li class="breadcrumb-item active" aria-current="page"><?= $h($cinema ? $cinema['name'] : 'Tidak ditemukan') ?></li>
      </ol>
    </nav>

    <?php if (!$cinema): ?>
      <div class="alert alert-warning"><?= $h($err) ?></div>
    <?php else: ?>
      <div class="p-4 rounded-4 mb-4" style="background:#141414; border:1px solid rgba(207,161,28,.45)">
        <h1 class="h3 fw-bold text-uppercase mb-2" style="color:var(--gold)"><?= $h($cinema['name']) ?></h1>
        <div class="small text-body-secondary d-flex flex-wrap gap-3">
          <span><i class="bi bi-geo-alt me-1 text-warning"></i><?= $h(($cinema['address'] ?: $cinema['city_name']) . ' (' . $cinema['city_name'] . ')') ?></span>
          <?php if ($cinema['phone']): ?><span><i class="bi bi-telephone me-1 text-warning"></i><?= $h($cinema['phone']) ?></span><?php endif; ?>
          <span><i class="bi bi-clock me-1 text-warning"></i><?= $h($cinema['hours']) ?></span>
        </div>
      </div>

      <h2 class="h5 mb-3">Pilih Tanggal Tayang</h2>
      <div id="date-grid" class="date-grid mb-4" role="group" aria-label="Pilih tanggal tayang"></div>
      <div id="film-list" class="d-grid gap-3"></div>
    <?php endif; ?>
  </main>

  <script src="/js/user.js?v=6"></script>
  <?php if ($cinema): ?>
  <script>
    const $ = (s) => document.querySelector(s);
    const { esc } = window.XXIUser;
    const SCHEDULES = <?= json_encode($schedules, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const MONTHS = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];
    const dates = [...new Set(SCHEDULES.map((s) => s.show_date))];
    let activeDate = dates[0] || null;

    function fmtDate(iso) {
      const [y, m, d] = iso.split("-").map(Number);
      return { iso, day: d, mon: MONTHS[m - 1] };
    }
    function posterSrc(p) { return /^https?:\/\//i.test(p || "") ? p : "/" + String(p || "img/combo.jpg").replace(/^\/+/, ""); }

    function render() {
      if (!dates.length) {
        $("#date-grid").innerHTML = "";
        $("#film-list").innerHTML = `<p class="text-body-secondary">Belum ada jadwal tayang di bioskop ini.</p>`;
        return;
      }
      $("#date-grid").innerHTML = dates.map(fmtDate).map((d) => `
        <button type="button" class="date-btn${d.iso === activeDate ? " active" : ""}" data-date="${d.iso}">
          <strong>${d.day}</strong><small>${d.mon}</small>
        </button>`).join("");

      const byFilm = new Map();
      SCHEDULES.filter((s) => s.show_date === activeDate).forEach((s) => {
        if (!byFilm.has(s.film_id)) byFilm.set(s.film_id, { film: s, times: [] });
        byFilm.get(s.film_id).times.push({ id: +s.id, time: s.show_time, studio: s.studio, seatsLeft: Number(s.seats_left ?? 72) });
      });

      $("#film-list").innerHTML = [...byFilm.values()].map(({ film, times }) => {
        const dur = `${Math.floor(film.duration / 60)}j ${film.duration % 60}m`;
        return `
          <article class="p-3 rounded-4 d-flex flex-column flex-sm-row gap-3 align-items-start" style="background:#141414; border:1px solid #2a2a2a">
            <a href="/film-detail.php?id=${+film.film_id}" class="flex-shrink-0">
              <img src="${esc(posterSrc(film.poster))}" alt="${esc(film.title)}" width="96" height="140" class="rounded-3 object-fit-cover">
            </a>
            <div class="flex-grow-1 min-w-0">
              <a href="/film-detail.php?id=${+film.film_id}" class="text-decoration-none text-white">
                <h3 class="h5 fw-bold mb-1">${esc(film.title)}</h3>
              </a>
              <div class="small text-body-secondary mb-2">${esc(film.genre)}</div>
              <div class="d-flex flex-wrap gap-1 mb-3">
                <span class="badge text-bg-secondary">${esc(film.format)}</span>
                <span class="badge text-bg-warning text-dark">${esc(film.age_rating)}</span>
                <span class="badge text-bg-dark border border-secondary">${esc(dur)}</span>
              </div>
              <div class="time-grid">
                ${times.map((t) => {
                  const full = t.seatsLeft <= 0;
                  const low = !full && t.seatsLeft <= 10;
                  const cue = full ? ' <span class="badge text-bg-danger ms-1">Penuh</span>' : (low ? ` <small class="text-warning">· Sisa ${t.seatsLeft}</small>` : "");
                  return full
                    ? `<span class="time-btn opacity-50" style="cursor:not-allowed">${esc(t.time)} <small class="opacity-75">· ${esc(t.studio)}</small>${cue}</span>`
                    : `<a href="/ticket.php?film_id=${+film.film_id}&amp;schedule_id=${t.id}" class="time-btn text-decoration-none">${esc(t.time)} <small class="opacity-75">· ${esc(t.studio)}</small>${cue}</a>`;
                }).join("")}
              </div>
            </div>
          </article>`;
      }).join("");
    }

    $("#date-grid").addEventListener("click", (e) => {
      const b = e.target.closest("[data-date]");
      if (!b) return;
      activeDate = b.dataset.date;
      render();
    });
    render();
  </script>
  <?php endif; ?>
</body>
</html>
