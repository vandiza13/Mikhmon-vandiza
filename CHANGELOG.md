# Changelog

## 0.9.0, 21 Desember 2026

- Generate voucher sampai 5.000 sekali buat dengan transaksi database.
- Sinkronisasi RouterOS memakai satu koneksi untuk satu batch, antrean retry, dan status per voucher.
- Profil dan voucher menyimpan masa aktif numerik, dikirim sebagai session timeout dan limit uptime RouterOS.
- Mode API SSL 8729 tampil di antarmuka, verifikasi TLS aktif secara bawaan.
- Uji koneksi router membaca versi RouterOS dan identity.
- Order pembayaran tercatat, pembayaran manual admin idempotent, adapter Tripay dan Duitku, webhook bertanda tangan.
- Lupa kata sandi memakai token hash 30 menit sekali pakai dan email outbox.
- Permintaan Plus Remote tercatat dengan status provisioning dan freeze.
- Ganti kata sandi akun, health check, readiness check, worker email dan sinkronisasi.
- Backup konsisten VACUUM INTO, manifest checksum, verifikasi integrity, restore ke folder kosong, retensi.
- Docker PHP 8.4 non root, read only, worker terpisah, healthcheck, CI, benchmark, mock RouterOS.
- Harga tetap Standar Rp10.000 dan Plus Remote Rp15.000 per bulan, trial 7 hari.

Belum production publik sebelum router MikroTik nyata, login.html router nyata, kredensial pembayaran, SMTP, hub VPN Plus Remote, domain, dan server produksi terbukti.
