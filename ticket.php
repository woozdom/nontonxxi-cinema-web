<?php
require __DIR__ . '/api/db.php';
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$filmId = filter_input(INPUT_GET, 'film_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

$film = false;
$cafes = [];
$err = '';

if (!$filmId) {
    http_response_code(404);
    $err = 'Film tidak ditemukan.';
} else {
    try {
        $pdo = db();
        syncFilmStatuses($pdo);
        ensureOrdersStatusColumn($pdo);
        cleanupExpiredOrders($pdo);
        $s = $pdo->prepare("SELECT * FROM films WHERE id = ? AND is_active = 1 AND status IN ('now_playing', 'coming_soon')");
        $s->execute([$filmId]);
        $film = $s->fetch();
        if (!$film) {
            http_response_code(404);
            $err = 'Film tidak tersedia untuk pemesanan tiket saat ini.';
        } else {
            $cafes = $pdo->query('SELECT c.id, c.name, ci.name AS city_name FROM cafes c JOIN cities ci ON ci.id = c.city_id WHERE c.is_active = 1 ORDER BY c.id')->fetchAll();
            $prices = $pdo->query('SELECT cafe_id, label, price FROM ticket_prices ORDER BY id')->fetchAll();
            $byCafe = [];
            foreach ($prices as $p) $byCafe[(int)$p['cafe_id']][] = ['label' => $p['label'], 'price' => (int)$p['price']];
            foreach ($cafes as &$c) $c['prices'] = $byCafe[(int)$c['id']] ?? [];
            unset($c);

            $ss = $pdo->prepare('SELECT s.id, s.cafe_id, s.studio, s.show_date, DATE_FORMAT(s.show_time, "%H:%i") AS show_time
                                 FROM schedules s JOIN cafes c ON c.id = s.cafe_id
                                 WHERE s.film_id = ? AND s.is_active = 1 AND c.is_active = 1
                                   AND (s.show_date > CURDATE() OR (s.show_date = CURDATE() AND s.show_time >= CURTIME()))
                                 ORDER BY s.show_date, s.show_time, s.id');
            $ss->execute([$filmId]);
            $schedules = $ss->fetchAll();

            $booked = [];
            if ($schedules) {
                $sids = array_map(fn($x) => (int)$x['id'], $schedules);
                $ph = implode(',', array_fill(0, count($sids), '?'));
                $bs = $pdo->prepare("SELECT schedule_id, seats FROM orders WHERE schedule_id IN ($ph) AND seats <> '' AND (payment_status = 'paid' OR expires_at IS NULL OR expires_at > NOW())");
                $bs->execute($sids);
                foreach ($bs->fetchAll() as $row) {
                    $sid = (int)$row['schedule_id'];
                    foreach (explode(',', $row['seats']) as $st) {
                        $st = trim($st);
                        if ($st !== '') $booked[$sid][] = $st;
                    }
                }
            }
        }
    } catch (Throwable $e) {
        http_response_code(500);
        $err = 'Gagal memuat data pemesanan tiket.';
    }
}
$dur = $film ? floor($film['duration'] / 60) . 'j ' . ($film['duration'] % 60) . 'm' : '';
?><!doctype html>
<html lang="id" data-bs-theme="dark">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Pembelian Tiket<?= $film ? ' – ' . $h($film['title']) : '' ?> – NontonXXI</title>
  <link href="/css/bootstrap.min.css" rel="stylesheet">
  <link href="/css/bootstrap-icons.min.css?v=2" rel="stylesheet">
  <link href="/css/style.css?v=7" rel="stylesheet">
  <link href="/css/ticket.css?v=6" rel="stylesheet">
  <link rel="icon" type="image/svg+xml" href="/favicon.svg">
</head>
<body>
  <nav class="top-nav">
    <div class="container py-2 d-flex justify-content-between align-items-center gap-2" style="max-width: 1100px">
      <a class="logo-nonton" href="/home.html"><span class="script">Nonton</span>XXI</a>
      <div class="nav-user"></div>
    </div>
  </nav>

  <main class="container py-4 pb-5" style="max-width: 1100px">
    <a href="<?= $film ? 'film-detail.php?id=' . (int)$film['id'] : 'home.html' ?>" class="ticket-back d-inline-flex align-items-center gap-2 mb-4">
      <i class="bi bi-arrow-left"></i>Kembali ke Detail Film
    </a>

    <?php if (!$film): ?>
      <div class="alert alert-warning"><?= $h($err) ?></div>
    <?php else: ?>
      <div class="row g-4 align-items-start">
        <div class="col-lg-8">
          <h1 class="ticket-title">Pembelian Tiket</h1>
          <p class="small text-body-secondary mb-4">Silakan isi form di bawah ini untuk pembelian tiket, pastikan data yang diisi sudah benar.</p>

          <div class="mb-4">
            <label class="form-label small fw-semibold">Pilih Tanggal</label>
            <div id="date-grid" class="date-grid" role="group" aria-label="Pilih tanggal tayang"></div>
          </div>

          <div class="row g-3 mb-4">
            <div class="col-md-6">
              <label class="form-label small fw-semibold" for="cinema-select">Pilih Bioskop</label>
              <select id="cinema-select" class="form-select gold-input">
                <?php foreach ($cafes as $c): ?>
                  <option value="<?= (int)$c['id'] ?>"><?= $h($c['name'] . ' (' . $c['city_name'] . ')') ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold" for="ticket-count">Jumlah Tiket</label>
              <input id="ticket-count" type="text" class="form-control gold-input" value="0 Tiket" readonly>
            </div>
          </div>

          <div class="mb-4">
            <label class="form-label small fw-semibold">Pilih Jam</label>
            <div id="time-grid" class="time-grid" role="group" aria-label="Pilih jam tayang"></div>
          </div>

          <div class="mb-3">
            <label class="form-label small fw-semibold">Pilih Kursi</label>
            <div class="seat-box">
              <div class="seat-legend">
                <span><i class="l-avail"></i>Tersedia</span>
                <span><i class="l-sel"></i>Dipilih</span>
                <span><i class="l-taken"></i>Terisi</span>
              </div>
              <div class="screen-arc">
                <svg viewBox="0 0 320 26" fill="none" aria-hidden="true">
                  <path d="M12 22 Q160 -4 308 22" stroke="#cfa11c" stroke-width="3" stroke-linecap="round"/>
                </svg>
                <span>Area Layar</span>
              </div>
              <div id="seat-rows" class="seat-rows"></div>
            </div>
          </div>
        </div>

        <aside class="col-lg-4">
          <div class="ticket-summary">
            <div class="d-flex gap-3">
              <img class="summary-poster" src="<?= $h($film['poster']) ?>" alt="Poster <?= $h($film['title']) ?>">
              <div class="min-w-0">
                <h2 class="h6 fw-bold text-white mb-1"><?= $h($film['title']) ?></h2>
                <div class="small text-body-secondary mb-2"><?= $h($film['genre']) ?></div>
                <div class="d-flex flex-wrap gap-1">
                  <span class="badge text-bg-secondary"><?= $h($film['format']) ?></span>
                  <span class="badge text-bg-warning text-dark"><?= $h($film['age_rating']) ?></span>
                  <span class="badge text-bg-dark border border-secondary"><?= $h($dur) ?></span>
                </div>
              </div>
            </div>

            <hr class="summary-dash">

            <div class="small d-grid gap-2">
              <div><i class="bi bi-geo-alt me-2 text-warning"></i><span id="sum-cinema"></span></div>
              <div><i class="bi bi-calendar-event me-2 text-warning"></i><span id="sum-schedule"></span></div>
              <div><i class="bi bi-tag me-2 text-warning"></i><span id="sum-price"></span></div>
            </div>

            <hr class="summary-dash">

            <div class="small text-body-secondary mb-1">Nomor Kursi</div>
            <div id="sum-seats" class="fw-semibold text-white mb-3">Belum dipilih</div>

            <div class="d-flex justify-content-between align-items-baseline mb-3">
              <small id="sum-count" class="text-body-secondary">0 tiket dipilih</small>
              <strong id="sum-total" class="fs-5" style="color: var(--gold)">Rp 0,-</strong>
            </div>

            <div class="d-flex gap-2">
              <button type="button" id="btn-clear" class="btn btn-outline-light btn-sm rounded-pill px-3" disabled>Hapus</button>
              <button type="button" id="btn-confirm" class="btn btn-gold btn-sm rounded-pill flex-fill py-2" disabled>
                <i class="bi bi-ticket-perforated me-1"></i>Konfirmasi Tiket
              </button>
            </div>
          </div>
        </aside>
      </div>
    <?php endif; ?>
  </main>

  <script src="/js/user.js?v=6"></script>
  <?php if ($film): ?>
  <script>
    window.TICKET_DATA = <?= json_encode([
      'film'      => ['id' => (int)$film['id'], 'title' => $film['title'], 'poster' => $film['poster']],
      'cafes'     => $cafes,
      'schedules' => $schedules ?? [],
      'booked'    => $booked ?? new stdClass(),
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  </script>
  <script src="/js/ticket.js?v=7"></script>
  <?php endif; ?>
</body>
</html>
