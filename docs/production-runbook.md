# Runbook Produksi Mikhmon

Dokumen ini adalah deploy pack peluncuran Mikhmon v0.14.0. Host yang
disiapkan adalah Vandiza-server-02 yang sudah ada, dengan isolasi proyek,
jaringan, volume, environment, port, dan batas sumber daya sendiri.
Dokumen ini tidak mengizinkan deploy, pembelian host, atau perubahan
layanan lain di server-02. Keputusan tayang tetap menunggu Bagus.
Jangan pasang Mikhmon pada Vandiza-server-01 produksi Velonix.

## Keputusan terkunci 23 Desember 2026

1. Nama produk Mikhmon, alamat publik https://mikhmon.vandiza.com.
2. Endpoint VPN vpn.mikhmon.vandiza.com pada Vandiza-server-02.
   Mikhmon berjalan sebagai proyek terisolasi di host itu, terpisah dari
   Velonix produksi di server-01 dan dari layanan lain yang sudah ada
   di server-02. Belum dideploy, kapasitas dan bentrok port server-02
   wajib dibuktikan pada preflight sebelum deploy.
3. Standar Rp10.000 per bulan, Plus Remote Rp15.000 per bulan, masa coba
   gratis full 1 bulan (30 hari) mulai sesudah email pendaftaran terverifikasi, satu
   router untuk satu akun. Sebelum terverifikasi hanya halaman
   verifikasi, akun, dan bantuan yang terbuka.
4. Pembayaran satu QRIS statis ShopeePay Merchant untuk semua order,
   keputusan Bagus 24 Desember 2026. Total transfer adalah harga paket
   ditambah kode unik Rp1 sampai Rp999, unik di order terbuka dan karantina
   14 hari sesudah order tertutup. Pelanggan wajib isi nama pembayar dan
   mengunggah bukti. Admin mencocokkan nominal persis, nama, waktu, dan
   bukti terhadap riwayat merchant lalu memasukkan ID transaksi merchant
   yang tidak bisa dipakai ulang. Copy pelanggan tidak menyebut merchant
   di balik QR, cukup transfer persis jangan dibulatkan, tiga digit
   terakhir penanda order.
5. Verifikasi pembayaran dan bantuan pukul 08.00 sampai 21.00 WIB.
6. Email memakai domain Vandiza dengan SPF, DKIM, dan DMARC. Penyedia SMTP
   belum dipilih Bagus. Tanpa SMTP yang terbukti mengirim, akun baru
   tidak bisa memverifikasi email dan tidak bisa memulai trial, jadi
   SMTP adalah gerbang tayang, bukan pelengkap.
7. Halaman publik yang siap ditayangkan adalah halaman utama, /panduan,
   /syarat-layanan, /privasi, /refund, dan /kontak. Copy publik tidak
   menjanjikan jalur router yang belum terbukti pada perangkat fisik.

## Gerbang sebelum tayang

Semua butir ini wajib terbukti atau dikunci Bagus sebelum pengumuman publik.

1. Preflight Vandiza-server-02 lulus dan dicatat: kapasitas CPU, RAM,
   disk, dan inode cukup untuk batas container Mikhmon ditambah layanan
   yang sudah ada, port 8323 loopback, UDP 51820, dan TCP 1195 bila
   jalur OpenVPN akan dibuka tidak bentrok, subnet Docker 172.30.77.0/24
   tidak bentrok, folder proyek, volume, jaringan, user, dan aturan
   reverse proxy Mikhmon terpisah dari layanan lain, serta tidak ada
   perubahan pada layanan server-02 yang sudah berjalan.
2. DNS mikhmon dan vpn.mikhmon menunjuk IP publik Vandiza-server-02 dan
   berstatus DNS only.
3. HTTPS Caddy aktif dan sertifikat tidak kedaluwarsa dalam waktu dekat.
4. Kunci publik god Bagus dimasukkan admin. Kunci privat god tidak masuk
   aplikasi, agent, repo, chat, atau backup aplikasi.
5. Router fisik milik Bagus lulus uji API, profil, voucher jumlah kecil,
   hapus user, sinkronisasi, VPN, Winbox untuk Plus Remote, dan berkas login
   hotspot dari ponsel. Catat versi RouterOS dan hasil tiap uji.
6. Cetak voucher dan QR login terbukti pada printer serta kertas yang akan
   dipakai pelanggan.
7. ShopeePay Merchant terbukti aktif dan berkas QR statis aslinya terpasang
   di server pada MIKHMON_QRIS_STATIC_IMAGE di luar folder publik dan repo.
   Panel admin menampilkan QR statis terpasang. Satu order nyata nominal
   paket terkecil ditambah kode unik lulus alur pindai QR statis, transfer
   persis tanpa dibulatkan, nama penerima yang tampil di aplikasi pembayar
   dicatat dan MIKHMON_QRIS_MERCHANT_NAME disesuaikan, nominal persis dan
   nama pembayar serta ID transaksi terbaca di riwayat merchant, unggah
   bukti beserta nama pembayar, cocokkan riwayat, setujui satu kali, masa
   aktif bertambah satu kali, dan persetujuan ulang tidak menambah lagi.
   Uji juga nominal dibulatkan masuk pemeriksaan manual tanpa aktivasi.
8. Penyedia SMTP dipilih Bagus, SPF DKIM DMARC lulus, email verifikasi
   pendaftaran, kirim ulang verifikasi, reset kata sandi, dan notifikasi
   order sampai ke kotak masuk uji, tautan verifikasi memulai trial,
   reset mengeluarkan sesi lain, dan mailbox support dipantau.
   MIKHMON_BASE_URL production persis https://mikhmon.vandiza.com.
9. Backup keluar server berjalan, terenkripsi, dan restore drill lulus di
   lingkungan terisolasi.
10. Monitoring dan kanal alert dipilih, lalu alert uji benar benar diterima.
11. Isi panduan, syarat layanan, privasi, pengembalian dana, dan kontak
    dikunci Bagus pada 27 Desember 2026 pukul 15.44 WIB sebagai versi
    legal 2026.12.27.3, dicatat di docs/legal-terkunci-2026-12-27.md.
    Login Google menaikkan teks publik ke versi legal 2026.12.27.2, lalu gratis full 1 bulan menaikkan ke versi legal 2026.12.27.3.
    Versi baru itu wajib dikunci Bagus sebelum kredensial Google
    dipasang untuk publik.
    Copy pelanggan tidak menyebut merchant di balik QR dan tidak
    menjanjikan bantuan 24 jam atau tim besar, jam layanan tetap
    08.00 sampai 21.00 WIB. Mailbox support@vandiza.com tetap wajib
    dibuktikan bisa menerima dan dipantau sebelum tayang.
12. CI hijau pada commit yang sama dengan commit yang dideploy.
13. IP klien terbukti benar di belakang Caddy. Dari jaringan luar, buat
    percobaan masuk gagal dan periksa audit serta batas laju memakai IP
    publik penguji, bukan 172.30.77.1. Header forwarded palsu dari klien
    tidak mengubah IP yang tercatat. Faktor kedua admin adalah TOTP di
    aplikasi, keputusan Bagus 27 Desember 2026, dan
    MIKHMON_ADMIN_ACCESS_MODE=totp terbukti pada staging tertutup
    sebelum tayang publik.
14. Login Google hanya diaktifkan sesudah Bagus membuat OAuth client
    Web application, redirect URI persis
    https://mikhmon.vandiza.com/auth/google/callback terdaftar, client
    ID dan client secret tersimpan lewat jalur aman dan hanya terpasang
    pada environment aplikasi, versi legal 2026.12.27.3 untuk gratis full 1 bulan keputusan Bagus 27 Desember 2026 pukul 22.36 WIB, dan
    uji akun Google nyata lulus untuk akun baru, akun lama Gmail, akun
    lama email domain lain, email berbeda, admin TOTP, serta reset kata
    sandi. Selama kredensial kosong fitur nonaktif aman dan bukan
    penghalang login email kata sandi. Langkah persis ada di
    docs/login-google.md.

Catatan jujur saat deploy pack ini dibuat. Menu VPN Remote di dalam aplikasi
masih menyediakan pilihan jalur lama untuk router versi lama. Jalur itu belum
boleh dijanjikan ke pelanggan sebelum uji fisiknya lulus. Bagus perlu memilih
mengujinya sampai lulus atau menyembunyikan pilihan itu sebelum tayang.
Firewall port OpenVPN di bawah juga mengikuti keputusan itu.

## DNS persis

Buat record berikut pada zona vandiza.com sesudah IP publik
Vandiza-server-02 dibuktikan dari inventaris host. Nama pada panel DNS
biasanya ditulis relatif terhadap vandiza.com.

1. Type A, Name mikhmon, Value IP publik IPv4 Vandiza-server-02,
   TTL 300, Proxy DNS only.
2. Type A, Name vpn.mikhmon, Value IP publik IPv4 Vandiza-server-02
   yang sama, TTL 300, Proxy DNS only. Record ini wajib tanpa proxy
   karena VPN memakai UDP dan TCP langsung ke host.
3. Type AAAA hanya bila server-02 benar benar punya IPv6 publik,
   aplikasi dan firewall IPv6 sudah diuji, dan reverse proxy bisa
   menjawab lewat IPv6. Bila ragu, jangan buat AAAA.
4. Jangan buat record www untuk subdomain ini.
5. Periksa record CAA yang sudah ada pada vandiza.com dan mikhmon. Bila CAA
   membatasi penerbit sertifikat, pastikan letsencrypt.org diizinkan sebelum
   reverse proxy meminta sertifikat. Jangan menimpa CAA lama tanpa membaca isinya.
6. Jangan menimpa MX vandiza.com yang sudah ada. MX hanya diubah mengikuti
   petunjuk penyedia mailbox support yang aktif.

Verifikasi dari jaringan luar host:

    dig +short A mikhmon.vandiza.com
    dig +short A vpn.mikhmon.vandiza.com
    dig +short CAA mikhmon.vandiza.com
    dig +short CAA vandiza.com

Kedua record A wajib mengembalikan IP Vandiza-server-02, bukan IP
server-01 Velonix dan bukan IP proxy.

## Isolasi dan firewall di Vandiza-server-02

Server-02 adalah host bersama untuk layanan Vandiza lain. Mikhmon wajib
terisolasi, bukan mengambil alih host:

1. Folder proyek, berkas .env, image, container, volume storage, volume
   state VPN, jaringan Docker, log, backup lokal, dan timer Mikhmon
   terpisah dari layanan lain. COMPOSE_PROJECT_NAME tetap
   mikhmon-vandiza, subnet Docker dipin 172.30.77.0/24, dan batas CPU
   serta memori pada compose tidak dilonggarkan tanpa bukti kapasitas.
2. Aplikasi hanya terikat 127.0.0.1:8323, agent VPN hanya localhost,
   database dan volume tidak punya port publik. Reverse proxy yang
   sudah ada di server-02 hanya ditambah satu site mikhmon.vandiza.com
   sesudah konfigurasi lamanya dibaca dan dicadangkan. Jangan menimpa
   konfigurasi reverse proxy host dengan deploy/Caddyfile.example.
3. Jangan mengubah aturan SSH, firewall bawaan, hostname, zona waktu,
   paket sistem, atau layanan lain di server-02 sebagai bagian deploy
   Mikhmon. Perubahan host bersama butuh izin dan jendela terpisah.
4. Preflight mencatat layanan yang sudah berjalan, port yang sudah
   terikat, jaringan dan subnet Docker yang sudah ada, ruang disk dan
   inode, serta pemakaian CPU dan RAM. Bentrok 8323, UDP 51820,
   TCP 1195, atau subnet 172.30.77.0/24 menghentikan deploy sampai
   Bagus memilih penyesuaian. Port VPN tidak diganti diam diam karena
   script router dan copy pelanggan mengacu port yang dikunci.
5. Aturan firewall penyedia dan host yang sudah ada dibaca lebih dulu.
   Tambahan untuk Mikhmon hanya UDP 51820, dan TCP 1195 hanya bila
   jalur OpenVPN sudah lulus uji fisik dan Bagus mengizinkan menjualnya.
   TCP 80 dan 443 mengikuti reverse proxy host yang sudah ada. Jangan
   menjalankan contoh UFW host kosong pada server-02.

Port yang tidak dibuka ke internet untuk Mikhmon:

1. TCP 8323 aplikasi, hanya 127.0.0.1 untuk reverse proxy.
2. TCP 8797 agent VPN, hanya localhost.
3. TCP 8291 Winbox, hanya di dalam VPN tenant.
4. Port API router pelanggan, tidak dibuka pada server Mikhmon.
5. Database dan volume Docker, tidak ada port publik.

Catatan Docker. Port yang diterbitkan container dapat melewati sebagian
aturan firewall host. Karena itu binding pada compose adalah kontrol
utama. Sesudah deploy periksa dari host dan dari jaringan luar, lalu
buktikan layanan lama server-02 tetap sehat:

    sudo ss -lntup
    curl -fsS http://127.0.0.1:8323/readyz

Koneksi keluar yang dibutuhkan Mikhmon adalah DNS, NTP host, repositori
image atau paket yang disetujui, HTTPS untuk sertifikat dan backup,
serta port SMTP penyedia yang dipilih, umumnya TCP 587. Bila firewall
keluar diperketat, buka hanya tujuan dan port yang benar benar dipakai.

## Kapasitas server-02 yang wajib dibuktikan

Ini gerbang preflight, bukan izin mengubah host atau belanja.

1. Ruang bebas cukup untuk image, volume storage, backup lokal bergulir,
   log, dan pertumbuhan tenant tanpa menekan layanan server-02 lain.
2. CPU dan RAM bebas cukup untuk batas container aplikasi, worker, dan
   agent VPN pada beban tenant awal. Batas compose adalah pagar
   isolasi, bukan bukti kapasitas host.
3. IPv4 publik tetap, UDP 51820 tidak diblokir penyedia, dan TCP 1195
   hanya dibuka mengikuti gerbang OpenVPN.
4. Jam host dan NTP benar, zona aplikasi Asia/Jakarta, snapshot
   penyedia tidak menggantikan backup keluar server yang terenkripsi.
5. Mikhmon tidak digabung dengan Velonix produksi di server-01 dan
   tidak berbagi database, volume, secret, jaringan, atau environment
   dengan layanan lain di server-02.

## Urutan deploy di Vandiza-server-02

1. Minta izin deploy Bagus untuk jendela yang jelas. Jalankan preflight
   isolasi dan kapasitas di atas, catat IP publik, layanan lama, port,
   subnet, disk, dan kesehatan layanan server-02. Berhenti bila ada
   bentrok atau kapasitas tidak cukup.
2. Buat DNS persis seperti bagian DNS. Tunggu hasil dig dari jaringan
   luar benar sebelum meminta sertifikat.
3. Pastikan Docker, plugin compose, reverse proxy host, dan alat backup
   yang sudah ada versinya cukup. Jangan memasang ulang sistem operasi,
   mengubah hostname, atau memperbarui semua paket host sebagai bagian
   deploy Mikhmon.
4. Ambil repo Mikhmon pada commit atau tag release yang sudah lulus CI
   ke folder proyek khusus, misalnya /opt/mikhmon-vandiza, yang belum
   dipakai layanan lain. Jalur ambil repo mengikuti remote privat atau
   arsip release yang disetujui Bagus. Catat commit yang dideploy dan
   checksum arsip bila memakai arsip. Jangan mengarang alamat repo.
5. Salin .env.example menjadi .env di folder proyek itu, batasi
   izinnya, lalu isi nilai asli langsung di host:

       cd /opt/mikhmon-vandiza
       cp .env.example .env
       chmod 600 .env

6. Isi MIKHMON_IMAGE_TAG 0.14.0, alamat https://mikhmon.vandiza.com,
   endpoint vpn.mikhmon.vandiza.com, email admin yang dipantau, kata
   sandi admin unik minimal 14 karakter, MIKHMON_APP_KEY acak minimal
   32 karakter, dan token agent acak minimal 32 karakter. Contoh
   membuat nilai acak di host adalah openssl rand -hex 32. Simpan nilai
   rahasia di password manager Bagus. MIKHMON_VPN_BIND 0.0.0.0 hanya
   sesudah preflight port dan firewall lulus.
7. Isi SMTP sesudah penyedia dipilih Bagus dan checklist SMTP lulus.
   Deploy awal untuk uji teknis boleh berjalan dengan SMTP kosong,
   tetapi tayang publik tidak boleh sebelum email verifikasi dan reset
   terbukti sampai. MIKHMON_BASE_URL wajib persis
   https://mikhmon.vandiza.com pada production, skrip deploy menolak
   nilai lain dan aplikasi menolak membuat tautan email bila salah.
8. Isi profil deploy production di .env server sebelum deploy.
   MIKHMON_DEPLOY_PROFILE wajib production-vpn dan
   MIKHMON_PRODUCTION_COMPOSE_OVERRIDE wajib menunjuk berkas
   override production server yang tidak masuk Git, berisi jaringan
   internal 172.30.77.0/24, egress 172.30.78.0/24, app alamat tetap
   172.30.77.10, worker satu namespace app, dan proxy loopback ke app
   172.30.77.10:8080. Tanpa profil itu, atau dengan profil
   staging-vpn, deploy ditolak sebelum container disentuh agar
   topologi staging docker-compose.vpn.yml tidak terpasang di
   server-02. Urutan compose resmi adalah docker-compose.yml,
   override server, lalu docker-compose.production-vpn.yml, disusun
   scripts/compose_profile.sh untuk deploy, rollback, backup host,
   smoke, dan monitor. Jangan menyusun perintah compose production
   manual dari berkas staging.
   Jalankan deploy:

        ./scripts/deploy.sh
        curl -fsS http://127.0.0.1:8323/healthz
        curl -fsS http://127.0.0.1:8323/readyz

    Skrip deploy menolak secret contoh yang belum diganti, memberi
    peringatan bila SMTP kosong, memeriksa render compose production
    memuat alamat tetap app dan worker serta namespace app, membuat
    backup sebelum deploy bila container lama ada, membangun image,
    menyalakan agent aplikasi dan worker, lalu menunggu readiness.
9. Tambahkan site mikhmon.vandiza.com ke reverse proxy server-02 yang
   sudah ada dengan mengacu deploy/Caddyfile.example, sesudah
   konfigurasi lama dibaca dan dicadangkan. Validasi konfigurasi,
   reload, lalu buktikan site Mikhmon dan layanan lama sama sama sehat:

        curl -fsSI https://mikhmon.vandiza.com/
        curl -fsS https://mikhmon.vandiza.com/readyz

10. Buka dari ponsel dan desktop halaman utama, /panduan, /daftar,
    /masuk, /verifikasi-email, /syarat-layanan, /privasi, /refund, dan
    /kontak. Periksa harga, masa coba sesudah verifikasi email, jam
    layanan, batas satu router dan VPN, dan tidak ada teks yang
    menyebut merchant ke pelanggan atau menjanjikan fitur belum
    terbukti. Daftar akun uji internal, buktikan sebelum verifikasi
    menu trial, router, VPN, dan Langganan terkunci, lalu verifikasi
    dari email dan buktikan trial gratis full 1 bulan (30 hari) mulai hari itu.
11. Masuk admin, masukkan kunci publik god, buat tenant uji internal,
    dan jalankan gerbang router fisik, VPN, Winbox, berkas login, dan
    cetak.
12. Jalankan uji SMTP dan uji pembayaran nyata nominal terkecil.
13. Jalankan backup keluar server dan restore drill terisolasi.
14. Nyalakan monitoring, kirim alert uji, dan buktikan alert diterima.
15. Minta keputusan tayang Bagus. Pengumuman publik hanya sesudah
    keputusan itu.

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
   MIKHMON_MAIL_FROM mikhmon@vandiza.com, nama pengirim Vandiza Tech, dan
   MIKHMON_MAIL_HELO vandiza.com.
7. Uji pendaftaran baru sampai email verifikasi diterima, tautan membuka
   halaman verifikasi dengan kode terisi, tombol verifikasi memulai
   trial, dan tautan yang sama tidak bisa dipakai dua kali. Uji kirim
   ulang verifikasi, tautan lama gugur, lupa kata sandi, reset dari
   tautan email, sesi lain dikeluarkan sesudah reset dan sesudah ganti
   kata sandi, notifikasi order ke pelanggan, notifikasi order ke
   admin, dan notifikasi bukti bayar. Periksa header hasil autentikasi
   pada kotak masuk uji dan pastikan pesan tidak masuk spam.
8. Periksa antrean email tidak menumpuk. Email gagal yang berulang harus
   terlihat pada monitoring sebelum pelanggan mengeluh. Sesudah email
   verifikasi atau reset terkirim, isi email itu pada outbox wajib
   sudah terhapus dan hanya metadata pengiriman yang tertinggal.

Verifikasi DNS contoh:

    dig +short TXT vandiza.com
    dig +short TXT _dmarc.vandiza.com

Record DKIM diverifikasi pada nama selector persis dari penyedia.

## Gerbang verifikasi email, reset, dan sesi

Desain yang berlaku di aplikasi:

1. Akun baru belum terverifikasi, masa coba belum berjalan, dan hanya
   halaman verifikasi, akun, serta bantuan yang terbuka. Trial penuh,
   router nyata, sinkronisasi router, VPN, membuat order, unggah bukti,
   dan aktivasi pembayaran ditolak untuk akun belum terverifikasi,
   termasuk order lama dari sebelum gerbang ini ada.
2. Masa coba gratis full 1 bulan (30 hari) mulai pada hari email terverifikasi. Akun lama yang
   masa cobanya sudah pernah berjalan tidak mendapat masa coba kedua
   saat akhirnya memverifikasi email. Akun lama yang belum terverifikasi
   akan terkunci ke halaman verifikasi sesudah deploy gerbang ini, admin
   bisa mengirim ulang tautan verifikasi dari detail pelanggan.
3. Token verifikasi berlaku 24 jam, token reset berlaku 30 menit.
   Keduanya acak, hanya hash yang disimpan, sekali pakai, dan token
   lama gugur saat token baru diterbitkan. Token dikonsumsi lewat POST
   dari tombol pada halaman tujuan, jadi pemindai tautan layanan email
   tidak menghabiskan token hanya dengan membuka tautan.
4. Tautan email memakai fragment URL, bukan query string, jadi token
   tidak dikirim ke server saat halaman dibuka dan tidak masuk access
   log. Halaman memindahkan token ke formulir lalu menghapusnya dari
   bilah alamat. Caddy juga menghapus parameter token dari access log
   dan Apache mencatat jalur tanpa query string sebagai lapisan kedua
   untuk tautan lama.
5. Isi email verifikasi dan reset pada outbox dihapus sesudah terkirim,
   sesudah token kedaluwarsa, sesudah token terpakai, atau sesudah token
   digugurkan token baru. Worker juga membuang baris hash token sehari
   sesudah kedaluwarsa atau terpakai. Jangan menyalin isi outbox
   bertoken ke tiket, chat, atau log.
6. Respons pendaftaran, kirim ulang verifikasi, dan lupa kata sandi
   tidak membedakan email terdaftar dan tidak terdaftar. Pendaftaran
   dengan email yang sudah punya akun tidak membuat akun atau sesi
   baru, pemilik email diberi tahu lewat email. Kirim ulang dibatasi
   per alamat IP dan per email, reset juga dibatasi per alamat IP dan
   per email.
7. Reset kata sandi yang berhasil juga memverifikasi email dan memulai
   masa coba bila belum pernah mulai. Ini jalan pemilik email mengambil
   alih akun yang didaftarkan orang lain memakai emailnya.
8. Ganti kata sandi dari halaman akun dan reset kata sandi menaikkan
   versi sesi akun. Semua sesi lain dikeluarkan pada permintaan
   berikutnya. Sesi yang mengganti kata sandi tetap masuk, sesudah
   reset pelanggan masuk lagi dengan kata sandi baru. Sesi lama dari
   sebelum deploy gerbang ini tidak punya versi sesi dan akan
   dikeluarkan, pelanggan cukup masuk lagi.
9. Base URL production dikunci ke https://mikhmon.vandiza.com.
   Aplikasi mengabaikan header Host untuk tautan email dan menolak
   membuat tautan bila MIKHMON_BASE_URL production bukan nilai persis
   itu. Jangan mengubahnya untuk staging production, pakai
   MIKHMON_ENV=staging untuk staging. Nilai MIKHMON_ENV yang dikenal
   hanya production, staging, dan testing sesudah normalisasi trim
   dan huruf kecil. Kosong atau nilai tidak dikenal termasuk salah
   ketik diperlakukan production oleh gerbang keamanan, jadi test
   lokal wajib memasang MIKHMON_ENV=testing secara eksplisit.
10. Penyedia SMTP belum dipilih Bagus. Rekomendasi lama belum menjadi
    keputusan. Jangan membuat akun penyedia atau API key tanpa
    keputusan Bagus. Sesudah dipilih, kunci pengirim, SPF, DKIM, DMARC,
    batas kirim, dan cara membaca bounce, lalu buktikan email
    verifikasi dan reset sampai ke kotak masuk uji di luar Vandiza.

Bila pelanggan mengeluh email verifikasi tidak sampai, periksa status
antrean email dan bounce penyedia, minta pelanggan memeriksa spam dan
memakai kirim ulang dari halaman verifikasi, dan jangan meminta
pelanggan mengirim tautan atau kode verifikasi ke admin. Admin boleh
mengirim ulang dari detail pelanggan, tautan lama akan gugur.

## Login Google

Keputusan Bagus 27 Desember 2026 pukul 16.28 WIB. Rincian langkah
OAuth client dan pemasangan kredensial ada di docs/login-google.md.

1. Alur authorization code server side memakai PKCE S256, state,
   nonce, scope openid email profile, dan redirect URI production
   persis https://mikhmon.vandiza.com/auth/google/callback. ID token
   diverifikasi tanda tangan RS256 lewat JWKS Google, issuer,
   audience, masa berlaku, nonce, email terverifikasi, dan at_hash
   bila ada. Access token tidak disimpan dan refresh token tidak
   diminta.
2. Akun baru Google terverifikasi mulai trial gratis full 1 bulan (30 hari). Akun lama hanya
   ditautkan bila email sama persis. Penautan otomatis hanya Gmail dan
   Google Workspace dengan hd cocok. Email domain lain wajib masuk
   kata sandi dulu lalu menautkan dari halaman Akun, demi mencegah
   pengambilalihan akun. Subject Google adalah penanda identitas,
   email akun tidak diganti diam diam bila email Google berubah.
3. Login email kata sandi tetap cadangan. Reset kata sandi menghapus
   tautan Google lama. Admin Google berhenti pada sesi terbatas TOTP,
   penautan admin hanya dari sesi penuh sesudah TOTP, dan rotasi admin
   lewat environment menghapus tautan terkait.
4. Client secret hanya pada environment aplikasi Mikhmon, worker tidak
   menerimanya. Jangan commit, jangan kirim lewat chat, dan jangan
   tampilkan di log atau tangkapan layar. Audit tidak memuat code,
   token, secret, atau subject polos. Caddy menghapus code dan state
   dari access log.
5. Client ID dan client secret sama sama kosong berarti fitur
   nonaktif aman, tombol tidak tampil, dan route Google menolak tanpa
   sesi. Konfigurasi sebagian atau tidak valid ditolak skrip deploy.
   Menonaktifkan darurat cukup mengosongkan keduanya lalu deploy ulang
   atau restart aplikasi sesuai prosedur, tautan lama tetap tersimpan.

## Trusted proxy, rate limit, dan pengerasan admin

Alamat IP klien dan skema HTTPS hanya dipercaya dari proxy eksplisit.

1. Caddy di host adalah satu satunya pintu publik HTTP. Caddy menulis
   ulang X-Forwarded-For dari alamat TCP langsung dan
   X-Forwarded-Proto dari skema koneksinya, header kiriman klien tidak
   diteruskan. DNS mikhmon wajib DNS only pada rancangan ini.
2. Aplikasi hanya membaca header forwarded bila alamat TCP langsung
   termasuk MIKHMON_TRUSTED_PROXIES. Nilai produksi adalah
   172.30.77.1/32,127.0.0.1/32,::1/128. Alamat pertama adalah gateway
   jaringan Docker yang dipin compose pada subnet 172.30.77.0/24,
   karena Caddy host mencapai aplikasi lewat port terbit Docker dan
   alamat itulah yang terlihat aplikasi. Loopback untuk jalan tanpa
   Docker di belakang Caddy host yang sama. Konfigurasi lama
   MIKHMON_TRUST_PROXY tidak lagi dipercaya dan skrip deploy menolak
   production tanpa daftar eksplisit atau dengan rentang semua alamat.
3. Bila subnet 172.30.77.0/24 bentrok dengan jaringan host, deploy
   gagal terlihat. Ganti subnet dan gateway pada compose dan alamat
   gateway pada MIKHMON_TRUSTED_PROXIES bersamaan, lalu buktikan lagi
   IP klien dari jaringan luar. Jangan memperlebar daftar tepercaya
   menjadi rentang Docker atau rentang penyedia mana pun.
4. Bila nanti Cloudflare atau proxy lain ditaruh di depan Caddy,
   rancangan ini wajib ditinjau ulang dulu. Menambah rentang Cloudflare
   ke daftar tepercaya tanpa mengunci asal ke Cloudflare dan tanpa
   memvalidasi token akses membuka pemalsuan IP dan identitas admin.
5. MIKHMON_OWN_IPS wajib diisi pada production dengan IP publik host
   dan IP container atau jaringan internal host yang dikenal, pisah
   koma tanpa CIDR. Alamat pada daftar ini ditolak sebagai tujuan
   router, melengkapi penolakan alamat privat, loopback, CGNAT, dan
   metadata cloud, agar tenant tidak mengarahkan koneksi API router
   ke server sendiri. Skrip deploy production menolak bila kosong,
   dan /readyz memberi peringatan bila kosong atau tidak valid tanpa
   menampilkan nilai IP-nya. Perbarui daftar ini bila IP publik atau
   alamat internal host berubah, lalu deploy ulang dan periksa
   /readyz tidak lagi memuat peringatan itu.

Batas laju endpoint mahal berlaku per akun dan per IP klien sekaligus,
pemeriksaan dan pencatatannya atomik. Yang dibatasi antara lain
refresh paksa router, generate voucher menurut jumlah permintaan dan
jumlah voucher, sinkronisasi ulang, cetak batch, export laporan,
backup router, uji koneksi router, buat dan rotasi serta cabut VPN,
unduh konfigurasi owner, buat order, unggah bukti bayar, unduh berkas
pembayaran dan tema login, pendaftaran, kirim ulang verifikasi, reset
kata sandi, konfirmasi kata sandi admin, dan aksi sensitif admin.
Refresh paksa yang melewati batas menampilkan data cache terakhir,
endpoint lain menjawab dibatasi dan meminta menunggu. Batas ini
melindungi router pelanggan dan server, bukan kuota paket. Naikkan
hanya dengan bukti kebutuhan operator nyata dan catat alasannya.

Panel admin tunggal dikeraskan sebagai berikut.

1. Sesi admin maksimal 12 jam sejak masuk. Akun suspend, tenant maupun
   admin, sesinya dicabut pada permintaan berikutnya. Suspend
   pelanggan juga menaikkan versi sesi dan menggugurkan token reset
   serta verifikasi yang belum dipakai, mengaktifkan kembali tidak
   menghidupkan sesi lama.
2. Semua aksi sensitif admin, menyetujui atau menolak pembayaran,
   mengubah langganan dan paket, suspend, kirim tautan reset dan
   verifikasi, serta mengubah VPN pelanggan, hanya berjalan sesudah
   Konfirmasi kata sandi admin pada kartu konfirmasi. Konfirmasi
   berlaku 10 menit untuk sesi dan versi sesi yang sama.
3. Rotasi god meminta kata sandi admin segar, kode TOTP segar pada mode
   totp, dan centang persetujuan eksplisit Bagus, tidak cukup jendela
   konfirmasi. Replay kode TOTP yang sama ditolak. Panel menampilkan
   sidik kunci god aktif. Sidik adalah SHA-256 byte kunci publik yang
   dikelompokkan, bandingkan dengan sidik dari perangkat Bagus sebelum
   menyetujui. Audit mencatat admin, generasi, sidik lama, dan sidik
   baru, termasuk bila agent belum mengonfirmasi penerapan. Kunci yang
   sama dengan kunci aktif ditolak. Private key god tetap tidak masuk
   aplikasi, agent, repo, chat, atau backup aplikasi.
4. Faktor kedua admin adalah TOTP di aplikasi, keputusan Bagus
   27 Desember 2026. MIKHMON_ADMIN_ACCESS_MODE=totp adalah mode normal
   dan wajib terbukti di staging tertutup sebelum tayang publik. Mode
   off hanya darurat sementara dari environment server, mode lain
   ditolak skrip deploy dan menutup login admin serta panel. Kata sandi
   admin tetap wajib unik, minimal 14 karakter pada production,
   disimpan di password manager Bagus, dan tidak dipakai ulang.
5. Pada mode totp, kata sandi benar hanya membuat sesi terbatas.
   Admin yang belum aktivasi diarahkan ke halaman aktivasi untuk
   memindai QR otpauth atau memasukkan secret manual, secret pending
   terenkripsi dan kedaluwarsa 10 menit. Admin yang sudah aktif
   diarahkan ke halaman verifikasi yang berlaku 5 menit. Panel, berkas
   pembayaran admin, dan aksi admin tidak terbuka sebelum kode TOTP
   atau recovery code terbukti. TOTP memakai SHA1, 6 digit, langkah
   30 detik, jendela plus minus 1 langkah, dan replay kode yang sama
   ditolak. Pastikan jam server dan ponsel authenticator sinkron NTP.
6. Aktivasi yang terkonfirmasi membuat 10 recovery codes yang hanya
   ditampilkan sekali pada halaman no-store. Simpan di password
   manager atau tempat aman terpisah, centang pengakuan sudah disimpan,
   baru panel terbuka. Recovery code hanya bisa dipakai sekali dan
   pemakaiannya mewajibkan aktivasi TOTP baru sebelum panel, secret dan
   recovery lama digugurkan sesudah aktivasi baru terkonfirmasi.
   Regenerasi recovery codes dari panel meminta kata sandi segar dan
   kode TOTP segar, menggugurkan kode lama, dan menampilkan kode baru
   sekali. Tidak ada tombol mematikan TOTP dari panel.
7. Secret TOTP disimpan terenkripsi AES-GCM dengan MIKHMON_APP_KEY dan
   recovery codes hanya sebagai hash HMAC dengan kunci yang sama.
   Kehilangan atau mengganti MIKHMON_APP_KEY membuat secret lama tidak
   bisa dibuka dan recovery codes tidak cocok, jadi kunci itu wajib ada
   di password manager Bagus dan ikut rencana pemulihan backup.
   Sesudah restore backup lama, regenerasi recovery codes dari panel
   sebelum layanan dibuka, karena recovery code yang sudah terpakai
   sesudah backup itu bisa hidup lagi pada data hasil restore. Bila
   secret TOTP ikut berganti sejak backup, aktivasi ulang lewat
   recovery atau reset darurat CLI. Audit
   mencatat aktivasi, login berhasil dan gagal, recovery dipakai,
   regenerasi, dan reset darurat, tanpa secret dan tanpa kode.
8. Bila authenticator dan semua recovery codes hilang, reset darurat
   hanya lewat akses shell server Bagus atau operator berwenang, di
   dalam container aplikasi pada host Mikhmon, dengan email admin aktif
   dan konfirmasi eksplisit persis seperti ini. Jangan buat rute web
   untuk reset dan jangan kirim secret atau kode lewat chat.

       php scripts/admin_totp_reset.php --email=admin@vandiza.com --konfirmasi=RESET-TOTP-ADMIN

   Sesuaikan email dengan admin aktif. Reset menghapus TOTP dan
   recovery codes, mencabut sesi lama, dan mencatat audit
   admin_totp_reset_darurat. Sesudah itu mode totp tetap memaksa
   aktivasi ulang pada login berikutnya. Reset ini tidak mengubah god
   VPN. Bila shell server tidak bisa diakses, mode off dari environment
   server hanya jalan darurat sementara untuk masuk dan memeriksa,
   lalu kembalikan ke totp dan aktivasi ulang.

Rotasi admin lewat environment adalah prosedur resmi mengganti admin.

1. Siapkan email admin baru khusus, bukan email tenant, dan kata sandi
   baru unik minimal 14 karakter di password manager Bagus. Jangan
   kirim kata sandi lewat chat dan jangan commit environment.
2. Ganti MIKHMON_ADMIN_EMAIL dan MIKHMON_ADMIN_PASSWORD pada .env host,
   lalu deploy. Aplikasi membuat admin baru dan pada saat yang sama
   menonaktifkan admin lama, perannya diturunkan, statusnya disuspend,
   sesinya dicabut, dan tokennya digugurkan. TOTP dan recovery codes
   admin lama dan akun tujuan dihapus, jadi admin baru wajib aktivasi
   TOTP sendiri. Tidak ada admin kedua yang tertinggal hidup. Audit
   mencatat admin_env_dinonaktifkan.
3. Masuk dengan admin baru, aktivasi TOTP, simpan recovery codes,
   konfirmasi kata sandi, periksa panel, pembayaran menunggu, dan sidik
   god. Buktikan email dan kata sandi admin lama ditolak.
4. Mengganti hanya MIKHMON_ADMIN_PASSWORD untuk email yang sama juga
   rotasi resmi. Hash diganti dan semua sesi admin lama dicabut pada
   permintaan berikutnya, admin masuk lagi dengan kata sandi baru lalu
   kode TOTP yang sama seperti sebelumnya karena TOTP dipertahankan.
   Audit mencatat admin_env_rotasi_kata_sandi.
5. Email environment milik akun tenant ditolak keras dan aplikasi
   menolak jalan sampai environment diperbaiki. Akun tenant tidak
   pernah naik menjadi admin diam diam.
6. Rotasi balik ke email admin lama yang pernah dinonaktifkan rotasi
   environment memulihkan akun itu sebagai admin dengan kata sandi
   environment yang baru, dan menonaktifkan admin penggantinya.
   Pengecualian ini hanya untuk bekas admin yang masih suspend dan
   tercatat pada audit, bukan akun tenant biasa.
7. Mengosongkan environment admin tidak menghapus admin yang sudah
   ada. Untuk mengunci admin yang dicurigai bocor, rotasi email dan
   kata sandi lewat environment seperti di atas, jangan hanya
   mengosongkan nilai. Admin yang disuspend manual tidak dihidupkan
   lagi oleh environment, jalan keluarnya rotasi email admin.

## Pembayaran QRIS statis kode unik pada jam layanan

Pasang berkas QR statis merchant hanya di server, jangan masuk repo dan
jangan kirim lewat chat. Jalur bawaan adalah
storage/payment_qr/qris-statis.png di volume storage agar ikut backup
aplikasi. Di host, salin berkas lewat jalur aman yang disetujui Bagus ke
volume storage, batasi izin berkas, lalu buka panel admin dan buktikan
status QRIS statis terpasang. Bila status belum terpasang, pelanggan
melihat kode pembayaran sedang disiapkan dan diminta tidak transfer dulu.
Sesudah restore backup, buktikan lagi berkas QR statis ada dan statusnya
terpasang sebelum membuka pembayaran.

Alur tiap order:

1. Pelanggan membuat order di menu Langganan. Sistem mengalokasikan kode
   unik Rp1 sampai Rp999 yang tidak dipakai order terbuka lain dan tidak
   sedang karantina. Total order adalah harga paket ditambah kode unik,
   order berlaku 24 jam. Standar satu bulan totalnya Rp10.001 sampai
   Rp10.999 dan Plus Remote satu bulan Rp15.001 sampai Rp15.999.
2. Pelanggan memindai QR statis yang sama untuk semua order, memeriksa
   nama penerima, lalu transfer persis total order. Copy pelanggan
   menekankan jangan dibulatkan, tiga digit terakhir adalah penanda order.
3. Pelanggan wajib isi nama pembayar persis seperti pada aplikasi
   pembayaran dan mengunggah bukti. Berkas bukti yang sama tidak bisa
   dipakai order lain, termasuk sesudah order ditolak atau bukti diganti.
4. Admin membuka antrean order pada jam layanan. Order pemeriksaan manual
   tampil paling atas, lalu menunggu verifikasi, lalu menunggu pembayaran.
   Cocokkan nominal persis, nama pembayar, waktu transaksi, dan bukti
   terhadap riwayat ShopeePay Merchant. Bukti gambar saja tidak cukup.
5. Saat menyetujui, admin wajib memasukkan ID transaksi merchant, nominal
   di riwayat, nama pembayar di riwayat, dan waktu transaksi dari riwayat
   merchant. ID transaksi yang sudah pernah dipakai order lain ditolak.
   Nama di riwayat yang terpotong atau tertopeng boleh disetujui bila
   memang orang yang sama, tetapi admin wajib menulis catatan pemeriksaan.
6. Nominal tidak sama dengan total order, nama tidak cocok tanpa catatan,
   waktu transaksi sebelum order dibuat, ID transaksi dipakai ulang, atau
   bukti tidak terdaftar untuk order itu membuat order masuk pemeriksaan
   manual. Masa aktif tidak bertambah. Pelanggan menerima email agar tidak
   membayar lagi. Admin menyelesaikan pemeriksaan manual dengan menyetujui
   memakai data riwayat yang benar, menolak dengan alasan yang aman untuk
   pelanggan, atau mengikuti halaman pengembalian dana bila dana terbukti
   masuk tetapi order tidak bisa diaktifkan. Catat keputusan pada order.
7. Persetujuan bersifat idempotent. Menekan setujui dua kali, termasuk
   dengan ID transaksi yang sama, tidak menambah masa aktif dua kali.
   Persetujuan ulang dengan ID transaksi lain pada order lunas ditolak dan
   teraudit.
8. Order yang belum ada buktinya kedaluwarsa sendiri sesudah 24 jam. Order
   yang buktinya sudah masuk tidak kedaluwarsa sendiri, admin yang
   memutuskan setujui, pemeriksaan manual, atau tolak. Kode unik order
   lunas, ditolak, dan kedaluwarsa masuk karantina 14 hari sebelum boleh
   diberikan ke order baru. Masa karantina diatur
   MIKHMON_QRIS_CODE_QUARANTINE_DAYS dan hanya diubah atas keputusan Bagus.
9. Penolakan memakai alasan yang aman untuk pelanggan dan tidak menyebut
   merchant di balik QR.
10. Di luar pukul 08.00 sampai 21.00 WIB, order dan bukti menunggu jam
    layanan berikutnya. Halaman publik dan menu Langganan sudah menulis jam
    ini.

## Legal, retensi, hapus akun, dan refund

Halaman publik adalah janji ke pelanggan. Operasi di bawah ini menjaga
janji itu tetap benar. Copy pelanggan tidak menyebut merchant di balik
QR, tidak menjanjikan bantuan 24 jam atau tim besar, dan selalu menulis
jam layanan 08.00 sampai 21.00 WIB untuk verifikasi pembayaran dan
bantuan. Nama merchant hanya untuk admin, runbook, dan catatan internal.
Batas paket yang dijanjikan adalah satu akun satu router, Standar
hanya VPN router untuk API, Plus Remote menambah satu akses owner
Winbox dan API router sendiri. Pelanggan salah nominal diminta jangan
menambah kekurangan dan jangan membayar lagi sebelum pemeriksaan.

### Retensi yang benar sekarang

1. Isi outbox email verifikasi dan reset dihapus sesudah terkirim,
   kedaluwarsa, terpakai, atau digugurkan token baru. Metadata
   pengiriman dan isi email non sensitif belum dibersihkan otomatis.
2. Hash token verifikasi dan reset dibuang worker sehari sesudah
   kedaluwarsa atau terpakai. Catatan percobaan masuk dan rate limit
   dibuang sesudah 7 hari.
3. Bukti pembayaran, hash bukti, ID transaksi merchant, catatan order,
   dan audit log belum dibersihkan otomatis. Semuanya dipakai untuk
   verifikasi, pembukuan, anti pakai ulang, dan sengketa. Menghapus
   hash bukti atau ID transaksi lebih awal membuka pakai ulang, jadi
   jangan hapus manual tanpa keputusan retensi tertulis.
4. Backup lokal bergulir mengikuti MIKHMON_BACKUP_RETENTION_DAYS,
   bawaannya 14 hari, selalu menyisakan MIKHMON_BACKUP_KEEP_MIN,
   bawaannya 3. Backup lokal memuat database, bukti pembayaran, dan QR
   statis. Retensi backup luar server belum dikunci Bagus.
5. Data akun dan tenant tidak dihapus otomatis saat masa aktif berakhir
   atau akun tidak aktif. Jadwal hapus akun tidak aktif belum dikunci
   Bagus, jangan menjanjikan penghapusan otomatis ke pelanggan.

Versi legal 2026.12.27.1 mengunci halaman privasi pada tujuan dan
kategori retensi tanpa angka retensi akhir. Angka masa simpan akhir
bukti pembayaran, hash bukti dan ID transaksi, audit log, metadata
outbox dan isi email non sensitif, akun tidak aktif, serta backup luar
server belum dijanjikan ke pelanggan. Bila kelak angka itu dipilih,
pembersihan otomatis dan testnya dibuat lebih dulu, lalu versi legal
dinaikkan sebelum angka ditulis ke halaman privasi.

### Permintaan hapus akun dan data

Belum ada tombol hapus akun mandiri dan belum ada aksi hapus akun di
panel admin. Penanganan manual wajib mengikuti urutan ini dan hanya
pada jam layanan, kecuali penutupan akses darurat karena penyalahgunaan:

1. Terima permintaan dari email akun. Bila pengirim bukan email akun,
   jangan buka data akun, minta pemilik email akun yang mengirim.
   Jangan meminta kata sandi, tautan token, secret router, atau berkas
   VPN. Catat tanggal permintaan, email akun, dan hasil verifikasi
   kepemilikan pada catatan operasi di luar isi email pelanggan.
2. Periksa order terbuka, pembayaran pemeriksaan manual, refund yang
   belum selesai, dan sengketa. Selesaikan atau catat alasan penundaan
   penghapusan bagian pembayaran. Sampaikan ke pelanggan bagian mana
   yang masih disimpan dan untuk tujuan apa.
3. Tutup akses lebih dulu: suspend akun agar sesi dicabut dan VPN
   dibekukan, lalu cabut peer VPN tenant mengikuti docs/vpn-runbook.md.
   Buktikan login ditolak dan peer tidak aktif sebelum menghapus data.
4. Buat backup keadaan sebelum penghapusan hanya bila dibutuhkan untuk
   keselamatan operasi, tandai backup itu memuat akun yang akan dihapus
   dan tanggal retensinya. Jangan memakai backup itu untuk
   menghidupkan akun lagi.
5. Hapus data operasional layanan aktif dengan prosedur teknis yang
   ditinjau Bagus untuk akun itu: database tenant, secret router dan
   VPN, alokasi VPN, token verifikasi dan reset, antrean email dan
   sinkronisasi milik akun, serta berkas bukti yang masa simpannya
   sudah lewat. Jangan menghapus catatan order, hash bukti, ID
   transaksi, atau audit yang masih dalam masa simpan yang dikunci.
   Belum ada script hapus akun, jadi jangan mengarang perintah hapus
   massal di server. Pekerjaan script atau panel admin hapus akun
   butuh keputusan Bagus, test tenant owner dan non owner, dan bukti
   restore tidak menghidupkan akun terhapus.
6. Catat hasil pada audit atau catatan operasi tanpa menyalin data
   pribadi yang baru dihapus: tanggal, akun yang ditutup, kategori
   data yang dihapus, kategori yang disimpan, dan tanggal backup
   terakhir yang masih memuat akun itu akan terhapus retensi.
7. Kabari pelanggan lewat email akun bahwa akses dan data operasional
   layanan aktif sudah dihapus, catatan tertentu masih disimpan untuk
   pembukuan, keamanan, atau sengketa, dan salinan backup terhapus
   mengikuti retensi. Ingatkan data pada router pelanggan tidak ikut
   terhapus.
8. Sesudah restore backup lama karena gangguan, terapkan lagi daftar
   akun terhapus sebelum layanan dibuka. Daftar itu hanya memuat
   penanda minimum untuk mencegah akun hidup lagi dan disimpan
   terpisah dari backup aplikasi.

Versi legal 2026.12.27.1 menerima SOP manual ini dan tidak
menjanjikan batas hari penyelesaian, trial ulang untuk email yang
sama, atau angka masa simpan sesudah hapus akun.

### Salah nominal, bayar dua kali, dan refund

1. Pelanggan diminta berhenti membayar. Jangan menyuruh menambah
   kekurangan, membayar ulang, atau membuat order pengganti sebelum
   riwayat merchant diperiksa. Minta referensi order, nama pembayar,
   total persis tiap pembayaran, tanggal dan jam bayar, dan bukti tiap
   pembayaran.
2. Cocokkan tiap pembayaran ke riwayat merchant: nominal persis, nama
   pembayar, waktu, dan ID transaksi. Bukti gambar saja tidak cukup.
   Pastikan ID transaksi dan hash bukti belum pernah dipakai order
   lain. Catat keputusan pada order atau catatan operasi.
3. Nominal persis dan cocok: setujui lewat panel admin, masa aktif
   bertambah satu kali. Persetujuan ulang tidak menambah lagi.
4. Salah nominal tetapi dana terbukti masuk dan belum pernah dipakai:
   order tetap pemeriksaan manual. Admin tidak menyetujui order itu
   seolah nominalnya persis. Pilihan hasil adalah refund, atau
   aktivasi manual perpanjangan dengan catatan wajib yang menyebut
   referensi order, nominal terbukti, dan ID transaksi, lalu order
   ditolak dengan alasan aman agar kode unik masuk karantina. Pilihan
   aktivasi manual untuk nominal kurang, nominal lebih, dan order
   kedaluwarsa butuh keputusan Bagus yang konsisten sebelum tayang.
5. Bayar dua kali: satu pembayaran cocok dipakai masa aktif, kelebihan
   yang terbukti masuk dan belum pernah dipakai direfund atau, dengan
   persetujuan pelanggan, dipakai perpanjangan berikutnya lewat
   perpanjangan manual bercatatan. Jangan memakai bukti atau ID
   transaksi yang sama untuk order lain.
6. Dana tidak terbukti masuk, bukti tidak cocok, atau transaksi sudah
   pernah dipakai: jangan aktifkan dan jangan refund dari bukti itu.
   Tolak atau tetap pemeriksaan manual dengan alasan aman untuk
   pelanggan, tanpa menyebut merchant di balik QR.
7. Refund hanya ke sumber pembayaran bila memungkinkan, atau rekening
   atas nama pembayar yang sudah diperiksa. Catat referensi order,
   nominal refund, tujuan tanpa menyimpan data rekening lebih dari
   yang dibutuhkan, tanggal kirim, dan bukti kirim refund. Kabari
   pelanggan lewat email, waktu sampai bergantung penyedia dan bank.
8. Gangguan besar dari sisi Vandiza dapat diganti perpanjangan masa
   aktif atau refund sebanding. Catat lama gangguan, akun terdampak,
   dan dasar hitungan. Ambang gangguan dan rumus ganti rugi belum
   dikunci Bagus.

Versi legal 2026.12.27.1 mengunci keputusan refund di
docs/legal-terkunci-2026-12-27.md. Halaman refund tidak menulis batas
hari pengajuan, target hari penyelesaian, potongan biaya, nominal
minimum, atau rumus ganti rugi gangguan, dan admin tidak
menjanjikannya di chat atau email.

### Keputusan legal terkunci

Bagus mengunci teks panduan, syarat layanan, privasi, refund, dan
kontak pada 27 Desember 2026 pukul 15.44 WIB sebagai versi legal
2026.12.27.1. Ringkasan keputusan refund dan batas layanan ada di
docs/legal-terkunci-2026-12-27.md. Penguncian ini tidak menyatakan uji
router fisik atau uji uang nyata lulus dan tidak membuka publik.
Mailbox support@vandiza.com tetap wajib dibuktikan bisa menerima dan
dipantau pada jam layanan sebelum tayang. Login Google menaikkan teks
publik ke versi legal 2026.12.27.2, lalu gratis full 1 bulan menaikkan ke versi legal 2026.12.27.3. Versi sebelumnya dikunci Bagus
27 Desember 2026 pukul 17.06 WIB.

## Backup keluar server

Backup aplikasi dari scripts/backup.php mencakup database pusat, database
tenant, berkas QR statis merchant di folder payment_qr, berkas bukti
pembayaran, dan manifest checksum. Database pusat memuat hash bukti dan ID
transaksi merchant yang sudah dipakai, jadi backup itu bagian dari
perlindungan anti pakai ulang dan wajib ikut restore drill.
Backup itu tidak mencakup state agent VPN, berkas .env, MIKHMON_APP_KEY,
konfigurasi reverse proxy server-02, atau commit repo. Semua bagian
itu wajib ikut rencana pemulihan.

Aturan backup:

1. Backup aplikasi berjalan harian, disarankan pukul 02.30 WIB, lalu salinannya
   dikirim keluar server pada hari yang sama.
2. Tujuan backup berada di penyedia atau akun berbeda dari
   Vandiza-server-02,
   terenkripsi sebelum atau saat dikirim, dan aksesnya terbatas. Restic ke
   penyimpanan objek atau server backup terpisah adalah pola yang disarankan.
   Kata sandi restic disimpan di password manager, bukan di repo dan bukan
   hanya di server-02.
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

Alur backup lengkap dari host sejak 1 Januari 2027 otomatis lewat
mikhmon-backup.timer harian 02.30 WIB, manualnya:

    cd /opt/mikhmon-production/app
    ./scripts/backup_host.sh harian

Script backup host memilih profil compose yang sama dengan deploy dari
.env server, profil production wajib production-vpn plus
MIKHMON_PRODUCTION_COMPOSE_OVERRIDE menunjuk
/opt/mikhmon-production/app/docker-compose.production.yml, jadi
perintah compose staging tidak pernah dipakai di production. Bundle
berisi backup aplikasi, state agent VPN, host/.env termasuk
MIKHMON_APP_KEY, override production, deploy-state, dan unit systemd,
terenkripsi GPG kunci publik recovery Mikhmon lalu terkirim rsync
rrsync write only ke Vandiza Lab /home/friday/mikhmon-backups.
Plaintext tidak tertinggal di host. Rincian, fingerprint kunci, dan
drill ada di docs/backup-restore-rollback-monitoring.md. Nama volume
production nyata mikhmon-production_storage dan
mikhmon-production_vpn_state.

Jangan pernah mengirim backup berisi database tenant, bukti pembayaran, state
agent, atau .env ke penyimpanan publik atau tautan yang bisa dibuka siapa
saja.

## Restore drill

Restore drill wajib bulanan dan sesudah perubahan besar pada backup.

1. Ambil backup luar server terbaru ke lingkungan terisolasi yang tidak
   memakai DNS produksi dan tidak terhubung ke router pelanggan.
2. Verifikasi manifest dan integrity database:

       php scripts/restore.php --verify folder-backup

3. Restore hanya ke folder storage kosong atau baru. Path manifest
   disanitasi, hitungan isi dicocokkan, penyalinan atomik, laporan isi
   ditulis ke RESTORE-REPORT.json, dan antrean lama ditahan secara bawaan
   sampai operator memeriksa dan melepasnya:

       php scripts/restore.php folder-backup folder-storage-baru
       php scripts/queue_status.php

4. Jalankan salinan aplikasi terisolasi dengan MIKHMON_APP_KEY yang sama dari
   password manager, port lokal berbeda, dan SMTP dimatikan agar email uji
   tidak terkirim ke pelanggan.
5. Buktikan login admin, login tenant uji, jumlah akun, order terakhir,
   voucher tenant uji, dan halaman Langganan terbaca. Terapkan lagi
   daftar akun terhapus dan buktikan akun itu tidak hidup lagi sebelum
   antrean dilepas atau layanan dibuka.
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

Kanal alert production sejak 1 Januari 2027 adalah email SMTP Resend
aplikasi ke admin, checker scripts/monitor_check.sh tiap lima menit
lewat mikhmon-monitor.timer dan scripts/alert_notify.sh mengirim CRIT
nyata dengan penahan pengulangan 30 menit, alert uji terbukti masuk
Gmail admin. Telegram bisa ditambah Bagus di /etc/mikhmon/monitor.env
dan menang atas email. Rincian di
docs/backup-restore-rollback-monitoring.md. Brief gangguan yang pulih sendiri cukup masuk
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
8. Antrean email gagal atau mati, email verifikasi atau reset yang tidak terkirim, dan akun belum terverifikasi yang menumpuk.
9. Order menunggu QR atau menunggu verifikasi lebih dari 60 menit pada jam
   layanan.
10. Galat 5xx pada log reverse proxy server-02 untuk site Mikhmon dan
    log aplikasi yang melonjak.
11. Percobaan masuk gagal yang melonjak dari satu sumber.
12. Handshake VPN tenant uji internal dan status agent sesudah reboot host.
13. Pembaruan keamanan sistem dan image yang tertunda terlalu lama.

Sesudah reboot server-02, buktikan reverse proxy, Docker, agent,
aplikasi, worker, firewall, VPN tenant uji, dan layanan lama server-02
kembali tanpa campur tangan manual yang tidak tercatat. Alert di luar
jam layanan tidak mengubah janji bantuan ke pelanggan, yang tetap
08.00 sampai 21.00 WIB.

## Deploy berikutnya dan rollback

1. Pastikan CI hijau pada commit tujuan.
2. Jalankan ./scripts/deploy.sh. Script mencatat image berjalan, menahan
   antrean, backup dan verifikasi gagal tertutup, membangun image bertag
   versi-commit, smoke test, lalu rollback otomatis bila smoke gagal.
   Catatan tag, ID image aplikasi dan agent, commit, dan path backup
   ada di deploy-state. Deploy production wajib bukti commit
   eksplisit MIKHMON_GIT_COMMIT hex 7 sampai 40 atau berkas
   .git-commit, folder production bukan git.
3. Periksa login admin, tenant uji, agent, log, dan antrean sinkronisasi
   secara manual sesudah smoke test lulus.
4. Simpan image versi sebelumnya untuk rollback, jangan hapus sebelum masa
   rollback yang disepakati lewat.

Rollback manual memakai ./scripts/rollback.sh ke image sebelumnya yang
tercatat, dengan backup keadaan sekarang lebih dulu. Bila data tidak kompatibel, restore backup sebelum deploy ke storage
baru, jangan menimpa storage aktif. Rollback state agent memakai snapshot
agent dan hanya sesudah membaca docs/vpn-runbook.md.

## Insiden router dan pembayaran

Voucher tetap tersimpan lokal dengan status pending atau failed bila router
tidak terjangkau. Perbaiki koneksi router, lalu worker mencoba ulang dengan
backoff. Jangan membuat ulang batch yang sama sebelum memeriksa status
sinkronisasi.

Order pembayaran yang buktinya belum cocok tidak disetujui dan masuk
pemeriksaan manual. Cocokkan lagi nominal persis, nama pembayar, waktu,
bukti, dan riwayat merchant. Jangan mengaktifkan masa aktif dari bukti
gambar saja dan jangan memakai ID transaksi atau bukti yang sudah pernah
dipakai order lain. Salah nominal, bayar dua kali, dan bayar order
kedaluwarsa mengikuti SOP legal dan refund di atas, pelanggan diminta
tidak membayar lagi. Bila dana terbukti masuk tetapi order tidak bisa
diaktifkan, ikuti halaman pengembalian dana dan catat keputusan admin pada
order.
