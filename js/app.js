// Info cafe, kategori, dan menu dimuat dari api/menu.php (dikelola di admin/).
let PRODUCTS = [];
let CATEGORIES = [];
let cafeName = "Surabaya XXI";
let cafeHours = "12:00 - 23:00";

const $ = (s) => document.querySelector(s);
const rp = (n) => "Rp " + n.toLocaleString("id-ID");
const cart = new Map(); // id produk -> jumlah
const notes = new Map(); // id produk -> teks catatan
const find = (id) => PRODUCTS.find((p) => p.id === id);
const { esc } = window.XXIUser;

// Mengurai "HH:MM - HH:MM" dan mengecek apakah cafe buka untuk pemesanan (hingga 30 menit sebelum tutup).
function parseHours(str) {
  const m = String(str || "").match(/(\d{1,2}):(\d{2})\s*[-–]\s*(\d{1,2}):(\d{2})/);
  return m ? { open: +m[1] * 60 + +m[2], close: +m[3] * 60 + +m[4] } : null;
}
function wibParts(offsetMin = 0) {
  const parts = new Intl.DateTimeFormat("en-CA", {
    timeZone: "Asia/Jakarta",
    year: "numeric", month: "2-digit", day: "2-digit",
    hour: "2-digit", minute: "2-digit", hour12: false,
  }).formatToParts(new Date(Date.now() + offsetMin * 60000));
  const get = (t) => parts.find((p) => p.type === t)?.value || "00";
  const h = Number(get("hour")) % 24;
  const m = Number(get("minute"));
  const pad2 = (n) => String(n).padStart(2, "0");
  return { dateIso: `${get("year")}-${get("month")}-${get("day")}`, h, m, mins: h * 60 + m, hhmm: `${pad2(h)}:${pad2(m)}` };
}
function isOpenForOrders(str) {
  const h = parseHours(str);
  if (!h) return true;
  const mins = wibParts(0).mins;
  return mins >= h.open && mins <= h.close - 30;
}

const notice = new bootstrap.Modal("#notice");
const switchModal = new bootstrap.Modal("#switch-modal");
let otherCart = null;
let pendingAddId = null;

function readSavedCart() {
  try {
    const s = JSON.parse(localStorage.getItem("xxi_cart") || "null");
    return s?.cafeId && Array.isArray(s.items) && s.items.length ? s : null;
  } catch { return null; }
}
function saveCart() {
  if (!currentCafeId || otherCart) return;
  if (cart.size === 0) { localStorage.removeItem("xxi_cart"); return; }
  localStorage.setItem("xxi_cart", JSON.stringify({
    cafeId: currentCafeId,
    cafeName,
    items: [...cart].map(([id, qty]) => ({ id, qty, note: notes.get(id) || "" })),
  }));
}

function showNotice(kind, text) {
  const icon = $("#notice-icon");
  icon.className = `notice-icon ${kind}`;
  icon.textContent = kind === "closed" ? "✕" : "i";
  $("#notice-text").textContent = text;
  notice.show();
}

/* ---------- detail cafe & kartu menu ---------- */
let currentCafeId = null;
const pathMatch = location.pathname.match(/\/foodies\/(\d+)\/?$/);
const cafeId = pathMatch ? pathMatch[1] : (new URLSearchParams(location.search).get("cafe_id") || new URLSearchParams(location.search).get("id"));
const imgUrl = (src) => /^(https?:|\/)/.test(src) ? src : "/" + src;
fetch(cafeId ? `/api/menu.php?cafe_id=${encodeURIComponent(cafeId)}` : "/api/menu.php")
  .then((r) => { if (!r.ok) { const err = new Error(String(r.status)); err.status = r.status; throw err; } return r.json(); })
  .then((data) => {
    if (data.cafe) {
      currentCafeId = +data.cafe.id;
      cafeName = data.cafe.name;
      cafeHours = data.cafe.hours || cafeHours;
      document.title = `${cafeName} Café – NontonXXI`;
      document.querySelectorAll(".venue, .breadcrumb-item.active, #info-title").forEach((el) => (el.textContent = cafeName));
      if (data.cafe.address) {
        $("#info-address").textContent = data.cafe.address;
        const addrEl = $("#venue-address");
        if (addrEl) { addrEl.textContent = data.cafe.address; $("#venue-address-wrap")?.classList.remove("d-none"); }
      }
      const schedBtn = $("#btn-cinema-sched");
      if (schedBtn) schedBtn.href = `/cinema.php?id=${currentCafeId}`;
      $("#info-phone").textContent = data.cafe.phone || "-";
      $("#venue-hours").textContent = cafeHours;
      $("#info-hours").textContent = cafeHours;
      const openNow = isOpenForOrders(cafeHours);
      const stEl = $("#venue-status");
      if (stEl) {
        stEl.classList.remove("d-none", "text-bg-success", "text-bg-secondary");
        stEl.classList.add(openNow ? "text-bg-success" : "text-bg-secondary");
        stEl.textContent = openNow ? "Buka" : "Tutup";
      }
      const prices = data.ticket_prices || [];
      $("#info-prices").innerHTML = "<dt>Harga Tiket Masuk</dt>" + (prices.length
        ? prices.map((t) => `<dd>${esc(t.label)} : ${rp(+t.price).replace("Rp ", "Rp")}</dd>`).join("")
        : "<dd>Belum diatur</dd>");
      if (!openNow) {
        showNotice("info", "Cafe belum buka, nih. Coba cek lagi saat jam operasional, ya!");
      }
    }
    if (Array.isArray(data.banners)) {
      $("#cafe-banners").innerHTML = data.banners.map((b) =>
        `<div class="col-md-4"><img class="banner" src="${esc(imgUrl(b.image))}" alt="${esc(b.title)}"></div>`
      ).join("");
    }
    CATEGORIES = data.categories || [];
    PRODUCTS = (data.items || []).map((p) => ({ ...p, id: +p.id, price: +p.price }));
    $("#menu-tabs").innerHTML = CATEGORIES.map((c, i) =>
      `<a class="nav-link rounded-pill px-4 py-1${i === 0 ? " active" : ""}" href="#cat-${esc(c.slug)}">${esc(c.name)}</a>`
    ).join("");
    const saved = readSavedCart();
    if (saved) {
      if (+saved.cafeId === currentCafeId) {
        saved.items.forEach((i) => {
          if (find(+i.id) && +i.qty > 0) {
            cart.set(+i.id, Math.min(99, +i.qty));
            if (i.note) notes.set(+i.id, String(i.note).slice(0, 200));
          }
        });
      } else {
        otherCart = saved;
      }
    }
    renderMenu();
    render();
  })
  .catch((err) => {
    if (err?.status === 404) {
      document.title = "Cafe Tidak Ditemukan – NontonXXI";
      document.querySelectorAll(".venue, .breadcrumb-item.active, #info-title").forEach((el) => (el.textContent = "Cafe tidak ditemukan"));
      $("#menu-sections").innerHTML = `<div class="alert alert-dark border-warning-subtle text-center py-4">
        <p class="mb-3">Lokasi cafe tidak ditemukan atau sedang nonaktif.</p>
        <a href="/mfood.html" class="btn btn-warning btn-sm rounded-pill px-4 fw-semibold">Pilih Lokasi Cafe Lain</a>
      </div>`;
      return;
    }
    toast("Menu gagal dimuat. Pastikan server PHP dan MySQL menyala.");
  });

function renderMenu(query = "") {
  const q = query.trim().toLowerCase();
  const list = q ? PRODUCTS.filter((p) => (p.name + " " + p.description).toLowerCase().includes(q)) : PRODUCTS;
  const html = CATEGORIES.map((c) => {
    const items = list.filter((p) => p.section === c.slug);
    if (!items.length) return "";
    return `<section id="cat-${esc(c.slug)}" class="mb-4"><h2 class="cf-cat-title">${esc(c.name)}</h2><div class="row g-3">${items.map((p) => `
      <div class="col-md-6"><article class="cf-item">
        <div class="flex-grow-1 d-flex flex-column min-w-0">
          <h3 class="cf-item-title">${esc(p.name)}</h3>
          <p class="cf-item-desc">${esc(p.description)}</p>
          <div class="mt-auto d-flex justify-content-between align-items-center gap-2">
            <span class="cf-item-price">${rp(p.price)}</span>
            <button type="button" class="btn cf-btn-outline btn-sm rounded-pill px-3" data-add="${p.id}"><i class="bi bi-plus-lg me-1"></i>Tambah</button>
          </div>
        </div>
        <img class="cf-item-img" src="${esc(imgUrl(p.image))}" width="92" height="92" alt="${esc(p.name)}"
             onerror="this.onerror=null;this.src='/img/combo.jpg'">
      </article></div>`).join("")}</div></section>`;
  }).join("");
  $("#menu-sections").innerHTML = html || `<p class="text-body-secondary small">${q ? "Menu tidak ditemukan." : "Belum ada menu tersedia."}</p>`;
  window.bootstrap?.ScrollSpy.getOrCreateInstance(document.body).refresh();
}

$("#cat-prev").addEventListener("click", () => $("#menu-tabs").scrollBy({ left: -180, behavior: "smooth" }));
$("#cat-next").addEventListener("click", () => $("#menu-tabs").scrollBy({ left: 180, behavior: "smooth" }));
$("#menu-tabs").addEventListener("click", (e) => {
  const link = e.target.closest("a.nav-link");
  if (!link) return;
  $("#menu-tabs").querySelectorAll(".nav-link").forEach((a) => a.classList.toggle("active", a === link));
});
$("#menu-search").addEventListener("input", (e) => renderMenu(e.target.value));

/* ---------- keranjang ---------- */
const totals = () => {
  let count = 0, total = 0;
  cart.forEach((q, id) => { count += q; total += q * find(id).price; });
  return { count, total };
};

function render() {
  if (otherCart) {
    const ocCount = otherCart.items.reduce((s, i) => s + (+i.qty || 0), 0);
    $("#other-cart").href = `/foodies/${+otherCart.cafeId}`;
    $("#other-cart-cafe").textContent = otherCart.cafeName;
    $("#other-cart-count").textContent = `${ocCount} item dipilih`;
    $("#other-cart").hidden = false;
    $("#my-cart").hidden = true;
    return;
  }
  $("#other-cart").hidden = true;
  $("#my-cart").hidden = false;
  const { count, total } = totals();
  $("#cart-list").innerHTML = [...cart].map(([id, q]) => {
    const note = notes.get(id) || "";
    return `
    <li class="cf-cart-item">
      <div class="d-flex justify-content-between align-items-baseline gap-2">
        <div class="small fw-semibold text-white">${esc(find(id).name)}</div>
        <small class="fw-semibold text-nowrap" style="color:#e7c301">${rp(find(id).price * q)}</small>
      </div>
      <div class="small text-body-secondary text-break mb-2">Catatan: ${note ? esc(note) : "-"}</div>
      <div class="d-flex justify-content-between align-items-center">
        <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none text-warning" data-edit="${id}"><i class="bi bi-pencil me-1"></i>Edit catatan</button>
        <div class="btn-group btn-group-sm" role="group" aria-label="Jumlah ${esc(find(id).name)}">
          <button type="button" class="cf-qty-btn rounded-start-pill" data-qty="-1" data-id="${id}" aria-label="Kurangi">−</button>
          <span class="cf-qty-val">${q}</span>
          <button type="button" class="cf-qty-btn rounded-end-pill" data-qty="1" data-id="${id}" aria-label="Tambah">+</button>
        </div>
      </div>
    </li>`;
  }).join("");
  $("#cart-empty").hidden = cart.size > 0;
  $("#cart-count").textContent = `${count} item dipilih`;
  $("#cart-total").textContent = rp(total);
  $("#btn-next").disabled = cart.size === 0;
  saveCart();
}

function toast(msg) {
  const el = $("#toast");
  el.querySelector(".toast-body").textContent = msg;
  bootstrap.Toast.getOrCreateInstance(el, { delay: 1600 }).show();
}

const noteModal = new bootstrap.Modal("#note-modal");
let editingId = null;

document.addEventListener("click", (e) => {
  const add = e.target.closest("[data-add]");
  const qty = e.target.closest("[data-qty]");
  const edit = e.target.closest("[data-edit]");
  if (add) {
    const id = +add.dataset.add;
    if (otherCart) {
      pendingAddId = id;
      $("#switch-title").textContent = `Pesen dari ${cafeName.toUpperCase()} aja?`;
      switchModal.show();
      return;
    }
    cart.set(id, Math.min(99, (cart.get(id) || 0) + 1));
    toast(`${find(id).name} ditambahkan ke keranjang`);
  } else if (qty) {
    const id = +qty.dataset.id, q = cart.get(id) + +qty.dataset.qty;
    if (q > 0) cart.set(id, Math.min(99, q));
    else { cart.delete(id); notes.delete(id); }
  } else if (edit) {
    editingId = +edit.dataset.edit;
    $("#note-item").textContent = find(editingId).name;
    $("#note-input").value = notes.get(editingId) || "";
    noteModal.show();
    return;
  } else return;
  render();
});

$("#btn-switch-ok").addEventListener("click", () => {
  if (pendingAddId === null) return;
  otherCart = null;
  cart.clear();
  notes.clear();
  cart.set(pendingAddId, 1);
  toast(`${find(pendingAddId).name} ditambahkan ke keranjang`);
  pendingAddId = null;
  switchModal.hide();
  render();
});

$("#btn-save-note").addEventListener("click", () => {
  if (editingId === null) return;
  const val = $("#note-input").value.trim().slice(0, 200);
  val ? notes.set(editingId, val) : notes.delete(editingId);
  noteModal.hide();
  render();
});

/* ---------- Lanjut -> waktu pengambilan (WIB) -> payment.html ---------- */
const pickup = new bootstrap.Modal("#pickup");
const pad = (n) => String(n).padStart(2, "0");
const soonWib = () => wibParts(15); // waktu ambil paling awal dalam WIB (Asia/Jakarta)

$("#btn-next").addEventListener("click", () => {
  if (!window.XXIUser?.get()) {
    location.href = `/login.html?return=${encodeURIComponent(location.pathname + location.search)}`;
    return;
  }
  $("#pickup-date").textContent = new Date().toLocaleDateString("id-ID", { timeZone: "Asia/Jakarta", day: "numeric", month: "long", year: "numeric" });
  $("#pickup-now").checked = false;
  $("#pickup-time").disabled = false;
  $("#pickup-time").value = soonWib().hhmm;
  $("#pickup-error").hidden = true;
  pickup.show();
});

$("#pickup-now").addEventListener("change", (e) => {
  $("#pickup-time").disabled = e.target.checked;
  if (e.target.checked) $("#pickup-time").value = soonWib().hhmm;
});

$("#btn-pay").addEventListener("click", () => {
  if (!isOpenForOrders(cafeHours)) {
    pickup.hide();
    showNotice("closed", "Cafe sedang tutup. Pesanan diterima hingga 30 menit sebelum jam tutup.");
    return;
  }
  const todayWib = wibParts(0).dateIso;
  const earliest = soonWib();
  const hrs = parseHours(cafeHours);
  let pickupIso = `${earliest.dateIso}T${earliest.hhmm}:00+07:00`;
  if ($("#pickup-now").checked) {
    if (earliest.dateIso !== todayWib || (hrs && earliest.mins > hrs.close)) {
      $("#pickup-error").textContent = `Jam pengambilan melewati batas tutup cafe (${cafeHours} WIB).`;
      $("#pickup-error").hidden = false;
      return;
    }
  } else {
    const [h, m] = $("#pickup-time").value.split(":").map(Number);
    const pickedMins = h * 60 + m;
    if (!Number.isInteger(h) || !Number.isInteger(m) || earliest.dateIso !== todayWib || pickedMins < earliest.mins) {
      $("#pickup-error").textContent = "Pilih jam pengambilan minimal 15 menit dari sekarang (WIB).";
      $("#pickup-error").hidden = false;
      return;
    }
    if (hrs && pickedMins > hrs.close) {
      $("#pickup-error").textContent = `Jam pengambilan maksimal sebelum cafe tutup (${cafeHours} WIB).`;
      $("#pickup-error").hidden = false;
      return;
    }
    pickupIso = `${todayWib}T${pad(h)}:${pad(m)}:00+07:00`;
  }
  sessionStorage.setItem("order", JSON.stringify({
    cafeId: currentCafeId,
    cinema: cafeName,
    pickupAt: pickupIso,
    expiresAt: Date.now() + 10 * 60000, // batas waktu pembayaran
    total: totals().total,
    items: [...cart].map(([id, qty]) => ({ id, name: find(id).name, price: find(id).price, qty, note: notes.get(id) || "", image: imgUrl(find(id).image) })),
  }));
  location.href = "/payment.html";
});

render();
