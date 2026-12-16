-- Import lewat phpMyAdmin (tab Import) atau perintah: mysql -u root < db/schema.sql
CREATE DATABASE IF NOT EXISTS surabaya_xxi CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE surabaya_xxi;

CREATE TABLE IF NOT EXISTS cities (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(80) NOT NULL UNIQUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS cafes (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  city_id    INT UNSIGNED NOT NULL,
  name       VARCHAR(120) NOT NULL,
  address    VARCHAR(200) NOT NULL DEFAULT '',
  phone      VARCHAR(40) NOT NULL DEFAULT '',
  hours      VARCHAR(40) NOT NULL DEFAULT '12:00 - 23:00',
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_cafes_city FOREIGN KEY (city_id) REFERENCES cities(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS ticket_prices (
  id      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cafe_id INT UNSIGNED NOT NULL,
  label   VARCHAR(60) NOT NULL,               -- label kustom: Hari Biasa, Jum'at, Senin, Akhir Pekan, dll.
  price   INT UNSIGNED NOT NULL,              -- harga rupiah
  CONSTRAINT fk_ticket_cafe FOREIGN KEY (cafe_id) REFERENCES cafes(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS categories (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug       VARCHAR(60) NOT NULL UNIQUE,
  name       VARCHAR(60) NOT NULL UNIQUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS menu_items (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cafe_id     INT UNSIGNED NULL,              -- NULL = tampil di semua cafe
  section     VARCHAR(60) NOT NULL,
  name        VARCHAR(100) NOT NULL,
  price       INT UNSIGNED NOT NULL,          -- harga rupiah tanpa desimal
  description TEXT NOT NULL,
  image       VARCHAR(255) NOT NULL DEFAULT 'img/combo.jpg',
  is_active   TINYINT(1) NOT NULL DEFAULT 1,  -- 0 = disembunyikan dari daftar menu
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_menu_cafe FOREIGN KEY (cafe_id) REFERENCES cafes(id) ON DELETE RESTRICT,
  CONSTRAINT fk_menu_cat  FOREIGN KEY (section) REFERENCES categories(slug) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS banners (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  placement  ENUM('home','foodies') NOT NULL,
  title      VARCHAR(120) NOT NULL DEFAULT '',
  image      VARCHAR(255) NOT NULL,
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS orders (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id        INT UNSIGNED DEFAULT NULL,
  order_code     VARCHAR(40) NOT NULL UNIQUE,
  order_type     ENUM('food','ticket') NOT NULL DEFAULT 'food',
  schedule_id    INT UNSIGNED NULL,
  seats          VARCHAR(120) NOT NULL DEFAULT '',
  cafe_name      VARCHAR(120) NOT NULL,
  method         VARCHAR(60) NOT NULL,
  items_text     TEXT NOT NULL,
  total          INT UNSIGNED NOT NULL,
  payment_status ENUM('paid','pending') NOT NULL DEFAULT 'paid',
  expires_at     DATETIME DEFAULT NULL,
  snap_token     VARCHAR(120) DEFAULT NULL,
  redeemed_at    DATETIME DEFAULT NULL,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_orders_user (user_id),
  KEY idx_orders_sched (schedule_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS films (
  id           INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  title        VARCHAR(150) NOT NULL,
  genre        VARCHAR(100) NOT NULL,
  duration     INT NOT NULL,
  age_rating   VARCHAR(10) NOT NULL,
  format       VARCHAR(10) NOT NULL,
  synopsis     TEXT NOT NULL,
  poster       VARCHAR(255) NOT NULL,
  trailer_url  VARCHAR(255) DEFAULT NULL,
  release_date DATE NOT NULL,
  status       ENUM('now_playing','coming_soon','ended') NOT NULL,
  is_active    TINYINT(1) NOT NULL DEFAULT 1,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  actors       TEXT DEFAULT NULL,
  producer     VARCHAR(255) DEFAULT NULL,
  director     VARCHAR(255) DEFAULT NULL,
  writer       VARCHAR(255) DEFAULT NULL,
  production   VARCHAR(255) DEFAULT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS schedules (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  film_id    INT NOT NULL,
  cafe_id    INT UNSIGNED NOT NULL,
  studio     VARCHAR(40) NOT NULL DEFAULT 'Studio 1',
  show_date  DATE NOT NULL,
  show_time  TIME NOT NULL,
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_sched_lookup (film_id, cafe_id, show_date, is_active),
  CONSTRAINT fk_sched_film FOREIGN KEY (film_id) REFERENCES films(id) ON DELETE CASCADE,
  CONSTRAINT fk_sched_cafe FOREIGN KEY (cafe_id) REFERENCES cafes(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS film_reviews (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  film_id       INT NOT NULL,
  user_id       INT UNSIGNED DEFAULT NULL,
  author_name   VARCHAR(80) NOT NULL,
  rating        TINYINT UNSIGNED NOT NULL,
  comment       TEXT NOT NULL,
  is_spoiler    TINYINT(1) NOT NULL DEFAULT 0,
  upvotes       INT UNSIGNED NOT NULL DEFAULT 0,
  downvotes     INT UNSIGNED NOT NULL DEFAULT 0,
  report_count  INT UNSIGNED NOT NULL DEFAULT 0,
  report_reason VARCHAR(255) NOT NULL DEFAULT '',
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME DEFAULT NULL,
  KEY idx_reviews_film (film_id),
  UNIQUE KEY uq_reviews_film_user (film_id, user_id),
  CONSTRAINT fk_review_film FOREIGN KEY (film_id) REFERENCES films(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS review_votes (
  review_id  INT UNSIGNED NOT NULL,
  user_id    INT UNSIGNED NOT NULL,
  dir        ENUM('up','down') NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (review_id, user_id),
  CONSTRAINT fk_rv_vote_review FOREIGN KEY (review_id) REFERENCES film_reviews(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS review_reports (
  review_id  INT UNSIGNED NOT NULL,
  user_id    INT UNSIGNED NOT NULL,
  reason     VARCHAR(255) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (review_id, user_id),
  CONSTRAINT fk_rv_rep_review FOREIGN KEY (review_id) REFERENCES film_reviews(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS users (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name           VARCHAR(80) NOT NULL,
  email          VARCHAR(150) NOT NULL UNIQUE,
  password_hash  VARCHAR(255) DEFAULT NULL,
  google_id      VARCHAR(64) DEFAULT NULL,
  is_verified    TINYINT(1) NOT NULL DEFAULT 0,
  otp_code       VARCHAR(10) DEFAULT NULL,
  otp_expires_at DATETIME DEFAULT NULL,
  otp_attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  otp_sent_at    DATETIME DEFAULT NULL,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_users_google (google_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS login_attempts (
  k            VARCHAR(100) PRIMARY KEY,
  attempts     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  locked_until DATETIME DEFAULT NULL,
  updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS trusted_devices (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id    INT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  expires_at DATETIME NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_td_user (user_id),
  KEY idx_td_exp (expires_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS promos (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code           VARCHAR(30) NOT NULL UNIQUE,
  discount_type  ENUM('percent','fixed') NOT NULL DEFAULT 'percent',
  discount_value INT UNSIGNED NOT NULL,
  min_subtotal   INT UNSIGNED NOT NULL DEFAULT 0,
  max_discount   INT UNSIGNED NOT NULL DEFAULT 0,
  expires_at     DATE DEFAULT NULL,
  is_active      TINYINT(1) NOT NULL DEFAULT 1,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Data awal kota, cafe, harga tiket, kategori, menu, banner, film, dan jadwal contoh (hanya diisi bila tabel masih kosong).
INSERT INTO cities (name)
SELECT 'Surabaya' WHERE NOT EXISTS (SELECT 1 FROM cities);

INSERT INTO cafes (city_id, name, address, phone, hours)
SELECT c.id, seed.name, seed.address, seed.phone, seed.hours
FROM cities c
JOIN (
  SELECT 'Surabaya XXI' AS name, 'Jl. Ketintang' AS address, '(088) 973 827 754' AS phone, '12:00 - 23:00' AS hours
  UNION ALL SELECT 'Tunjungan Plaza XXI', 'Jl. Basuki Rahmat No. 8-12', '(031) 532 6621', '11:00 - 22:00'
) seed
WHERE c.name = 'Surabaya'
  AND NOT EXISTS (SELECT 1 FROM cafes);

INSERT INTO ticket_prices (cafe_id, label, price)
SELECT c.id, seed.label, seed.price
FROM cafes c
JOIN (
  SELECT 'Surabaya XXI' AS cname, 'Hari Biasa' AS label, 25000 AS price
  UNION ALL SELECT 'Surabaya XXI', 'Akhir Pekan', 20000
  UNION ALL SELECT 'Tunjungan Plaza XXI', 'Hari Biasa', 35000
  UNION ALL SELECT 'Tunjungan Plaza XXI', 'Jum''at', 40000
  UNION ALL SELECT 'Tunjungan Plaza XXI', 'Akhir Pekan', 50000
) seed ON c.name = seed.cname
WHERE NOT EXISTS (SELECT 1 FROM ticket_prices);

INSERT INTO categories (slug, name)
SELECT * FROM (
  SELECT 'promo' AS slug, 'Promo' AS name
  UNION ALL SELECT 'combo', 'Combo'
  UNION ALL SELECT 'popcorn', 'Popcorn'
  UNION ALL SELECT 'fritters', 'Fritters'
  UNION ALL SELECT 'minuman', 'Minuman'
) seed
WHERE NOT EXISTS (SELECT 1 FROM categories);

INSERT INTO menu_items (section, name, price, description)
SELECT * FROM (
  SELECT 'promo' AS s, 'Happy Combo' AS n, 40000 AS p, 'Nachos (M) / French Fries (M) / Mini Pangsit Goreng (M) / Mix Platter (S) / Original Chicago Sausage Extra French Fries + Soft Drink / XXI Java Tea (M)' AS d
  UNION ALL SELECT 'combo', 'Combo Caramel Duo', 55000, 'Popcorn Caramel (L) + 2 Soft Drink / XXI Java Tea (M) untuk menemani nonton berdua.'
  UNION ALL SELECT 'combo', 'Combo Salt & Fries', 48000, 'Popcorn Salt (M) + French Fries (M) + 1 Soft Drink / Mineral Water (M).'
) seed
WHERE NOT EXISTS (SELECT 1 FROM menu_items);

INSERT INTO banners (placement, title, image)
SELECT * FROM (
  SELECT 'home' AS p, 'Super delicious food menu' AS t, 'img/banner-1.jpg' AS i
  UNION ALL SELECT 'home', 'Great deal 10K off', 'img/banner-2.jpg'
  UNION ALL SELECT 'home', 'Special food menu', 'img/banner-3.jpg'
  UNION ALL SELECT 'foodies', 'Super delicious food menu', 'img/banner-1.jpg'
  UNION ALL SELECT 'foodies', 'Great deal 10K off', 'img/banner-2.jpg'
  UNION ALL SELECT 'foodies', 'Special food menu', 'img/banner-3.jpg'
) seed
WHERE NOT EXISTS (SELECT 1 FROM banners);

INSERT INTO films (title, genre, duration, age_rating, format, synopsis, poster, release_date, status, is_active, actors, producer, director, writer, production)
SELECT * FROM (
  SELECT 'Senja di Kota Pahlawan' AS title, 'Drama, Keluarga' AS genre, 110 AS duration, 'SU' AS age_rating, '2D' AS format,
         'Kisah hangat dua sahabat di Surabaya yang memperjuangkan mimpi membuka bioskop klasik bersama keluarga.' AS synopsis,
         'img/lobby.jpg' AS poster, CURDATE() AS release_date, 'now_playing' AS status, 1 AS is_active,
         'Raka Pratama, Nadia Putri, Dimas Saputra' AS actors, 'Kelompok 2 Prod.' AS producer, 'Bintang K.' AS director, 'Tim NontonXXI' AS writer, 'NontonXXI Pictures' AS production
  UNION ALL
  SELECT 'Ekspedisi Nusantara', 'Petualangan, Aksi', 125, 'R13', '2D',
         'Perjalanan menembus kepulauan Indonesia demi menemukan artefak maritim legendaris sebelum jatuh ke tangan yang salah.',
         'img/banner-1.jpg', DATE_ADD(CURDATE(), INTERVAL 2 DAY), 'coming_soon', 1,
         'Arya Mahendra, Sinta Dewi, Bagas Wicaksono', 'Kelompok 2 Prod.', 'Rafi Hidayat', 'Tim NontonXXI', 'NontonXXI Pictures'
) seed
WHERE NOT EXISTS (SELECT 1 FROM films);

INSERT INTO schedules (film_id, cafe_id, studio, show_date, show_time, is_active)
SELECT f.id, c.id, 'Studio 1', seed.sdate, seed.stime, 1
FROM films f
JOIN cafes c ON c.name = 'Surabaya XXI'
JOIN (
  SELECT 'Senja di Kota Pahlawan' AS title, CURDATE() AS sdate, '13:00:00' AS stime
  UNION ALL SELECT 'Senja di Kota Pahlawan', CURDATE(), '16:00:00'
  UNION ALL SELECT 'Senja di Kota Pahlawan', CURDATE(), '19:30:00'
  UNION ALL SELECT 'Senja di Kota Pahlawan', DATE_ADD(CURDATE(), INTERVAL 1 DAY), '13:00:00'
  UNION ALL SELECT 'Senja di Kota Pahlawan', DATE_ADD(CURDATE(), INTERVAL 1 DAY), '16:00:00'
  UNION ALL SELECT 'Ekspedisi Nusantara', DATE_ADD(CURDATE(), INTERVAL 2 DAY), '14:00:00'
  UNION ALL SELECT 'Ekspedisi Nusantara', DATE_ADD(CURDATE(), INTERVAL 2 DAY), '19:00:00'
) seed ON f.title = seed.title
WHERE NOT EXISTS (SELECT 1 FROM schedules);
