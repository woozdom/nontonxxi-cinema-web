# NontonXXI — Website Pemesanan Tiket Bioskop & XXI Foodies

Proyek tugas mata kuliah **Pemrograman Berbasis Platform** — **Kelompok 2 TIB25**.  
**Live Demo:** [https://nontonxxi.my.id](https://nontonxxi.my.id)

## Deskripsi Singkat
**NontonXXI** adalah aplikasi web bioskop berbasis **PHP Native 8+, MySQL/MariaDB, Bootstrap 5, dan Vanilla JavaScript** yang mengintegrasikan pemesanan tiket film (pemilihan jadwal studio & peta kursi real-time), pemesanan makanan/minuman **XXI Foodies** (*self pick-up*), pembayaran online **Midtrans Snap + Webhook**, e-ticket QR dengan check-in kamera petugas, sistem ulasan penonton terverifikasi, serta dashboard manajemen admin modular.

---

## Fitur-Fitur Utama

### Sisi Pengguna
- **Beranda SSR & Katalog Film:** Spotlight film unggulan, banner promo, pencarian live, filter *Sedang Tayang / Segera Tayang*, trailer YouTube modal, serta badge rating penonton.
- **Pemesanan Tiket & Peta Kursi Atomic:** Pilih kota, bioskop, tanggal, studio/jam tayang, dan hingga 8 kursi dari peta 72 kursi dengan penguncian sementara 15 menit (anti *double booking*), dukungan **Pre-Sale**, serta harga dinamis Senin–Minggu.
- **XXI Foodies (Self Pick-Up):** Pilih lokasi café, jelajahi menu per kategori, catatan per item, keranjang lintas café, validasi jam operasional WIB, dan pilih jam pengambilan.
- **Pembayaran Online & Promo:** Integrasi **Midtrans Snap** (QRIS, BCA VA, Mandiri), verifikasi webhook SHA-512, kode voucher/promo, tombol *Lanjutkan Pembayaran* untuk pesanan tertunda, serta E-Ticket QR + email konfirmasi otomatis.
- **Akun & Keamanan:** Registrasi verifikasi OTP 6-digit email, **Login OTP 2FA + opsi Ingat Perangkat 30 Hari** (cookie `HttpOnly` berbasis tabel `trusted_devices`), Login Google OAuth 2.0, Lupa Password OTP, serta halaman Profil (**Ubah Nama Profil** yang otomatis memperbarui ulasan lama & invoice, ganti password, dan hapus akun aman).
- **Ulasan Penonton Terverifikasi:** Khusus penonton yang sudah membeli tiket lunas & check-in; mendukung edit/hapus ulasan sendiri, penanda *spoiler* (blur + toggle), urutan (*Terbaru / Paling Membantu / Rating*), filter bintang, pagination, upvote/downvote, dan laporan moderasi.

### Sisi Admin (`/admin/`)
- **Dashboard & Laporan Keuangan Terpisah:** Statistik pendapatan + grafik 7 hari, filter rentang tanggal/status/pencarian, pemisahan pendapatan **Tiket Film vs Foodies**, Cetak Laporan, dan Export CSV.
- **Scan QR Check-In Live:** Pemindai QR kamera langsung (serta fallback foto kamera HP & input manual) dengan validasi jendela waktu **H-60 menit hingga film selesai**, cek atomik anti double check-in, dan notifikasi audio.
- **Manajemen Konten Lengkap:** CRUD Film (auto-sync status dari jadwal tayang), Jadwal Tayang rentang tanggal + **cek bentrok durasi studio (+15 menit jeda)** + status warna `Tayang`/`Selesai` + proteksi hapus jadwal/film ber-tiket lunas, Makanan & Kategori, Kota/Bioskop/Harga Tiket, Banner Promo, Kode Promo, Moderasi Ulasan, dan Manajemen Pengguna.

---

## Struktur Proyek
```text
├── home.php              # Beranda SSR (rute / dan /home.html via .htaccess)
├── film.html             # Katalog daftar film (grid/list, filter genre & sort)
├── film-detail.php       # Detail film, trailer modal, rating & ulasan terverifikasi
├── bioskop.html          # Daftar lokasi bioskop & jam operasional WIB
├── cinema.php            # Jadwal tayang per bioskop & sisa kursi live
├── ticket.php            # Pemilihan jadwal & peta 72 kursi studio
├── mfood.html            # Pilih lokasi XXI Foodies & Café
├── foodies/cafe.html     # Menu XXI Foodies & keranjang (/foodies/{id})
├── payment.html          # Ringkasan pembayaran, kode promo & Midtrans Snap
├── orders.html           # Riwayat pesanan, lanjutkan bayar, e-ticket & pintas ulasan
├── cek-tiket.php         # Verifikasi publik QR & check-in mode petugas admin
├── login.html            # Login, Registrasi OTP, Lupa Password & Google OAuth
├── profil.html           # Pengaturan profil (ubah nama sinkron ulasan, ganti password, hapus akun)
├── admin/                # Panel admin modular (index.php, actions.php + 11 tab)
├── api/                  # REST API & helper (auth, films, midtrans, orders, reviews)
├── css/ & js/ & fonts/   # Asset lokal 100% self-hosted (Bootstrap, Icons, 5 WOFF2)
├── db/schema.sql         # Skema 16 tabel & data awal database MySQL (termasuk contoh film/jadwal)
└── router.php & run.bat  # Launcher pengembangan lokal 1-klik (Windows/XAMPP)
```

---

## Cara Menjalankan Website (Setup Lokal)

### Prasyarat
- **PHP 8.2+** (disarankan XAMPP) dengan ekstensi `pdo_mysql`, `curl`, `fileinfo`, `mbstring`, `openssl`
- **MySQL / MariaDB**

### Langkah Instalasi
1. **Clone repositori**
   ```bash
   git clone https://github.com/woozdom/nontonxxi-cinema-web.git
   cd nontonxxi-cinema-web
   ```
2. **Buat database & import skema**
   - Nyalakan **MySQL** di XAMPP Control Panel.
   - Buka phpMyAdmin (`http://localhost/phpmyadmin`), buat database bernama `surabaya_xxi`, lalu import file `db/schema.sql`.
3. **Siapkan file konfigurasi**
   - Salin `api/config.example.php` menjadi `api/config.php`.
   - Sesuaikan kredensial `db`, `admin_password`, serta (opsional) kunci `midtrans`, `google`, dan `smtp` di `api/config.php`.
4. **Jalankan server lokal**
   - **Cara cepat (Windows/XAMPP):** klik dua kali `run.bat` (atau jalankan `php -S localhost:8080 router.php`), lalu buka [http://localhost:8080](http://localhost:8080).
   - **Cara Apache (`htdocs`):** letakkan folder proyek di `C:\xampp\htdocs\nontonxxi-cinema-web` (pastikan `mod_rewrite` aktif untuk `.htaccess`).

---

## Screenshot Tampilan Website
> Letakkan file gambar screenshot di folder `docs/screenshots/` dengan nama di bawah ini agar langsung tampil otomatis di GitHub:

| Halaman | Preview |
| :--- | :--- |
| **Beranda (Desktop & Mobile)** | `<img width="621" height="874" alt="image" src="https://github.com/user-attachments/assets/d8e61485-3681-45b6-ac74-3f80589eec73" />` |
| **Detail Film & Ulasan Terverifikasi** | `<img width="782" height="915" alt="image" src="https://github.com/user-attachments/assets/bca034dd-e14d-4dd1-a2a1-b30787b0fa5a" />` |
| **Pilih Jadwal & Kursi Studio** | `<img width="989" height="871" alt="image" src="https://github.com/user-attachments/assets/0619d92c-8882-4bf5-aed4-618828fdfeec" />` |
| **XXI Foodies & Keranjang** | `<img width="1066" height="921" alt="image" src="https://github.com/user-attachments/assets/346e2de7-e197-42f5-afe4-ef9c7fdc47ae" />` |
| **Pembayaran Midtrans & E-Ticket QR** | `<img width="991" height="917" alt="image" src="https://github.com/user-attachments/assets/583ff480-00b3-4d4a-9d38-4b258f8afbc9" />) <img width="660" height="812" alt="image" src="https://github.com/user-attachments/assets/2f792863-808c-48ff-b740-2d3866166ad6" />` |
| **Dashboard Admin & Scan QR Check-In** | `<img width="522" height="249" alt="Picture1" src="https://github.com/user-attachments/assets/47baabdc-c9bf-423e-a156-f028327fcb89" /> <img width="1919" height="910" alt="image" src="https://github.com/user-attachments/assets/2b7be2cf-40b3-40bb-a2fc-7fd4bd8643d0" />` |
