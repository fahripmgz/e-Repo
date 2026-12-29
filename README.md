# Repository Dokumen NYTGroup

Aplikasi web untuk menyimpan dokumen setiap department secara aman di server internal,
dengan pengaturan siapa yang boleh melihat dan mengunduh setiap dokumen.

- **Backend:** PHP 8.3 native (tanpa framework), REST API, PDO + MySQL 8
- **Frontend:** Vue 3 + Vite (SPA)
- **Server:** Docker Compose (nginx + php-fpm + mysql)

---

## Fitur tahap 1 (MVP)

| Fitur | Keterangan |
|---|---|
| Login | Session cookie (HttpOnly, SameSite=Strict), batas percobaan login gagal, timeout idle |
| Role | **Super Admin**, **Admin Department**, **User** |
| Department | CRUD department, batas upload khusus per department |
| User | CRUD user, reset password, aktif/nonaktif. Admin department hanya mengelola user di department-nya |
| Upload dokumen | Drag & drop, progres upload, validasi ukuran & tipe isi file |
| Visibilitas | **Private**, **Department**, **Dibagikan** (ke department/user tertentu), **Publik** |
| Izin | "Hanya lihat" atau "Lihat & unduh" |
| Daftar dokumen | Tab: Semua, Dokumen Saya, Department Saya, Dibagikan ke Saya, Publik + pencarian |
| Preview | PDF, JPG, PNG, TXT langsung di browser |
| Dashboard | Ringkasan jumlah & ukuran dokumen, aktivitas upload 30 hari, jenis file, isi tiap department ("lemari arsip"), dan dokumen terbaru — dihitung hanya dari dokumen yang boleh dilihat user |
| Sampah | Dokumen/folder yang dihapus masuk Sampah dulu; bisa dipulihkan ke lokasi asal atau dihapus permanen. Otomatis dihapus permanen setelah masa simpan (bawaan 30 hari, diatur Super Admin) |
| Email | Notifikasi otomatis ke penerima saat dokumen dibagikan, dan kirim dokumen sebagai lampiran email (butuh izin unduh) |
| Branding | Super Admin mengganti logo, ikon tab browser, nama aplikasi, dan nama perusahaan dari menu Pengaturan |
| Notifikasi & Inbox | Lonceng notifikasi dengan jumlah belum dibaca, dan halaman Inbox per user (dibagikan, dikirim lewat email, dipindah ke Sampah, dipulihkan) |
| Permintaan dokumen | Di Inbox: minta dokumen baru ke user atau department (semua anggota department bisa memproses), atau minta izin unduh untuk dokumen yang hanya bisa dilihat. Dipenuhi dengan membagikan dokumen asli (bisa dicabut kapan saja) |
| Warna & label folder | Klik kanan folder → Warna & label: 8 pilihan warna dan label singkat (mis. Penting, Rahasia) |
| Folder Dokumen | Pohon folder per department + **Folder Saya** (pribadi), breadcrumb, maks. 10 tingkat |
| Copy / Cut / Paste | Dokumen dan folder (folder disalin beserta isinya), lewat tombol, klik kanan, atau Ctrl/⌘ + C / X / V |
| Drag & drop | Seret dokumen/folder ke folder lain untuk memindah (tahan Ctrl / ⌥ Option untuk menyalin); seret file **atau folder** dari Finder/Explorer untuk upload |
| Antivirus | Setiap upload discan ClamAV sebelum disimpan; file bervirus ditolak dan Super Admin diberi tahu. Scan ulang terjadwal (bawaan 7 hari) mengarantina dokumen lama yang ternyata terinfeksi. Lihat bagian *Antivirus* |
| Pengaturan | Super admin mengatur batas ukuran upload global & tipe file yang diizinkan |

### Aturan hak akses

| Visibilitas | Siapa yang bisa melihat |
|---|---|
| Private | Pemilik saja |
| Department | Semua anggota department pemilik |
| Dibagikan | Department / user yang dipilih (izin per target: lihat atau lihat & unduh) |
| Publik | Semua user yang login |

Selalu punya akses penuh (lihat, unduh, ubah, hapus): **pemilik dokumen**, **Super Admin**,
dan **Admin Department** untuk dokumen milik department-nya.

Selain itu, user yang permintaannya dipenuhi mendapat akses per orang (lihat, atau lihat & unduh)
ke dokumen itu, apa pun visibilitasnya. Akses ini tampil di halaman detail dokumen dan bisa dicabut pengelolanya.

Semua aturan ini ada di satu file: `backend/src/Services/DocumentAccess.php`.

### Aturan folder

| Ruang | Siapa yang melihat folder | Buat folder | Ganti nama / pindah / hapus folder |
|---|---|---|---|
| Department | Semua anggota department (super admin: semua department) | Semua anggota | Pembuat folder, admin department, super admin |
| Folder Saya | Hanya pemilik | Pemilik | Pemilik |

- Folder hanya mengatur **letak**. Siapa yang boleh membuka dokumen tetap ditentukan visibilitas dokumen.
- **Pindah dokumen** butuh hak kelola dokumen. Ke Folder Saya hanya untuk dokumen milik sendiri; antar department hanya super admin.
- **Salin dokumen** butuh izin unduh (dokumen "hanya lihat" tidak bisa disalin). Salinan menjadi milik penyalin:
  visibilitas *Department* jika ditempel di folder department, *Private* jika di Folder Saya.
- **Pindah folder** hanya di dalam ruang yang sama; untuk ke ruang lain gunakan Salin.
- **Hapus folder** ikut menghapus subfolder & dokumen di dalamnya, dan ditolak jika ada dokumen yang tidak boleh Anda hapus.
- Dokumen di **Folder Saya** tidak ikut dikelola admin department (super admin tetap bisa).

### Shortcut di halaman Folder Dokumen

| Tombol | Fungsi |
|---|---|
| Ctrl/⌘ + C, X, V | Salin, potong, tempel |
| Ctrl/⌘ + A | Pilih semua |
| Ctrl/⌘ + klik, Shift + klik | Pilih beberapa item |
| F2 | Ganti nama |
| Delete (Windows) / ⌘ + ⌫ (Mac) | Hapus |
| Enter / klik ganda | Buka |
| Backspace | Naik satu folder |

### Batas ukuran upload (3 lapis)

1. **Batas server (hard limit):** `UPLOAD_HARD_LIMIT_MB` di `.env` (bawaan 500 MB).
   Nilai ini dikunci oleh `php.ini` (512M) dan nginx (`client_max_body_size 520m`).
2. **Batas global:** diatur Super Admin di menu *Pengaturan*.
3. **Batas per department:** diatur Super Admin di menu *Department*; jika diisi, menggantikan batas global.

> Ingin batas lebih dari 500 MB? Naikkan `upload_max_filesize`/`post_max_size` di `docker/php/php.ini`,
> `client_max_body_size` di `docker/nginx/default.conf`, lalu `UPLOAD_HARD_LIMIT_MB` di `.env`, kemudian build ulang.

---

## Menjalankan dengan Docker

Kebutuhan: Docker Engine + Docker Compose v2 di server (Linux) atau Docker Desktop (Windows/Mac).

```bash
# 1. Ambil kode dari GitLab
git clone <url-repo-gitlab> nyt-repository
cd nyt-repository

# 2. Buat file konfigurasi lalu ISI password database yang kuat
cp .env.example .env
nano .env

# 3. Build & jalankan
docker compose up -d --build

# 4. Lihat password super admin awal (jika ADMIN_PASSWORD dikosongkan)
docker compose logs php | grep -A1 "Super admin"
```

Buka `http://IP-SERVER:8080`, login sebagai `superadmin`, lalu **segera ganti password** di menu *Akun*.

Langkah awal yang disarankan setelah login:
1. *Department* → tambah department (HRD, FIN, dll.) dan atur batas upload bila perlu.
2. *User* → buat akun admin department dan user.
3. *Pengaturan* → atur batas upload global & tipe file yang diizinkan.

### Antivirus (ClamAV)

`docker compose up -d --build` ikut menyalakan dua container:

- **clamav**: ClamAV resmi (`clamav/clamav-debian:1.5`, multi-arsitektur: Intel/AMD dan Apple Silicon/ARM). Database virus diperbarui otomatis setiap hari oleh freshclam. Tidak dibuka ke luar server.
- **scheduler**: menjalankan `bin/av-scan.php --loop` tiap jam untuk scan ulang: dokumen lama yang belum pernah discan, dan dokumen bersih yang scan terakhirnya lebih lama dari jadwal (bawaan 7 hari). Dokumen yang ternyata terinfeksi langsung **dikarantina**: tidak bisa dibuka, diunduh, disalin, atau dikirim email oleh siapa pun, sampai Super Admin menghapusnya atau melepas karantina.

Catatan penting:

- **Start pertama** mengunduh database virus (~300 MB), butuh beberapa menit. Selama itu upload ditunda dengan pesan jelas (bisa diubah ke *Terima, scan nanti* di Pengaturan > Antivirus).
- **RAM:** ClamAV memakai ~1,2 GB untuk database virus. Konfigurasi `ConcurrentDatabaseReload no` mencegah lonjakan 2× saat update harian (scan tertahan sebentar). Untuk server 4 GB, tambahkan swap 2 GB; 8 GB lebih lega.
- **Cek berfungsi:** Pengaturan > Antivirus > **Uji pemindai** (memakai file uji EICAR yang aman).
- **Tanpa antivirus** (tidak disarankan): isi `CLAMAV_HOST=` (kosong) di `.env`, lalu `docker compose up -d --build`.

```bash
docker compose logs -f clamav       # status ClamAV & update database
docker compose logs -f scheduler    # hasil scan ulang terjadwal
docker compose exec php php bin/av-scan.php   # scan ulang sekarang (satu putaran)
```

### Perintah sehari-hari

```bash
docker compose ps                 # status container
docker compose logs -f php        # log aplikasi
docker compose up -d --build      # deploy ulang setelah git pull
docker compose down               # matikan (data tetap aman di volume)
```

### Backup (wajib dijadwalkan)

Data tersimpan di dua Docker volume: `db_data` (database) dan `doc_storage` (file dokumen).
Keduanya harus di-backup **bersamaan**.

```bash
# Database
docker compose exec db sh -c 'mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction "$MYSQL_DATABASE"' > backup-db-$(date +%F).sql

# File dokumen
docker run --rm -v nyt-repository_doc_storage:/data -v "$PWD":/backup alpine \
  tar czf /backup/backup-files-$(date +%F).tar.gz -C /data .
```

Simpan hasil backup di lokasi lain (NAS / server lain), bukan hanya di server yang sama.

---

## Email

Bawaan docker-compose menyertakan **Mailpit**: semua email dari aplikasi tertangkap dan bisa dilihat di
`http://localhost:8025` (tidak benar-benar terkirim). Cocok untuk uji coba.

Untuk mengirim sungguhan, ada dua cara:

1. **Dari aplikasi (disarankan):** menu **Pengaturan → Email → Atur di sini**. Isi host, port, enkripsi, username,
   password, dan alamat pengirim (ada isian cepat untuk Office 365, Google Workspace, Zoho, cPanel), lalu
   **Simpan** dan **Kirim email uji ke saya**. Password disimpan terenkripsi (libsodium) dan tidak pernah dikirim ke browser.
2. **Dari `.env`:** isi `MAIL_*`, pilih **Ikuti file .env server**, lalu `docker compose up -d`.

Kunci enkripsi diambil dari `APP_KEY` di `.env` (buat dengan `openssl rand -base64 32`). Jika kosong, kunci acak
dibuat otomatis di volume penyimpanan (`.app_key`). Jika kunci hilang, cukup isi ulang password SMTP.

- Notifikasi berbagi dikirim ke user aktif yang punya email; penerima lama tidak dikirimi ulang.
- Kirim dokumen lewat email: maks. 10 penerima, ukuran lampiran maks. `MAIL_MAX_ATTACHMENT_MB`,
  bisa dibatasi ke domain tertentu dengan `MAIL_ALLOWED_DOMAINS`. Semua pengiriman tercatat di tabel `email_logs`.
- Akun super admin harus punya alamat email untuk menerima email uji.

## Pengujian sebelum live

Rangkaian uji otomatis (177 uji: fungsional + keamanan + antivirus) ada di `tests/api_test.py`, hanya butuh Python 3:

```bash
BASE_URL=http://localhost:8765 ADMIN_USER=superadmin ADMIN_PASS='password-super-admin' \
AV_SCAN_CMD='docker compose exec -T php php bin/av-scan.php' \
python3 tests/api_test.py
```

`AV_SCAN_CMD` (opsional) dipakai untuk menguji karantina lewat scan ulang. Uji antivirus memakai file uji EICAR
yang disusun saat tes berjalan, jadi tidak ada file virus di repo.

Skrip membuat department & user uji, menguji semua modul, lalu menghapus datanya kembali.
Jalankan maksimal 2x per 15 menit dari IP yang sama (ada uji brute force yang memicu penguncian login).

## Development (mengubah tampilan Vue)

```bash
docker compose up -d          # backend tetap berjalan di port 8080
cd frontend
npm install
npm run dev                   # buka http://localhost:5173 (hot reload, /api diteruskan ke :8080)
```

Perubahan kode PHP memerlukan `docker compose up -d --build php` (opcache diset untuk production).

---

## Struktur folder

```
backend/
  public/index.php           Satu-satunya entry point PHP + daftar route API
  src/Core/                  Router, Request, Response, Database (PDO), Session
  src/Services/              Auth, DocumentAccess (aturan akses), FileStorage, FileTypes, UploadRules, Settings
  src/Controllers/           Auth, Document, Department, User, Setting
  database/migrations/       Skema SQL (diterapkan otomatis saat container start)
  bin/migrate.php            Runner migrasi + pembuatan super admin pertama
frontend/
  src/views/                 Halaman (login, dokumen, upload, detail, admin)
  src/components/            AccessEditor (pengaturan akses), Modal, dll.
  src/api.js                 Klien API (cookie + CSRF)
docker/
  php/                       Dockerfile, php.ini, konfigurasi php-fpm, entrypoint
  nginx/                     Konfigurasi nginx + header keamanan
  web/                       Dockerfile frontend (build Vue → nginx)
```

### Endpoint API

| Method | Path | Akses |
|---|---|---|
| POST | `/api/auth/login` · `/api/auth/logout` | publik · login |
| GET | `/api/auth/me` | publik |
| PUT | `/api/auth/password` | login |
| GET/POST | `/api/documents` | login |
| GET/PUT/DELETE | `/api/documents/{id}` | sesuai hak akses |
| GET | `/api/documents/{id}/download` · `/preview` | sesuai hak akses |
| GET | `/api/upload-rules` · `/api/directory` | login |
| PUT | `/api/documents/{id}/rename` | pengelola dokumen |
| POST | `/api/documents/{id}/email` | izin unduh |
| GET | `/api/trash` · POST `/api/trash/restore` · `/purge` · `/empty` | penghapus, admin department, super admin |
| POST | `/api/settings/test-email` · `/api/settings/branding` | super admin |
| GET | `/api/branding/logo` · `/api/branding/icon` | publik |
| GET | `/api/notifications` · `/unread-count` · POST `/read` · `/clear-read` · DELETE `/{id}` | login |
| GET/POST | `/api/requests?box=incoming\|outgoing&status=` · `/api/requests/summary` | login |
| POST | `/api/requests/{id}/fulfill` · `/reject` | penerima permintaan / pengelola dokumen |
| POST | `/api/requests/{id}/cancel` | peminta |
| DELETE | `/api/documents/{id}/grants/{user}` | pengelola dokumen |
| GET | `/api/dashboard` | login |
| GET | `/api/explorer?space=&department_id=&folder_id=` | login |
| GET/POST | `/api/folders` | login (sesuai ruang) |
| PUT/DELETE | `/api/folders/{id}` | pengelola folder |
| POST | `/api/clipboard/paste` | login (copy / move) |
| GET/POST/PUT/DELETE | `/api/users[/{id}]` | super admin, admin department |
| GET/POST/PUT/DELETE | `/api/departments[/{id}]` | super admin |
| GET/PUT | `/api/settings` | super admin |

---

## Keamanan yang sudah diterapkan

- **SQL injection:** semua query memakai prepared statement PDO (emulasi dimatikan).
- **Password:** `password_hash()` (bcrypt), rehash otomatis, minimal 8 karakter.
- **Brute force:** login dikunci 15 menit setelah 5 kali gagal per username / 20 kali per IP.
- **Rate limit nginx per IP:** API 30 req/detik (burst 60), login 10/menit (burst 20), upload 10/detik (burst 50).
- **Session:** cookie HttpOnly + SameSite=Strict, ID diganti saat login, user dibaca ulang dari DB di setiap request (nonaktifkan akun = langsung keluar).
- **Timeout sesi:** keluar otomatis bila tidak aktif (bawaan 120 menit) dan batas maksimal sejak login (bawaan 12 jam), diatur Super Admin di Pengaturan. Peringatan muncul 1 menit sebelumnya dengan tombol *Tetap masuk*; cek notifikasi otomatis tidak memperpanjang sesi.
- **CSRF:** semua request yang mengubah data wajib membawa header `X-CSRF-Token`.
- **Hak akses dicek di server** untuk setiap endpoint; dokumen yang tidak boleh dilihat dijawab 404 agar keberadaannya tidak bocor.
- **File upload:**
  - disimpan di luar web root dengan nama UUID acak, tanpa ekstensi;
  - tipe isi diperiksa dengan `finfo` (magic bytes), bukan dari ekstensi/browser;
  - ekstensi berbahaya tidak pernah bisa diizinkan (hanya daftar yang didukung sistem);
  - ukuran dicek di nginx, PHP, dan aplikasi;
  - hash SHA-256 disimpan untuk cek integritas;
  - discan antivirus ClamAV sebelum disimpan (termasuk isi arsip ZIP dan dokumen Office); dokumen yang terdeteksi kemudian lewat scan ulang dikarantina.
- **Download:** lewat PHP (cek izin) lalu dikirim nginx via `X-Accel-Redirect`; lokasi file `internal` tidak bisa dibuka langsung.
- **Header:** CSP, X-Content-Type-Options, X-Frame-Options, Referrer-Policy.
- **Database tidak dibuka** ke jaringan luar (hanya bisa diakses container PHP).

### Wajib dilakukan saat production

- [ ] Pasang **HTTPS** (reverse proxy / sertifikat internal), lalu set `SESSION_SECURE=true` di `.env`.
- [ ] Ganti semua password di `.env` dan password super admin awal.
- [ ] Jadwalkan **backup** database + file (lihat bagian Backup).
- [ ] Batasi akses port aplikasi hanya dari jaringan kantor (firewall).

> Catatan: izin **"Hanya lihat"** menyembunyikan tombol unduh dan menolak endpoint download,
> tetapi file yang bisa di-preview (PDF/gambar) secara teknis tetap bisa disimpan dari browser.
> Untuk dokumen yang benar-benar rahasia, gunakan visibilitas **Private** atau **Dibagikan** ke orang tertentu.

---

## Rencana tahap berikutnya

- **Tahap 2 (lanjutan):** audit log (siapa melihat/mengunduh/menghapus), kuota storage per department.
- **Tahap 3:** versioning dokumen, recycle bin, approval sebelum publish, notifikasi, login LDAP/Active Directory.
