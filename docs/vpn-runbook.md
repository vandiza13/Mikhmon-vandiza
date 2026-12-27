# Runbook VPN Mikhmon

## Desain

Jaringan VPN memakai 10.77.0.0/16. Hub memakai 10.77.0.1, god Bagus
10.77.0.2, dan aplikasi 10.77.0.3. Tiap tenant mendapat blok /29 sendiri.
Router memakai alamat pertama blok dan owner alamat kedua.

RouterOS 7 memakai WireGuard UDP 51820. RouterOS 6 memakai OpenVPN TCP
1195, sertifikat unik, username unik, dan kata sandi acak. RouterOS 6
memakai AES256 dan SHA1 karena itu batas client lama.

Paket Standar hanya mendapat peer router. Aplikasi hanya boleh membuka
port API custom tenant itu. Paket Plus Remote mendapat peer owner yang
hanya boleh membuka Winbox dan API router sendiri. God hanya Bagus dan
hanya boleh membuka Winbox dan API tiap router. Router tidak boleh
memulai koneksi ke tenant lain, aplikasi, god, owner, hub, DNS, atau
internet.

## Komponen

Aplikasi menyimpan alokasi, kunci publik, dan secret tenant terenkripsi.
Agent Go di hub menyimpan private key hub, CA OpenVPN, state, dan material
provisioning pada volume persisten mode terbatas. Aplikasi dan agent
berkomunikasi dengan HMAC, timestamp, dan nonce. Status aktif hanya
ditulis sesudah agent mengonfirmasi peer, route, dan firewall terpasang.

Staging memakai docker-compose.vpn.yml. Aplikasi dan worker berbagi
namespace jaringan agent supaya koneksi API berasal dari 10.77.0.3.
Port web, WireGuard, dan OpenVPN staging terikat localhost secara
bawaan. Produksi Mikhmon disiapkan di Vandiza-server-02 yang terisolasi
dari layanan lain di host itu dan dari Velonix di server-01, memakai
endpoint vpn.mikhmon.vandiza.com dengan DNS only, MIKHMON_VPN_BIND
0.0.0.0 hanya sesudah preflight bentrok port dan firewall server-02
lulus, dan UDP 51820 terbuka. TCP 1195 hanya dibuka bila jalur OpenVPN
sudah lulus uji fisik dan Bagus mengizinkan menjualnya. Bentrok UDP
51820 atau TCP 1195 dengan layanan server-02 lain menghentikan deploy,
port tidak diganti diam diam. Lihat docs/production-runbook.md.

Janji ke pelanggan: satu akun satu router, Standar hanya VPN router
untuk API, Plus Remote menambah satu akses owner Winbox dan API router
sendiri. VPN bukan jalur internet umum dan tidak memberi akses router
pelanggan lain. Jalur yang belum lulus uji fisik tidak dijanjikan di
halaman publik.

## Deploy staging

1. Backup storage aplikasi dan verifikasi manifest.
2. Isi MIKHMON_VPN_ENDPOINT dan MIKHMON_VPN_AGENT_TOKEN di .env server.
3. Atur MIKHMON_IMAGE_TAG ke versi release.
4. Jalankan MIKHMON_VPN_ENABLED=1 ./scripts/deploy.sh.
5. Periksa health aplikasi, worker, agent, halaman VPN Remote, dan log.
6. Admin memasukkan kunci publik WireGuard god. Private key god tidak
   pernah masuk aplikasi atau agent.
7. Tenant klik Buat VPN, salin script ke Terminal Winbox, lalu uji
   handshake dan API.

## Freeze, rotasi, revoke

Langganan kedaluwarsa membekukan alokasi dan peer. Downgrade Plus ke
Standar mencabut owner. Rotasi membuat generasi baru dan mencabut kunci
lama. Revoke menghapus peer WireGuard atau memasukkan sertifikat
OpenVPN ke CRL dan memutus sesi aktif. Worker melakukan rekonsiliasi
berkala dan mencoba ulang pekerjaan agent yang gagal.

Permintaan hapus akun: suspend akun lebih dulu, cabut peer router dan
owner, buktikan sesi aktif terputus dan peer tidak aktif, baru hapus
alokasi dan secret VPN mengikuti SOP hapus akun di
docs/production-runbook.md. Sesudah restore state agent atau backup
lama, akun terhapus tidak boleh hidup lagi.

## Backup dan rollback

Backup wajib mencakup storage aplikasi dan volume state agent. State
agent berisi private key hub dan CA, jadi backup harus terenkripsi,
aksesnya terbatas, dan tidak masuk Git.

Rollback aplikasi memakai image versi sebelumnya. Rollback konfigurasi
agent memakai snapshot previous yang disimpan agent. Bila state agent
hilang, hub key dan CA berubah dan semua tenant harus rotasi atau
provisioning ulang.

## Batas bukti

Lab membuktikan dua tenant, WireGuard, OpenVPN, policy app god owner,
spoofing, freeze sesi aktif, rotasi, revoke, rollback agent, dan reboot
hub. Router MikroTik fisik RouterOS 7 dan 6, endpoint publik, NAT
tenant, dan Winbox nyata tetap wajib diuji sebelum dijual terbuka.
