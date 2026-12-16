<?php
if (empty($in)) { http_response_code(403); exit; }
?>
<div class="row g-4 align-items-start">
  <div class="col-lg-6">
    <div class="card card-body">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="h6 mb-0"><i class="bi bi-qr-code-scan text-warning me-2"></i>Kamera Scanner Petugas</h2>
        <div class="d-flex flex-wrap gap-2">
          <button type="button" id="btn-cam-start" class="btn btn-warning btn-sm rounded-pill px-3 fw-semibold"><i class="bi bi-camera-video me-1"></i>Buka Kamera</button>
          <button type="button" id="btn-cam-stop" class="btn btn-outline-light btn-sm rounded-pill px-3 d-none">Tutup</button>
          <label class="btn btn-outline-warning btn-sm rounded-pill px-3 mb-0" style="cursor:pointer">
            <i class="bi bi-camera me-1"></i>Foto QR
            <input id="qr-file" type="file" accept="image/*" capture="environment" class="d-none">
          </label>
        </div>
      </div>

      <div id="qr-reader" class="rounded-3 overflow-hidden mb-3" style="background:#0d0d0d;min-height:240px;border:1px dashed #444"></div>
      <div id="cam-status" class="small text-body-secondary mb-3">Klik <strong>Buka Kamera</strong> lalu arahkan ke QR Code tiket atau pesanan Foodies penonton untuk auto check-in.</div>

      <hr class="border-secondary-subtle my-3">
      <form id="manual-scan-form" class="d-flex gap-2">
        <input id="manual-code" type="text" class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="Atau ketik/tempel kode (TKT-... / XXI-...)" required>
        <button type="submit" class="btn btn-outline-warning btn-sm rounded-pill px-3 text-nowrap fw-semibold">Check-In</button>
      </form>
    </div>
  </div>

  <div class="col-lg-6">
    <div id="scan-result" class="card card-body text-center py-5">
      <i class="bi bi-upc-scan fs-1 text-warning mb-2"></i>
      <div class="fw-semibold text-white">Menunggu Scan QR Code</div>
      <div class="small text-body-secondary mt-1">Setiap QR yang valid &amp; lunas akan otomatis ditandai <strong>Sudah Check-In / Diambil</strong> begitu terbaca kamera.</div>
    </div>

    <div id="scan-history-wrap" class="card card-body mt-3 d-none">
      <h3 class="h6 mb-2 text-body-secondary">Riwayat Scan Sesi Ini</h3>
      <ul id="scan-history" class="list-unstyled d-grid gap-2 small mb-0"></ul>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script>
(() => {
  const CSRF = <?= json_encode((string)$_SESSION['csrf']) ?>;
  const esc = (s) => String(s ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c]);
  const rp = (n) => "Rp " + Number(n || 0).toLocaleString("id-ID") + ",-";

  const btnStart = document.getElementById("btn-cam-start");
  const btnStop  = document.getElementById("btn-cam-stop");
  const camStat  = document.getElementById("cam-status");
  const resEl    = document.getElementById("scan-result");
  const histWrap = document.getElementById("scan-history-wrap");
  const histEl   = document.getElementById("scan-history");

  let scanner = null;
  let running = false;
  let busy = false;
  let lastCode = "";
  let lastAt = 0;
  const history = [];

  function beep(ok) {
    try {
      const ctx = new (window.AudioContext || window.webkitAudioContext)();
      const osc = ctx.createOscillator();
      const gain = ctx.createGain();
      osc.type = ok ? "sine" : "sawtooth";
      osc.frequency.value = ok ? 880 : 220;
      gain.gain.value = 0.12;
      osc.connect(gain); gain.connect(ctx.destination);
      osc.start();
      osc.stop(ctx.currentTime + (ok ? 0.16 : 0.3));
    } catch {}
  }

  function extractCode(raw) {
    const s = String(raw || "").trim();
    try {
      if (/^https?:\/\//i.test(s)) {
        const c = new URL(s).searchParams.get("code");
        if (c) return c.trim();
      }
    } catch {}
    const m = s.match(/code=([A-Za-z0-9_-]+)/i);
    return m ? m[1] : s;
  }

  function renderResult(data) {
    const o = data.order || null;
    const isOk = data.status === "ok";
    const isWarn = data.status === "unpaid" || data.status === "too_early";
    const border = isOk ? "#198754" : isWarn ? "#ffc107" : "#dc3545";
    const bg = isOk ? "rgba(25,135,84,.14)" : isWarn ? "rgba(255,193,7,.12)" : "rgba(220,53,69,.14)";
    const icon = isOk
      ? "bi-check-circle-fill text-success"
      : data.status === "too_early"
        ? "bi-clock-history text-warning"
        : isWarn
          ? "bi-hourglass-split text-warning"
          : "bi-x-octagon-fill text-danger";
    const titleCls = isOk ? "text-success" : isWarn ? "text-warning" : "text-danger";

    resEl.style.borderColor = border;
    resEl.style.background = bg;
    resEl.className = "card card-body";
    resEl.innerHTML = `
      <div class="d-flex align-items-center gap-3 mb-3">
        <i class="bi ${icon} fs-1"></i>
        <div class="text-start">
          <div class="fw-bold fs-5 ${titleCls}">${esc(data.title || (isOk ? "CHECK-IN BERHASIL" : "DITOLAK"))}</div>
          <div class="small text-white">${esc(data.message || "")}</div>
        </div>
      </div>
      ${o ? `
        <dl class="small d-grid gap-1 mb-0 text-start border-top border-secondary-subtle pt-3">
          <div class="d-flex justify-content-between gap-2"><dt class="text-body-secondary fw-normal text-nowrap">Kode</dt><dd class="mb-0 fw-semibold text-end">${esc(o.order_code)}</dd></div>
          <div class="d-flex justify-content-between gap-2"><dt class="text-body-secondary fw-normal text-nowrap">Tipe</dt><dd class="mb-0 text-end"><span class="badge rounded-pill text-bg-warning">${o.order_type === "ticket" ? "E-TICKET" : "FOODIES"}</span></dd></div>
          ${o.user_name ? `<div class="d-flex justify-content-between gap-2"><dt class="text-body-secondary fw-normal text-nowrap">Pemesan</dt><dd class="mb-0 text-end">${esc(o.user_name)}</dd></div>` : ""}
          <div class="d-flex justify-content-between gap-2"><dt class="text-body-secondary fw-normal text-nowrap">Lokasi</dt><dd class="mb-0 text-end">${esc(o.cafe_name)}</dd></div>
          ${o.film_title ? `<div class="d-flex justify-content-between gap-2"><dt class="text-body-secondary fw-normal text-nowrap">Film</dt><dd class="mb-0 fw-semibold text-end">${esc(o.film_title)}</dd></div>` : ""}
          ${o.schedule ? `<div class="d-flex justify-content-between gap-2"><dt class="text-body-secondary fw-normal text-nowrap">Jadwal</dt><dd class="mb-0 text-end">${esc(o.schedule)}</dd></div>` : ""}
          ${o.seats ? `<div class="d-flex justify-content-between gap-2"><dt class="text-body-secondary fw-normal text-nowrap">Kursi</dt><dd class="mb-0 fw-bold fs-6 text-end" style="color:var(--gold)">${esc(o.seats)}</dd></div>` : ""}
          <div class="d-flex justify-content-between gap-2"><dt class="text-body-secondary fw-normal text-nowrap">Rincian</dt><dd class="mb-0 text-end">${esc(o.items_text)}</dd></div>
          <div class="d-flex justify-content-between gap-2"><dt class="text-body-secondary fw-normal text-nowrap">Total</dt><dd class="mb-0 fw-semibold text-end" style="color:var(--gold)">${rp(o.total)}</dd></div>
          ${o.redeemed_at ? `<div class="d-flex justify-content-between gap-2"><dt class="text-body-secondary fw-normal text-nowrap">Waktu Check-In</dt><dd class="mb-0 text-info fw-semibold text-end">${esc(o.redeemed_at)} WIB</dd></div>` : ""}
        </dl>` : ""}`;
  }

  function pushHistory(code, data) {
    history.unshift({ code, ok: data.status === "ok", title: data.title || data.status, time: new Date().toLocaleTimeString("id-ID", { hour: "2-digit", minute: "2-digit", second: "2-digit" }) });
    if (history.length > 10) history.pop();
    histWrap.classList.remove("d-none");
    histEl.innerHTML = history.map((h) => `
      <li class="d-flex justify-content-between align-items-center gap-2 border-bottom border-secondary-subtle pb-1">
        <span><span class="badge rounded-pill ${h.ok ? "text-bg-success" : "text-bg-danger"} me-1">${h.ok ? "OK" : "TOLAK"}</span><strong>${esc(h.code)}</strong> · ${esc(h.title)}</span>
        <span class="text-body-secondary">${esc(h.time)}</span>
      </li>`).join("");
  }

  async function processCode(raw) {
    const code = extractCode(raw);
    if (!code || busy) return;
    const now = Date.now();
    if (code === lastCode && now - lastAt < 3500) return;
    lastCode = code;
    lastAt = now;
    busy = true;
    camStat.textContent = `Memeriksa kode ${code}...`;
    try {
      const form = new URLSearchParams({ action: "scan_checkin", csrf: CSRF, code });
      const res = await fetch("index.php", {
        method: "POST",
        headers: { "Content-Type": "application/x-www-form-urlencoded", "Accept": "application/json" },
        body: form.toString(),
      });
      const data = await res.json().catch(() => ({ status: "error", title: "ERROR", message: "Respon server tidak valid." }));
      beep(data.status === "ok");
      renderResult(data);
      pushHistory(code, data);
      camStat.textContent = running ? "Siap scan QR berikutnya..." : "Selesai memeriksa kode.";
    } catch {
      beep(false);
      renderResult({ status: "error", title: "GAGAL TERHUBUNG", message: "Periksa koneksi internet dan coba lagi." });
    } finally {
      busy = false;
    }
  }

  async function startCamera() {
    if (running) return;
    if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia) {
      const httpsUrl = location.href.replace(/^http:/i, "https:");
      camStat.innerHTML = `<span class="text-danger">Kamera wajib dibuka lewat <strong>HTTPS</strong>.</span> <a href="${esc(httpsUrl)}" class="text-warning fw-semibold">Buka versi HTTPS</a>`;
      return;
    }
    if (typeof window.Html5Qrcode !== "function") {
      camStat.innerHTML = '<span class="text-danger">Library scanner gagal dimuat. Gunakan input manual di bawah.</span>';
      return;
    }
    try {
      scanner = scanner || new window.Html5Qrcode("qr-reader");
      btnStart.disabled = true;
      camStat.textContent = "Meminta izin kamera...";
      // Picu dialog izin kamera browser dengan bersih & pilih kamera belakang bila tersedia.
      let camConfig = { facingMode: "environment" };
      try {
        const cams = await window.Html5Qrcode.getCameras();
        if (Array.isArray(cams) && cams.length) {
          const back = cams.find((c) => /back|rear|belakang|environment/i.test(c.label || ""));
          camConfig = (back || cams[cams.length - 1]).id;
        }
      } catch {}
      const cfg = {
        fps: 10,
        qrbox: (vw, vh) => {
          const side = Math.max(160, Math.min(240, Math.floor(Math.min(vw, vh) * 0.72)));
          return { width: side, height: side };
        },
      };
      await scanner.start(camConfig, cfg, (decoded) => processCode(decoded), () => {});
      running = true;
      btnStart.classList.add("d-none");
      btnStop.classList.remove("d-none");
      camStat.textContent = "Kamera aktif — arahkan ke QR Code tiket / pesanan Foodies.";
    } catch (err) {
      const reason = typeof err === "string" ? err : (err?.message || err?.name || "izin ditolak / kamera sedang dipakai aplikasi lain");
      camStat.innerHTML = `<span class="text-danger">Kamera tidak dapat dibuka (${esc(reason)}). Coba tombol <strong>Foto QR</strong> atau input manual di bawah.</span>`;
    } finally {
      btnStart.disabled = false;
    }
  }

  async function stopCamera() {
    if (!running || !scanner) return;
    try { await scanner.stop(); } catch {}
    running = false;
    btnStop.classList.add("d-none");
    btnStart.classList.remove("d-none");
    camStat.textContent = "Kamera ditutup. Klik Buka Kamera untuk scan lagi.";
  }

  btnStart.onclick = startCamera;
  btnStop.onclick = stopCamera;
  document.getElementById("qr-file").onchange = async (e) => {
    const file = e.target.files?.[0];
    e.target.value = "";
    if (!file) return;
    if (running) await stopCamera();
    try {
      scanner = scanner || new window.Html5Qrcode("qr-reader");
      camStat.textContent = "Membaca QR dari foto...";
      const decoded = await scanner.scanFile(file, false);
      lastCode = "";
      await processCode(decoded);
    } catch {
      beep(false);
      camStat.innerHTML = '<span class="text-danger">QR Code tidak terbaca di foto. Pastikan fokus &amp; pencahayaan jelas.</span>';
    }
  };
  document.getElementById("manual-scan-form").onsubmit = (e) => {
    e.preventDefault();
    const inp = document.getElementById("manual-code");
    const val = inp.value.trim();
    if (!val) return;
    lastCode = ""; // izinkan pengecekan manual ulang secara langsung
    processCode(val);
    inp.value = "";
  };
})();
</script>
