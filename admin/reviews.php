<?php
if (empty($in)) { http_response_code(403); exit; }
try {
  $allReviews = db()->query(
    'SELECT r.*, f.title AS film_title
     FROM film_reviews r
     LEFT JOIN films f ON f.id = r.film_id
     ORDER BY (r.report_count > 0) DESC, r.report_count DESC, r.id DESC'
  )->fetchAll();
} catch (Throwable $e) {
  $allReviews = [];
}
?>
  <div class="table-responsive">
    <table class="table table-dark table-striped align-middle">
      <thead>
        <tr>
          <th>Film</th>
          <th>Penulis &amp; Rating</th>
          <th>Ulasan</th>
          <th>Status Laporan</th>
          <th class="text-end">Aksi</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($allReviews as $rv): ?>
        <tr class="<?= (int)$rv['report_count'] > 0 ? 'table-danger' : '' ?>">
          <td class="small fw-semibold"><?= $h($rv['film_title'] ?: 'Film #' . $rv['film_id']) ?></td>
          <td class="small text-nowrap">
            <div><?= $h($rv['author_name']) ?></div>
            <div style="color:#cfa11c"><?= str_repeat('★', (int)$rv['rating']) . str_repeat('☆', 5 - (int)$rv['rating']) ?></div>
            <div class="text-body-secondary" style="font-size:.75rem"><?= $h(date('d/m/Y H:i', strtotime($rv['created_at']))) ?></div>
          </td>
          <td class="small" style="max-width:340px;white-space:pre-line"><?= $h($rv['comment']) ?></td>
          <td class="small">
            <?php if ((int)$rv['report_count'] > 0): ?>
              <span class="badge text-bg-danger mb-1">Dilaporkan <?= (int)$rv['report_count'] ?>×</span>
              <div class="small"><?= $h($rv['report_reason']) ?></div>
            <?php else: ?>
              <span class="text-body-secondary">Aman</span>
            <?php endif; ?>
          </td>
          <td class="text-nowrap text-end">
            <form method="post" action="index.php?tab=reviews" class="d-inline">
              <input type="hidden" name="tab" value="reviews">
              <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>">
              <input type="hidden" name="id" value="<?= (int)$rv['id'] ?>">
              <?php if ((int)$rv['report_count'] > 0): ?>
                <button name="action" value="review_dismiss" class="btn btn-sm btn-outline-light rounded-pill">Abaikan</button>
              <?php endif; ?>
              <button name="action" value="review_delete" class="btn btn-sm btn-outline-danger rounded-pill" onclick="return confirm('Hapus ulasan ini secara permanen?')">Hapus</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$allReviews): ?><tr><td colspan="5" class="text-center text-body-secondary">Belum ada ulasan penonton.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
