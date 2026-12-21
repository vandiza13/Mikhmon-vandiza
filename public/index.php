<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/routeros.php';
if (file_exists(dirname(__DIR__) . '/src/voucher_themes.php')) require dirname(__DIR__) . '/src/voucher_themes.php';
if (file_exists(dirname(__DIR__) . '/src/hotspot_themes.php')) require dirname(__DIR__) . '/src/hotspot_themes.php';

session_name('mikhmon_sesi');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax',
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')]);
session_start();
if (!empty($_SESSION['last_seen']) && time() - (int)$_SESSION['last_seen'] > 43200) { $_SESSION = []; session_destroy(); session_start(); }
$_SESSION['last_seen'] = time();
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function csrf(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(24));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . e(csrf()) . '">'; }
function check_csrf(): void {
    if (!hash_equals(csrf(), (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('Permintaan ditolak. Muat ulang halaman lalu coba lagi.'); }
}
function flash(string $msg, string $kind = 'ok'): void { $_SESSION['flash'] = [$msg, $kind]; }
function redirect(string $to): never { header('Location: ' . $to); exit; }
function account(): ?array {
    if (empty($_SESSION['account_id'])) return null;
    $st = central_db()->prepare("SELECT * FROM accounts WHERE id=?");
    $st->execute([(int)$_SESSION['account_id']]);
    return $st->fetch() ?: null;
}
function subscription_active(array $acc): bool {
    return $acc['role'] === 'admin' || strtotime($acc['sub_until']) >= strtotime(date('Y-m-d'));
}
function layout(string $title, string $body, ?array $acc = null, string $active = ''): void {
    $flash = '';
    if (!empty($_SESSION['flash'])) {
        [$m, $k] = $_SESSION['flash']; unset($_SESSION['flash']);
        $flash = '<div class="alert ' . e($k) . '">' . e($m) . '</div>';
    }
    $nav = '';
    if ($acc && $acc['role'] === 'tenant') {
        $items = ['/app' => 'Dashboard', '/app/router' => 'Router', '/app/profil' => 'Profil User',
            '/app/user' => 'User Hotspot', '/app/voucher' => 'Voucher', '/app/laporan' => 'Laporan',
            '/app/tema-voucher' => 'Tema Voucher', '/app/tema-login' => 'Tema Login Hotspot',
            '/app/langganan' => 'Langganan'];
        $nav = '<aside class="side">';
        foreach ($items as $href => $label) {
            $nav .= '<a href="' . $href . '"' . ($active === $href ? ' class="active"' : '') . '>' . e($label) . '</a>';
        }
        $nav .= '</aside>';
    }
    $authLinks = $acc
        ? '<span class="small muted">' . e($acc['business']) . '</span> <form method="post" action="/keluar" style="display:inline">' . csrf_field() . '<button class="btn ghost small">Keluar</button></form>'
        : '<a href="/masuk">Masuk</a> <a class="btn small" href="/daftar">Daftar</a>';
    $main = $nav ? '<div class="layout">' . $nav . '<main class="main">' . $flash . $body . '</main></div>'
                 : '<main class="wrap">' . $flash . $body . '</main>';
    echo '<!doctype html><html lang="id"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . e($title) . ' | Mikhmon</title>'
        . '<link rel="stylesheet" href="/assets/app.css">'
        . '<script src="/assets/app.js"></script></head><body>'
        . '<header class="topbar"><a class="brand" href="/">MIKHMON<small>Online untuk operator hotspot</small></a>'
        . '<div class="spacer"></div>' . $authLinks . '</header>'
        . $main . '</body></html>';
}
function require_login(): array {
    $acc = account();
    if (!$acc) redirect('/masuk');
    return $acc;
}
function require_tenant(bool $allowExpired = false): array {
    $acc = require_login();
    if ($acc['role'] === 'admin') redirect('/admin');
    if (!$allowExpired && !subscription_active($acc)) redirect('/app/langganan');
    return $acc;
}
function brand_for(array $acc, PDO $db): array {
    return ['name' => setting_get($db, 'brand_name', $acc['business']),
        'phone' => setting_get($db, 'brand_phone', ''),
        'tagline' => setting_get($db, 'brand_tagline', 'Internet hotspot untuk semua')];
}

try {

// ---------- Halaman publik ----------
if ($path === '/' && $method === 'GET') {
    $body = '<section class="hero"><h1>Kelola voucher hotspot dari mana saja</h1>'
        . '<p>Mikhmon online untuk operator RT RW Net dan usaha hotspot. Setiap pelanggan punya akses dan data sendiri, '
        . 'tema voucher dan halaman login bisa dipilih, tampilan terang dan gelap tersedia.</p>'
        . '<p class="row"><a class="btn" href="/daftar">Coba gratis 7 hari</a> <a class="btn ghost" href="/masuk">Sudah punya akun</a></p></section>'
        . '<div class="grid">'
        . '<div class="card"><h2>Standar</h2><div class="price">Rp10.000<span class="small muted"> per bulan</span></div>'
        . '<p class="muted">Satu router, voucher dan user hotspot, laporan penjualan, tema voucher dan login hotspot.</p></div>'
        . '<div class="card"><h2>Plus Remote</h2><div class="price">Rp15.000<span class="small muted"> per bulan</span></div>'
        . '<p class="muted">Semua fitur Standar, disiapkan untuk tambahan VPN remote Winbox oleh tim Vandiza.</p></div>'
        . '<div class="card"><h2>Data terpisah</h2><p class="muted">Data tiap pelanggan disimpan pada database tersendiri. '
        . 'Pelanggan lain tidak bisa melihat router, voucher, dan laporan Anda.</p></div>'
        . '</div>';
    layout('Mikhmon Online', $body, account());
    exit;
}

if ($path === '/daftar') {
    if ($method === 'POST') {
        check_csrf();
        $ipKey = 'daftar:' . ($_SERVER['REMOTE_ADDR'] ?? '');
        $stR = central_db()->prepare("SELECT COUNT(*) c FROM login_attempts WHERE email=? AND at>?");
        $stR->execute([$ipKey, time() - 3600]);
        if ((int)$stR->fetch()['c'] >= 5) { flash('Pendaftaran dari alamat ini sedang dibatasi. Coba lagi nanti.', 'err'); redirect('/daftar'); }
        central_db()->prepare("INSERT INTO login_attempts(email,ip,at) VALUES(?,?,?)")->execute([$ipKey, $_SERVER['REMOTE_ADDR'] ?? '', time()]);
        $name = trim((string)($_POST['name'] ?? ''));
        $business = trim((string)($_POST['business'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $pass = (string)($_POST['password'] ?? '');
        $plan = ($_POST['plan'] ?? 'standar') === 'plus' ? 'plus' : 'standar';
        if (mb_strlen($name) < 2 || mb_strlen($business) < 2 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($pass) < 8) {
            flash('Periksa kembali isian. Kata sandi minimal 8 karakter.', 'err'); redirect('/daftar');
        }
        $db = central_db();
        $st = $db->prepare("SELECT id FROM accounts WHERE email=?"); $st->execute([$email]);
        if ($st->fetch()) { flash('Email sudah terdaftar. Silakan masuk.', 'err'); redirect('/daftar'); }
        $db->prepare("INSERT INTO accounts(name,business,email,pass_hash,role,plan,sub_until,created_at) VALUES(?,?,?,?,?,?,?,?)")
            ->execute([$name, $business, $email, password_hash($pass, PASSWORD_DEFAULT), 'tenant', $plan,
                date('Y-m-d', strtotime('+7 days')), date('c')]);
        $id = (int)$db->lastInsertId();
        $tdb = tenant_db($id);
        setting_set($tdb, 'brand_name', $business);
        setting_set($tdb, 'voucher_theme', 'klasik-rapi');
        setting_set($tdb, 'hotspot_theme', 'terang-bersih');
        audit($id, 'daftar', $plan);
        session_regenerate_id(true);
        $_SESSION['account_id'] = $id;
        flash('Selamat datang. Masa coba gratis 7 hari sudah aktif.');
        redirect('/app');
    }
    $body = '<div class="card form-narrow"><h1>Daftar Mikhmon Online</h1>'
        . '<p class="muted">Gratis 7 hari, tanpa kartu kredit. Setelah masa coba, Standar Rp10.000 per bulan dan Plus Remote Rp15.000 per bulan.</p>'
        . '<form method="post">' . csrf_field()
        . '<label>Nama Anda</label><input name="name" required maxlength="80" autocomplete="name">'
        . '<label>Nama usaha atau jaringan</label><input name="business" required maxlength="80">'
        . '<label>Email</label><input name="email" type="email" required autocomplete="email">'
        . '<label>Kata sandi</label><input name="password" type="password" required minlength="8" autocomplete="new-password">'
        . '<label>Paket</label><select name="plan"><option value="standar">Standar, Rp10.000 per bulan</option>'
        . '<option value="plus">Plus Remote, Rp15.000 per bulan</option></select>'
        . '<p><button class="btn" type="submit">Buat akun saya</button></p></form>'
        . '<p class="small muted">Sudah punya akun? <a href="/masuk">Masuk di sini</a></p></div>';
    layout('Daftar', $body, account());
    exit;
}

if ($path === '/masuk') {
    if ($method === 'POST') {
        check_csrf();
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $pass = (string)($_POST['password'] ?? '');
        $db = central_db();
        $since = time() - 900;
        $st = $db->prepare("SELECT COUNT(*) c FROM login_attempts WHERE email=? AND at>?");
        $st->execute([$email, $since]);
        $ipCount = (int)$st->fetch()['c'];
        $stIp = $db->prepare("SELECT COUNT(*) c FROM login_attempts WHERE ip=? AND at>?");
        $stIp->execute([$_SERVER['REMOTE_ADDR'] ?? '', $since]);
        if ($ipCount >= 5 || (int)$stIp->fetch()['c'] >= 20) {
            flash('Terlalu banyak percobaan masuk. Tunggu 15 menit lalu coba lagi.', 'err'); redirect('/masuk');
        }
        $st = $db->prepare("SELECT * FROM accounts WHERE email=?"); $st->execute([$email]);
        $acc = $st->fetch();
        if (!$acc || !password_verify($pass, $acc['pass_hash'])) {
            $db->prepare("INSERT INTO login_attempts(email,ip,at) VALUES(?,?,?)")
                ->execute([$email, $_SERVER['REMOTE_ADDR'] ?? '', time()]);
            audit($acc['id'] ?? null, 'login_gagal', $email);
            flash('Email atau kata sandi salah.', 'err'); redirect('/masuk');
        }
        $db->prepare("DELETE FROM login_attempts WHERE email=?")->execute([$email]);
        session_regenerate_id(true);
        $_SESSION['account_id'] = (int)$acc['id'];
        audit((int)$acc['id'], 'login');
        redirect($acc['role'] === 'admin' ? '/admin' : '/app');
    }
    $body = '<div class="card form-narrow"><h1>Masuk</h1>'
        . '<form method="post">' . csrf_field()
        . '<label>Email</label><input name="email" type="email" required autocomplete="email">'
        . '<label>Kata sandi</label><input name="password" type="password" required autocomplete="current-password">'
        . '<p><button class="btn" type="submit">Masuk</button></p></form>'
        . '<p class="small muted">Belum punya akun? <a href="/daftar">Daftar gratis 7 hari</a></p></div>';
    layout('Masuk', $body, account());
    exit;
}

if ($path === '/keluar') {
    if ($method !== 'POST') { http_response_code(405); exit('Gunakan tombol Keluar.'); }
    check_csrf();
    $_SESSION = [];
    session_destroy();
    redirect('/');
}

// ---------- Panel admin Vandiza ----------
if ($path === '/admin') {
    $acc = require_login();
    if ($acc['role'] !== 'admin') { http_response_code(403); exit('Halaman ini khusus admin Vandiza.'); }
    if ($method === 'POST') {
        check_csrf();
        $id = (int)($_POST['account_id'] ?? 0);
        $action = (string)($_POST['action'] ?? '');
        $st = central_db()->prepare("SELECT * FROM accounts WHERE id=? AND role='tenant'"); $st->execute([$id]);
        $target = $st->fetch();
        if ($target) {
            if ($action === 'perpanjang') {
                $base = max(strtotime($target['sub_until']), strtotime(date('Y-m-d')));
                $until = date('Y-m-d', strtotime('+30 days', $base));
                central_db()->prepare("UPDATE accounts SET sub_until=? WHERE id=?")->execute([$until, $id]);
                audit((int)$acc['id'], 'admin_perpanjang', "tenant $id sampai $until");
                flash('Langganan ' . $target['business'] . ' diperpanjang sampai ' . $until . '.');
            } elseif ($action === 'kedaluwarsa') {
                $until = date('Y-m-d', strtotime('-1 day'));
                central_db()->prepare("UPDATE accounts SET sub_until=? WHERE id=?")->execute([$until, $id]);
                audit((int)$acc['id'], 'admin_kedaluwarsa', "tenant $id");
                flash('Langganan ' . $target['business'] . ' ditandai kedaluwarsa.');
            } elseif ($action === 'paket') {
                $plan = ($_POST['plan'] ?? 'standar') === 'plus' ? 'plus' : 'standar';
                central_db()->prepare("UPDATE accounts SET plan=? WHERE id=?")->execute([$plan, $id]);
                flash('Paket ' . $target['business'] . ' diubah.');
            }
        }
        redirect('/admin');
    }
    $rows = central_db()->query("SELECT * FROM accounts WHERE role='tenant' ORDER BY created_at DESC")->fetchAll();
    $trs = '';
    foreach ($rows as $r) {
        $active = subscription_active($r);
        $trs .= '<tr><td><strong>' . e($r['business']) . '</strong><br><span class="muted small">' . e($r['name']) . ' · ' . e($r['email']) . '</span></td>'
            . '<td>' . ($r['plan'] === 'plus' ? 'Plus Remote Rp15.000' : 'Standar Rp10.000') . '</td>'
            . '<td>' . e($r['sub_until']) . ' <span class="badge ' . ($active ? 'good' : 'bad') . '">' . ($active ? 'Aktif' : 'Kedaluwarsa') . '</span></td>'
            . '<td><form method="post" class="row">' . csrf_field()
            . '<input type="hidden" name="account_id" value="' . (int)$r['id'] . '">'
            . '<button class="btn small" name="action" value="perpanjang">Perpanjang 30 hari</button>'
            . '<button class="btn ghost small" name="action" value="kedaluwarsa">Tandai kedaluwarsa</button>'
            . '<select name="plan" style="width:auto"><option value="standar"' . ($r['plan'] === 'standar' ? ' selected' : '') . '>Standar</option>'
            . '<option value="plus"' . ($r['plan'] === 'plus' ? ' selected' : '') . '>Plus Remote</option></select>'
            . '<button class="btn ghost small" name="action" value="paket">Simpan paket</button></form></td></tr>';
    }
    if (!$trs) $trs = '<tr><td colspan="4" class="muted">Belum ada pelanggan terdaftar.</td></tr>';
    $body = '<h1>Panel Admin Vandiza</h1><p class="muted">Kelola pelanggan dan masa langganan Mikhmon Online. '
        . 'Pembayaran diterima di luar aplikasi lalu masa aktif diperpanjang dari sini.</p>'
        . '<div class="card"><h2>Pelanggan</h2><table><tr><th>Usaha</th><th>Paket</th><th>Masa aktif</th><th>Aksi</th></tr>' . $trs . '</table></div>';
    layout('Panel Admin', $body, $acc);
    exit;
}

// ---------- Area pelanggan ----------
if (str_starts_with($path, '/app')) {
    $allowExpired = $path === '/app/langganan';
    $acc = require_tenant($allowExpired);
    $db = tenant_db((int)$acc['id']);

    if ($path === '/app') {
        $routers = $db->query("SELECT * FROM routers ORDER BY id")->fetchAll();
        $users = (int)$db->query("SELECT COUNT(*) c FROM hotspot_users")->fetch()['c'];
        $vTotal = (int)$db->query("SELECT COUNT(*) c FROM vouchers")->fetch()['c'];
        $vSold = (int)$db->query("SELECT COUNT(*) c FROM vouchers WHERE status='terjual'")->fetch()['c'];
        $income = (int)$db->query("SELECT COALESCE(SUM(price),0) s FROM vouchers WHERE status='terjual'")->fetch()['s'];
        $routerRows = '';
        foreach ($routers as $r) {
            $routerRows .= '<tr><td><strong>' . e($r['name']) . '</strong></td><td>' . e($r['host']) . '</td>'
                . '<td><span class="badge">' . e($r['mode'] === 'simulasi' ? 'Simulasi' : ($r['mode'] === 'nyata-ssl' ? 'Router nyata SSL' : 'Router nyata')) . '</span></td>'
                . '<td>' . e($r['last_status'] ?: 'Belum diuji') . '</td></tr>';
        }
        if (!$routerRows) $routerRows = '<tr><td colspan="4" class="muted">Belum ada router. Tambahkan di menu Router.</td></tr>';
        $days = (int)floor((strtotime($acc['sub_until']) - strtotime(date('Y-m-d'))) / 86400);
        $body = '<h1>Dashboard</h1><p class="muted">Selamat datang, ' . e($acc['name']) . '. Langganan aktif sampai '
            . e($acc['sub_until']) . ' (' . $days . ' hari lagi).</p>'
            . '<div class="grid">'
            . '<div class="card stat"><div class="num">' . count($routers) . '</div><div class="lbl">Router terdaftar</div></div>'
            . '<div class="card stat"><div class="num">' . $users . '</div><div class="lbl">User hotspot</div></div>'
            . '<div class="card stat"><div class="num">' . $vSold . ' / ' . $vTotal . '</div><div class="lbl">Voucher terjual dari total</div></div>'
            . '<div class="card stat"><div class="num">' . rupiah($income) . '</div><div class="lbl">Pendapatan voucher tercatat</div></div>'
            . '</div>'
            . '<div class="card"><h2>Router saya</h2><table><tr><th>Nama</th><th>Alamat</th><th>Mode</th><th>Status terakhir</th></tr>' . $routerRows . '</table></div>'
            . '<div class="card"><h2>Langkah cepat</h2><p class="row"><a class="btn" href="/app/voucher">Buat voucher</a>'
            . '<a class="btn ghost" href="/app/tema-voucher">Pilih tema voucher</a>'
            . '<a class="btn ghost" href="/app/tema-login">Pilih tema login hotspot</a></p></div>';
        layout('Dashboard', $body, $acc, '/app');
        exit;
    }

    if ($path === '/app/router') {
        if ($method === 'POST') {
            check_csrf();
            $action = (string)($_POST['action'] ?? 'tambah');
            if ($action === 'tambah') {
                $name = trim((string)($_POST['name'] ?? ''));
                $host = trim((string)($_POST['host'] ?? ''));
                $port = max(1, min(65535, (int)($_POST['api_port'] ?? 8728)));
                $user = trim((string)($_POST['username'] ?? ''));
                $pass = (string)($_POST['password'] ?? '');
                $mode = in_array($_POST['mode'] ?? 'simulasi', ['nyata', 'nyata-ssl'], true) ? $_POST['mode'] : 'simulasi';
                if ($name === '' || $host === '' || $user === '' || $pass === '') {
                    flash('Semua isian router wajib diisi.', 'err'); redirect('/app/router');
                }
                if ($mode !== 'simulasi' && (!preg_match('/^[A-Za-z0-9.\-]+$/', $host) || !host_is_public($host))) {
                    flash('Alamat router harus alamat publik yang valid. Alamat lokal dan privat ditolak demi keamanan server.', 'err'); redirect('/app/router');
                }
                if ((int)$db->query("SELECT COUNT(*) c FROM routers")->fetch()['c'] >= 1) {
                    flash('Paket Anda mencakup satu router. Hapus router lama dulu atau hubungi Vandiza untuk tambahan router.', 'err'); redirect('/app/router');
                }
                $db->prepare("INSERT INTO routers(name,host,api_port,username,pass_enc,mode,created_at) VALUES(?,?,?,?,?,?,?)")
                    ->execute([$name, $host, $port, $user, encrypt_secret($pass), $mode, date('c')]);
                audit((int)$acc['id'], 'router_tambah', $name . ' ' . $mode);
                flash('Router ' . $name . ' tersimpan. Kata sandi API disimpan terenkripsi.');
            } elseif ($action === 'uji' || $action === 'hapus') {
                $id = (int)($_POST['id'] ?? 0);
                $st = $db->prepare("SELECT * FROM routers WHERE id=?"); $st->execute([$id]);
                $router = $st->fetch();
                if (!$router) { flash('Router tidak ditemukan di akun Anda.', 'err'); redirect('/app/router'); }
                if ($action === 'hapus') {
                    $db->prepare("DELETE FROM routers WHERE id=?")->execute([$id]);
                    flash('Router dihapus dari akun Anda.');
                } else {
                    $r = router_action($router, 'test', []);
                    $db->prepare("UPDATE routers SET last_status=? WHERE id=?")->execute([$r['message'], $id]);
                    flash($r['message'], $r['ok'] ? 'ok' : 'err');
                }
            }
            redirect('/app/router');
        }
        $rows = '';
        foreach ($db->query("SELECT * FROM routers ORDER BY id")->fetchAll() as $r) {
            $rows .= '<tr><td><strong>' . e($r['name']) . '</strong></td><td>' . e($r['host']) . ':' . (int)$r['api_port'] . '</td>'
                . '<td>' . e($r['username']) . '</td><td><span class="badge">' . e($r['mode'] === 'simulasi' ? 'Simulasi' : ($r['mode'] === 'nyata-ssl' ? 'Router nyata SSL' : 'Router nyata')) . '</span></td>'
                . '<td>' . e($r['last_status'] ?: 'Belum diuji') . '</td>'
                . '<td><form method="post" class="row">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
                . '<button class="btn small" name="action" value="uji">Uji koneksi</button>'
                . '<button class="btn ghost small" name="action" value="hapus">Hapus</button></form></td></tr>';
        }
        if (!$rows) $rows = '<tr><td colspan="6" class="muted">Belum ada router.</td></tr>';
        $body = '<h1>Router</h1><p class="muted">Mode simulasi untuk mencoba aplikasi tanpa router. '
            . 'Mode router nyata memakai API MikroTik port 8728. Pastikan API aktif dan hanya bisa dijangkau dari alamat yang aman.</p>'
            . '<div class="card"><h2>Router saya</h2><table><tr><th>Nama</th><th>Alamat</th><th>User API</th><th>Mode</th><th>Status</th><th>Aksi</th></tr>' . $rows . '</table></div>'
            . '<div class="card"><h2>Tambah router</h2><form method="post">' . csrf_field()
            . '<label>Nama router</label><input name="name" required maxlength="60" placeholder="Router utama">'
            . '<label>Alamat IP atau domain</label><input name="host" required maxlength="120" placeholder="192.168.88.1">'
            . '<label>Port API</label><input name="api_port" type="number" value="8728" min="1" max="65535">'
            . '<label>Username API</label><input name="username" required maxlength="60">'
            . '<label>Kata sandi API</label><input name="password" type="password" required>'
            . '<label>Mode</label><select name="mode"><option value="simulasi">Simulasi, untuk mencoba</option>'
            . '<option value="nyata">Router nyata lewat API</option></select>'
            . '<p><button class="btn" name="action" value="tambah">Simpan router</button></p></form></div>';
        layout('Router', $body, $acc, '/app/router');
        exit;
    }

    if ($path === '/app/profil') {
        if ($method === 'POST') {
            check_csrf();
            $action = (string)($_POST['action'] ?? 'tambah');
            if ($action === 'hapus') {
                $st = $db->prepare("SELECT name FROM profiles WHERE id=?"); $st->execute([(int)($_POST['id'] ?? 0)]);
                $row = $st->fetch();
                $db->prepare("DELETE FROM profiles WHERE id=?")->execute([(int)($_POST['id'] ?? 0)]);
                $note = '';
                $router = $db->query("SELECT * FROM routers ORDER BY id LIMIT 1")->fetch();
                if ($row && $router) { $r = router_action($router, 'remove_profile', ['name' => $row['name']]); $note = ' ' . $r['message']; }
                flash('Profil dihapus.' . $note);
            } else {
                $name = trim((string)($_POST['name'] ?? ''));
                $rate = trim((string)($_POST['rate_limit'] ?? ''));
                $validity = trim((string)($_POST['validity'] ?? ''));
                $price = max(0, (int)($_POST['price'] ?? 0));
                $shared = max(1, min(50, (int)($_POST['shared_users'] ?? 1)));
                if (!preg_match('/^[A-Za-z0-9 _.\-]+$/', $name) || !preg_match('/^\d+[kKmM]\/\d+[kKmM]$/', $rate) || $validity === '') {
                    flash('Periksa nama profil dan batas kecepatan, contoh 2M/2M.', 'err'); redirect('/app/profil');
                }
                try {
                    $db->prepare("INSERT INTO profiles(name,rate_limit,validity,price,shared_users,created_at) VALUES(?,?,?,?,?,?)")
                        ->execute([$name, $rate, $validity, $price, $shared, date('c')]);
                } catch (PDOException $ex) { flash('Nama profil sudah dipakai.', 'err'); redirect('/app/profil'); }
                $router = $db->query("SELECT * FROM routers ORDER BY id LIMIT 1")->fetch();
                $note = '';
                if ($router) {
                    $r = router_action($router, 'add_profile', ['name' => $name, 'rate_limit' => $rate, 'shared_users' => $shared]);
                    $note = ' ' . $r['message'];
                }
                flash('Profil ' . $name . ' tersimpan.' . $note);
            }
            redirect('/app/profil');
        }
        $rows = '';
        foreach ($db->query("SELECT * FROM profiles ORDER BY price, name")->fetchAll() as $r) {
            $rows .= '<tr><td><strong>' . e($r['name']) . '</strong></td><td>' . e($r['rate_limit']) . '</td><td>' . e($r['validity']) . '</td>'
                . '<td>' . rupiah((int)$r['price']) . '</td><td>' . (int)$r['shared_users'] . '</td>'
                . '<td><form method="post">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
                . '<button class="btn ghost small" name="action" value="hapus">Hapus</button></form></td></tr>';
        }
        if (!$rows) $rows = '<tr><td colspan="6" class="muted">Belum ada profil. Contoh: Harian 2M/2M harga Rp5.000 masa aktif 1 hari.</td></tr>';
        $body = '<h1>Profil User</h1><p class="muted">Profil menentukan kecepatan, masa aktif, dan harga voucher.</p>'
            . '<div class="card"><table><tr><th>Nama</th><th>Kecepatan</th><th>Masa aktif</th><th>Harga</th><th>Perangkat</th><th>Aksi</th></tr>' . $rows . '</table></div>'
            . '<div class="card"><h2>Tambah profil</h2><form method="post">' . csrf_field()
            . '<label>Nama profil</label><input name="name" required maxlength="60" placeholder="Harian">'
            . '<label>Batas kecepatan</label><input name="rate_limit" required placeholder="2M/2M">'
            . '<label>Masa aktif</label><input name="validity" required maxlength="40" placeholder="1 hari">'
            . '<label>Harga rupiah</label><input name="price" type="number" min="0" value="5000">'
            . '<label>Jumlah perangkat bersamaan</label><input name="shared_users" type="number" min="1" max="50" value="1">'
            . '<p><button class="btn">Simpan profil</button></p></form></div>';
        layout('Profil User', $body, $acc, '/app/profil');
        exit;
    }

    if ($path === '/app/user') {
        if ($method === 'POST') {
            check_csrf();
            $action = (string)($_POST['action'] ?? 'tambah');
            if ($action === 'hapus') {
                $st = $db->prepare("SELECT username FROM hotspot_users WHERE id=?"); $st->execute([(int)($_POST['id'] ?? 0)]);
                $row = $st->fetch();
                $db->prepare("DELETE FROM hotspot_users WHERE id=?")->execute([(int)($_POST['id'] ?? 0)]);
                $note = '';
                $router = $db->query("SELECT * FROM routers ORDER BY id LIMIT 1")->fetch();
                if ($row && $router) { $r = router_action($router, 'remove_user', ['username' => $row['username']]); $note = ' ' . $r['message']; }
                flash('User dihapus dari aplikasi.' . $note);
            } else {
                $username = trim((string)($_POST['username'] ?? ''));
                $password = (string)($_POST['password'] ?? '');
                $profile = trim((string)($_POST['profile'] ?? ''));
                $comment = trim((string)($_POST['comment'] ?? ''));
                if (!preg_match('/^[A-Za-z0-9_.\-]{2,40}$/', $username) || $password === '' || $profile === '') {
                    flash('Periksa username, kata sandi, dan profil.', 'err'); redirect('/app/user');
                }
                try {
                    $db->prepare("INSERT INTO hotspot_users(username,password,profile,comment,created_at) VALUES(?,?,?,?,?)")
                        ->execute([$username, encrypt_secret($password), $profile, $comment, date('c')]);
                } catch (PDOException $ex) { flash('Username sudah dipakai.', 'err'); redirect('/app/user'); }
                $router = $db->query("SELECT * FROM routers ORDER BY id LIMIT 1")->fetch();
                $note = ' Belum ada router, user baru tersimpan di aplikasi.';
                if ($router) {
                    $r = router_action($router, 'add_user', ['username' => $username, 'password' => $password, 'profile' => $profile, 'comment' => $comment]);
                    $note = ' ' . $r['message'];
                }
                flash('User ' . $username . ' tersimpan.' . $note);
            }
            redirect('/app/user');
        }
        $profiles = $db->query("SELECT name FROM profiles ORDER BY name")->fetchAll();
        $options = '';
        foreach ($profiles as $p) $options .= '<option>' . e($p['name']) . '</option>';
        if (!$options) $options = '<option>default</option>';
        $rows = '';
        foreach ($db->query("SELECT * FROM hotspot_users ORDER BY id DESC LIMIT 200")->fetchAll() as $r) {
            $rows .= '<tr><td><strong>' . e($r['username']) . '</strong></td><td>' . e($r['profile']) . '</td><td>' . e($r['comment']) . '</td>'
                . '<td><form method="post">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
                . '<button class="btn ghost small" name="action" value="hapus">Hapus</button></form></td></tr>';
        }
        if (!$rows) $rows = '<tr><td colspan="4" class="muted">Belum ada user hotspot.</td></tr>';
        $body = '<h1>User Hotspot</h1><p class="muted">User tetap untuk pelanggan langganan. Untuk jualan cepat pakai menu Voucher.</p>'
            . '<div class="card"><table><tr><th>Username</th><th>Profil</th><th>Catatan</th><th>Aksi</th></tr>' . $rows . '</table></div>'
            . '<div class="card"><h2>Tambah user</h2><form method="post">' . csrf_field()
            . '<label>Username</label><input name="username" required maxlength="40">'
            . '<label>Kata sandi</label><input name="password" required maxlength="60">'
            . '<label>Profil</label><select name="profile">' . $options . '</select>'
            . '<label>Catatan</label><input name="comment" maxlength="120" placeholder="Nama pelanggan atau lokasi">'
            . '<p><button class="btn">Simpan user</button></p></form></div>';
        layout('User Hotspot', $body, $acc, '/app/user');
        exit;
    }

    if ($path === '/app/voucher') {
        if ($method === 'POST') {
            check_csrf();
            $action = (string)($_POST['action'] ?? 'buat');
            if ($action === 'terjual') {
                $db->prepare("UPDATE vouchers SET status='terjual', sold_at=? WHERE id=?")
                    ->execute([date('c'), (int)($_POST['id'] ?? 0)]);
                flash('Voucher ditandai terjual dan masuk laporan.');
                redirect('/app/voucher');
            }
            $profileName = trim((string)($_POST['profile'] ?? ''));
            $qty = max(1, min(500, (int)($_POST['qty'] ?? 10)));
            $st = $db->prepare("SELECT * FROM profiles WHERE name=?"); $st->execute([$profileName]);
            $profile = $st->fetch();
            if (!$profile) { flash('Pilih profil dulu. Buat profil di menu Profil User.', 'err'); redirect('/app/voucher'); }
            $batch = date('YmdHis') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
            $router = $db->query("SELECT * FROM routers ORDER BY id LIMIT 1")->fetch();
            $made = 0; $routerFail = 0;
            $ins = $db->prepare("INSERT INTO vouchers(code,username,password,profile,price,validity,batch,created_at) VALUES(?,?,?,?,?,?,?,?)");
            for ($i = 0; $i < $qty; $i++) {
                do { $code = voucher_code(8);
                     $chk = $db->prepare("SELECT id FROM vouchers WHERE code=?"); $chk->execute([$code]);
                } while ($chk->fetch());
                $ins->execute([$code, $code, $code, $profile['name'], (int)$profile['price'], $profile['validity'], $batch, date('c')]);
                $made++;
                if ($router) {
                    $r = router_action($router, 'add_user', ['username' => $code, 'password' => $code,
                        'profile' => $profile['name'], 'comment' => 'voucher ' . $batch]);
                    if (!$r['ok']) $routerFail++;
                }
            }
            audit((int)$acc['id'], 'voucher_buat', "$made voucher batch $batch");
            flash($made . ' voucher dibuat.' . ($routerFail ? ' ' . $routerFail . ' voucher gagal dikirim ke router, periksa koneksi router.' : '')
                . (!$router ? ' Belum ada router, voucher tersimpan di aplikasi.' : ''));
            redirect('/app/voucher/cetak?batch=' . urlencode($batch));
        }
        $profiles = $db->query("SELECT * FROM profiles ORDER BY price")->fetchAll();
        $options = '';
        foreach ($profiles as $p) $options .= '<option value="' . e($p['name']) . '">' . e($p['name']) . ' · ' . rupiah((int)$p['price']) . ' · ' . e($p['validity']) . '</option>';
        $rows = '';
        foreach ($db->query("SELECT * FROM vouchers ORDER BY id DESC LIMIT 100")->fetchAll() as $r) {
            $rows .= '<tr><td><strong>' . e($r['code']) . '</strong></td><td>' . e($r['profile']) . '</td><td>' . rupiah((int)$r['price']) . '</td>'
                . '<td><span class="badge ' . ($r['status'] === 'terjual' ? 'good' : 'warn') . '">' . e($r['status']) . '</span></td>'
                . '<td class="row"><a class="btn ghost small" href="/app/voucher/cetak?batch=' . e($r['batch']) . '">Cetak batch</a>'
                . ($r['status'] !== 'terjual'
                    ? '<form method="post">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn small" name="action" value="terjual">Tandai terjual</button></form>' : '')
                . '</td></tr>';
        }
        if (!$rows) $rows = '<tr><td colspan="5" class="muted">Belum ada voucher.</td></tr>';
        $body = '<h1>Voucher</h1><p class="muted">Buat voucher sekali pakai, cetak dengan tema pilihan, lalu tandai terjual supaya masuk laporan.</p>'
            . '<div class="card"><h2>Buat voucher</h2>'
            . ($options ? '<form method="post">' . csrf_field()
                . '<label>Profil</label><select name="profile">' . $options . '</select>'
                . '<label>Jumlah</label><input name="qty" type="number" min="1" max="500" value="20">'
                . '<p><button class="btn">Buat dan lihat hasil cetak</button></p></form>'
                : '<p class="muted">Buat profil dulu di <a href="/app/profil">Profil User</a>, lalu kembali ke sini.</p>')
            . '</div>'
            . '<div class="card"><h2>Voucher terakhir</h2><table><tr><th>Kode</th><th>Profil</th><th>Harga</th><th>Status</th><th>Aksi</th></tr>' . $rows . '</table></div>';
        layout('Voucher', $body, $acc, '/app/voucher');
        exit;
    }

    if ($path === '/app/voucher/cetak') {
        $batch = (string)($_GET['batch'] ?? '');
        $st = $db->prepare("SELECT * FROM vouchers WHERE batch=? ORDER BY id"); $st->execute([$batch]);
        $vouchers = $st->fetchAll();
        if (!$vouchers) { http_response_code(404); layout('Tidak ditemukan', '<div class="card"><h1>Batch tidak ditemukan</h1><p class="muted">Batch ini tidak ada di akun Anda.</p></div>', $acc, '/app/voucher'); exit; }
        $theme = setting_get($db, 'voucher_theme', 'klasik-rapi');
        $brand = brand_for($acc, $db);
        $cards = '';
        foreach ($vouchers as $v) {
            $cards .= function_exists('render_voucher')
                ? render_voucher($theme, $v, $brand)
                : '<div class="card"><strong>' . e($v['code']) . '</strong></div>';
        }
        $body = '<div class="no-print row"><h1 style="margin-right:auto">Cetak voucher</h1>'
            . '<a class="btn ghost" href="/app/tema-voucher">Ganti tema</a>'
            . '<button class="btn" onclick="window.print()">Cetak sekarang</button></div>'
            . '<p class="muted no-print">' . count($vouchers) . ' voucher siap cetak.</p>'
            . '<div class="print-grid">' . $cards . '</div>';
        layout('Cetak Voucher', $body, $acc, '/app/voucher');
        exit;
    }

    if ($path === '/app/laporan') {
        $byProfile = $db->query("SELECT profile, COUNT(*) qty, SUM(price) total FROM vouchers WHERE status='terjual' GROUP BY profile ORDER BY total DESC")->fetchAll();
        $byDay = $db->query("SELECT substr(sold_at,1,10) day, COUNT(*) qty, SUM(price) total FROM vouchers WHERE status='terjual' GROUP BY day ORDER BY day DESC LIMIT 31")->fetchAll();
        $total = (int)$db->query("SELECT COALESCE(SUM(price),0) s FROM vouchers WHERE status='terjual'")->fetch()['s'];
        $rowsP = ''; foreach ($byProfile as $r) $rowsP .= '<tr><td>' . e($r['profile']) . '</td><td>' . (int)$r['qty'] . '</td><td>' . rupiah((int)$r['total']) . '</td></tr>';
        $rowsD = ''; foreach ($byDay as $r) $rowsD .= '<tr><td>' . e($r['day']) . '</td><td>' . (int)$r['qty'] . '</td><td>' . rupiah((int)$r['total']) . '</td></tr>';
        if (!$rowsP) $rowsP = '<tr><td colspan="3" class="muted">Belum ada voucher terjual tercatat.</td></tr>';
        if (!$rowsD) $rowsD = '<tr><td colspan="3" class="muted">Belum ada penjualan harian.</td></tr>';
        $body = '<h1>Laporan Penjualan</h1><div class="grid"><div class="card stat"><div class="num">' . rupiah($total) . '</div><div class="lbl">Total pendapatan voucher tercatat</div></div></div>'
            . '<div class="card"><h2>Per profil</h2><table><tr><th>Profil</th><th>Terjual</th><th>Pendapatan</th></tr>' . $rowsP . '</table></div>'
            . '<div class="card"><h2>Per hari</h2><table><tr><th>Tanggal</th><th>Terjual</th><th>Pendapatan</th></tr>' . $rowsD . '</table></div>';
        layout('Laporan', $body, $acc, '/app/laporan');
        exit;
    }

    if ($path === '/app/tema-voucher') {
        if ($method === 'POST') {
            check_csrf();
            $slug = (string)($_POST['theme'] ?? '');
            $valid = function_exists('voucher_themes') ? array_column(voucher_themes(), 'slug') : [];
            if (!in_array($slug, $valid, true)) { flash('Tema tidak dikenal.', 'err'); redirect('/app/tema-voucher'); }
            setting_set($db, 'voucher_theme', $slug);
            setting_set($db, 'brand_name', trim((string)($_POST['brand_name'] ?? $acc['business'])));
            setting_set($db, 'brand_phone', trim((string)($_POST['brand_phone'] ?? '')));
            flash('Tema voucher disimpan. Hasil cetak berikutnya memakai tema ini.');
            redirect('/app/tema-voucher');
        }
        $current = setting_get($db, 'voucher_theme', 'klasik-rapi');
        $brand = brand_for($acc, $db);
        $sample = ['code' => 'AB3K9XYZ', 'username' => 'AB3K9XYZ', 'password' => 'AB3K9XYZ',
            'profile' => 'Harian', 'price' => 5000, 'validity' => '1 hari'];
        $cards = '';
        if (function_exists('voucher_themes')) {
            foreach (voucher_themes() as $t) {
                $cards .= '<div class="card"><h3>' . e($t['nama']) . ($t['slug'] === $current ? ' <span class="badge good">Dipakai</span>' : '') . '</h3>'
                    . '<p class="muted small">' . e($t['deskripsi']) . '</p>'
                    . '<div class="preview">' . render_voucher($t['slug'], $sample, $brand) . '</div>'
                    . '<form method="post" style="margin-top:12px">' . csrf_field()
                    . '<input type="hidden" name="theme" value="' . e($t['slug']) . '">'
                    . '<input type="hidden" name="brand_name" value="' . e($brand['name']) . '">'
                    . '<input type="hidden" name="brand_phone" value="' . e($brand['phone']) . '">'
                    . '<button class="btn small">Pakai tema ini</button></form></div>';
            }
        }
        $body = '<h1>Tema Voucher Cetak</h1><p class="muted">Enam gaya berbeda untuk voucher yang Anda cetak dan jual. Nama usaha dan nomor kontak tampil pada voucher.</p>'
            . '<div class="card"><h2>Identitas pada voucher</h2><form method="post">' . csrf_field()
            . '<input type="hidden" name="theme" value="' . e($current) . '">'
            . '<label>Nama usaha</label><input name="brand_name" value="' . e($brand['name']) . '" maxlength="60">'
            . '<label>Nomor kontak</label><input name="brand_phone" value="' . e($brand['phone']) . '" maxlength="30" placeholder="08xxxxxxxxxx">'
            . '<p><button class="btn">Simpan identitas</button></p></form></div>'
            . '<div class="theme-grid">' . $cards . '</div>';
        layout('Tema Voucher', $body, $acc, '/app/tema-voucher');
        exit;
    }

    if ($path === '/app/tema-login') {
        if ($method === 'POST') {
            check_csrf();
            $slug = (string)($_POST['theme'] ?? '');
            $valid = function_exists('hotspot_themes') ? array_column(hotspot_themes(), 'slug') : [];
            if (!in_array($slug, $valid, true)) { flash('Tema tidak dikenal.', 'err'); redirect('/app/tema-login'); }
            setting_set($db, 'hotspot_theme', $slug);
            setting_set($db, 'brand_tagline', trim((string)($_POST['brand_tagline'] ?? '')));
            flash('Tema login hotspot disimpan. Unduh berkasnya lalu pasang di router.');
            redirect('/app/tema-login');
        }
        $current = setting_get($db, 'hotspot_theme', 'terang-bersih');
        $brand = brand_for($acc, $db);
        $cards = '';
        if (function_exists('hotspot_themes')) {
            foreach (hotspot_themes() as $t) {
                $cards .= '<div class="card"><h3>' . e($t['nama']) . ($t['slug'] === $current ? ' <span class="badge good">Dipakai</span>' : '') . '</h3>'
                    . '<p class="muted small">' . e($t['deskripsi']) . '</p>'
                    . '<div class="preview"><iframe title="Pratinjau ' . e($t['nama']) . '" src="/app/tema-login/pratinjau?tema=' . e($t['slug']) . '"></iframe></div>'
                    . '<div class="row" style="margin-top:12px"><form method="post">' . csrf_field()
                    . '<input type="hidden" name="theme" value="' . e($t['slug']) . '">'
                    . '<input type="hidden" name="brand_tagline" value="' . e($brand['tagline']) . '">'
                    . '<button class="btn small">Pakai tema ini</button></form>'
                    . '<a class="btn ghost small" href="/app/tema-login/unduh?tema=' . e($t['slug']) . '">Unduh login.html</a></div></div>';
            }
        }
        $body = '<h1>Tema Login Hotspot</h1><p class="muted">Enam gaya halaman login yang dilihat pelanggan saat menyambung ke hotspot Anda. '
            . 'Unduh berkas login.html lalu unggah ke folder hotspot di router lewat Winbox atau FTP.</p>'
            . '<div class="card"><h2>Kalimat pembuka</h2><form method="post">' . csrf_field()
            . '<input type="hidden" name="theme" value="' . e($current) . '">'
            . '<label>Tagline usaha</label><input name="brand_tagline" value="' . e($brand['tagline']) . '" maxlength="90">'
            . '<p><button class="btn">Simpan tagline</button></p></form></div>'
            . '<div class="theme-grid">' . $cards . '</div>';
        layout('Tema Login Hotspot', $body, $acc, '/app/tema-login');
        exit;
    }

    if ($path === '/app/tema-login/pratinjau' || $path === '/app/tema-login/unduh') {
        $slug = (string)($_GET['tema'] ?? '');
        $valid = function_exists('hotspot_themes') ? array_column(hotspot_themes(), 'slug') : [];
        if (!in_array($slug, $valid, true) || !function_exists('render_hotspot_login')) {
            http_response_code(404); exit('Tema tidak ditemukan.');
        }
        $html = render_hotspot_login($slug, brand_for($acc, $db));
        if ($path === '/app/tema-login/unduh') {
            header('Content-Type: text/html; charset=utf-8');
            header('Content-Disposition: attachment; filename="login.html"');
        } else {
            // Pratinjau: variabel MikroTik diganti contoh supaya tampil di browser.
            $html = str_replace(['$(link-login-only)', '$(link-orig)', '$(link-status)', '$(mac-esc)', '$(link-orig-esc)'],
                ['#', '#', '#', 'AA:BB:CC:DD:EE:FF', '#'], $html);
            $html = preg_replace('/\$\(if chap-id\).*?\$\(endif\)/s', '', $html);
            $html = preg_replace('/\$\(if error\).*?\$\(endif\)/s', '', $html);
            $html = preg_replace('/\$\(if[^)]*\)/', '', $html);
            $html = str_replace(['$(endif)', '$(error)'], ['', ''], $html);
            header('Content-Type: text/html; charset=utf-8');
        }
        echo $html;
        exit;
    }

    if ($path === '/app/langganan') {
        $active = subscription_active($acc);
        $price = $acc['plan'] === 'plus' ? 15000 : 10000;
        $body = '<h1>Langganan</h1>'
            . ($active
                ? '<div class="alert ok">Langganan Anda aktif sampai ' . e($acc['sub_until']) . '.</div>'
                : '<div class="alert err">Masa aktif Anda sudah berakhir pada ' . e($acc['sub_until']) . '. Akses aplikasi dikunci sampai langganan diperpanjang. Data Anda tetap aman dan tidak dihapus.</div>')
            . '<div class="grid">'
            . '<div class="card"><h2>Standar</h2><div class="price">Rp10.000<span class="small muted"> per bulan</span></div><p class="muted">Satu router, voucher, user hotspot, laporan, semua tema.</p></div>'
            . '<div class="card"><h2>Plus Remote</h2><div class="price">Rp15.000<span class="small muted"> per bulan</span></div><p class="muted">Semua fitur Standar, disiapkan untuk VPN remote Winbox.</p></div>'
            . '</div>'
            . '<div class="card"><h2>Cara perpanjang</h2><p>Hubungi Vandiza Tech dan sebutkan email akun Anda, <strong>' . e($acc['email']) . '</strong>. '
            . 'Paket Anda saat ini ' . ($acc['plan'] === 'plus' ? 'Plus Remote' : 'Standar') . ' sebesar ' . rupiah($price) . ' per bulan. '
            . 'Setelah pembayaran diterima, masa aktif ditambah 30 hari dari panel admin dan akses terbuka kembali.</p></div>';
        layout('Langganan', $body, $acc, '/app/langganan');
        exit;
    }
}

http_response_code(404);
layout('Halaman tidak ditemukan', '<div class="card form-narrow"><h1>Halaman tidak ditemukan</h1>'
    . '<p class="muted">Alamat yang Anda buka tidak ada. Kembali ke <a href="/">halaman utama</a>.</p></div>', account());

} catch (Throwable $ex) {
    error_log('mikhmon error: ' . $ex->getMessage() . ' @ ' . $ex->getFile() . ':' . $ex->getLine());
    http_response_code(500);
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><title>Terjadi gangguan</title>'
        . '<body style="font-family:system-ui;padding:40px"><h1>Terjadi gangguan</h1>'
        . '<p>Maaf, ada masalah di sisi kami. Coba muat ulang beberapa saat lagi. Bila tetap terjadi, hubungi Vandiza Tech.</p></body></html>';
}
