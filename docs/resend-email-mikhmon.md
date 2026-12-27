# Resend paket gratis untuk email Mikhmon

Status pada 27 Desember 2026 pukul 10.55 WIB: Bagus memilih Resend dan mengunci pengirim mikhmon@vandiza.com. Domain yang ditambahkan ke Resend adalah vandiza.com, bukan mikhmon.vandiza.com. Akun dan API key belum tersedia di connector, Secure Vault, atau catatan aman yang dapat diperiksa. DNS belum diubah dan Mikhmon belum dibuka ke publik.

## Paket gratis

Sumber resmi Resend pada halaman harga dan kuota yang diperiksa 27 Desember 2026 menyebut paket Free seharga 0 dolar per bulan, tanpa kartu kredit, dengan batas 3.000 email transaksional per bulan, maksimal 100 email per hari UTC, dan sampai 3 domain terverifikasi. Batas harian adalah batas keras untuk paket gratis, jadi pendaftaran dan reset kata sandi perlu dipantau sebelum volume mendekati 100 email per hari.

## Pengirim yang disiapkan

Domain yang ditambahkan ke Resend adalah vandiza.com. Alamat pengirim yang dikunci Bagus adalah mikhmon@vandiza.com dengan nama tampil Mikhmon Vandiza. Alamat balasan dan kontak dukungan tetap memakai kanal dukungan Vandiza yang sudah diputuskan pada halaman kontak.

Konfigurasi SMTP yang akan dipakai sesudah domain terverifikasi:

MIKHMON_SMTP_HOST=smtp.resend.com
MIKHMON_SMTP_PORT=587
MIKHMON_SMTP_USER=resend
MIKHMON_SMTP_PASSWORD diisi API key Resend hanya di lingkungan server
MIKHMON_SMTP_SECURE=tls
MIKHMON_MAIL_FROM=mikhmon@vandiza.com
MIKHMON_MAIL_FROM_NAME=Mikhmon Vandiza
MIKHMON_MAIL_HELO=vandiza.com

API key tidak boleh masuk chat, repo, catatan, atau berkas contoh. API key dibuat dengan izin kirim sesempit yang tersedia dan hanya untuk domain vandiza.com bila Resend menyediakan pembatasan domain pada akun tersebut.

## DNS yang dibutuhkan

Record persis hanya boleh dipasang sesudah Resend menampilkan record untuk domain vandiza.com pada akun Bagus. Jangan menebak nilai DKIM.

Record yang akan muncul dan perlu dipasang di Cloudflare:

1. DKIM TXT pada nama yang ditampilkan Resend, umumnya resend._domainkey.vandiza.com, dengan nilai kunci publik persis dari Resend.
2. SPF untuk return path yang ditampilkan Resend, umumnya subdomain send.vandiza.com, berupa MX dan TXT SPF persis dari Resend.
3. DMARC TXT pada _dmarc.vandiza.com. Mulai dari kebijakan pantau yang aman, lalu naikkan sesudah laporan dan hasil kirim terbukti. Nilai awal yang disiapkan adalah v=DMARC1; p=none; adkim=s; aspf=s; pct=100, dengan alamat laporan hanya bila kotak laporan Vandiza sudah siap menerima dan dipantau.
4. Tracking CNAME hanya bila fitur tracking Resend memang diaktifkan. Untuk email verifikasi dan reset kata sandi, tracking klik dan buka tidak wajib dan sebaiknya tetap mati sampai ada keputusan privasi yang jelas.

Jangan membuat record SPF kedua pada nama yang sama. Bila nama return path sudah mempunyai SPF, gabungkan mekanismenya dalam satu record dan periksa batas pencarian DNS.

## Langkah Bagus berikutnya

Satu masukan berikutnya adalah Bagus membuat atau masuk ke akun Resend gratis milik Vandiza, menambahkan domain vandiza.com, lalu mengirimkan tangkapan layar atau salinan record DNS yang ditampilkan Resend. API key jangan dikirim lewat chat. Sesudah DNS terverifikasi, Bagus memasukkan API key langsung ke lingkungan server atau secure flow yang disiapkan Friday.

Sesudah itu Friday memasang record persis di Cloudflare, menunggu verifikasi domain, mengisi konfigurasi server tanpa menampilkan API key, lalu menguji email verifikasi dan reset kata sandi ke alamat uji Bagus sebelum gerbang email dinyatakan lulus.
