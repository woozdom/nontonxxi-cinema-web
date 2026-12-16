(() => {
  const sec = document.getElementById("reviews-section");
  if (!sec) return;
  const filmId = Number(sec.dataset.filmId);
  const { esc } = window.XXIUser;
  const PAGE_SIZE = 10;

  let myVotes = {};
  let myReports = {};
  let allReviews = [];
  let offset = 0;
  let sortMode = "newest";
  let editingId = null;
  const revealedSpoilers = new Set();

  const summaryEl    = document.getElementById("rv-summary");
  const breakdownEl  = document.getElementById("rv-breakdown");
  const controlsEl   = document.getElementById("rv-controls");
  const filterInfoEl = document.getElementById("rv-filter-info");
  const resetBtn     = document.getElementById("rv-reset-filter");
  const sortSel      = document.getElementById("rv-sort");
  const listEl       = document.getElementById("rv-list");
  const moreWrap     = document.getElementById("rv-more-wrap");
  const moreBtn      = document.getElementById("rv-more-btn");
  const form         = document.getElementById("rv-form");
  const loginBox     = document.getElementById("rv-login-prompt");
  const eligBox      = document.getElementById("rv-elig-msg");
  const authorLabel  = document.getElementById("rv-author-label");
  const commentIn    = document.getElementById("rv-comment");
  const spoilerIn    = document.getElementById("rv-spoiler");
  const charCountEl  = document.getElementById("rv-char-count");
  const submitBtn    = document.getElementById("rv-submit-btn");
  const cancelBtn    = document.getElementById("rv-cancel-edit");
  const msgEl        = document.getElementById("rv-msg");
  const starBtns     = [...sec.querySelectorAll(".rv-star")];
  let rating = 0;
  let lastData = { avg: 0, count: 0, counts: { 1: 0, 2: 0, 3: 0, 4: 0, 5: 0 }, filtered_total: 0, has_more: false, reviews: [], can_review: false, review_reason: "login" };
  const starFilter = new Set();

  const updateCharCount = () => {
    if (!charCountEl) return;
    const len = commentIn.value.length;
    charCountEl.textContent = `${len} / 1000`;
    charCountEl.classList.toggle("text-warning", len > 0 && commentIn.value.trim().length < 3);
    charCountEl.classList.toggle("text-body-secondary", !(len > 0 && commentIn.value.trim().length < 3));
  };
  commentIn.addEventListener("input", updateCharCount);

  const paintStars = (n) => starBtns.forEach((b, i) => {
    const on = i < n;
    b.classList.toggle("active", on);
    b.setAttribute("aria-checked", String(i + 1 === rating));
    b.querySelector("i").className = on ? "bi bi-star-fill" : "bi bi-star";
  });

  starBtns.forEach((b, i) => {
    b.addEventListener("mouseenter", () => paintStars(i + 1));
    b.addEventListener("click", () => { rating = i + 1; paintStars(rating); });
    b.addEventListener("keydown", (e) => {
      if (e.key === "ArrowRight" || e.key === "ArrowUp") { e.preventDefault(); rating = Math.min(5, (rating || i + 1) + 1); paintStars(rating); starBtns[rating - 1].focus(); }
      if (e.key === "ArrowLeft" || e.key === "ArrowDown") { e.preventDefault(); rating = Math.max(1, (rating || i + 1) - 1); paintStars(rating); starBtns[rating - 1].focus(); }
    });
  });
  sec.querySelector(".rv-stars").addEventListener("mouseleave", () => paintStars(rating));

  const resetFormState = () => {
    editingId = null;
    rating = 0;
    paintStars(0);
    commentIn.value = "";
    if (spoilerIn) spoilerIn.checked = false;
    msgEl.textContent = "";
    updateCharCount();
  };

  const syncUser = () => {
    const u = window.XXIUser?.get();
    const canRev = !!u && (!!lastData.can_review || editingId !== null);
    const reason = lastData.review_reason || "no_ticket";
    loginBox.classList.toggle("d-none", !!u);
    loginBox.hidden = !!u;
    form.hidden = !canRev;
    if (submitBtn) submitBtn.textContent = editingId !== null ? "Simpan Perubahan" : "Kirim Ulasan";
    if (cancelBtn) cancelBtn.classList.toggle("d-none", editingId === null);
    if (eligBox) {
      const showElig = !!u && !canRev;
      eligBox.hidden = !showElig;
      eligBox.classList.toggle("d-none", !showElig);
      if (showElig) {
        if (reason === "already_reviewed") {
          eligBox.innerHTML = `<i class="bi bi-check-circle-fill text-success me-2"></i>Kamu sudah mengulas film ini. Kamu dapat mengubah atau menghapus ulasanmu di bawah.`;
        } else if (reason === "not_checked_in") {
          eligBox.innerHTML = `<i class="bi bi-qr-code-scan text-warning me-2"></i>Tiketmu sudah lunas! Form ulasan akan terbuka otomatis setelah tiket di-check-in petugas saat masuk studio.`;
        } else {
          eligBox.innerHTML = `<i class="bi bi-ticket-perforated text-warning me-2"></i>Hanya penonton yang sudah membeli tiket dan check-in untuk film ini yang dapat menulis ulasan.`;
        }
      }
    }
    authorLabel.innerHTML = u
      ? (editingId !== null ? `<span class="badge text-bg-warning text-dark">Mode Edit Ulasan</span>` : `Mengulas sebagai <strong class="text-white">${esc(u.name)}</strong>`)
      : "";
  };
  document.getElementById("rv-login-btn").onclick = () => window.XXIUser?.openAuth();
  cancelBtn?.addEventListener("click", () => { resetFormState(); syncUser(); });
  syncUser();
  window.addEventListener("xxi:user", () => { resetFormState(); syncUser(); load(false); });

  const fmtDate = (s) => {
    const d = new Date(String(s).replace(" ", "T"));
    return isNaN(d) ? s : d.toLocaleDateString("id-ID", { day: "numeric", month: "short", year: "numeric" });
  };

  const renderStars = (n) => Array.from({ length: 5 }, (_, i) => `<i class="bi ${i < n ? "bi-star-fill" : "bi-star"}"></i>`).join("");

  function renderBreakdown(data) {
    if (!breakdownEl) return;
    const total = data.count || 0;
    const counts = data.counts || { 1: 0, 2: 0, 3: 0, 4: 0, 5: 0 };
    breakdownEl.innerHTML = `
      <div class="mb-3">
        <div class="d-flex align-items-baseline gap-2">
          <i class="bi bi-star-fill fs-3" style="color:#cfa11c"></i>
          <span class="rv-break-score">${total ? Number(data.avg).toFixed(1) : "0.0"}</span>
          <span class="text-body-secondary small">/ 5.0</span>
        </div>
        <div class="small text-body-secondary mt-1">${total.toLocaleString("id-ID")} Ulasan</div>
      </div>
      <div class="d-grid gap-2">
        ${[5, 4, 3, 2, 1].map((s) => {
          const c = Number(counts[s] || 0);
          const pct = total ? Math.round((c / total) * 100) : 0;
          const checked = starFilter.has(s) ? " checked" : "";
          return `
            <label class="rv-break-row${c === 0 ? " muted" : ""}">
              <input type="checkbox" class="form-check-input m-0" data-star-filter="${s}"${checked}>
              <span class="small fw-semibold text-nowrap"><i class="bi bi-star-fill me-1" style="color:${c ? "#cfa11c" : "#666"}"></i>${s}</span>
              <div class="rv-bar"><div class="rv-bar-fill" style="width:${pct}%"></div></div>
              <span class="small text-body-secondary text-end">(${c.toLocaleString("id-ID")})</span>
            </label>`;
        }).join("")}
      </div>`;
  }

  function renderList() {
    syncUser();
    summaryEl.innerHTML = lastData.count
      ? `<span class="rv-avg"><i class="bi bi-star-fill me-1"></i>${Number(lastData.avg).toFixed(1)}</span><span class="text-body-secondary small">/ 5.0 · ${lastData.count} ulasan</span>`
      : `<span class="text-body-secondary small">Belum ada ulasan</span>`;
    renderBreakdown(lastData);

    const hasAny = lastData.count > 0;
    controlsEl?.classList.toggle("d-none", !hasAny);
    resetBtn?.classList.toggle("d-none", starFilter.size === 0);
    if (filterInfoEl) {
      filterInfoEl.textContent = starFilter.size
        ? `Filter bintang ${[...starFilter].sort((a, b) => b - a).join(", ")} · ${lastData.filtered_total} ulasan`
        : (hasAny ? `Menampilkan ${allReviews.length} dari ${lastData.filtered_total} ulasan` : "");
    }

    listEl.innerHTML = allReviews.length ? allReviews.map((r) => {
      const id = Number(r.id);
      const isMine = Number(r.is_mine) === 1;
      const isSpoiler = Number(r.is_spoiler) === 1;
      const isRevealed = revealedSpoilers.has(id);
      const my = myVotes[id] || "";
      const rep = !!myReports[id];

      const commentHtml = isSpoiler
        ? `<div class="rv-spoiler-wrap mb-3${isRevealed ? " revealed" : ""}">
             <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
               <span class="badge text-bg-danger" style="font-size:.66rem"><i class="bi bi-exclamation-triangle-fill me-1"></i>Mengandung Spoiler</span>
               <button type="button" class="btn btn-outline-warning btn-sm rounded-pill py-0 px-2 rv-spoiler-btn" style="font-size:.72rem" data-reveal="${id}">Lihat Spoiler</button>
             </div>
             <p class="mb-0 small rv-spoiler-blur" style="white-space:pre-line;color:#e6e6e6">${esc(r.comment)}</p>
           </div>`
        : `<p class="mb-3 small" style="white-space:pre-line;color:#e6e6e6">${esc(r.comment)}</p>`;

      const actionsHtml = isMine
        ? `<span class="rv-vote-static" title="Vote dari penonton lain"><i class="bi bi-hand-thumbs-up"></i>${Number(r.upvotes)} · <i class="bi bi-hand-thumbs-down"></i>${Number(r.downvotes)}</span>
           <div class="d-flex gap-2 ms-auto">
             <button type="button" class="btn btn-outline-warning btn-sm rounded-pill py-0 px-3" data-edit="${id}"><i class="bi bi-pencil me-1"></i>Edit</button>
             <button type="button" class="btn btn-outline-danger btn-sm rounded-pill py-0 px-3" data-del="${id}"><i class="bi bi-trash me-1"></i>Hapus</button>
           </div>`
        : `<button type="button" class="rv-vote${my === "up" ? " active-up" : ""}" data-vote="up" aria-label="Upvote">
             <i class="bi bi-hand-thumbs-up${my === "up" ? "-fill" : ""}"></i><span>${Number(r.upvotes)}</span>
           </button>
           <button type="button" class="rv-vote${my === "down" ? " active-down" : ""}" data-vote="down" aria-label="Downvote">
             <i class="bi bi-hand-thumbs-down${my === "down" ? "-fill" : ""}"></i><span>${Number(r.downvotes)}</span>
           </button>
           <button type="button" class="rv-report ms-auto${rep ? " reported" : ""}" data-report ${rep ? "disabled" : ""}>
             <i class="bi bi-flag${rep ? "-fill" : ""}"></i><span>${rep ? "Dilaporkan" : "Laporkan"}</span>
           </button>`;

      return `
        <article class="rv-card${isMine ? " rv-mine" : ""}" data-id="${id}">
          <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
            <div>
              <div class="d-flex flex-wrap align-items-center gap-2">
                <strong>${esc(r.author_name)}</strong>
                ${isMine ? `<span class="badge rounded-pill text-bg-warning text-dark" style="font-size:.66rem">Ulasan Anda</span>` : ""}
                ${Number(r.verified) === 1 ? `<span class="badge rounded-pill text-bg-success" style="font-size:.66rem"><i class="bi bi-patch-check-fill me-1"></i>Penonton Terverifikasi</span>` : ""}
              </div>
              <span class="rv-card-stars" aria-label="${Number(r.rating)} dari 5 bintang">${renderStars(Number(r.rating))}</span>
            </div>
            <time class="small text-body-secondary text-end">${esc(fmtDate(r.created_at))}${r.updated_at ? ` <span class="opacity-75">(diedit)</span>` : ""}</time>
          </div>
          ${commentHtml}
          <div class="d-flex flex-wrap align-items-center gap-2">${actionsHtml}</div>
        </article>`;
    }).join("") : `<p class="text-body-secondary small mb-0">${starFilter.size ? "Tidak ada ulasan dengan rating yang dipilih." : "Jadilah yang pertama mengulas film ini."}</p>`;

    moreWrap?.classList.toggle("d-none", !lastData.has_more);
  }

  async function load(append = false) {
    if (!append) offset = 0;
    const qs = new URLSearchParams({
      film_id: String(filmId),
      sort: sortMode,
      limit: String(PAGE_SIZE),
      offset: String(offset),
    });
    if (starFilter.size) qs.set("stars", [...starFilter].sort().join(","));
    if (append && moreBtn) moreBtn.disabled = true;
    try {
      const res = await fetch(`/api/reviews.php?${qs}`, { cache: "no-store" });
      if (!res.ok) throw new Error();
      const data = await res.json();
      lastData = data;
      const incoming = data.reviews || [];
      allReviews = append ? [...allReviews, ...incoming] : incoming;
      offset = allReviews.length;
      const incVotes = data.my_votes && typeof data.my_votes === "object" ? data.my_votes : {};
      const incReps = data.my_reports && typeof data.my_reports === "object" ? data.my_reports : {};
      myVotes = append ? { ...myVotes, ...incVotes } : { ...incVotes };
      myReports = append ? { ...myReports, ...incReps } : { ...incReps };
      renderList();
    } catch {
      if (!append) listEl.innerHTML = `<p class="text-danger small mb-0">Gagal memuat ulasan.</p>`;
    } finally {
      if (moreBtn) moreBtn.disabled = false;
    }
  }

  breakdownEl?.addEventListener("change", (e) => {
    const cb = e.target.closest("[data-star-filter]");
    if (!cb) return;
    const s = Number(cb.dataset.starFilter);
    if (cb.checked) starFilter.add(s); else starFilter.delete(s);
    load(false);
  });

  resetBtn?.addEventListener("click", () => {
    starFilter.clear();
    load(false);
  });

  sortSel?.addEventListener("change", () => {
    sortMode = sortSel.value || "newest";
    load(false);
  });

  moreBtn?.addEventListener("click", () => load(true));

  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    msgEl.textContent = "";
    const u = window.XXIUser?.get();
    if (!u?.name) { window.XXIUser?.openAuth(); return; }
    const text = commentIn.value.trim();
    if (!rating) { msgEl.textContent = "Pilih jumlah bintang dulu (1–5)."; return; }
    if (text.length < 3) { msgEl.textContent = "Ulasan minimal 3 karakter."; return; }
    const btn = form.querySelector("button[type=submit]");
    btn.disabled = true;
    try {
      const payload = editingId !== null
        ? { action: "update", id: editingId, rating, comment: text, is_spoiler: spoilerIn?.checked ? 1 : 0 }
        : { film_id: filmId, rating, comment: text, is_spoiler: spoilerIn?.checked ? 1 : 0 };
      const res = await fetch("/api/reviews.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(data.error || "Gagal menyimpan ulasan.");
      resetFormState();
      await load(false);
    } catch (err) {
      msgEl.textContent = err.message;
    } finally {
      btn.disabled = false;
    }
  });

  const repModalEl = document.getElementById("rv-report-modal");
  const repForm    = document.getElementById("rv-report-form");
  const repNote    = document.getElementById("rv-report-note");
  const repErr     = document.getElementById("rv-report-err");
  let pendingReport = null;

  repForm?.addEventListener("submit", async (e) => {
    e.preventDefault();
    if (!pendingReport) return;
    const { id, btn } = pendingReport;
    const picked = repForm.querySelector('input[name="rv_reason_opt"]:checked')?.value || "Dilaporkan pengguna";
    const extra = repNote.value.trim();
    const reason = picked === "Lainnya" ? (extra || "Lainnya") : (extra ? `${picked}: ${extra}` : picked);
    const submitRep = repForm.querySelector("button[type=submit]");
    repErr.textContent = "";
    submitRep.disabled = true;
    try {
      const res = await fetch("/api/reviews.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ action: "report", id, reason }),
      });
      const data = await res.json().catch(() => ({}));
      if (res.status === 401 || data.need_login) { window.XXIUser?.openAuth(); return; }
      if (!res.ok) throw new Error(data.error || "Gagal mengirim laporan ulasan.");
      myReports[id] = true;
      btn.disabled = true;
      btn.classList.add("reported");
      btn.innerHTML = `<i class="bi bi-flag-fill"></i><span>Dilaporkan</span>`;
      window.bootstrap?.Modal.getOrCreateInstance(repModalEl).hide();
    } catch (err) {
      repErr.textContent = err.message || "Gagal mengirim laporan.";
    } finally {
      submitRep.disabled = false;
    }
  });

  listEl.addEventListener("click", async (e) => {
    const revBtn = e.target.closest("[data-reveal]");
    if (revBtn) {
      const id = Number(revBtn.dataset.reveal);
      revealedSpoilers.add(id);
      revBtn.closest(".rv-spoiler-wrap")?.classList.add("revealed");
      return;
    }

    const editBtn = e.target.closest("[data-edit]");
    if (editBtn) {
      const id = Number(editBtn.dataset.edit);
      const target = allReviews.find((r) => Number(r.id) === id);
      if (!target) return;
      editingId = id;
      rating = Number(target.rating) || 0;
      paintStars(rating);
      commentIn.value = target.comment || "";
      if (spoilerIn) spoilerIn.checked = Number(target.is_spoiler) === 1;
      msgEl.textContent = "";
      updateCharCount();
      syncUser();
      form.scrollIntoView({ behavior: "smooth", block: "center" });
      commentIn.focus();
      return;
    }

    const delBtn = e.target.closest("[data-del]");
    if (delBtn) {
      const id = Number(delBtn.dataset.del);
      if (!confirm("Hapus ulasanmu secara permanen?")) return;
      delBtn.disabled = true;
      try {
        const res = await fetch("/api/reviews.php", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ action: "delete", id }),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(data.error || "Gagal menghapus ulasan.");
        if (editingId === id) resetFormState();
        await load(false);
      } catch (err) {
        alert(err.message || "Gagal menghapus ulasan.");
      } finally {
        delBtn.disabled = false;
      }
      return;
    }

    const repBtn = e.target.closest("[data-report]");
    if (repBtn && !repBtn.disabled && repModalEl) {
      if (!window.XXIUser?.get()) { window.XXIUser?.openAuth(); return; }
      const card = repBtn.closest(".rv-card");
      pendingReport = { id: Number(card.dataset.id), btn: repBtn };
      repNote.value = "";
      repErr.textContent = "";
      repForm.querySelector('input[name="rv_reason_opt"]').checked = true;
      window.bootstrap?.Modal.getOrCreateInstance(repModalEl).show();
      return;
    }

    const btn = e.target.closest("[data-vote]");
    if (!btn || btn.disabled) return;
    if (!window.XXIUser?.get()) { window.XXIUser?.openAuth(); return; }
    const card = btn.closest(".rv-card");
    const id = Number(card.dataset.id);
    const prev = myVotes[id] || "";
    const clicked = btn.dataset.vote;
    const next = prev === clicked ? "" : clicked;

    btn.disabled = true;
    try {
      const res = await fetch("/api/reviews.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ action: "vote", id, dir: next }),
      });
      const row = await res.json().catch(() => null);
      if (res.status === 401 || row?.need_login) { window.XXIUser?.openAuth(); return; }
      if (!res.ok || !row) throw new Error(row?.error || "Gagal menyimpan vote.");
      const serverDir = row.my_vote || "";
      if (serverDir) myVotes[id] = serverDir; else delete myVotes[id];
      const upBtn = card.querySelector('[data-vote="up"]');
      const dnBtn = card.querySelector('[data-vote="down"]');
      upBtn.classList.toggle("active-up", serverDir === "up");
      upBtn.querySelector("i").className = `bi bi-hand-thumbs-up${serverDir === "up" ? "-fill" : ""}`;
      upBtn.querySelector("span").textContent = Number(row.upvotes);
      dnBtn.classList.toggle("active-down", serverDir === "down");
      dnBtn.querySelector("i").className = `bi bi-hand-thumbs-down${serverDir === "down" ? "-fill" : ""}`;
      dnBtn.querySelector("span").textContent = Number(row.downvotes);
    } catch (err) {
      alert(err.message || "Gagal memproses vote.");
    } finally {
      btn.disabled = false;
    }
  });

  updateCharCount();
  load(false);
})();
