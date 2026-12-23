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
<p class="lead">Masa coba gratis berjalan 7 hari sejak akun dibuat. Satu akun mencakup satu router. Pakai masa coba untuk membuktikan Mikhmon di jaringan Anda sendiri sebelum membayar.</p>
<div class="card">
<h2>Urutan yang aman</h2>
<ol class="steps">
<li><strong>Buat akun dengan email aktif.</strong> Pilih Standar Rp10.000 per bulan atau Plus Remote Rp15.000 per bulan. Paket bisa diganti saat perpanjang.</li>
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
<li>Email akun Anda aktif dan bisa menerima pesan dari Vandiza Tech.</li>
</ul>
<p class="muted">Hasil koneksi bergantung pada konfigurasi router, jaringan, dan penyedia internet Anda. Karena itu kami menyediakan masa coba dan tidak menjanjikan semua konfigurasi langsung cocok tanpa penyesuaian.</p>
</div>
<div class="card">
<h2>Cara perpanjang</h2>
<p>Buat order di menu Langganan. Kode pembayaran QRIS diterbitkan admin pada jam layanan dan berlaku 20 menit sejak diterbitkan. Bayar nominal yang persis sama dan periksa nama penerima Vandiza Tech sebelum membayar. Sesudah membayar, wajib unggah bukti bayar di menu Langganan. Masa aktif bertambah sesudah pembayaran cocok dan disetujui admin.</p>
<p>Verifikasi pembayaran dan bantuan tersedia pukul 08.00 sampai 21.00 WIB. Order atau bukti yang masuk di luar jam itu diperiksa pada jam layanan berikutnya.</p>
<p class="row"><a class="btn" href="/daftar">Coba gratis 7 hari</a> <a class="btn ghost" href="/kontak">Hubungi bantuan</a></p>
</div>
</section>
HTML],
        '/syarat-layanan' => ['Syarat Layanan', <<<'HTML'
<section class="public-page">
<h1>Syarat layanan Mikhmon</h1>
<p class="muted">Terakhir diperbarui 23 Desember 2026. Layanan ini disediakan oleh Vandiza Tech melalui mikhmon.vandiza.com.</p>
<div class="card">
<h2>Layanan dan akun</h2>
<p>Mikhmon membantu operator hotspot mengelola satu router, profil user, voucher, user hotspot, tema voucher, tema login hotspot, dan laporan penjualan. Plus Remote menambah akses owner untuk membuka Winbox router Anda sendiri melalui VPN Remote.</p>
<p>Anda wajib memberi data akun yang benar dan menjaga kata sandi akun, kata sandi API router, serta berkas konfigurasi VPN Anda. Aktivitas dari akun Anda menjadi tanggung jawab Anda. Segera hubungi kami bila Anda menduga akun dipakai orang lain.</p>
<p>Satu akun mencakup satu router. Bila Anda butuh router tambahan, hubungi kami sebelum membeli paket lain agar datanya tidak tercampur.</p>
</div>
<div class="card">
<h2>Masa coba, harga, dan masa aktif</h2>
<p>Akun baru mendapat masa coba gratis 7 hari. Masa coba ditujukan untuk pengguna baru dan penyalahgunaan masa coba dapat kami batasi.</p>
<p>Standar berharga Rp10.000 per bulan. Plus Remote berharga Rp15.000 per bulan. Satu bulan yang dibeli menambah masa aktif 30 hari. Harga untuk periode berikutnya dapat berubah dan akan kami tampilkan sebelum Anda membuat order baru. Order yang sudah diterbitkan mengikuti nominal pada order itu.</p>
<p>Bila masa aktif berakhir, akses aplikasi dikunci dan VPN dibekukan. Data Anda tidak langsung dihapus karena masa aktif berakhir. Anda tetap bisa masuk untuk membuat order perpanjang.</p>
</div>
<div class="card">
<h2>Pembayaran</h2>
<p>Pembayaran memakai kode QRIS yang diterbitkan admin untuk tiap order. Kode berlaku 20 menit sejak diterbitkan. Bayar nominal yang persis sama, periksa nama penerima Vandiza Tech, lalu wajib unggah bukti bayar di menu Langganan.</p>
<p>Pembayaran dianggap lunas sesudah kami mencocokkan bukti dengan riwayat penerimaan dan menyetujui order. Bukti bayar saja belum berarti masa aktif sudah bertambah. Jangan membayar kode yang sudah kedaluwarsa. Buat order baru atau hubungi kami.</p>
<p>Verifikasi pembayaran tersedia pukul 08.00 sampai 21.00 WIB. Order atau bukti yang masuk di luar jam itu diperiksa pada jam layanan berikutnya.</p>
</div>
<div class="card">
<h2>Tanggung jawab operator</h2>
<p>Anda bertanggung jawab atas router, jaringan, harga voucher, isi halaman login, dan layanan internet yang Anda jual ke pelanggan Anda. Simpan salinan konfigurasi router sebelum memasang script VPN atau mengganti berkas login hotspot. Uji perubahan pada voucher jumlah kecil sebelum dipakai luas.</p>
<p>Dilarang memakai Mikhmon untuk mengganggu jaringan orang lain, menembus akses tanpa izin, menyebar program berbahaya, atau melanggar hukum. Kami dapat membekukan atau menutup akun yang terbukti disalahgunakan.</p>
</div>
<div class="card">
<h2>Ketersediaan dan perubahan layanan</h2>
<p>Kami berupaya menjaga Mikhmon tetap bisa diakses dan memberi tahu pemeliharaan yang direncanakan melalui situs atau email akun. Gangguan dapat terjadi karena pemeliharaan, server, jaringan, atau penyedia lain. Kami tidak menjanjikan layanan bebas gangguan setiap saat.</p>
<p>Fitur dapat ditambah, diubah, atau dihentikan. Perubahan penting pada syarat ini akan kami tampilkan di halaman ini. Bila Anda tidak setuju, Anda dapat berhenti memakai layanan dan tidak memperpanjang masa aktif.</p>
<p>Sejauh diizinkan hukum, tanggung jawab Vandiza Tech atas kerugian langsung dari layanan berbayar dibatasi sebesar biaya langganan yang Anda bayar untuk periode berjalan. Ketentuan pengembalian dana dibaca di halaman <a href="/refund">pengembalian dana</a>.</p>
<p>Pertanyaan tentang syarat ini dapat dikirim ke <a href="mailto:support@vandiza.com">support@vandiza.com</a> pada pukul 08.00 sampai 21.00 WIB.</p>
</div>
</section>
HTML],
        '/privasi' => ['Kebijakan Privasi', <<<'HTML'
<section class="public-page">
<h1>Kebijakan privasi Mikhmon</h1>
<p class="muted">Terakhir diperbarui 23 Desember 2026. Kebijakan ini menjelaskan data yang diproses Vandiza Tech saat Anda memakai Mikhmon di mikhmon.vandiza.com.</p>
<div class="card">
<h2>Data yang kami proses</h2>
<ul>
<li>Nama, nama usaha, alamat email, dan kata sandi akun dalam bentuk hash.</li>
<li>Data operasional yang Anda masukkan, seperti router, profil, voucher, user hotspot, laporan penjualan, tema, dan catatan aktivitas.</li>
<li>Alamat router, port API, username API, dan kata sandi API router. Kata sandi API disimpan dalam bentuk terenkripsi di aplikasi.</li>
<li>Data order pembayaran, kode pembayaran, bukti bayar yang Anda unggah, status verifikasi, dan riwayat masa aktif.</li>
<li>Data teknis untuk keamanan, seperti alamat IP percobaan masuk, waktu aktivitas, dan catatan galat aplikasi.</li>
<li>Secret VPN yang dibutuhkan agar router dan owner Anda bisa terhubung. Kunci privat god Vandiza tidak disimpan di aplikasi.</li>
</ul>
<p>Data pelanggan hotspot yang Anda masukkan tetap menjadi tanggung jawab Anda sebagai operator. Masukkan hanya data yang memang Anda butuhkan.</p>
</div>
<div class="card">
<h2>Tujuan pemrosesan</h2>
<p>Data dipakai untuk membuat akun, menjalankan masa coba dan langganan, menyinkronkan voucher ke router Anda, menerbitkan dan memverifikasi pembayaran, mengirim email akun, menjaga keamanan, membuat salinan cadangan, dan menjawab permintaan bantuan.</p>
<p>Kami tidak menjual data pribadi Anda.</p>
</div>
<div class="card">
<h2>Pihak yang membantu layanan</h2>
<p>Data dapat diproses oleh penyedia server tempat Mikhmon berjalan, penyedia email untuk mengirim pesan akun, dan penyedia pembayaran QRIS untuk menerima pembayaran. Tiap pihak hanya menerima data yang dibutuhkan untuk tugasnya. Data juga dapat dibuka bila diwajibkan hukum atau untuk melindungi keamanan layanan dan penggunanya.</p>
</div>
<div class="card">
<h2>Keamanan dan salinan cadangan</h2>
<p>Data tiap pelanggan disimpan pada database tersendiri. Kata sandi akun disimpan sebagai hash. Secret router dan VPN disimpan terenkripsi di aplikasi. Akses admin dibatasi dan aksi penting dicatat.</p>
<p>Salinan cadangan dibuat agar layanan bisa dipulihkan sesudah gangguan. Salinan cadangan disimpan bergulir dan terhapus mengikuti jadwal retensi. Bukti pembayaran dan catatan transaksi disimpan seperlunya untuk pembukuan, verifikasi, dan penyelesaian sengketa.</p>
</div>
<div class="card">
<h2>Cookie</h2>
<p>Mikhmon memakai cookie sesi agar Anda tetap masuk dan agar formulir terlindungi dari permintaan palsu. Cookie ini dibutuhkan untuk menjalankan akun dan bukan cookie iklan.</p>
</div>
<div class="card">
<h2>Hak Anda</h2>
<p>Anda dapat meminta akses, perbaikan, atau penghapusan data akun melalui <a href="mailto:support@vandiza.com">support@vandiza.com</a>. Kami akan memeriksa kepemilikan akun sebelum memenuhi permintaan. Sebagian catatan transaksi dan keamanan dapat tetap disimpan bila masih dibutuhkan untuk pembukuan, pencegahan penyalahgunaan, atau kewajiban hukum.</p>
<p>Bantuan privasi tersedia pukul 08.00 sampai 21.00 WIB. Pesan di luar jam itu dibaca pada jam layanan berikutnya.</p>
</div>
</section>
HTML],
        '/refund' => ['Pengembalian Dana', <<<'HTML'
<section class="public-page">
<h1>Pengembalian dana</h1>
<p class="muted">Terakhir diperbarui 23 Desember 2026.</p>
<div class="card">
<h2>Uji dulu pada masa coba</h2>
<p>Setiap akun baru mendapat masa coba gratis 7 hari. Gunakan masa itu untuk menguji router, voucher, cetak, dan halaman login di jaringan Anda sebelum membayar. Karena masa coba tersedia, pembayaran yang sudah terverifikasi dan masa aktifnya sudah berjalan pada dasarnya tidak dapat dikembalikan.</p>
</div>
<div class="card">
<h2>Keadaan yang dapat kami kembalikan</h2>
<ul>
<li>Anda membayar order yang sama lebih dari sekali dan kelebihan bayar terbukti masuk.</li>
<li>Dana terbukti masuk tetapi masa aktif tidak bertambah karena kesalahan kami dan kami tidak dapat mengaktifkannya.</li>
<li>Order ditolak padahal dana terbukti masuk dan layanan tidak dapat diaktifkan untuk order itu.</li>
</ul>
<p>Gangguan besar dari sisi kami dapat kami ganti dengan perpanjangan masa aktif atau pengembalian sebanding. Penilaiannya melihat lama gangguan dan masa aktif yang terdampak.</p>
<p>Bila Anda terlanjur membayar kode yang sudah kedaluwarsa, hubungi kami dan sertakan bukti. Kami periksa riwayat penerimaan lebih dulu. Bila dana terbukti masuk, kami bantu aktifkan masa aktif atau proses pengembalian sesuai hasil pemeriksaan.</p>
</div>
<div class="card">
<h2>Cara mengajukan</h2>
<p>Kirim email ke <a href="mailto:support@vandiza.com">support@vandiza.com</a> dengan email akun Anda, referensi order, nominal, tanggal bayar, dan bukti bayar. Jangan kirim kata sandi akun, kata sandi API router, atau berkas konfigurasi VPN.</p>
<p>Pengajuan diperiksa pada jam layanan pukul 08.00 sampai 21.00 WIB. Hasil pemeriksaan kami kirim lewat email. Pengembalian dilakukan ke sumber pembayaran bila memungkinkan, atau ke rekening atas nama pembayar bila sumber pembayaran tidak dapat menerima pengembalian. Waktu dana sampai bergantung pada penyedia pembayaran dan bank penerima.</p>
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
<p class="muted">Tulis dari email yang sama dengan email akun Anda agar pemeriksaan lebih cepat.</p>
</div>
<div class="card">
<h2>Agar cepat terbantu</h2>
<ul>
<li>Untuk pembayaran, sertakan referensi order, nominal, tanggal bayar, dan bukti bayar.</li>
<li>Untuk router, sertakan nama usaha, versi RouterOS, port API yang Anda pakai, dan pesan galat yang tampil.</li>
<li>Untuk voucher atau login hotspot, jelaskan langkah yang sudah dicoba dan sertakan tangkapan layar yang tidak memuat kata sandi pelanggan.</li>
</ul>
<p><strong>Jangan kirim</strong> kata sandi akun, kata sandi API router, kunci privat, atau berkas konfigurasi VPN lewat email.</p>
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
