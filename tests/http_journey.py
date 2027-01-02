#!/usr/bin/env python3
import os
import re
import sqlite3
import sys
import time
import urllib.parse
import urllib.request
import http.cookiejar

base = sys.argv[1].rstrip('/') if len(sys.argv) > 1 else 'http://127.0.0.1:8323'
jar = http.cookiejar.CookieJar()
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))

def request(path, data=None):
    body = urllib.parse.urlencode(data).encode() if data is not None else None
    req = urllib.request.Request(base + path, data=body)
    with opener.open(req, timeout=20) as response:
        return response.status, response.geturl(), response.read().decode('utf-8', 'replace')

def request_multipart(path, fields, file_field, filename, content, mime):
    boundary = '----mikhmonuji' + str(int(time.time() * 1000))
    body = b''
    for key, value in fields.items():
        body += ('--' + boundary + '\r\nContent-Disposition: form-data; name="'
                 + key + '"\r\n\r\n' + value + '\r\n').encode()
    body += ('--' + boundary + '\r\nContent-Disposition: form-data; name="'
             + file_field + '"; filename="' + filename + '"\r\nContent-Type: '
             + mime + '\r\n\r\n').encode() + content + b'\r\n'
    body += ('--' + boundary + '--\r\n').encode()
    req = urllib.request.Request(base + path, data=body, headers={
        'Content-Type': 'multipart/form-data; boundary=' + boundary})
    with opener.open(req, timeout=20) as response:
        return response.status, response.geturl(), response.read().decode('utf-8', 'replace')

def csrf(html):
    match = re.search(r'name="csrf" value="([^"]+)"', html)
    if not match:
        raise AssertionError('CSRF tidak ditemukan')
    return match.group(1)

def check(name, condition):
    print(('LULUS ' if condition else 'GAGAL ') + name)
    if not condition:
        raise SystemExit(1)

def token_from_outbox(email, kind):
    # Test ini berjalan pada staging milik sendiri. Token diambil dari
    # outbox dummy pada database pusat staging, bukan dari backdoor
    # aplikasi. Atur MIKHMON_JOURNEY_CENTRAL_DB ke jalur central.sqlite
    # staging, atau MIKHMON_JOURNEY_VERIFICATION_TOKEN untuk token
    # verifikasi yang diambil manual dari email uji.
    if kind == 'email_verification' and os.environ.get('MIKHMON_JOURNEY_VERIFICATION_TOKEN'):
        return os.environ['MIKHMON_JOURNEY_VERIFICATION_TOKEN'].strip()
    db_path = os.environ.get('MIKHMON_JOURNEY_CENTRAL_DB', '')
    if not db_path:
        return ''
    conn = sqlite3.connect('file:' + db_path + '?mode=ro', uri=True)
    try:
        row = conn.execute(
            'SELECT body FROM email_outbox WHERE recipient=? AND kind=? ORDER BY id DESC LIMIT 1',
            (email, kind)).fetchone()
    finally:
        conn.close()
    body = row[0] if row else ''
    if body.startswith(('gcm2:', 'gcm:')):
        import subprocess
        env = dict(os.environ)
        env.setdefault('MIKHMON_STORAGE', os.path.dirname(os.path.abspath(db_path)))
        root_dir = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
        proc = subprocess.run(
            ['php', '-r', 'require $argv[1] . "/src/bootstrap.php"; echo email_outbox_decrypt_body($argv[2], $argv[3]);',
             root_dir, body, kind],
            capture_output=True, text=True, env=env)
        if proc.returncode == 0:
            body = proc.stdout
    match = re.search(r'#token=([a-f0-9]{64})', body)
    return match.group(1) if match else ''

status, _, html = request('/')
check('halaman utama dan harga', status == 200 and 'Rp10.000' in html and 'Rp15.000' in html)
for path, label in [
    ('/panduan', 'Panduan mulai Mikhmon'),
    ('/syarat-layanan', 'Syarat layanan Mikhmon'),
    ('/privasi', 'Kebijakan privasi Mikhmon'),
    ('/refund', 'Pengembalian dana'),
    ('/kontak', 'Kontak dan bantuan'),
]:
    status, _, html = request(path)
    check('halaman publik ' + path, status == 200 and label in html
        and '08.00 sampai 21.00 WIB' in html and 'RouterOS 6' not in html
        and 'ShopeePay' not in html)
status, _, html = request('/daftar')
email = f"uji-{int(time.time())}@example.test"
status, url, html = request('/daftar', {
    'csrf': csrf(html), 'name': 'Penguji', 'business': 'Hotspot Uji',
    'email': email, 'password': 'kata-sandi-uji-123', 'plan': 'plus'
})
check('daftar diarahkan ke verifikasi email, trial belum mulai',
      status == 200 and url.endswith('/verifikasi-email')
      and 'Verifikasi email Anda' in html and 'masa coba' in html.lower())
for locked in ['/app', '/app/router', '/app/remote', '/app/langganan', '/app/voucher']:
    status, url, html = request(locked)
    check('belum terverifikasi terkunci dari ' + locked,
          url.endswith('/verifikasi-email') and 'Verifikasi email Anda' in html)
status, url, html = request('/verifikasi-email', {
    'csrf': csrf(html), 'action': 'kirim_ulang'
})
check('kirim ulang verifikasi respons netral',
      'Bila email terdaftar dan belum terverifikasi' in html)
verification_token = token_from_outbox(email, 'email_verification')
if not verification_token:
    print('BERHENTI: token verifikasi tidak tersedia untuk test HTTP.')
    print('Atur MIKHMON_JOURNEY_CENTRAL_DB ke central.sqlite staging atau')
    print('MIKHMON_JOURNEY_VERIFICATION_TOKEN dari email uji, lalu ulangi.')
    print('Gerbang belum terverifikasi di atas sudah terbukti pada perjalanan ini.')
    raise SystemExit(2)
status, _, html = request('/verifikasi-email')
status, url, html = request('/verifikasi-email', {
    'csrf': csrf(html), 'action': 'konfirmasi', 'token': verification_token,
    'password': 'kata-sandi-uji-123'
})
check('verifikasi email memulai trial Plus Remote',
      status == 200 and url.endswith('/app') and 'Dashboard Hotspot' in html)
status, _, html = request('/verifikasi-email')
check('sesi terverifikasi dikenali pada halaman verifikasi',
      'sudah terverifikasi' in html)
# Pendaftaran ulang dengan email yang sama dijawab sama dan tidak
# membuat sesi baru. Keluar lebih dulu agar pemeriksaan ini sama seperti
# pendaftar yang belum masuk.
status, _, html = request('/app')
status, url, html = request('/keluar', {'csrf': csrf(html)})
status, _, html = request('/daftar')
status, url, html = request('/daftar', {
    'csrf': csrf(html), 'name': 'Peniru', 'business': 'Hotspot Peniru',
    'email': email, 'password': 'kata-sandi-peniru-123', 'plan': 'standar'
})
check('daftar duplikat respons sama seperti daftar baru',
      url.endswith('/verifikasi-email') and 'Periksa kotak masuk email Anda' in html)
status, url, html = request('/app')
check('daftar duplikat tidak membuat sesi masuk', url.endswith('/masuk'))
status, _, html = request('/masuk')
status, url, html = request('/masuk', {
    'csrf': csrf(html), 'email': email, 'password': 'kata-sandi-uji-123'
})
check('pemilik email tetap bisa masuk sesudah percobaan duplikat',
      url.endswith('/app'))
for path, label in [
    ('/app/active', 'Hotspot Active'), ('/app/host', 'Host'), ('/app/traffic', 'Traffic'),
    ('/app/batch', 'Batch Voucher'), ('/app/log-hotspot', 'Log Hotspot'),
    ('/app/log-aktivitas', 'Log Aktivitas'), ('/app/dhcp', 'DHCP Leases'),
    ('/app/ip-binding', 'IP Binding'), ('/app/backup-router', 'Backup Router'),
    ('/app/bantuan', 'Bantuan'),
]:
    status, _, html = request(path)
    check('menu operator ' + label, status == 200 and label in html)
status, _, html = request('/app/router')
status, url, html = request('/app/router', {
    'csrf': csrf(html), 'action': 'tambah', 'name': 'Router Simulasi',
    'host': 'router.example.test', 'api_port': '8728', 'username': 'api',
    'password': 'secret-uji', 'mode': 'simulasi'
})
check('tambah router simulasi', 'Router Simulasi' in html)
status, _, html = request('/app/profil')
status, url, html = request('/app/profil', {
    'csrf': csrf(html), 'action': 'tambah', 'name': 'Harian', 'rate_limit': '2M/2M',
    'validity_minutes': '1440', 'validity_custom': '0', 'price': '4000', 'selling_price': '5000',
    'shared_users': '1', 'expired_mode': 'remove_record', 'burst_limit': '4M/4M',
    'burst_threshold': '1M/1M', 'burst_time': '10s/10s', 'quota_mb': '0',
    'quota_minutes': '0', 'lock_server': '', 'address_pool': '', 'mac_cookie_timeout': ''
})
check('tambah profil', 'Harian' in html)
status, _, html = request('/app/voucher')
status, url, html = request('/app/voucher', {
    'csrf': csrf(html), 'action': 'buat', 'profile': 'Harian', 'qty': '100',
    'prefix': 'VC', 'code_length': '6', 'user_mode': 'sama', 'charset': 'campur',
    'server': 'hotspot', 'comment': 'Batch Uji HTTP'
})
check('buat dan cetak 100 voucher', status == 200 and '100 voucher' in html and '<svg' in html)
batch = urllib.parse.parse_qs(urllib.parse.urlparse(url).query)['batch'][0]
for mode, label in [('qr', 'QR'), ('small', 'Small'), ('thermal', 'Thermal')]:
    status, _, html = request('/app/voucher/cetak?batch=' + urllib.parse.quote(batch) + '&mode=' + mode)
    check('cetak voucher ' + label, status == 200 and '<svg' in html)
status, _, html = request('/app/laporan')
check('laporan penjualan filter export', status == 200 and 'Unduh XLSX' in html)
status, _, html = request('/app/laporan/export?format=csv')
check('export laporan CSV', status == 200 and 'Username' in html)
status, _, html = request('/app/tema-voucher')
check('template editor voucher', status == 200 and 'Editor template' in html and 'Upload logo' in html)
status, _, html = request('/app/tema-login/unduh?tema=terang-bersih')
check('unduh login.html variabel MikroTik', status == 200 and '$(link-login-only)' in html and '$(chap-id)' in html)
status, _, html = request('/app/remote')
status, url, html = request('/app/remote', {
    'csrf': csrf(html), 'action': 'buat_router', 'routeros': '7', 'api_port': '1011'
})
# Script router memuat kunci privat, jadi tidak tampil hanya dari sesi
# login. Akun email kata sandi hanya ditawarkan formulir kata sandi
# segar, akun Google tanpa kata sandi memakai verifikasi Google segar.
check('VPN router aktif tanpa script sebelum kata sandi segar',
      'VPN router aktif' in html and '10.77.' in html
      and 'name="reveal_password"' in html
      and 'vandiza-mikhmon' not in html
      and 'kata sandi akun wajib diisi ulang' in html)
status, url, html = request('/app/remote', {
    'csrf': csrf(html), 'action': 'lihat_script',
    'reveal_password': 'kata-sandi-salah-123'
})
check('reveal script ditolak dengan kata sandi salah',
      'Kata sandi salah' in html and 'vandiza-mikhmon' not in html)
status, _, html = request('/app/remote')
status, url, html = request('/app/remote', {
    'csrf': csrf(html), 'action': 'lihat_script',
    'reveal_password': 'kata-sandi-uji-123'
})
check('reveal script tampil sesudah kata sandi segar benar',
      status == 200 and 'Script router Anda' in html
      and 'vandiza-mikhmon' in html and '10.77.' in html)
status, url, html = request('/app/remote', {
    'csrf': csrf(html), 'action': 'buat_owner'
})
check('VPN owner Plus Remote aktif', 'VPN owner aktif' in html)
# Unduhan owner lewat GET ditutup karena konfigurasinya memuat kunci
# privat. GET lama hanya diarahkan ke formulir kata sandi segar dan
# tidak pernah mengembalikan konfigurasi.
status, url, html = request('/app/remote?unduh=owner')
check('unduh owner lewat GET ditutup tanpa konfigurasi',
      url.endswith('/app/remote') and '[Interface]' not in html
      and 'AllowedIPs' not in html and 'PrivateKey' not in html
      and 'formulir unduh konfigurasi owner' in html)
status, url, html = request('/app/remote', {
    'csrf': csrf(html), 'action': 'unduh_owner',
    'reveal_password': 'kata-sandi-salah-123'
})
check('unduh owner ditolak dengan kata sandi salah',
      'Kata sandi salah' in html and '[Interface]' not in html
      and 'PrivateKey' not in html)
status, _, html = request('/app/remote')
status, _, html = request('/app/remote', {
    'csrf': csrf(html), 'action': 'unduh_owner',
    'reveal_password': 'kata-sandi-uji-123'
})
check('unduh konfigurasi owner WireGuard sesudah kata sandi segar',
      status == 200 and '[Interface]' in html and 'AllowedIPs' in html)
status, _, html = request('/app/langganan')
status, url, html = request('/app/langganan', {
    'csrf': csrf(html), 'plan': 'plus', 'months': '1'
})
total = re.search(r'Transfer persis (Rp15\.\d{3})', html)
check('order QRIS statis kode unik tanpa nama merchant',
      'MIK-' in html and total is not None and total.group(1) != 'Rp15.000'
      and 'Jangan dibulatkan, tiga digit terakhir adalah penanda order Anda' in html
      and 'wajib isi nama pembayar dan unggah bukti bayar' in html
      and 'ShopeePay' not in html and 'Menunggu pembayaran dan bukti' in html
      and 'Nama pembayar persis seperti pada aplikasi pembayaran Anda' in html
      and '20 menit' not in html)
ref = re.search(r'MIK-[A-Z0-9-]+', html).group(0)
status, url, html = request('/app/langganan', {'csrf': csrf(html), 'plan': 'plus', 'months': '1'})
check('anti order ganda di HTTP memakai order terbuka yang sama',
      html.count(ref) >= 1 and 'Menunggu pembayaran dan bukti' in html)
proof_png = bytes.fromhex(
    '89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c489'
    '0000000a49444154789c6360000000020001e221bc330000000049454e44ae426082')
status, _, html = request('/app/langganan')
status, url, html = request_multipart('/app/langganan', {
    'csrf': csrf(html), 'action': 'upload_proof', 'reference': ref, 'payer_name': '',
}, 'proof', 'bukti.png', proof_png, 'image/png')
check('unggah bukti tanpa nama pembayar ditolak', 'Isi nama pembayar' in html)
status, _, html = request('/app/langganan')
status, url, html = request_multipart('/app/langganan', {
    'csrf': csrf(html), 'action': 'upload_proof', 'reference': ref,
    'payer_name': 'Penguji Bayar',
}, 'proof', 'bukti.png', proof_png, 'image/png')
check('unggah bukti beserta nama pembayar diterima',
      'Bukti bayar diterima' in html and 'Menunggu verifikasi' in html
      and 'Penguji Bayar' in html)
status, _, html = request('/app/langganan')
status, url, html = request('/app/langganan', {
    'csrf': csrf(html), 'plan': 'standar', 'months': '1'
})
refs = re.findall(r'MIK-[A-Z0-9-]+', html)
ref2 = next(r for r in refs if r != ref)
status, _, html = request('/app/langganan')
status, url, html = request_multipart('/app/langganan', {
    'csrf': csrf(html), 'action': 'upload_proof', 'reference': ref2,
    'payer_name': 'Penguji Bayar',
}, 'proof', 'bukti.png', proof_png, 'image/png')
check('bukti yang sama ditolak untuk order lain',
      'sudah pernah dipakai untuk order lain' in html)
# Sesi kedua masuk, lalu kata sandi diganti dari sesi utama. Sesi kedua
# wajib dikeluarkan pada permintaan berikutnya.
jar2 = http.cookiejar.CookieJar()
opener2 = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar2))
main_opener = opener
opener = opener2
status, _, html2 = request('/masuk')
status, url2, html2 = request('/masuk', {
    'csrf': csrf(html2), 'email': email, 'password': 'kata-sandi-uji-123'
})
check('sesi kedua bisa masuk sebelum ganti kata sandi', url2.endswith('/app'))
opener = main_opener
status, _, html = request('/app/akun')
status, url, html = request('/app/akun', {
    'csrf': csrf(html), 'current_password': 'kata-sandi-uji-123',
    'new_password': 'kata-sandi-ganti-123', 'new_password_confirm': 'kata-sandi-ganti-123'
})
check('ganti kata sandi sesi utama tetap masuk',
      'Semua sesi masuk lain sudah dikeluarkan' in html)
opener = opener2
status, url2, html2 = request('/app')
check('sesi lain dikeluarkan sesudah ganti kata sandi', url2.endswith('/masuk'))
opener = main_opener
status, _, html = request('/lupa-kata-sandi')
status, url, html = request('/lupa-kata-sandi', {'csrf': csrf(html), 'email': email})
check('reset kata sandi respons netral', 'Bila email terdaftar' in html)
status, _, html = request('/lupa-kata-sandi')
status, url, html = request('/lupa-kata-sandi', {
    'csrf': csrf(html), 'email': 'tidak-terdaftar-' + email
})
check('reset email tidak terdaftar respons sama', 'Bila email terdaftar' in html)
reset_token = token_from_outbox(email, 'password_reset')
if reset_token:
    status, _, html = request('/reset-kata-sandi')
    status, url, html = request('/reset-kata-sandi', {
        'csrf': csrf(html), 'token': reset_token,
        'password': 'kata-sandi-reset-123', 'password_confirm': 'kata-sandi-reset-123'
    })
    check('reset kata sandi berhasil dan sesi lama dikeluarkan',
          url.endswith('/masuk') and 'semua sesi lain dikeluarkan' in html)
    status, url, html = request('/app')
    check('sesi sebelum reset tidak bisa membuka aplikasi', url.endswith('/masuk'))
    status, _, html = request('/masuk')
    status, url, html = request('/masuk', {
        'csrf': csrf(html), 'email': email, 'password': 'kata-sandi-reset-123'
    })
    check('masuk dengan kata sandi hasil reset', url.endswith('/app'))
    status, _, html = request('/reset-kata-sandi')
    status, url, html = request('/reset-kata-sandi', {
        'csrf': csrf(html), 'token': reset_token,
        'password': 'kata-sandi-lain-123', 'password_confirm': 'kata-sandi-lain-123'
    })
    check('token reset tidak bisa dipakai dua kali',
          'tidak berlaku atau sudah dipakai' in html)
else:
    print('CATATAN: token reset tidak tersedia, konsumsi reset dilewati.')
# Perjalanan admin TOTP opsional pada staging tertutup. Isi
# MIKHMON_JOURNEY_ADMIN_EMAIL dan MIKHMON_JOURNEY_ADMIN_PASSWORD dari
# environment staging sendiri, jangan commit dan jangan cetak secret
# atau recovery codes dari halaman aktivasi. Test ini hanya membuktikan
# kata sandi benar belum membuka panel pada mode totp. Aktivasi penuh
# dilakukan manual oleh Bagus dengan aplikasi authenticatornya.
admin_email = os.environ.get('MIKHMON_JOURNEY_ADMIN_EMAIL', '')
admin_password = os.environ.get('MIKHMON_JOURNEY_ADMIN_PASSWORD', '')
if admin_email and admin_password:
    jar_admin = http.cookiejar.CookieJar()
    opener_admin = urllib.request.build_opener(
        urllib.request.HTTPCookieProcessor(jar_admin))
    opener = opener_admin
    status, _, html = request('/masuk')
    status, url, html = request('/masuk', {
        'csrf': csrf(html), 'email': admin_email, 'password': admin_password
    })
    if url.endswith('/admin/aktivasi-totp'):
        check('admin kata sandi benar diarahkan aktivasi TOTP',
              'Aktivasi TOTP admin' in html)
        status, url, html = request('/admin')
        check('sesi aktivasi TOTP tidak bisa membuka panel',
              url.endswith('/admin/aktivasi-totp'))
        status, url, html = request(
            '/admin/payment-file?kind=proof&reference=MIK-TIDAK-ADA')
        check('sesi aktivasi TOTP tidak bisa membuka berkas pembayaran',
              url.endswith('/admin/aktivasi-totp'))
    elif url.endswith('/admin/verifikasi-totp'):
        check('admin kata sandi benar diarahkan verifikasi TOTP',
              'Verifikasi TOTP admin' in html)
        status, url, html = request('/admin')
        check('sesi verifikasi TOTP tidak bisa membuka panel',
              url.endswith('/admin/verifikasi-totp'))
        status, url, html = request(
            '/admin/payment-file?kind=proof&reference=MIK-TIDAK-ADA')
        check('sesi verifikasi TOTP tidak bisa membuka berkas pembayaran',
              url.endswith('/admin/verifikasi-totp'))
    elif url.endswith('/admin'):
        check('admin mode off darurat membuka panel sesudah kata sandi',
              'Panel Admin Vandiza' in html)
    else:
        check('login admin diarahkan ke panel atau faktor kedua', False)
else:
    print('CATATAN: perjalanan admin TOTP dilewati, env admin staging kosong.')
print('Perjalanan HTTP selesai.')
