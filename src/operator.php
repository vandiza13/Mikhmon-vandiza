<?php
declare(strict_types=1);

/**
 * Area operator hotspot.
 * Alur menu mengikuti kebiasaan operator Mikhmon, implementasi dan desain
 * Vandiza sendiri. Data tenant tetap terpisah di database tenant.
 */

function op_router(PDO $db): ?array {
    $row = $db->query("SELECT * FROM routers ORDER BY id LIMIT 1")->fetch();
    return $row ?: null;
}
function op_activity(PDO $db, string $action, string $detail = ''): void {
    try {
        $db->prepare("INSERT INTO activity_log(action,detail,at) VALUES(?,?,?)")
            ->execute([$action, mb_substr($detail, 0, 500), date('c')]);
    } catch (Throwable $ex) { error_log('activity log gagal: ' . $ex->getMessage()); }
}
function op_bytes($value): string {
    $n = (float)$value;
    if ($n < 1024) return number_format($n, 0, ',', '.') . ' B';
    foreach (['KB','MB','GB','TB'] as $unit) {
        $n /= 1024;
        if ($n < 1024 || $unit === 'TB') return number_format($n, $n >= 100 ? 0 : 1, ',', '.') . ' ' . $unit;
    }
    return '0 B';
}
function op_rate($bits): string {
    $n = (float)$bits;
    if ($n < 1000) return number_format($n, 0, ',', '.') . ' bps';
    foreach (['Kbps','Mbps','Gbps'] as $unit) {
        $n /= 1000;
        if ($n < 1000 || $unit === 'Gbps') return number_format($n, $n >= 100 ? 0 : 1, ',', '.') . ' ' . $unit;
    }
    return '0 bps';
}
function op_duration($value): string {
    if (is_numeric($value)) {
        $s = max(0, (int)$value);
        $d = intdiv($s, 86400); $h = intdiv($s % 86400, 3600); $m = intdiv($s % 3600, 60); $sec = $s % 60;
        if ($d) return $d . ' hari ' . $h . ' jam';
        if ($h) return $h . ' jam ' . $m . ' menit';
        if ($m) return $m . ' menit ' . $sec . ' detik';
        return $sec . ' detik';
    }
    return (string)$value;
}
function op_date($value): string {
    if (!$value) return '-';
    $t = strtotime((string)$value);
    return $t ? date('d-m-Y H:i', $t) : (string)$value;
}
function op_badge(string $text, string $kind = ''): string {
    return '<span class="badge ' . e($kind) . '"><span class="badge-dot" aria-hidden="true"></span>' . e($text) . '</span>';
}
function op_empty(string $text): string {
    return '<div class="empty"><span class="empty-icon" aria-hidden="true">○</span><strong>' . e($text) . '</strong></div>';
}
function op_table(array $headers, array $rows, string $empty = 'Belum ada data.'): string {
    if (!$rows) return op_empty($empty);
    $html = '<div class="table-wrap"><table><thead><tr>';
    foreach ($headers as $h) $html .= '<th>' . e($h) . '</th>';
    $html .= '</tr></thead><tbody>';
    foreach ($rows as $row) {
        $html .= '<tr>';
        foreach ($row as $cell) $html .= '<td>' . $cell . '</td>';
        $html .= '</tr>';
    }
    return $html . '</tbody></table></div>';
}
function op_cards(array $items): string {
    $html = '<div class="grid">';
    foreach ($items as [$num, $label, $sub]) {
        $html .= '<div class="card stat"><div class="stat-top"><div class="num">' . e($num) . '</div><div class="lbl">' . e($label)
            . '</div></div>' . ($sub !== '' ? '<div class="small muted stat-sub">' . e($sub) . '</div>' : '') . '</div>';
    }
    return $html . '</div>';
}
function op_pagination(string $path, array $params, int $page, int $pages): string {
    if ($pages <= 1) return '';
    $html = '<nav class="pagination" aria-label="Halaman">';
    for ($i = 1; $i <= $pages; $i++) {
        if ($pages > 9 && $i > 2 && $i < $pages - 1 && abs($i - $page) > 2) {
            if ($i === 3) $html .= '<span class="muted">...</span>';
            continue;
        }
        $params['page'] = $i;
        $html .= '<a class="btn ghost small' . ($i === $page ? ' current' : '') . '" href="'
            . e($path . '?' . http_build_query($params)) . '">' . $i . '</a>';
    }
    return $html . '</nav>';
}
function op_filter_form(string $path, array $fields, array $values): string {
    $html = '<form method="get" action="' . e($path) . '" class="filter-grid">';
    foreach ($fields as $name => $field) {
        $html .= '<div><label>' . e($field['label']) . '</label>';
        if (($field['type'] ?? '') === 'select') {
            $html .= '<select name="' . e($name) . '">';
            foreach ($field['options'] as $value => $label) {
                $html .= '<option value="' . e($value) . '"' . ((string)($values[$name] ?? '') === (string)$value ? ' selected' : '') . '>' . e($label) . '</option>';
            }
            $html .= '</select>';
        } else {
            $html .= '<input name="' . e($name) . '" type="' . e($field['type'] ?? 'text') . '" value="'
                . e($values[$name] ?? '') . '" placeholder="' . e($field['placeholder'] ?? '') . '">';
        }
        $html .= '</div>';
    }
    return $html . '<div class="filter-actions"><button class="btn">Terapkan</button> <a class="btn ghost" href="'
        . e($path) . '">Reset</a></div></form>';
}
function op_mac(int $seed): string {
    $parts = [];
    for ($i = 0; $i < 6; $i++) $parts[] = sprintf('%02X', ($seed >> ($i * 5)) & 0xFF);
    $parts[0] = '02';
    return implode(':', $parts);
}
function op_sim_snapshot(PDO $db, ?array $router): array {
    $users = $db->query("SELECT * FROM hotspot_users WHERE disabled=0 ORDER BY id LIMIT 12")->fetchAll();
    $vouchers = $db->query("SELECT * FROM vouchers WHERE status='terjual' AND disabled=0 ORDER BY sold_at DESC LIMIT 12")->fetchAll();
    $names = [];
    foreach ($users as $u) $names[] = ['username' => $u['username'], 'server' => $u['server'] ?: 'hotspot'];
    foreach ($vouchers as $v) $names[] = ['username' => $v['username'], 'server' => $v['server'] ?: 'hotspot'];
    $disconnected = [];
    foreach ($db->query("SELECT username FROM sim_sessions WHERE disconnected_at IS NOT NULL")->fetchAll() as $r) {
        $disconnected[$r['username']] = true;
    }
    $active = []; $hosts = []; $leases = [];
    foreach (array_slice($names, 0, 12) as $i => $item) {
        if (isset($disconnected[$item['username']])) continue;
        $seed = crc32($item['username']);
        $ip = '10.5.50.' . (20 + $i);
        $mac = op_mac($seed);
        $uptime = 600 + ($seed % 20000);
        $in = 20_000_000 + ($seed % 900_000_000);
        $out = 100_000_000 + (($seed >> 3) % 2_000_000_000);
        $active[] = [
            '.id' => '*SIM' . ($i + 1), 'user' => $item['username'], 'address' => $ip,
            'mac-address' => $mac, 'server' => $item['server'] === 'all' ? 'hotspot' : $item['server'],
            'uptime' => op_duration($uptime), 'uptime-seconds' => $uptime,
            'bytes-in' => $in, 'bytes-out' => $out, 'session-time-left' => op_duration(max(300, 86400 - $uptime)),
            'login-by' => 'http-chap',
        ];
        $hosts[] = [
            '.id' => '*HOST' . ($i + 1), 'address' => $ip, 'mac-address' => $mac,
            'server' => $item['server'] === 'all' ? 'hotspot' : $item['server'],
            'authorized' => 'yes', 'bypassed' => 'no', 'bytes-in' => $in, 'bytes-out' => $out,
            'uptime' => op_duration($uptime),
        ];
        $leases[] = [
            '.id' => '*LEASE' . ($i + 1), 'address' => $ip, 'mac-address' => $mac,
            'host-name' => 'perangkat-' . ($i + 1), 'server' => 'dhcp-hotspot', 'status' => 'bound',
            'dynamic' => 'yes', 'expires-after' => '23:41:12',
        ];
    }
    $bindings = [];
    foreach ($db->query("SELECT * FROM sim_bindings ORDER BY id DESC")->fetchAll() as $b) {
        $bindings[] = [
            '.id' => '*BIND' . $b['id'], 'mac-address' => $b['mac_address'], 'address' => $b['address'],
            'server' => $b['server'], 'type' => $b['type'], 'comment' => $b['comment'],
            'disabled' => $b['disabled'] ? 'yes' : 'no',
        ];
    }
    $logs = [];
    foreach ($db->query("SELECT * FROM activity_log ORDER BY id DESC LIMIT 30")->fetchAll() as $log) {
        $logs[] = ['time' => op_date($log['at']), 'topics' => 'hotspot,info',
            'message' => $log['action'] . ($log['detail'] ? ': ' . $log['detail'] : '')];
    }
    return [
        'source' => 'simulasi', 'ok' => true,
        'message' => $router ? 'Data simulasi dari aplikasi, bukan router nyata.' : 'Belum ada router, menampilkan data simulasi.',
        'resource' => [
            'identity' => $router['identity'] ?? $router['name'] ?? 'Mode simulasi',
            'version' => $router['routeros_version'] ?? '7.x simulasi', 'board-name' => 'Simulasi',
            'cpu-load' => 18, 'free-memory' => 620 * 1024 * 1024, 'total-memory' => 1024 * 1024 * 1024,
            'uptime' => '3 hari 7 jam',
        ],
        'active' => $active, 'hosts' => $hosts, 'leases' => $leases, 'bindings' => $bindings, 'logs' => $logs,
        'interfaces' => [
            ['name' => 'ether1-internet', 'type' => 'ether', 'running' => 'yes', 'rx-byte' => 82_400_000_000,
                'tx-byte' => 19_700_000_000, 'rx-rate' => 48_200_000, 'tx-rate' => 9_600_000],
            ['name' => 'bridge-hotspot', 'type' => 'bridge', 'running' => 'yes', 'rx-byte' => 21_900_000_000,
                'tx-byte' => 78_300_000_000, 'rx-rate' => 11_400_000, 'tx-rate' => 45_800_000],
            ['name' => 'wlan1', 'type' => 'wlan', 'running' => 'yes', 'rx-byte' => 4_200_000_000,
                'tx-byte' => 16_800_000_000, 'rx-rate' => 2_100_000, 'tx-rate' => 8_900_000],
        ],
        'files' => [],
    ];
}
function op_real_snapshot(PDO $db, array $router): array {
    $client = router_client($router);
    $connect = $client->connect();
    if (!$connect['ok']) {
        return ['source' => 'router', 'ok' => false, 'message' => $connect['message'],
            'resource' => [], 'active' => [], 'hosts' => [], 'leases' => [], 'bindings' => [],
            'logs' => [], 'interfaces' => [], 'files' => []];
    }
    try {
        $rows = static function (array $words) use ($client): array {
            try {
                $r = $client->command($words);
                return $r['ok'] ? ($r['rows'] ?? []) : [];
            } catch (Throwable $ex) { return []; }
        };
        $resourceRows = $rows(['/system/resource/print',
            '=.proplist=version,board-name,architecture-name,uptime,cpu-load,free-memory,total-memory']);
        $identityRows = $rows(['/system/identity/print', '=.proplist=name']);
        $resource = array_merge($resourceRows[0] ?? [], $identityRows[0] ?? []);
        $resource['identity'] = $resource['name'] ?? $router['name'];
        $interfaces = $rows(['/interface/print',
            '=.proplist=.id,name,type,running,disabled,rx-byte,tx-byte,rx-packet,tx-packet']);
        foreach ($interfaces as &$iface) {
            $iface['rx-rate'] = 0; $iface['tx-rate'] = 0;
            if (($iface['running'] ?? '') === 'yes' && !empty($iface['name'])) {
                $traffic = $rows(['/interface/monitor-traffic', '=interface=' . $iface['name'], '=once=']);
                if (!empty($traffic[0])) {
                    $iface['rx-rate'] = (int)($traffic[0]['rx-bits-per-second'] ?? 0);
                    $iface['tx-rate'] = (int)($traffic[0]['tx-bits-per-second'] ?? 0);
                }
            }
        }
        unset($iface);
        $snapshot = [
            'source' => 'router', 'ok' => true, 'message' => 'Data langsung dari router.',
            'resource' => $resource,
            'active' => $rows(['/ip/hotspot/active/print',
                '=.proplist=.id,user,address,mac-address,server,uptime,bytes-in,bytes-out,session-time-left,login-by']),
            'hosts' => $rows(['/ip/hotspot/host/print',
                '=.proplist=.id,address,mac-address,server,authorized,bypassed,bytes-in,bytes-out,uptime']),
            'leases' => $rows(['/ip/dhcp-server/lease/print',
                '=.proplist=.id,address,mac-address,host-name,server,status,dynamic,expires-after,comment']),
            'bindings' => $rows(['/ip/hotspot/ip-binding/print',
                '=.proplist=.id,mac-address,address,server,type,comment,disabled']),
            'logs' => $rows(['/log/print', '=.proplist=time,topics,message']),
            'interfaces' => $interfaces,
            'files' => $rows(['/file/print', '=.proplist=.id,name,size,creation-time,type']),
        ];
        $snapshot['logs'] = array_slice(array_reverse($snapshot['logs']), 0, 100);
        $db->prepare("UPDATE routers SET last_status=?, routeros_version=?, identity=?, last_seen_at=? WHERE id=?")
            ->execute(['Data operator terbaca dari router.', $resource['version'] ?? null,
                $resource['identity'] ?? null, date('c'), (int)$router['id']]);
        return $snapshot;
    } finally { $client->close(); }
}
function op_empty_snapshot(): array {
    return ['source' => 'belum-ada-router', 'ok' => true,
        'message' => 'Belum ada router terhubung. Hubungkan router MikroTik Anda untuk melihat data hotspot nyata.',
        'resource' => [], 'active' => [], 'hosts' => [], 'leases' => [], 'bindings' => [],
        'logs' => [], 'interfaces' => [], 'files' => []];
}
function op_snapshot(PDO $db, bool $force = false): array {
    $router = op_router($db);
    if (!$router) return op_empty_snapshot();
    if (($router['mode'] ?? '') === 'simulasi') return op_sim_snapshot($db, $router);
    $cacheKey = 'operator_snapshot_' . (int)$router['id'];
    if (!$force) {
        $cached = json_decode(setting_get($db, $cacheKey, ''), true);
        if (is_array($cached) && time() - (int)($cached['_at'] ?? 0) < 15) return $cached;
    }
    $snapshot = op_real_snapshot($db, $router);
    $snapshot['_at'] = time();
    setting_set($db, $cacheKey, json_encode($snapshot));
    return $snapshot;
}
function op_router_command(PDO $db, array $words): array {
    $router = op_router($db);
    if (!$router) return ['ok' => false, 'message' => 'Belum ada router.'];
    if (($router['mode'] ?? 'simulasi') === 'simulasi') {
        return ['ok' => true, 'simulasi' => true, 'rows' => [],
            'message' => 'Mode simulasi: perubahan dicatat di aplikasi.'];
    }
    $result = router_action($router, 'command', ['words' => $words]);
    setting_set($db, 'operator_snapshot_' . (int)$router['id'], '');
    return $result;
}
function op_find_router_id(PDO $db, string $path, string $field, string $value): string {
    $router = op_router($db);
    if (!$router || ($router['mode'] ?? 'simulasi') === 'simulasi') return '';
    $result = op_router_command($db, [$path . '/print', '?' . $field . '=' . $value, '=.proplist=.id']);
    return (string)($result['rows'][0]['.id'] ?? '');
}

function op_page_dashboard(array $acc, PDO $db): void {
    $snapshot = op_snapshot($db, isset($_GET['refresh']));
    $router = op_router($db);
    $today = date('Y-m-d');
    $month = date('Y-m');
    $st = $db->prepare("SELECT COALESCE(SUM(COALESCE(NULLIF(selling_price,0),price)),0) s, COUNT(*) c FROM vouchers WHERE status='terjual' AND substr(sold_at,1,10)=?");
    $st->execute([$today]); $todayRow = $st->fetch();
    $st = $db->prepare("SELECT COALESCE(SUM(COALESCE(NULLIF(selling_price,0),price)),0) s, COUNT(*) c FROM vouchers WHERE status='terjual' AND substr(sold_at,1,7)=?");
    $st->execute([$month]); $monthRow = $st->fetch();
    $users = (int)$db->query("SELECT COUNT(*) c FROM hotspot_users")->fetch()['c'];
    $voucherUsers = (int)$db->query("SELECT COUNT(*) c FROM vouchers WHERE disabled=0")->fetch()['c'];
    $profiles = (int)$db->query("SELECT COUNT(*) c FROM profiles")->fetch()['c'];
    $resource = $snapshot['resource'] ?? [];
    $free = (float)($resource['free-memory'] ?? 0);
    $totalMem = (float)($resource['total-memory'] ?? 0);
    $usedMem = $totalMem > 0 ? max(0, $totalMem - $free) : 0;
    $memPct = $totalMem > 0 ? round($usedMem / $totalMem * 100) : 0;
    $trafficIn = 0; $trafficOut = 0;
    foreach ($snapshot['interfaces'] ?? [] as $iface) {
        $trafficIn = max($trafficIn, (int)($iface['rx-rate'] ?? 0));
        $trafficOut = max($trafficOut, (int)($iface['tx-rate'] ?? 0));
    }
    $days = (int)floor((strtotime($acc['sub_until']) - strtotime(date('Y-m-d'))) / 86400);
    $body = '<div class="page-head"><div><h1>Dashboard Hotspot</h1><p class="muted">'
        . e($resource['identity'] ?? $router['name'] ?? 'Belum ada router') . ' · '
        . e($snapshot['message']) . ' Langganan sampai ' . e($acc['sub_until']) . ' (' . $days . ' hari lagi).</p></div>'
        . '<a class="btn ghost" href="/app?refresh=1">Muat ulang router</a></div>';
    if (!$snapshot['ok']) $body .= '<div class="alert err">' . e($snapshot['message']) . '</div>';
    if (!$router) $body .= '<section class="card empty-state"><h2>Belum ada router terhubung</h2>'
        . '<p class="muted">Dashboard masih kosong karena router MikroTik Anda belum dihubungkan. '
        . 'Data hotspot, traffic, dan log akan tampil dari router Anda sendiri.</p>'
        . '<p class="row"><a class="btn" href="/app/router">Hubungkan router</a>'
        . '<a class="btn ghost" href="/panduan">Baca panduan mulai</a></p></section>';
    $body .= op_cards([
        [count($snapshot['active'] ?? []), 'Hotspot Active', 'User sedang login'],
        [$users + $voucherUsers, 'Hotspot Users', $users . ' user tetap, ' . $voucherUsers . ' voucher'],
        [rupiah((int)$todayRow['s']), 'Live Report hari ini', (int)$todayRow['c'] . ' voucher terjual'],
        [rupiah((int)$monthRow['s']), 'Pendapatan bulan ini', (int)$monthRow['c'] . ' voucher terjual'],
        [($resource['cpu-load'] ?? '-') . '%', 'CPU router', (string)($resource['board-name'] ?? '')],
        [$memPct . '%', 'Memory terpakai', op_bytes($usedMem) . ' dari ' . op_bytes($totalMem)],
        [op_rate($trafficOut), 'Traffic keluar', 'Masuk ' . op_rate($trafficIn)],
        [$profiles, 'Profil User', 'Paket hotspot'],
    ]);
    $activeRows = [];
    foreach (array_slice($snapshot['active'] ?? [], 0, 8) as $row) {
        $activeRows[] = ['<strong>' . e($row['user'] ?? '-') . '</strong>', e($row['address'] ?? '-'),
            e($row['mac-address'] ?? '-'), e(op_duration($row['uptime'] ?? '-')),
            e(op_bytes($row['bytes-in'] ?? 0) . ' / ' . op_bytes($row['bytes-out'] ?? 0))];
    }
    $logRows = [];
    foreach (array_slice($snapshot['logs'] ?? [], 0, 8) as $log) {
        $logRows[] = [e($log['time'] ?? '-'), e($log['topics'] ?? '-'), e($log['message'] ?? '-')];
    }
    $body .= '<div class="split">'
        . '<section class="card"><div class="card-head"><h2>Hotspot Active</h2><a href="/app/active">Lihat semua</a></div>'
        . op_table(['User','IP','MAC','Uptime','Traffic in/out'], $activeRows, 'Belum ada user aktif.') . '</section>'
        . '<section class="card"><div class="card-head"><h2>Log terakhir</h2><a href="/app/log-hotspot">Lihat log</a></div>'
        . op_table(['Waktu','Topik','Pesan'], $logRows, 'Belum ada log.') . '</section></div>'
        . '<section class="card"><h2>Keadaan router</h2><div class="detail-grid">'
        . '<div><span>Identity</span><strong>' . e($resource['identity'] ?? '-') . '</strong></div>'
        . '<div><span>RouterOS</span><strong>' . e($resource['version'] ?? '-') . '</strong></div>'
        . '<div><span>Board</span><strong>' . e($resource['board-name'] ?? '-') . '</strong></div>'
        . '<div><span>Uptime</span><strong>' . e(op_duration($resource['uptime'] ?? '-')) . '</strong></div>'
        . '<div><span>Mode</span><strong>' . e($router ? $router['mode'] : 'belum ada') . '</strong></div>'
        . '<div><span>Terakhir terlihat</span><strong>' . e(op_date($router['last_seen_at'] ?? null)) . '</strong></div>'
        . '</div><p class="row"><a class="btn" href="/app/voucher">Generate voucher</a>'
        . '<a class="btn ghost" href="/app/active">Hotspot Active</a><a class="btn ghost" href="/app/router">Router Saya</a></p></section>';
    layout('Dashboard Hotspot', $body, $acc, '/app');
}
function op_page_active(array $acc, PDO $db): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $id = (string)($_POST['id'] ?? '');
        $username = (string)($_POST['username'] ?? '');
        $router = op_router($db);
        if ($router && ($router['mode'] ?? 'simulasi') !== 'simulasi') {
            $result = op_router_command($db, ['/ip/hotspot/active/remove', '=.id=' . $id]);
            flash($result['ok'] ? 'User aktif ' . $username . ' diputus dari hotspot.' : $result['message'],
                $result['ok'] ? 'ok' : 'err');
        } else {
            $db->prepare("INSERT INTO sim_sessions(username,address,mac_address,login_at,disconnected_at) VALUES(?,?,?,?,?)
                ON CONFLICT(username) DO UPDATE SET disconnected_at=excluded.disconnected_at")
                ->execute([$username, '', '', date('c'), date('c')]);
            flash('User aktif ' . $username . ' diputus pada mode simulasi.');
        }
        op_activity($db, 'disconnect_active', $username);
        audit((int)$acc['id'], 'hotspot_disconnect', $username);
        redirect('/app/active');
    }
    $snapshot = op_snapshot($db, isset($_GET['refresh']));
    $q = trim((string)($_GET['q'] ?? ''));
    $rows = [];
    foreach ($snapshot['active'] ?? [] as $row) {
        if ($q !== '' && stripos(json_encode($row), $q) === false) continue;
        $rows[] = [
            '<strong>' . e($row['user'] ?? '-') . '</strong><br><span class="small muted">' . e($row['login-by'] ?? '') . '</span>',
            e($row['address'] ?? '-'), e($row['mac-address'] ?? '-'), e($row['server'] ?? '-'),
            e(op_duration($row['uptime'] ?? '-')), e(op_bytes($row['bytes-in'] ?? 0)),
            e(op_bytes($row['bytes-out'] ?? 0)), e(op_duration($row['session-time-left'] ?? '-')),
            '<form method="post" data-confirm="Putus user aktif ini?">' . csrf_field()
                . '<input type="hidden" name="id" value="' . e($row['.id'] ?? '') . '">'
                . '<input type="hidden" name="username" value="' . e($row['user'] ?? '') . '">'
                . '<button class="btn danger small">Disconnect</button></form>',
        ];
    }
    $body = '<div class="page-head"><div><h1>Hotspot Active</h1><p class="muted">' . e($snapshot['message'])
        . ' ' . count($rows) . ' user sedang login.</p></div><a class="btn ghost" href="/app/active?refresh=1">Muat ulang</a></div>'
        . '<section class="card">' . op_filter_form('/app/active', [
            'q' => ['label' => 'Cari user, IP, atau MAC', 'placeholder' => 'Ketik pencarian'],
        ], ['q' => $q])
        . op_table(['User','IP','MAC','Server','Uptime','Masuk','Keluar','Sisa waktu','Aksi'], $rows,
            'Belum ada user aktif yang cocok.') . '</section>';
    layout('Hotspot Active', $body, $acc, '/app/active');
}
function op_page_host(array $acc, PDO $db): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $mac = strtoupper(trim((string)($_POST['mac_address'] ?? '')));
        $address = trim((string)($_POST['address'] ?? ''));
        $server = trim((string)($_POST['server'] ?? 'all')) ?: 'all';
        if (!preg_match('/^([0-9A-F]{2}:){5}[0-9A-F]{2}$/', $mac)) {
            flash('Alamat MAC tidak valid.', 'err'); redirect('/app/host');
        }
        $router = op_router($db);
        if ($router && ($router['mode'] ?? 'simulasi') !== 'simulasi') {
            $result = op_router_command($db, ['/ip/hotspot/ip-binding/add', '=mac-address=' . $mac,
                '=address=' . $address, '=server=' . $server, '=type=bypassed',
                '=comment=Bypass dari Mikhmon Vandiza']);
            flash($result['ok'] ? 'Perangkat ' . $mac . ' sekarang bypass hotspot.' : $result['message'],
                $result['ok'] ? 'ok' : 'err');
        } else {
            $db->prepare("INSERT INTO sim_bindings(mac_address,address,server,type,comment,created_at) VALUES(?,?,?,'bypassed',?,?)")
                ->execute([$mac, $address, $server, 'Bypass dari Mikhmon Vandiza', date('c')]);
            flash('Perangkat ' . $mac . ' sekarang bypass pada mode simulasi.');
        }
        op_activity($db, 'host_bypass', $mac);
        redirect('/app/host');
    }
    $snapshot = op_snapshot($db, isset($_GET['refresh']));
    $q = trim((string)($_GET['q'] ?? ''));
    $rows = [];
    foreach ($snapshot['hosts'] ?? [] as $row) {
        if ($q !== '' && stripos(json_encode($row), $q) === false) continue;
        $authorized = ($row['authorized'] ?? '') === 'yes';
        $bypassed = ($row['bypassed'] ?? '') === 'yes';
        $rows[] = [
            e($row['address'] ?? '-'), '<strong>' . e($row['mac-address'] ?? '-') . '</strong>',
            e($row['server'] ?? '-'),
            op_badge($authorized ? 'Sudah login' : 'Belum login', $authorized ? 'good' : 'warn'),
            op_badge($bypassed ? 'Bypass' : 'Normal', $bypassed ? 'good' : ''),
            e(op_duration($row['uptime'] ?? '-')),
            e(op_bytes($row['bytes-in'] ?? 0) . ' / ' . op_bytes($row['bytes-out'] ?? 0)),
            $bypassed ? '<span class="muted small">Sudah bypass</span>'
                : '<form method="post">' . csrf_field()
                    . '<input type="hidden" name="mac_address" value="' . e($row['mac-address'] ?? '') . '">'
                    . '<input type="hidden" name="address" value="' . e($row['address'] ?? '') . '">'
                    . '<input type="hidden" name="server" value="' . e($row['server'] ?? 'all') . '">'
                    . '<button class="btn small">Jadikan bypass</button></form>',
        ];
    }
    $body = '<div class="page-head"><div><h1>Host</h1><p class="muted">Perangkat yang terlihat hotspot, status sudah login dan bypass.</p></div>'
        . '<a class="btn ghost" href="/app/host?refresh=1">Muat ulang</a></div>'
        . '<section class="card">' . op_filter_form('/app/host', [
            'q' => ['label' => 'Cari IP atau MAC', 'placeholder' => 'Ketik pencarian'],
        ], ['q' => $q])
        . op_table(['IP','MAC','Server','Authorized','Bypass','Uptime','Traffic in/out','Aksi'], $rows,
            'Belum ada host yang cocok.') . '</section>';
    layout('Host', $body, $acc, '/app/host');
}
function op_page_traffic(array $acc, PDO $db): void {
    $snapshot = op_snapshot($db, isset($_GET['refresh']));
    $rows = [];
    foreach ($snapshot['interfaces'] ?? [] as $iface) {
        $rows[] = ['<strong>' . e($iface['name'] ?? '-') . '</strong>', e($iface['type'] ?? '-'),
            op_badge(($iface['running'] ?? '') === 'yes' ? 'Running' : 'Tidak running',
                ($iface['running'] ?? '') === 'yes' ? 'good' : 'bad'),
            e(op_rate($iface['rx-rate'] ?? 0)), e(op_rate($iface['tx-rate'] ?? 0)),
            e(op_bytes($iface['rx-byte'] ?? 0)), e(op_bytes($iface['tx-byte'] ?? 0))];
    }
    $activeRows = [];
    foreach ($snapshot['active'] ?? [] as $row) {
        $activeRows[] = ['<strong>' . e($row['user'] ?? '-') . '</strong>', e($row['address'] ?? '-'),
            e(op_bytes($row['bytes-in'] ?? 0)), e(op_bytes($row['bytes-out'] ?? 0)),
            e(op_duration($row['uptime'] ?? '-'))];
    }
    $body = '<div class="page-head"><div><h1>Traffic</h1><p class="muted">Traffic interface dan pemakaian user aktif.</p></div>'
        . '<a class="btn ghost" href="/app/traffic?refresh=1">Muat ulang</a></div>'
        . '<section class="card"><h2>Interface router</h2>'
        . op_table(['Interface','Tipe','Status','Rx rate','Tx rate','Total Rx','Total Tx'], $rows,
            'Interface router belum terbaca.') . '</section>'
        . '<section class="card"><h2>Traffic user aktif</h2>'
        . op_table(['User','IP','Masuk','Keluar','Uptime'], $activeRows, 'Belum ada user aktif.') . '</section>';
    layout('Traffic', $body, $acc, '/app/traffic');
}

function op_profile_extra(array $p): array {
    return [
        'burst_limit' => $p['burst_limit'] ?? '', 'burst_threshold' => $p['burst_threshold'] ?? '',
        'burst_time' => $p['burst_time'] ?? '', 'address-pool' => $p['address_pool'] ?? '',
        'mac-cookie-timeout' => $p['mac_cookie_timeout'] ?? '',
    ];
}
function op_sync_profile(PDO $db, array $profile, bool $edit = false, string $oldName = ''): array {
    $router = op_router($db);
    if (!$router) return ['ok' => false, 'message' => 'Belum ada router, profil menunggu sinkronisasi.'];
    if ($edit && ($router['mode'] ?? 'simulasi') !== 'simulasi') {
        $id = op_find_router_id($db, '/ip/hotspot/user/profile', 'name', $profile['name']);
        if ($id !== '') {
            $rate = $profile['rate_limit'];
            if (!empty($profile['burst_limit'])) $rate .= ' ' . $profile['burst_limit']
                . (!empty($profile['burst_threshold']) ? ' ' . $profile['burst_threshold'] : '')
                . (!empty($profile['burst_time']) ? ' ' . $profile['burst_time'] : '');
            $values = ['rate-limit' => $rate, 'shared-users' => (string)$profile['shared_users'],
                'session-timeout' => routeros_duration((int)$profile['validity_minutes'])];
            if (!empty($profile['address_pool'])) $values['address-pool'] = $profile['address_pool'];
            if (!empty($profile['mac_cookie_timeout'])) $values['mac-cookie-timeout'] = $profile['mac_cookie_timeout'];
            $words = ['/ip/hotspot/user/profile/set', '=.id=' . $id];
            foreach ($values as $k => $v) $words[] = '=' . $k . '=' . $v;
            $result = op_router_command($db, $words);
        } else {
            $result = router_action($router, 'add_profile', [
                'name' => $profile['name'], 'rate_limit' => $profile['rate_limit'],
                'shared_users' => (int)$profile['shared_users'],
                'validity_minutes' => (int)$profile['validity_minutes'], 'extra' => op_profile_extra($profile),
            ]);
        }
    } else {
        $result = router_action($router, 'add_profile', [
            'name' => $profile['name'], 'rate_limit' => $profile['rate_limit'],
            'shared_users' => (int)$profile['shared_users'],
            'validity_minutes' => (int)$profile['validity_minutes'], 'extra' => op_profile_extra($profile),
        ]);
    }
    if ($result['ok'] && $oldName !== '' && $oldName !== $profile['name']
        && ($router['mode'] ?? 'simulasi') !== 'simulasi') {
        $remove = router_action($router, 'remove_profile', ['name' => $oldName]);
        if (!$remove['ok']) {
            $result = ['ok' => false, 'message' => 'Profil baru tersimpan, profil lama ' . $oldName
                . ' belum terhapus dari router: ' . $remove['message']];
        }
    }
    $status = $result['ok'] ? (($router['mode'] ?? '') === 'simulasi' ? 'simulasi' : 'synced') : 'failed';
    $db->prepare("UPDATE profiles SET sync_status=?, sync_error=?, synced_at=? WHERE id=?")
        ->execute([$status, $result['ok'] ? null : $result['message'], $result['ok'] ? date('c') : null, (int)$profile['id']]);
    return $result;
}
function op_profile_form(?array $p = null): string {
    $p = $p ?: ['name' => '', 'rate_limit' => '2M/2M', 'validity_minutes' => 1440, 'price' => 5000,
        'selling_price' => 5000, 'shared_users' => 1, 'expired_mode' => 'remove_record',
        'burst_limit' => '', 'burst_threshold' => '', 'burst_time' => '', 'quota_bytes' => 0,
        'quota_minutes' => 0, 'lock_server' => '', 'address_pool' => '', 'mac_cookie_timeout' => ''];
    $validityOptions = [60 => '1 jam', 180 => '3 jam', 360 => '6 jam', 720 => '12 jam', 1440 => '1 hari',
        4320 => '3 hari', 10080 => '1 minggu', 43200 => '30 hari'];
    $options = '';
    foreach ($validityOptions as $value => $label) {
        $options .= '<option value="' . $value . '"' . ((int)$p['validity_minutes'] === $value ? ' selected' : '') . '>' . $label . '</option>';
    }
    if (!isset($validityOptions[(int)$p['validity_minutes']])) {
        $options .= '<option value="' . (int)$p['validity_minutes'] . '" selected>' . e(validity_label((int)$p['validity_minutes'])) . '</option>';
    }
    $expired = ['remove' => 'Remove, hapus saat habis', 'notice' => 'Notice, beri pemberitahuan',
        'remove_record' => 'Remove and record, hapus dan catat', 'none' => 'None, tanpa expired otomatis'];
    $expiredOptions = '';
    foreach ($expired as $value => $label) {
        $expiredOptions .= '<option value="' . $value . '"' . (($p['expired_mode'] ?? '') === $value ? ' selected' : '') . '>' . $label . '</option>';
    }
    return '<form method="post" class="form-grid">' . csrf_field()
        . (isset($p['id']) ? '<input type="hidden" name="id" value="' . (int)$p['id'] . '">' : '')
        . '<div><label>Nama profil</label><input name="name" required maxlength="60" value="' . e($p['name']) . '" placeholder="Harian"></div>'
        . '<div><label>Rate limit</label><input name="rate_limit" required value="' . e($p['rate_limit']) . '" placeholder="2M/2M"></div>'
        . '<div><label>Masa aktif</label><select name="validity_minutes">' . $options . '</select></div>'
        . '<div><label>Masa aktif custom menit</label><input name="validity_custom" type="number" min="0" max="525600" value="0"></div>'
        . '<div><label>Harga modal rupiah</label><input name="price" type="number" min="0" value="' . (int)$p['price'] . '"></div>'
        . '<div><label>Harga jual rupiah</label><input name="selling_price" type="number" min="0" value="' . (int)($p['selling_price'] ?: $p['price']) . '"></div>'
        . '<div><label>Shared users</label><input name="shared_users" type="number" min="1" max="50" value="' . (int)$p['shared_users'] . '"></div>'
        . '<div><label>Expired mode</label><select name="expired_mode">' . $expiredOptions . '</select></div>'
        . '<div><label>Burst limit</label><input name="burst_limit" value="' . e($p['burst_limit']) . '" placeholder="4M/4M"></div>'
        . '<div><label>Burst threshold</label><input name="burst_threshold" value="' . e($p['burst_threshold']) . '" placeholder="1M/1M"></div>'
        . '<div><label>Burst time</label><input name="burst_time" value="' . e($p['burst_time']) . '" placeholder="10s/10s"></div>'
        . '<div><label>Kuota data MB, 0 tanpa batas</label><input name="quota_mb" type="number" min="0" value="'
            . (int)round(((int)($p['quota_bytes'] ?? 0)) / 1048576) . '"></div>'
        . '<div><label>Kuota waktu menit, 0 ikut masa aktif</label><input name="quota_minutes" type="number" min="0" max="525600" value="' . (int)($p['quota_minutes'] ?? 0) . '"></div>'
        . '<div><label>Lock server</label><input name="lock_server" value="' . e($p['lock_server']) . '" placeholder="hotspot1, kosong berarti semua"></div>'
        . '<div><label>Address pool</label><input name="address_pool" value="' . e($p['address_pool']) . '" placeholder="pool-hotspot"></div>'
        . '<div><label>MAC cookie timeout</label><input name="mac_cookie_timeout" value="' . e($p['mac_cookie_timeout']) . '" placeholder="1d"></div>'
        . '<div class="form-actions"><button class="btn" name="action" value="' . (isset($p['id']) ? 'edit' : 'tambah') . '">'
            . (isset($p['id']) ? 'Simpan perubahan profil' : 'Simpan profil') . '</button></div></form>';
}
function op_page_profiles(array $acc, PDO $db): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $action = (string)($_POST['action'] ?? 'tambah');
        if ($action === 'hapus') {
            $st = $db->prepare("SELECT * FROM profiles WHERE id=?"); $st->execute([(int)($_POST['id'] ?? 0)]);
            $profile = $st->fetch();
            if ($profile) {
                $router = op_router($db);
                $note = '';
                if ($router && ($router['mode'] ?? 'simulasi') !== 'simulasi') {
                    $r = router_action($router, 'remove_profile', ['name' => $profile['name']]);
                    if (!$r['ok']) {
                        flash('Profil belum dihapus dari router, data lokal dipertahankan: ' . $r['message'], 'err');
                        redirect('/app/profil');
                    }
                    $note = ' ' . $r['message'];
                }
                $db->prepare("DELETE FROM profiles WHERE id=?")->execute([(int)$profile['id']]);
                op_activity($db, 'profil_hapus', $profile['name']);
                flash('Profil ' . $profile['name'] . ' dihapus.' . $note);
            }
            redirect('/app/profil');
        }
        $name = trim((string)($_POST['name'] ?? ''));
        $rate = trim((string)($_POST['rate_limit'] ?? ''));
        $validity = (int)($_POST['validity_custom'] ?? 0) > 0
            ? (int)$_POST['validity_custom'] : (int)($_POST['validity_minutes'] ?? 1440);
        $validity = max(1, min(525600, $validity));
        $price = max(0, (int)($_POST['price'] ?? 0));
        $selling = max(0, (int)($_POST['selling_price'] ?? $price));
        $shared = max(1, min(50, (int)($_POST['shared_users'] ?? 1)));
        $expired = in_array($_POST['expired_mode'] ?? '', ['remove','notice','remove_record','none'], true)
            ? $_POST['expired_mode'] : 'remove_record';
        $burstLimit = trim((string)($_POST['burst_limit'] ?? ''));
        $burstThreshold = trim((string)($_POST['burst_threshold'] ?? ''));
        $burstTime = trim((string)($_POST['burst_time'] ?? ''));
        $quotaBytes = max(0, (int)($_POST['quota_mb'] ?? 0)) * 1048576;
        $quotaMinutes = max(0, min(525600, (int)($_POST['quota_minutes'] ?? 0)));
        $lockServer = trim((string)($_POST['lock_server'] ?? ''));
        $pool = trim((string)($_POST['address_pool'] ?? ''));
        $macCookie = trim((string)($_POST['mac_cookie_timeout'] ?? ''));
        $ratePattern = '/^\d+[kKmM]\/\d+[kKmM]$/';
        if (!preg_match('/^[A-Za-z0-9 _.\-]{1,60}$/', $name) || !preg_match($ratePattern, $rate)
            || ($burstLimit !== '' && !preg_match($ratePattern, $burstLimit))
            || ($burstThreshold !== '' && !preg_match($ratePattern, $burstThreshold))
            || ($burstTime !== '' && !preg_match('/^\d+[smh]\/\d+[smh]$/', $burstTime))
            || ($lockServer !== '' && !preg_match('/^[A-Za-z0-9_.\-]+$/', $lockServer))
            || ($pool !== '' && !preg_match('/^[A-Za-z0-9_.\-]+$/', $pool))
            || ($macCookie !== '' && !preg_match('/^\d+[smhdw]$/', $macCookie))) {
            flash('Periksa nama, rate limit, burst, lock server, pool, dan MAC cookie.', 'err');
            redirect('/app/profil');
        }
        try {
            if ($action === 'edit') {
                $id = (int)($_POST['id'] ?? 0);
                $st = $db->prepare("SELECT * FROM profiles WHERE id=?"); $st->execute([$id]);
                $old = $st->fetch();
                if (!$old) { flash('Profil tidak ditemukan.', 'err'); redirect('/app/profil'); }
                $db->prepare("UPDATE profiles SET name=?, rate_limit=?, validity=?, price=?, selling_price=?, shared_users=?,
                    validity_minutes=?, expired_mode=?, burst_limit=?, burst_threshold=?, burst_time=?, quota_bytes=?,
                    quota_minutes=?, lock_server=?, address_pool=?, mac_cookie_timeout=?, sync_status='pending' WHERE id=?")
                    ->execute([$name, $rate, validity_label($validity), $price, $selling, $shared, $validity,
                        $expired, $burstLimit, $burstThreshold, $burstTime, $quotaBytes, $quotaMinutes,
                        $lockServer, $pool, $macCookie, $id]);
                if ($old['name'] !== $name) {
                    $db->prepare("UPDATE hotspot_users SET profile=? WHERE profile=?")->execute([$name, $old['name']]);
                    $db->prepare("UPDATE vouchers SET profile=? WHERE profile=?")->execute([$name, $old['name']]);
                }
            } else {
                $db->prepare("INSERT INTO profiles(name,rate_limit,validity,price,selling_price,shared_users,created_at,
                    validity_minutes,expired_mode,burst_limit,burst_threshold,burst_time,quota_bytes,quota_minutes,
                    lock_server,address_pool,mac_cookie_timeout,sync_status)
                    VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'pending')")
                    ->execute([$name, $rate, validity_label($validity), $price, $selling, $shared, date('c'),
                        $validity, $expired, $burstLimit, $burstThreshold, $burstTime, $quotaBytes,
                        $quotaMinutes, $lockServer, $pool, $macCookie]);
                $id = (int)$db->lastInsertId();
            }
        } catch (PDOException $ex) {
            flash('Nama profil sudah dipakai.', 'err'); redirect('/app/profil');
        }
        $st = $db->prepare("SELECT * FROM profiles WHERE id=?"); $st->execute([$id]);
        $profile = $st->fetch();
        $result = op_sync_profile($db, $profile, $action === 'edit', $action === 'edit' ? (string)($old['name'] ?? '') : '');
        op_activity($db, $action === 'edit' ? 'profil_edit' : 'profil_tambah', $name);
        flash('Profil ' . $name . ' tersimpan. ' . $result['message'], $result['ok'] ? 'ok' : 'err');
        redirect('/app/profil');
    }
    $q = trim((string)($_GET['q'] ?? ''));
    $st = $db->prepare("SELECT * FROM profiles WHERE name LIKE ? ORDER BY price, name");
    $st->execute(['%' . $q . '%']);
    $rows = []; $editForms = '';
    foreach ($st->fetchAll() as $p) {
        $rows[] = ['<strong>' . e($p['name']) . '</strong>', e($p['rate_limit']
            . (!empty($p['burst_limit']) ? ' burst ' . $p['burst_limit'] : '')),
            e($p['validity']), e(rupiah((int)$p['price']) . ' / ' . rupiah((int)($p['selling_price'] ?: $p['price']))),
            (int)$p['shared_users'], e(str_replace('_', ' ', $p['expired_mode'] ?? 'remove_record')),
            e(($p['quota_bytes'] ?? 0) ? op_bytes($p['quota_bytes']) : 'Tanpa batas'),
            e($p['lock_server'] ?: 'Semua server'),
            op_badge($p['sync_status'] ?? 'pending', ($p['sync_status'] ?? '') === 'synced' ? 'good' : 'warn'),
            '<a class="btn ghost small" href="#edit-profil-' . (int)$p['id'] . '">Edit</a> '
                . '<form method="post" style="display:inline" data-confirm="Hapus profil ini?">' . csrf_field()
                . '<input type="hidden" name="id" value="' . (int)$p['id'] . '">'
                . '<button class="btn ghost small" name="action" value="hapus">Hapus</button></form>'];
        $editForms .= '<section class="card" id="edit-profil-' . (int)$p['id'] . '"><h2>Edit profil '
            . e($p['name']) . '</h2>' . op_profile_form($p) . '</section>';
    }
    $body = '<h1>Profil User</h1><p class="muted">Rate limit, masa aktif, harga modal, harga jual, expired mode, burst, kuota, dan lock server.</p>'
        . '<section class="card">' . op_filter_form('/app/profil', [
            'q' => ['label' => 'Cari profil', 'placeholder' => 'Nama profil'],
        ], ['q' => $q])
        . op_table(['Nama','Kecepatan','Masa aktif','Modal / jual','Shared','Expired','Kuota','Lock server','Sync','Aksi'],
            $rows, 'Belum ada profil yang cocok.') . '</section>'
        . '<section class="card"><h2>Tambah profil</h2>' . op_profile_form() . '</section>' . $editForms;
    layout('Profil User', $body, $acc, '/app/profil');
}
function op_sync_user(PDO $db, array $user, bool $edit = false, string $oldUsername = ''): array {
    $router = op_router($db);
    if (!$router) return ['ok' => false, 'message' => 'Belum ada router, user menunggu sinkronisasi.'];
    $password = is_encrypted_secret((string)$user['password'])
        ? decrypt_secret((string)$user['password']) : (string)$user['password'];
    $extra = ['server' => $user['server'] ?? 'all', 'disabled' => !empty($user['disabled']) ? 'yes' : 'no'];
    if (!empty($user['limit_bytes'])) $extra['limit-bytes-total'] = (string)(int)$user['limit_bytes'];
    if (!empty($user['mac_address'])) $extra['mac-address'] = $user['mac_address'];
    if ($edit && ($router['mode'] ?? 'simulasi') !== 'simulasi') {
        $id = op_find_router_id($db, '/ip/hotspot/user', 'name', $user['username']);
        if ($id !== '') {
            $values = ['password' => $password, 'profile' => $user['profile'], 'comment' => $user['comment'] ?? '',
                'server' => $extra['server'], 'disabled' => $extra['disabled']];
            if (!empty($user['limit_uptime_minutes'])) $values['limit-uptime'] = routeros_duration((int)$user['limit_uptime_minutes']);
            if (!empty($user['limit_bytes'])) $values['limit-bytes-total'] = (string)(int)$user['limit_bytes'];
            if (!empty($user['mac_address'])) $values['mac-address'] = $user['mac_address'];
            $words = ['/ip/hotspot/user/set', '=.id=' . $id];
            foreach ($values as $k => $v) $words[] = '=' . $k . '=' . $v;
            $result = op_router_command($db, $words);
        } else {
            $result = router_action($router, 'add_user', [
                'username' => $user['username'], 'password' => $password, 'profile' => $user['profile'],
                'comment' => $user['comment'] ?? '',
                'validity_minutes' => (int)($user['limit_uptime_minutes'] ?? 0) ?: null, 'extra' => $extra,
            ]);
        }
    } else {
        $result = router_action($router, 'add_user', [
            'username' => $user['username'], 'password' => $password, 'profile' => $user['profile'],
            'comment' => $user['comment'] ?? '',
            'validity_minutes' => (int)($user['limit_uptime_minutes'] ?? 0) ?: null, 'extra' => $extra,
        ]);
    }
    if ($result['ok'] && $oldUsername !== '' && $oldUsername !== $user['username']
        && ($router['mode'] ?? 'simulasi') !== 'simulasi') {
        $remove = router_action($router, 'remove_user', ['username' => $oldUsername]);
        if (!$remove['ok']) {
            $result = ['ok' => false, 'message' => 'User baru tersimpan, user lama ' . $oldUsername
                . ' belum terhapus dari router: ' . $remove['message']];
        }
    }
    $status = $result['ok'] ? (($router['mode'] ?? '') === 'simulasi' ? 'simulasi' : 'synced') : 'failed';
    $db->prepare("UPDATE hotspot_users SET sync_status=?, sync_error=?, synced_at=? WHERE id=?")
        ->execute([$status, $result['ok'] ? null : $result['message'], $result['ok'] ? date('c') : null, (int)$user['id']]);
    return $result;
}
function op_user_form(PDO $db, ?array $user = null): string {
    $user = $user ?: ['username' => '', 'profile' => '', 'comment' => '', 'server' => 'all', 'disabled' => 0,
        'limit_uptime_minutes' => 0, 'limit_bytes' => 0, 'mac_address' => '', 'batch' => '', 'price' => 0];
    $options = '';
    foreach ($db->query("SELECT name FROM profiles ORDER BY name")->fetchAll() as $p) {
        $options .= '<option' . ($user['profile'] === $p['name'] ? ' selected' : '') . '>' . e($p['name']) . '</option>';
    }
    if (!$options) $options = '<option>default</option>';
    return '<form method="post" class="form-grid">' . csrf_field()
        . (isset($user['id']) ? '<input type="hidden" name="id" value="' . (int)$user['id'] . '">' : '')
        . '<div><label>Username</label><input name="username" required maxlength="40" value="' . e($user['username']) . '"></div>'
        . '<div><label>Kata sandi' . (isset($user['id']) ? ', kosongkan bila tetap' : '') . '</label>'
        . '<input name="password" type="text" maxlength="60" ' . (isset($user['id']) ? '' : 'required') . '></div>'
        . '<div><label>Profil</label><select name="profile">' . $options . '</select></div>'
        . '<div><label>Server hotspot</label><input name="server" value="' . e($user['server'] ?: 'all') . '"></div>'
        . '<div><label>Catatan atau batch</label><input name="comment" maxlength="120" value="' . e($user['comment']) . '"></div>'
        . '<div><label>Batch</label><input name="batch" maxlength="80" value="' . e($user['batch']) . '"></div>'
        . '<div><label>Limit uptime menit</label><input name="limit_uptime_minutes" type="number" min="0" value="' . (int)$user['limit_uptime_minutes'] . '"></div>'
        . '<div><label>Limit data MB</label><input name="limit_mb" type="number" min="0" value="'
            . (int)round(((int)$user['limit_bytes']) / 1048576) . '"></div>'
        . '<div><label>MAC address</label><input name="mac_address" value="' . e($user['mac_address']) . '" placeholder="AA:BB:CC:DD:EE:FF"></div>'
        . '<div><label>Harga rupiah</label><input name="price" type="number" min="0" value="' . (int)$user['price'] . '"></div>'
        . '<div><label>Status</label><select name="disabled"><option value="0"' . (!$user['disabled'] ? ' selected' : '')
            . '>Aktif</option><option value="1"' . ($user['disabled'] ? ' selected' : '') . '>Nonaktif</option></select></div>'
        . '<div class="form-actions"><button class="btn" name="action" value="' . (isset($user['id']) ? 'edit' : 'tambah') . '">'
            . (isset($user['id']) ? 'Simpan perubahan user' : 'Simpan user') . '</button></div></form>';
}
function op_page_users(array $acc, PDO $db): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $action = (string)($_POST['action'] ?? 'tambah');
        if (in_array($action, ['hapus','disable','enable'], true)) {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [$_POST['id'] ?? 0])))));
            if (count($ids) > 200) {
                flash('Maksimal 200 user dalam satu aksi massal.', 'err');
                redirect('/app/user');
            }
            if (!expensive_rate_allow('user-massal-router', (int)$acc['id'], 500, 3600, 1500, 3600, max(1, count($ids)))) {
                flash('Aksi user massal sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
                redirect('/app/user');
            }
            $changed = 0; $failed = 0;
            foreach ($ids as $id) {
                $st = $db->prepare("SELECT * FROM hotspot_users WHERE id=?"); $st->execute([$id]);
                $user = $st->fetch();
                $st->closeCursor();
                if (!$user) continue;
                if ($action === 'hapus') {
                    $router = op_router($db);
                    if ($router && ($router['mode'] ?? 'simulasi') !== 'simulasi') {
                        $r = router_action($router, 'remove_user', ['username' => $user['username']]);
                        if (!$r['ok']) { $failed++; continue; }
                    }
                    $db->prepare("DELETE FROM hotspot_users WHERE id=?")->execute([$id]);
                } else {
                    $user['disabled'] = $action === 'disable' ? 1 : 0;
                    $sync = op_sync_user($db, $user, true);
                    if (!$sync['ok'] && op_router($db)) { $failed++; continue; }
                    $db->prepare("UPDATE hotspot_users SET disabled=? WHERE id=?")->execute([$user['disabled'], $id]);
                }
                $changed++;
            }
            op_activity($db, 'user_' . $action, $changed . ' user, ' . $failed . ' gagal router');
            flash($changed . ' user diproses.' . ($failed ? ' ' . $failed . ' user gagal di router, data lokal dipertahankan.' : ''),
                $failed ? 'err' : 'ok');
            redirect('/app/user');
        }
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $profile = trim((string)($_POST['profile'] ?? ''));
        $comment = trim((string)($_POST['comment'] ?? ''));
        $server = trim((string)($_POST['server'] ?? 'all')) ?: 'all';
        $batch = trim((string)($_POST['batch'] ?? ''));
        $disabled = (int)($_POST['disabled'] ?? 0) ? 1 : 0;
        $limitMinutes = max(0, min(525600, (int)($_POST['limit_uptime_minutes'] ?? 0)));
        $limitBytes = max(0, (int)($_POST['limit_mb'] ?? 0)) * 1048576;
        $mac = strtoupper(trim((string)($_POST['mac_address'] ?? '')));
        $price = max(0, (int)($_POST['price'] ?? 0));
        if (!preg_match('/^[A-Za-z0-9_.\-]{2,40}$/', $username) || $profile === ''
            || !preg_match('/^[A-Za-z0-9_.\-]+$/', $server)
            || ($mac !== '' && !preg_match('/^([0-9A-F]{2}:){5}[0-9A-F]{2}$/', $mac))) {
            flash('Periksa username, profil, server, dan MAC address.', 'err'); redirect('/app/user');
        }
        try {
            if ($action === 'edit') {
                $id = (int)($_POST['id'] ?? 0);
                $st = $db->prepare("SELECT * FROM hotspot_users WHERE id=?"); $st->execute([$id]);
                $old = $st->fetch();
                if (!$old) { flash('User tidak ditemukan.', 'err'); redirect('/app/user'); }
                $passwordEnc = $password !== '' ? encrypt_secret($password) : $old['password'];
                $db->prepare("UPDATE hotspot_users SET username=?, password=?, profile=?, comment=?, server=?, batch=?,
                    disabled=?, limit_uptime_minutes=?, limit_bytes=?, mac_address=?, price=?, sync_status='pending' WHERE id=?")
                    ->execute([$username, $passwordEnc, $profile, $comment, $server, $batch, $disabled,
                        $limitMinutes, $limitBytes, $mac, $price, $id]);
            } else {
                if ($password === '') { flash('Kata sandi wajib diisi.', 'err'); redirect('/app/user'); }
                $db->prepare("INSERT INTO hotspot_users(username,password,profile,comment,server,batch,disabled,
                    limit_uptime_minutes,limit_bytes,mac_address,price,created_at,sync_status)
                    VALUES(?,?,?,?,?,?,?,?,?,?,?,?,'pending')")
                    ->execute([$username, encrypt_secret($password), $profile, $comment, $server, $batch,
                        $disabled, $limitMinutes, $limitBytes, $mac, $price, date('c')]);
                $id = (int)$db->lastInsertId();
            }
        } catch (PDOException $ex) {
            flash('Username sudah dipakai.', 'err'); redirect('/app/user');
        }
        $st = $db->prepare("SELECT * FROM hotspot_users WHERE id=?"); $st->execute([$id]);
        $result = op_sync_user($db, $st->fetch(), $action === 'edit', $action === 'edit' ? (string)($old['username'] ?? '') : '');
        op_activity($db, $action === 'edit' ? 'user_edit' : 'user_tambah', $username);
        flash('User ' . $username . ' tersimpan. ' . $result['message'], $result['ok'] ? 'ok' : 'err');
        redirect('/app/user');
    }
    $q = trim((string)($_GET['q'] ?? ''));
    $profileFilter = trim((string)($_GET['profile'] ?? ''));
    $batchFilter = trim((string)($_GET['batch'] ?? ''));
    $statusFilter = trim((string)($_GET['status'] ?? ''));
    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = 25;
    $where = ['1=1']; $params = [];
    if ($q !== '') { $where[] = '(username LIKE ? OR comment LIKE ? OR mac_address LIKE ?)'; array_push($params, "%$q%", "%$q%", "%$q%"); }
    if ($profileFilter !== '') { $where[] = 'profile=?'; $params[] = $profileFilter; }
    if ($batchFilter !== '') { $where[] = '(batch=? OR comment LIKE ?)'; $params[] = $batchFilter; $params[] = "%$batchFilter%"; }
    if ($statusFilter === 'aktif') $where[] = 'disabled=0';
    if ($statusFilter === 'disable') $where[] = 'disabled=1';
    $whereSql = implode(' AND ', $where);
    $st = $db->prepare("SELECT COUNT(*) c FROM hotspot_users WHERE $whereSql"); $st->execute($params);
    $total = (int)$st->fetch()['c'];
    $pages = max(1, (int)ceil($total / $perPage));
    $page = min($page, $pages);
    $st = $db->prepare("SELECT * FROM hotspot_users WHERE $whereSql ORDER BY id DESC LIMIT ? OFFSET ?");
    foreach ($params as $i => $value) $st->bindValue($i + 1, $value);
    $st->bindValue(count($params) + 1, $perPage, PDO::PARAM_INT);
    $st->bindValue(count($params) + 2, ($page - 1) * $perPage, PDO::PARAM_INT);
    $st->execute();
    $rows = []; $editForms = '';
    foreach ($st->fetchAll() as $user) {
        $rows[] = [
            '<input type="checkbox" name="ids[]" value="' . (int)$user['id'] . '" form="bulk-user">',
            '<strong>' . e($user['username']) . '</strong>', e($user['profile']), e($user['server'] ?: 'all'),
            e($user['batch'] ?: $user['comment']),
            op_badge($user['disabled'] ? 'Nonaktif' : 'Aktif', $user['disabled'] ? 'bad' : 'good'),
            op_badge($user['sync_status'] ?? 'pending', ($user['sync_status'] ?? '') === 'synced' ? 'good' : 'warn'),
            '<a class="btn ghost small" href="#edit-user-' . (int)$user['id'] . '">Edit</a> '
                . '<form method="post" style="display:inline">' . csrf_field()
                . '<input type="hidden" name="id" value="' . (int)$user['id'] . '">'
                . '<button class="btn ghost small" name="action" value="' . ($user['disabled'] ? 'enable' : 'disable') . '">'
                . ($user['disabled'] ? 'Aktifkan' : 'Nonaktifkan') . '</button></form>',
        ];
        $editForms .= '<section class="card" id="edit-user-' . (int)$user['id'] . '"><h2>Edit user '
            . e($user['username']) . '</h2>' . op_user_form($db, $user) . '</section>';
    }
    $profileOptions = ['' => 'Semua profil'];
    foreach ($db->query("SELECT name FROM profiles ORDER BY name")->fetchAll() as $p) $profileOptions[$p['name']] = $p['name'];
    $body = '<h1>User Hotspot</h1><p class="muted">' . $total . ' user cocok. Cari, filter profil dan batch, edit, disable, enable, hapus massal aman.</p>'
        . '<section class="card">' . op_filter_form('/app/user', [
            'q' => ['label' => 'Cari username, catatan, MAC', 'placeholder' => 'Ketik pencarian'],
            'profile' => ['label' => 'Profil', 'type' => 'select', 'options' => $profileOptions],
            'batch' => ['label' => 'Batch atau comment', 'placeholder' => 'Nama batch'],
            'status' => ['label' => 'Status', 'type' => 'select', 'options' => ['' => 'Semua', 'aktif' => 'Aktif', 'disable' => 'Nonaktif']],
        ], ['q' => $q, 'profile' => $profileFilter, 'batch' => $batchFilter, 'status' => $statusFilter])
        . '<form id="bulk-user" method="post" class="row">' . csrf_field()
        . '<button class="btn ghost small" name="action" value="disable">Nonaktifkan terpilih</button>'
        . '<button class="btn ghost small" name="action" value="enable">Aktifkan terpilih</button>'
        . '<button class="btn danger small" name="action" value="hapus" data-confirm="Hapus user terpilih?">Hapus terpilih</button></form>'
        . op_table(['Pilih','Username','Profil','Server','Batch / catatan','Status','Sync','Aksi'], $rows,
            'Belum ada user yang cocok.')
        . op_pagination('/app/user', ['q' => $q, 'profile' => $profileFilter, 'batch' => $batchFilter, 'status' => $statusFilter], $page, $pages)
        . '</section>'
        . '<section class="card"><h2>Tambah user</h2>' . op_user_form($db) . '</section>' . $editForms;
    layout('User Hotspot', $body, $acc, '/app/user');
}

function op_generate_code(int $length, string $charset): string {
    $alphabet = match ($charset) {
        'angka' => '0123456789',
        'huruf' => 'ABCDEFGHJKLMNPQRSTUVWXYZ',
        'campur' => 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789',
        default => 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789',
    };
    $code = '';
    for ($i = 0; $i < $length; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    return $code;
}
function op_page_voucher(array $acc, PDO $db): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $action = (string)($_POST['action'] ?? 'buat');
        if ($action === 'sync_retry') {
            if (!expensive_rate_allow('sinkron-voucher', (int)$acc['id'], 30, 3600, 90, 3600)) {
                flash('Sinkronisasi voucher sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
                redirect('/app/batch');
            }
            $batch = (string)($_POST['batch'] ?? '');
            enqueue_sync_job($db, 'voucher_batch', ['batch' => $batch]);
            $sync = sync_voucher_batch($db, $batch);
            flash($sync['message'], !empty($sync['ok']) ? 'ok' : 'err');
            redirect('/app/batch');
        }
        if (in_array($action, ['terjual','disable','enable','hapus'], true)) {
            $ids = array_values(array_filter(array_map('intval', (array)($_POST['ids'] ?? [$_POST['id'] ?? 0]))));
            // Aksi massal yang menyentuh router satu per satu dibatasi
            // jumlah permintaan dan jumlah vouchernya.
            if ($action !== 'terjual'
                && !expensive_rate_allow('voucher-massal-router', (int)$acc['id'], 1000, 3600, 3000, 3600, max(1, count($ids)))) {
                flash('Aksi voucher massal sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
                redirect('/app/voucher');
            }
            $ids = array_values(array_unique($ids));
            $changed = 0; $failed = 0;
            foreach ($ids as $id) {
                $st = $db->prepare("SELECT * FROM vouchers WHERE id=?"); $st->execute([$id]);
                $voucher = $st->fetch();
                if (!$voucher) continue;
                if ($action === 'terjual') {
                    $db->prepare("UPDATE vouchers SET status='terjual', sold_at=COALESCE(sold_at,?) WHERE id=?")
                        ->execute([date('c'), $id]);
                } elseif ($action === 'hapus') {
                    $router = op_router($db);
                    if ($router && ($router['mode'] ?? 'simulasi') !== 'simulasi') {
                        $r = router_action($router, 'remove_user', ['username' => $voucher['username']]);
                        if (!$r['ok']) { $failed++; continue; }
                    }
                    $db->prepare("DELETE FROM vouchers WHERE id=?")->execute([$id]);
                } else {
                    $disabled = $action === 'disable' ? 1 : 0;
                    $router = op_router($db);
                    if ($router && ($router['mode'] ?? 'simulasi') !== 'simulasi') {
                        $routerId = op_find_router_id($db, '/ip/hotspot/user', 'name', $voucher['username']);
                        if ($routerId === '') { $failed++; continue; }
                        $r = op_router_command($db, ['/ip/hotspot/user/set', '=.id=' . $routerId,
                            '=disabled=' . ($disabled ? 'yes' : 'no')]);
                        if (!$r['ok']) { $failed++; continue; }
                    }
                    $db->prepare("UPDATE vouchers SET disabled=? WHERE id=?")->execute([$disabled, $id]);
                }
                $changed++;
            }
            op_activity($db, 'voucher_' . $action, $changed . ' voucher, ' . $failed . ' gagal router');
            flash($changed . ' voucher diproses.' . ($failed ? ' ' . $failed . ' voucher gagal di router, data lokal dipertahankan.' : ''),
                $failed ? 'err' : 'ok');
            redirect('/app/voucher');
        }
        $profileName = trim((string)($_POST['profile'] ?? ''));
        $qty = max(1, min(5000, (int)($_POST['qty'] ?? 10)));
        if (!generate_voucher_rate_allow((int)$acc['id'], $qty)) {
            flash('Generate voucher sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
            redirect('/app/voucher');
        }
        $prefix = strtoupper(trim((string)($_POST['prefix'] ?? '')));
        $length = max(4, min(16, (int)($_POST['code_length'] ?? 8)));
        $mode = in_array($_POST['user_mode'] ?? '', ['sama','beda'], true) ? $_POST['user_mode'] : 'sama';
        $charset = in_array($_POST['charset'] ?? '', ['campur','angka','huruf'], true) ? $_POST['charset'] : 'campur';
        $server = trim((string)($_POST['server'] ?? 'all')) ?: 'all';
        $comment = trim((string)($_POST['comment'] ?? ''));
        $st = $db->prepare("SELECT * FROM profiles WHERE name=?"); $st->execute([$profileName]);
        $profile = $st->fetch();
        if (!$profile) { flash('Pilih profil dulu. Buat profil di menu Profil User.', 'err'); redirect('/app/voucher'); }
        if ($prefix !== '' && !preg_match('/^[A-Z0-9]{1,8}$/', $prefix)) {
            flash('Prefix hanya huruf dan angka, maksimal 8 karakter.', 'err'); redirect('/app/voucher');
        }
        if (!preg_match('/^[A-Za-z0-9_.\-]+$/', $server)) {
            flash('Nama server hotspot tidak valid.', 'err'); redirect('/app/voucher');
        }
        $quota = subscription_active($acc) && account_has_paid((int)$acc['id']) ? 50000 : 1000;
        $batchBase = $comment !== '' ? preg_replace('/[^A-Za-z0-9_.\- ]/', '', $comment) : date('YmdHis');
        $batch = trim((string)$batchBase) ?: date('YmdHis');
        $selling = (int)($profile['selling_price'] ?: $profile['price']);
        if (trim((string)($profile['lock_server'] ?? '')) !== '') $server = trim((string)$profile['lock_server']);
        $validityMinutes = (int)($profile['quota_minutes'] ?: $profile['validity_minutes'] ?: 1440);
        $jobId = 0;
        $db->exec('BEGIN IMMEDIATE');
        try {
            $existingCount = (int)$db->query("SELECT COUNT(*) c FROM vouchers")->fetch()['c'];
            if ($existingCount + $qty > $quota) {
                $db->exec('ROLLBACK');
                flash('Kuota voucher akun ini ' . number_format($quota, 0, ',', '.') . '.', 'err');
                redirect('/app/voucher');
            }
            $stBatch = $db->prepare("SELECT COUNT(*) c FROM vouchers WHERE batch=?");
            $stBatch->execute([$batch]);
            if ((int)$stBatch->fetch()['c'] > 0) $batch .= '-' . substr(bin2hex(random_bytes(3)), 0, 6);
            $stBatch->closeCursor();
            $existing = [];
            foreach ($db->query("SELECT username FROM vouchers UNION SELECT username FROM hotspot_users")->fetchAll() as $row) {
                $existing[strtolower($row['username'])] = true;
            }
            $items = [];
            $guard = 0;
            while (count($items) < $qty && $guard++ < $qty * 100 + 1000) {
                $username = $prefix . op_generate_code($length, $charset);
                if (isset($existing[strtolower($username)])) continue;
                $password = $mode === 'sama' ? $username : op_generate_code($length, $charset);
                $existing[strtolower($username)] = true;
                $items[] = [$username, $password];
            }
            if (count($items) < $qty) {
                $db->exec('ROLLBACK');
                flash('Kode unik tidak cukup. Naikkan panjang kode.', 'err');
                redirect('/app/voucher');
            }
            $ins = $db->prepare("INSERT INTO vouchers(code,username,password,profile,price,selling_price,validity,batch,
                comment,server,created_at,validity_minutes,limit_bytes,sync_status)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,'pending')");
            foreach ($items as [$username, $password]) {
                $ins->execute([$username, $username, encrypt_secret($password), $profile['name'],
                    (int)$profile['price'], $selling, $profile['validity'], $batch,
                    $comment !== '' ? $comment : 'voucher ' . $batch, $server, date('c'), $validityMinutes, (int)($profile['quota_bytes'] ?? 0)]);
            }
            $jobId = enqueue_sync_job($db, 'voucher_batch', ['batch' => $batch]);
            $db->exec('COMMIT');
        } catch (Throwable $ex) {
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $ex;
        }
        $sync = sync_voucher_batch($db, $batch);
        if (!empty($sync['ok']) && $jobId > 0) {
            $db->prepare("UPDATE sync_jobs SET status='done', finished_at=?, updated_at=? WHERE id=?")
                ->execute([date('c'), date('c'), $jobId]);
        }
        op_activity($db, 'voucher_generate', $qty . ' voucher batch ' . $batch);
        audit((int)$acc['id'], 'voucher_buat', "$qty voucher batch $batch");
        flash($qty . ' voucher dibuat. ' . $sync['message'], !empty($sync['ok']) ? 'ok' : 'err');
        redirect('/app/voucher/cetak?batch=' . urlencode($batch));
    }
    $profiles = $db->query("SELECT * FROM profiles ORDER BY price, name")->fetchAll();
    $options = '';
    foreach ($profiles as $p) {
        $options .= '<option value="' . e($p['name']) . '">' . e($p['name']) . ' · '
            . rupiah((int)($p['selling_price'] ?: $p['price'])) . ' · ' . e($p['validity']) . '</option>';
    }
    $q = trim((string)($_GET['q'] ?? ''));
    $profileFilter = trim((string)($_GET['profile'] ?? ''));
    $batchFilter = trim((string)($_GET['batch'] ?? ''));
    $statusFilter = trim((string)($_GET['status'] ?? ''));
    $page = max(1, (int)($_GET['page'] ?? 1)); $perPage = 25;
    $where = ['1=1']; $params = [];
    if ($q !== '') { $where[] = '(code LIKE ? OR username LIKE ? OR comment LIKE ?)'; array_push($params, "%$q%", "%$q%", "%$q%"); }
    if ($profileFilter !== '') { $where[] = 'profile=?'; $params[] = $profileFilter; }
    if ($batchFilter !== '') { $where[] = 'batch=?'; $params[] = $batchFilter; }
    if ($statusFilter !== '') { $where[] = 'status=?'; $params[] = $statusFilter; }
    $whereSql = implode(' AND ', $where);
    $st = $db->prepare("SELECT COUNT(*) c FROM vouchers WHERE $whereSql"); $st->execute($params);
    $total = (int)$st->fetch()['c']; $pages = max(1, (int)ceil($total / $perPage)); $page = min($page, $pages);
    $st = $db->prepare("SELECT * FROM vouchers WHERE $whereSql ORDER BY id DESC LIMIT ? OFFSET ?");
    foreach ($params as $i => $value) $st->bindValue($i + 1, $value);
    $st->bindValue(count($params) + 1, $perPage, PDO::PARAM_INT);
    $st->bindValue(count($params) + 2, ($page - 1) * $perPage, PDO::PARAM_INT);
    $st->execute();
    $rows = [];
    foreach ($st->fetchAll() as $v) {
        $rows[] = [
            '<input type="checkbox" name="ids[]" value="' . (int)$v['id'] . '" form="bulk-voucher">',
            '<strong>' . e($v['username']) . '</strong>', e($v['profile']), e($v['server'] ?: 'all'),
            e($v['batch']), rupiah((int)($v['selling_price'] ?: $v['price'])),
            op_badge($v['disabled'] ? 'disable' : $v['status'], $v['status'] === 'terjual' ? 'good' : 'warn'),
            op_badge($v['sync_status'] ?? 'pending', ($v['sync_status'] ?? '') === 'synced' ? 'good' : 'warn'),
            '<a class="btn ghost small" href="/app/voucher/cetak?batch=' . e(urlencode($v['batch'])) . '">Cetak</a>',
        ];
    }
    $profileOptions = ['' => 'Semua profil'];
    foreach ($profiles as $p) $profileOptions[$p['name']] = $p['name'];
    $body = '<h1>Generate Voucher</h1><p class="muted">Prefix, panjang kode, mode username password, server hotspot, comment batch, maksimal 5.000 sekali buat dengan satu koneksi router.</p>'
        . '<section class="card"><h2>Buat voucher</h2>'
        . ($options ? '<form method="post" class="form-grid">' . csrf_field()
            . '<div><label>Profil</label><select name="profile">' . $options . '</select></div>'
            . '<div><label>Jumlah</label><input name="qty" type="number" min="1" max="5000" value="20"></div>'
            . '<div><label>Prefix</label><input name="prefix" maxlength="8" placeholder="VC"></div>'
            . '<div><label>Panjang kode sesudah prefix</label><input name="code_length" type="number" min="4" max="16" value="6"></div>'
            . '<div><label>Mode user</label><select name="user_mode"><option value="sama">Username sama password</option>'
            . '<option value="beda">Username dan password beda</option></select></div>'
            . '<div><label>Karakter kode</label><select name="charset"><option value="campur">Huruf dan angka aman</option>'
            . '<option value="angka">Angka saja</option><option value="huruf">Huruf saja</option></select></div>'
            . '<div><label>Server hotspot</label><input name="server" value="all"></div>'
            . '<div><label>Comment atau nama batch</label><input name="comment" maxlength="80" placeholder="Batch pagi"></div>'
            . '<div class="form-actions"><button class="btn">Generate dan lihat cetak</button></div></form>'
            : '<p class="muted">Buat profil dulu di <a href="/app/profil">Profil User</a>.</p>')
        . '</section>'
        . '<section class="card"><h2>Voucher</h2>' . op_filter_form('/app/voucher', [
            'q' => ['label' => 'Cari kode atau comment', 'placeholder' => 'Ketik pencarian'],
            'profile' => ['label' => 'Profil', 'type' => 'select', 'options' => $profileOptions],
            'batch' => ['label' => 'Batch', 'placeholder' => 'Nama batch'],
            'status' => ['label' => 'Status', 'type' => 'select', 'options' => ['' => 'Semua', 'baru' => 'Baru', 'terjual' => 'Terjual']],
        ], ['q' => $q, 'profile' => $profileFilter, 'batch' => $batchFilter, 'status' => $statusFilter])
        . '<form id="bulk-voucher" method="post" class="row">' . csrf_field()
        . '<button class="btn small" name="action" value="terjual">Tandai terjual</button>'
        . '<button class="btn ghost small" name="action" value="disable">Nonaktifkan</button>'
        . '<button class="btn ghost small" name="action" value="enable">Aktifkan</button>'
        . '<button class="btn danger small" name="action" value="hapus" data-confirm="Hapus voucher terpilih?">Hapus</button></form>'
        . op_table(['Pilih','Username','Profil','Server','Batch','Harga jual','Status','Sync','Aksi'], $rows,
            'Belum ada voucher yang cocok.')
        . op_pagination('/app/voucher', ['q' => $q, 'profile' => $profileFilter, 'batch' => $batchFilter, 'status' => $statusFilter], $page, $pages)
        . '</section>';
    layout('Generate Voucher', $body, $acc, '/app/voucher');
}
function op_page_batches(array $acc, PDO $db): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $batch = (string)($_POST['batch'] ?? '');
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'terjual') {
            $db->prepare("UPDATE vouchers SET status='terjual', sold_at=COALESCE(sold_at,?) WHERE batch=?")
                ->execute([date('c'), $batch]);
            flash('Batch ' . $batch . ' ditandai terjual.');
        } elseif ($action === 'sync_retry') {
            if (!expensive_rate_allow('sinkron-voucher', (int)$acc['id'], 30, 3600, 90, 3600)) {
                flash('Sinkronisasi voucher sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
                redirect('/app/batch');
            }
            $jobId = enqueue_sync_job($db, 'voucher_batch', ['batch' => $batch]);
            $sync = sync_voucher_batch($db, $batch);
            if (!empty($sync['ok'])) {
                $db->prepare("UPDATE sync_jobs SET status='done', finished_at=?, updated_at=? WHERE id=?")
                    ->execute([date('c'), date('c'), $jobId]);
            }
            flash($sync['message'], !empty($sync['ok']) ? 'ok' : 'err');
        } elseif ($action === 'hapus') {
            // Hapus batch memakai satu koneksi RouterOS persisten, bukan satu koneksi per voucher.
            if (!expensive_rate_allow('hapus-batch', (int)$acc['id'], 5, 3600, 15, 3600)) {
                flash('Hapus batch sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
                redirect('/app/batch');
            }
            $st = $db->prepare("SELECT id, username FROM vouchers WHERE batch=?"); $st->execute([$batch]);
            $vouchers = $st->fetchAll();
            $router = op_router($db); $failed = 0;
            if ($router && ($router['mode'] ?? 'simulasi') !== 'simulasi') {
                $client = router_client($router);
                $conn = $client->connect();
                if (!$conn['ok']) {
                    $failed = count($vouchers);
                } else {
                    try {
                        foreach ($vouchers as $v) {
                            $r = $client->removeHotspotUser((string)$v['username']);
                            if (!$r['ok']) { $failed++; continue; }
                            $db->prepare("DELETE FROM vouchers WHERE id=?")->execute([(int)$v['id']]);
                        }
                    } catch (Throwable $ex) {
                        $failed++;
                    } finally {
                        $client->close();
                    }
                }
            } else {
                $db->prepare("DELETE FROM vouchers WHERE batch=?")->execute([$batch]);
            }
            flash($failed ? 'Batch ' . $batch . ' belum tuntas, ' . $failed . ' voucher gagal di router dan dipertahankan.'
                : 'Batch ' . $batch . ' dihapus.', $failed ? 'err' : 'ok');
        }
        op_activity($db, 'batch_' . $action, $batch);
        redirect('/app/batch');
    }
    $q = trim((string)($_GET['q'] ?? ''));
    $st = $db->prepare("SELECT batch, profile, server, COUNT(*) qty,
        SUM(CASE WHEN status='terjual' THEN 1 ELSE 0 END) sold,
        SUM(CASE WHEN sync_status='synced' THEN 1 ELSE 0 END) synced,
        SUM(CASE WHEN sync_status='simulasi' THEN 1 ELSE 0 END) simulated,
        SUM(COALESCE(NULLIF(selling_price,0),price)) value, MIN(created_at) created_at
        FROM vouchers WHERE batch LIKE ? GROUP BY batch, profile, server ORDER BY created_at DESC LIMIT 100");
    $st->execute(['%' . $q . '%']);
    $rows = [];
    foreach ($st->fetchAll() as $b) {
        $batchUrl = urlencode($b['batch']);
        $rows[] = ['<strong>' . e($b['batch']) . '</strong><br><span class="small muted">' . e(op_date($b['created_at'])) . '</span>',
            e($b['profile']), e($b['server'] ?: 'all'), (int)$b['qty'], (int)$b['sold'],
            (int)$b['synced'] + (int)$b['simulated'], rupiah((int)$b['value']),
            '<div class="row"><a class="btn small" href="/app/voucher/cetak?batch=' . e($batchUrl) . '">Cetak</a>'
            . '<a class="btn ghost small" href="/app/voucher/cetak?batch=' . e($batchUrl) . '&mode=qr">QR</a>'
            . '<a class="btn ghost small" href="/app/voucher/cetak?batch=' . e($batchUrl) . '&mode=thermal">Thermal</a>'
            . '<form method="post">' . csrf_field() . '<input type="hidden" name="batch" value="' . e($b['batch']) . '">'
            . '<button class="btn ghost small" name="action" value="terjual">Terjual</button> '
            . '<button class="btn ghost small" name="action" value="sync_retry">Sinkron ulang</button> '
            . '<button class="btn danger small" name="action" value="hapus" data-confirm="Hapus batch ini?">Hapus</button>'
            . '</form></div>'];
    }
    $body = '<h1>Batch Voucher</h1><p class="muted">Cetak ulang per batch, mode QR, thermal, tandai terjual, dan sync ulang.</p>'
        . '<section class="card">' . op_filter_form('/app/batch', [
            'q' => ['label' => 'Cari batch', 'placeholder' => 'Nama batch'],
        ], ['q' => $q])
        . op_table(['Batch','Profil','Server','Jumlah','Terjual','Sync','Nilai','Aksi'], $rows,
            'Belum ada batch voucher.') . '</section>';
    layout('Batch Voucher', $body, $acc, '/app/batch');
}
function op_template_settings(PDO $db, array $acc): array {
    return [
        'title' => setting_get($db, 'template_title', 'Voucher Internet'),
        'footer' => setting_get($db, 'template_footer', 'Simpan kode ini, jangan dibagikan.'),
        'accent' => setting_get($db, 'template_accent', '#0b7ea4'),
        'show_qr' => setting_get($db, 'template_show_qr', '1') === '1',
        'show_password' => setting_get($db, 'template_show_password', '1') === '1',
        'logo' => setting_get($db, 'brand_logo', ''),
    ];
}
function op_qr_html(string $payload, int $size = 150): string {
    if (function_exists('qr_svg')) {
        try {
            return qr_svg($payload, $size);
        } catch (Throwable $ex) {
            return '<div class="qr-fallback" style="width:' . $size . 'px;height:' . $size . 'px">QR</div>';
        }
    }
    return '<div class="qr-fallback" style="width:' . $size . 'px;height:' . $size . 'px">QR</div>';
}
function op_render_print_voucher(array $v, array $brand, array $template, string $mode, string $dnsName): string {
    $username = (string)$v['username'];
    $password = is_encrypted_secret((string)$v['password'])
        ? decrypt_secret((string)$v['password']) : (string)$v['password'];
    $loginUrl = 'http://' . $dnsName . '/login?username=' . rawurlencode($username)
        . '&password=' . rawurlencode($password);
    $accent = preg_match('/^#[0-9A-Fa-f]{6}$/', $template['accent']) ? $template['accent'] : '#0b7ea4';
    $logo = $template['logo'] !== ''
        ? '<img class="voucher-logo" src="' . e($template['logo']) . '" alt="">' : '';
    if ($mode === 'thermal') {
        return '<article class="thermal-voucher">' . $logo
            . '<strong>' . e($brand['name']) . '</strong><span>' . e($template['title']) . '</span>'
            . op_qr_html($loginUrl, 150)
            . '<div class="thermal-code">' . e($username) . '</div>'
            . ($template['show_password'] ? '<div>Password: <strong>' . e($password) . '</strong></div>' : '')
            . '<div>' . e($v['profile']) . ' · ' . e($v['validity']) . '</div>'
            . '<div class="thermal-price">' . rupiah((int)($v['selling_price'] ?: $v['price'])) . '</div>'
            . '<small>' . e($template['footer']) . '<br>' . e($brand['phone']) . '</small></article>';
    }
    if ($mode === 'qr' || $mode === 'small') {
        return '<article class="qr-voucher' . ($mode === 'small' ? ' small' : '') . '" style="--voucher-accent:' . e($accent) . '">'
            . '<header>' . $logo . '<div><strong>' . e($brand['name']) . '</strong><span>' . e($template['title']) . '</span></div>'
            . '<b>' . rupiah((int)($v['selling_price'] ?: $v['price'])) . '</b></header>'
            . '<div class="qr-voucher-body">' . op_qr_html($loginUrl, $mode === 'small' ? 104 : 150)
            . '<div><span>Username</span><strong>' . e($username) . '</strong>'
            . ($template['show_password'] ? '<span>Password</span><strong>' . e($password) . '</strong>' : '')
            . '<span>Paket</span><strong>' . e($v['profile']) . ' · ' . e($v['validity']) . '</strong></div></div>'
            . '<footer>' . e($template['footer']) . ' ' . e($brand['phone']) . '</footer></article>';
    }
    if ($template['show_qr']) {
        return '<article class="qr-voucher" style="--voucher-accent:' . e($accent) . '">'
            . '<header>' . $logo . '<div><strong>' . e($brand['name']) . '</strong><span>' . e($template['title']) . '</span></div>'
            . '<b>' . rupiah((int)($v['selling_price'] ?: $v['price'])) . '</b></header>'
            . '<div class="qr-voucher-body">' . op_qr_html($loginUrl, 132)
            . '<div><span>Username</span><strong>' . e($username) . '</strong>'
            . ($template['show_password'] ? '<span>Password</span><strong>' . e($password) . '</strong>' : '')
            . '<span>Paket</span><strong>' . e($v['profile']) . ' · ' . e($v['validity']) . '</strong></div></div>'
            . '<footer>' . e($template['footer']) . ' ' . e($brand['phone']) . '</footer></article>';
    }
    $v['password'] = $password;
    $v['price'] = (int)($v['selling_price'] ?: $v['price']);
    return function_exists('render_voucher')
        ? render_voucher(setting_get($GLOBALS['op_db'] ?? new PDO('sqlite::memory:'), 'voucher_theme', 'klasik-rapi'), $v, $brand)
        : '<article class="card"><strong>' . e($username) . '</strong></article>';
}
function op_page_print(array $acc, PDO $db): void {
    // Cetak batch bisa merender ribuan QR sekaligus.
    if (!expensive_rate_allow('cetak-batch', (int)$acc['id'], 120, 3600, 240, 3600)) {
        http_response_code(429);
        layout('Dibatasi', '<section class="card"><h1>Cetak sedang dibatasi</h1>'
            . '<p class="muted">Tunggu sebentar lalu coba lagi.</p></section>', $acc, '/app/batch');
        return;
    }
    $batch = (string)($_GET['batch'] ?? '');
    $mode = in_array($_GET['mode'] ?? '', ['default','qr','small','thermal'], true) ? $_GET['mode'] : 'default';
    $perPage = 200;
    $page = max(1, (int)($_GET['page'] ?? 1));
    $stCount = $db->prepare("SELECT COUNT(*) c FROM vouchers WHERE batch=?");
    $stCount->execute([$batch]);
    $total = (int)$stCount->fetch()['c'];
    $stCount->closeCursor();
    if ($total === 0) {
        http_response_code(404);
        layout('Tidak ditemukan', '<section class="card"><h1>Batch tidak ditemukan</h1></section>', $acc, '/app/batch');
        return;
    }
    $pages = max(1, (int)ceil($total / $perPage));
    $page = min($page, $pages);
    $st = $db->prepare("SELECT * FROM vouchers WHERE batch=? ORDER BY id LIMIT ? OFFSET ?");
    $st->bindValue(1, $batch);
    $st->bindValue(2, $perPage, PDO::PARAM_INT);
    $st->bindValue(3, ($page - 1) * $perPage, PDO::PARAM_INT);
    $st->execute();
    $vouchers = $st->fetchAll();
    $GLOBALS['op_db'] = $db;
    $brand = brand_for($acc, $db);
    $template = op_template_settings($db, $acc);
    $router = op_router($db);
    $dnsName = $router['dns_name'] ?? 'hotspot.local';
    $cards = '';
    foreach ($vouchers as $v) $cards .= op_render_print_voucher($v, $brand, $template, $mode, $dnsName);
    $batchUrl = urlencode($batch);
    $pageInfo = $pages > 1 ? ' (halaman ' . $page . ' dari ' . $pages . ', tampil ' . count($vouchers) . ' dari ' . $total . ')' : '';
    $pager = $pages > 1 ? '<div class="no-print">' . op_pagination('/app/voucher/cetak', ['batch' => $batch, 'mode' => $mode], $page, $pages) . '</div>' : '';
    $body = '<div class="no-print page-head"><div><h1>Cetak voucher</h1><p class="muted">'
        . $total . ' voucher' . $pageInfo . ', mode ' . e($mode) . '. QR membuka login hotspot dengan username dan password.</p></div>'
        . '<div class="row"><a class="btn ghost" href="/app/voucher/cetak?batch=' . e($batchUrl) . '&mode=default">Default</a>'
        . '<a class="btn ghost" href="/app/voucher/cetak?batch=' . e($batchUrl) . '&mode=qr">QR</a>'
        . '<a class="btn ghost" href="/app/voucher/cetak?batch=' . e($batchUrl) . '&mode=small">Small</a>'
        . '<a class="btn ghost" href="/app/voucher/cetak?batch=' . e($batchUrl) . '&mode=thermal">Thermal 58mm</a>'
        . '<a class="btn ghost" href="/app/tema-voucher">Editor template</a>'
        . '<button class="btn" id="print-vouchers" type="button">Cetak sekarang</button></div></div>'
        . $pager
        . '<div class="print-grid mode-' . e($mode) . '">' . $cards . '</div>'
        . $pager;
    layout('Cetak Voucher', $body, $acc, '/app/batch');
}
function op_page_template(array $acc, PDO $db): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $action = (string)($_POST['action'] ?? 'simpan');
        if ($action === 'reset') {
            foreach (['template_title','template_footer','template_accent','template_show_qr','template_show_password','brand_logo'] as $key) {
                setting_set($db, $key, '');
            }
            setting_set($db, 'template_title', 'Voucher Internet');
            setting_set($db, 'template_footer', 'Simpan kode ini, jangan dibagikan.');
            setting_set($db, 'template_accent', '#0b7ea4');
            setting_set($db, 'template_show_qr', '1');
            setting_set($db, 'template_show_password', '1');
            flash('Template voucher direset.');
            redirect('/app/tema-voucher');
        }
        $slug = (string)($_POST['theme'] ?? setting_get($db, 'voucher_theme', 'klasik-rapi'));
        $valid = function_exists('voucher_themes') ? array_column(voucher_themes(), 'slug') : [];
        if (in_array($slug, $valid, true)) setting_set($db, 'voucher_theme', $slug);
        setting_set($db, 'brand_name', mb_substr(trim((string)($_POST['brand_name'] ?? $acc['business'])), 0, 60));
        setting_set($db, 'brand_phone', mb_substr(trim((string)($_POST['brand_phone'] ?? '')), 0, 30));
        setting_set($db, 'template_title', mb_substr(trim((string)($_POST['template_title'] ?? 'Voucher Internet')), 0, 80));
        setting_set($db, 'template_footer', mb_substr(trim((string)($_POST['template_footer'] ?? '')), 0, 140));
        $accent = (string)($_POST['template_accent'] ?? '#0b7ea4');
        setting_set($db, 'template_accent', preg_match('/^#[0-9A-Fa-f]{6}$/', $accent) ? $accent : '#0b7ea4');
        setting_set($db, 'template_show_qr', isset($_POST['template_show_qr']) ? '1' : '0');
        setting_set($db, 'template_show_password', isset($_POST['template_show_password']) ? '1' : '0');
        if (!empty($_FILES['logo']['tmp_name']) && ($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            if (!expensive_rate_allow('unggah-logo', (int)$acc['id'], 20, 3600, 60, 3600)) {
                flash('Unggah logo sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
                redirect('/app/tema-voucher');
            }
            $size = (int)($_FILES['logo']['size'] ?? 0);
            $mime = mime_content_type($_FILES['logo']['tmp_name']) ?: '';
            if ($size > 300000 || !in_array($mime, ['image/png','image/jpeg','image/webp'], true)) {
                flash('Logo harus PNG, JPG, atau WebP maksimal 300 KB.', 'err');
                redirect('/app/tema-voucher');
            }
            $data = file_get_contents($_FILES['logo']['tmp_name']);
            setting_set($db, 'brand_logo', 'data:' . $mime . ';base64,' . base64_encode($data));
        }
        if (isset($_POST['remove_logo'])) setting_set($db, 'brand_logo', '');
        op_activity($db, 'template_voucher_edit', $slug);
        flash('Template voucher disimpan.');
        redirect('/app/tema-voucher');
    }
    $current = setting_get($db, 'voucher_theme', 'klasik-rapi');
    $brand = brand_for($acc, $db);
    $template = op_template_settings($db, $acc);
    $sample = ['code' => 'VCAB3K9X', 'username' => 'VCAB3K9X', 'password' => 'VCAB3K9X',
        'profile' => 'Harian', 'price' => 5000, 'selling_price' => 5000, 'validity' => '1 hari'];
    $GLOBALS['op_db'] = $db;
    $previewDefault = op_render_print_voucher($sample, $brand, $template, 'default', 'hotspot.local');
    $previewThermal = op_render_print_voucher($sample, $brand, $template, 'thermal', 'hotspot.local');
    $themeOptions = '';
    if (function_exists('voucher_themes')) {
        foreach (voucher_themes() as $theme) {
            $themeOptions .= '<option value="' . e($theme['slug']) . '"' . ($theme['slug'] === $current ? ' selected' : '')
                . '>' . e($theme['nama']) . '</option>';
        }
    }
    $body = '<h1>Tema Voucher dan Template Editor</h1><p class="muted">Atur judul, footer, warna, QR, password, logo, lalu pratinjau sebelum cetak.</p>'
        . '<section class="card"><h2>Editor template</h2><form method="post" enctype="multipart/form-data" class="form-grid">' . csrf_field()
        . '<div><label>Tema dasar</label><select name="theme">' . $themeOptions . '</select></div>'
        . '<div><label>Nama usaha</label><input name="brand_name" maxlength="60" value="' . e($brand['name']) . '"></div>'
        . '<div><label>Nomor kontak</label><input name="brand_phone" maxlength="30" value="' . e($brand['phone']) . '"></div>'
        . '<div><label>Judul voucher</label><input name="template_title" maxlength="80" value="' . e($template['title']) . '"></div>'
        . '<div><label>Footer voucher</label><input name="template_footer" maxlength="140" value="' . e($template['footer']) . '"></div>'
        . '<div><label>Warna aksen</label><input name="template_accent" type="color" value="' . e($template['accent']) . '"></div>'
        . '<div><label>Upload logo PNG JPG WebP maksimal 300 KB</label><input name="logo" type="file" accept="image/png,image/jpeg,image/webp"></div>'
        . '<label class="check"><input type="checkbox" name="template_show_qr" value="1"' . ($template['show_qr'] ? ' checked' : '') . '> Tampilkan QR login</label>'
        . '<label class="check"><input type="checkbox" name="template_show_password" value="1"' . ($template['show_password'] ? ' checked' : '') . '> Tampilkan password</label>'
        . ($template['logo'] !== '' ? '<label class="check"><input type="checkbox" name="remove_logo" value="1"> Hapus logo</label>' : '')
        . '<div class="form-actions"><button class="btn">Simpan template</button> '
        . '<button class="btn ghost" name="action" value="reset">Reset template</button></div></form></section>'
        . '<div class="split"><section class="card"><h2>Pratinjau QR</h2><div class="preview">' . $previewDefault . '</div></section>'
        . '<section class="card"><h2>Pratinjau thermal 58mm</h2><div class="preview thermal-preview">' . $previewThermal . '</div></section></div>';
    layout('Tema Voucher', $body, $acc, '/app/tema-voucher');
}

function op_report_rows(PDO $db, array $filters): array {
    $where = ["status='terjual'"]; $params = [];
    if (!empty($filters['from'])) { $where[] = 'substr(sold_at,1,10)>=?'; $params[] = $filters['from']; }
    if (!empty($filters['to'])) { $where[] = 'substr(sold_at,1,10)<=?'; $params[] = $filters['to']; }
    if (!empty($filters['profile'])) { $where[] = 'profile=?'; $params[] = $filters['profile']; }
    if (!empty($filters['batch'])) { $where[] = 'batch=?'; $params[] = $filters['batch']; }
    if (!empty($filters['server'])) { $where[] = 'server=?'; $params[] = $filters['server']; }
    $st = $db->prepare("SELECT substr(sold_at,1,10) tanggal, sold_at, username, profile, batch, server,
        price, COALESCE(NULLIF(selling_price,0),price) selling_price
        FROM vouchers WHERE " . implode(' AND ', $where) . " ORDER BY sold_at, id");
    $st->execute($params);
    return $st->fetchAll();
}
function op_zip_store(array $files): string {
    $out = ''; $central = ''; $offset = 0;
    foreach ($files as $name => $content) {
        $crc = crc32($content); $size = strlen($content);
        $header = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, $size, $size, strlen($name), 0)
            . $name . $content;
        $out .= $header;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0, $crc, $size, $size,
            strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        $offset += strlen($header);
    }
    $out .= $central;
    $out .= pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($central), $offset, 0);
    return $out;
}
function op_xlsx(array $rows): string {
    $xmlRows = '';
    $all = array_merge([['Tanggal','Waktu','Username','Profil','Batch','Server','Harga modal','Harga jual']], $rows);
    foreach ($all as $r => $row) {
        $xmlRows .= '<row r="' . ($r + 1) . '">';
        foreach ($row as $c => $value) {
            $col = chr(65 + $c) . ($r + 1);
            if (is_numeric($value) && $r > 0 && $c >= 6) {
                $xmlRows .= '<c r="' . $col . '"><v>' . (int)$value . '</v></c>';
            } else {
                $xmlRows .= '<c r="' . $col . '" t="inlineStr"><is><t>' . e($value) . '</t></is></c>';
            }
        }
        $xmlRows .= '</row>';
    }
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
        . $xmlRows . '</sheetData></worksheet>';
    return op_zip_store([
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Laporan Penjualan" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
        'xl/worksheets/sheet1.xml' => $sheet,
    ]);
}
function op_page_report(array $acc, PDO $db, bool $export = false): void {
    $filters = [
        'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-01'),
        'to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-d'),
        'profile' => trim((string)($_GET['profile'] ?? '')),
        'batch' => trim((string)($_GET['batch'] ?? '')),
        'server' => trim((string)($_GET['server'] ?? '')),
    ];
    if ($export && !expensive_rate_allow('export-laporan', (int)$acc['id'], 20, 3600, 60, 3600)) {
        http_response_code(429);
        exit('Export laporan sedang dibatasi. Tunggu sebentar lalu coba lagi.');
    }
    $rowsData = op_report_rows($db, $filters);
    if ($export) {
        $format = ($_GET['format'] ?? 'csv') === 'xlsx' ? 'xlsx' : 'csv';
        $rows = [];
        foreach ($rowsData as $r) {
            $rows[] = [$r['tanggal'], op_date($r['sold_at']), $r['username'], $r['profile'], $r['batch'],
                $r['server'], (int)$r['price'], (int)$r['selling_price']];
        }
        if ($format === 'xlsx') {
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="laporan-penjualan.xlsx"');
            echo op_xlsx($rows);
        } else {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="laporan-penjualan.csv"');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Tanggal','Waktu','Username','Profil','Batch','Server','Harga modal','Harga jual']);
            foreach ($rows as $row) {
                $row = array_map(static function ($cell) {
                    $cell = (string)$cell;
                    return preg_match('/^[=+\-@\t\r]/', $cell) ? "'" . $cell : $cell;
                }, $row);
                fputcsv($out, $row);
            }
            fclose($out);
        }
        exit;
    }
    $total = 0; $cost = 0; $byProfile = []; $byDay = [];
    foreach ($rowsData as $r) {
        $total += (int)$r['selling_price']; $cost += (int)$r['price'];
        $byProfile[$r['profile']] = ($byProfile[$r['profile']] ?? ['qty' => 0, 'total' => 0]);
        $byProfile[$r['profile']]['qty']++; $byProfile[$r['profile']]['total'] += (int)$r['selling_price'];
        $byDay[$r['tanggal']] = ($byDay[$r['tanggal']] ?? ['qty' => 0, 'total' => 0]);
        $byDay[$r['tanggal']]['qty']++; $byDay[$r['tanggal']]['total'] += (int)$r['selling_price'];
    }
    $profileOptions = ['' => 'Semua profil'];
    foreach ($db->query("SELECT name FROM profiles ORDER BY name")->fetchAll() as $p) $profileOptions[$p['name']] = $p['name'];
    $query = http_build_query($filters);
    $rows = [];
    foreach (array_slice(array_reverse($rowsData), 0, 100) as $r) {
        $rows[] = [e(op_date($r['sold_at'])), '<strong>' . e($r['username']) . '</strong>', e($r['profile']),
            e($r['batch']), e($r['server']), rupiah((int)$r['price']), rupiah((int)$r['selling_price'])];
    }
    $profileRows = [];
    foreach ($byProfile as $name => $data) $profileRows[] = [e($name), $data['qty'], rupiah($data['total'])];
    $dayRows = [];
    foreach (array_reverse($byDay, true) as $day => $data) $dayRows[] = [e($day), $data['qty'], rupiah($data['total'])];
    $body = '<div class="page-head"><div><h1>Laporan Penjualan</h1><p class="muted">Filter tanggal, profil, batch, server, export CSV dan XLSX.</p></div>'
        . '<div class="row"><a class="btn ghost" href="/app/laporan/export?format=csv&' . e($query) . '">Unduh CSV</a>'
        . '<a class="btn" href="/app/laporan/export?format=xlsx&' . e($query) . '">Unduh XLSX</a></div></div>'
        . op_cards([
            [rupiah($total), 'Pendapatan', count($rowsData) . ' voucher terjual'],
            [rupiah($cost), 'Harga modal', 'Nilai modal voucher'],
            [rupiah($total - $cost), 'Selisih', 'Pendapatan dikurangi modal'],
            [count($byProfile), 'Profil terjual', 'Dalam filter'],
        ])
        . '<section class="card">' . op_filter_form('/app/laporan', [
            'from' => ['label' => 'Dari tanggal', 'type' => 'date'],
            'to' => ['label' => 'Sampai tanggal', 'type' => 'date'],
            'profile' => ['label' => 'Profil', 'type' => 'select', 'options' => $profileOptions],
            'batch' => ['label' => 'Batch', 'placeholder' => 'Nama batch'],
            'server' => ['label' => 'Server', 'placeholder' => 'hotspot'],
        ], $filters) . '</section>'
        . '<div class="split"><section class="card"><h2>Per profil</h2>'
        . op_table(['Profil','Terjual','Pendapatan'], $profileRows, 'Belum ada penjualan.') . '</section>'
        . '<section class="card"><h2>Per hari</h2>'
        . op_table(['Tanggal','Terjual','Pendapatan'], $dayRows, 'Belum ada penjualan.') . '</section></div>'
        . '<section class="card"><h2>Rincian penjualan</h2>'
        . op_table(['Waktu','Username','Profil','Batch','Server','Modal','Harga jual'], $rows,
            'Belum ada penjualan pada filter ini.') . '</section>';
    layout('Laporan Penjualan', $body, $acc, '/app/laporan');
}
function op_page_logs(array $acc, PDO $db, string $kind): void {
    $q = trim((string)($_GET['q'] ?? ''));
    if ($kind === 'hotspot') {
        $snapshot = op_snapshot($db, isset($_GET['refresh']));
        $rows = [];
        foreach ($snapshot['logs'] ?? [] as $log) {
            if ($q !== '' && stripos(json_encode($log), $q) === false) continue;
            $rows[] = [e($log['time'] ?? '-'), e($log['topics'] ?? '-'), e($log['message'] ?? '-')];
        }
        $body = '<div class="page-head"><div><h1>Log Hotspot</h1><p class="muted">Log dari router atau simulasi operator.</p></div>'
            . '<a class="btn ghost" href="/app/log-hotspot?refresh=1">Muat ulang</a></div>'
            . '<section class="card">' . op_filter_form('/app/log-hotspot', [
                'q' => ['label' => 'Cari log', 'placeholder' => 'Username, IP, pesan'],
            ], ['q' => $q])
            . op_table(['Waktu','Topik','Pesan'], $rows, 'Belum ada log hotspot yang cocok.') . '</section>';
        layout('Log Hotspot', $body, $acc, '/app/log-hotspot');
        return;
    }
    $st = $db->prepare("SELECT * FROM activity_log WHERE action LIKE ? OR detail LIKE ? ORDER BY id DESC LIMIT 200");
    $st->execute(['%' . $q . '%', '%' . $q . '%']);
    $rows = [];
    foreach ($st->fetchAll() as $log) $rows[] = [e(op_date($log['at'])), '<strong>' . e($log['action']) . '</strong>', e($log['detail'])];
    $body = '<h1>Log Aktivitas</h1><p class="muted">Aktivitas operator di aplikasi, tanpa kata sandi dan secret.</p>'
        . '<section class="card">' . op_filter_form('/app/log-aktivitas', [
            'q' => ['label' => 'Cari aktivitas', 'placeholder' => 'Aksi atau detail'],
        ], ['q' => $q])
        . op_table(['Waktu','Aksi','Detail'], $rows, 'Belum ada aktivitas yang cocok.') . '</section>';
    layout('Log Aktivitas', $body, $acc, '/app/log-aktivitas');
}
function op_router_form(?array $router = null): string {
    $router = $router ?: ['name' => '', 'host' => '', 'api_port' => 8728, 'username' => '', 'mode' => 'simulasi',
        'hotspot_name' => 'hotspot', 'dns_name' => 'hotspot.local', 'auto_refresh' => 30];
    $modes = ['simulasi' => 'Simulasi, untuk mencoba', 'nyata' => 'Router nyata lewat API',
        'nyata-ssl' => 'Router nyata lewat API SSL', 'vpn' => 'Router lewat VPN Vandiza'];
    $options = '';
    foreach ($modes as $value => $label) {
        $options .= '<option value="' . $value . '"' . (($router['mode'] ?? '') === $value ? ' selected' : '') . '>' . $label . '</option>';
    }
    return '<form method="post" class="form-grid">' . csrf_field()
        . (isset($router['id']) ? '<input type="hidden" name="id" value="' . (int)$router['id'] . '">' : '')
        . '<div><label>Nama router</label><input name="name" required maxlength="60" value="' . e($router['name']) . '"></div>'
        . '<div><label>Alamat IP atau domain</label><input name="host" maxlength="120" value="' . e($router['host']) . '">'
        . '<span class="small muted">Router lewat VPN Vandiza: kosongkan atau isi alamat VPN router Anda, '
        . 'alamatnya diambil otomatis dari alokasi Anda. Tanpa VPN: alamat publik router.</span></div>'
        . '<div><label>Port API</label><input name="api_port" type="number" min="1" max="65535" value="' . (int)$router['api_port'] . '"></div>'
        . '<div><label>Username API</label><input name="username" required maxlength="60" value="' . e($router['username']) . '"></div>'
        . '<div><label>Kata sandi API' . (isset($router['id']) ? ', kosongkan bila tetap' : '') . '</label>'
        . '<input name="password" type="password" ' . (isset($router['id']) ? '' : 'required') . '></div>'
        . '<div><label>Mode</label><select name="mode">' . $options . '</select></div>'
        . '<div><label>Hotspot name</label><input name="hotspot_name" value="' . e($router['hotspot_name'] ?? 'hotspot') . '"></div>'
        . '<div><label>DNS name login</label><input name="dns_name" value="' . e($router['dns_name'] ?? 'hotspot.local') . '"></div>'
        . '<div><label>Auto refresh detik</label><input name="auto_refresh" type="number" min="0" max="3600" value="' . (int)($router['auto_refresh'] ?? 30) . '"></div>'
        . '<div class="form-actions"><button class="btn" name="action" value="' . (isset($router['id']) ? 'edit' : 'tambah') . '">'
            . (isset($router['id']) ? 'Simpan perubahan router' : 'Simpan router') . '</button></div></form>';
}
function op_page_router(array $acc, PDO $db): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $action = (string)($_POST['action'] ?? 'tambah');
        if (in_array($action, ['uji','hapus'], true)) {
            $id = (int)($_POST['id'] ?? 0);
            $st = $db->prepare("SELECT * FROM routers WHERE id=?"); $st->execute([$id]);
            $router = $st->fetch();
            if (!$router) { flash('Router tidak ditemukan.', 'err'); redirect('/app/router'); }
            if ($action === 'hapus') {
                if (!hash_equals((string)$router['name'],
                        trim((string)($_POST['confirm_name'] ?? '')))) {
                    flash('Nama router yang diketik tidak sama persis. Router belum dihapus.', 'err');
                    redirect('/app/router');
                }
                $revokeVpn = ($_POST['revoke_vpn'] ?? '') === '1';
                $vpnPending = false;
                if ($revokeVpn) {
                    // Jalur hapus router tidak boleh menjadi jalan
                    // pintas melewati batas cabut VPN pada menu VPN
                    // Remote.
                    if (!expensive_rate_allow('vpn-cabut', (int)$acc['id'], 10, 3600, 30, 3600)) {
                        flash('Router belum dihapus. Aksi cabut VPN sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
                        redirect('/app/router');
                    }
                    try {
                        vpn_revoke($acc, 'router');
                        vpn_revoke($acc, 'owner');
                    } catch (Throwable $ex) {
                        error_log('hapus router cabut vpn: ' . $ex->getMessage());
                        $allocation = vpn_allocation((int)$acc['id']);
                        $revokedInSystem = vpn_peer((int)$acc['id'], 'router') === null
                            && vpn_peer((int)$acc['id'], 'owner') === null
                            && (!$allocation || $allocation['status'] === 'revoked');
                        if (!$revokedInSystem) {
                            flash('Router belum dihapus. VPN belum bisa dicabut: '
                                . vpn_friendly_error_message($ex), 'err');
                            redirect('/app/router');
                        }
                        // Peer sudah revoked di database dan job
                        // rekonsiliasi menunggu agent. Hapus router
                        // boleh lanjut, tetapi jangan klaim sesi hub
                        // sudah diputus sebelum agent mengonfirmasi.
                        $vpnPending = true;
                    }
                }
                $db->prepare("DELETE FROM routers WHERE id=?")->execute([$id]);
                // Router pengganti belum tentu berisi data lama, jadi
                // status synced lama tidak boleh dipercaya lagi.
                $db->exec("UPDATE profiles SET sync_status='pending'");
                $db->exec("UPDATE hotspot_users SET sync_status='pending'");
                $db->exec("UPDATE vouchers SET sync_status='pending' WHERE sync_status IN ('synced','simulasi')");
                setting_set($db, 'operator_snapshot_' . $id, '');
                op_activity($db, 'router_hapus', $router['name']
                    . ($revokeVpn
                        ? ($vpnPending
                            ? ' VPN dicabut di sistem, penerapan hub menunggu agent'
                            : ' VPN router dan owner dicabut')
                        : ' VPN tidak dicabut'));
                flash('Router ' . $router['name'] . ' dihapus dari akun Anda.'
                    . ($revokeVpn
                        ? ($vpnPending
                            ? ' VPN sudah dicabut di sistem, penerapan ke hub menunggu agent pulih.'
                            : ' VPN router dan owner sudah dicabut.')
                        : ' Profil, voucher, dan user hotspot tetap ada. VPN tidak ikut dicabut.'));
            } else {
                if (($router['mode'] ?? 'simulasi') !== 'simulasi' && !account_email_verified($acc)) {
                    flash('Verifikasi email Anda dulu sebelum menguji router nyata.', 'err');
                    redirect('/verifikasi-email');
                }
                if (!expensive_rate_allow('uji-router', (int)$acc['id'], 10, 900, 30, 900)) {
                    flash('Uji koneksi router dibatasi. Tunggu 15 menit.', 'err'); redirect('/app/router');
                }
                $result = router_action($router, 'test', []);
                $info = $result['info'] ?? [];
                $db->prepare("UPDATE routers SET last_status=?, routeros_version=?, identity=?, last_seen_at=? WHERE id=?")
                    ->execute([$result['message'] . (!empty($info['version']) ? ' RouterOS ' . $info['version'] . '.' : ''),
                        $info['version'] ?? $router['routeros_version'], $info['name'] ?? $router['identity'],
                        $result['ok'] ? date('c') : $router['last_seen_at'], $id]);
                op_activity($db, 'router_uji', $router['name'] . ' ' . $result['message']);
                flash($result['message'], $result['ok'] ? 'ok' : 'err');
            }
            redirect('/app/router');
        }
        if (!expensive_rate_allow('simpan-router', (int)$acc['id'], 20, 3600, 60, 3600)) {
            flash('Simpan router sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
            redirect('/app/router');
        }
        $name = trim((string)($_POST['name'] ?? ''));
        $host = trim((string)($_POST['host'] ?? ''));
        $port = max(1, min(65535, (int)($_POST['api_port'] ?? 8728)));
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $mode = in_array($_POST['mode'] ?? '', ['nyata','nyata-ssl','vpn','simulasi'], true) ? $_POST['mode'] : 'simulasi';
        $hotspotName = trim((string)($_POST['hotspot_name'] ?? 'hotspot')) ?: 'hotspot';
        $dnsName = trim((string)($_POST['dns_name'] ?? 'hotspot.local')) ?: 'hotspot.local';
        $autoRefresh = max(0, min(3600, (int)($_POST['auto_refresh'] ?? 30)));
        $decision = vpn_router_host_decision(vpn_allocation((int)$acc['id']), $host, $mode);
        if (!$decision['ok']) {
            flash($decision['message'], 'err');
            redirect(str_contains($decision['message'], 'VPN Remote') ? '/app/remote' : '/app/router');
        }
        $mode = $decision['mode']; $host = $decision['host'];
        if ($decision['api_port'] !== null) $port = $decision['api_port'];
        if ($mode !== 'simulasi' && !account_email_verified($acc)) {
            flash('Verifikasi email Anda dulu sebelum menambah router nyata atau VPN.', 'err');
            redirect('/verifikasi-email');
        }
        if ($name === '' || $host === '' || $username === ''
            || !preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $hotspotName)
            || !preg_match('/^[A-Za-z0-9.\-]{1,100}$/', $dnsName)) {
            flash('Periksa isian router, hotspot name, dan DNS name (maksimal 100 karakter).', 'err'); redirect('/app/router');
        }
        if (!in_array($mode, ['simulasi','vpn'], true)
            && (!preg_match('/^[A-Za-z0-9.\-]+$/', $host) || !host_is_public($host))) {
            flash('Alamat router tanpa VPN harus alamat publik yang valid. '
                . 'Router di belakang NAT pakai mode Router lewat VPN Vandiza.', 'err'); redirect('/app/router');
        }
        if ($action === 'edit') {
            $id = (int)($_POST['id'] ?? 0);
            $st = $db->prepare("SELECT * FROM routers WHERE id=?"); $st->execute([$id]);
            $old = $st->fetch();
            if (!$old) { flash('Router tidak ditemukan.', 'err'); redirect('/app/router'); }
            $db->prepare("UPDATE routers SET name=?, host=?, api_port=?, username=?, pass_enc=?, mode=?,
                hotspot_name=?, dns_name=?, auto_refresh=? WHERE id=?")
                ->execute([$name, $host, $port, $username,
                    $password !== '' ? encrypt_secret($password) : $old['pass_enc'], $mode,
                    $hotspotName, $dnsName, $autoRefresh, $id]);
            setting_set($db, 'operator_snapshot_' . $id, '');
            op_activity($db, 'router_edit', $name);
            flash('Router ' . $name . ' diperbarui.');
        } else {
            if ($password === '') { flash('Kata sandi API wajib diisi.', 'err'); redirect('/app/router'); }
            if ((int)$db->query("SELECT COUNT(*) c FROM routers")->fetch()['c'] >= 1) {
                flash('Paket Anda mencakup satu router. Edit router yang ada atau hapus dulu.', 'err');
                redirect('/app/router');
            }
            $db->prepare("INSERT INTO routers(name,host,api_port,username,pass_enc,mode,hotspot_name,dns_name,auto_refresh,created_at)
                VALUES(?,?,?,?,?,?,?,?,?,?)")
                ->execute([$name, $host, $port, $username, encrypt_secret($password), $mode,
                    $hotspotName, $dnsName, $autoRefresh, date('c')]);
            op_activity($db, 'router_tambah', $name . ' ' . $mode);
            flash('Router ' . $name . ' tersimpan. Kata sandi API terenkripsi.');
        }
        redirect('/app/router');
    }
    $snapshot = op_snapshot($db);
    $resource = $snapshot['resource'] ?? [];
    $rows = []; $editForms = ''; $dangerForms = '';
    foreach ($db->query("SELECT * FROM routers ORDER BY id")->fetchAll() as $router) {
        $rows[] = ['<strong>' . e($router['name']) . '</strong><br><span class="small muted">' . e($router['identity'] ?: '-') . '</span>',
            e($router['host'] . ':' . (int)$router['api_port']), e($router['username']),
            op_badge($router['mode']), e($router['routeros_version'] ?: '-'),
            e(op_date($router['last_seen_at'])), e($router['last_status'] ?: 'Belum diuji'),
            '<div class="row"><form method="post">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$router['id'] . '">'
                . '<button class="btn small" name="action" value="uji">Uji koneksi</button></form>'
                . '<a class="btn ghost small" href="#edit-router-' . (int)$router['id'] . '">Edit</a>'
                . '<a class="btn danger small" href="#hapus-router-' . (int)$router['id'] . '">Hapus</a></div>'];
        $confirmDelete = 'Hapus router ' . $router['name'] . ' dari akun Anda? '
            . 'Profil, voucher, dan user hotspot tetap ada dan akan menempel ke router berikutnya. '
            . 'Data pada router fisik tidak dihapus. '
            . 'VPN hanya dicabut bila kotak cabut VPN dicentang.';
        $hasVpnPeer = vpn_peer((int)$acc['id'], 'router') !== null
            || vpn_peer((int)$acc['id'], 'owner') !== null;
        $editForms .= '<section class="card" id="edit-router-' . (int)$router['id'] . '"><h2>Edit router '
            . e($router['name']) . '</h2>' . op_router_form($router) . '</section>';
        $dangerForms .= '<section class="card danger-zone" id="hapus-router-' . (int)$router['id'] . '">'
            . '<h2>Zona bahaya</h2><h3>Hapus router ' . e($router['name']) . '</h3>'
            . '<p>Router dan kredensial API terenkripsi dihapus dari akun Anda. '
            . 'Profil, voucher, user hotspot, dan antrean sync tetap ada. '
            . 'Data pada router fisik tidak dihapus. Cache snapshot router dibersihkan.</p>'
            . ($hasVpnPeer
                ? '<p>VPN Remote tidak otomatis dicabut. Centang pilihan di bawah bila peer router '
                    . 'dan owner juga harus dimatikan sekarang.</p>'
                : '<p>Tidak ada peer VPN aktif untuk akun ini.</p>')
            . '<form method="post" data-confirm="' . e($confirmDelete) . '">' . csrf_field()
            . '<input type="hidden" name="id" value="' . (int)$router['id'] . '">'
            . '<div><label>Ketik nama router persis: ' . e($router['name']) . '</label>'
            . '<input name="confirm_name" required autocomplete="off" maxlength="60"></div>'
            . ($hasVpnPeer
                ? '<label class="check-row"><input type="checkbox" name="revoke_vpn" value="1"> '
                    . 'Cabut VPN router dan owner sekalian</label>'
                : '')
            . '<button class="btn danger" name="action" value="hapus">Hapus router '
            . e($router['name']) . '</button></form></section>';
    }
    $body = '<h1>Router Saya</h1><p class="muted">Session router, identity, RouterOS, resource, hotspot name, DNS login, dan auto refresh.</p>'
        . op_cards([
            [$resource['identity'] ?? '-', 'Identity', (string)($resource['board-name'] ?? '')],
            [$resource['version'] ?? '-', 'RouterOS', 'Versi terbaca'],
            [($resource['cpu-load'] ?? '-') . '%', 'CPU', 'Beban router'],
            [op_duration($resource['uptime'] ?? '-'), 'Uptime', 'Sejak router hidup'],
        ])
        . '<section class="card"><h2>Daftar router</h2>'
        . op_table(['Nama','Alamat','User API','Mode','RouterOS','Terakhir terlihat','Status','Aksi'], $rows,
            'Belum ada router.') . '</section>' . $dangerForms
        . '<section class="card"><h2>Tambah router</h2>' . op_router_form() . '</section>' . $editForms;
    layout('Router Saya', $body, $acc, '/app/router');
}
function op_page_dhcp(array $acc, PDO $db): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $action = (string)($_POST['action'] ?? '');
        $id = (string)($_POST['id'] ?? '');
        $router = op_router($db);
        if ($router && ($router['mode'] ?? 'simulasi') !== 'simulasi') {
            $words = $action === 'static'
                ? ['/ip/dhcp-server/lease/make-static', '=.id=' . $id]
                : ['/ip/dhcp-server/lease/remove', '=.id=' . $id];
            $result = op_router_command($db, $words);
            flash($result['ok'] ? 'DHCP lease diperbarui di router.' : $result['message'], $result['ok'] ? 'ok' : 'err');
        } else {
            flash('DHCP lease ' . ($action === 'static' ? 'dijadikan static' : 'dihapus') . ' pada mode simulasi.');
        }
        op_activity($db, 'dhcp_' . $action, $id);
        redirect('/app/dhcp');
    }
    $snapshot = op_snapshot($db, isset($_GET['refresh']));
    $q = trim((string)($_GET['q'] ?? ''));
    $rows = [];
    foreach ($snapshot['leases'] ?? [] as $lease) {
        if ($q !== '' && stripos(json_encode($lease), $q) === false) continue;
        $rows[] = [e($lease['address'] ?? '-'), '<strong>' . e($lease['mac-address'] ?? '-') . '</strong>',
            e($lease['host-name'] ?? '-'), e($lease['server'] ?? '-'), op_badge($lease['status'] ?? '-'),
            e(($lease['dynamic'] ?? '') === 'yes' ? 'Dynamic' : 'Static'), e($lease['expires-after'] ?? '-'),
            '<form method="post" class="row">' . csrf_field() . '<input type="hidden" name="id" value="' . e($lease['.id'] ?? '') . '">'
                . '<button class="btn ghost small" name="action" value="static">Jadikan statis</button>'
                . '<button class="btn danger small" name="action" value="hapus">Hapus</button></form>'];
    }
    $body = '<div class="page-head"><div><h1>DHCP Leases</h1><p class="muted">Alamat IP perangkat hotspot dari router.</p></div>'
        . '<a class="btn ghost" href="/app/dhcp?refresh=1">Muat ulang</a></div>'
        . '<section class="card">' . op_filter_form('/app/dhcp', [
            'q' => ['label' => 'Cari IP, MAC, hostname', 'placeholder' => 'Ketik pencarian'],
        ], ['q' => $q])
        . op_table(['IP','MAC','Hostname','Server','Status','Jenis','Kedaluwarsa','Aksi'], $rows,
            'Belum ada DHCP lease yang cocok.') . '</section>';
    layout('DHCP Leases', $body, $acc, '/app/dhcp');
}
function op_page_bindings(array $acc, PDO $db): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $action = (string)($_POST['action'] ?? 'tambah');
        $router = op_router($db);
        $real = $router && ($router['mode'] ?? 'simulasi') !== 'simulasi';
        if ($action === 'tambah' || $action === 'edit') {
            $mac = strtoupper(trim((string)($_POST['mac_address'] ?? '')));
            $address = trim((string)($_POST['address'] ?? ''));
            $server = trim((string)($_POST['server'] ?? 'all')) ?: 'all';
            $type = in_array($_POST['type'] ?? '', ['regular','bypassed','blocked'], true) ? $_POST['type'] : 'regular';
            $comment = trim((string)($_POST['comment'] ?? ''));
            $disabled = isset($_POST['disabled']) ? 1 : 0;
            if (!preg_match('/^([0-9A-F]{2}:){5}[0-9A-F]{2}$/', $mac)
                || ($address !== '' && !filter_var($address, FILTER_VALIDATE_IP))) {
                flash('Periksa MAC address dan alamat IP.', 'err'); redirect('/app/ip-binding');
            }
            if ($real) {
                $values = ['=mac-address=' . $mac, '=server=' . $server, '=type=' . $type,
                    '=comment=' . $comment, '=disabled=' . ($disabled ? 'yes' : 'no')];
                if ($address !== '') $values[] = '=address=' . $address;
                $words = $action === 'edit'
                    ? array_merge(['/ip/hotspot/ip-binding/set', '=.id=' . (string)($_POST['id'] ?? '')], $values)
                    : array_merge(['/ip/hotspot/ip-binding/add'], $values);
                $result = op_router_command($db, $words);
                flash($result['ok'] ? 'IP binding tersimpan di router.' : $result['message'], $result['ok'] ? 'ok' : 'err');
            } else {
                if ($action === 'edit') {
                    $id = (int)str_replace('*BIND', '', (string)($_POST['id'] ?? '0'));
                    $db->prepare("UPDATE sim_bindings SET mac_address=?, address=?, server=?, type=?, comment=?, disabled=? WHERE id=?")
                        ->execute([$mac, $address, $server, $type, $comment, $disabled, $id]);
                } else {
                    $db->prepare("INSERT INTO sim_bindings(mac_address,address,server,type,comment,disabled,created_at)
                        VALUES(?,?,?,?,?,?,?)")->execute([$mac, $address, $server, $type, $comment, $disabled, date('c')]);
                }
                flash('IP binding tersimpan pada mode simulasi.');
            }
            op_activity($db, 'ip_binding_' . $action, $mac . ' ' . $type);
        } elseif (in_array($action, ['hapus','disable','enable'], true)) {
            $id = (string)($_POST['id'] ?? '');
            if ($real) {
                $words = $action === 'hapus'
                    ? ['/ip/hotspot/ip-binding/remove', '=.id=' . $id]
                    : ['/ip/hotspot/ip-binding/set', '=.id=' . $id, '=disabled=' . ($action === 'disable' ? 'yes' : 'no')];
                $result = op_router_command($db, $words);
                flash($result['ok'] ? 'IP binding diperbarui.' : $result['message'], $result['ok'] ? 'ok' : 'err');
            } else {
                $localId = (int)str_replace('*BIND', '', $id);
                if ($action === 'hapus') $db->prepare("DELETE FROM sim_bindings WHERE id=?")->execute([$localId]);
                else $db->prepare("UPDATE sim_bindings SET disabled=? WHERE id=?")
                    ->execute([$action === 'disable' ? 1 : 0, $localId]);
                flash('IP binding diperbarui pada mode simulasi.');
            }
            op_activity($db, 'ip_binding_' . $action, $id);
        }
        redirect('/app/ip-binding');
    }
    $snapshot = op_snapshot($db, isset($_GET['refresh']));
    $rows = []; $editForms = '';
    foreach ($snapshot['bindings'] ?? [] as $binding) {
        $disabled = ($binding['disabled'] ?? 'no') === 'yes';
        $rows[] = ['<strong>' . e($binding['mac-address'] ?? '-') . '</strong>', e($binding['address'] ?: '-'),
            e($binding['server'] ?? 'all'), op_badge(['regular' => 'Biasa', 'bypassed' => 'Bypass', 'blocked' => 'Diblokir'][$binding['type'] ?? 'regular'] ?? ($binding['type'] ?? 'Biasa'),
                ($binding['type'] ?? '') === 'bypassed' ? 'good' : (($binding['type'] ?? '') === 'blocked' ? 'bad' : '')),
            e($binding['comment'] ?? ''), op_badge($disabled ? 'Nonaktif' : 'Aktif', $disabled ? 'bad' : 'good'),
            '<div class="row"><a class="btn ghost small" href="#edit-binding-' . e(preg_replace('/[^A-Za-z0-9]/', '', $binding['.id'] ?? '')) . '">Edit</a>'
                . '<form method="post">' . csrf_field() . '<input type="hidden" name="id" value="' . e($binding['.id'] ?? '') . '">'
                . '<button class="btn ghost small" name="action" value="' . ($disabled ? 'enable' : 'disable') . '">'
                . ($disabled ? 'Aktifkan' : 'Nonaktifkan') . '</button> '
                . '<button class="btn danger small" name="action" value="hapus">Hapus</button></form></div>'];
        $editForms .= '<section class="card" id="edit-binding-' . e(preg_replace('/[^A-Za-z0-9]/', '', $binding['.id'] ?? '')) . '">'
            . '<h2>Edit IP binding ' . e($binding['mac-address'] ?? '') . '</h2>'
            . '<form method="post" class="form-grid">' . csrf_field()
            . '<input type="hidden" name="id" value="' . e($binding['.id'] ?? '') . '">'
            . '<div><label>MAC address</label><input name="mac_address" required value="' . e($binding['mac-address'] ?? '') . '"></div>'
            . '<div><label>Alamat IP</label><input name="address" value="' . e($binding['address'] ?? '') . '"></div>'
            . '<div><label>Server</label><input name="server" value="' . e($binding['server'] ?? 'all') . '"></div>'
            . '<div><label>Tipe</label><select name="type">'
            . '<option value="regular"' . (($binding['type'] ?? '') === 'regular' ? ' selected' : '') . '>Biasa</option>'
            . '<option value="bypassed"' . (($binding['type'] ?? '') === 'bypassed' ? ' selected' : '') . '>Bypass</option>'
            . '<option value="blocked"' . (($binding['type'] ?? '') === 'blocked' ? ' selected' : '') . '>Diblokir</option></select></div>'
            . '<div><label>Comment</label><input name="comment" value="' . e($binding['comment'] ?? '') . '"></div>'
            . '<label class="check"><input type="checkbox" name="disabled" value="1"' . ($disabled ? ' checked' : '') . '> Nonaktifkan</label>'
            . '<div class="form-actions"><button class="btn" name="action" value="edit">Simpan perubahan</button></div></form></section>';
    }
    $body = '<div class="page-head"><div><h1>IP Binding</h1><p class="muted">Biasa, bypass, dan diblokir untuk perangkat hotspot.</p></div>'
        . '<a class="btn ghost" href="/app/ip-binding?refresh=1">Muat ulang</a></div>'
        . '<section class="card">' . op_table(['MAC','IP','Server','Tipe','Comment','Status','Aksi'], $rows,
            'Belum ada IP binding.') . '</section>'
        . '<section class="card"><h2>Tambah IP binding</h2><form method="post" class="form-grid">' . csrf_field()
        . '<div><label>MAC address</label><input name="mac_address" required placeholder="AA:BB:CC:DD:EE:FF"></div>'
        . '<div><label>Alamat IP</label><input name="address" placeholder="10.5.50.10"></div>'
        . '<div><label>Server</label><input name="server" value="all"></div>'
        . '<div><label>Tipe</label><select name="type"><option value="regular">Biasa</option>'
        . '<option value="bypassed">Bypass</option><option value="blocked">Diblokir</option></select></div>'
        . '<div><label>Comment</label><input name="comment" placeholder="Perangkat kasir"></div>'
        . '<label class="check"><input type="checkbox" name="disabled" value="1"> Nonaktifkan</label>'
        . '<div class="form-actions"><button class="btn" name="action" value="tambah">Simpan IP binding</button></div></form></section>'
        . $editForms;
    layout('IP Binding', $body, $acc, '/app/ip-binding');
}
function op_page_backup(array $acc, PDO $db): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        if (!expensive_rate_allow('backup-router', (int)$acc['id'], 5, 3600, 15, 3600)) {
            flash('Backup router sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
            redirect('/app/backup-router');
        }
        $name = 'vandiza-mikhmon-' . date('Ymd-His');
        $router = op_router($db);
        if ($router && ($router['mode'] ?? 'simulasi') !== 'simulasi') {
            $result = op_router_command($db, ['/system/backup/save', '=name=' . $name]);
            $status = $result['ok'] ? 'dibuat di router' : 'gagal';
            $detail = $result['message'];
            flash($result['ok'] ? 'Backup router ' . $name . '.backup dibuat. Unduh lewat Winbox Files atau FTP aman.'
                : $result['message'], $result['ok'] ? 'ok' : 'err');
        } else {
            $status = 'simulasi';
            $detail = 'Mode simulasi, berkas backup router tidak dibuat.';
            flash('Backup router dicatat pada mode simulasi. Berkas nyata belum dibuat.');
        }
        $db->prepare("INSERT INTO router_backups(name,status,detail,created_at) VALUES(?,?,?,?)")
            ->execute([$name, $status, $detail, date('c')]);
        op_activity($db, 'backup_router', $name . ' ' . $status);
        redirect('/app/backup-router');
    }
    $snapshot = op_snapshot($db, isset($_GET['refresh']));
    $fileRows = [];
    foreach ($snapshot['files'] ?? [] as $file) {
        if (!str_ends_with(strtolower((string)($file['name'] ?? '')), '.backup')) continue;
        $fileRows[] = ['<strong>' . e($file['name']) . '</strong>', e(op_bytes($file['size'] ?? 0)),
            e($file['creation-time'] ?? '-')];
    }
    $historyRows = [];
    foreach ($db->query("SELECT * FROM router_backups ORDER BY id DESC LIMIT 50")->fetchAll() as $backup) {
        $historyRows[] = [e(op_date($backup['created_at'])), '<strong>' . e($backup['name']) . '.backup</strong>',
            op_badge($backup['status']), e($backup['detail'])];
    }
    $body = '<h1>Backup Router</h1><p class="muted">Buat backup konfigurasi RouterOS. Berkas tetap di router, unduh lewat Winbox Files atau FTP aman, jangan simpan password backup di aplikasi.</p>'
        . '<section class="card"><h2>Buat backup sekarang</h2><form method="post">' . csrf_field()
        . '<button class="btn">Buat backup router</button></form></section>'
        . '<section class="card"><h2>Berkas backup di router</h2>'
        . op_table(['Nama berkas','Ukuran','Dibuat'], $fileRows, 'Belum ada berkas backup terbaca dari router.') . '</section>'
        . '<section class="card"><h2>Riwayat backup dari aplikasi</h2>'
        . op_table(['Waktu','Nama','Status','Detail'], $historyRows, 'Belum ada riwayat backup.') . '</section>';
    layout('Backup Router', $body, $acc, '/app/backup-router');
}
function op_page_help(array $acc, PDO $db): void {
    $body = '<h1>Bantuan</h1><div class="grid">'
        . '<section class="card"><h2>Mulai cepat</h2><ol><li>Tambah router di Router Saya.</li>'
        . '<li>Buat profil harga dan masa aktif.</li><li>Generate voucher dan cetak QR atau thermal.</li>'
        . '<li>Pantau user di Hotspot Active dan penjualan di Laporan.</li></ol></section>'
        . '<section class="card"><h2>Router di belakang NAT</h2><p class="muted">Pakai VPN Remote. Port API custom Anda dipertahankan. Uji koneksi router Anda selama masa coba sebelum mengandalkannya untuk operasional.</p>'
        . '<a class="btn ghost" href="/app/remote">Buka VPN Remote</a></section>'
        . '<section class="card"><h2>Login hotspot</h2><p class="muted">Pilih tema, unduh login.html, lalu unggah ke folder hotspot router. QR voucher membuka alamat DNS login yang diatur di Router Saya.</p>'
        . '<a class="btn ghost" href="/app/tema-login">Tema Login Hotspot</a></section>'
        . '<section class="card"><h2>Hubungi Vandiza</h2><p class="muted">Verifikasi pembayaran dan bantuan tersedia pukul 08.00 sampai 21.00 WIB. Sertakan nama usaha, versi RouterOS, dan pesan galat yang tampil. Jangan kirim kata sandi API atau kunci privat VPN.</p>'
        . '<p><a href="mailto:support@vandiza.com">support@vandiza.com</a></p>'
        . '<p class="row"><a href="/panduan">Panduan mulai</a> <a href="/kontak">Kontak</a> <a href="/refund">Pengembalian dana</a></p></section></div>';
    layout('Bantuan', $body, $acc, '/app/bantuan');
}

function op_page_more(array $acc, PDO $db): void {
    $groups = [
        'Operasional' => ['/app' => 'Dashboard', '/app/active' => 'Hotspot Active', '/app/host' => 'Host', '/app/traffic' => 'Traffic'],
        'Hotspot' => ['/app/user' => 'User Hotspot', '/app/profil' => 'Profil User', '/app/voucher' => 'Generate Voucher', '/app/batch' => 'Batch Voucher', '/app/tema-voucher' => 'Tema Voucher', '/app/tema-login' => 'Tema Login Hotspot'],
        'Laporan' => ['/app/laporan' => 'Laporan Penjualan', '/app/log-hotspot' => 'Log Hotspot', '/app/log-aktivitas' => 'Log Aktivitas'],
        'Router' => ['/app/router' => 'Router Saya', '/app/remote' => 'VPN Remote', '/app/dhcp' => 'DHCP Leases', '/app/ip-binding' => 'IP Binding', '/app/backup-router' => 'Backup Router'],
        'Akun' => ['/app/langganan' => 'Langganan', '/app/akun' => 'Akun', '/app/bantuan' => 'Bantuan'],
    ];
    $body = '<div class="page-head"><div><h1>Menu operator</h1><p class="muted">Semua menu Mikhmon Online.</p></div></div>';
    foreach ($groups as $group => $items) {
        $body .= '<div class="card"><h2>' . e($group) . '</h2><div class="menu-grid">';
        foreach ($items as $href => $label) $body .= '<a class="btn ghost" href="' . e($href) . '">' . nav_icon($href) . '<span>' . e($label) . '</span></a>';
        $body .= '</div></div>';
    }
    layout('Menu operator', $body, $acc, '/app/lainnya');
}

function operator_route(string $path, array $acc, PDO $db): bool {
    $routes = [
        '/app' => 'op_page_dashboard',
        '/app/active' => 'op_page_active',
        '/app/host' => 'op_page_host',
        '/app/traffic' => 'op_page_traffic',
        '/app/user' => 'op_page_users',
        '/app/profil' => 'op_page_profiles',
        '/app/voucher' => 'op_page_voucher',
        '/app/generate' => 'op_page_voucher',
        '/app/batch' => 'op_page_batches',
        '/app/voucher/cetak' => 'op_page_print',
        '/app/tema-voucher' => 'op_page_template',
        '/app/laporan' => 'op_page_report',
        '/app/log-hotspot' => static fn(array $a, PDO $d) => op_page_logs($a, $d, 'hotspot'),
        '/app/log-aktivitas' => static fn(array $a, PDO $d) => op_page_logs($a, $d, 'aktivitas'),
        '/app/router' => 'op_page_router',
        '/app/router-saya' => 'op_page_router',
        '/app/dhcp' => 'op_page_dhcp',
        '/app/ip-binding' => 'op_page_bindings',
        '/app/backup-router' => 'op_page_backup',
        '/app/bantuan' => 'op_page_help',
        '/app/lainnya' => 'op_page_more',
    ];
    // Gerbang verifikasi email juga ditegakkan di sini sebagai lapisan
    // kedua. Akun belum terverifikasi hanya boleh membuka bantuan pada
    // menu operator. Halaman akun bukan rute operator dan ditangani
    // index, jadi tidak ikut dialihkan di sini.
    if (!account_email_verified($acc) && $path !== '/app/bantuan'
        && (isset($routes[$path]) || $path === '/app/laporan/export')) {
        redirect('/verifikasi-email');
    }
    // Perintah router satuan dari halaman operator, putus user aktif,
    // bypass host, profil, user, DHCP, dan IP binding, dibatasi agar
    // API router pelanggan tidak dihujani perintah.
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && in_array($path, [
            '/app/active', '/app/host', '/app/profil', '/app/user',
            '/app/dhcp', '/app/ip-binding',
        ], true)
        && !expensive_rate_allow('perintah-router', (int)$acc['id'], 120, 3600, 240, 3600)) {
        flash('Perintah router sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
        redirect($path);
    }
    // Refresh paksa melewati cache snapshot dan membuka banyak perintah
    // API router sekaligus. Bila batasnya habis, halaman tetap tampil
    // dari cache dan refresh paksa diabaikan.
    if (isset($_GET['refresh']) && in_array($path, [
            '/app', '/app/active', '/app/host', '/app/traffic',
            '/app/log-hotspot', '/app/dhcp', '/app/ip-binding', '/app/backup-router',
        ], true)
        && !expensive_rate_allow('refresh-router', (int)$acc['id'], 15, 300, 45, 300)) {
        unset($_GET['refresh']);
        flash('Muat ulang router sedang dibatasi, data terakhir yang ditampilkan.', 'err');
    }
    if ($path === '/app/laporan/export') {
        op_page_report($acc, $db, true);
        return true;
    }
    if (!isset($routes[$path])) return false;
    $routes[$path]($acc, $db);
    return true;
}
