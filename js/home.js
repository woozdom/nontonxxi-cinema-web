// Beranda: menghidrasi hero/promo/grid dari SSR window.__HOME_DATA__ (tanpa fetch awal & CLS 0),
// dengan fallback otomatis ke API jika dibuka tanpa SSR.
(() => {
  const { esc } = window.XXIUser;
  const dur = (m) => `${Math.floor(m / 60)}j ${m % 60}m`;
  const init = window.__HOME_DATA__ || null;
  let films = [], activeStatus = "now_playing", heroIdx = 0, heroTimer;

  function startHeroAuto(pool) {
    clearInterval(heroTimer);
    if (pool.length > 1) heroTimer = setInterval(() => { if (!document.hidden) setHero(pool, heroIdx + 1); }, 10000);
  }

  function setHero(list, idx) {
    if (!list.length) return;
    heroIdx = (idx + list.length) % list.length;
    const f = list[heroIdx];
    const canPreSale = f.status === "coming_soon" && Number(f.upcoming_schedules) > 0;
    document.getElementById("hero-eyebrow").innerHTML = `<i class="bi bi-stars"></i>${f.status === "now_playing" ? "SEDANG TAYANG PILIHAN" : (canPreSale ? "PRE-SALE DIBUKA" : "SEGERA TAYANG")}`;
    document.getElementById("hero-title").textContent = f.title;
    document.getElementById("hero-meta").innerHTML = `
      <span class="gold">${esc(f.age_rating)}</span>
      <span>${esc(f.format)}</span>
      <span>${dur(Number(f.duration || 0))}</span>
      <span>${esc(f.genre)}</span>
      ${Number(f.review_count) > 0 ? `<span><i class="bi bi-star-fill text-warning me-1"></i>${Number(f.avg_rating).toFixed(1)}</span>` : ""}`;
    document.getElementById("hero-synopsis").textContent = f.synopsis || "Saksikan di bioskop NontonXXI terdekat.";
    document.getElementById("hero-poster").src = f.poster;
    document.getElementById("hero-poster").alt = f.title;
    const tk = document.getElementById("hero-ticket");
    if (f.status === "now_playing") {
      tk.href = `ticket.php?film_id=${Number(f.id)}`;
      tk.innerHTML = `<i class="bi bi-ticket-perforated me-2"></i>Beli Tiket`;
    } else if (canPreSale) {
      tk.href = `ticket.php?film_id=${Number(f.id)}`;
      tk.innerHTML = `<i class="bi bi-ticket-perforated me-2"></i>Pre-Sale Tiket`;
    } else {
      tk.href = `film-detail.php?id=${Number(f.id)}`;
      tk.innerHTML = `Lihat Info`;
    }
    document.getElementById("hero-detail").href = `film-detail.php?id=${Number(f.id)}`;
    document.querySelectorAll(".v2-dot").forEach((d, i) => d.classList.toggle("active", i === heroIdx));
  }

  function renderGrid() {
    const q = document.getElementById("v2-q").value.trim().toLowerCase();
    const rows = films.filter((f) => f.status === activeStatus && (!q || `${f.title} ${f.genre}`.toLowerCase().includes(q)));
    const grid = document.getElementById("v2-grid");
    grid.innerHTML = rows.length ? rows.map((f) => {
      const canPreSale = f.status === "coming_soon" && Number(f.upcoming_schedules) > 0;
      return `
      <div class="col">
        <article class="v2-movie">
          <a href="film-detail.php?id=${Number(f.id)}" class="v2-movie-poster">
            <img src="${esc(f.poster)}" alt="${esc(f.title)}" width="260" height="390" loading="lazy" decoding="async">
            <span class="v2-movie-badge">${esc(f.age_rating)} · ${esc(f.format)}</span>
            ${Number(f.review_count) > 0 ? `<span class="v2-movie-rating"><i class="bi bi-star-fill"></i>${Number(f.avg_rating).toFixed(1)}</span>` : ""}
          </a>
          <div class="v2-movie-body">
            <a href="film-detail.php?id=${Number(f.id)}" class="text-decoration-none"><h3 class="v2-movie-title">${esc(f.title)}</h3></a>
            <div class="small text-body-secondary mb-2">${esc(f.genre)} · ${dur(Number(f.duration || 0))}</div>
            <div class="mt-auto d-flex gap-2">
              ${f.status === "now_playing"
                ? `<a href="ticket.php?film_id=${Number(f.id)}" class="btn v2-btn-gold btn-sm rounded-pill flex-grow-1">Beli Tiket</a>`
                : canPreSale
                  ? `<a href="ticket.php?film_id=${Number(f.id)}" class="btn v2-btn-gold btn-sm rounded-pill flex-grow-1">Pre-Sale Tiket</a>`
                  : `<a href="film-detail.php?id=${Number(f.id)}" class="btn v2-btn-outline btn-sm rounded-pill flex-grow-1">Detail</a>`}
            </div>
          </div>
        </article>
      </div>`;
    }).join("") : `<div class="col-12"><p class="text-body-secondary">Belum ada film yang cocok.</p></div>`;
  }

  function initFilms(data, alreadyRendered) {
    films = Array.isArray(data) ? data : [];
    const featured = films.filter((f) => f.status === "now_playing").slice(0, 5);
    const pool = featured.length ? featured : films.slice(0, 5);
    if (!alreadyRendered) {
      document.getElementById("hero-dots").innerHTML = pool.map((_, i) => `<button type="button" class="v2-dot" aria-label="Slide ${i + 1}"></button>`).join("");
      setHero(pool, 0);
      renderGrid();
    }
    document.querySelectorAll(".v2-dot").forEach((d, i) => { d.onclick = () => { setHero(pool, i); startHeroAuto(pool); }; });
    startHeroAuto(pool);
  }

  document.querySelectorAll(".v2-tab").forEach((b) => {
    b.onclick = () => {
      activeStatus = b.dataset.status;
      document.querySelectorAll(".v2-tab").forEach((x) => {
        const on = x === b;
        x.classList.toggle("active", on);
        x.setAttribute("aria-selected", String(on));
      });
      document.getElementById("v2-see-all").href = `/film.html?tab=${activeStatus}`;
      renderGrid();
    };
  });
  document.getElementById("v2-q").addEventListener("input", renderGrid);

  if (init && Array.isArray(init.films)) {
    initFilms(init.films, true);
  } else {
    fetch("api/films.php", { cache: "no-store" })
      .then((r) => (r.ok ? r.json() : []))
      .then((data) => initFilms(data, false))
      .catch(() => {});
  }

  // Carousel promo horizontal ringkas (3 banner sejajar di md+, 1 di mobile)
  const promoTrack = document.getElementById("promo-track");
  const promoStage = document.getElementById("v2-promo-stage");
  const promoIdxEl = document.getElementById("promo-idx");
  let promos = (init && Array.isArray(init.banners) && init.banners.length) ? init.banners : [
    { image: "img/banner-1.jpg", title: "Super delicious food menu" },
    { image: "img/banner-2.jpg", title: "Great deal 10K off" },
    { image: "img/banner-3.jpg", title: "Special food menu" },
  ];
  let promoTimer;
  const promoStep = () => (promoTrack.firstElementChild
    ? promoTrack.firstElementChild.offsetWidth + (parseFloat(getComputedStyle(promoTrack).columnGap) || 0)
    : 0);
  const updatePromoIdx = () => {
    const st = promoStep();
    const cur = st ? Math.min(promos.length, Math.round(promoTrack.scrollLeft / st) + 1) : 1;
    promoIdxEl.textContent = `${cur} / ${promos.length}`;
  };
  const slidePromo = (dir) => {
    const st = promoStep();
    if (!st) return;
    const max = promoTrack.scrollWidth - promoTrack.clientWidth;
    let x = promoTrack.scrollLeft + dir * st;
    if (dir > 0 && promoTrack.scrollLeft >= max - 2) x = 0;
    else if (dir < 0 && promoTrack.scrollLeft <= 2) x = max;
    promoTrack.scrollTo({ left: x, behavior: "smooth" });
  };
  const renderPromos = (rows) => {
    promos = rows;
    promoTrack.innerHTML = rows.map((b, i) => `<img class="v2-promo-item" src="${esc(b.image)}" alt="${esc(b.title)}" width="340" height="170"${i > 2 ? ' loading="lazy"' : ""} decoding="async">`).join("");
    promoIdxEl.textContent = `1 / ${promos.length}`;
  };
  const startPromoAuto = () => {
    clearInterval(promoTimer);
    promoTimer = setInterval(() => {
      if (promoTrack.scrollWidth - promoTrack.clientWidth > 2) slidePromo(1);
    }, 4500);
  };
  document.getElementById("promo-prev").onclick = () => { slidePromo(-1); startPromoAuto(); };
  document.getElementById("promo-next").onclick = () => { slidePromo(1); startPromoAuto(); };
  promoTrack.addEventListener("scroll", updatePromoIdx, { passive: true });
  promoStage.addEventListener("mouseenter", () => clearInterval(promoTimer));
  promoStage.addEventListener("mouseleave", startPromoAuto);

  if (!(init && Array.isArray(init.banners) && init.banners.length)) {
    renderPromos(promos);
    fetch("api/banners.php?placement=home")
      .then((r) => (r.ok ? r.json() : []))
      .then((rows) => { if (Array.isArray(rows) && rows.length) renderPromos(rows); })
      .catch(() => {});
  }
  startPromoAuto();
})();
