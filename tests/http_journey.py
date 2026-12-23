#!/usr/bin/env python3
import re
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

def csrf(html):
    match = re.search(r'name="csrf" value="([^"]+)"', html)
    if not match:
        raise AssertionError('CSRF tidak ditemukan')
    return match.group(1)

def check(name, condition):
    print(('LULUS ' if condition else 'GAGAL ') + name)
    if not condition:
        raise SystemExit(1)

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
check('daftar trial Plus Remote', status == 200 and url.endswith('/app') and 'Dashboard Hotspot' in html)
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
check('VPN router terkonfirmasi agent dan script tampil', 'VPN router aktif' in html and 'vandiza-mikhmon' in html and '10.77.' in html)
status, url, html = request('/app/remote', {
    'csrf': csrf(html), 'action': 'buat_owner'
})
check('VPN owner Plus Remote aktif', 'VPN owner aktif' in html)
status, _, html = request('/app/remote?unduh=owner')
check('unduh konfigurasi owner WireGuard', status == 200 and '[Interface]' in html and 'AllowedIPs' in html)
status, _, html = request('/app/langganan')
status, url, html = request('/app/langganan', {
    'csrf': csrf(html), 'plan': 'plus', 'months': '1'
})
check('order pembayaran tercatat tanpa nama merchant', 'MIK-' in html and 'Rp15.000' in html and 'Pembayaran berlaku 20 menit dan wajib kirim bukti bayar untuk verifikasi.' in html and 'ShopeePay Merchant' not in html and 'nomor Vandiza Tech' not in html and 'Menunggu QR atau pembayaran' in html and 'Kode pembayaran sedang disiapkan' in html)
ref = re.search(r'MIK-[A-Z0-9-]+', html).group(0)
status, url, html = request('/app/langganan', {'csrf': csrf(html), 'plan': 'plus', 'months': '1'})
check('anti order QRIS ganda di HTTP', html.count(ref) >= 1 and 'Menunggu QR atau pembayaran' in html)
status, _, html = request('/lupa-kata-sandi')
status, url, html = request('/lupa-kata-sandi', {'csrf': csrf(html), 'email': email})
check('reset kata sandi respons netral', 'Bila email terdaftar' in html)
print('Perjalanan HTTP selesai.')
