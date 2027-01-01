<?php
declare(strict_types=1);

/**
 * Halaman publik Mikhmon.
 * Copy di berkas ini sengaja jujur dan terbatas pada hal yang sudah ada di
 * aplikasi. Jangan tambah janji fitur yang belum terbukti di router nyata.
 */
function public_page(string $path): ?array {
    $pages = [
        '/panduan' => ['Panduan Mulai', <<<'HTML'
<section class="public-page">
<h1>Panduan mulai Mikhmon</h1>
<p class="lead">Masa coba gratis full 1 bulan (30 hari) berjalan sejak email Anda terverifikasi. Satu akun mencakup satu router. Pakai masa coba untuk membuktikan Mikhmon di jaringan Anda sendiri sebelum membayar.</p>
<div class="card">
<h2>Urutan yang aman</h2>
<ol class="steps">
<li><strong>Buat akun dengan email aktif atau Google.</strong> Pilih Standar Rp10.000 per bulan atau Plus Remote Rp15.000 per bulan. Paket bisa diganti saat perpanjang. Daftar Google memakai email Google terverifikasi dan masa coba langsung mulai. Akun Google belum punya kata sandi Mikhmon, buat dari halaman Akun lewat verifikasi Google segar atau tautan email agar bisa melihat script router. Login Google tetap tertaut.</li>
<li><strong>Verifikasi email Anda.</strong> Bila daftar dengan email dan kata sandi, buka tautan verifikasi yang kami kirim, lalu tekan tombol verifikasi pada halaman yang terbuka. Tautan berlaku 24 jam dan hanya bisa dipakai sekali. Masa coba gratis full 1 bulan (30 hari) mulai pada hari email terverifikasi, jadi waktu menunggu email tidak memotong masa coba Anda. Sebelum terverifikasi, trial, router nyata, VPN, dan pembayaran masih terkunci. Akun lama yang ingin memakai Google harus memakai email Google yang sama persis. Bila email akun Anda bukan Gmail atau Google Workspace, masuk dulu dengan kata sandi lalu tautkan Google dari halaman Akun.</li>
<li><strong>Coba mode simulasi dulu.</strong> Kenali menu profil, voucher, laporan, dan tema tanpa menyentuh router yang sedang dipakai pelanggan.</li>
<li><strong>Siapkan router Anda.</strong> Simpan salinan konfigurasi router sebelum mengubah apa pun. Buat user API khusus untuk Mikhmon dan pertahankan port API yang sudah Anda pakai. Jangan membuka API router ke internet tanpa pembatasan sumber yang aman.</li>
<li><strong>Tambahkan satu router lalu uji koneksi.</strong> Pastikan identitas router terbaca benar. Bila uji koneksi gagal, berhenti dulu dan periksa alamat, port, user API, dan jalur jaringan. Jangan membuat voucher dalam jumlah besar sebelum uji ini lulus.</li>
<li><strong>Buat profil dan voucher jumlah kecil.</strong> Periksa status sinkronisasi tiap voucher. Cetak satu voucher dan uji login dari ponsel sampai halaman sukses dan keluar akun.</li>
<li><strong>Pasang tema login dengan hati hati.</strong> Simpan salinan berkas login lama dari router. Unduh tema pilihan Anda, pasang di folder hotspot, lalu uji lagi dari ponsel. Bila hasilnya bermasalah, kembalikan salinan lama.</li>
<li><strong>Pakai VPN Remote bila router berada di belakang NAT.</strong> Ikuti script yang tampil khusus untuk akun Anda. Plus Remote menambah akses owner untuk membuka Winbox router Anda sendiri.</li>
</ol>
</div>
<div class="card">
<h2>Checklist sebelum bayar</h2>
<ul class="checklist">
<li>Uji koneksi router nyata Anda sudah lulus.</li>
<li>Voucher jumlah kecil sudah tersinkron dan bisa login dari ponsel.</li>
<li>Hasil cetak voucher terbaca jelas oleh pelanggan.</li>
<li>Berkas login lama router sudah Anda simpan sebagai salinan cadangan.</li>
<li>Email akun Anda sudah terverifikasi dan bisa menerima pesan dari Vandiza Tech.</li>
</ul>
<p class="muted">Hasil koneksi bergantung pada konfigurasi router, jaringan, dan penyedia internet Anda. Karena itu kami menyediakan masa coba dan tidak menjanjikan semua konfigurasi langsung cocok tanpa penyesuaian.</p>
</div>
<div class="card">
<h2>Batas router dan VPN Remote</h2>
<ul>
<li>Satu akun mencakup satu router pada Standar maupun Plus Remote. Mengganti router berarti mengedit router yang ada atau menghapus router lama lebih dulu.</li>
<li>Standar mendapat VPN untuk router Anda agar aplikasi bisa mencapai API router itu. Standar tidak mendapat akses owner untuk Winbox.</li>
<li>Plus Remote menambah satu akses owner untuk membuka Winbox dan API router Anda sendiri. Akses owner bukan akses ke router pelanggan lain dan bukan jalur internet umum.</li>
<li>VPN dibekukan bila masa aktif berakhir atau akun ditangguhkan. Konfigurasi lama dapat tidak berlaku lagi sesudah akses dicabut atau diganti, jadi buat konfigurasi baru dari menu VPN Remote bila diminta.</li>
<li>Jangan membagikan script router, berkas konfigurasi owner, atau secret VPN Anda. Bila diduga bocor, cabut atau ganti aksesnya dari menu VPN Remote lalu hubungi kami pada jam layanan.</li>
</ul>
</div>
<div class="card">
<h2>Cara perpanjang</h2>
<p>Buat order di menu Langganan. Total order adalah harga paket ditambah kode unik Rp1 sampai Rp999, contohnya Standar satu bulan menjadi Rp10.001 sampai Rp10.999. Pindai kode QRIS pada order Anda, periksa nama penerima yang tampil pada order Anda, lalu transfer persis total itu. Jangan dibulatkan, tiga digit terakhir adalah penanda order Anda. Order berlaku 24 jam. Sesudah membayar, wajib isi nama pembayar persis seperti pada aplikasi pembayaran Anda dan unggah bukti bayar di menu Langganan. Masa aktif bertambah sesudah pembayaran cocok dan disetujui admin.</p>
<p>Bila nominal yang Anda transfer tidak sama dengan total order, pembayaran masuk pemeriksaan manual dan masa aktif belum bertambah. Jangan menambah kekurangan, jangan membayar lagi, dan jangan membuat pembayaran pengganti sebelum kami kabari hasil pemeriksaannya. Hal yang sama berlaku bila Anda terlanjur membayar dua kali atau membayar order yang sudah kedaluwarsa. Kirim nama pembayar, total persis tiap pembayaran, tanggal dan jam bayar, serta bukti tiap pembayaran melalui kontak bantuan agar riwayat penerimaan bisa diperiksa.</p>
<p>Verifikasi pembayaran dan bantuan tersedia pukul 08.00 sampai 21.00 WIB. Order atau bukti yang masuk di luar jam itu diperiksa pada jam layanan berikutnya.</p>
<p class="row"><a class="btn" href="/daftar">Coba gratis full 1 bulan</a> <a class="btn ghost" href="/kontak">Hubungi bantuan</a></p>
</div>
</section>
HTML],
        '/syarat-layanan' => ['Syarat Layanan', <<<'HTML'
<section class="public-page">
<h1>Syarat layanan Mikhmon</h1>
<p class="muted">Versi legal 2026.12.27.3, terakhir diperbarui 27 Desember 2026. Layanan ini disediakan oleh Vandiza Tech melalui mikhmon.vandiza.com.</p>
<div class="card">
<h2>Layanan dan akun</h2>
<p>Mikhmon membantu operator hotspot mengelola satu router, profil user, voucher, user hotspot, tema voucher, tema login hotspot, dan laporan penjualan. Plus Remote menambah akses owner untuk membuka Winbox router Anda sendiri melalui VPN Remote.</p>
<p>Anda wajib memberi data akun yang benar dan menjaga kata sandi akun, kata sandi API router, serta berkas konfigurasi VPN Anda. Tautan verifikasi email dan tautan reset kata sandi hanya untuk Anda, jangan bagikan ke siapa pun. Aktivitas dari akun Anda menjadi tanggung jawab Anda. Segera hubungi kami bila Anda menduga akun dipakai orang lain.</p>
<p>Akun baru wajib memverifikasi email sebelum masa coba, router nyata, VPN, dan pembayaran dibuka. Tautan verifikasi berlaku 24 jam dan hanya bisa dipakai sekali. Bila tautan kedaluwarsa, minta tautan baru dari halaman verifikasi. Meminta tautan baru menggugurkan tautan lama.</p>
<p>Anda dapat daftar dan masuk memakai Google bila email Google Anda terverifikasi. Akun lama hanya ditautkan ke Google bila emailnya sama persis. Demi keamanan, akun lama dengan email bukan Gmail atau Google Workspace wajib masuk dulu dengan email dan kata sandi, lalu menautkan Google dari halaman Akun. Masuk email dan kata sandi tetap tersedia sebagai cadangan. Reset kata sandi lewat email menghapus tautan Google lama, Anda dapat menautkannya lagi sesudah masuk dengan kata sandi baru.</p>
<p>Satu akun mencakup satu router. Bila Anda butuh router tambahan, hubungi kami sebelum membeli paket lain agar datanya tidak tercampur.</p>
<p>Standar mencakup VPN router untuk mencapai API satu router Anda. Plus Remote menambah satu akses owner untuk membuka Winbox dan API router Anda sendiri. VPN tidak memberi akses ke router pelanggan lain, tidak menjadi jalur internet umum, dan dibekukan bila masa aktif berakhir atau akun ditangguhkan. Kami dapat mencabut atau mengganti akses VPN yang diduga bocor atau disalahgunakan.</p>
</div>
<div class="card">
<h2>Masa coba, harga, dan masa aktif</h2>
<p>Akun baru mendapat masa coba gratis full 1 bulan (30 hari) yang mulai pada hari email terverifikasi. Masa coba ditujukan untuk pengguna baru dan penyalahgunaan masa coba dapat kami batasi.</p>
<p>Standar berharga Rp10.000 per bulan. Plus Remote berharga Rp15.000 per bulan. Satu bulan yang dibeli menambah masa aktif 30 hari. Harga untuk periode berikutnya dapat berubah dan akan kami tampilkan sebelum Anda membuat order baru. Order yang sudah diterbitkan mengikuti nominal pada order itu.</p>
<p>Bila masa aktif berakhir, akses aplikasi dikunci dan VPN dibekukan. Data Anda tidak langsung dihapus karena masa aktif berakhir. Anda tetap bisa masuk untuk membuat order perpanjang.</p>
<p>Mengganti atau mereset kata sandi akan mengeluarkan semua sesi masuk lain pada akun Anda. Sesi yang sedang mengganti kata sandi dari halaman akun tetap masuk, sedangkan sesudah reset Anda masuk lagi dengan kata sandi baru.</p>
</div>
<div class="card">
<h2>Pembayaran</h2>
<p>Pembayaran memakai kode QRIS yang tampil pada order Anda di menu Langganan. Total order adalah harga paket ditambah kode unik Rp1 sampai Rp999. Transfer persis total itu, jangan dibulatkan, karena tiga digit terakhir adalah penanda order Anda. Periksa nama penerima yang tampil pada order Anda sebelum membayar. Order berlaku 24 jam. Sesudah membayar, wajib isi nama pembayar persis seperti pada aplikasi pembayaran Anda dan unggah bukti bayar di menu Langganan.</p>
<p>Pembayaran dianggap lunas sesudah kami mencocokkan nominal persis, nama pembayar, waktu, dan bukti dengan riwayat penerimaan lalu menyetujui order. Bukti bayar saja belum berarti masa aktif sudah bertambah. Satu bukti dan satu transaksi hanya berlaku untuk satu order. Bila nominal tidak sama dengan total order, pembayaran masuk pemeriksaan manual dan masa aktif belum bertambah. Jangan membayar order yang sudah kedaluwarsa dan jangan membayar lagi untuk order yang sedang diperiksa. Buat order baru atau hubungi kami.</p>
<p>Verifikasi pembayaran tersedia pukul 08.00 sampai 21.00 WIB. Order atau bukti yang masuk di luar jam itu diperiksa pada jam layanan berikutnya.</p>
<p>Bila Anda salah nominal, membayar dua kali, atau membayar order yang sudah kedaluwarsa, jangan menambah kekurangan dan jangan membayar lagi. Hubungi kami dengan bukti tiap pembayaran agar riwayat penerimaan diperiksa. Hasilnya dapat berupa aktivasi masa aktif atau pengembalian dana sesuai halaman <a href="/refund">pengembalian dana</a>, bergantung pada dana yang terbukti masuk dan apakah dana itu sudah pernah dipakai.</p>
</div>
<div class="card">
<h2>Berhenti dan menghapus akun</h2>
<p>Anda dapat berhenti memakai Mikhmon dengan tidak memperpanjang masa aktif. Berhenti memakai layanan tidak otomatis menghapus akun atau data Anda.</p>
<p>Anda dapat meminta penghapusan akun dan data melalui <a href="mailto:support@vandiza.com">support@vandiza.com</a> dari email akun Anda. Kami memeriksa kepemilikan akun lebih dulu. Sesudah permintaan sah diterima, akses akun dan VPN ditutup dan data operasional akun dihapus dari layanan aktif. Catatan pembayaran, keamanan, dan audit yang masih dibutuhkan untuk pembukuan, pencegahan penyalahgunaan, penyelesaian sengketa, atau kewajiban hukum dapat disimpan lebih lama sesuai kebijakan privasi. Salinan pada cadangan terhapus mengikuti jadwal retensi cadangan dan tidak dipakai untuk menjalankan akun Anda.</p>
<p>Penghapusan akun tidak menghapus data pada router Anda. Voucher, user hotspot, dan berkas login yang sudah terpasang di router tetap menjadi tanggung jawab Anda untuk diperiksa atau dihapus dari router.</p>
</div>
<div class="card">
<h2>Tanggung jawab operator</h2>
<p>Anda bertanggung jawab atas router, jaringan, harga voucher, isi halaman login, dan layanan internet yang Anda jual ke pelanggan Anda. Simpan salinan konfigurasi router sebelum memasang script VPN atau mengganti berkas login hotspot. Uji perubahan pada voucher jumlah kecil sebelum dipakai luas.</p>
<p>Dilarang memakai Mikhmon untuk mengganggu jaringan orang lain, menembus akses tanpa izin, menyebar program berbahaya, atau melanggar hukum. Kami dapat membekukan atau menutup akun yang terbukti disalahgunakan.</p>
</div>
<div class="card">
<h2>Ketersediaan dan perubahan layanan</h2>
<p>Kami berupaya menjaga Mikhmon tetap bisa diakses dan memberi tahu pemeliharaan yang direncanakan melalui situs atau email akun. Gangguan dapat terjadi karena pemeliharaan, server, jaringan, atau penyedia lain. Kami tidak menjanjikan layanan bebas gangguan setiap saat. Bantuan dan verifikasi pembayaran tersedia pukul 08.00 sampai 21.00 WIB, pesan di luar jam itu dibaca pada jam layanan berikutnya.</p>
<p>Fitur dapat ditambah, diubah, atau dihentikan. Perubahan penting pada syarat ini akan kami tampilkan di halaman ini. Bila Anda tidak setuju, Anda dapat berhenti memakai layanan dan tidak memperpanjang masa aktif.</p>
<p>Sejauh diizinkan hukum, tanggung jawab Vandiza Tech atas kerugian langsung dari layanan berbayar dibatasi sebesar biaya langganan yang Anda bayar untuk periode berjalan. Ketentuan pengembalian dana dibaca di halaman <a href="/refund">pengembalian dana</a>.</p>
<p>Pertanyaan tentang syarat ini dapat dikirim ke <a href="mailto:support@vandiza.com">support@vandiza.com</a> pada pukul 08.00 sampai 21.00 WIB.</p>
</div>
</section>
HTML],
        '/privasi' => ['Kebijakan Privasi', <<<'HTML'
<section class="public-page">
<h1>Kebijakan privasi Mikhmon</h1>
<p class="muted">Versi legal 2026.12.27.3, terakhir diperbarui 27 Desember 2026. Kebijakan ini menjelaskan data yang diproses Vandiza Tech saat Anda memakai Mikhmon di mikhmon.vandiza.com.</p>
<div class="card">
<h2>Data yang kami proses</h2>
<ul>
<li>Nama, nama usaha, alamat email, dan kata sandi akun dalam bentuk hash.</li>
<li>Bila Anda memilih masuk Google, penanda identitas Google, alamat email Google terakhir, status email terverifikasi, nama dari Google saat akun dibuat, waktu penautan, dan waktu login Google terakhir. Kami tidak menerima kata sandi Google Anda dan tidak menyimpan token akses Google.</li>
<li>Status verifikasi email dan catatan token verifikasi serta token reset dalam bentuk hash. Token aslinya hanya ada pada tautan di email Anda dan tidak kami simpan dalam bentuk polos.</li>
<li>Data operasional yang Anda masukkan, seperti router, profil, voucher, user hotspot, laporan penjualan, tema, dan catatan aktivitas.</li>
<li>Alamat router, port API, username API, dan kata sandi API router. Kata sandi API disimpan dalam bentuk terenkripsi di aplikasi.</li>
<li>Data order pembayaran, total dan kode unik order, nama pembayar yang Anda isi, bukti bayar yang Anda unggah, penanda berkas bukti agar bukti yang sama tidak dipakai ulang, identitas transaksi pada riwayat penerimaan, status verifikasi, dan riwayat masa aktif.</li>
<li>Data teknis untuk keamanan, seperti alamat IP percobaan masuk, waktu aktivitas, dan catatan galat aplikasi.</li>
<li>Secret VPN yang dibutuhkan agar router dan owner Anda bisa terhubung. Kunci privat god Vandiza tidak disimpan di aplikasi.</li>
</ul>
<p>Data pelanggan hotspot yang Anda masukkan tetap menjadi tanggung jawab Anda sebagai operator. Masukkan hanya data yang memang Anda butuhkan.</p>
</div>
<div class="card">
<h2>Tujuan pemrosesan</h2>
<p>Data dipakai untuk membuat akun, memverifikasi email, menjalankan masa coba dan langganan, menyinkronkan voucher ke router Anda, membuat order dan memverifikasi pembayaran, mencegah bukti dan transaksi yang sama dipakai ulang, mengirim email akun, menjaga keamanan, membuat salinan cadangan, dan menjawab permintaan bantuan. Penanda identitas Google dipakai hanya untuk mengenali akun Mikhmon yang Anda tautkan saat Anda memilih masuk Google.</p>
<p>Kami tidak menjual data pribadi Anda.</p>
</div>
<div class="card">
<h2>Pihak yang membantu layanan</h2>
<p>Data dapat diproses oleh penyedia server tempat Mikhmon berjalan, Resend untuk mengirim email akun dari mikhmon@vandiza.com, Google untuk proses masuk Google yang Anda pilih, dan penyedia pembayaran QRIS untuk menerima pembayaran. Tiap pihak hanya menerima data yang dibutuhkan untuk tugasnya. Data juga dapat dibuka bila diwajibkan hukum atau untuk melindungi keamanan layanan dan penggunanya.</p>
</div>
<div class="card">
<h2>Keamanan dan salinan cadangan</h2>
<p>Data tiap pelanggan disimpan pada database tersendiri. Kata sandi akun disimpan sebagai hash. Secret router dan VPN disimpan terenkripsi di aplikasi. Akses admin dibatasi dan aksi penting dicatat.</p>
<p>Email verifikasi dan email reset kata sandi masuk antrean pengiriman. Isi email yang memuat tautan token dihapus dari antrean sesudah email terkirim, sesudah token kedaluwarsa, sesudah token terpakai, atau sesudah token tidak berlaku lagi. Catatan pengiriman tanpa isi token dapat tetap disimpan untuk memeriksa apakah email pernah terkirim atau gagal. Catatan percobaan masuk dan pembatasan laju dibersihkan berkala sesudah tidak dibutuhkan untuk keamanan. Hash token verifikasi dan reset dibersihkan sesudah token kedaluwarsa atau terpakai dan masa pemeriksaan singkatnya lewat.</p>
<p>Bukti pembayaran, penanda berkas bukti, identitas transaksi, catatan order, dan catatan audit disimpan selama masih dibutuhkan untuk verifikasi, pembukuan, pencegahan bukti atau transaksi yang sama dipakai ulang, dan penyelesaian sengketa. Catatan audit dipakai untuk menelusuri tindakan penting pada akun, pembayaran, langganan, dan akses VPN.</p>
<p>Salinan cadangan dibuat agar layanan bisa dipulihkan sesudah gangguan. Cadangan dapat memuat data akun, data operasional, bukti pembayaran, dan catatan yang sama dengan layanan aktif. Cadangan disimpan bergulir, aksesnya dibatasi, dan salinan lama terhapus mengikuti jadwal retensi cadangan. Cadangan tidak dipakai untuk menghidupkan kembali akun yang sudah dihapus kecuali untuk pemulihan gangguan, dan penghapusan yang sudah sah akan diterapkan lagi sesudah pemulihan seperti itu.</p>
</div>
<div class="card">
<h2>Cookie</h2>
<p>Mikhmon memakai cookie sesi agar Anda tetap masuk dan agar formulir terlindungi dari permintaan palsu. Cookie ini dibutuhkan untuk menjalankan akun dan bukan cookie iklan.</p>
</div>
<div class="card">
<h2>Hak Anda</h2>
<p>Anda dapat meminta akses, perbaikan, atau penghapusan data akun melalui <a href="mailto:support@vandiza.com">support@vandiza.com</a> dari email akun Anda. Kami akan memeriksa kepemilikan akun sebelum memenuhi permintaan. Tulis permintaan penghapusan dengan jelas dan jangan kirim kata sandi, tautan token, secret router, atau berkas konfigurasi VPN.</p>
<p>Sesudah permintaan penghapusan yang sah diterima, akses akun dan VPN ditutup dan data operasional akun dihapus dari layanan aktif. Sebagian catatan pembayaran, audit, dan keamanan dapat tetap disimpan bila masih dibutuhkan untuk pembukuan, pencegahan penyalahgunaan, penyelesaian sengketa, atau kewajiban hukum. Salinan pada cadangan terhapus mengikuti jadwal retensi cadangan. Penghapusan pada Mikhmon tidak menghapus voucher, user hotspot, atau berkas login yang sudah ada pada router Anda.</p>
<p>Bantuan privasi tersedia pukul 08.00 sampai 21.00 WIB. Pesan di luar jam itu dibaca pada jam layanan berikutnya.</p>
</div>
</section>
HTML],
        '/refund' => ['Pengembalian Dana', <<<'HTML'
<section class="public-page">
<h1>Pengembalian dana</h1>
<p class="muted">Versi legal 2026.12.27.3, terakhir diperbarui 27 Desember 2026.</p>
<div class="card">
<h2>Uji dulu pada masa coba</h2>
<p>Setiap akun baru mendapat masa coba gratis full 1 bulan (30 hari) yang mulai sesudah email terverifikasi. Gunakan masa itu untuk menguji router, voucher, cetak, dan halaman login di jaringan Anda sebelum membayar. Karena masa coba tersedia, pembayaran yang sudah terverifikasi dan masa aktifnya sudah berjalan pada dasarnya tidak dapat dikembalikan.</p>
</div>
<div class="card">
<h2>Keadaan yang dapat kami kembalikan</h2>
<ul>
<li>Anda membayar order yang sama lebih dari sekali dan kelebihan bayar terbukti masuk.</li>
<li>Dana terbukti masuk tetapi masa aktif tidak bertambah karena kesalahan kami dan kami tidak dapat mengaktifkannya.</li>
<li>Order ditolak padahal dana terbukti masuk dan layanan tidak dapat diaktifkan untuk order itu.</li>
</ul>
<p>Gangguan besar dari sisi kami dapat kami ganti dengan perpanjangan masa aktif atau pengembalian sebanding. Penilaiannya melihat lama gangguan dan masa aktif yang terdampak.</p>
<p>Bila Anda terlanjur membayar order yang sudah kedaluwarsa, membayar nominal yang dibulatkan, membayar kurang atau lebih dari total order, atau membayar tanpa kode unik order Anda, jangan menambah kekurangan dan jangan membayar lagi. Hubungi kami dan sertakan bukti beserta nama pembayar. Pembayaran seperti itu masuk pemeriksaan manual. Kami periksa riwayat penerimaan lebih dulu. Bila dana terbukti masuk dan belum pernah dipakai untuk order lain, kami bantu aktifkan masa aktif atau proses pengembalian sesuai hasil pemeriksaan. Bila dana tidak terbukti masuk, sudah pernah dipakai, atau buktinya tidak dapat dicocokkan, masa aktif tidak ditambah dan pengembalian tidak dapat diproses dari bukti itu.</p>
<p>Bila Anda membayar dua kali, kirim bukti kedua pembayaran. Satu pembayaran yang cocok dipakai untuk masa aktif Anda. Kelebihan pembayaran yang terbukti masuk dan belum pernah dipakai dapat dikembalikan atau, bila Anda setuju, dipakai untuk perpanjangan berikutnya. Jangan mengunggah bukti yang sama untuk order lain karena satu bukti dan satu transaksi hanya berlaku untuk satu order.</p>
<p>Kelebihan bayar dari kode unik yang sudah terverifikasi menjadi bagian dari total order dan tidak dikembalikan terpisah.</p>
</div>
<div class="card">
<h2>Cara mengajukan</h2>
<p>Kirim email ke <a href="mailto:support@vandiza.com">support@vandiza.com</a> dengan email akun Anda, referensi order, total persis yang Anda transfer, nama pembayar, tanggal dan jam bayar, dan bukti bayar. Jangan kirim kata sandi akun, kata sandi API router, atau berkas konfigurasi VPN.</p>
<p>Pengajuan diperiksa pada jam layanan pukul 08.00 sampai 21.00 WIB. Pengajuan di luar jam itu dibaca pada jam layanan berikutnya. Hasil pemeriksaan kami kirim lewat email. Kami dapat meminta keterangan tambahan bila nama pembayar, nominal, atau waktu pada bukti belum dapat dicocokkan dengan riwayat penerimaan.</p>
<p>Pengembalian dilakukan ke sumber pembayaran bila memungkinkan, atau ke rekening atas nama pembayar bila sumber pembayaran tidak dapat menerima pengembalian. Kami memeriksa nama pemilik tujuan sebelum mengirim dana. Waktu dana sampai bergantung pada penyedia pembayaran dan bank penerima.</p>
</div>
</section>
HTML],
        '/kontak' => ['Kontak dan Bantuan', <<<'HTML'
<section class="public-page">
<h1>Kontak dan bantuan</h1>
<p class="lead">Verifikasi pembayaran dan bantuan Mikhmon tersedia pukul 08.00 sampai 21.00 WIB. Pesan yang masuk di luar jam itu dibaca pada jam layanan berikutnya.</p>
<div class="card">
<h2>Email bantuan</h2>
<p><a href="mailto:support@vandiza.com">support@vandiza.com</a></p>
<p class="muted">Tulis dari email yang sama dengan email akun Anda agar pemeriksaan lebih cepat. Email verifikasi dan reset kata sandi dikirim dari mikhmon@vandiza.com, alamat itu untuk pengiriman pesan akun dan bukan kanal bantuan.</p>
</div>
<div class="card">
<h2>Agar cepat terbantu</h2>
<ul>
<li>Untuk pembayaran, sertakan referensi order, total persis yang Anda transfer, nama pembayar, tanggal dan jam bayar, dan bukti bayar.</li>
<li>Untuk router, sertakan nama usaha, versi RouterOS, port API yang Anda pakai, dan pesan galat yang tampil.</li>
<li>Untuk voucher atau login hotspot, jelaskan langkah yang sudah dicoba dan sertakan tangkapan layar yang tidak memuat kata sandi pelanggan.</li>
<li>Untuk verifikasi email yang belum sampai, tulis dari email akun Anda dan sertakan waktu Anda mendaftar. Periksa folder spam lebih dulu dan coba kirim ulang dari halaman verifikasi.</li>
<li>Untuk salah nominal, bayar dua kali, atau pengembalian dana, sertakan bukti tiap pembayaran dan jangan membayar lagi sebelum hasil pemeriksaan kami kabari.</li>
<li>Untuk penghapusan akun dan data, tulis dari email akun Anda dan nyatakan permintaan penghapusan dengan jelas. Kami memeriksa kepemilikan akun lebih dulu.</li>
</ul>
<p class="muted">Bantuan Mikhmon memeriksa akun, pembayaran, dan koneksi dari sisi aplikasi. Perbaikan konfigurasi router, jaringan, dan layanan internet di tempat Anda tetap perlu dilakukan dari sisi Anda, kami bantu arahkan langkah pemeriksaannya pada jam layanan.</p>
<p><strong>Jangan kirim</strong> kata sandi akun, tautan atau kode verifikasi, tautan atau kode reset, kata sandi API router, kunci privat, atau berkas konfigurasi VPN lewat email.</p>
</div>
<div class="card">
<h2>Baca dulu</h2>
<p class="row"><a class="btn ghost" href="/panduan">Panduan mulai</a> <a class="btn ghost" href="/syarat-layanan">Syarat layanan</a> <a class="btn ghost" href="/privasi">Privasi</a> <a class="btn ghost" href="/refund">Pengembalian dana</a></p>
</div>
</section>
HTML],
    ];
    return $pages[$path] ?? null;
}
