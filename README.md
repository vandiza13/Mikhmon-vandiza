# Mikhmon Online Vandiza

Aplikasi Mikhmon berbasis web untuk operator RT RW Net dan usaha hotspot.
Setiap pelanggan mendaftar sendiri, mendapat akses sendiri, dan datanya
disimpan pada database SQLite terpisah per pelanggan.

Harga: Standar Rp10.000 per bulan dan Plus Remote Rp15.000 per bulan.
Masa coba gratis 7 hari saat pendaftaran.

## Fitur

1. Pendaftaran, login, lupa kata sandi, ganti kata sandi, dan panel admin Vandiza.
2. Langganan kedaluwarsa mengunci aplikasi, data pelanggan tetap aman.
3. Order pembayaran tercatat, konfirmasi manual admin, adapter Tripay dan Duitku.
4. Router MikroTik lewat API 8728 atau API SSL 8729, mode simulasi terbuka.
5. Generate sampai 5.000 voucher sekali buat, sinkronisasi satu koneksi RouterOS,
   antrean retry, dan status sinkronisasi per voucher.
6. Profil user dengan masa aktif numerik, user hotspot, laporan penjualan.
7. Enam tema voucher cetak dan enam tema login hotspot dengan login.html PAP dan CHAP.
8. VPN tenant terisolasi, WireGuard RouterOS 7 dan OpenVPN RouterOS 6.
   Standar untuk API router, Plus Remote menambah owner Winbox.
9. Tema terang dan gelap, health check, readiness check, worker, audit log.
10. Backup konsisten, manifest checksum, verifikasi, dan restore ke folder kosong.

## Menjalankan dengan Docker

Salin contoh konfigurasi lalu isi nilai asli pada berkas .env.
Jangan pernah membagikan atau mengunggah berkas .env berisi nilai asli.

    cp .env.example .env
    MIKHMON_VPN_ENABLED=1 ./scripts/deploy.sh

Aplikasi berjalan pada http://127.0.0.1:8323 di mesin yang sama.
Untuk akses publik, letakkan di belakang reverse proxy HTTPS dan arahkan
hanya port proxy yang terbuka ke internet. Atur MIKHMON_BASE_URL ke domain
final dan MIKHMON_TRUST_PROXY=1 hanya bila reverse proxy tepercaya.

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

Baca docs/production-runbook.md sebelum publik. Pembayaran online butuh
kredensial merchant, reset email butuh SMTP, hub VPN butuh host dan endpoint publik,
dan router nyata butuh uji perangkat. Jangan klaim production publik
sebelum semua gerbang itu terbukti.
