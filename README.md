# Mikhmon Online Vandiza

Aplikasi Mikhmon berbasis web untuk operator RT RW Net dan usaha hotspot.
Setiap pelanggan mendaftar sendiri, mendapat akses sendiri, dan datanya
disimpan pada database SQLite terpisah per pelanggan.

Harga: Standar Rp10.000 per bulan dan Plus Remote Rp15.000 per bulan.
Masa coba gratis full 1 bulan (30 hari) untuk satu router, mulai sesudah email
pendaftaran terverifikasi.
Alamat produksi yang disiapkan adalah https://mikhmon.vandiza.com dengan
endpoint VPN vpn.mikhmon.vandiza.com. Host yang disiapkan adalah
Vandiza-server-02 dengan isolasi proyek, jaringan, volume, environment,
dan batas sumber daya sendiri. Mikhmon tidak dipasang pada
Vandiza-server-01 produksi Velonix dan tidak berbagi database, volume,
secret, atau jaringan container dengan layanan lain di server-02.
Belum ada yang dideploy dari working tree ini.

## Fitur

1. Pendaftaran dengan verifikasi email, login, lupa kata sandi, ganti kata
   sandi, dan panel admin Vandiza. Akun yang emailnya belum terverifikasi
   hanya bisa membuka halaman verifikasi, akun, dan bantuan. Trial penuh,
   router nyata, VPN, dan pembayaran terkunci sampai email terverifikasi,
   dan masa coba gratis full 1 bulan (30 hari) mulai pada hari verifikasi. Token verifikasi
   berlaku 24 jam dan token reset berlaku 30 menit, keduanya hanya
   disimpan sebagai hash, sekali pakai, dan tautannya memakai fragment
   URL agar tidak tercatat pada access log. Ganti atau reset kata sandi
   mengeluarkan semua sesi lain. Login Google authorization code
   dengan PKCE, state, nonce, dan verifikasi ID token sudah disiapkan,
   tetapi nonaktif aman sampai OAuth client Google dibuat Bagus dan
   client ID serta client secret dipasang hanya pada environment
   server. Akun baru Google terverifikasi mulai trial, akun lama
   hanya ditautkan bila email sama persis, login kata sandi tetap
   cadangan, dan admin Google tetap wajib TOTP. Langkah kredensial
   ada di docs/login-google.md.
2. Langganan kedaluwarsa mengunci aplikasi, data pelanggan tetap aman.
3. Pembayaran satu QRIS statis ShopeePay Merchant untuk semua order. Total
   transfer adalah harga paket ditambah kode unik Rp1 sampai Rp999 yang unik
   di order terbuka dan karantina 14 hari sesudah order tertutup. Pelanggan
   wajib isi nama pembayar dan unggah bukti. Admin mencocokkan nominal
   persis, nama, waktu, dan bukti terhadap riwayat merchant lalu memasukkan
   ID transaksi merchant yang tidak bisa dipakai ulang. Bukti yang sama
   tidak bisa dipakai order lain, nominal tidak cocok masuk pemeriksaan
   manual, aktivasi idempotent dan teraudit, verifikasi pukul 08.00 sampai
   21.00 WIB. Order berlaku 24 jam.
4. Router MikroTik lewat API 8728 atau API SSL 8729, mode simulasi terbuka.
5. Generate sampai 5.000 voucher sekali buat, sinkronisasi satu koneksi RouterOS,
   antrean retry, dan status sinkronisasi per voucher.
6. Profil user dengan masa aktif numerik, user hotspot, laporan penjualan.
7. Enam tema voucher cetak dan enam tema login hotspot dengan login.html PAP dan CHAP.
8. VPN tenant terisolasi untuk API router. Plus Remote menambah owner
   Winbox. Jalur router yang belum lulus uji fisik tidak dijanjikan pada
   halaman publik.
9. Tema terang dan gelap, health check, readiness check, worker, audit log.
10. Backup konsisten, manifest checksum, verifikasi, dan restore ke folder kosong.

Halaman publik yang disiapkan adalah halaman utama, /panduan,
/syarat-layanan, /privasi, /refund, dan /kontak. Copy pelanggan tidak
menyebut merchant di balik QR, tidak menjanjikan bantuan 24 jam atau tim
besar, dan menulis jam layanan 08.00 sampai 21.00 WIB. Satu akun satu
router, Standar mendapat VPN router untuk API, Plus Remote menambah
satu akses owner Winbox dan API router sendiri.

## Menjalankan dengan Docker

Salin contoh konfigurasi lalu isi nilai asli pada berkas .env di folder
proyek Mikhmon yang terisolasi di Vandiza-server-02. Jangan pernah
membagikan atau mengunggah berkas .env berisi nilai
asli. Contoh .env sudah memakai mikhmon.vandiza.com,
vpn.mikhmon.vandiza.com, dan image tag 0.14.1.

    cp .env.example .env
    chmod 600 .env
    ./scripts/deploy.sh

Aplikasi berjalan pada http://127.0.0.1:8323 di mesin yang sama. Akses publik
memakai Caddy dari deploy/Caddyfile.example sebagai reverse proxy HTTPS.
Hanya TCP 80, TCP 443, dan UDP 51820 yang dibuka untuk layanan publik,
ditambah SSH terbatas. TCP 1195 hanya dibuka sesudah jalur OpenVPN lulus uji
fisik dan diizinkan Bagus. Urutan lengkap preflight server-02, DNS, firewall, SMTP,
backup keluar server, restore drill, dan monitoring ada di
docs/production-runbook.md.

Akun admin dibuat otomatis dari MIKHMON_ADMIN_EMAIL dan
MIKHMON_ADMIN_PASSWORD saat pertama kali aplikasi diakses. Admin hanya
satu, mengganti email admin pada environment menonaktifkan admin lama,
menghapus TOTP dan recovery codes lama dan akun tujuan, dan mencabut
sesinya. Mengganti kata sandi untuk email yang sama mempertahankan
TOTP tetapi sesi lama tetap gugur. Faktor kedua admin adalah TOTP di
aplikasi, keputusan Bagus 27 Desember 2026. Mode normal
MIKHMON_ADMIN_ACCESS_MODE=totp, kata sandi benar hanya membuka aktivasi
atau verifikasi TOTP dan panel baru terbuka sesudah kode terbukti.
Aktivasi membuat 10 recovery codes sekali tampil, recovery yang dipakai
mewajibkan aktivasi TOTP baru, dan regenerasi recovery meminta kata
sandi segar plus kode TOTP segar. Mode off hanya darurat dari
environment server, mode lain ditolak deploy dan menutup panel. Aksi
sensitif panel admin meminta konfirmasi kata sandi, rotasi god VPN
meminta kata sandi segar, kode TOTP segar pada mode totp, dan
persetujuan eksplisit dengan sidik kunci lama dan baru pada audit.
Reset TOTP darurat hanya lewat CLI lokal
scripts/admin_totp_reset.php oleh Bagus atau operator berwenang.
Login Google admin berhenti pada sesi terbatas TOTP yang sama,
penautan Google admin hanya dari sesi penuh sesudah TOTP, dan rotasi
admin lewat environment menghapus tautan Google terkait.
Di belakang Caddy, alamat IP klien dan
skema HTTPS hanya dipercaya dari proxy eksplisit pada
MIKHMON_TRUSTED_PROXIES, alamat host sendiri pada MIKHMON_OWN_IPS
ditolak sebagai tujuan router dan wajib diisi pada production, dan
endpoint mahal dibatasi laju per akun dan
per IP. Rincian dan prosedur rotasi ada di docs/production-runbook.md.

Berkas QRIS statis merchant dipasang hanya di server pada jalur
MIKHMON_QRIS_STATIC_IMAGE, bawaannya storage/payment_qr/qris-statis.png di
volume storage agar ikut backup. Berkas itu di luar folder publik dan tidak
pernah masuk repo. Nama penerima yang ditampilkan ke pelanggan diatur lewat
MIKHMON_QRIS_MERCHANT_NAME dan wajib dibuktikan dari uji transaksi nyata.
Panel admin menampilkan status QR statis terpasang atau belum.

## Legal, retensi, dan hapus data

Panduan, syarat, privasi, refund, dan kontak selaras dengan QRIS statis
kode unik, verifikasi email sebelum trial, jam layanan 08.00 sampai
21.00 WIB, satu akun satu router, dan batas VPN per paket. Salah
nominal, bayar dua kali, dan bayar order kedaluwarsa masuk pemeriksaan
manual, pelanggan diminta tidak menambah kekurangan dan tidak membayar
lagi sebelum hasil pemeriksaan dikabari.

Retensi yang sudah berjalan di kode: isi outbox bertoken dihapus
sesudah terkirim, kedaluwarsa, terpakai, atau digugurkan, metadata
pengiriman tetap ada, hash token dibuang sehari sesudah kedaluwarsa
atau terpakai, catatan percobaan masuk dan rate limit dibuang sesudah
7 hari, backup lokal bergulir 14 hari dengan minimum 3 salinan.
Bukti pembayaran, hash bukti, ID transaksi merchant, catatan order,
metadata outbox, dan audit log belum punya pembersihan otomatis,
semuanya masih disimpan untuk verifikasi, pembukuan, anti pakai ulang,
dan sengketa. Masa simpan akhir kategori itu, retensi backup luar
server, dan jadwal hapus akun tidak aktif masih keputusan Bagus,
rincian dan usulan pemeriksaannya ada di docs/production-runbook.md.
Jangan menjanjikan angka retensi akhir ke pelanggan sebelum Bagus
menguncinya dan pembersihannya terbukti.

Belum ada tombol hapus akun mandiri dan belum ada aksi hapus akun di
panel admin. Permintaan hapus akun lewat email akun ditangani manual
mengikuti SOP di runbook: verifikasi kepemilikan, tutup akses dan VPN,
hapus data operasional layanan aktif, simpan catatan pembayaran dan
audit yang masih dibutuhkan, lalu salinan backup terhapus mengikuti
retensi. Fitur hapus mandiri atau panel admin adalah pekerjaan
terpisah yang butuh keputusan Bagus sebelum dijanjikan.

## Test

    php tests/run.php
    php scripts/benchmark.php 5000
    php tests/mock_routeros.php 18728 /tmp/mock-stats.json
    php tests/routeros_mock.php 5000
    MIKHMON_JOURNEY_CENTRAL_DB=/path/staging/central.sqlite python3 tests/http_journey.py http://127.0.0.1:8323

Test perjalanan HTTP mengambil token verifikasi dan reset dari outbox
dummy pada database pusat staging, bukan dari backdoor aplikasi. Pakai
staging dengan SMTP dummy atau worker email dimatikan agar isi outbox
bertoken belum terhapus sesudah terkirim.
    cd agent && go vet ./... && go test ./...
    python3 tests/vpn-lab/run.py

Mock RouterOS membuktikan protokol dan satu login untuk batch besar.
Koneksi MikroTik nyata dan pemasangan login.html pada router nyata tetap
wajib diuji pada router milik Bagus sebelum penjualan publik.

## Backup dan restore

    php scripts/backup.php
    php scripts/restore.php --verify storage/backup-YYYYMMDD-HHMMSS
    php scripts/restore.php storage/backup-YYYYMMDD-HHMMSS /path/storage-baru

Simpan salinan backup di luar server aplikasi dan uji restore berkala.

## Catatan production

Baca docs/production-runbook.md sebelum publik. Host yang disiapkan
Vandiza-server-02 dengan isolasi penuh dari layanan lain di host itu
dan dari Velonix di server-01, belum dideploy. Penyedia SMTP belum
dipilih, merchant pembayaran dan router nyata butuh uji nyata, backup
keluar server dan monitoring butuh bukti, retensi akhir bukti, audit,
metadata outbox, dan backup luar server belum dikunci Bagus. Jangan
klaim produksi publik sebelum semua gerbang itu terbukti dan Bagus
mengunci keputusan tayang.

## Backup, rollback, monitoring

Gerbang backup lokal manifest v2, restore tersanitasi, tahan antrean,
deploy gagal tertutup dengan rollback otomatis, wrapper enkripsi age
dry-run, timer template, dan checker monitoring ada di
docs/backup-restore-rollback-monitoring.md. Tujuan luar server, kunci,
kanal alert, RPO, dan RTO masih menunggu keputusan Bagus.
