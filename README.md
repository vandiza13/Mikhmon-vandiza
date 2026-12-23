# Mikhmon Online Vandiza

Aplikasi Mikhmon berbasis web untuk operator RT RW Net dan usaha hotspot.
Setiap pelanggan mendaftar sendiri, mendapat akses sendiri, dan datanya
disimpan pada database SQLite terpisah per pelanggan.

Harga: Standar Rp10.000 per bulan dan Plus Remote Rp15.000 per bulan.
Masa coba gratis 7 hari untuk satu router saat pendaftaran.
Alamat produksi yang disiapkan adalah https://mikhmon.vandiza.com dengan
endpoint VPN vpn.mikhmon.vandiza.com pada host khusus terpisah dari Velonix.

## Fitur

1. Pendaftaran, login, lupa kata sandi, ganti kata sandi, dan panel admin Vandiza.
2. Langganan kedaluwarsa mengunci aplikasi, data pelanggan tetap aman.
3. Order pembayaran QRIS dinamis manual tercatat, QR berlaku 20 menit, bukti
   bayar wajib, verifikasi admin idempotent pada pukul 08.00 sampai 21.00 WIB.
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
/syarat-layanan, /privasi, /refund, dan /kontak.

## Menjalankan dengan Docker

Salin contoh konfigurasi lalu isi nilai asli pada berkas .env di host khusus
Mikhmon. Jangan pernah membagikan atau mengunggah berkas .env berisi nilai
asli. Contoh .env sudah memakai mikhmon.vandiza.com,
vpn.mikhmon.vandiza.com, dan image tag 0.13.0.

    cp .env.example .env
    chmod 600 .env
    ./scripts/deploy.sh

Aplikasi berjalan pada http://127.0.0.1:8323 di mesin yang sama. Akses publik
memakai Caddy dari deploy/Caddyfile.example sebagai reverse proxy HTTPS.
Hanya TCP 80, TCP 443, dan UDP 51820 yang dibuka untuk layanan publik,
ditambah SSH terbatas. TCP 1195 hanya dibuka sesudah jalur OpenVPN lulus uji
fisik dan diizinkan Bagus. Urutan lengkap host kosong, DNS, firewall, SMTP,
backup keluar server, restore drill, dan monitoring ada di
docs/production-runbook.md.

Akun admin dibuat otomatis dari MIKHMON_ADMIN_EMAIL dan
MIKHMON_ADMIN_PASSWORD saat pertama kali aplikasi diakses.

## Test

    php tests/run.php
    php scripts/benchmark.php 5000
    php tests/mock_routeros.php 18728 /tmp/mock-stats.json
    php tests/routeros_mock.php 5000
    python3 tests/http_journey.py http://127.0.0.1:8323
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

Baca docs/production-runbook.md sebelum publik. VPS khusus belum dibeli,
penyedia SMTP belum dipilih, merchant pembayaran dan router nyata butuh uji
nyata, backup keluar server dan monitoring butuh bukti. Jangan klaim
produksi publik sebelum semua gerbang itu terbukti dan Bagus mengunci
keputusan tayang.
