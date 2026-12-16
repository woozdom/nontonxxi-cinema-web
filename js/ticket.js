// Pemesanan tiket: digerakkan oleh jadwal asli dari DB (dikelola di admin/?tab=schedules).
const $ = (s) => document.querySelector(s);
const { esc, rp } = window.XXIUser;
const cfg = window.TICKET_DATA;

const ROWS = ["A", "B", "C", "D", "E", "F"];
const MAX_SEATS = 8;
const MONTHS = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];
const SCHEDULES = (cfg.schedules || []).map((s) => ({ ...s, id: +s.id, cafe_id: +s.cafe_id }));

function parseDate(iso) {
  const [y, m, d] = iso.split("-").map(Number);
  const dt = new Date(y, m - 1, d);
  return {
    iso,
    day: d,
    mon: MONTHS[m - 1],
    dow: dt.getDay(),
    full: dt.toLocaleDateString("id-ID", { weekday: "long", day: "numeric", month: "long", year: "numeric" }),
  };
}

const uniqueDates = [...new Set(SCHEDULES.map((s) => s.show_date))].map(parseDate);
const initSchedId = Number(new URLSearchParams(location.search).get("schedule_id") || 0);
const initSched = initSchedId ? SCHEDULES.find((s) => s.id === initSchedId) : null;
let selectedDate = (initSched && uniqueDates.find((d) => d.iso === initSched.show_date)) || uniqueDates[0] || null;
let selectedCafeId = initSched ? initSched.cafe_id : null;
let selectedScheduleId = initSched ? initSched.id : null;
const selectedSeats = new Set();
const sortSeats = (set) => [...set].sort((a, b) => a.localeCompare(b, undefined, { numeric: true }));

function cafesForDate() {
  if (!selectedDate) return [];
  const ids = new Set(SCHEDULES.filter((s) => s.show_date === selectedDate.iso).map((s) => s.cafe_id));
  return cfg.cafes.filter((c) => ids.has(+c.id));
}
function schedulesForChoice() {
  if (!selectedDate || !selectedCafeId) return [];
  return SCHEDULES.filter((s) => s.show_date === selectedDate.iso && s.cafe_id === +selectedCafeId);
}
function currentSchedule() { return SCHEDULES.find((s) => s.id === +selectedScheduleId) || null; }
function currentCafe() { return cfg.cafes.find((c) => +c.id === +selectedCafeId) || null; }

function syncSelection() {
  const cafes = cafesForDate();
  if (!cafes.some((c) => +c.id === +selectedCafeId)) {
    const savedCity = window.XXIUser?.getCity()?.name?.toLowerCase() || "";
    const preferred = savedCity ? cafes.find((c) => String(c.city_name || "").toLowerCase() === savedCity) : null;
    selectedCafeId = preferred ? +preferred.id : (cafes[0] ? +cafes[0].id : null);
  }
  const times = schedulesForChoice();
  if (!times.some((s) => s.id === +selectedScheduleId)) selectedScheduleId = times[0] ? times[0].id : null;
}

function takenForSchedule(schedId) {
  const dbTaken = Array.isArray(cfg.booked?.[schedId]) ? cfg.booked[schedId] : [];
  return new Set(dbTaken);
}

function getTakenSeats() {
  const sc = currentSchedule();
  return sc ? takenForSchedule(sc.id) : new Set();
}

function seatPrice() {
  const cafe = currentCafe();
  const list = cafe?.prices || [];
  if (!list.length || !selectedDate) return 35000;
  const dow = selectedDate.dow;
  const dayRe = [
    /minggu|sunday/i,
    /senin|monday/i,
    /selasa|tuesday/i,
    /rabu|wednesday/i,
    /kamis|thursday/i,
    /jum/i,
    /sabtu|saturday/i,
  ];
  const match = (re) => list.find((p) => re.test(p.label));
  const exact = dayRe[dow] && match(dayRe[dow]);
  if (exact) return +exact.price;
  if (dow === 0 || dow === 6) return +(match(/akhir\s*pekan|weekend|sabtu|minggu/i) || list[list.length - 1]).price;
  return +(match(/biasa|weekday/i) || list[0]).price;
}

function renderAll() {
  if (!SCHEDULES.length) {
    $("#date-grid").innerHTML = '<p class="small text-warning mb-0">Belum ada jadwal tayang untuk film ini. Tambahkan lewat Admin → Kelola Jadwal Tayang.</p>';
    $("#cinema-select").innerHTML = '<option value="">Belum ada jadwal</option>';
    $("#cinema-select").disabled = true;
    $("#time-grid").innerHTML = '<span class="small text-body-secondary">-</span>';
    $("#seat-rows").innerHTML = '<p class="small text-body-secondary text-center my-4">Pilih jadwal tayang terlebih dahulu.</p>';
    $("#sum-cinema").textContent = "-";
    $("#sum-schedule").textContent = "Belum ada jadwal";
    $("#sum-price").textContent = "-";
    $("#sum-seats").textContent = "Belum dipilih";
    $("#sum-count").textContent = "0 tiket dipilih";
    $("#sum-total").textContent = rp(0);
    $("#btn-clear").disabled = true;
    $("#btn-confirm").disabled = true;
    return;
  }

  syncSelection();
  $("#date-grid").innerHTML = uniqueDates.map((d) => `
    <button type="button" class="date-btn${d.iso === selectedDate.iso ? " active" : ""}" data-date="${d.iso}">
      <strong>${d.day}</strong><small>${d.mon}</small>
    </button>`).join("");

  const cafes = cafesForDate();
  $("#cinema-select").disabled = false;
  $("#cinema-select").innerHTML = cafes.map((c) =>
    `<option value="${+c.id}"${+c.id === +selectedCafeId ? " selected" : ""}>${esc(c.name)} (${esc(c.city_name)})</option>`
  ).join("");

  const times = schedulesForChoice();
  $("#time-grid").innerHTML = times.map((s) => {
    const left = Math.max(0, 72 - takenForSchedule(s.id).size);
    const full = left === 0;
    const cue = full ? ' · <span class="text-danger fw-semibold">Penuh</span>' : (left <= 10 ? ` · <small>Sisa ${left}</small>` : "");
    return `<button type="button" class="time-btn${s.id === +selectedScheduleId ? " active" : ""}${full ? " opacity-50" : ""}" data-sched="${s.id}">
      ${esc(s.show_time)} <small class="opacity-75">· ${esc(s.studio)}</small>${cue}
    </button>`;
  }).join("");

  const taken = getTakenSeats();
  [...selectedSeats].forEach((s) => { if (taken.has(s)) selectedSeats.delete(s); });
  $("#seat-rows").innerHTML = ROWS.map((r) => {
    const left = Array.from({ length: 6 }, (_, i) => seatBtn(r + (i + 1), taken)).join("");
    const right = Array.from({ length: 6 }, (_, i) => seatBtn(r + (i + 7), taken)).join("");
    return `<div class="seat-row">${left}<span class="seat-aisle" aria-hidden="true"></span>${right}</div>`;
  }).join("");

  const cafe = currentCafe();
  const sc = currentSchedule();
  const price = seatPrice();
  const seats = sortSeats(selectedSeats);
  const total = seats.length * price;
  $("#sum-cinema").textContent = cafe && sc ? `${cafe.name} (${sc.studio})` : "-";
  $("#sum-schedule").textContent = sc ? `${selectedDate.full}, ${sc.show_time}` : "-";
  $("#sum-price").textContent = `${rp(price)} / tiket`;
  $("#sum-seats").textContent = seats.length ? seats.join(", ") : "Belum dipilih";
  $("#sum-count").textContent = `${seats.length} tiket dipilih`;
  $("#ticket-count").value = seats.length ? `${seats.length} Tiket (${seats.join(", ")})` : "0 Tiket";
  $("#sum-total").textContent = rp(total);
  $("#btn-clear").disabled = seats.length === 0;
  $("#btn-confirm").disabled = seats.length === 0 || !sc;
}

function seatBtn(code, taken) {
  const isTaken = taken.has(code);
  const isSel = selectedSeats.has(code);
  return `<button type="button" class="seat${isTaken ? " taken" : isSel ? " selected" : ""}" data-seat="${code}"${isTaken ? " disabled" : ""} aria-pressed="${isSel}">${code}</button>`;
}

$("#date-grid").addEventListener("click", (e) => {
  const b = e.target.closest("[data-date]");
  if (!b) return;
  selectedDate = uniqueDates.find((d) => d.iso === b.dataset.date) || uniqueDates[0];
  selectedSeats.clear();
  renderAll();
});

$("#cinema-select").addEventListener("change", (e) => {
  selectedCafeId = +e.target.value;
  selectedSeats.clear();
  renderAll();
});

$("#time-grid").addEventListener("click", (e) => {
  const b = e.target.closest("[data-sched]");
  if (!b) return;
  selectedScheduleId = +b.dataset.sched;
  selectedSeats.clear();
  renderAll();
});

$("#seat-rows").addEventListener("click", (e) => {
  const b = e.target.closest("[data-seat]");
  if (!b || b.disabled) return;
  const code = b.dataset.seat;
  if (selectedSeats.has(code)) selectedSeats.delete(code);
  else if (selectedSeats.size < MAX_SEATS) selectedSeats.add(code);
  else { alert(`Maksimal ${MAX_SEATS} kursi per transaksi.`); return; }
  renderAll();
});

$("#btn-clear").addEventListener("click", () => {
  selectedSeats.clear();
  renderAll();
});

$("#btn-confirm").addEventListener("click", () => {
  const cafe = currentCafe();
  const sc = currentSchedule();
  const seats = sortSeats(selectedSeats);
  if (!cafe || !sc || !seats.length) return;
  if (!window.XXIUser?.get()) {
    location.href = `/login.html?return=${encodeURIComponent(`/ticket.php?film_id=${cfg.film.id}&schedule_id=${sc.id}`)}`;
    return;
  }
  const price = seatPrice();
  const poster = /^https?:\/\//i.test(cfg.film.poster || "") ? cfg.film.poster : "/" + String(cfg.film.poster || "img/combo.jpg").replace(/^\/+/, "");
  sessionStorage.setItem("order", JSON.stringify({
    type: "ticket",
    scheduleId: sc.id,
    studio: sc.studio,
    filmId: +cfg.film.id,
    filmTitle: cfg.film.title,
    cafeId: +cafe.id,
    cinema: `${cafe.name} (${sc.studio})`,
    dateIso: selectedDate.iso,
    schedule: `${selectedDate.full}, ${sc.show_time}`,
    time: sc.show_time,
    seats,
    expiresAt: Date.now() + 10 * 60000,
    total: price * seats.length,
    items: [{
      id: 0,
      name: `Tiket ${cfg.film.title} (${seats.join(", ")})`,
      price,
      qty: seats.length,
      note: `${sc.studio} · ${selectedDate.full}, ${sc.show_time}`,
      image: poster,
    }],
  }));
  location.href = "/payment.html";
});

renderAll();
