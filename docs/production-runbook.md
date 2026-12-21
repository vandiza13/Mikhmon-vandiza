# Runbook Production Mikhmon SaaS

## Syarat sebelum publik

1. Domain final dan HTTPS aktif.
2. Server produksi dipilih, firewall hanya membuka 80 dan 443 ke reverse proxy.
3. MIKHMON_APP_KEY dan kata sandi admin disimpan di password manager Bagus.
4. SMTP aktif dengan SPF, DKIM, dan DMARC, email reset terbukti sampai.
5. Merchant pembayaran aktif, webhook sandbox dan nominal kecil terbukti idempotent.
6. Hub VPN Plus Remote aktif, isolasi dua tenant dan freeze terbukti.
7. RouterOS 7 nyata terbukti untuk API, profil, voucher, hapus user, dan login.html.
8. Backup keluar server terjadwal dan restore drill terbukti.
9. Monitoring health, readiness, worker, disk, dan backup aktif.

## Deploy

1. Catat commit dan tag release.
2. Jalankan lint, test, benchmark, mock RouterOS, dan build image.
3. Backup storage dan verifikasi manifest.
4. Atur MIKHMON_IMAGE_TAG ke versi release.
5. Jalankan docker compose up -d --build mikhmon worker.
6. Periksa /healthz, /readyz, halaman utama, login admin, daftar tenant uji, worker, dan log.
7. Simpan image versi sebelumnya untuk rollback.

## Backup

Jalankan php scripts/backup.php dari container aplikasi, lalu salin folder backup keluar server. Verifikasi dengan php scripts/restore.php --verify folder-backup. Restore hanya ke storage kosong dengan php scripts/restore.php folder-backup folder-storage-baru.

## Rollback

1. Hentikan worker.
2. Kembalikan MIKHMON_IMAGE_TAG ke versi sebelumnya.
3. Jalankan docker compose up -d mikhmon worker.
4. Bila migrasi data tidak kompatibel, restore backup sebelum deploy ke storage baru, jangan timpa storage aktif.
5. Periksa health, readiness, login, dan antrean sinkronisasi.

## Insiden router

Voucher tetap tersimpan lokal dengan status pending atau failed. Perbaiki koneksi router, lalu worker mencoba ulang dengan backoff. Jangan generate ulang batch yang sama sebelum memeriksa status sinkronisasi, karena user yang sudah ada di router diperlakukan idempotent oleh aplikasi.

## Pembayaran

Order manual dilunasi admin dari panel. Webhook Tripay dan Duitku memverifikasi signature dan nominal, event dicatat, pelunasan idempotent. Return URL pelanggan tidak pernah menjadi bukti pembayaran.

## Plus Remote

Permintaan pelanggan masuk antrean provisioning. Admin mencatat endpoint, alamat tunnel, dan status. Langganan kedaluwarsa harus membekukan peer atau akun VPN di hub, bukan menghapus konfigurasi router pelanggan.
