const $ = (s) => document.querySelector(s);
const { esc, rp } = window.XXIUser;
const pad = (n) => String(n).padStart(2, "0");

const METHODS = [
  { id: "qris", name: "QRIS", cls: "qris", label: '<img src="/img/pay/qris.png" alt="QRIS" width="226" height="84">', fee: (sub) => Math.round(sub * 0.007) },
  { id: "bca_va", name: "BCA Virtual Account", cls: "bca", label: '<img src="/img/pay/bca.png" alt="BCA" width="240" height="76">', fee: () => 4000 },
  { id: "mandiri_va", name: "Mandiri Virtual Account", cls: "mandiri", label: '<img src="/img/pay/mandiri.png" alt="Mandiri" width="240" height="70">', fee: () => 4000 },
];

let cachedSnap = null; // { token, orderCode, methodId, promoCode, grossAmount, expiresAt } agar menutup Snap tetap bisa melanjutkan transaksi yang sama.
let activePromo = null; // { code, discount, label }

async function recordOrder(orderCode) {
  const res = await fetch("/api/orders.php", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ order_code: orderCode }),
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data.error || "Gagal memverifikasi pesanan.");
  return data;
}

// Meminta draft pesanan + token Snap dari server (atau memakai ulang token aktif untuk metode+promo yang sama) lalu membuka pop-up Midtrans Snap.
async function payWithMidtrans(order, method) {
  await window.XXIUser.loadSnap();
  const promoCode = activePromo?.code || "";
  let token, snapOrderId, grossAmount, expiresAt;
  if (cachedSnap && cachedSnap.methodId === method.id && cachedSnap.promoCode === promoCode && (!cachedSnap.expiresAt || Date.now() < cachedSnap.expiresAt)) {
    token = cachedSnap.token;
    snapOrderId = cachedSnap.orderCode;
    grossAmount = cachedSnap.grossAmount;
    expiresAt = cachedSnap.expiresAt;
  } else {
    const prevOrderCode = cachedSnap?.orderCode || "";
    const body = order.type === "ticket"
      ? { type: "ticket", schedule_id: order.scheduleId, seats: order.seats, method: method.id, promo_code: promoCode, prev_order_code: prevOrderCode }
      : { type: "food", cafe_id: order.cafeId, pickup_at: order.pickupAt, items: order.items.map((i) => ({ id: i.id, qty: i.qty, note: i.note || "" })), method: method.id, promo_code: promoCode, prev_order_code: prevOrderCode };
    const res = await fetch("/api/midtrans.php", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(body),
    });
    const data = await res.json().catch(() => ({}));
    if (res.status === 401 || data.need_login) {
      window.XXIUser?.clearAccountData?.({ keepOrder: true });
      location.href = `/login.html?return=${encodeURIComponent("/payment.html")}`;
      throw new Error("Silakan masuk terlebih dahulu.");
    }
    if (!res.ok || !data.token || !data.order_code) throw new Error(data.error || "Gagal membuat transaksi Midtrans.");
    token = data.token;
    snapOrderId = data.order_code;
    if (prevOrderCode && prevOrderCode !== snapOrderId) window.XXIUser?.removeInvoice?.(prevOrderCode);
    grossAmount = Number(data.gross_amount || 0);
    expiresAt = Number(data.expires_at_ms || (Date.now() + 15 * 60000));
    cachedSnap = { token, orderCode: snapOrderId, methodId: method.id, promoCode, grossAmount, expiresAt };
    const codeEl = $("#order-id");
    if (codeEl) codeEl.textContent = snapOrderId;
  }

  return new Promise((resolve, reject) => {
    window.snap.pay(token, {
      onSuccess: () => resolve({ status: "success", orderCode: snapOrderId, snapToken: token, grossAmount, expiresAt }),
      onPending: () => resolve({ status: "pending", orderCode: snapOrderId, snapToken: token, grossAmount, expiresAt }),
      onError: () => reject(new Error("Pembayaran gagal di Midtrans.")),
      onClose: () => resolve({ status: "closed", orderCode: snapOrderId, snapToken: token, grossAmount, expiresAt }),
    });
  });
}

function showDoneInvoice(inv) {
  const app = $("#app");
  app.hidden = false;
  app.innerHTML = `
    <div class="py-3">
      ${window.XXIUser.renderInvoice(inv)}
      <div class="d-flex flex-wrap justify-content-center gap-2 mt-4 no-print">
        <button type="button" class="btn btn-warning rounded-pill px-4 fw-semibold" onclick="window.print()"><i class="bi bi-printer me-1"></i>Cetak Invoice</button>
        <a href="/orders.html" class="btn btn-outline-warning rounded-pill px-4">Pesanan Saya</a>
        <a href="/home.html" class="btn btn-outline-light rounded-pill px-4">Kembali ke Beranda</a>
      </div>
    </div>`;
  window.XXIUser.renderQRs(app);
}

const order = JSON.parse(sessionStorage.getItem("order") || "null");
const lastInv = JSON.parse(sessionStorage.getItem("last_invoice") || "null");
if (order) {
  if (!window.XXIUser?.get()) location.replace(`/login.html?return=${encodeURIComponent("/payment.html")}`);
  else main();
} else if (lastInv && window.XXIUser?.get()) {
  showDoneInvoice(lastInv);
} else {
  location.replace("/orders.html");
}

function main() {
  const app = $("#app");
  app.hidden = false;
  const isTicket = order.type === "ticket";
  if (isTicket && order.filmId) {
    const backHref = `/ticket.php?film_id=${order.filmId}${order.scheduleId ? `&schedule_id=${order.scheduleId}` : ""}`;
    $("#btn-back").href = backHref;
    $("#btn-back").innerHTML = '<i class="bi bi-arrow-left me-2"></i>Kembali ke Pilih Kursi';
    const expLink = $("#expired-msg a");
    if (expLink) expLink.href = backHref;
  } else if (order.cafeId) {
    $("#btn-back").href = `/foodies/${order.cafeId}`;
  }
  if (order.items?.[0]?.image) $("#order-img").src = order.items[0].image;

  const u = window.XXIUser?.get();
  if (isTicket) {
    document.querySelector(".pay-rows").innerHTML = `
      <div><dt>Kode Pesanan</dt><dd id="order-id">${esc(order.id || "Otomatis saat bayar")}</dd></div>
      <div><dt>Nama Pemesan</dt><dd>${esc(u?.name || "Tamu")}</dd></div>
      <div><dt>Lokasi Bioskop</dt><dd>${esc(order.cinema)}</dd></div>
      <div><dt>Judul Film</dt><dd>${esc(order.filmTitle)}</dd></div>
      <div><dt>Jadwal Tayang</dt><dd>${esc(order.schedule)}</dd></div>
      <div><dt>Jumlah Tiket</dt><dd>${order.seats.length} Tiket</dd></div>
      <div><dt>Nomor Kursi</dt><dd class="fw-semibold" style="color:var(--gold)">${esc(order.seats.join(", "))}</dd></div>`;
  } else {
    const pickupAt = new Date(order.pickupAt);
    $("#order-id").textContent = order.id || "Otomatis saat bayar";
    $("#cinema").textContent = order.cinema;
    $("#pickup-at").textContent = pickupAt.toLocaleDateString("id-ID", { day: "numeric", month: "long", year: "numeric" })
      + ", " + pad(pickupAt.getHours()) + ":" + pad(pickupAt.getMinutes());
  }

  $("#items").innerHTML = order.items.map((i) => `
    <li>
      <div class="d-flex justify-content-between gap-2">
        <span class="text-body-secondary">${i.qty} × ${esc(i.name)}</span>
        <span class="text-nowrap">${rp(i.price * i.qty)}</span>
      </div>
      ${i.note ? `<div class="note">Catatan: ${esc(i.note)}</div>` : ""}
    </li>`).join("");

  $("#subtotal").textContent = rp(order.total);
  $("#grand-total").textContent = rp(order.total);

  $("#methods").innerHTML = METHODS.map((m) => `
    <label class="pay-tile ${m.cls}" title="${m.name}">
      <input type="radio" name="method" value="${m.id}" aria-label="${m.name}">
      ${m.label}
    </label>`).join("");

  const pay = $("#btn-pay");
  const picked = () => document.querySelector("input[name=method]:checked");
  const currentMethod = () => METHODS.find((m) => m.id === picked()?.value);
  const netSubtotal = () => Math.max(1, order.total - (activePromo?.discount || 0));
  const updateTotals = () => {
    const m = currentMethod();
    const net = netSubtotal();
    const fee = m ? m.fee(net) : null;
    const discRow = $("#discount-row");
    if (discRow) {
      discRow.classList.toggle("d-none", !activePromo?.discount);
      if (activePromo?.discount) {
        $("#discount-label").textContent = `Diskon (${activePromo.code})`;
        $("#discount-amt").textContent = `- ${rp(activePromo.discount)}`;
      }
    }
    $("#admin-fee").textContent = fee === null ? "-" : rp(fee);
    $("#grand-total").textContent = rp(net + (fee || 0));
    pay.disabled = !m || expired;
    pay.textContent = (cachedSnap && m && cachedSnap.methodId === m.id && cachedSnap.promoCode === (activePromo?.code || ""))
      ? "Lanjutkan Pembayaran" : "Konfirmasi Pembayaran";
  };
  $("#methods").addEventListener("change", updateTotals);

  const promoIn = $("#promo-input");
  const promoBtn = $("#promo-apply");
  const promoMsg = $("#promo-msg");
  promoBtn?.addEventListener("click", async () => {
    const code = promoIn.value.trim().toUpperCase();
    if (!code) {
      activePromo = null;
      promoMsg.textContent = "";
      updateTotals();
      return;
    }
    promoBtn.disabled = true;
    try {
      const res = await fetch(`/api/promo.php?code=${encodeURIComponent(code)}&subtotal=${order.total}`, { cache: "no-store" });
      const data = await res.json().catch(() => ({}));
      if (!res.ok || !data.ok) {
        activePromo = null;
        promoMsg.className = "small mt-1 text-danger";
        promoMsg.textContent = data.error || "Kode promo tidak valid.";
      } else {
        activePromo = data;
        promoIn.value = data.code;
        promoMsg.className = "small mt-1 text-success";
        promoMsg.textContent = `${data.code} aktif: ${data.label} (- ${rp(data.discount)})`;
      }
    } catch {
      promoMsg.className = "small mt-1 text-danger";
      promoMsg.textContent = "Gagal memeriksa kode promo.";
    } finally {
      promoBtn.disabled = false;
      updateTotals();
    }
  });
  window.XXIUser?.loadSnap().catch(() => {});

  // Hitung mundur dari batas waktu tersimpan agar refresh halaman tidak mereset timer.
  let expired = false;
  const tick = () => {
    const left = Math.max(0, Math.round((order.expiresAt - Date.now()) / 1000));
    $("#timer-clock").textContent = `${pad(Math.floor(left / 60))}:${pad(left % 60)}`;
    if (left > 0) return;
    expired = true;
    clearInterval(clock);
    pay.disabled = true;
    $("#timer").classList.add("expired");
    $("#timer-title").textContent = "Waktu habis";
    $("#expired-msg").hidden = false;
  };
  const clock = setInterval(tick, 1000);
  tick();

  pay.addEventListener("click", async () => {
    const method = currentMethod();
    const net = netSubtotal();
    const adminFee = method.fee(net);
    const grandTotal = net + adminFee;
    pay.disabled = true;
    pay.textContent = "Memproses...";
    try {
      const { status, orderCode, snapToken, grossAmount, expiresAt } = await payWithMidtrans(order, method);
      const finalTotal = grossAmount > 0 ? grossAmount : grandTotal;
      const buildInv = (st) => ({
        id: orderCode,
        type: isTicket ? "ticket" : "food",
        status: st,
        snapToken,
        scheduleId: order.scheduleId || null,
        expiresAt: expiresAt || order.expiresAt || (Date.now() + 15 * 60 * 1000),
        createdAt: new Date().toISOString(),
        userName: u?.name || "Tamu",
        userEmail: u?.email || "-",
        cafeName: order.cinema,
        filmTitle: order.filmTitle || "",
        schedule: order.schedule || "",
        seats: order.seats || [],
        pickupAt: order.pickupAt || new Date().toISOString(),
        method: method.name,
        items: order.items,
        subtotal: order.total,
        promoCode: activePromo?.code || "",
        discount: activePromo?.discount || 0,
        adminFee,
        total: finalTotal,
      });
      if (status === "closed") {
        // Simpan sebagai belum dibayar di Pesanan Saya agar user bisa melanjutkan pembayaran di sini atau dari /orders.html.
        window.XXIUser?.saveInvoice(buildInv("unpaid"));
        pay.disabled = false;
        pay.textContent = "Lanjutkan Pembayaran";
        return;
      }
      const resOrd = await recordOrder(orderCode);
      const finalStatus = resOrd.payment_status === "paid" ? "success" : status;
      const inv = buildInv(finalStatus);
      window.XXIUser?.saveInvoice(inv);
      sessionStorage.setItem("last_invoice", JSON.stringify(inv));
      sessionStorage.removeItem("order");
      if (!isTicket) localStorage.removeItem("xxi_cart");
      clearInterval(clock);
      showDoneInvoice(inv);
    } catch (e) {
      pay.disabled = false;
      pay.textContent = "Konfirmasi Pembayaran";
      alert(e.message || "Pembayaran gagal, silakan coba lagi.");
    }
  });
}
