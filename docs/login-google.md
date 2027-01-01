# Login Google Mikhmon

Keputusan Bagus: 27 Desember 2026 pukul 16.28 WIB.

Status: kode selesai dan teruji lokal serta staging tertutup dengan
fitur nonaktif aman. Login Google nyata belum terbukti karena OAuth
client Google belum dibuat dan client ID serta client secret belum
dipasang. Publik mikhmon.vandiza.com belum dibuka oleh tahap ini.

## Aturan yang sudah diterapkan

1. Alur authorization code server side dengan PKCE S256, state, dan
   nonce. Redirect URI production persis
   `https://mikhmon.vandiza.com/auth/google/callback`.
2. Scope hanya `openid email profile`. Mikhmon tidak meminta akses
   Gmail, Drive, kontak, atau API Google lain. Refresh token tidak
   diminta dan access token tidak disimpan.
3. ID token diverifikasi penuh di server: tanda tangan RS256 memakai
   JWKS Google, issuer, audience, masa berlaku, nonce, email
   terverifikasi, dan at_hash bila claim itu ada.
4. Akun baru dengan email Google terverifikasi dibuat sebagai tenant
   Standar dan masa coba gratis full 1 bulan (30 hari) langsung mulai.
5. Akun lama hanya ditautkan bila email Google sama persis dan
   terverifikasi. Klaim otomatis atas akun tenant yang belum
   terverifikasi mencabut kata sandi dan sesi pra-verifikasi pada
   transaksi yang sama, jadi pendaftar pertama yang memakai email
   orang lain tidak bisa masuk lagi sesudah pemilik email masuk
   Google. Penautan dari sesi yang sudah masuk kata sandi ke akun
   yang sama mempertahankan kata sandi karena kedua bukti dipegang
   pelaku yang sama. Penautan otomatis hanya untuk Gmail dan Google
   Workspace dengan claim hd yang cocok dengan domain email. Akun lama
   email domain lain wajib masuk dulu dengan email dan kata sandi,
   lalu menautkan Google dari halaman Akun. Ini mencegah
   pengambilalihan akun bila kepemilikan email domain lain berubah
   sesudah akun Google dibuat.
6. Identitas yang disimpan adalah subject Google, snapshot email
   Google terakhir, waktu tautan, dan waktu login terakhir. Subject
   adalah penanda utama, email akun Mikhmon tidak diganti diam diam
   bila email Google berubah.
7. Login email kata sandi tetap cadangan. Reset kata sandi lewat
   email menghapus tautan Google lama, pemilik menautkan ulang dari
   sesi akun sesudah masuk kata sandi.
8. Admin yang masuk Google tetap masuk sesi terbatas aktivasi atau
   verifikasi TOTP. Panel admin tidak terbuka hanya dari Google.
   Penautan Google admin hanya dari sesi admin penuh sesudah TOTP.
   Rotasi email admin, penonaktifan admin lama, dan rotasi kata sandi
   admin lewat environment menghapus tautan Google terkait.
9. Client secret hanya dibaca dari environment server. Kode callback,
   ID token, access token, client secret, dan subject polos tidak
   ditulis ke audit. Caddy menghapus parameter code dan state dari
   access log, Apache mencatat jalur tanpa query string.
10. Bila client ID dan client secret sama sama kosong, tombol Google
    tidak tampil dan route Google menjawab belum aktif tanpa membuat
    sesi. Bila hanya satu yang terisi atau bentuknya tidak valid,
    fitur tetap nonaktif dan skrip deploy menolak konfigurasi itu.

## Langkah Bagus membuat OAuth client Google

Satu langkah kredensial untuk Bagus adalah membuat OAuth client
berikut, lalu menyimpan client ID dan client secret lewat jalur aman.
Jangan kirim client secret lewat chat, jangan commit ke repo, dan
jangan tempel ke dokumen ini.

1. Buka Google Cloud Console, lalu masuk dengan akun Google Vandiza
   yang memang akan memegang proyek Mikhmon.
2. Pilih proyek yang sudah ada untuk Vandiza, atau buat proyek baru
   khusus Mikhmon. Nama proyek yang disarankan adalah `Mikhmon
   Vandiza`.
3. Buka menu Google Auth Platform. Bila konsol meminta mulai
   konfigurasi, tekan Get started.
4. Pada Branding atau OAuth consent screen, isi:
   - App name: `Mikhmon`
   - User support email: `support@vandiza.com`
   - App logo: boleh dikosongkan dulu bila belum ada logo resmi yang
     siap. Jangan unggah logo asal.
   - Application home page: `https://mikhmon.vandiza.com`
   - Application privacy policy link:
     `https://mikhmon.vandiza.com/privasi`
   - Application terms of service link:
     `https://mikhmon.vandiza.com/syarat-layanan`
   - Authorized domains: `vandiza.com`
   - Developer contact email: `support@vandiza.com`
5. Pada Audience, pilih External. Ini diperlukan agar operator dengan
   akun Google biasa bisa masuk, bukan hanya akun Workspace Vandiza.
6. Pada Data Access, tambahkan hanya scope berikut:
   - `openid`
   - `email`
   - `profile`
   Jangan tambahkan scope Gmail, Drive, kontak, atau scope sensitif
   dan restricted lain.
7. Simpan Branding, Audience, dan Data Access. Bila status aplikasi
   masih Testing, tambahkan akun Google Bagus sebagai test user untuk
   uji pertama. Sebelum publik dibuka, ubah status menjadi In
   production atau Publish app sesudah uji akun nyata lulus. Scope
   dasar openid, email, dan profile tidak meminta akses data Google
   lain.
8. Buka menu Clients, lalu tekan Create client.
9. Application type pilih Web application.
10. Name isi `Mikhmon Vandiza`.
11. Authorized JavaScript origins kosongkan. Login ini berjalan
    server side dan tidak memakai JavaScript Google di browser.
12. Authorized redirect URIs tambahkan satu alamat persis berikut,
    tanpa garis miring tambahan di akhir:

    `https://mikhmon.vandiza.com/auth/google/callback`

13. Tekan Create. Google menampilkan client ID dan client secret.
14. Simpan client ID dan client secret di password manager Bagus.
    Sesudah itu simpan client secret lewat Secure Vault yang disiapkan
    Friday, atau isi langsung ke `.env` server pada tahap pemasangan
    kredensial. Client ID boleh dicatat di password manager bersama
    secret, tetapi secret tidak boleh dikirim lewat chat.

## Pemasangan kredensial sesudah Bagus selesai

Tahap berikutnya sesudah Bagus menyatakan OAuth client selesai dan
secret sudah tersimpan aman:

1. Friday memasang `MIKHMON_GOOGLE_CLIENT_ID` dan
   `MIKHMON_GOOGLE_CLIENT_SECRET` hanya pada environment aplikasi
   Mikhmon di Vandiza-server-02. Worker tidak menerima secret Google.
2. Deploy ulang image yang sama atau image hasil tahap ini dengan
   backup sebelum deploy, checksum artefak, dan rollback yang jelas.
3. Buktikan tombol Masuk dengan Google dan Daftar dengan Google
   tampil, route mulai mengarah ke Google dengan redirect URI persis,
   dan login kata sandi tetap berjalan.
4. Uji akun nyata berurutan:
   - akun Google baru membuat tenant dan trial mulai,
   - akun lama Gmail email sama tertaut tanpa trial kedua,
   - akun lama email domain lain ditolak otomatis lalu berhasil
     ditautkan dari halaman Akun sesudah masuk kata sandi,
   - email Google berbeda ditolak saat penautan,
   - admin Google berhenti di verifikasi TOTP dan panel belum
     terbuka sebelum kode TOTP benar,
   - reset kata sandi menghapus tautan Google lama,
   - akun Google tanpa kata sandi membuat kata sandi dari halaman
     Akun lewat verifikasi Google segar atau tautan email buat sandi,
     tautan Google tetap ada,
   - reveal script router dan konfigurasi owner untuk akun Google
     tanpa kata sandi memakai verifikasi Google segar sekali pakai,
     subject lain dan auth_time lama ditolak.
5. Periksa audit dan log tidak memuat authorization code, ID token,
   access token, client secret, atau subject polos.
6. versi legal 2026.12.27.3 yang memuat data login Google sudah
   dikunci Bagus 27 Desember 2026 pukul 17.06 WIB. Versi legal
   2026.12.27.1 adalah versi terkunci sebelumnya.
7. Publik tetap hanya dibuka sesudah gerbang lain yang masih terbuka
   selesai dan Bagus memberi perintah tayang.

## Menonaktifkan atau rollback

Cara tercepat menonaktifkan login Google tanpa menghapus akun atau
tautan adalah mengosongkan `MIKHMON_GOOGLE_CLIENT_ID` dan
`MIKHMON_GOOGLE_CLIENT_SECRET` pada environment aplikasi, lalu deploy
ulang atau restart aplikasi sesuai runbook. Tombol hilang dan route
Google menolak aman. Login email kata sandi dan TOTP admin tetap
berjalan. Tautan Google yang sudah ada tetap tersimpan dan bisa aktif
lagi bila kredensial yang benar dipasang kembali.

Bila client secret diduga bocor, buat secret baru atau hapus OAuth
client di Google Cloud Console, kosongkan environment server, lalu
pasang kredensial baru hanya lewat jalur aman. Jangan menampilkan
secret lama atau baru di chat, log, commit, atau tangkapan layar.
