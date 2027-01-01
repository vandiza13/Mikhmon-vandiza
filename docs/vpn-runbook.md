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
bawaan.

Production Vandiza-server-02 memakai docker-compose.production-vpn.yml
di atas override production server. Agent berbagi namespace jaringan
app, bukan sebaliknya, supaya isolasi production yang sudah terbukti
tetap utuh: jaringan internal 172.30.77.0/24, egress 172.30.78.0/24
dengan firewall host yang memblokir jaringan privat dan IP host,
proxy loopback ke app 172.30.77.10:8080, worker satu namespace app. Port
publik yang dibuka hanya WireGuard 51820/udp dan OpenVPN 1195/tcp
pada service app sebagai pemilik namespace. API agent hanya menerima
worker satu namespace app dan localhost app, dilindungi HMAC. Firewall nft
agent membuat input namespace app policy drop selain port VPN, agent
dari worker, dan app dari gateway proxy 172.30.77.1. Endpoint
vpn.mikhmon.vandiza.com adalah A record DNS only ke server-02.
Rollback production adalah melepas lapisan compose ini dan
mengosongkan MIKHMON_VPN_AGENT_URL, lalu compose up ulang; volume
state agent dipertahankan agar hub key dan CA tidak berubah.

Janji ke pelanggan: satu akun satu router, Standar hanya VPN router
untuk API, Plus Remote menambah satu akses owner Winbox dan API router
sendiri. VPN bukan jalur internet umum dan tidak memberi akses router
pelanggan lain. Jalur yang belum lulus uji fisik tidak dijanjikan di
halaman publik.

## Deploy production

Production Vandiza-server-02 hanya lewat profil eksplisit. Isi di
.env server MIKHMON_ENV=production, MIKHMON_VPN_ENABLED=1,
MIKHMON_DEPLOY_PROFILE=production-vpn, dan
MIKHMON_PRODUCTION_COMPOSE_OVERRIDE menunjuk berkas override
production server yang tidak masuk Git. Override itu wajib memuat
jaringan internal 172.30.77.0/24, egress 172.30.78.0/24, app alamat
tetap 172.30.77.10, worker satu namespace app, dan proxy loopback ke app
172.30.77.10:8080. scripts/compose_profile.sh menyusun compose
dengan urutan docker-compose.yml, override server, lalu
docker-compose.production-vpn.yml, dan deploy memeriksa render
compose memuat alamat tetap itu serta agent berbagi namespace app.
Profil kosong atau staging-vpn pada production ditolak deploy,
rollback, backup host, smoke, dan monitor sebelum container
disentuh. Jangan menjalankan docker-compose.vpn.yml staging di
server-02. Rollback dan backup memakai profil yang sama dari .env,
jadi tidak ada perintah compose manual yang perlu dihafal.

## Deploy staging

1. Backup storage aplikasi dan verifikasi manifest.
2. Isi MIKHMON_VPN_ENDPOINT dan MIKHMON_VPN_AGENT_TOKEN di .env server.
3. Atur MIKHMON_IMAGE_TAG ke versi release.
4. Jalankan MIKHMON_ENV=staging MIKHMON_VPN_ENABLED=1 ./scripts/deploy.sh.
   Profil staging-vpn dipilih otomatis dan hanya sah di luar
   production.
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

Rollback aplikasi memakai image versi sebelumnya dan image agent
dengan tag yang sama. Deploy menag image agent lama ke tag
sebelumnya sebelum build dan menolak deploy bila rollback aplikasi
atau agent tidak lengkap. Rollback konfigurasi agent memakai
snapshot previous yang disimpan agent. Bila state agent hilang, hub
key dan CA berubah dan semua tenant harus rotasi atau provisioning
ulang.

OpenVPN disupervisi agent: proses yang keluar, termasuk restart yang
gagal sebelum proses mulai, dicoba lagi terus dengan backoff memakai
snapshot keinginan terbaru. Konfigurasi server memakai
status-version 2. wireguard-go cadangan bila kernel tidak punya
modul WireGuard juga disupervisi, exitnya mengulang apply snapshot
dengan backoff, dan healthz agent tidak sehat selama proses itu
mati.

Script RouterOS mendeteksi port Winbox yang sedang dipakai router
dan memakai port itu untuk aturan firewall. Service Winbox hanya
diaktifkan, port kustom tenant tidak ditimpa. Service API tetap
diaktifkan pada port API tenant yang terdaftar.

## Batas bukti

Lab membuktikan dua tenant, WireGuard, OpenVPN, policy app god owner,
spoofing, freeze sesi aktif, rotasi, revoke, rollback agent, dan reboot
hub. Router MikroTik fisik RouterOS 7 dan 6, endpoint publik, NAT
tenant, dan Winbox nyata tetap wajib diuji sebelum dijual terbuka.
