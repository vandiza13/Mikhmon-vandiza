# Kontrak desain motion Mikhmon SaaS

Tanggal: 1 Januari 2027 malam WIB
Permintaan Bagus: poles Mikhmon memakai efek motion yang membuat mewah.

## Riset referensi nyata

1. Material Design 3, easing and duration. Emphasized untuk transisi yang
   mulai dan selesai di layar, decelerate untuk elemen masuk, accelerate
   untuk elemen keluar. Durasi membesar mengikuti luas dan jarak gerak.
   Pelajaran: satu bahasa easing, masuk lebih lembut dan sedikit lebih
   lama, keluar lebih singkat. Tidak ditiru: gaya visual Material.
2. web.dev, transitions dan prefers reduced motion. Animasi transform
   dan opacity lebih ringan daripada width dan height. Gerak yang bisa
   membuat tidak nyaman wajib dikurangi saat pengguna meminta.
   Pelajaran: hanya transform, opacity, warna, bayangan. Reduced motion
   mematikan gerak dekoratif dan hitung angka.
3. Reel belajar Bagus yang sudah ditonton langsung 31 Desember 2026.
   Madolabs: bottom sheet naik, bottom navigation jangkauan jempol,
   settle singkat. Uiximran: button morph, check morph, odometer,
   skeleton sweep sebagai umpan balik, bukan hiasan. Code.xr Sidebar V11:
   indikator aktif mengikuti, label fade slide, satu tween lebar, rasa
   premium dari kelembutan. Pelajaran: indikator navigasi hidup, tombol
   menunjukkan diterima dan berjalan, angka dashboard bergulir tenang.
   Tidak ditiru: burgundy, glass, ungu, animasi panjang.
4. Catatan pola UI Vandiza 30 Desember 2026. Gerak menjelaskan hubungan,
   container transform dan fade through, skeleton menyerupai isi akhir,
   refresh mempertahankan data lama, layar kerja tanpa confetti, card
   shuffle, dial hias, atau animasi semua kartu.

## Lensa produk

Operator hotspot membuka Mikhmon dari ponsel dan desktop untuk membuat
voucher, melihat user aktif, profil, laporan, dan router. Menu dan flow
familiar Mikhmon asli dipertahankan utuh. Mewah berarti terasa mahal
dari ketepatan: halaman berganti tanpa lompat kasar, navigasi aktif
jelas, angka penting tiba dengan tenang, tombol terasa ditekan,
voucher terasa seperti kartu fisik, dan tidak ada gerak yang membuat
operator menunggu.

## Kontrak

Pengguna dan pekerjaan: operator hotspot, pekerjaan harian voucher,
user, profil, active, laporan, router, langganan.
Objek baca pertama: judul halaman, status, lalu angka atau tabel kerja.
Tindakan utama: tetap tombol dan menu yang sudah ada, tidak digeser.
Kepadatan: padat terbaca di desktop, ringkas di ponsel, tabel tetap tabel.
Hierarki: status dan tindakan di atas hiasan. Warna teal Mikhmon yang
sudah ada dipertahankan, tanpa ungu, tanpa gradasi dekoratif baru,
tanpa glass di mana mana.
Model interaksi: sidebar desktop, bottom navigation ponsel lima tujuan,
tabel kerja, kartu ringkasan, formulir satu kolom di ponsel.
Motion tokens: emphasized cubic bezier 0.2 0 0 1, decelerate
0.05 0.7 0.1 1, accelerate 0.3 0 0.8 0.15. Durasi 120, 180, 260,
380 milidetik. Tidak ada animasi layar kerja di atas 650 milidetik
selain hitung angka dashboard 650 milidetik dan spinner proses.
Pola gerak:
1. View transition antar halaman, fade through naik 6 piksel, topbar,
   sidebar, bottom navigation tetap sebagai jangkar.
2. Masuk halaman terorkestra sekali, judul lalu isi, jeda bertingkat
   dibatasi tiga langkah, baris tabel tidak distagger.
3. Kartu statistik aksen atas memanjang, angka plain dan rupiah
   dihitung naik sekali, nilai akhir persis sama.
4. Sidebar dan bottom navigation, ikon aktif terangkat, indikator
   titik muncul, hover bergeser 2 piksel.
5. Tombol terangkat saat hover, menekan skala 0.97, kilau tipis sekali
   lewat pada tombol utama, busy morph spinner yang sudah ada.
6. Kartu interaktif, harga, langkah, voucher preview, dan kartu voucher
   cetak terangkat halus saat hover, tanpa mengubah ukuran cetak.
7. Formulir fokus, label dan cincin fokus hidup, kartu auth masuk tenang.
8. Alert masuk dari atas kecil, ikon status pop sekali.
9. Baris tabel hover aksen kiri inset, header lengket tetap.
10. Progress bar navigasi tipis di atas saat pindah halaman atau kirim
    formulir, skeleton shimmer tersedia untuk state muat dan dipakai
    sebagai penanda sibuk halaman, data lama tidak dikosongkan.
11. Reveal landing saat digulir, sekali, hanya bila JavaScript hidup.
12. Tema terang gelap berganti warna 260 milidetik, ikon toggle berputar.
Reduced motion: semua animasi, transisi halaman, hitung angka, reveal,
dan progress gerak dimatikan. Isi tetap tampil tanpa JavaScript.
Performa: tanpa pustaka baru, tanpa font baru, hanya transform dan
opacity, berkas CSS dan JS yang sama.
Cetak: motion mati total, ukuran voucher tidak berubah.
Bukti selesai: screenshot desktop dan ponsel landing, masuk, dashboard
atau permukaan setara, test regresi, deploy production, verifikasi live.
