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

## Verifikasi email dan pencabutan sesi

49. ☐ Akun belum terverifikasi terkunci. Cara uji: daftar akun uji, sebelum membuka tautan email coba buka dashboard, router, VPN Remote, Langganan, buat order, dan unggah bukti. Bukti diterima: semua mengalihkan ke halaman verifikasi atau ditolak, hanya halaman verifikasi, akun, dan bantuan yang terbuka, masa coba belum berjalan.
50. ☐ Verifikasi memulai masa coba. Cara uji: buka tautan verifikasi dari email uji, tekan tombol verifikasi, catat tanggal berakhir. Bukti diterima: trial gratis full 1 bulan (30 hari) mulai hari verifikasi, dashboard terbuka, tautan yang sama tidak bisa dipakai dua kali.
51. ☐ Token hanya hash dan kedaluwarsa. Cara uji: periksa tabel token verifikasi dan reset di database uji, coba token yang sudah kedaluwarsa dan token lama sesudah kirim ulang. Bukti diterima: yang tersimpan hash, token kedaluwarsa dan token lama ditolak dengan pesan umum.
52. ☐ Respons anti enumerasi. Cara uji: daftar ulang dengan email yang sudah punya akun, minta kirim ulang verifikasi dan reset untuk email terdaftar dan tidak terdaftar. Bukti diterima: kalimat respons sama, tidak ada akun atau sesi baru dari pendaftaran duplikat, pemilik email menerima pemberitahuan.
53. ☐ Batas laju kirim ulang dan reset. Cara uji: minta kirim ulang verifikasi dan reset beruntun melewati batas. Bukti diterima: email berhenti diterbitkan sesudah batas, respons halaman tetap sama, kotak masuk tidak dibanjiri.
54. ☐ Token tidak tinggal di outbox dan log. Cara uji: sesudah email verifikasi dan reset terkirim, periksa outbox, access log Caddy, dan log container. Bukti diterima: isi email bertoken pada outbox sudah terhapus, token tidak tampil pada log, tautan memakai fragment.
55. ☐ Ganti dan reset kata sandi mencabut sesi lain. Cara uji: masuk dari dua peramban, ganti kata sandi dari peramban pertama, lalu reset kata sandi dari email. Bukti diterima: sesi kedua dikeluarkan pada kedua kejadian, sesi yang mengganti tetap masuk, sesudah reset masuk lagi dengan kata sandi baru.
56. ☐ Base URL production terkunci. Cara uji: pada staging production, atur base URL ke domain lain dan kirim permintaan dengan header Host palsu. Bukti diterima: deploy atau pembuatan tautan email ditolak, tautan yang sah selalu memakai mikhmon.vandiza.com.

57. ☐ Login Google aman dan tidak melewati gerbang akun. Cara uji: dengan kredensial kosong periksa tombol tidak tampil dan route Google menolak tanpa sesi, lalu sesudah OAuth client uji dipasang coba akun baru Google, akun lama Gmail email sama, akun lama email domain lain, email Google berbeda, admin Google, dan reset kata sandi. Bukti diterima: trial akun baru mulai, akun lama domain lain tidak tertaut otomatis tetapi bisa menautkan sesudah masuk kata sandi, email berbeda ditolak, panel admin tetap tertutup sebelum TOTP, reset menghapus tautan lama, audit dan log tidak memuat code, token, secret, atau subject polos.

## Legal dan dokumen operasi

58. ☐ Halaman publik selaras satu sama lain. Cara uji: baca halaman utama, /panduan, /syarat-layanan, /privasi, /refund, dan /kontak, cocokkan harga, trial gratis full 1 bulan (30 hari) sesudah verifikasi email, QRIS statis kode unik Rp1 sampai Rp999, order 24 jam, wajib nama pembayar dan bukti, serta jam layanan 08.00 sampai 21.00 WIB. Bukti diterima: daftar halaman dan tidak ada angka atau janji yang bertentangan.
59. ☐ Copy pelanggan tidak menyebut merchant di balik QR dan tidak menjanjikan bantuan 24 jam atau tim besar. Cara uji: cari nama merchant, klaim 24 jam layanan, dan klaim tim pada halaman publik, halaman Langganan pelanggan, dan email pelanggan. Bukti diterima: hasil cari bersih untuk pelanggan, nama merchant hanya tampil di admin dan dokumen internal.
60. ☐ Batas router dan VPN ditulis benar. Cara uji: cocokkan panduan dan syarat dengan perilaku aplikasi, satu akun satu router, Standar VPN router untuk API, Plus Remote satu owner Winbox dan API router sendiri, VPN beku saat kedaluwarsa atau suspend. Bukti diterima: tangkapan layar halaman publik dan hasil uji paket Standar serta Plus.
61. ☐ Salah nominal, bayar dua kali, dan bayar order kedaluwarsa punya jalan keluar yang sama di publik dan SOP. Cara uji: baca panduan, syarat, refund, kontak, onboarding, dan runbook, lalu simulasikan order pemeriksaan manual. Bukti diterima: pelanggan diminta tidak menambah kekurangan dan tidak membayar lagi, aktivasi hanya dari riwayat penerimaan, kelebihan terbukti bisa refund, bukti dan ID transaksi tidak bisa dipakai ulang.
62. ☐ Retensi ditulis sesuai kode dan keputusan yang belum dikunci ditandai. Cara uji: cocokkan privasi dan runbook dengan worker, outbox, token, audit, bukti pembayaran, dan backup lokal 14 hari minimum 3. Bukti diterima: tidak ada angka retensi akhir yang dijanjikan sebelum Bagus mengunci masa simpan bukti, audit, metadata outbox, akun tidak aktif, dan backup luar server.
63. ☐ Hapus akun dan data bisa dijalankan manual tanpa menghidupkan akun lagi. Cara uji: pakai akun uji, minta hapus dari email akun, suspend, cabut VPN, hapus data operasional mengikuti SOP, restore backup lama di lingkungan terisolasi, terapkan daftar akun terhapus. Bukti diterima: login ditolak, VPN tidak aktif, data operasional hilang dari layanan aktif, catatan pembayaran dan audit yang masih disimpan tercatat alasannya, akun tidak hidup lagi sesudah restore.
64. ☐ Isolasi Vandiza-server-02 terbukti sebelum deploy. Cara uji: preflight kapasitas, port 8323, UDP 51820, TCP 1195, subnet 172.30.77.0/24, folder, volume, jaringan, environment, dan reverse proxy. Bukti diterima: catatan preflight, tidak ada bentrok, layanan lama server-02 tetap sehat, Mikhmon tidak berada di server-01 Velonix.
65. ☐ Keputusan legal Bagus tercatat atau gerbang tayang tetap tertutup. Cara uji: periksa daftar keputusan di runbook, identitas penyedia, alamat dan kanal resmi, pajak dan invoice, hukum dan sengketa, pengungkapan penyedia dan lokasi data, batas dan biaya refund, retensi akhir, hapus akun, dan isi akhir halaman publik. Bukti diterima: keputusan tertulis Bagus per butir atau status belum siap tayang yang jelas.

## Keputusan akhir

66. ☐ Semua butir di atas lulus atau punya catatan pengecualian tertulis yang disetujui pemilik. Cara uji: rekap hasil per butir beserta tautan buktinya. Bukti diterima: rekap lengkap dengan nama reviewer, tanggal review, dan keputusan siap atau belum siap beserta alasannya.
