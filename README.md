# Mikhmon Online Vandiza

Aplikasi Mikhmon berbasis web untuk operator RT RW Net dan usaha hotspot.
Setiap pelanggan mendaftar sendiri, mendapat akses sendiri, dan datanya
disimpan pada database SQLite terpisah per pelanggan.

Harga yang disiapkan: Standar Rp10.000 per bulan dan Plus Remote
Rp15.000 per bulan. Masa coba gratis 7 hari saat pendaftaran.

## Fitur

1. Pendaftaran, login, dan panel admin Vandiza untuk mengelola pelanggan
   dan masa langganan. Langganan kedaluwarsa mengunci akses aplikasi,
   data pelanggan tetap aman.
2. Router MikroTik lewat API port 8728, plus mode simulasi yang dinyatakan
   terbuka untuk mencoba tanpa router nyata.
3. Profil user, user hotspot, pembuatan voucher massal, daftar voucher,
   penandaan terjual, dan laporan penjualan per profil dan per hari.
4. Enam tema voucher cetak dan enam tema halaman login hotspot, bisa
   dipilih pelanggan. Berkas login.html hasil unduhan siap dipasang pada
   folder hotspot router.
5. Tema terang dan gelap menyeluruh dengan tombol ikon bulan dan matahari.
   Pilihan tersimpan di peramban pelanggan.
6. Kata sandi akun terhash, kata sandi API router terenkripsi, sesi aman,
   pembatasan percobaan login, perlindungan CSRF, dan isolasi data antar
   pelanggan karena database terpisah.

## Menjalankan dengan Docker

Salin contoh konfigurasi lalu isi nilai asli pada berkas .env.
Jangan pernah membagikan atau mengunggah berkas .env berisi nilai asli.

Perintah:

    cp .env.example .env
    docker compose up -d --build

Aplikasi berjalan pada http://127.0.0.1:8323 di mesin yang sama.
Untuk akses publik, letakkan di belakang reverse proxy HTTPS milik Anda
dan arahkan hanya port proxy yang terbuka ke internet.

Akun admin dibuat otomatis dari MIKHMON_ADMIN_EMAIL dan
MIKHMON_ADMIN_PASSWORD saat pertama kali aplikasi diakses. Setelah akun
admin terbentuk, nilai kata sandi pada environment tidak lagi mengubah
kata sandi yang tersimpan.

## Menjalankan tanpa Docker

Butuh PHP 8.2 ke atas dengan ekstensi pdo_sqlite dan openssl.
Arahkan document root web server ke folder public.
Folder storage harus bisa ditulis oleh proses PHP dan tidak boleh
bisa diakses dari web.

## Test

    php tests/run.php

Test memeriksa isolasi tenant, penguncian langganan, tema voucher dan
login hotspot, enkripsi kata sandi router, mode simulasi, dan restore
backup. Koneksi ke MikroTik nyata tidak diuji oleh test otomatis dan
wajib diuji pada router milik sendiri sebelum dijual ke pelanggan.

## Backup dan restore

    php scripts/backup.php

Perintah itu menyalin database pusat dan semua database tenant beserta
manifest checksum. Simpan salinan backup di luar server aplikasi.

Restore dilakukan dengan menghentikan aplikasi, menyalin berkas .sqlite
dari folder backup ke folder storage dengan struktur yang sama, lalu
menjalankan aplikasi dan memeriksa login satu pelanggan.

## Catatan keamanan produksi

1. Wajib HTTPS. Cookie sesi menjadi secure otomatis saat HTTPS aktif.
2. API MikroTik jangan dibuka ke internet umum. Gunakan API SSL port 8729
   atau VPN, dan batasi alamat sumber yang boleh mengakses port API.
   Aplikasi menolak alamat router lokal dan privat demi mencegah
   pemindaian jaringan internal dari sisi server.
   Berkas login.html mendukung HTTP PAP dan HTTP CHAP. Pastikan berkas
   md5.js bawaan folder hotspot tetap ada di router untuk mode CHAP.
3. Ganti kata sandi admin awal dan simpan MIKHMON_APP_KEY dengan aman.
   Kunci itu dipakai mengenkripsi kata sandi API router pelanggan.
4. Backup terjadwal ke luar server dan uji restore secara berkala.
5. Pembayaran langganan saat ini dicatat manual oleh admin Vandiza dari
   panel admin. Gerbang pembayaran otomatis belum termasuk.
