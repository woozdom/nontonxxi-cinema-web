// Daftar kota dan cafe dimuat dari api/locations.php (dikelola di admin/?tab=locations).
(() => {
  const $ = (s) => document.querySelector(s);
  const { esc } = window.XXIUser;

  let cities = [], cafes = [], activeCity = 0;

  function isOpenWib(hours) {
    const m = String(hours || "").match(/(\d{1,2})[:.](\d{2})\s*[-–]\s*(\d{1,2})[:.](\d{2})/);
    if (!m) return null;
    const [oh, om, ch, cm] = m.slice(1).map(Number);
    const parts = new Intl.DateTimeFormat("en-GB", { timeZone: "Asia/Jakarta", hour: "2-digit", minute: "2-digit", hour12: false }).formatToParts(new Date());
    const now = Number(parts.find((p) => p.type === "hour")?.value || 0) * 60 + Number(parts.find((p) => p.type === "minute")?.value || 0);
    const op = oh * 60 + om, cl = ch * 60 + cm;
    return cl >= op ? (now >= op && now <= cl) : (now >= op || now <= cl);
  }

  function render() {
    const q = ($("#cafe-q")?.value || "").trim().toLowerCase();
    $("#city-list").innerHTML = [
      `<button type="button" class="fd-tab${activeCity === 0 ? " active" : ""}" data-city="0" aria-pressed="${activeCity === 0}">Semua Kota</button>`,
      ...cities.map((c) =>
        `<button type="button" class="fd-tab${c.id === activeCity ? " active" : ""}" data-city="${c.id}" aria-pressed="${c.id === activeCity}">${esc(c.name)}</button>`
      ),
    ].join("");

    const shown = cafes.filter((c) =>
      (activeCity === 0 || c.city_id === activeCity) &&
      (!q || `${c.name} ${c.address || ""} ${c.city_name || ""}`.toLowerCase().includes(q))
    );
    const countEl = $("#cafe-count");
    if (countEl) countEl.textContent = `${shown.length} Café Tersedia`;

    $("#cafe-list").innerHTML = shown.length
      ? shown.map((c) => {
          const open = isOpenWib(c.hours);
          const statusBadge = open === null ? "" : `<span class="badge rounded-pill ${open ? "text-bg-success" : "text-bg-secondary"}" style="font-size:.68rem">${open ? "Buka Sekarang" : "Tutup"}</span>`;
          return `
          <div class="col">
            <article class="fd-card">
              <div class="d-flex align-items-start justify-content-between gap-3 mb-3">
                <div class="d-flex align-items-center gap-3 min-w-0">
                  <span class="fd-ico"><i class="bi bi-cup-straw"></i></span>
                  <div class="min-w-0">
                    <h2 class="h6 fw-bold text-white mb-1 text-uppercase">${esc(c.name)}</h2>
                    <span class="badge text-bg-dark border border-secondary text-warning">${esc(c.city_name)}</span>
                  </div>
                </div>
                ${statusBadge}
              </div>
              <div class="small text-body-secondary d-grid gap-1 mb-3">
                <div><i class="bi bi-geo-alt text-warning me-2"></i>${esc(c.address || "Alamat belum tersedia")}</div>
                <div><i class="bi bi-clock text-warning me-2"></i>Jam Café: ${esc(c.hours || "10:00 - 22:00")} WIB</div>
              </div>
              <div class="mt-auto d-flex flex-wrap gap-2 pt-2 border-top border-secondary-subtle">
                <a href="/foodies/${c.id}" class="btn fd-btn-gold btn-sm rounded-pill px-3 flex-grow-1">Pesan Menu Foodies <i class="bi bi-arrow-right ms-1"></i></a>
                <a href="/cinema.php?id=${c.id}" class="btn btn-outline-light btn-sm rounded-pill px-3"><i class="bi bi-film me-1"></i>Jadwal</a>
              </div>
            </article>
          </div>`;
        }).join("")
      : `<div class="col-12"><p class="text-body-secondary small">${q ? "Lokasi café tidak ditemukan untuk kata kunci tersebut." : "Belum ada tempat café di kota ini."}</p></div>`;
  }

  $("#city-list").addEventListener("click", (e) => {
    const btn = e.target.closest("[data-city]");
    if (!btn) return;
    activeCity = +btn.dataset.city;
    if (activeCity > 0) {
      const picked = cities.find((c) => c.id === activeCity);
      if (picked) window.XXIUser?.setCity({ id: picked.id, name: picked.name });
    }
    render();
  });
  $("#cafe-q")?.addEventListener("input", render);

  fetch("/api/locations.php")
    .then((r) => { if (!r.ok) throw new Error(r.status); return r.json(); })
    .then((data) => {
      cities = data.cities.map((c) => ({ ...c, id: +c.id }));
      cafes = data.cafes.map((c) => ({ ...c, id: +c.id, city_id: +c.city_id }));
      const saved = window.XXIUser?.getCity();
      activeCity = (saved && cities.find((c) => c.id === +saved.id)?.id) || cities[0]?.id || 0;
      render();
    })
    .catch(() => {
      const countEl = $("#cafe-count");
      if (countEl) countEl.textContent = "Gagal memuat";
      $("#cafe-list").innerHTML = `<div class="col-12"><p class="text-danger small">Daftar kota &amp; café gagal dimuat. Pastikan server PHP dan MySQL menyala.</p></div>`;
    });

  window.addEventListener("xxi:city", (e) => {
    if (cities.some((c) => c.id === +e.detail?.id)) { activeCity = +e.detail.id; render(); }
  });

  // Tampilkan tombol keranjang mengambang jika user masih menyimpan item dari suatu cafe.
  try {
    const saved = JSON.parse(localStorage.getItem("xxi_cart") || "null");
    const count = (saved?.items || []).reduce((s, i) => s + (+i.qty || 0), 0);
    if (saved?.cafeId && count > 0) {
      document.body.insertAdjacentHTML("beforeend", `
        <a href="/foodies/${+saved.cafeId}" class="floating-cart" aria-label="Buka keranjang ${esc(saved.cafeName)}">
          <strong class="text-uppercase">${esc(saved.cafeName)}</strong>
          <span>${count} item dipilih</span>
          <i class="bi bi-cart3 fs-6"></i>
        </a>`);
    }
  } catch {}
})();
