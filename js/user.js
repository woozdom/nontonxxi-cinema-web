// Autentikasi user (sesi PHP + OTP Email + Google OAuth) & riwayat invoice.
(() => {
  const esc = (s) => String(s ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c]);
  const rp = (n) => "Rp " + Number(n || 0).toLocaleString("id-ID") + ",-";
  const pad = (n) => String(n).padStart(2, "0");

  const get = () => { try { return JSON.parse(localStorage.getItem("xxi_user") || "null"); } catch { return null; } };
  const set = (u) => { u ? localStorage.setItem("xxi_user", JSON.stringify(u)) : localStorage.removeItem("xxi_user"); };
  const getInvoices = () => { try { return JSON.parse(localStorage.getItem("xxi_invoices") || "[]"); } catch { return []; } };
  const saveInvoice = (inv) => {
    const list = [inv, ...getInvoices().filter((x) => x.id !== inv.id)].slice(0, 30);
    localStorage.setItem("xxi_invoices", JSON.stringify(list));
  };
  const removeInvoice = (id) => {
    if (!id) return;
    const next = getInvoices().filter((x) => x.id !== id);
    if (next.length) localStorage.setItem("xxi_invoices", JSON.stringify(next));
    else localStorage.removeItem("xxi_invoices");
  };
  // Bersihkan cache akun saat logout/sesi habis agar perangkat bersama tidak membocorkan tiket atau keranjang pengguna sebelumnya.
  const clearAccountData = ({ keepOrder = false } = {}) => {
    set(null);
    const guestOnly = getInvoices().filter((o) => !o.userEmail || o.userEmail === "-");
    if (guestOnly.length) localStorage.setItem("xxi_invoices", JSON.stringify(guestOnly));
    else localStorage.removeItem("xxi_invoices");
    sessionStorage.removeItem("last_invoice");
    if (!keepOrder) sessionStorage.removeItem("order");
    localStorage.removeItem("xxi_cart");
  };

  function renderInvoice(inv) {
    const paid = inv.status === "success";
    const unpaid = inv.status === "unpaid";
    const isTicket = inv.type === "ticket";
    const dt = new Date(inv.createdAt);
    const pt = new Date(inv.pickupAt || inv.createdAt);
    const fmt = (d) => d.toLocaleDateString("id-ID", { day: "numeric", month: "long", year: "numeric" }) + ", " + pad(d.getHours()) + ":" + pad(d.getMinutes());
    const verifyUrl = `${location.origin}/cek-tiket.php?code=${encodeURIComponent(inv.id)}`;
    const badgeCls = paid ? "text-bg-warning" : unpaid ? "text-bg-danger" : "text-bg-secondary";
    const badgeTxt = paid ? "LUNAS" : unpaid ? "BELUM DIBAYAR" : "MENUNGGU PEMBAYARAN";
    const redeemed = !!inv.redeemedAt;
    const ciBadge = paid
      ? `<span class="badge rounded-pill ${redeemed ? "text-bg-info" : "text-bg-secondary"} px-3 py-2">${redeemed ? (isTicket ? "SUDAH CHECK-IN" : "SUDAH DIAMBIL") : (isTicket ? "BELUM CHECK-IN" : "BELUM DIAMBIL")}</span>`
      : "";
    return `
      <article class="invoice-card">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
          <div>
            <div class="logo-nonton"><span class="script">Nonton</span>XXI</div>
            <div class="small text-body-secondary">${isTicket ? "Invoice Pembelian Tiket" : "Invoice Pemesanan Foodies"}</div>
          </div>
          <div class="d-flex flex-wrap gap-1 justify-content-end">
            <span class="badge rounded-pill ${badgeCls} px-3 py-2">${badgeTxt}</span>
            ${ciBadge}
          </div>
        </div>
        ${unpaid
          ? `<div class="alert alert-warning py-2 small text-center my-3">Pembayaran belum diselesaikan. Klik <strong>Lanjutkan Pembayaran</strong> untuk membuka Midtrans kembali.</div>`
          : `<div class="inv-qr-wrap text-center my-3">
               <div class="inv-qr-box" data-qr="${esc(verifyUrl)}"></div>
               <div class="small text-body-secondary mt-2">${isTicket ? "Scan QR untuk melakukan check-in" : "Scan QR untuk pengambilan pesanan"}</div>
             </div>`}
        <hr class="inv-dash">
        <dl class="inv-rows">
          <div><dt>No. Invoice</dt><dd class="fw-semibold">${esc(inv.id)}</dd></div>
          <div><dt>Tanggal</dt><dd>${esc(fmt(dt))}</dd></div>
          <div><dt>Pemesan</dt><dd>${esc(inv.userName || "Tamu")}${inv.userEmail && inv.userEmail !== "-" ? ` (${esc(inv.userEmail)})` : ""}</dd></div>
          <div><dt>${isTicket ? "Lokasi Bioskop" : "Lokasi Cafe"}</dt><dd>${esc(inv.cafeName)}</dd></div>
          ${isTicket
            ? `<div><dt>Judul Film</dt><dd>${esc(inv.filmTitle)}</dd></div>
               <div><dt>Jadwal Tayang</dt><dd>${esc(inv.schedule)}</dd></div>
               <div><dt>Nomor Kursi</dt><dd class="fw-semibold" style="color:var(--gold)">${esc((inv.seats || []).join(", "))}</dd></div>`
            : `<div><dt>Waktu Ambil</dt><dd>${esc(fmt(pt))} (Self Pick Up)</dd></div>`}
          <div><dt>Metode Bayar</dt><dd>${esc(inv.method)}</dd></div>
          ${redeemed ? `<div><dt>${isTicket ? "Waktu Check-In" : "Waktu Diambil"}</dt><dd class="text-info fw-semibold">${esc(fmt(new Date(String(inv.redeemedAt).replace(" ", "T"))))} WIB</dd></div>` : ""}
        </dl>
        <hr class="inv-dash">
        <ul class="list-unstyled d-grid gap-2 small mb-0">
          ${(inv.items || []).map((i) => `
            <li>
              <div class="d-flex justify-content-between gap-2">
                <span>${+i.qty} × ${esc(i.name)}</span>
                <span class="text-nowrap">${rp(i.price * i.qty)}</span>
              </div>
              ${i.note ? `<div class="text-body-secondary" style="font-size:.78rem">Catatan: ${esc(i.note)}</div>` : ""}
            </li>`).join("")}
        </ul>
        <hr class="inv-dash">
        <dl class="inv-rows">
          <div><dt>Subtotal</dt><dd>${rp(inv.subtotal)}</dd></div>
          ${Number(inv.discount) > 0 ? `<div class="text-success"><dt class="text-success">Diskon${inv.promoCode ? ` (${esc(inv.promoCode)})` : ""}</dt><dd>- ${rp(inv.discount)}</dd></div>` : ""}
          <div><dt>Admin Aplikasi</dt><dd>${rp(inv.adminFee)}</dd></div>
          <div class="fs-5 fw-bold mt-1"><dt class="text-white">Total Bayar</dt><dd style="color:var(--gold)">${rp(inv.total)}</dd></div>
        </dl>
        ${!paid && isSandboxMode ? `<p class="small text-body-secondary mt-3 mb-0 no-print">Selesaikan pembayaran lewat <a href="https://simulator.sandbox.midtrans.com/" target="_blank" rel="noopener">Simulator Midtrans</a>.</p>` : ""}
      </article>`;
  }

  function openAuth(mode = "login") {
    if (get()) { location.href = "/profil.html"; return; }
    const ret = encodeURIComponent(location.pathname + location.search);
    location.href = `/login.html?return=${ret}${mode === "register" ? "&mode=register" : ""}`;
  }

  function renderNav() {
    const u = get();
    const label = u ? u.name.split(/\s+/)[0] : "Masuk";
    document.querySelectorAll(".nav-user").forEach((el) => {
      el.innerHTML = `
        <a href="/orders.html" class="nav-user-link${location.pathname.endsWith("/orders.html") ? " active" : ""}" aria-label="Pesanan Saya">
          <i class="bi bi-receipt"></i><span class="d-none d-sm-inline">Pesanan Saya</span>
        </a>
        ${u
          ? `<a href="/profil.html" class="nav-user-link${location.pathname.endsWith("/profil.html") ? " active" : ""}" aria-label="Profil akun">
               <i class="bi bi-person-circle fs-5"></i><span class="d-none d-sm-inline">${esc(label)}</span>
             </a>`
          : `<button type="button" class="nav-user-link" data-auth aria-label="Masuk akun">
               <i class="bi bi-person-circle fs-5"></i><span class="d-none d-sm-inline">Masuk</span>
             </button>`}`;
      const btn = el.querySelector("[data-auth]");
      if (btn) btn.onclick = () => openAuth();
    });
  }

let isSandboxMode = true;
const getCity = () => { try { return JSON.parse(localStorage.getItem("xxi_city") || "null"); } catch { return null; } };
  const setCity = (c) => {
    localStorage.setItem("xxi_city", JSON.stringify(c));
    renderLocations();
  };

  let locCities = [];
  function renderLocations() {
    const hosts = document.querySelectorAll(".nav-loc");
    if (!hosts.length) return;
    const saved = getCity();
    const cur = (saved && locCities.find((c) => +c.id === +saved.id)) || locCities[0] || saved || { id: 1, name: "Surabaya" };
    hosts.forEach((el) => {
      el.innerHTML = `
        <div class="loc-wrap">
          <button type="button" class="btn btn-sm rounded-pill nav-location" aria-haspopup="listbox" aria-expanded="false">
            <i class="bi bi-geo-alt-fill me-1"></i><span>${esc(cur.name)}</span><i class="bi bi-chevron-down ms-1" style="font-size:.7rem"></i>
          </button>
          <div class="loc-menu" role="listbox" hidden>
            ${(locCities.length ? locCities : [cur]).map((c) => `
              <button type="button" class="loc-item${+c.id === +cur.id ? " active" : ""}" data-loc-id="${+c.id}" role="option" aria-selected="${+c.id === +cur.id}">
                <span>${esc(c.name)}</span>${+c.id === +cur.id ? '<i class="bi bi-check2"></i>' : ""}
              </button>`).join("")}
          </div>
        </div>`;
      const btn = el.querySelector(".nav-location");
      const menu = el.querySelector(".loc-menu");
      btn.onclick = (e) => {
        e.stopPropagation();
        const open = menu.hidden;
        document.querySelectorAll(".loc-menu").forEach((m) => (m.hidden = true));
        menu.hidden = !open;
        btn.setAttribute("aria-expanded", String(open));
      };
      menu.onclick = (e) => {
        const item = e.target.closest("[data-loc-id]");
        if (!item) return;
        const picked = (locCities.length ? locCities : [cur]).find((c) => +c.id === +item.dataset.locId);
        if (!picked) return;
        setCity({ id: +picked.id, name: picked.name });
        menu.hidden = true;
        renderLocations();
        window.dispatchEvent(new CustomEvent("xxi:city", { detail: { id: +picked.id, name: picked.name } }));
      };
    });
  }

  document.addEventListener("click", () => {
    document.querySelectorAll(".loc-menu").forEach((m) => (m.hidden = true));
    document.querySelectorAll(".nav-location").forEach((b) => b.setAttribute("aria-expanded", "false"));
  });
  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape") document.querySelectorAll(".loc-menu").forEach((m) => (m.hidden = true));
  });

  function init() {
    renderNav();
    fetch("/api/auth.php", { cache: "no-store" })
      .then((r) => (r.ok ? r.json() : Promise.reject()))
      .then((d) => {
        const prev = JSON.stringify(get());
        const next = JSON.stringify(d.user || null);
        if (prev !== next) {
          if (d.user) set(d.user);
          else clearAccountData();
          renderNav();
          window.dispatchEvent(new Event("xxi:user"));
        }
        const sp = new URLSearchParams(location.search);
        const aErr = sp.get("auth_err");
        if (aErr) {
          location.href = `/login.html?auth_err=${encodeURIComponent(aErr)}`;
        }
      })
      .catch(() => {});
    if (document.querySelector(".nav-loc")) {
      renderLocations();
      fetch("/api/locations.php")
        .then((r) => (r.ok ? r.json() : Promise.reject()))
        .then((d) => { if (Array.isArray(d.cities) && d.cities.length) { locCities = d.cities; renderLocations(); } })
        .catch(() => {});
    }
  }

  function renderQRs(root = document) {
    if (typeof window.QRCode !== "function") return;
    root.querySelectorAll("[data-qr]").forEach((el) => {
      el.innerHTML = "";
      new window.QRCode(el, { text: el.dataset.qr, width: 148, height: 148, colorDark: "#000000", colorLight: "#ffffff", correctLevel: window.QRCode.CorrectLevel.M });
    });
  }

  let snapPromise;
  function loadSnap() {
    if (window.snap) return Promise.resolve(window.snap);
    if (snapPromise) return snapPromise;
    snapPromise = fetch("/api/midtrans.php", { cache: "no-store" })
      .then((r) => (r.ok ? r.json() : Promise.reject()))
      .then((cfg) => new Promise((resolve, reject) => {
        if (typeof cfg.is_production === "boolean") isSandboxMode = !cfg.is_production;
        if (!cfg.client_key || !cfg.snap_url) return reject(new Error("Midtrans Client Key belum diisi di api/config.php."));
        const s = document.createElement("script");
        s.src = cfg.snap_url;
        s.setAttribute("data-client-key", cfg.client_key);
        s.onload = () => (window.snap ? resolve(window.snap) : reject(new Error("Midtrans Snap gagal dimuat.")));
        s.onerror = () => reject(new Error("Midtrans Snap gagal dimuat."));
        document.head.appendChild(s);
      }))
      .catch((err) => { snapPromise = null; throw err; });
    return snapPromise;
  }

  window.XXIUser = { esc, rp, get, set, clearAccountData, getCity, setCity, getInvoices, saveInvoice, removeInvoice, renderNav, renderInvoice, renderQRs, loadSnap, openAuth };
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
