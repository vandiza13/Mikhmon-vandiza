# Runbook Produksi Mikhmon

Dokumen ini adalah deploy pack peluncuran Mikhmon v0.13.0. Dokumen ini tidak
mengizinkan pembelian host. Host baru, batas biaya, dan keputusan tayang tetap
menunggu Bagus. Jangan pasang Mikhmon pada host Velonix produksi.

## Keputusan terkunci 23 Desember 2026

1. Nama produk Mikhmon, alamat publik https://mikhmon.vandiza.com.
2. Endpoint VPN vpn.mikhmon.vandiza.com pada VPS kecil khusus yang terpisah
   dari Velonix. VPS belum dibeli dan batas biayanya belum jelas.
3. Standar Rp10.000 per bulan, Plus Remote Rp15.000 per bulan, masa coba
   gratis 7 hari, satu router untuk satu akun.
4. Pembayaran QRIS dinamis manual melalui ShopeePay Merchant nomor
   Vandiza Tech. Admin menerbitkan QR berlaku 20 menit, pelanggan wajib
   mengunggah bukti, admin mencocokkan riwayat merchant sebelum menyetujui.
   Copy pelanggan cukup menyebut pembayaran dan tidak menyebut merchant.
5. Verifikasi pembayaran dan bantuan pukul 08.00 sampai 21.00 WIB.
6. Email memakai domain Vandiza dengan SPF, DKIM, dan DMARC. Penyedia SMTP
   belum dipilih.
7. Halaman publik yang siap ditayangkan adalah halaman utama, /panduan,
   /syarat-layanan, /privasi, /refund, dan /kontak. Copy publik tidak
   menjanjikan jalur router yang belum terbukti pada perangkat fisik.

## Gerbang sebelum tayang

Semua butir ini wajib terbukti atau dikunci Bagus sebelum pengumuman publik.

1. Batas biaya VPS dikunci, VPS khusus dibeli, dan IP publik tetap diketahui.
2. DNS mikhmon dan vpn.mikhmon menunjuk host baru dan berstatus DNS only.
3. HTTPS Caddy aktif dan sertifikat tidak kedaluwarsa dalam waktu dekat.
4. Kunci publik god Bagus dimasukkan admin. Kunci privat god tidak masuk
   aplikasi, agent, repo, chat, atau backup aplikasi.
5. Router fisik milik Bagus lulus uji API, profil, voucher jumlah kecil,
   hapus user, sinkronisasi, VPN, Winbox untuk Plus Remote, dan berkas login
   hotspot dari ponsel. Catat versi RouterOS dan hasil tiap uji.
6. Cetak voucher dan QR login terbukti pada printer serta kertas yang akan
   dipakai pelanggan.
7. ShopeePay Merchant nomor Vandiza Tech terbukti aktif. Satu order nyata
   nominal paket terkecil lulus alur QR 20 menit, unggah bukti, cocokkan
   riwayat, setujui satu kali, dan masa aktif bertambah satu kali.
8. Penyedia SMTP dipilih, SPF DKIM DMARC lulus, email reset dan notifikasi
   order sampai ke kotak masuk uji, dan mailbox support dipantau.
9. Backup keluar server berjalan, terenkripsi, dan restore drill lulus di
   lingkungan terisolasi.
10. Monitoring dan kanal alert dipilih, lalu alert uji benar benar diterima.
11. Isi syarat layanan, privasi, dan pengembalian dana dikunci Bagus.
12. CI hijau pada commit yang sama dengan commit yang dideploy.

Catatan jujur saat deploy pack ini dibuat. Menu VPN Remote di dalam aplikasi
masih menyediakan pilihan jalur lama untuk router versi lama. Jalur itu belum
boleh dijanjikan ke pelanggan sebelum uji fisiknya lulus. Bagus perlu memilih
mengujinya sampai lulus atau menyembunyikan pilihan itu sebelum tayang.
Firewall port OpenVPN di bawah juga mengikuti keputusan itu.

## DNS persis

Buat record berikut pada zona vandiza.com sesudah IP publik VPS diketahui.
Nama pada panel DNS biasanya ditulis relatif terhadap vandiza.com.

1. Type A, Name mikhmon, Value IP publik IPv4 VPS, TTL 300, Proxy DNS only.
2. Type A, Name vpn.mikhmon, Value IP publik IPv4 VPS yang sama, TTL 300,
   Proxy DNS only. Record ini wajib tanpa proxy karena VPN memakai UDP dan
   TCP langsung ke host.
3. Type AAAA hanya bila VPS benar benar punya IPv6 publik, aplikasi dan
   firewall IPv6 sudah diuji, dan Caddy bisa menjawab lewat IPv6. Bila ragu,
   jangan buat AAAA.
4. Jangan buat record www untuk subdomain ini.
5. Periksa record CAA yang sudah ada pada vandiza.com dan mikhmon. Bila CAA
   membatasi penerbit sertifikat, pastikan letsencrypt.org diizinkan sebelum
   Caddy meminta sertifikat. Jangan menimpa CAA lama tanpa membaca isinya.
6. Jangan menimpa MX vandiza.com yang sudah ada. MX hanya diubah mengikuti
   petunjuk penyedia mailbox support yang aktif.

Verifikasi dari jaringan luar host:

    dig +short A mikhmon.vandiza.com
    dig +short A vpn.mikhmon.vandiza.com
    dig +short CAA mikhmon.vandiza.com
    dig +short CAA vandiza.com

Kedua record A wajib mengembalikan IP VPS Mikhmon, bukan IP Velonix dan
bukan IP proxy.

## Firewall host

Pasang aturan yang sama pada firewall penyedia VPS dan firewall host.
Urutan aman adalah izinkan SSH lebih dulu, uji sesi SSH kedua, baru aktifkan
penolakan bawaan.

Port masuk yang dibuka:

1. TCP 22 untuk SSH, hanya kunci, root dan kata sandi dimatikan sesudah sesi
   kedua terbukti. Batasi sumber ke IP Bagus bila IP itu tetap. Bila IP
   Bagus berubah ubah, jangan kunci diri sendiri, pakai kunci kuat dan
   fail2ban.
2. TCP 80 untuk tantangan sertifikat Caddy dan pengalihan ke HTTPS.
3. TCP 443 untuk HTTPS mikhmon.vandiza.com.
4. UDP 51820 untuk WireGuard VPN tenant.
5. TCP 1195 untuk OpenVPN hanya bila jalur router versi lama sudah lulus uji
   fisik dan Bagus mengizinkan menjualnya. Sebelum itu tutup port ini.

Port yang tidak dibuka ke internet:

1. TCP 8323 aplikasi, hanya 127.0.0.1 untuk Caddy.
2. TCP 8797 agent VPN, hanya localhost.
3. TCP 8291 Winbox, hanya di dalam VPN tenant.
4. Port API router pelanggan, tidak dibuka pada server Mikhmon.
5. Database dan volume Docker, tidak ada port publik.

Contoh UFW pada Ubuntu, jalankan sesudah aturan SSH dipastikan benar:

    sudo ufw default deny incoming
    sudo ufw default allow outgoing
    sudo ufw allow 22/tcp
    sudo ufw allow 80/tcp
    sudo ufw allow 443/tcp
    sudo ufw allow 51820/udp
    # sudo ufw allow 1195/tcp
    sudo ufw enable
    sudo ufw status verbose

Baris OpenVPN tetap berkomentar sampai gerbang uji fisiknya lulus.

Catatan Docker. Port yang diterbitkan container dapat melewati sebagian
aturan UFW. Karena itu binding pada compose adalah kontrol utama. Aplikasi
wajib tetap terikat 127.0.0.1, agent tetap localhost, dan hanya port VPN
yang diterbitkan ke alamat publik. Sesudah deploy periksa dari host dan dari
jaringan luar:

    sudo ss -lntup
    curl -fsS http://127.0.0.1:8323/readyz

Koneksi keluar yang dibutuhkan host adalah DNS, NTP, repositori paket,
HTTPS untuk sertifikat dan backup, serta port SMTP penyedia yang dipilih,
umumnya TCP 587. Bila firewall keluar diperketat, buka hanya tujuan dan port
yang benar benar dipakai.

## Spesifikasi host yang disarankan

Ini rekomendasi teknis, bukan izin belanja. Batas biaya menunggu Bagus.

1. Minimal 2 vCPU, RAM 2 GB, SSD 30 GB. RAM 4 GB lebih nyaman untuk Docker,
   Caddy, worker, agent VPN, backup, dan pertumbuhan tenant.
2. IPv4 publik tetap dan UDP 51820 tidak diblokir penyedia.
3. Lokasi dekat Indonesia agar panel dan VPN terasa ringan.
4. Snapshot penyedia tersedia, tetapi snapshot tidak menggantikan backup
   keluar server yang terenkripsi.
5. Ubuntu 24.04 LTS, jam host Asia/Jakarta, NTP aktif.
6. Host khusus Mikhmon. Jangan gabung dengan Velonix produksi.

## Urutan deploy host kosong

1. Kunci batas biaya, beli VPS khusus, catat IP publik, dan buat DNS persis
   seperti bagian DNS. Tunggu hasil dig dari jaringan luar benar.
2. Masuk sebagai root hanya untuk penyiapan awal. Buat user deploy bernama
   vandiza dengan sudo dan kunci SSH Bagus. Buka sesi SSH kedua sebagai
   vandiza dan buktikan sudo bekerja sebelum mematikan login root dan login
   kata sandi.
3. Atur hostname mikhmon.vandiza.com, zona waktu Asia/Jakarta, dan NTP.
4. Perbarui paket sistem, lalu pasang Docker, plugin compose, Caddy,
   fail2ban, pembaruan keamanan otomatis, curl, git, dan rsync dari
   repositori Ubuntu:

       sudo apt update
       sudo apt full-upgrade
       sudo apt install docker.io docker-compose-v2 caddy fail2ban unattended-upgrades curl git rsync
       sudo systemctl enable --now docker caddy fail2ban
       docker --version
       docker compose version
       caddy version

5. Tambahkan user vandiza ke grup docker hanya bila memang akan deploy tanpa
   sudo. Pahami bahwa akses grup docker setara akses root pada host.
6. Pasang firewall penyedia dan UFW seperti bagian firewall. Uji SSH sesi
   baru sesudah UFW aktif.
7. Ambil repo Mikhmon pada commit atau tag release yang sudah lulus CI ke
   folder /opt/mikhmon-vandiza. Jalur ambil repo mengikuti remote privat atau
   arsip release yang disetujui Bagus. Catat commit yang dideploy dan
   checksum arsip bila memakai arsip. Jangan mengarang alamat repo.
8. Salin .env.example menjadi .env, batasi izinnya, lalu isi nilai asli
   langsung di host:

       cd /opt/mikhmon-vandiza
       cp .env.example .env
       chmod 600 .env

9. Isi MIKHMON_IMAGE_TAG 0.13.0, alamat https://mikhmon.vandiza.com,
   endpoint vpn.mikhmon.vandiza.com, email admin yang dipantau, kata sandi
   admin unik minimal 14 karakter, MIKHMON_APP_KEY acak minimal 32 karakter,
   dan token agent acak minimal 32 karakter. Contoh membuat nilai acak di
   host adalah openssl rand -hex 32. Simpan nilai rahasia di password
   manager Bagus. MIKHMON_VPN_BIND 0.0.0.0 hanya sesudah firewall aktif.
10. Isi SMTP sesudah penyedia dipilih dan checklist SMTP lulus. Deploy awal
    untuk uji teknis boleh berjalan dengan SMTP kosong, tetapi tayang publik
    tidak boleh sebelum email reset terbukti sampai.
11. Jalankan deploy:

        ./scripts/deploy.sh
        docker compose -f docker-compose.yml -f docker-compose.vpn.yml ps
        curl -fsS http://127.0.0.1:8323/healthz
        curl -fsS http://127.0.0.1:8323/readyz

    Skrip deploy menolak secret contoh yang belum diganti, memberi peringatan
    bila SMTP kosong, membuat backup sebelum deploy bila container lama ada,
    membangun image, menyalakan agent aplikasi dan worker, lalu menunggu
    readiness.
12. Pasang Caddy dari contoh yang sudah disiapkan:

        sudo cp deploy/Caddyfile.example /etc/caddy/Caddyfile
        sudo caddy validate --config /etc/caddy/Caddyfile
        sudo systemctl reload caddy
        curl -fsSI https://mikhmon.vandiza.com/
        curl -fsS https://mikhmon.vandiza.com/readyz

13. Buka dari ponsel dan desktop halaman utama, /panduan, /daftar, /masuk,
    /syarat-layanan, /privasi, /refund, dan /kontak. Periksa harga, masa
    coba, jam layanan, dan tidak ada teks yang menjanjikan fitur belum
    terbukti.
14. Masuk admin, masukkan kunci publik god, buat tenant uji internal, dan
    jalankan gerbang router fisik, VPN, Winbox, berkas login, dan cetak.
15. Jalankan uji SMTP dan uji pembayaran nyata nominal terkecil.
16. Jalankan backup keluar server dan restore drill terisolasi.
17. Nyalakan monitoring, kirim alert uji, dan buktikan alert diterima.
18. Minta keputusan tayang Bagus. Pengumuman publik hanya sesudah keputusan
    itu.

## Checklist SMTP

Penyedia belum dipilih. Pilih penyedia yang mendukung autentikasi domain,
DKIM dengan selector milik Vandiza, return path yang selaras, STARTTLS pada
TCP 587 atau TLS pada TCP 465, dan laporan bounce yang bisa dipantau.
Aplikasi saat ini mendukung MIKHMON_SMTP_SECURE tls untuk STARTTLS dan ssl
untuk TLS langsung.

1. Pengirim aplikasi support@vandiza.com dengan nama Vandiza Tech.
2. Mailbox support@vandiza.com benar benar bisa menerima balasan dan
   dipantau pukul 08.00 sampai 21.00 WIB.
3. SPF hanya satu record TXT pada vandiza.com. Gabungkan include penyedia
   SMTP ke record yang sudah ada, jangan buat record SPF kedua. Bentuk
   akhirnya mengikuti petunjuk penyedia, contoh pola v=spf1 include:penyedia
   yang dipilih lalu penutup yang disarankan penyedia.
4. DKIM mengikuti record persis dari penyedia, biasanya TXT atau CNAME pada
   selector yang diberikan penyedia. Aktifkan penandatanganan di penyedia
   sesudah record terbaca.
5. DMARC pada _dmarc.vandiza.com mulai dari mode pantau, contoh
   v=DMARC1; p=none; rua=mailto:support@vandiza.com. Baca laporan, pastikan
   SPF dan DKIM selaras dengan vandiza.com, lalu naikkan ke quarantine dan
   reject bertahap.
6. Isi MIKHMON_SMTP_HOST, port, user, kata sandi SMTP, mode secure,
   MIKHMON_MAIL_FROM support@vandiza.com, nama pengirim Vandiza Tech, dan
   MIKHMON_MAIL_HELO vandiza.com.
7. Uji lupa kata sandi, notifikasi order ke pelanggan, notifikasi order ke
   admin, dan notifikasi bukti bayar. Periksa header hasil autentikasi pada
   kotak masuk uji dan pastikan pesan tidak masuk spam.
8. Periksa antrean email tidak menumpuk. Email gagal yang berulang harus
   terlihat pada monitoring sebelum pelanggan mengeluh.

Verifikasi DNS contoh:

    dig +short TXT vandiza.com
    dig +short TXT _dmarc.vandiza.com

Record DKIM diverifikasi pada nama selector persis dari penyedia.

## Pembayaran manual pada jam layanan

1. Admin memeriksa antrean order pada jam layanan dan menerbitkan QR
   ShopeePay Merchant nomor Vandiza Tech untuk order yang menunggu.
2. QR berlaku 20 menit. Pelanggan membayar nominal persis dan wajib
   mengunggah bukti.
3. Admin mencocokkan nominal, waktu, dan riwayat ShopeePay Merchant sebelum
   menyetujui. Bukti gambar saja tidak cukup.
4. Persetujuan bersifat idempotent. Menekan setujui dua kali tidak boleh
   menambah masa aktif dua kali.
5. Penolakan memakai alasan yang aman untuk pelanggan dan tidak menyebut
   merchant. Order kedaluwarsa ditutup dan pelanggan membuat order baru.
6. Di luar pukul 08.00 sampai 21.00 WIB, order dan bukti menunggu jam
   layanan berikutnya. Halaman publik dan menu Langganan sudah menulis jam
   ini.

## Backup keluar server

Backup aplikasi dari scripts/backup.php mencakup database pusat, database
tenant, berkas QR pembayaran, berkas bukti pembayaran, dan manifest checksum.
Backup itu tidak mencakup state agent VPN, berkas .env, MIKHMON_APP_KEY,
Caddyfile, atau commit repo. Semua bagian itu wajib ikut rencana pemulihan.

Aturan backup:

1. Backup aplikasi berjalan harian, disarankan pukul 02.30 WIB, lalu salinannya
   dikirim keluar server pada hari yang sama.
2. Tujuan backup berada di penyedia atau akun berbeda dari VPS Mikhmon,
   terenkripsi sebelum atau saat dikirim, dan aksesnya terbatas. Restic ke
   penyimpanan objek atau server backup terpisah adalah pola yang disarankan.
   Kata sandi restic disimpan di password manager, bukan di repo dan bukan
   hanya di VPS.
3. Retensi usulan yang perlu dikunci Bagus adalah harian 30 salinan,
   mingguan 8 salinan, dan bulanan 6 salinan di luar server. Retensi lokal
   aplikasi 14 hari bukan pengganti retensi luar server.
4. State agent VPN berisi kunci privat hub dan CA OpenVPN. Backup state agent
   wajib terenkripsi dan aksesnya paling terbatas. Backup sesudah kunci god
   dimasukkan dan sesudah perubahan provisioning penting. Untuk salinan
   berkala yang konsisten, jadwalkan jendela singkat menghentikan agent,
   menyalin volume, lalu menyalakan agent dan memeriksa health.
5. Berkas .env dibackup terenkripsi terpisah. MIKHMON_APP_KEY juga disimpan di
   password manager karena tanpa kunci yang sama secret router dan VPN pada
   database hasil restore tidak bisa dibuka.
6. Setiap backup mencatat tanggal, commit, versi aplikasi, nama berkas,
   ukuran, dan hasil verifikasi manifest.

Contoh alur backup aplikasi dari host:

    cd /opt/mikhmon-vandiza
    docker compose -f docker-compose.yml -f docker-compose.vpn.yml exec -T mikhmon php scripts/backup.php /var/www/html/storage/backup-harian
    docker compose -f docker-compose.yml -f docker-compose.vpn.yml exec -T mikhmon php scripts/restore.php --verify /var/www/html/storage/backup-harian
    mkdir -p backups
    docker compose -f docker-compose.yml -f docker-compose.vpn.yml cp mikhmon:/var/www/html/storage/backup-harian backups/backup-harian

Sesudah itu kirim folder backups/backup-harian, salinan volume state agent,
Caddyfile, dan catatan commit ke tujuan backup terenkripsi. Nama volume
dengan COMPOSE_PROJECT_NAME mikhmon-vandiza adalah
mikhmon-vandiza_mikhmon_storage dan mikhmon-vandiza_mikhmon_vpn_state.
Periksa nama nyata dengan docker volume ls sebelum menyalin.

Jangan pernah mengirim backup berisi database tenant, bukti pembayaran, state
agent, atau .env ke penyimpanan publik atau tautan yang bisa dibuka siapa
saja.

## Restore drill

Restore drill wajib bulanan dan sesudah perubahan besar pada backup.

1. Ambil backup luar server terbaru ke lingkungan terisolasi yang tidak
   memakai DNS produksi dan tidak terhubung ke router pelanggan.
2. Verifikasi manifest dan integrity database:

       php scripts/restore.php --verify folder-backup

3. Restore hanya ke folder storage kosong:

       php scripts/restore.php folder-backup folder-storage-baru

4. Jalankan salinan aplikasi terisolasi dengan MIKHMON_APP_KEY yang sama dari
   password manager, port lokal berbeda, dan SMTP dimatikan agar email uji
   tidak terkirim ke pelanggan.
5. Buktikan login admin, login tenant uji, jumlah akun, order terakhir,
   voucher tenant uji, dan halaman Langganan terbaca.
6. Restore state agent hanya di lingkungan terisolasi. Jangan menyalakan hub
   hasil restore dengan endpoint produksi bersamaan dengan hub produksi,
   karena identitas hub akan ganda.
7. Catat tanggal drill, backup yang dipakai, waktu mulai, waktu selesai,
   RPO yang terbukti, RTO yang terbukti, dan masalah yang ditemukan.
8. Drill gagal berarti backup dianggap belum terbukti. Perbaiki dan ulangi
   sebelum mengandalkan backup itu untuk tayang atau pemulihan.

Target awal yang disarankan untuk dikunci Bagus adalah RPO 24 jam dan RTO
4 jam pada host pengganti yang sudah tersedia. Target ini belum menjadi
janji ke pelanggan.

## Monitoring dan alert

Kanal alert belum dipilih. Pilih kanal yang benar benar dibaca Bagus dan
buktikan dengan alert uji. Brief gangguan yang pulih sendiri cukup masuk
ringkasan berkala, alert segera hanya untuk kegagalan yang tidak pulih atau
status serius.

Checklist sinyal:

1. HTTPS https://mikhmon.vandiza.com/healthz dan /readyz dari luar host tiap
   1 sampai 5 menit. Alert bila gagal dua kali berurutan.
2. Sertifikat HTTPS, alert 14 hari dan 7 hari sebelum kedaluwarsa.
3. Container mikhmon, worker, dan vpn-agent tidak sehat atau restart
   berulang. Worker dibuktikan dari healthcheck heartbeat, agent dari
   healthcheck agent.
4. Disk host dan inode, peringatan pada 70 persen dan alert pada 85 persen.
5. RAM, swap, dan beban CPU yang menetap tinggi.
6. Backup luar server terakhir lebih tua dari 26 jam.
7. Restore drill terakhir lebih tua dari 35 hari.
8. Antrean email gagal atau mati, dan email reset yang tidak terkirim.
9. Order menunggu QR atau menunggu verifikasi lebih dari 60 menit pada jam
   layanan.
10. Galat 5xx pada log Caddy dan log aplikasi yang melonjak.
11. Percobaan masuk gagal yang melonjak dari satu sumber.
12. Handshake VPN tenant uji internal dan status agent sesudah reboot host.
13. Pembaruan keamanan sistem dan image yang tertunda terlalu lama.

Sesudah reboot host, buktikan Caddy, Docker, agent, aplikasi, worker,
firewall, dan VPN tenant uji kembali tanpa campur tangan manual yang tidak
tercatat.

## Deploy berikutnya dan rollback

1. Catat commit, tag, dan versi image yang sedang berjalan.
2. Pastikan CI hijau pada commit tujuan.
3. Jalankan backup aplikasi dan verifikasi manifest sebelum deploy.
4. Atur MIKHMON_IMAGE_TAG ke versi tujuan, lalu jalankan ./scripts/deploy.sh.
5. Periksa healthz, readyz, halaman utama, login admin, tenant uji, worker,
   agent, log, dan antrean sinkronisasi.
6. Simpan image versi sebelumnya untuk rollback.

Rollback aplikasi memakai image versi sebelumnya dan perintah compose yang
sama. Bila data tidak kompatibel, restore backup sebelum deploy ke storage
baru, jangan menimpa storage aktif. Rollback state agent memakai snapshot
agent dan hanya sesudah membaca docs/vpn-runbook.md.

## Insiden router dan pembayaran

Voucher tetap tersimpan lokal dengan status pending atau failed bila router
tidak terjangkau. Perbaiki koneksi router, lalu worker mencoba ulang dengan
backoff. Jangan membuat ulang batch yang sama sebelum memeriksa status
sinkronisasi.

Order pembayaran yang buktinya belum cocok tidak disetujui. Cocokkan lagi
nominal, waktu, dan riwayat merchant. Bila dana terbukti masuk tetapi order
tidak bisa diaktifkan, ikuti halaman pengembalian dana dan catat keputusan
admin pada order.
