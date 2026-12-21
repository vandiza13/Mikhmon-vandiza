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
status, _, html = request('/daftar')
email = f"uji-{int(time.time())}@example.test"
status, url, html = request('/daftar', {
    'csrf': csrf(html), 'name': 'Penguji', 'business': 'Hotspot Uji',
    'email': email, 'password': 'kata-sandi-uji-123', 'plan': 'plus'
})
check('daftar trial Plus Remote', status == 200 and url.endswith('/app') and 'Dashboard' in html)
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
    'validity_minutes': '1440', 'price': '5000', 'shared_users': '1'
})
check('tambah profil', 'Harian' in html)
status, _, html = request('/app/voucher')
status, url, html = request('/app/voucher', {
    'csrf': csrf(html), 'action': 'buat', 'profile': 'Harian', 'qty': '100'
})
check('buat dan cetak 100 voucher', status == 200 and '100 voucher siap cetak' in html)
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
check('order pembayaran tercatat', 'MIK-' in html and 'Rp15.000' in html and 'pending' in html)
status, _, html = request('/lupa-kata-sandi')
status, url, html = request('/lupa-kata-sandi', {'csrf': csrf(html), 'email': email})
check('reset kata sandi respons netral', 'Bila email terdaftar' in html)
print('Perjalanan HTTP selesai.')
