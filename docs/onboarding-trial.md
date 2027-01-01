# Onboarding Trial Mikhmon

Versi publik panduan ini tampil di /panduan pada mikhmon.vandiza.com.
Dokumen ini adalah catatan internal agar admin memberi arahan yang sama
dengan halaman publik.

## Alur pelanggan

1. Pelanggan daftar dengan email aktif atau, sesudah kredensial Google
   dipasang dan diuji, memakai Daftar dengan Google. Daftar Google
   memakai email Google terverifikasi dan trial langsung mulai. Akun
   lama hanya ditautkan bila email Google sama persis. Email bukan
   Gmail atau Google Workspace wajib masuk kata sandi dulu lalu
   menautkan Google dari halaman Akun. Untuk daftar email, tautan
   verifikasi berlaku 24 jam
   dan hanya bisa dipakai sekali. Halaman verifikasi meminta kata
   sandi baru karena kata sandi sebelum email terverifikasi dicabut
   demi keamanan, supaya orang yang mendaftarkan email pelanggan
   tidak mempertahankan kata sandi atau sesi sesudah pemilik email
   memverifikasi. Klaim Google atas akun belum terverifikasi juga
   mencabut kata sandi dan sesi lama. Masa coba gratis full 1 bulan (30 hari) untuk satu
   router mulai pada hari email terverifikasi, bukan hari pendaftaran.
   Sebelum terverifikasi, pelanggan hanya bisa membuka halaman
   verifikasi, akun, dan bantuan. Trial penuh, router nyata, VPN, dan
   pembayaran terkunci. Bila email belum sampai, arahkan periksa spam
   lalu kirim ulang dari halaman verifikasi. Kirim ulang dibatasi dan
   menggugurkan tautan lama. Jangan pernah meminta pelanggan mengirim
   tautan atau kode verifikasi ke admin.
2. Sesudah terverifikasi, pelanggan mencoba mode simulasi lebih dulu agar menu profil, voucher,
   laporan, dan tema dikenal tanpa menyentuh router operasional.
3. Pelanggan menyimpan salinan konfigurasi router, membuat user API khusus,
   dan mempertahankan port API yang sudah dipakai.
4. Pelanggan menambahkan satu router dan menguji koneksi. Bila identitas
   router belum terbaca benar, pelanggan berhenti dan memeriksa alamat,
   port, user API, serta jalur jaringan.
5. Pelanggan membuat profil dan voucher jumlah kecil, memeriksa status
   sinkronisasi, mencetak satu voucher, lalu menguji login dari ponsel.
6. Pelanggan menyimpan salinan berkas login lama, memasang tema login pilihan,
   lalu menguji halaman login, halaman sukses, dan keluar akun dari ponsel.
7. Bila router berada di belakang NAT, pelanggan memakai VPN Remote dan
   menyalin script khusus akunnya ke Terminal Winbox. Plus Remote menambah
   akses owner untuk Winbox router sendiri.
8. Pelanggan perpanjang dari menu Langganan. Standar Rp10.000 per bulan dan
   Plus Remote Rp15.000 per bulan.

## Pembayaran saat perpanjang

1. Pelanggan membuat order di menu Langganan. Sistem memberi kode unik
   Rp1 sampai Rp999, total order adalah harga paket ditambah kode unik itu.
2. Pelanggan memindai satu QRIS statis yang tampil pada ordernya, memeriksa
   nama penerima Vandiza Tech, lalu transfer persis total order. Tekankan
   jangan dibulatkan, tiga digit terakhir adalah penanda order. Order
   berlaku 24 jam.
3. Pelanggan wajib isi nama pembayar persis seperti pada aplikasi
   pembayaran dan mengunggah bukti bayar di menu Langganan.
4. Admin mencocokkan nominal persis, nama pembayar, waktu, dan bukti
   terhadap riwayat ShopeePay Merchant, lalu memasukkan ID transaksi
   merchant saat menyetujui. ID transaksi dan bukti yang sama tidak bisa
   dipakai order lain. Nominal tidak cocok masuk pemeriksaan manual, masa
   aktif belum bertambah, pelanggan diminta tidak membayar lagi.
5. Verifikasi pembayaran dan bantuan pukul 08.00 sampai 21.00 WIB. Order
   atau bukti di luar jam itu diperiksa pada jam layanan berikutnya.
6. Copy pelanggan tidak menyebut merchant di balik QR. Cukup tulis transfer
   persis total order, jangan dibulatkan, tiga digit terakhir penanda
   order, wajib nama pembayar dan bukti bayar untuk verifikasi.
7. Salah nominal, bayar dua kali, atau bayar order kedaluwarsa: minta
   pelanggan berhenti membayar, jangan menambah kekurangan, jangan
   membuat pembayaran pengganti. Minta bukti tiap pembayaran, nama
   pembayar, total persis, serta tanggal dan jam bayar. Admin memeriksa
   riwayat merchant, memastikan dana terbukti masuk dan belum pernah
   dipakai, lalu memilih aktivasi atau refund mengikuti
   docs/production-runbook.md. Satu bukti dan satu ID transaksi hanya
   untuk satu order, persetujuan ulang tidak menambah masa aktif lagi.

## Batas janji

1. Jangan menjanjikan jalur router yang belum lulus uji perangkat fisik.
2. Arahkan pelanggan membuktikan router nyata, voucher kecil, cetak, dan
   login ponsel selama masa coba sebelum membayar.
3. Hasil koneksi bergantung pada konfigurasi router, jaringan, dan penyedia
   internet pelanggan. Sampaikan apa adanya dan bantu periksa langkahnya.
4. Jangan meminta kata sandi akun, tautan atau kode verifikasi, tautan
   atau kode reset, kata sandi API router, kunci privat, atau berkas
   konfigurasi VPN lewat email atau chat.
5. Bila email pelanggan didaftarkan orang lain, pemilik email bisa
   mengambil alih akun lewat tautan verifikasi, masuk Google dengan
   email yang sama, atau reset kata sandi dari emailnya sendiri.
   Ketiganya mencabut kata sandi dan sesi pendaftar pertama.
   Reset yang berhasil juga memverifikasi email dan memulai masa coba
   bila belum pernah mulai. Ganti atau reset kata sandi mengeluarkan
   semua sesi masuk lain. Reset juga menghapus tautan Google lama,
   pelanggan menautkan ulang dari halaman Akun sesudah masuk kata
   sandi baru. Jangan meminta pelanggan mengirim kata sandi Google,
   kode callback, atau token Google ke admin.
6. Satu akun satu router. Standar hanya VPN router untuk API, Plus
   Remote menambah satu akses owner Winbox dan API router sendiri.
   Jangan menjanjikan akses owner pada Standar, router tambahan dalam
   satu akun, VPN sebagai jalur internet umum, atau bantuan di luar
   pukul 08.00 sampai 21.00 WIB. Jangan memberi kesan tim besar atau
   layanan 24 jam.
7. Berhenti berlangganan tidak otomatis menghapus data. Permintaan
   hapus akun harus dari email akun, diverifikasi kepemilikannya, lalu
   ditangani manual mengikuti SOP runbook. Sampaikan bahwa catatan
   pembayaran dan audit tertentu dapat tetap disimpan dan salinan
   backup terhapus mengikuti retensi. Data pada router pelanggan tidak
   ikut terhapus oleh Mikhmon.
