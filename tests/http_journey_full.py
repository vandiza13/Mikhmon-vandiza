#!/usr/bin/env python3
"""Perjalanan operator utuh pada staging milik sendiri.

Jalankan hanya pada staging terpisah dengan mock agent VPN
(tests/mock_vpn_agent.py), bukan production. Env wajib:
MIKHMON_JOURNEY_CENTRAL_DB, MIKHMON_JOURNEY_SESSION_DIR,
MIKHMON_JOURNEY_ADMIN_EMAIL, MIKHMON_JOURNEY_ADMIN_PASSWORD.
Akun Google disemai langsung pada database staging dan sesi PHP
staging dibuat manual untuk menguji UI akun tanpa kata sandi, hibah
verifikasi Google segar, dan tautan email buat sandi. Callback OAuth
Google nyata tidak diklaim dari test ini, logika subject dan auth_time
segar diuji unit test tests/run.php.
"""
import datetime
import http.cookiejar
import os
import re
import secrets
import sqlite3
import sys
import time
import urllib.parse
import urllib.request

BASE = (sys.argv[1] if len(sys.argv) > 1 else 'http://127.0.0.1:18323').rstrip('/')
CENTRAL = os.environ['MIKHMON_JOURNEY_CENTRAL_DB']
SESSION_DIR = os.environ['MIKHMON_JOURNEY_SESSION_DIR']
ADMIN_EMAIL = os.environ['MIKHMON_JOURNEY_ADMIN_EMAIL']
ADMIN_PASSWORD = os.environ['MIKHMON_JOURNEY_ADMIN_PASSWORD']
PNG = bytes.fromhex('89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c4890000000a49444154789c6360000000020001e221bc330000000049454e44ae426082')
RESULTS = []

def check(name, condition):
    RESULTS.append((name, bool(condition)))
    print(('LULUS ' if condition else 'GAGAL ') + name, flush=True)
    if not condition:
        raise SystemExit(1)

class Client:
    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))
    def req(self, path, data=None, headers=None):
        body = urllib.parse.urlencode(data).encode() if data is not None else None
        request = urllib.request.Request(BASE + path, data=body, headers=headers or {})
        try:
            with self.opener.open(request, timeout=25) as response:
                return response.status, response.geturl(), response.read().decode('utf-8', 'replace')
        except urllib.error.HTTPError as error:
            return error.code, error.geturl(), error.read().decode('utf-8', 'replace')
    def multipart(self, path, fields, filename, content):
        boundary = '----mikhmonfull' + secrets.token_hex(6)
        body = b''
        for key, value in fields.items():
            body += ('--' + boundary + '\r\nContent-Disposition: form-data; name="'
                     + key + '"\r\n\r\n' + str(value) + '\r\n').encode()
        body += ('--' + boundary + '\r\nContent-Disposition: form-data; name="proof"; filename="'
                 + filename + '"\r\nContent-Type: image/png\r\n\r\n').encode() + content + b'\r\n'
        body += ('--' + boundary + '--\r\n').encode()
        return self.req(path, headers={'Content-Type': 'multipart/form-data; boundary=' + boundary}) if False else self._raw(path, body, boundary)
    def _raw(self, path, body, boundary):
        request = urllib.request.Request(BASE + path, data=body,
            headers={'Content-Type': 'multipart/form-data; boundary=' + boundary})
        try:
            with self.opener.open(request, timeout=25) as response:
                return response.status, response.geturl(), response.read().decode('utf-8', 'replace')
        except urllib.error.HTTPError as error:
            return error.code, error.geturl(), error.read().decode('utf-8', 'replace')
    def set_cookie(self, name, value):
        host = urllib.parse.urlparse(BASE).hostname
        self.jar.set_cookie(http.cookiejar.Cookie(
            0, name, value, None, False, host, False, False, '/', True,
            False, None, False, None, None, {}))

def csrf(html):
    match = re.search(r'name="csrf" value="([^"]+)"', html)
    if not match:
        raise AssertionError('CSRF tidak ditemukan: ' + html[:300])
    return match.group(1)

def db():
    return sqlite3.connect(CENTRAL)

def outbox_token(email, kind):
    conn = db()
    row = conn.execute('SELECT body FROM email_outbox WHERE recipient=? AND kind=? ORDER BY id DESC LIMIT 1',
                       (email, kind)).fetchone()
    conn.close()
    body = row[0] if row else ''
    if body.startswith(('gcm2:', 'gcm:')):
        import subprocess
        env = dict(os.environ)
        env.setdefault('MIKHMON_STORAGE', os.path.dirname(os.path.abspath(CENTRAL)))
        root_dir = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
        proc = subprocess.run(
            ['php', '-r', 'require $argv[1] . "/src/bootstrap.php"; echo email_outbox_decrypt_body($argv[2], $argv[3]);',
             root_dir, body, kind],
            capture_output=True, text=True, env=env)
        if proc.returncode == 0:
            body = proc.stdout
    match = re.search(r'#token=([a-f0-9]{64})', body)
    return match.group(1) if match else ''

def register(email, plan, business):
    client = Client()
    _, _, html = client.req('/daftar')
    _, url, html = client.req('/daftar', {
        'csrf': csrf(html), 'name': 'Penguji', 'business': business,
        'email': email, 'password': 'kata-sandi-uji-123', 'plan': plan})
    check('daftar ' + business + ' menunggu verifikasi', url.endswith('/verifikasi-email'))
    token = outbox_token(email, 'email_verification')
    check('token verifikasi ' + business + ' terantre', bool(token))
    _, _, html = client.req('/verifikasi-email')
    _, url, html = client.req('/verifikasi-email', {
        'csrf': csrf(html), 'action': 'konfirmasi', 'token': token,
        'password': 'kata-sandi-uji-123'})
    check('verifikasi dan masuk ' + business, url.endswith('/app') and 'Dashboard Hotspot' in html)
    return client

stamp = int(time.time())
email_a = f'full-a-{stamp}@example.test'
email_b = f'full-b-{stamp}@example.test'
a = register(email_a, 'plus', 'Hotspot A')
b = register(email_b, 'standar', 'Hotspot B')

# Router tambah, uji, edit.
_, _, html = a.req('/app/router')
_, _, html = a.req('/app/router', {'csrf': csrf(html), 'action': 'tambah',
    'name': 'Router A', 'host': 'router-a.example.test', 'api_port': '8728',
    'username': 'api', 'password': 'secret-uji', 'mode': 'simulasi'})
check('router tambah', 'Router A' in html and 'Zona bahaya' in html and 'Hapus router Router A' in html)
conn = db(); account_a = conn.execute('SELECT id FROM accounts WHERE email=?', (email_a,)).fetchone()[0]; conn.close()
tenant_a = os.path.join(os.path.dirname(CENTRAL), 'tenants', f'tenant_{account_a}.sqlite')
conn = sqlite3.connect(tenant_a); router_id = conn.execute('SELECT id FROM routers').fetchone()[0]; conn.close()
_, _, html = a.req('/app/router', {'csrf': csrf(html), 'action': 'uji', 'id': router_id})
check('router uji simulasi', 'simulasi' in html.lower() or 'terhubung' in html.lower())
_, _, html = a.req('/app/router')
_, _, html = a.req('/app/router', {'csrf': csrf(html), 'action': 'edit', 'id': router_id,
    'name': 'Router A Baru', 'host': 'router-a.example.test', 'api_port': '8729',
    'username': 'api2', 'password': '', 'mode': 'simulasi',
    'hotspot_name': 'hotspot', 'dns_name': 'hotspot.local', 'auto_refresh': '30'})
check('router edit', 'Router A Baru' in html and 'diperbarui' in html)

# Profil tambah edit, user tambah edit disable enable.
_, _, html = a.req('/app/profil')
profile = {'csrf': csrf(html), 'action': 'tambah', 'name': 'Harian', 'rate_limit': '2M/2M',
    'validity_minutes': '1440', 'validity_custom': '0', 'price': '4000', 'selling_price': '5000',
    'shared_users': '1', 'expired_mode': 'remove_record', 'burst_limit': '', 'burst_threshold': '',
    'burst_time': '', 'quota_mb': '0', 'quota_minutes': '0', 'lock_server': '',
    'address_pool': '', 'mac_cookie_timeout': ''}
_, _, html = a.req('/app/profil', profile)
check('profil tambah', 'Profil Harian tersimpan' in html)
conn = sqlite3.connect(tenant_a); profile_id = conn.execute("SELECT id FROM profiles WHERE name='Harian'").fetchone()[0]; conn.close()
profile.update({'csrf': csrf(html), 'action': 'edit', 'id': profile_id, 'selling_price': '6000'})
_, _, html = a.req('/app/profil', profile)
check('profil edit harga jual', 'Profil Harian tersimpan' in html and '6.000' in html)
_, _, html = a.req('/app/user')
_, _, html = a.req('/app/user', {'csrf': csrf(html), 'action': 'tambah', 'username': 'useruji',
    'password': 'sandiuser', 'profile': 'Harian', 'server': 'all', 'comment': 'uji',
    'batch': '', 'limit_uptime_minutes': '0', 'limit_mb': '0', 'mac_address': '',
    'price': '5000', 'disabled': '0'})
check('user hotspot tambah', 'User useruji tersimpan' in html)
conn = sqlite3.connect(tenant_a); user_id = conn.execute("SELECT id FROM hotspot_users WHERE username='useruji'").fetchone()[0]; conn.close()
_, _, html = a.req('/app/user')
_, _, html = a.req('/app/user', {'csrf': csrf(html), 'action': 'edit', 'id': user_id,
    'username': 'useruji', 'password': '', 'profile': 'Harian', 'server': 'all',
    'comment': 'uji edit', 'batch': '', 'limit_uptime_minutes': '0', 'limit_mb': '0',
    'mac_address': '', 'price': '6000', 'disabled': '0'})
check('user hotspot edit', 'User useruji tersimpan' in html)
for action, label in [('disable', 'nonaktif'), ('enable', 'aktif lagi')]:
    _, _, html = a.req('/app/user')
    _, _, html = a.req('/app/user', {'csrf': csrf(html), 'action': action, 'ids[]': user_id})
    check('user hotspot ' + label, '1 user diproses' in html)

# Voucher generate, print semua mode, laporan.
_, _, html = a.req('/app/voucher')
_, url, html = a.req('/app/voucher', {'csrf': csrf(html), 'action': 'buat', 'profile': 'Harian',
    'qty': '10', 'prefix': 'VC', 'code_length': '6', 'user_mode': 'sama',
    'charset': 'campur', 'server': 'hotspot', 'comment': 'Batch Full'})
check('voucher generate 10', '10 voucher' in html and '<svg' in html)
batch = urllib.parse.parse_qs(urllib.parse.urlparse(url).query)['batch'][0]
for mode in ['qr', 'small', 'thermal']:
    status, _, html = a.req('/app/voucher/cetak?batch=' + urllib.parse.quote(batch) + '&mode=' + mode)
    check('voucher print ' + mode, status == 200 and '<svg' in html and 'Cetak sekarang' in html)
status, _, html = a.req('/app/voucher/cetak?batch=' + urllib.parse.quote(batch) + '&mode=qr')
check('print PDF lewat cetak browser', status == 200 and 'print-grid' in html and 'no-print' in html and 'Cetak sekarang' in html)
_, _, html = a.req('/app/laporan')
check('laporan tampil', 'Unduh XLSX' in html)
status, _, html = a.req('/app/laporan/export?format=csv')
check('laporan export CSV', status == 200 and 'Username' in html)

# VPN buat reveal cabut buat lagi owner.
_, _, html = a.req('/app/remote')
_, _, html = a.req('/app/remote', {'csrf': csrf(html), 'action': 'buat_router',
    'routeros': '7', 'api_port': '1011'})
check('VPN router buat tanpa script bocor', 'VPN router aktif' in html and 'vandiza-mikhmon' not in html)
_, _, html = a.req('/app/remote', {'csrf': csrf(html), 'action': 'lihat_script',
    'reveal_password': 'kata-sandi-uji-123'})
check('VPN reveal script sandi segar', 'Script router Anda' in html and 'vandiza-mikhmon' in html)
_, _, html = a.req('/app/remote')
_, _, html = a.req('/app/remote', {'csrf': csrf(html), 'action': 'buat_owner'})
check('VPN owner buat', 'VPN owner aktif' in html)
_, _, html = a.req('/app/remote', {'csrf': csrf(html), 'action': 'unduh_owner',
    'reveal_password': 'kata-sandi-uji-123'})
check('VPN owner unduh sandi segar', '[Interface]' in html and 'PrivateKey' in html)
_, _, html = a.req('/app/remote')
_, _, html = a.req('/app/remote', {'csrf': csrf(html), 'action': 'cabut_owner'})
check('VPN owner cabut', 'dicabut' in html.lower())
_, _, html = a.req('/app/remote', {'csrf': csrf(html), 'action': 'cabut_router'})
check('VPN router cabut', 'dicabut' in html.lower())
_, _, html = a.req('/app/remote', {'csrf': csrf(html), 'action': 'buat_router',
    'routeros': '6', 'api_port': '1011'})
check('VPN router buat lagi sesudah cabut', 'VPN router aktif' in html)
_, _, html = a.req('/app/remote', {'csrf': csrf(html), 'action': 'buat_owner'})
check('VPN owner buat lagi sesudah cabut', 'VPN owner aktif' in html)
conn = db()
gens = conn.execute("SELECT kind,generation,status FROM vpn_peers WHERE account_id=? ORDER BY kind,generation", (account_a,)).fetchall()
conn.close()
check('generation VPN naik sesudah cabut buat lagi',
      ('router', 2, 'active') in gens and ('owner', 2, 'active') in gens)

# IDOR tenant B terhadap batch, router id, order A.
status, _, html = b.req('/app/voucher/cetak?batch=' + urllib.parse.quote(batch))
check('IDOR batch voucher tenant lain kosong', 'VC' not in html or 'tidak ditemukan' in html.lower() or 'Belum ada' in html)
_, _, html = b.req('/app/router')
_, _, html = b.req('/app/router', {'csrf': csrf(html), 'action': 'hapus', 'id': router_id,
    'confirm_name': 'Router A Baru'})
check('IDOR hapus router tenant lain ditolak', 'tidak ditemukan' in html.lower())

# Pembayaran order bukti, admin approve lalu order kedua reject.
def make_order(client):
    _, _, html = client.req('/app/langganan')
    _, _, html = client.req('/app/langganan', {'csrf': csrf(html), 'plan': 'plus', 'months': '1'})
    ref = re.search(r'MIK-[A-Z0-9-]+', html).group(0)
    amount = int(re.search(r'Transfer persis Rp([\d.]+)', html).group(1).replace('.', ''))
    _, _, html = client.req('/app/langganan')
    _, _, html = client.multipart('/app/langganan', {'csrf': csrf(html),
        'action': 'upload_proof', 'reference': ref, 'payer_name': 'Penguji Bayar'},
        'bukti-' + ref + '.png', PNG + ref.encode())
    check('bukti pembayaran ' + ref + ' diterima', 'bukti' in html.lower())
    return ref, amount

ref1, amount1 = make_order(a)
_, _, html = b.req('/app/langganan')
_, _, html = b.multipart('/app/langganan', {'csrf': csrf(html), 'action': 'upload_proof',
    'reference': ref1, 'payer_name': 'Peniru'}, 'bukti-idor.png', PNG + b'idor')
check('IDOR bukti order tenant lain ditolak', 'tidak ditemukan' in html.lower() or 'tidak bisa' in html.lower())

admin = Client()
_, _, html = admin.req('/masuk')
_, url, html = admin.req('/masuk', {'csrf': csrf(html), 'email': ADMIN_EMAIL, 'password': ADMIN_PASSWORD})
check('admin masuk panel', '/admin' in url and 'Panel Admin' in html)
_, _, html = admin.req('/admin', {'csrf': csrf(html), 'action': 'admin_step_up',
    'admin_password': ADMIN_PASSWORD})
check('admin konfirmasi kata sandi segar', 'aktif' in html.lower())
now_local = datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=7))).strftime('%Y-%m-%dT%H:%M')
_, _, html = admin.req('/admin', {'csrf': csrf(html), 'action': 'payment_approve',
    'reference': ref1, 'merchant_txn_id': 'TXN-UJI-1', 'matched_amount': str(amount1),
    'matched_payer_name': 'Penguji Bayar', 'matched_paid_at': now_local, 'note': ''})
conn = db(); status1 = conn.execute('SELECT status FROM payment_orders WHERE reference=?', (ref1,)).fetchone()[0]; conn.close()
check('admin approve pembayaran', status1 in ('paid', 'approved', 'completed') or 'disetujui' in html.lower() or 'berhasil' in html.lower())

ref2, amount2 = make_order(a)
_, _, html = admin.req('/admin')
_, _, html = admin.req('/admin', {'csrf': csrf(html), 'action': 'payment_reject',
    'reference': ref2, 'reason': 'Bukti belum cocok, unggah ulang.'})
conn = db(); status2 = conn.execute('SELECT status FROM payment_orders WHERE reference=?', (ref2,)).fetchone()[0]; conn.close()
check('admin reject pembayaran', status2 == 'rejected')

# God rotate admin.
god_key = 'E' * 43 + '='
_, _, html = admin.req('/admin')
_, _, html = admin.req('/admin', {'csrf': csrf(html), 'action': 'vpn_god',
    'god_public_key': god_key, 'admin_password': ADMIN_PASSWORD, 'god_confirm': '1'})
check('god VPN rotasi admin', 'Kunci publik god VPN aktif' in html)

# Akun Google tanpa kata sandi disemai staging.
google_email = f'google-{stamp}@example.test'
conn = db()
now = datetime.datetime.now(datetime.timezone.utc).isoformat()
future = (datetime.datetime.now(datetime.timezone.utc) + datetime.timedelta(days=30)).date().isoformat()
cur = conn.execute("""INSERT INTO accounts(name,business,email,pass_hash,role,plan,sub_until,created_at,
    email_verified_at,status,trial_started_at,password_changed_at,password_is_set,session_version)
    VALUES(?,?,?,?,?,?,?,?,?,?,?,?,0,1)""",
    ('Google Uji', 'Hotspot Google', google_email, 'hash-acak-tidak-diketahui', 'tenant', 'plus',
     future, now, now, 'active', now, None))
google_id = cur.lastrowid
conn.execute("""INSERT INTO oauth_identities(account_id,provider,subject,email_snapshot,created_at,last_login_at)
    VALUES(?,'google',?,?,?,?)""", (google_id, f'subject-{stamp}', google_email, now, now))
conn.commit(); conn.close()

def google_client(grant_purpose=None):
    client = Client()
    session_id = secrets.token_hex(16)
    csrf_value = secrets.token_hex(24)
    parts = [('csrf', csrf_value), ('account_id', google_id), ('session_version', 1),
             ('auth_at', int(time.time()))]
    if grant_purpose:
        parts += [('google_reauth_grant_purpose', grant_purpose),
                  ('google_reauth_grant_account', google_id),
                  ('google_reauth_grant_version', 1),
                  ('google_reauth_grant_until', int(time.time()) + 300)]
    payload = ''
    for key, value in parts:
        if isinstance(value, int):
            payload += f'{key}|i:{value};'
        else:
            payload += f'{key}|s:{len(value)}:"{value}";'
    with open(os.path.join(SESSION_DIR, 'sess_' + session_id), 'w') as handle:
        handle.write(payload)
    client.set_cookie('mikhmon_sesi', session_id)
    return client

g = google_client()
_, _, html = g.req('/app/akun')
check('akun Google tanpa sandi tampil kartu buat sandi',
      'belum punya kata sandi' in html.lower() and 'buat_sandi_email' in html
      and 'Verifikasi Google' in html)
_, _, html = g.req('/app/remote')
_, _, html = g.req('/app/remote', {'csrf': csrf(html), 'action': 'buat_router',
    'routeros': '7', 'api_port': '1012'})
check('akun Google buat VPN tanpa sandi', 'VPN router aktif' in html and 'vandiza-mikhmon' not in html)
check('reveal Google menawarkan verifikasi Google segar',
      'Verifikasi Google' in html and 'reveal_password' not in html)
_, _, html = g.req('/app/remote', {'csrf': csrf(html), 'action': 'lihat_script_google'})
check('reveal Google tanpa hibah segar ditolak', 'vandiza-mikhmon' not in html)
g = google_client('reveal_script')
_, _, html = g.req('/app/remote')
check('hibah Google segar tampil tombol reveal sekarang', 'lihat_script_google' in html)
_, _, html = g.req('/app/remote', {'csrf': csrf(html), 'action': 'lihat_script_google'})
check('reveal script verifikasi Google segar', 'Script router Anda' in html and 'vandiza-mikhmon' in html)
_, _, html = g.req('/app/remote', {'csrf': csrf(html), 'action': 'lihat_script_google'})
check('hibah Google segar sekali pakai', 'vandiza-mikhmon' not in html)
_, _, html = g.req('/app/remote', {'csrf': csrf(html), 'action': 'buat_owner'})
check('akun Google buat owner', 'VPN owner aktif' in html)
g = google_client('reveal_owner')
_, _, html = g.req('/app/remote')
_, _, html = g.req('/app/remote', {'csrf': csrf(html), 'action': 'unduh_owner_google'})
check('unduh owner verifikasi Google segar', '[Interface]' in html and 'PrivateKey' in html)

# Tautan email buat sandi mempertahankan tautan Google.
g = google_client()
_, _, html = g.req('/app/akun')
_, _, html = g.req('/app/akun', {'csrf': csrf(html), 'action': 'buat_sandi_email'})
setup_token = outbox_token(google_email, 'password_setup')
check('tautan email buat sandi terantre', bool(setup_token))
_, _, html = Client().req('/buat-kata-sandi')
_, url, html = Client().req('/buat-kata-sandi', {'csrf': csrf(html), 'token': setup_token,
    'password': 'kata-sandi-google-123', 'password_confirm': 'kata-sandi-google-123'})
# Client baru di atas kehilangan cookie CSRF antar request, jadi ulangi
# dengan satu client bila perlu memakai token yang sama hanya bila
# belum terkonsumsi.
conn = db()
row = conn.execute('SELECT password_is_set FROM accounts WHERE id=?', (google_id,)).fetchone()
ident = conn.execute('SELECT COUNT(*) FROM oauth_identities WHERE account_id=?', (google_id,)).fetchone()[0]
conn.close()
if row[0] != 1:
    anon = Client()
    _, _, html = anon.req('/buat-kata-sandi')
    _, url, html = anon.req('/buat-kata-sandi', {'csrf': csrf(html), 'token': setup_token,
        'password': 'kata-sandi-google-123', 'password_confirm': 'kata-sandi-google-123'})
    conn = db()
    row = conn.execute('SELECT password_is_set FROM accounts WHERE id=?', (google_id,)).fetchone()
    ident = conn.execute('SELECT COUNT(*) FROM oauth_identities WHERE account_id=?', (google_id,)).fetchone()[0]
    conn.close()
check('buat sandi lewat tautan email', row[0] == 1)
check('tautan Google tetap ada sesudah buat sandi', ident == 1)
login = Client()
_, _, html = login.req('/masuk')
_, url, html = login.req('/masuk', {'csrf': csrf(html), 'email': google_email,
    'password': 'kata-sandi-google-123'})
check('akun Google bisa masuk email sesudah buat sandi', url.endswith('/app'))
_, _, html = login.req('/app/remote')
_, _, html = login.req('/app/remote', {'csrf': csrf(html), 'action': 'lihat_script',
    'reveal_password': 'kata-sandi-google-123'})
check('reveal script sandi segar sesudah buat sandi', 'vandiza-mikhmon' in html)

# Hapus router A konfirmasi salah lalu benar, VPN dicabut sekalian.
_, _, html = a.req('/app/router')
_, _, html = a.req('/app/router', {'csrf': csrf(html), 'action': 'hapus', 'id': router_id,
    'confirm_name': 'Nama Salah'})
check('hapus router konfirmasi salah ditolak', 'belum dihapus' in html.lower() and 'Router A Baru' in html)
_, _, html = a.req('/app/router', {'csrf': csrf(html), 'action': 'hapus', 'id': router_id,
    'confirm_name': 'Router A Baru', 'revoke_vpn': '1'})
check('hapus router benar dan VPN dicabut', 'dihapus dari akun Anda' in html and 'VPN router dan owner sudah dicabut' in html)
_, _, html = a.req('/app/profil')
check('profil tetap ada sesudah hapus router', 'Harian' in html)

# Kedaluwarsa tenant B lewat admin, area operator terkunci.
conn = db(); account_b = conn.execute('SELECT id FROM accounts WHERE email=?', (email_b,)).fetchone()[0]; conn.close()
_, _, html = admin.req('/admin')
_, _, html = admin.req('/admin', {'csrf': csrf(html), 'action': 'kedaluwarsa', 'account_id': account_b})
_, url, html = b.req('/app/voucher')
check('langganan kedaluwarsa mengunci operator', '/app/langganan' in url or 'kedaluwarsa' in html.lower())
_, url, html = b.req('/app/langganan')
check('kedaluwarsa tetap bisa buka langganan', url.endswith('/app/langganan'))
_, url, html = b.req('/app/akun')
check('kedaluwarsa tetap bisa buka akun', url.endswith('/app/akun'))

# Lupa sandi tenant B.
anon = Client()
_, _, html = anon.req('/lupa-kata-sandi')
_, _, html = anon.req('/lupa-kata-sandi', {'csrf': csrf(html), 'email': email_b})
reset_token = outbox_token(email_b, 'password_reset')
check('lupa sandi token terantre', bool(reset_token))
_, _, html = anon.req('/reset-kata-sandi')
_, url, html = anon.req('/reset-kata-sandi', {'csrf': csrf(html), 'token': reset_token,
    'password': 'kata-sandi-reset-123', 'password_confirm': 'kata-sandi-reset-123'})
check('reset sandi berhasil', url.endswith('/masuk'))
_, _, html = anon.req('/masuk')
_, url, html = anon.req('/masuk', {'csrf': csrf(html), 'email': email_b,
    'password': 'kata-sandi-reset-123'})
check('masuk sesudah reset sandi', '/app' in url)

print(f'Perjalanan penuh selesai: {len(RESULTS)} lulus, 0 gagal.')
