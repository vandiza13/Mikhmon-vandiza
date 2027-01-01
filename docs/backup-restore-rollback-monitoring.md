# Gerbang backup, restore, rollback, dan monitoring Mikhmon

Dokumen ini mencatat yang sudah terpasang di repo dan yang masih menunggu
keputusan Bagus. Host yang disiapkan adalah Vandiza-server-02 dengan
isolasi proyek, jaringan, volume, dan environment sendiri. Belum ada
yang dideploy ke server dari perubahan ini.

## Backup lokal

Perintah di dalam container aplikasi:

    php scripts/backup.php --label=harian
    php scripts/restore.php --verify /var/www/html/storage/backups/backup-...

Sifat backup sekarang:

1. Folder hasil selalu baru bertanda waktu UTC di `storage/backups`,
   ditulis ke staging `.partial-backup-...` lalu rename atomik sesudah
   verifikasi penuh. Backup lama tidak pernah ditimpa dan folder setengah
   jadi tidak pernah terlihat sebagai backup selesai.
2. Kunci flock membuat backup kedua gagal tertutup selagi satu berjalan.
3. Ruang disk diperiksa sebelum mulai, perkiraan ukuran sumber ditambah
   `MIKHMON_BACKUP_MIN_FREE_MB`.
4. `central.sqlite` wajib ada. Database disalin konsisten dengan
   `VACUUM INTO`, berkas QR statis dan bukti pembayaran ikut disalin.
5. Manifest v2 mencatat versi aplikasi, commit git, tag image, waktu,
   hitungan berkas, tenant, tabel pusat, tabel tenant gabungan, antrean
   email dan sinkronisasi, ukuran, dan checksum tiap berkas.
6. Checksum terpisah di `SHA256SUMS`, termasuk hash `manifest.json`.
   Penanda `COMPLETE` ditulis terakhir sebelum rename.
7. Retensi hanya menghapus backup lengkap berpenanda `COMPLETE` yang lewat
   `MIKHMON_BACKUP_RETENTION_DAYS` dan selalu menyisakan
   `MIKHMON_BACKUP_KEEP_MIN` terbaru. Staging yatim lebih dari sehari
   dibersihkan dengan pemeriksaan batas folder.

Baris terakhir keluaran backup adalah `BACKUP_PATH=<folder>` untuk dipakai
script deploy dan timer.

## Restore

    php scripts/restore.php --verify folder-backup
    php scripts/restore.php folder-backup folder-storage-baru

Restore menolak nama berkas manifest di luar pola aman, path keluar folder,
symlink, berkas asing, backup tanpa central, checksum atau ukuran atau
hitungan tabel dan antrean yang tidak cocok, integrity dan foreign key
yang gagal, serta backup dari versi aplikasi lebih baru kecuali
`--allow-newer` diberikan sadar. Tujuan wajib folder baru atau kosong.
Penyalinan lewat staging saudara lalu rename atomik, checksum salinan
diperiksa ulang, dan `RESTORE-REPORT.json` mencatat isi hasil restore.

Sesudah restore antrean ditahan secara bawaan lewat berkas `.queue-hold`
agar email dan sinkronisasi lama tidak terkirim ulang. Periksa antrean
dengan `php scripts/queue_status.php`, bersihkan yang sudah tidak berlaku
lewat panel atau keputusan operator, lalu lepas dengan
`php scripts/queue_hold.php off`. Opsi `--no-queue-hold` hanya untuk
lingkungan uji terisolasi.

Backup dapat memuat akun yang kemudian dihapus. Sesudah restore karena
gangguan, terapkan lagi daftar akun terhapus dan buktikan akun itu
tidak bisa masuk dan VPN-nya tidak aktif sebelum antrean dilepas atau
layanan dibuka. Salinan backup akun terhapus hanya terhapus mengikuti
retensi lokal dan retensi luar server yang dikunci Bagus.

## Mode tahan antrean

    php scripts/queue_hold.php on alasan
    php scripts/queue_hold.php status
    php scripts/queue_hold.php off

Saat tahan aktif worker tetap menulis heartbeat tetapi tidak mengirim
email, tidak sinkronisasi router, dan tidak rekonsiliasi VPN. Deploy dan
rollback memasang tahan ini sebelum backup dan melepasnya hanya bila
mereka yang memasang dan smoke test lulus. Tahan yang sudah ada sebelum
deploy tidak dilepas script.

## Deploy dan rollback

Profil compose dipilih satu pintu oleh `scripts/compose_profile.sh`
untuk deploy, rollback, backup host, smoke, dan monitor. Production
wajib `MIKHMON_DEPLOY_PROFILE=production-vpn` plus
`MIKHMON_PRODUCTION_COMPOSE_OVERRIDE` menunjuk override production
server yang tidak masuk Git. Profil kosong atau staging pada
production ditolak sebelum container disentuh. Staging memakai
`staging-vpn`. Rincian topologi ada di `docs/vpn-runbook.md`.

`scripts/deploy.sh` sekarang:

1. Tag image per commit, bentuk `versi-commit`, dan commit dicatat sebagai
   label image serta environment aplikasi. Image lama tidak tertimpa.
2. Image yang sedang berjalan dicatat ke `deploy-state/previous.env`,
   hasil deploy ke `deploy-state/current.env`, lengkap tag, ID image atau
   digest lokal, commit, dan path backup sebelum deploy.
3. Backup sebelum deploy gagal tertutup. Container ada tetapi tidak
   berjalan berarti deploy ditolak, kecuali
   `MIKHMON_DEPLOY_ALLOW_NO_BACKUP=1` untuk pemasangan pertama yang benar
   benar kosong. Backup wajib terverifikasi sebelum build.
4. Smoke test `scripts/smoke.sh` memeriksa healthz, readyz, versi,
   halaman utama, heartbeat worker, dan status antrean tanpa login.
5. Smoke gagal memicu rollback otomatis ke image sebelumnya dan smoke
   ulang. Rollback gagal membiarkan antrean ditahan. Matikan hanya dengan
   `MIKHMON_DEPLOY_AUTO_ROLLBACK=0` atas keputusan sadar.

Rollback manual:

    ./scripts/rollback.sh
    ./scripts/rollback.sh 0.13.0-abcdef123456

Rollback manual juga backup keadaan sekarang lebih dulu dan menolak bila
image tujuan tidak ada di host. Database tidak direstore otomatis. Bila
data tidak kompatibel dengan image lama, restore backup sebelum deploy ke
storage baru mengikuti runbook produksi, jangan menimpa storage aktif.
Image lama jangan dihapus sebelum masa rollback yang disepakati lewat.

## Enkripsi dan kirim keluar server

    ./scripts/backup_offsite.sh folder-backup
    ./scripts/backup_offsite.sh --execute folder-backup

Bawaan dry-run hanya mencetak rencana. Mode execute memverifikasi
`SHA256SUMS`, membuat arsip tar.gz, mengenkripsi dengan age ke kunci publik
penerima, lalu mengirim arsip dan checksumnya lewat rclone atau scp.
Nilai placeholder membuat execute menolak jalan. Kunci privat age tidak
pernah berada di server Mikhmon, disimpan Bagus di password manager atau
mesin pemulihan. Dekripsi di mesin pemulihan:

    age -d -i kunci-privat.txt -o backup.tar.gz backup-....tar.gz.age
    tar -xzf backup.tar.gz
    php scripts/restore.php --verify folder-backup

Yang belum diputuskan Bagus: tujuan luar server dan akunnya, pemegang
kunci privat age dan cadangannya, retensi luar server, serta apakah state
agent VPN dan berkas `.env` ikut alur yang sama atau terpisah. Retensi
lokal yang berjalan adalah 14 hari dengan minimum 3 salinan, itu bukan
retensi luar server dan bukan masa simpan akhir bukti pembayaran,
audit log, atau metadata outbox. Sampai retensi luar server diputuskan
backup masih lokal saja dan belum memenuhi gerbang tayang.

## Timer

Template di `deploy/systemd/` belum terpasang: `mikhmon-backup` harian
02.30 dan `mikhmon-monitor` tiap lima menit. Di Vandiza-server-02 ganti
user dan folder kerja dengan folder proyek terisolasi Mikhmon,
pastikan nama timer tidak bentrok layanan lain dan zona waktu benar,
lalu pasang dengan systemctl sesudah izin deploy. Template backup
memakai profil compose dari .env server yang sama dengan deploy.

## Monitoring dan alert

    ./scripts/monitor_check.sh
    ./scripts/monitor_check.sh | ./scripts/alert_notify.sh

Checker host memeriksa healthz, readyz, container dan restart, heartbeat
worker, disk, umur backup lokal lengkap, antrean dan umur antrean email
tertua, status tahan antrean, dan sisa sertifikat TLS bila URL publik
diatur. Hasil `RESULT=OK`, `WARN`, atau `CRIT` dengan kode keluar 0, 1, 2.
Alert hanya untuk CRIT dan bawaannya dry-run. Kanal alert, webhook, dan
token belum dipilih Bagus, contoh environment ada di
`deploy/monitoring/alert.env.example` tanpa nilai asli. Buktikan alert uji
benar benar diterima sesudah kanal dipilih.

Checker ini belum mencakup galat 5xx melonjak, percobaan masuk gagal,
order menunggu lebih dari 60 menit, handshake VPN tenant uji, dan umur
backup luar server. Itu menyusul sesudah kanal dan sumber datanya dipilih.

## Keputusan yang masih terbuka

1. Tujuan backup luar server, akun, dan wilayahnya.
2. Kunci age, pemegang kunci privat, dan cadangan kuncinya.
3. Kanal alert dan siapa menerima di luar jam layanan.
4. RPO dan RTO yang dikunci. Usulan runbook RPO 24 jam dan RTO 4 jam
   belum menjadi janji dan belum terbukti drill.
5. Retensi luar server dan masa simpan image lama untuk rollback.
6. Jadwal restore drill pertama di lingkungan terisolasi.
