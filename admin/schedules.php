<?php
if (empty($in)) { http_response_code(403); exit; }
try {
  $scheds    = db()->query("SELECT s.*, f.title AS film_title, f.poster AS film_poster, f.duration AS film_duration, c.name AS cafe_name, EXISTS(SELECT 1 FROM orders o WHERE o.schedule_id = s.id AND o.payment_status = 'paid') AS has_paid FROM schedules s JOIN films f ON f.id = s.film_id JOIN cafes c ON c.id = s.cafe_id ORDER BY s.show_date ASC, c.name ASC, f.title ASC, s.studio ASC, s.show_time ASC")->fetchAll();
  $filmOpts  = db()->query("SELECT id, title FROM films WHERE is_active = 1 ORDER BY id DESC")->fetchAll();
  $cafeOpts2 = db()->query('SELECT c.id, c.name, ci.name AS city_name FROM cafes c JOIN cities ci ON ci.id = c.city_id ORDER BY ci.id, c.id')->fetchAll();
} catch (Throwable $e) {
  $scheds = $filmOpts = $cafeOpts2 = [];
  echo '<div class="alert alert-danger">Tabel schedules belum siap. Import ulang db/schema.sql lewat phpMyAdmin.</div>';
}
$editSchedId = (int)($_GET['edit_sched'] ?? 0);
$editSched = null;
foreach ($scheds as $sc) if ((int)$sc['id'] === $editSchedId) $editSched = $sc;
$sv = ($err && in_array($_POST['action'] ?? '', ['sched_add', 'sched_update'], true))
    ? ['film_id' => (int)($_POST['sched_film_id'] ?? 0), 'cafe_id' => (int)($_POST['sched_cafe_id'] ?? 0),
       'studio' => $_POST['sched_studio'] ?? 'Studio 1', 'show_date' => $_POST['sched_date'] ?? date('Y-m-d'),
       'show_time' => $_POST['sched_time'] ?? '14:00', 'is_active' => isset($_POST['sched_active']) ? 1 : 0]
    : ($editSched ?: ['film_id' => (int)($filmOpts[0]['id'] ?? 0), 'cafe_id' => (int)($cafeOpts2[0]['id'] ?? 0),
       'studio' => 'Studio 1', 'show_date' => date('Y-m-d'), 'show_time' => '14:00', 'is_active' => 1]);
?>
  <form method="post" action="index.php?tab=schedules" class="card card-body mb-4">
    <input type="hidden" name="tab" value="schedules">
    <input type="hidden" name="action" value="<?= $editSched ? 'sched_update' : 'sched_add' ?>">
    <?php if ($editSched): ?><input type="hidden" name="id" value="<?= (int)$editSched['id'] ?>"><?php endif; ?>
    <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>">
    <h2 class="h6 mb-3"><?= $editSched ? 'Edit jadwal tayang' : 'Tambah jadwal tayang baru' ?></h2>
    <div class="row g-3 align-items-end">
      <div class="col-md-4"><label class="form-label" for="sched_film_id">Film</label>
        <select id="sched_film_id" name="sched_film_id" class="form-select" required>
          <?php foreach ($filmOpts as $fo): ?>
            <option value="<?= (int)$fo['id'] ?>"<?= (int)$sv['film_id'] === (int)$fo['id'] ? ' selected' : '' ?>><?= $h($fo['title']) ?></option>
          <?php endforeach; ?>
        </select></div>
      <div class="col-md-4"><label class="form-label" for="sched_cafe_id">Bioskop</label>
        <select id="sched_cafe_id" name="sched_cafe_id" class="form-select" required>
          <?php foreach ($cafeOpts2 as $co): ?>
            <option value="<?= (int)$co['id'] ?>"<?= (int)$sv['cafe_id'] === (int)$co['id'] ? ' selected' : '' ?>><?= $h($co['name'] . ' (' . $co['city_name'] . ')') ?></option>
          <?php endforeach; ?>
        </select></div>
      <div class="col-md-4"><label class="form-label" for="sched_studio">Studio</label>
        <input id="sched_studio" name="sched_studio" class="form-control" maxlength="40" placeholder="Studio 1" value="<?= $h($sv['studio']) ?>" required></div>
      <?php if ($editSched): ?>
        <div class="col-md-4"><label class="form-label" for="sched_date">Tanggal Tayang</label>
          <input id="sched_date" name="sched_date" type="date" class="form-control" value="<?= $h($sv['show_date']) ?>" required></div>
        <div class="col-md-4"><label class="form-label" for="sched_time">Jam Tayang</label>
          <input id="sched_time" name="sched_time" type="time" class="form-control" value="<?= $h(substr((string)$sv['show_time'], 0, 5)) ?>" required></div>
      <?php else:
        $presetTimes = ['11:30', '13:00', '14:30', '16:00', '17:30', '19:00', '20:30', '21:30'];
        $pickedTimes = ($err && ($_POST['action'] ?? '') === 'sched_add' && is_array($_POST['sched_times'] ?? null)) ? $_POST['sched_times'] : ['13:00', '16:00', '19:00'];
      ?>
        <div class="col-md-4"><label class="form-label" for="sched_date">Dari Tanggal</label>
          <input id="sched_date" name="sched_date" type="date" class="form-control" value="<?= $h($sv['show_date']) ?>" required></div>
        <div class="col-md-4"><label class="form-label" for="sched_date_end">Sampai Tanggal <small class="text-body-secondary">(opsional, maks 31 hari)</small></label>
          <input id="sched_date_end" name="sched_date_end" type="date" class="form-control" value="<?= $h($err ? ($_POST['sched_date_end'] ?? '') : '') ?>"></div>
        <div class="col-12">
          <label class="form-label d-block">Pilih Jam Tayang <small class="text-body-secondary">(bisa pilih lebih dari satu)</small></label>
          <div class="d-flex flex-wrap gap-2 mb-2">
            <?php foreach ($presetTimes as $pt): $pid = 'pt_' . str_replace(':', '', $pt); ?>
              <input type="checkbox" class="btn-check" id="<?= $pid ?>" name="sched_times[]" value="<?= $pt ?>"<?= in_array($pt, $pickedTimes, true) ? ' checked' : '' ?>>
              <label class="btn btn-sm btn-outline-warning rounded-pill px-3" for="<?= $pid ?>"><?= $pt ?></label>
            <?php endforeach; ?>
          </div>
          <input name="sched_times_extra" class="form-control form-control-sm" style="max-width:340px" placeholder="Jam tambahan opsional, pisah koma (misal: 12:15, 18:45)" value="<?= $h($err ? ($_POST['sched_times_extra'] ?? '') : '') ?>">
        </div>
      <?php endif; ?>
      <div class="col-md-4"><div class="form-check form-switch mb-2">
        <input class="form-check-input" type="checkbox" role="switch" id="sched_active" name="sched_active" value="1"<?= $sv['is_active'] ? ' checked' : '' ?>>
        <label class="form-check-label" for="sched_active">Tampil di pembelian tiket</label></div></div>
      <div class="col-12 d-flex gap-2">
        <button class="btn btn-warning rounded-pill px-4"<?= !$filmOpts || !$cafeOpts2 ? ' disabled' : '' ?>><?= $editSched ? 'Simpan perubahan' : 'Tambah jadwal' ?></button>
        <?php if ($editSched): ?><a href="index.php?tab=schedules" class="btn btn-outline-light rounded-pill px-4">Batal</a><?php endif; ?>
      </div>
    </div>
  </form>

  <?php
    $sfFilm  = (int)($_GET['sf_film'] ?? 0);
    $sfCafe  = (int)($_GET['sf_cafe'] ?? 0);
    $sfScope = in_array($_GET['sf_scope'] ?? 'upcoming', ['upcoming', 'all', 'past'], true) ? ($_GET['sf_scope'] ?? 'upcoming') : 'upcoming';
    $todayIso = date('Y-m-d');
    $pastCount = 0;
    foreach ($scheds as $sc) if ($sc['show_date'] < $todayIso && empty($sc['has_paid'])) $pastCount++;
    $filtered = array_filter($scheds, function ($sc) use ($sfFilm, $sfCafe, $sfScope, $todayIso) {
      if ($sfFilm && (int)$sc['film_id'] !== $sfFilm) return false;
      if ($sfCafe && (int)$sc['cafe_id'] !== $sfCafe) return false;
      if ($sfScope === 'upcoming' && $sc['show_date'] < $todayIso) return false;
      if ($sfScope === 'past' && $sc['show_date'] >= $todayIso) return false;
      return true;
    });
    $byDate = [];
    foreach ($filtered as $sc) {
      $d = $sc['show_date'];
      $gk = $sc['film_id'] . '|' . $sc['cafe_id'] . '|' . strtolower($sc['studio']);
      if (!isset($byDate[$d][$gk])) {
        $byDate[$d][$gk] = [
          'film_id' => (int)$sc['film_id'], 'film_title' => $sc['film_title'], 'film_poster' => $sc['film_poster'] ?? '',
          'cafe_id' => (int)$sc['cafe_id'], 'cafe_name' => $sc['cafe_name'],
          'studio' => $sc['studio'], 'date' => $d, 'slots' => [],
        ];
      }
      $byDate[$d][$gk]['slots'][] = $sc;
    }
    $hariId = ['Minggu','Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'];
    $blnId  = [1=>'Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
    $fmtDay = function ($iso) use ($hariId, $blnId) {
      $ts = strtotime($iso);
      return $hariId[(int)date('w', $ts)] . ', ' . (int)date('j', $ts) . ' ' . $blnId[(int)date('n', $ts)] . ' ' . date('Y', $ts);
    };
  ?>

  <form method="get" action="index.php" class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <input type="hidden" name="tab" value="schedules">
    <input type="hidden" name="sf_scope" value="<?= $h($sfScope) ?>">
    <div class="d-flex flex-wrap align-items-center gap-2">
      <div class="btn-group btn-group-sm" role="group" aria-label="Rentang waktu">
        <?php foreach (['upcoming' => 'Hari Ini & Mendatang', 'all' => 'Semua', 'past' => 'Sudah Lewat'] as $sk => $sl): ?>
          <a href="?tab=schedules&amp;sf_scope=<?= $sk ?>&amp;sf_film=<?= $sfFilm ?>&amp;sf_cafe=<?= $sfCafe ?>" class="btn <?= $sfScope === $sk ? 'btn-warning fw-semibold' : 'btn-outline-secondary text-light' ?>"><?= $sl ?></a>
        <?php endforeach; ?>
      </div>
      <?php if ($pastCount > 0): ?>
        <button type="submit" form="frm-del-past" class="btn btn-outline-danger btn-sm rounded-pill px-3" onclick="return confirm('Hapus <?= $pastCount ?> jadwal lampau yang tidak memiliki transaksi tiket lunas?')">Hapus Jadwal Lampau (<?= $pastCount ?>)</button>
      <?php endif; ?>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <select name="sf_film" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
        <option value="0">Semua Film</option>
        <?php foreach ($filmOpts as $fo): ?>
          <option value="<?= (int)$fo['id'] ?>"<?= $sfFilm === (int)$fo['id'] ? ' selected' : '' ?>><?= $h($fo['title']) ?></option>
        <?php endforeach; ?>
      </select>
      <select name="sf_cafe" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
        <option value="0">Semua Bioskop</option>
        <?php foreach ($cafeOpts2 as $co): ?>
          <option value="<?= (int)$co['id'] ?>"<?= $sfCafe === (int)$co['id'] ? ' selected' : '' ?>><?= $h($co['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </form>
  <?php if ($pastCount > 0): ?>
    <form id="frm-del-past" method="post" action="index.php?tab=schedules" class="d-none">
      <input type="hidden" name="tab" value="schedules">
      <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>">
      <input type="hidden" name="action" value="sched_delete_past">
    </form>
  <?php endif; ?>

  <?php if (!$byDate): ?>
    <div class="text-center text-body-secondary py-5">Tidak ada jadwal tayang untuk filter ini.</div>
  <?php else: ?>
    <div class="d-grid gap-3">
      <?php foreach ($byDate as $day => $groups): ?>
        <div class="card border-secondary-subtle">
          <div class="card-header d-flex justify-content-between align-items-center py-2 px-3" style="background:#1c1c1c">
            <div class="fw-semibold small text-white">
              <i class="bi bi-calendar3 text-warning me-2"></i><?= $h($fmtDay($day)) ?>
              <?php if ($day === $todayIso): ?><span class="badge text-bg-warning ms-2">HARI INI</span><?php endif; ?>
            </div>
            <span class="small text-body-secondary"><?= count($groups) ?> film/studio</span>
          </div>
          <div class="list-group list-group-flush">
            <?php foreach ($groups as $g): ?>
              <div class="list-group-item bg-transparent border-secondary-subtle py-3 px-3">
                <div class="d-flex align-items-center gap-3">
                  <?php if ($g['film_poster'] !== ''): ?>
                    <img src="<?= $h($imgSrc($g['film_poster'])) ?>" alt="<?= $h($g['film_title']) ?>" width="44" height="64" style="width:44px;height:64px;object-fit:cover;border-radius:.4rem;flex-shrink:0;border:1px solid #333">
                  <?php endif; ?>
                  <div class="flex-grow-1 min-w-0">
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                      <div>
                        <strong class="text-white"><?= $h($g['film_title']) ?></strong>
                        <span class="small text-body-secondary ms-2"><?= $h($g['cafe_name']) ?> · <?= $h($g['studio']) ?></span>
                      </div>
                      <form method="post" action="index.php?tab=schedules" class="m-0">
                        <input type="hidden" name="tab" value="schedules">
                        <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>">
                        <input type="hidden" name="g_film" value="<?= (int)$g['film_id'] ?>">
                        <input type="hidden" name="g_cafe" value="<?= (int)$g['cafe_id'] ?>">
                        <input type="hidden" name="g_studio" value="<?= $h($g['studio']) ?>">
                        <input type="hidden" name="g_date" value="<?= $h($g['date']) ?>">
                        <button name="action" value="sched_delete_group" class="btn btn-outline-danger btn-sm rounded-pill py-0 px-2" style="font-size:.75rem" data-confirm="<?= $h('Hapus semua ' . count($g['slots']) . ' jam tayang ' . $g['film_title'] . ' di ' . $g['studio'] . ' tanggal ' . $day . '?') ?>" onclick="return confirm(this.dataset.confirm)">Hapus Hari Ini (<?= count($g['slots']) ?>)</button>
                      </form>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                      <?php $nowTs = time(); foreach ($g['slots'] as $sc):
                        $actSlot = (int)$sc['is_active'] === 1;
                        $stTs    = strtotime($sc['show_date'] . ' ' . $sc['show_time']);
                        $endTs   = $stTs + (max(1, (int)($sc['film_duration'] ?: 90)) * 60);
                        $isLive  = $actSlot && $sc['show_date'] === $todayIso && $nowTs >= $stTs && $nowTs <= $endTs;
                        $isDone  = $actSlot && $nowTs > $endTs;
                        $pillCls = !$actSlot ? 'border-secondary opacity-50' : ($isLive ? 'border-success' : ($isDone ? 'border-secondary opacity-50' : 'border-warning-subtle'));
                        $timeCls = !$actSlot ? 'text-body-secondary text-decoration-line-through' : ($isLive ? 'text-success' : ($isDone ? 'text-body-secondary' : 'text-warning'));
                      ?>
                        <div class="d-inline-flex align-items-center gap-1 px-2 py-1 rounded-pill border <?= $pillCls ?>" style="background:#141414;font-size:.82rem">
                          <span class="fw-semibold px-1 <?= $timeCls ?>"><?= $h(substr((string)$sc['show_time'], 0, 5)) ?></span>
                          <?php if ($isLive): ?><span class="badge rounded-pill text-bg-success" style="font-size:.64rem">Tayang</span><?php elseif ($isDone): ?><span class="text-body-secondary" style="font-size:.68rem">Selesai</span><?php endif; ?>
                          <a href="?tab=schedules&amp;edit_sched=<?= (int)$sc['id'] ?>" class="text-light px-1" title="Edit jam ini"><i class="bi bi-pencil-fill" style="font-size:.72rem"></i></a>
                          <form method="post" action="index.php?tab=schedules" class="d-inline m-0">
                            <input type="hidden" name="tab" value="schedules">
                            <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>">
                            <input type="hidden" name="id" value="<?= (int)$sc['id'] ?>">
                            <button name="action" value="sched_toggle" class="btn btn-link p-0 px-1 text-secondary" title="<?= $actSlot ? 'Sembunyikan' : 'Tampilkan' ?>"><i class="bi bi-eye<?= $actSlot ? '' : '-slash' ?>" style="font-size:.78rem"></i></button>
                            <button name="action" value="sched_delete" class="btn btn-link p-0 px-1 text-danger" title="Hapus jam ini" onclick="return confirm('Hapus jam <?= $h(substr((string)$sc['show_time'], 0, 5)) ?>?')"><i class="bi bi-x-lg" style="font-size:.72rem"></i></button>
                          </form>
                        </div>
                      <?php endforeach; ?>
                    </div>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
