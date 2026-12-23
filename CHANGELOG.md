# Changelog

## 0.13.0, 21 Desember 2026

- Panel admin mempunyai Manajemen Pelanggan dengan kartu ringkasan yang bisa diklik jadi filter, Total, Trial, Berbayar aktif, Berakhir 7 hari, Kedaluwarsa, Menunggu verifikasi, dan Suspend.
- Trial dibedakan dari berbayar berdasarkan order lunas. Tabel pelanggan bisa dicari, difilter status dan paket, dipaginasi, dan urut masa aktif berakhir terdekat dengan tanggal daftar, mulai, berakhir, sisa hari, dan login terakhir.
- Halaman detail pelanggan memuat riwayat order pembayaran, riwayat perpanjangan dan perubahan langganan, router, VPN tenant, dan audit terakhir.
- Aksi admin baru, perpanjang hari bebas dengan catatan wajib, suspend dan aktifkan akun, ganti paket teraudit, kirim tautan reset kata sandi, dan tandai kedaluwarsa.
- Suspend menolak login, memutus sesi berjalan, dan membekukan VPN lewat rekonsiliasi. Pembayaran lunas tidak membuka suspend, admin harus mengaktifkan kembali.
- Deploy pack produksi disiapkan untuk mikhmon.vandiza.com dan vpn.mikhmon.vandiza.com. Contoh env dan compose memakai image tag 0.13.0, Caddyfile contoh HTTPS tersedia, dan runbook memuat DNS persis, firewall, urutan host kosong, checklist SMTP, backup keluar server, restore drill, serta monitoring dan alert.
- Halaman publik panduan mulai, syarat layanan, privasi, pengembalian dana, dan kontak ditambahkan. Landing dan daftar menulis masa coba 7 hari satu router, pembayaran QRIS 20 menit wajib bukti, serta verifikasi dan bantuan pukul 08.00 sampai 21.00 WIB tanpa menjanjikan jalur router yang belum terbukti fisik.

## 0.12.2, 21 Desember 2026

- Halaman Langganan pelanggan kini menyatakan kode pembayaran sedang disiapkan sebelum admin mengunggah QR, form bukti bayar hanya tampil sesudah kode pembayaran muncul.

## 0.12.1, 21 Desember 2026

- Copy pembayaran pelanggan disederhanakan, pembayaran berlaku 20 menit dan wajib kirim bukti bayar untuk verifikasi, tanpa menyebut merchant.

## 0.12.0, 21 Desember 2026

- Pembayaran manual memakai QRIS dinamis ShopeePay Merchant nomor Vandiza Tech, QR dibuat admin dan berlaku 20 menit.
- Satu order pending per akun paket durasi, upload bukti aman di luar folder publik, antrean verifikasi admin, approve idempotent, reject beralasan, kedaluwarsa, audit, dan notifikasi email.
- Duitku diarahkan ke QRIS SQ, bukan channel ShopeePay SP. AirPay dan Midtrans belum diaktifkan tanpa dokumentasi sandbox dan webhook resmi yang terverifikasi.

## 0.11.1, 21 Desember 2026

- Antarmuka operator dirapikan tanpa mengubah alur atau menghapus fitur, ikon menu, hierarki sidebar, kartu statistik, tabel, form, tombol, status, dan empty state lebih konsisten.
- Ponsel memakai header ringkas dan navigasi bawah berikon dengan area sentuh lebih lega, tabel tetap bisa digeser tanpa membuat halaman overflow.
- Bahasa tombol dan status dibuat lebih sederhana, aset CSS dan JavaScript memakai versi aplikasi agar pembaruan tidak tertahan cache.

## 0.11.0, 21 Desember 2026

- Arah operator dibetulkan setara Mikhmon asli lalu disempurnakan, menu Operasional, Hotspot, Laporan, Router, Akun.
- Dashboard live router, Hotspot Active disconnect, Host authorized bypass, Traffic interface dan user aktif.
- User Hotspot cari filter profil batch status pagination edit disable enable hapus massal.
- Profil User edit expired mode harga modal harga jual burst kuota lock server address pool MAC cookie.
- Generate voucher prefix panjang kode mode username password charset server comment batch, Batch Voucher cetak ulang sync ulang.
- Cetak QR asli, small, thermal 58mm, upload logo, template editor judul footer warna QR password reset preview.
- Laporan filter tanggal profil batch server export CSV XLSX, Log Hotspot dan Log Aktivitas.
- Router Saya edit identity RouterOS resource hotspot name DNS auto refresh, DHCP Leases, IP Binding, Backup Router.
- Database per pelanggan, VPN tenant, generate 5.000 satu koneksi, keamanan, dan backup dipertahankan.

## 0.10.0, 21 Desember 2026

- VPN tenant kaya Velonix, blok /29 per pelanggan di 10.77.0.0/16, hub .1, god .2, app .3.
- RouterOS 7 memakai WireGuard, RouterOS 6 memakai OpenVPN TCP 1195 sertifikat unik dan kata sandi acak.
- Standar mendapat peer router untuk API custom tenant. Plus Remote mendapat peer owner hanya Winbox dan API router sendiri.
- Agent hub Go memasang peer, route, nftables, CRL, freeze, rotasi, revoke, rollback, dan state persisten.
- Script router copy paste idempotent hanya terlihat tenant pemilik. Aktivasi menunggu konfirmasi agent.
- Worker membekukan VPN kedaluwarsa dan mencabut owner saat downgrade.
- Secret tenant terenkripsi di aplikasi, private key hub dan CA hanya di agent, audit tanpa secret.

## 0.9.1, 21 Desember 2026

- Sesi mempunyai umur absolut tujuh hari, token CSRF dirotasi sesudah daftar dan masuk, cookie sesi dihapus saat keluar.
- Uji koneksi router dibatasi sepuluh kali per akun dalam lima belas menit dan port API di bawah 1024 ditolak.
- Kuota voucher trial dan akun masa pendek 1.000, akun berbayar aktif lebih dari tujuh hari 50.000.
- Kata sandi voucher baru disimpan terenkripsi AES GCM dan dibuka hanya untuk cetak serta sinkronisasi router.
- Brand tidak dapat menyuntik variabel template MikroTik pada voucher dan login hotspot.
- Login hotspot jatuh ke PAP bila berkas md5.js router tidak tersedia.
- Pratinjau tema login memakai iframe sandbox.
- Worker mempunyai heartbeat dan healthcheck sendiri, tidak lagi memakai healthcheck HTTP aplikasi.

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
