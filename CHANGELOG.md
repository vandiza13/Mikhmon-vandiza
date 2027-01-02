# Changelog

## Belum rilis

- Perbaikan regresi audit v0.14.8 sebelum deploy: provision ulang
  generation peer yang sama membuat material lengkap baru karena
  secret klien memang tidak disimpan di disk agent, aplikasi menolak
  mengaktifkan material tanpa secret, promosi segmen langganan hanya
  menyentuh akun yang proyeksinya basi, login sah mengembalikan
  catatan burst agar NAT bersama tidak saling mengunci, dan ganti
  kata sandi admin dari halaman akun ditolak jelas.

- Perbaikan keamanan & stabilitas audit menyeluruh v0.14.8 (Fase 0–2):
  - Go VPN Agent: validasi ketat `peer.Kind`/`peer.Username` (cegah path
    traversal & injeksi socket OpenVPN), validasi kunci publik WireGuard
    kanonis 32-byte non-zero untuk peer aktif dan beku, deduplikasi port
    nftables saat `api_port == winbox_port`, penegakan `VPN_AGENT_ALLOW_CIDR`
    di HTTP middleware, firewall dasar fail-closed saat boot, pengikatan
    method+path & response nonce pada HMAC, rekonsiliasi route & `conntrack`
    untuk peer dicabut, serta tidak menyimpan private key/password klien
    pada disk agent.
  - Docker VPN: pemindahan `sysctls` ke pemilik namespace `mikhmon` pada
    `docker-compose.production-vpn.yml`, default `VPN_APP_ALLOW_CIDR`
    staging `172.30.77.1/32`, `VPN_ENDPOINT` ke `vpn-agent`, dan
    `cap_drop: ALL` + `read_only: true` pada `vpn-agent`.
  - Autentikasi, Google OAuth & Kriptografi: blokir reset sandi publik
    untuk admin, blokir auto-link Google pada admin, hapus `oauth_identities`
    saat reset TOTP darurat, naikkan `session_version` saat re-aktivasi
    TOTP pasca recovery, ekstraksi `auth_time` & perbaikan `prompt=select_account`
    pada Google OAuth, `password_verify()` tak bersyarat & rate-limit atomik
    login, `session.use_strict_mode=1`, `client_ip()` kanan-ke-kiri dengan
    kanonisasi IPv6, HKDF+AAD `gcm2:` tanpa fallback CBC tak terautentikasi,
    dan enkripsi body token sensitif di `email_outbox` dengan klaim atomik.
  - Pembayaran & Langganan: tabel `subscription_segments` untuk mencegah
    celah tukar paket berulang, promosi paket otomatis di worker (WIB),
    pengiriman `expected_proof_hash`/`expected_payer_name` dari form `/admin`,
    hardening webhook Tripay/Duitku, validasi `checkout_url`, `CSP sandbox`
    + `attachment` untuk PDF bukti, dan mempertahankan `manual_review` saat
    pelanggan mengunggah ulang bukti.
  - RouterOS, Sync, Operator, QR & Ops: perbaikan `!trap` diikuti `!done`
    pada `RouterOsClient::talk()`, perbaikan `ranges`/blackhole/defconf
    script VPN + `verify-server-certificate=yes` ROS 6, reset attempts saat
    batch voucher maju, `flock` & isolasi error worker, migrasi 5 konfirmasi
    inline operator ke `data-confirm`, paginasi cetak voucher & cache QR,
    validasi kunci sebelum `eval` di `compose_profile.sh`, perbaikan
    `backup_offsite.sh`/`backup_host.sh`/`restore.php`/`deploy.sh`/`smoke.sh`
    /`alert_notify.sh`/systemd, serta perluasan CI (`go test`, `qrcode_test`,
    `routeros_mock`, `backup_ops_test`).

- Perbaikan firewall script RouterOS VPN v0.14.7, menggantikan
  pendekatan urutan v0.14.6. Bukti router fisik Bagus 2 Januari
  2027 pukul 15.17 WIB: place-before=0 bertumpuk juga tidak
  bekerja, urutan hasil sama urutan add, Drop di atas API dengan
  counter 28 dan API counter nol. Script sekarang tidak
  bergantung urutan sama sekali. Drop TCP hanya match
  connection-state new dan invalid pada rentang port di luar
  port API tenant dan port Winbox router, Drop non TCP hanya
  new dan invalid, established dan related tidak pernah match
  Drop, API dan Winbox dari sumber di luar address-list dibuang
  aturan tersendiri. Aturan lama bercomment Vandiza Mikhmon
  dihapus dan dimigrasi otomatis saat script ditempel ulang,
  tanpa membuat peer baru dan tanpa menyentuh firewall lain.

- Perbaikan urutan firewall script RouterOS VPN v0.14.6. Bukti router
  fisik Bagus 2 Januari 2027: cara move destination=0 tidak
  menghasilkan urutan yang dimaksud, aturan Drop berakhir di atas
  API sehingga paket API dibuang sebelum accept dan uji koneksi
  timeout walau handshake sehat. Script sekarang menghapus hanya
  aturan bercomment Vandiza Mikhmon (duplikat lama ikut bersih,
  firewall lain tidak disentuh) lalu menambah ulang bertumpuk
  place-before=0 dari Forward, Drop, Winbox, API, Established.
  Hasil akhir Established, API, Winbox, Drop. Aman ditempel ulang
  tanpa membuat peer baru.

- Perbaikan script RouterOS VPN v0.14.5. Script tempel terminal tidak
  lagi memakai :local lintas baris yang syntax error di RouterOS,
  port Winbox dibaca inline. Batasan address service api dan winbox
  digabung alamat VPN tanpa menghapus batasan lama. Route, address,
  dan aturan firewall yang sudah ada diperbaiki disabled dan
  gatewaynya, place-before punya fallback, move dibungkus on-error,
  dan script mencetak hasil cek service route handshake counter di
  akhir tempelan.

- Perbaikan audit perjalanan operator v0.14.4. Freeze VPN admin tidak
  bisa dilewati tenant dengan rotasi, cabut router ikut mencabut
  owner, konfigurasi owner memeriksa paket Plus dan alokasi aktif di
  fungsi inti, owner wajib sesudah router. Ganti paket di tengah masa
  aktif berlaku sesudah masa paket lama habis, downgrade tidak
  memotong sisa Plus dan upgrade tidak memberi sisa masa lama gratis.
  Rename profil dan user menghapus objek lama di router, hapus dan
  disable yang gagal di router mempertahankan data lokal dan
  dilaporkan gagal, hapus router menandai sync profil user voucher
  pending untuk router pengganti. Export CSV menetralkan formula
  injection, kata sandi dibatasi 72 byte bcrypt, tombol tidak terkunci
  sesudah konfirmasi dibatalkan atau Back, flash tidak ikut tercetak.

- Perbaikan akun Google v0.14.3. Akun daftar Google yang belum punya
  kata sandi Mikhmon tidak lagi terjebak pada reveal script router
  dan unduh konfigurasi owner yang mewajibkan kata sandi segar.
  Pemilik bisa membuat kata sandi di halaman Akun sesudah verifikasi
  Google segar dengan subject sama dan auth_time maksimal 5 menit,
  atau lewat tautan email khusus buat sandi sekali pakai 30 menit,
  keduanya mempertahankan tautan Google. Reveal script dan owner
  menerima kata sandi segar atau hibah verifikasi Google segar
  sekali pakai terikat tujuan, akun, dan versi sesi. Reset publik
  tetap jalur pemulihan kotak masuk dan tetap menghapus tautan
  Google lama. Perjalanan operator penuh staging dengan mock agent
  VPN lulus 64 pemeriksaan, termasuk router tambah edit uji hapus,
  VPN cabut buat lagi, profil user voucher print, pembayaran admin
  approve reject, god, kedaluwarsa, dan IDOR tenant lain. Handshake
  RouterOS fisik 6 dan 7 tetap belum terbukti.

- Perbaikan VPN Remote v0.14.2. Peer router, owner, dan god yang
  sudah dicabut bisa dibuat ulang tanpa menabrak generation lama.
  Generation direservasi atomik dari semua status termasuk revoked,
  satu reservasi pending per akun dan jenis peer, reservasi gagal
  atau basi tidak memakai ulang nomornya, dan mutasi VPN
  diserialisasi antar proses app dan worker. Error VPN ke pengguna
  tidak lagi memuat SQLSTATE, nama tabel, path server, atau alamat
  agent mentah. Menu Hapus router kini terlihat di ponsel sebagai
  zona bahaya pada kartu Edit dengan nama router, akibat penghapusan,
  pembersihan cache snapshot, dan pilihan mencabut VPN router serta
  owner sekalian.

- Poles motion mewah terukur v0.14.0. Transisi antar halaman fade
  through dengan topbar, sidebar, dan bottom navigation sebagai
  jangkar, masuk halaman terorkestra sekali, angka dashboard dan
  ringkasan bergulir tenang sekali, indikator navigasi aktif hidup,
  tombol terasa ditekan dengan kilau tipis, kartu statistik, harga,
  langkah, voucher preview, dan kartu voucher terangkat halus,
  formulir fokus hidup, alert masuk tenang, progress navigasi tipis,
  skeleton shimmer, reveal landing sekali, tema berganti halus.
  Bahasa gerak emphasized Material 3, hanya transform dan opacity,
  tanpa pustaka dan tanpa font baru, menu dan flow familiar tidak
  berubah, reduced motion dan cetak mematikan gerak. Kontrak desain
  di docs/kontrak-desain-motion.md.

- Audit ulang sesudah tahap kedua ditutup lagi. Race penutupan order
  melawan unggah bukti, nilai MIKHMON_ENV gagal tertutup, preflight
  MIKHMON_OWN_IPS, deadline RouterOS keseluruhan per koneksi, order
  gateway satu transaksi, rollback agent lengkap, bukti commit deploy
  wajib, retry OpenVPN dan supervisi wireguard-go, bundle backup
  schema 2 lengkap host ops dengan verifikasi checksum tujuan, alert
  CRIT untuk kanal dan backup belum terkonfigurasi serta kegagalan
  service backup, dan script RouterOS tidak lagi menimpa port Winbox
  kustom tenant.
- Perbaikan audit 1 Januari 2027 tahap kedua sampai tuntas. Worker
  production satu namespace app sehingga retry sync voucher menjangkau
  router tenant VPN lewat route agent, agent hanya loopback. Firewall
  nft agent atomik satu transaksi tanpa jendela policy drop. OpenVPN
  disupervisi, exit terdeteksi dan restart backoff, perubahan satu
  tenant tidak me-restart semua client, handshake OpenVPN tercatat.
  TOTP admin, cookie Secure, HSTS, dan SMTP gagal tertutup di
  production. Kode unik QRIS dialokasikan per total nominal, order
  terbuka per akun dibatasi, order berbukti kedaluwarsa sesudah
  tenggang verifikasi. Script router dan konfigurasi owner hanya
  lewat POST kata sandi segar, no-store, teraudit, tenant kedaluwarsa
  ditolak. SSRF router denylist CGNAT, multicast, metadata, dan IP
  host sendiri, respons RouterOS berdeadline dan terbatas. Sync
  tenant kedaluwarsa berhenti. Token verifikasi dan reset tidak lagi
  diterima lewat query string. Backup bundle lengkap aplikasi, state
  VPN, env, dan override terenkripsi GPG ke Vandiza Lab harian,
  restore drill terbukti, alert monitor nyata lewat email admin,
  image dipin digest, script RouterOS memastikan service api dan
  winbox serta urutan firewall.

- Perbaikan audit 1 Januari 2027 tahap pertama. Anti account
  pre-hijacking: verifikasi email pertama dan klaim Google otomatis
  atas akun tenant belum terverifikasi mencabut kata sandi dan sesi
  pra-verifikasi dalam transaksi yang sama, halaman verifikasi
  meminta kata sandi baru pemilik, dan migrasi satu kali mencabut
  kredensial tenant belum terverifikasi yang sudah ada. Transisi
  pembayaran lunas, pemeriksaan manual, ditolak, dan unggah bukti
  atomik bersyarat status terbuka dengan snapshot hash bukti dan
  nama pembayar saat pelunasan, jadi order tertutup tidak bisa
  ditimpa dan masa aktif tidak bertambah dua kali. Deploy production
  wajib profil production-vpn plus override production server lewat
  scripts/compose_profile.sh, profil staging pada production ditolak
  deploy, rollback, backup host, smoke, dan monitor sebelum
  container disentuh.

- Gratis Mikhmon menjadi full 1 bulan (30 hari), keputusan Bagus
  27 Desember 2026 pukul 22.36 WIB. Akun baru mendapat 30 hari sejak
  email terverifikasi, akun trial lama yang belum pernah membayar
  diperpanjang sampai 30 hari sejak trial mulai, akun berbayar tidak
  diubah. Landing, daftar, masuk, panduan, legal versi 2026.12.27.3,
  email verifikasi, dan panel langganan diselaraskan. Kuota voucher
  besar hanya untuk akun yang sudah pernah membayar, bukan trial.

- Login Google authorization code dengan PKCE S256, state, nonce,
  verifikasi ID token RS256 memakai JWKS Google, issuer, audience,
  masa berlaku, email terverifikasi, dan at_hash bila ada. Akun baru
  Google terverifikasi mulai trial 7 hari. Akun lama hanya ditautkan
  bila email sama persis, penautan otomatis hanya Gmail dan Google
  Workspace dengan hd cocok, email domain lain wajib masuk kata sandi
  dulu lalu menautkan dari halaman Akun. Login email kata sandi tetap
  cadangan, reset kata sandi menghapus tautan Google lama, admin
  Google tetap wajib TOTP dan penautan admin hanya dari sesi penuh.
  Client secret hanya environment aplikasi, worker tidak menerimanya,
  access token tidak disimpan, audit dan log tidak memuat code, token,
  secret, atau subject polos. Fitur nonaktif aman selama kredensial
  Google kosong. Langkah Bagus membuat OAuth client ada di
  docs/login-google.md. Teks publik naik ke versi legal
  2026.12.27.2, dikunci Bagus 27 Desember 2026 pukul 17.06 WIB
  untuk publik. Belum membuka publik.
- Faktor kedua admin TOTP di aplikasi, keputusan Bagus 27 Desember
  2026. Mode MIKHMON_ADMIN_ACCESS_MODE=totp adalah mode normal, off
  hanya darurat dari environment server, mode lain ditolak deploy dan
  menutup login admin serta panel. Kata sandi benar hanya membuat sesi
  terbatas aktivasi atau verifikasi 5 menit, panel dan berkas
  pembayaran admin baru terbuka sesudah TOTP atau recovery terbukti.
  Secret 20 byte terenkripsi AES-GCM, pending kedaluwarsa 10 menit,
  TOTP SHA1 6 digit langkah 30 detik jendela plus minus 1, replay
  ditolak atomik, 10 recovery codes sekali pakai hanya hash HMAC dan
  sekali tampil dengan pengakuan sudah disimpan. Recovery mewajibkan
  aktivasi baru, regenerasi meminta kata sandi dan TOTP segar, rotasi
  god meminta kata sandi dan TOTP segar, rotasi email admin menghapus
  TOTP lama dan tujuan, rotasi kata sandi email sama mempertahankan
  TOTP. Reset darurat hanya CLI lokal scripts/admin_totp_reset.php
  dengan konfirmasi eksplisit. Belum deploy, menunggu tinjauan dan uji
  staging tertutup.

- Gerbang legal dan dokumen operasi diselaraskan: panduan, syarat,
  privasi, refund, kontak, README, onboarding, runbook produksi,
  runbook VPN, dokumen backup, dan checklist review kini sama soal
  QRIS statis kode unik, verifikasi email, jam layanan 08.00 sampai
  21.00 WIB, satu akun satu router, batas VPN per paket, salah nominal,
  bayar dua kali, retensi bukti, audit, outbox, dan backup, serta hapus
  akun manual. Host disiapkan Vandiza-server-02 terisolasi, bukan VPS
  baru dan bukan server-01 Velonix. Copy pelanggan tidak menyebut
  merchant dan tidak menjanjikan bantuan 24 jam atau tim besar.
  Keputusan retensi akhir, refund, identitas legal, pajak, sengketa,
  dan fitur hapus akun tetap menunggu Bagus. Belum deploy.
- Gerbang backup lokal manifest v2 atomik dengan kunci, cek disk, checksum terpisah, dan retensi aman; restore tersanitasi dengan laporan isi dan tahan antrean; deploy backup gagal tertutup, tag image per commit, smoke test, rollback otomatis dan manual; wrapper enkripsi age dan upload dry-run; timer template; checker monitoring dan template alert tanpa token. Belum deploy.

## Belum dirilis, gerbang trusted proxy, rate limit, dan pengerasan admin

- Alamat IP klien di belakang Caddy kini benar. Header forwarded hanya
  dibaca dari proxy tepercaya eksplisit pada MIKHMON_TRUSTED_PROXIES,
  gateway jaringan Docker yang dipin compose dan loopback. Caddy
  menulis ulang header forwarded dari koneksi TCP langsung, alamat
  palsu kiriman klien diabaikan, dan konfigurasi lama
  MIKHMON_TRUST_PROXY tidak lagi dipercaya. Skrip deploy menolak
  production tanpa daftar eksplisit atau dengan rentang semua alamat.
  Batas login, pendaftaran, verifikasi, dan reset karena itu berlaku
  per IP klien, bukan satu alamat gateway bersama.
- Endpoint mahal dibatasi laju per akun dan per IP klien sekaligus
  dengan pencatatan atomik, refresh paksa router, generate voucher
  menurut permintaan dan jumlah voucher, sinkronisasi ulang, cetak
  batch, export laporan, backup dan uji router, buat rotasi dan cabut
  VPN, unduh konfigurasi owner, buat order, unggah bukti bayar, dan
  unduhan berkas pembayaran serta tema login.
- Panel admin tunggal dikeraskan. Sesi admin maksimal 12 jam, akun
  suspend sesinya dicabut termasuk admin, suspend pelanggan menaikkan
  versi sesi dan menggugurkan token. Semua aksi sensitif admin meminta
  konfirmasi kata sandi yang berlaku 10 menit untuk sesi yang sama.
  Rotasi god meminta kata sandi segar dan persetujuan eksplisit Bagus,
  panel menampilkan sidik kunci aktif, dan audit mencatat sidik lama
  serta baru termasuk saat agent belum mengonfirmasi.
- Rotasi admin lewat environment tidak meninggalkan admin kedua.
  Mengganti email admin menonaktifkan admin lama dan mencabut sesinya,
  mengganti kata sandi admin mencabut sesi admin lama, dan email
  tenant tidak bisa dinaikkan menjadi admin lewat environment.
- Faktor kedua admin belum aktif. Pilihan TOTP di aplikasi atau
  Cloudflare Access di depan panel masih menunggu keputusan Bagus,
  belum ada akun atau secret yang dibuat. Mode selain off pada
  MIKHMON_ADMIN_ACCESS_MODE menutup panel tertutup dan ditolak skrip
  deploy sampai implementasinya selesai.

## Belum dirilis, gerbang verifikasi email dan keamanan sesi

- Pendaftaran kini wajib verifikasi email. Akun belum terverifikasi hanya
  bisa membuka halaman verifikasi, akun, dan bantuan. Trial penuh,
  router nyata, sinkronisasi router, VPN, membuat order, unggah bukti,
  dan aktivasi pembayaran terkunci sampai email terverifikasi. Masa
  coba 7 hari mulai pada hari verifikasi, bukan hari pendaftaran, dan
  akun lama yang masa cobanya sudah pernah berjalan tidak mendapat masa
  coba kedua.
- Token verifikasi berlaku 24 jam dan token reset berlaku 30 menit.
  Keduanya acak 32 byte, hanya hash SHA-256 yang disimpan, sekali pakai,
  token lama gugur saat token baru diterbitkan, dan token dikonsumsi
  lewat POST agar pemindai tautan email tidak menghabiskannya. Tautan
  memakai fragment URL agar token tidak masuk access log, Caddy
  menghapus parameter token dari log, dan Apache mencatat jalur tanpa
  query string.
- Kirim ulang verifikasi dan permintaan reset dibatasi laju per alamat
  IP dan per email. Respons pendaftaran, kirim ulang, dan lupa kata
  sandi tidak membedakan email terdaftar dan tidak terdaftar.
  Pendaftaran dengan email yang sudah punya akun tidak membuat akun
  atau sesi baru, pemilik email diberi tahu lewat email.
- Isi email verifikasi dan reset pada outbox dihapus sesudah terkirim,
  kedaluwarsa, terpakai, atau digugurkan token baru. Worker membuang
  baris hash token sehari sesudah kedaluwarsa atau terpakai.
- Ganti atau reset kata sandi menaikkan versi sesi akun dan mengeluarkan
  semua sesi lain. Reset yang berhasil juga memverifikasi email dan
  memulai masa coba bila belum pernah mulai.
- Base URL production dikunci ke https://mikhmon.vandiza.com. Header
  Host tidak dipakai untuk tautan email, aplikasi dan skrip deploy
  menolak nilai production lain.
- Panel admin menampilkan status belum verifikasi email, filter dan
  ringkasannya, serta tombol kirim tautan verifikasi dari detail
  pelanggan. Copy publik, panduan, syarat layanan, privasi, pengembalian
  dana, kontak, README, onboarding, dan runbook disesuaikan. Penyedia
  SMTP belum dipilih Bagus dan belum ada akun atau API key yang dibuat,
  email nyata belum terbukti sampai.

## Belum dirilis, gerbang 2 pembayaran

- Pembayaran diganti dari QR dinamis manual per order berlaku 20 menit
  menjadi satu QRIS statis ShopeePay Merchant untuk semua order sesuai
  keputusan Bagus 24 Desember 2026. Berkas QR statis dipasang hanya di
  server lewat MIKHMON_QRIS_STATIC_IMAGE di luar folder publik dan repo.
- Total transfer adalah harga paket ditambah kode unik Rp1 sampai Rp999.
  Kode unik tidak dipakai order terbuka lain dan karantina 14 hari sesudah
  order lunas, ditolak, atau kedaluwarsa. Order berlaku 24 jam dan order
  yang buktinya sudah masuk tidak kedaluwarsa sendiri.
- Pelanggan wajib isi nama pembayar dan unggah bukti. Copy pelanggan
  menekankan transfer persis jangan dibulatkan, tiga digit terakhir adalah
  penanda order, tanpa menyebut merchant di balik QR.
- Admin mencocokkan nominal persis, nama pembayar, waktu, dan bukti
  terhadap riwayat merchant lalu wajib memasukkan ID transaksi merchant.
  ID transaksi dan berkas bukti yang sama tidak bisa dipakai order lain.
  Nominal tidak cocok masuk pemeriksaan manual tanpa aktivasi. Aktivasi
  idempotent dan setiap langkah teraudit. Jalur admin melunasi tanpa
  verifikasi bukti dihapus.
- Halaman publik, panduan, syarat layanan, privasi, pengembalian dana,
  kontak, README, contoh env, compose, dan runbook disesuaikan. Uji uang
  nyata merchant tetap gerbang sebelum tayang dan belum dilakukan.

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
