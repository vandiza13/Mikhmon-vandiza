# Checklist Review Mikhmon Online SaaS Vandiza

Checklist ini dipakai reviewer akhir sebelum produk dinyatakan siap. Setiap butir wajib diuji pada lingkungan uji lokal atau staging, bukan server produksi. Tandai lulus hanya bila bukti yang diterima benar benar ada dan bisa diulang.

## Aturan main review

1. ☐ Lingkungan uji terpisah dari produksi, DNS, dan Instabox. Cara uji: catat alamat lingkungan uji dan pastikan tidak ada koneksi ke router pelanggan asli. Bukti diterima: catatan alamat uji dan tangkapan layar halaman awal.
2. ☐ Data uji memakai dua tenant berbeda, sebut saja Tenant A sebagai owner dan Tenant B sebagai non owner, masing masing punya satu router, satu profil voucher, beberapa voucher, dan satu tema tersimpan. Cara uji: buat data itu lewat antarmuka biasa, bukan suntik manual ke database, kecuali untuk skenario kedaluwarsa. Bukti diterima: daftar akun uji tanpa kata sandi, tangkapan layar dashboard kedua tenant.
3. ☐ Mode simulasi RouterOS dipakai untuk semua uji router. Cara uji: aktifkan mode simulasi lalu jalankan tambah router, uji koneksi, dan buat voucher. Bukti diterima: log simulasi dan hasil di antarmuka, tanpa alamat router asli.

## Isolasi tenant dan IDOR

4. ☐ Voucher milik Tenant A tidak bisa dilihat Tenant B. Cara uji: masuk sebagai Tenant B, lalu buka alamat detail, ubah, hapus, cetak, dan ekspor voucher milik Tenant A dengan mengganti nomor id pada alamat. Bukti diterima: semua permintaan ditolak dengan pesan tidak ditemukan atau tidak berhak, dan data Tenant A tidak berubah.
5. ☐ Router milik Tenant A tidak bisa diakses Tenant B. Cara uji: sebagai Tenant B, buka halaman router Tenant A, coba ubah nama, uji koneksi, dan hapus lewat alamat langsung. Bukti diterima: penolakan di semua aksi, router Tenant A tetap utuh, tidak ada kredensial router yang bocor di respons.
6. ☐ User hotspot milik Tenant A tidak bisa dimanipulasi Tenant B. Cara uji: sebagai Tenant B, panggil aksi lihat, nonaktifkan, hapus, dan ubah masa aktif user Tenant A. Bukti diterima: penolakan di semua aksi dan daftar user Tenant A tidak berubah.
7. ☐ Unduhan tema hanya untuk pemiliknya. Cara uji: sebagai Tenant B dan sebagai pengunjung tanpa login, unduh berkas tema voucher dan tema login hotspot milik Tenant A lewat alamat langsung. Bukti diterima: unduhan ditolak, isi berkas tidak terkirim, dan unduhan oleh Tenant A sendiri tetap berhasil.
8. ☐ Berkas database tenant tidak bisa diunduh dari web. Cara uji: coba buka alamat berkas SQLite pusat dan SQLite tenant lewat tebakan path umum dan lewat tautan langsung. Bukti diterima: respons ditolak atau tidak ditemukan, tidak ada isi database yang terkirim.
9. ☐ Setiap kueri data tenant selalu terikat tenant yang sedang login. Cara uji: baca kode pada jalur voucher, router, user, dan tema, cari kueri yang hanya memakai id tanpa syarat tenant. Bukti diterima: catatan hasil baca kode per berkas, tidak ada kueri tanpa syarat tenant yang tersisa.

## Autentikasi dan rate limit

10. ☐ Login salah ditolak dan tidak membocorkan info akun. Cara uji: coba kata sandi salah, email tidak terdaftar, dan email kosong. Bukti diterima: pesan galat sama untuk email tidak terdaftar dan kata sandi salah, tidak ada petunjuk akun mana yang ada.
11. ☐ Rate limit login bekerja. Cara uji: kirim percobaan login gagal beruntun sampai melewati batas yang ditetapkan, lalu coba lagi dengan kata sandi benar. Bukti diterima: percobaan diblokir sementara atau diminta tunggu, tercatat waktunya, dan login normal kembali setelah masa tunggu lewat.
12. ☐ Rate limit juga berlaku pada daftar akun dan lupa kata sandi. Cara uji: kirim permintaan beruntun pada kedua formulir. Bukti diterima: pembatasan muncul dan tidak ada email atau akun ganda yang tercipta berlebihan.
13. ☐ Kata sandi tersimpan terhash kuat. Cara uji: periksa baris user uji di database pusat. Bukti diterima: nilai tersimpan berupa hash dari fungsi bawaan PHP, bukan teks polos, dan tidak tampil di halaman mana pun.
14. ☐ Halaman dalam tidak bisa dibuka tanpa login. Cara uji: keluar akun, lalu buka langsung alamat dashboard, voucher, router, user, tema, dan langganan. Bukti diterima: semua mengalihkan ke halaman login.

## CSRF

15. ☐ Semua formulir pengubah data membawa token CSRF. Cara uji: periksa formulir tambah, ubah, hapus, dan pengaturan, lalu kirim ulang permintaan tanpa token dan dengan token palsu. Bukti diterima: permintaan tanpa token sah ditolak dan data tidak berubah.
16. ☐ Aksi hapus tidak berjalan lewat tautan GET biasa. Cara uji: buka alamat hapus voucher, router, dan user secara langsung di peramban. Bukti diterima: tidak ada data terhapus, aksi hanya berjalan lewat formulir POST bertoken.

## XSS

17. ☐ Nama voucher, nama router, nama usaha, dan catatan bebas tidak bisa menyuntik skrip. Cara uji: isi kolom itu dengan muatan uji seperti tag script dan atribut onerror, simpan, lalu buka halaman daftar, detail, cetak, dan ekspor. Bukti diterima: muatan tampil sebagai teks biasa, tidak ada dialog atau skrip yang berjalan.
18. ☐ Isi tema buatan user tidak menjalankan skrip di halaman aplikasi. Cara uji: masukkan muatan skrip ke kolom teks tema, simpan, buka pratinjau. Bukti diterima: pratinjau aman, muatan tidak berjalan, dan berkas unduhan tema tetap sesuai isi yang diizinkan.

## SQL injection

19. ☐ Semua masukan memakai prepared statement. Cara uji: baca kode jalur login, pencarian voucher, filter user, dan pengaturan router, cari penggabungan string ke kueri. Bukti diterima: catatan per berkas bahwa kueri memakai parameter terikat.
20. ☐ Muatan injeksi tidak menembus login dan pencarian. Cara uji: coba pola kutip tunggal dan pola OR pada login, pencarian voucher, dan filter nama. Bukti diterima: tidak ada login yang lolos, hasil pencarian kosong atau wajar, tidak ada galat database yang tampil ke user.

## Sesi

21. ☐ Cookie sesi aman. Cara uji: periksa cookie setelah login di alat pengembang peramban. Bukti diterima: cookie bersifat HttpOnly, SameSite terpasang, dan Secure aktif pada lingkungan HTTPS.
22. ☐ Id sesi berganti setelah login dan setelah ganti kata sandi. Cara uji: catat id sesi sebelum login, sesudah login, dan sesudah ganti kata sandi. Bukti diterima: tiga nilai berbeda dan sesi lama tidak bisa dipakai lagi.
23. ☐ Keluar akun benar benar mengakhiri sesi. Cara uji: keluar akun, lalu tombol kembali dan buka ulang alamat dashboard. Bukti diterima: tetap dialihkan ke login, halaman dalam tidak tampil dari cache.
24. ☐ Sesi kedaluwarsa setelah diam melewati batas yang ditetapkan. Cara uji: diamkan sesi melewati batas, atau majukan waktu uji bila tersedia, lalu lakukan aksi. Bukti diterima: diminta login ulang dan aksi tidak terlaksana.

## Langganan dan kedaluwarsa

25. ☐ Harga tampil benar, yaitu Rp10.000 dan Rp15.000 per bulan sesuai paket. Cara uji: buka halaman paket sebagai pengunjung dan sebagai user login. Bukti diterima: tangkapan layar kedua harga dan nama paket yang cocok dengan penawaran.
26. ☐ Tenant kedaluwarsa terkunci dari aksi utama. Cara uji: buat tenant uji yang masa langganannya sudah lewat, lalu coba buat voucher, tambah router, ubah user, dan unduh tema. Bukti diterima: semua aksi utama ditolak dengan pesan bahasa Indonesia yang jelas, data lama tetap aman dan tidak terhapus.
27. ☐ Tenant kedaluwarsa masih bisa masuk untuk perpanjang. Cara uji: login sebagai tenant kedaluwarsa dan buka halaman langganan. Bukti diterima: halaman langganan dan petunjuk perpanjang bisa dibuka, halaman lain terkunci.
28. ☐ Perpanjang mengembalikan akses penuh. Cara uji: tandai pembayaran uji sebagai lunas lewat jalur admin atau simulasi, lalu ulangi aksi utama. Bukti diterima: akses pulih tanpa perlu buat akun baru dan data lama kembali tampil.
29. ☐ Batas paket ditegakkan. Cara uji: pada paket yang lebih kecil, coba lewati batas router atau voucher yang ditetapkan. Bukti diterima: penolakan yang sopan dalam bahasa Indonesia dan ajakan naik paket, bukan galat mentah.

## Backup dan restore

30. ☐ Backup database pusat dan database tenant bisa dibuat. Cara uji: jalankan prosedur backup pada lingkungan uji. Bukti diterima: berkas backup tercipta dengan cap waktu, ukuran masuk akal, dan tersimpan di luar folder publik web.
31. ☐ Restore terbukti, bukan hanya backup tercipta. Cara uji: hapus satu voucher uji, restore dari backup ke salinan lingkungan uji, lalu periksa datanya. Bukti diterima: voucher dan data tenant lain kembali seperti sebelum dihapus, login tetap bisa.
32. ☐ Backup tidak ikut terunduh publik dan tidak berisi secret terbuka. Cara uji: coba buka alamat berkas backup dari web dan periksa isi paket backup. Bukti diterima: unduhan ditolak dan tidak ada berkas konfigurasi berisi secret di dalam paket.

## Tema voucher

33. ☐ Enam tema voucher tersedia dan bisa dipilih. Cara uji: buka galeri tema voucher, hitung pilihan, terapkan satu per satu. Bukti diterima: tangkapan layar galeri berisi enam tema dan pratinjau tiap tema tampil.
34. ☐ Hasil cetak voucher rapi dan datanya benar. Cara uji: cetak atau unduh hasil tiap tema untuk voucher uji. Bukti diterima: nama usaha, kode voucher, harga, dan masa aktif tampil benar, tidak ada teks terpotong, kode tidak tertukar antar voucher.
35. ☐ Cetak banyak voucher tidak rusak tata letaknya. Cara uji: cetak satu batch berisi banyak voucher pada ukuran kertas yang didukung. Bukti diterima: hasil cetak atau PDF rapi, tidak ada voucher menimpa voucher lain.

## Tema login hotspot

36. ☐ Enam tema login hotspot tersedia dan bisa diunduh. Cara uji: buka galeri tema login, hitung pilihan, unduh tiap tema. Bukti diterima: enam berkas terunduh dan bisa dibuka.
37. ☐ Variabel MikroTik utuh di semua tema. Cara uji: periksa berkas hasil unduhan tiap tema, cari variabel bawaan hotspot seperti $(username), $(password), $(link-login-only), $(link-orig), dan $(error) sesuai kebutuhan tema. Bukti diterima: daftar per tema bahwa variabel yang dibutuhkan ada, tidak terpotong, tidak berubah jadi teks biasa, dan formulir login mengarah ke alamat login MikroTik.
38. ☐ Tema login tampil benar tanpa koneksi internet. Cara uji: buka berkas tema secara lokal tanpa jaringan. Bukti diterima: tampilan utuh, tidak ada gambar atau huruf yang bergantung pada alamat luar.
39. ☐ Nama usaha dan logo tenant tampil di tema hasil unduhan. Cara uji: ubah nama usaha tenant uji, unduh ulang tema. Bukti diterima: nama baru tampil dan tidak ada nama tenant lain yang ikut terbawa.

## Render desktop dan ponsel

40. ☐ Halaman utama, login, dashboard, voucher, router, dan tema rapi di desktop. Cara uji: buka tiap halaman pada lebar layar desktop dan ambil tangkapan layar. Bukti diterima: tidak ada teks menimpa, tombol terpotong, atau gulir menyamping.
41. ☐ Halaman yang sama rapi di ponsel. Cara uji: buka pada lebar ponsel sungguhan atau emulasi 360 piksel, coba menu, formulir, dan tabel. Bukti diterima: tangkapan layar ponsel, menu bisa dibuka, tabel bisa digeser atau berubah bentuk dengan wajar, tombol mudah disentuh.
42. ☐ Aksi penting bisa diselesaikan dari ponsel. Cara uji: login, buat voucher, dan unduh tema hanya dari tampilan ponsel. Bukti diterima: tiga aksi selesai tanpa perlu memutar layar atau memperkecil tampilan.

## Bahasa dan teks pelanggan

43. ☐ Seluruh teks pelanggan berbahasa Indonesia yang wajar. Cara uji: telusuri halaman publik, dashboard, pesan galat, dan pesan sukses. Bukti diterima: daftar halaman yang diperiksa, tidak ada teks Inggris tersisa kecuali istilah teknis yang memang umum, tidak ada galat mentah PHP atau database yang tampil.
44. ☐ Teks pelanggan tidak memakai dash marks dan tidak menjanjikan berlebihan. Cara uji: baca teks halaman publik, paket, dan pesan kunci langganan. Bukti diterima: tidak ada tanda pisah panjang pada teks pelanggan, harga dan batas layanan ditulis apa adanya, nama produk tetap Mikhmon.

## Secret dan repo

45. ☐ Tidak ada secret di repo. Cara uji: pindai seluruh berkas proyek untuk pola kata sandi, token, kunci API, dan berkas konfigurasi berisi nilai asli, termasuk riwayat git bila ada. Bukti diterima: hasil pindai bersih, berkas contoh konfigurasi hanya berisi nilai contoh, berkas konfigurasi asli masuk daftar abaikan git.
46. ☐ Secret tidak bocor lewat halaman dan log. Cara uji: picu galat pada lingkungan uji, buka halaman galat dan berkas log yang bisa diakses web. Bukti diterima: halaman galat umum dan sopan, log tidak bisa dibuka dari web, tidak ada kredensial router atau database yang tampil.
47. ☐ Folder storage dan berkas tenant berada di luar folder publik. Cara uji: periksa struktur proyek dan coba akses langsung dari web. Bukti diterima: catatan struktur folder dan penolakan akses seperti pada butir delapan.

## Keputusan akhir

48. ☐ Semua butir di atas lulus atau punya catatan pengecualian tertulis yang disetujui pemilik. Cara uji: rekap hasil per butir beserta tautan buktinya. Bukti diterima: rekap lengkap dengan nama reviewer, tanggal review, dan keputusan siap atau belum siap beserta alasannya.
