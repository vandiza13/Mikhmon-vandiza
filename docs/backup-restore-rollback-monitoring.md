# Gerbang backup, restore, rollback, dan monitoring Mikhmon

Dokumen ini mencatat backup, restore, rollback, dan monitoring Mikhmon
production di Vandiza-server-02. Sejak 1 Januari 2027 backup lengkap
terenkripsi berjalan otomatis harian ke Vandiza Lab dan alert CRIT
terkirim nyata lewat email SMTP Resend, dibuktikan alert uji yang
masuk ke Gmail admin dan restore drill dari bundle terenkripsi.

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

## Bundle lengkap, enkripsi, dan kirim keluar server

    ./scripts/backup_host.sh harian
    ./scripts/backup_offsite.sh --dry-run folder-bundle

backup_host.sh membuat bundle lengkap, bukan hanya database: backup
aplikasi dari backup.php, state agent VPN tanpa socket, host/.env
termasuk MIKHMON_APP_KEY, override compose production, deploy-state,
dan unit systemd proxy serta firewall. Bundle punya
bundle-manifest.txt, SHA256SUMS seluruh berkas, dan COMPLETE.
Manifest aplikasi mencatat sidik jari MIKHMON_APP_KEY, bukan kuncinya,
sehingga restore bisa membuktikan .env pasangan database bundle.

backup_offsite.sh bawaan execute, dry-run hanya bila diminta eksplisit.
Bundle dienkripsi GPG ke kunci publik recovery Mikhmon
5780 C588 B717 30D9 5F46 CFEF 5824 DA53 0638 F892, kunci privat tidak
pernah di server-02 dan masih menunggu diambil alih Bagus ke password
manager dari workspace Friday. Alternatif age dan passphrase openssl
tetap didukung script, tetapi production memakai GPG yang sudah ada.
Arsip terenkripsi dikirim rsync ke Vandiza Lab 43.157.197.81 folder
/home/friday/mikhmon-backups, kunci SSH khusus di
/etc/mikhmon/backup_offsite_ed25519 dibatasi rrsync write only di Lab
sehingga kunci itu tidak memberi shell dan tidak bisa membaca atau
menghapus backup lama. Salinan terenkripsi lokal dipertahankan 7 di
backups-offsite mode 600, penanda .last-offsite-success dibaca
monitoring. Plaintext bundle hanya di folder sementara mode 700 dan
dihapus sesudah enkripsi, tidak ada folder backups plaintext di host.
Konfigurasi host di /etc/mikhmon/monitor.env mode 600, contoh di
deploy/monitoring/alert.env.example. Tanpa tujuan atau enkripsi yang
nyata script gagal tertutup.

Dekripsi dan drill di mesin pemulihan, bukan di server-02:

    gpg --decrypt -o bundle.tar.gz mikhmon-bundle-....tar.gz.gpg
    tar -xzf bundle.tar.gz
    php scripts/restore.php --verify mikhmon-bundle-...
    php scripts/restore.php mikhmon-bundle-... storage-baru host-baru

Restore bundle memverifikasi checksum seluruh berkas, backup aplikasi
di dalamnya, keberadaan MIKHMON_APP_KEY dan pasangan sidik jarinya,
serta hub.key dan desired.json state VPN. Storage aplikasi dan folder
host hasil restore wajib folder baru, berkas host dan kunci mode 600,
antrean ditahan secara bawaan. State agent hanya dipasang di host
pemulihan terisolasi, hub hasil restore tidak boleh menyala bersamaan
dengan hub production.

Retensi lokal aplikasi 14 hari minimum 3 dan arsip terenkripsi lokal 7
bukan retensi luar server akhir. Retensi di Lab dan masa simpan bukti
pembayaran, audit log, serta metadata outbox masih menunggu Bagus
mengunci, folder Lab saat ini tidak menghapus arsip lama otomatis.

## Timer

Unit di deploy/systemd terpasang di Vandiza-server-02 sejak
1 Januari 2027: mikhmon-backup.timer harian 02.30 WIB dan
mikhmon-monitor.timer tiap lima menit, keduanya enabled. Service jalan
sebagai root karena docker socket setara root, container tetap user
www-data terisolasi, folder kerja /opt/mikhmon-production/app,
environment /etc/mikhmon/monitor.env. Jalur timer dibuktikan dengan
menjalankan mikhmon-backup.service dan mikhmon-monitor.service manual
sampai sukses dan arsip tiba di Lab dengan checksum cocok.

## Monitoring dan alert

    ./scripts/monitor_check.sh
    ./scripts/monitor_check.sh | ./scripts/alert_notify.sh
    ./scripts/alert_notify.sh --test

Checker host memeriksa healthz, readyz, container mikhmon worker dan
vpn-agent beserta restart, heartbeat worker, disk, umur backup lokal
dan backup luar server, antrean termasuk email dan sinkronisasi gagal,
status tahan antrean, sisa sertifikat TLS, dan keberadaan kanal alert.
Hasil RESULT=OK, WARN, atau CRIT dengan kode keluar 0, 1, 2.

alert_notify.sh bawaan mengirim nyata, bukan dry-run, hanya untuk
CRIT, dengan penahan pengulangan CRIT yang sama 30 menit. Kanal
production adalah email lewat SMTP Resend aplikasi
mikhmon@vandiza.com ke MIKHMON_ADMIN_EMAIL, dibaca dari .env aplikasi
tanpa mencetak secret dan tanpa kata sandi di argumen proses. Telegram
menang atas email bila MIKHMON_ALERT_TELEGRAM_BOT_TOKEN dan
MIKHMON_ALERT_TELEGRAM_CHAT_ID diisi Bagus di /etc/mikhmon/monitor.env,
webhook adalah pilihan ketiga. CRIT tanpa kanal keluar nonzero.
Alert uji 1 Januari 2027 terbukti masuk Gmail admin.

Checker ini belum mencakup galat 5xx melonjak, percobaan masuk gagal,
order menunggu lebih dari 60 menit, dan handshake VPN tenant uji.

## Keputusan yang masih terbuka

1. Retensi arsip di Vandiza Lab dan masa simpan akhir bukti pembayaran,
   audit log, dan metadata outbox.
2. Pengambilalihan kunci privat GPG recovery oleh Bagus ke password
   manager, saat ini masih di workspace Friday terpisah dari server.
3. Kanal Telegram bila Bagus ingin alert selain email, token dan chat
   id diisi di /etc/mikhmon/monitor.env.
4. RPO dan RTO yang dikunci. Usulan runbook RPO 24 jam dan RTO 4 jam
   belum menjadi janji, drill 1 Januari 2027 membuktikan restore
   bundle terenkripsi ke folder baru, bukan RTO host pengganti penuh.
5. Masa simpan image lama untuk rollback dan jadwal restore drill
   berikutnya, disarankan bulanan.
