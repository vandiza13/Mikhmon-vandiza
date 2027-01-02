<?php
declare(strict_types=1);
/**
 * Mock API RouterOS untuk test lokal.
 *
 * Pakai: php tests/mock_routeros.php [port] [berkas-statistik]
 * Contoh: php tests/mock_routeros.php 18728 /tmp/mock-stats.json
 *
 * Server ini menerima banyak koneksi berurutan. State dummy disimpan di
 * memori proses, jadi perubahan (disconnect, disable/enable user, bypass
 * ip-binding, make-static lease, backup, dan lain-lain) tetap terlihat pada
 * perintah dan koneksi berikutnya sampai proses mock dimatikan.
 *
 * Statistik JSON mempertahankan kunci lama: ready, connections, logins,
 * users, profiles. users/profiles menghitung add yang berhasil, bukan
 * jumlah baris dummy awal.
 *
 * Environment opsional:
 * - MOCK_ROUTEROS_HOST               alamat bind, default 127.0.0.1
 * - MOCK_ROUTEROS_PASSWORD           bila diisi, password login harus cocok
 * - MOCK_ROUTEROS_IDLE_TIMEOUT       detik idle per koneksi, default 60
 * - MOCK_ROUTEROS_MAX_CONNECTIONS    berhenti sesudah N koneksi, 0 = tanpa batas
 *
 * Catatan protokol: respons gagal dikirim sebagai satu kalimat !trap tanpa
 * !done sesudahnya. Klien RouterOsClient di repo ini berhenti membaca pada
 * !trap, sehingga !done tambahan akan terbaca sebagai respons perintah
 * berikutnya dan menggeser seluruh percakapan.
 */

$port = (int)($argv[1] ?? 18728);
$statsFile = $argv[2] ?? sys_get_temp_dir() . '/mikhmon-mock-routeros.json';
$bindHost = getenv('MOCK_ROUTEROS_HOST') ?: '127.0.0.1';
$requiredPassword = getenv('MOCK_ROUTEROS_PASSWORD');
$idleTimeout = max(1, (int)(getenv('MOCK_ROUTEROS_IDLE_TIMEOUT') ?: 60));
$maxConnections = max(0, (int)(getenv('MOCK_ROUTEROS_MAX_CONNECTIONS') ?: 0));

$server = @stream_socket_server("tcp://$bindHost:$port", $errno, $errstr);
if (!$server) {
    fwrite(STDERR, "Mock RouterOS gagal listen di $bindHost:$port: $errstr\n");
    exit(1);
}

$stats = ['ready' => true, 'connections' => 0, 'logins' => 0, 'users' => 0, 'profiles' => 0];
$writeStats = static function () use (&$stats, $statsFile): void {
    @file_put_contents($statsFile, json_encode($stats), LOCK_EX);
};
$writeStats();
fwrite(STDOUT, 'Mock RouterOS siap di ' . stream_socket_get_name($server, false) . "\n");
fflush(STDOUT);

/* ------------------------------------------------------------------ */
/* Pengkodean kata API RouterOS                                        */
/* ------------------------------------------------------------------ */

function read_exact($sock, int $len): ?string
{
    $data = '';
    while (strlen($data) < $len) {
        $chunk = @fread($sock, $len - strlen($data));
        if ($chunk === '' || $chunk === false) {
            return null;
        }
        $data .= $chunk;
    }
    return $data;
}

function read_word($sock): ?string
{
    $first = read_exact($sock, 1);
    if ($first === null) {
        return null;
    }
    $c = ord($first);
    if (($c & 0x80) === 0) {
        $len = $c;
    } elseif (($c & 0xC0) === 0x80) {
        $x = read_exact($sock, 1);
        if ($x === null) return null;
        $len = (($c & 0x3F) << 8) + ord($x);
    } elseif (($c & 0xE0) === 0xC0) {
        $x = read_exact($sock, 2);
        if ($x === null) return null;
        $len = (($c & 0x1F) << 16) + (ord($x[0]) << 8) + ord($x[1]);
    } elseif (($c & 0xF0) === 0xE0) {
        $x = read_exact($sock, 3);
        if ($x === null) return null;
        $len = (($c & 0x0F) << 24) + (ord($x[0]) << 16) + (ord($x[1]) << 8) + ord($x[2]);
    } else {
        $x = read_exact($sock, 4);
        if ($x === null) return null;
        $len = (ord($x[0]) << 24) + (ord($x[1]) << 16) + (ord($x[2]) << 8) + ord($x[3]);
    }
    if ($len > 16 * 1024 * 1024) {
        return null;
    }
    return $len === 0 ? '' : read_exact($sock, $len);
}

function encode_word(string $word): string
{
    $len = strlen($word);
    if ($len < 0x80) {
        $head = chr($len);
    } elseif ($len < 0x4000) {
        $head = chr(($len >> 8) | 0x80) . chr($len & 0xFF);
    } elseif ($len < 0x200000) {
        $head = chr(($len >> 16) | 0xC0) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
    } elseif ($len < 0x10000000) {
        $head = chr(($len >> 24) | 0xE0) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
    } else {
        $head = chr(0xF0) . chr(($len >> 24) & 0xFF) . chr(($len >> 16) & 0xFF)
            . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
    }
    return $head . $word;
}

/** Kirim daftar kalimat; tiap kalimat daftar kata tanpa kata kosong penutup. */
function reply($sock, array $sentences, ?string $tag = null): bool
{
    $packet = '';
    foreach ($sentences as $sentence) {
        foreach ($sentence as $word) {
            $packet .= encode_word((string)$word);
        }
        if ($tag !== null && $tag !== '') {
            $packet .= encode_word('=.tag=' . $tag);
        }
        $packet .= encode_word('');
    }
    $written = 0;
    while ($written < strlen($packet)) {
        $n = @fwrite($sock, substr($packet, $written));
        if ($n === false || $n === 0) {
            return false;
        }
        $written += $n;
    }
    return true;
}

function done_sentence(?string $ret = null): array
{
    return $ret === null ? ['!done'] : ['!done', '=ret=' . $ret];
}

function trap_sentence(string $message): array
{
    return [['!trap', '=message=' . $message], ['!done']];
}

function re_sentence(array $row): array
{
    $sentence = ['!re'];
    foreach ($row as $key => $value) {
        if (str_starts_with((string)$key, '_')) {
            continue; // kolom internal mock, bukan kolom RouterOS
        }
        $sentence[] = '=' . $key . '=' . $value;
    }
    return $sentence;
}

/* ------------------------------------------------------------------ */
/* Format dan data dummy                                               */
/* ------------------------------------------------------------------ */

function fmt_duration(int $seconds): string
{
    $seconds = max(0, $seconds);
    $days = intdiv($seconds, 86400);
    $rest = $seconds % 86400;
    $hms = sprintf('%02d:%02d:%02d', intdiv($rest, 3600), intdiv($rest % 3600, 60), $rest % 60);
    return $days > 0 ? $days . 'd ' . $hms : $hms;
}

function jakarta_now(array $state): DateTimeImmutable
{
    $tz = new DateTimeZone($state['timeZone'] ?: 'Asia/Jakarta');
    return (new DateTimeImmutable('@' . (time() + $state['clockOffset'])))->setTimezone($tz);
}

function add_log(array &$state, string $topics, string $message): void
{
    $path = '/log';
    $id = '*' . strtoupper(dechex($state['collections'][$path]['next']++));
    $state['collections'][$path]['rows'][$id] = [
        '.id' => $id,
        'time' => jakarta_now($state)->format('H:i:s'),
        'topics' => $topics,
        'message' => $message,
    ];
    while (count($state['collections'][$path]['rows']) > 200) {
        array_shift($state['collections'][$path]['rows']);
    }
}

function seed_row(array &$state, string $path, array $fields): string
{
    $id = '*' . strtoupper(dechex($state['collections'][$path]['next']++));
    $state['collections'][$path]['rows'][$id] = ['.id' => $id] + $fields;
    return $id;
}

function initial_state(): array
{
    $verbs = [
        '/ip/hotspot/active' => ['print', 'add', 'set', 'remove'],
        '/ip/hotspot/host' => ['print', 'add', 'set', 'remove'],
        '/ip/hotspot/user' => ['print', 'add', 'set', 'remove', 'enable', 'disable'],
        '/ip/hotspot/user/profile' => ['print', 'add', 'set', 'remove', 'enable', 'disable'],
        '/ip/hotspot/ip-binding' => ['print', 'add', 'set', 'remove', 'enable', 'disable'],
        '/ip/hotspot/server' => ['print', 'set', 'enable', 'disable'],
        '/ip/hotspot/profile' => ['print', 'set'],
        '/ip/dhcp-server/lease' => ['print', 'add', 'set', 'remove', 'enable', 'disable', 'make-static'],
        '/ip/dhcp-server' => ['print', 'set', 'enable', 'disable'],
        '/ip/address' => ['print', 'add', 'set', 'remove', 'enable', 'disable'],
        '/ip/pool' => ['print', 'add', 'set', 'remove'],
        '/interface' => ['print', 'set', 'enable', 'disable', 'monitor-traffic'],
        '/queue/simple' => ['print', 'add', 'set', 'remove', 'enable', 'disable'],
        '/log' => ['print'],
        '/file' => ['print', 'set', 'remove'],
        '/system/routerboard' => ['print'],
        '/system/package' => ['print'],
    ];
    $collections = [];
    foreach ($verbs as $path => $allowed) {
        $collections[$path] = ['rows' => [], 'next' => 1, 'verbs' => $allowed];
    }
    // Alias ethernet/wireless menunjuk koleksi interface yang sama.
    $collections['/interface/ethernet'] = &$collections['/interface'];
    $collections['/interface/wireless'] = &$collections['/interface'];

    $state = [
        'startedAt' => time(),
        'identity' => 'MockRouter',
        'timeZone' => 'Asia/Jakarta',
        'clockOffset' => 0,
        'collections' => $collections,
        'userIndex' => [],    // "nama|server" huruf kecil => .id, agar add ribuan tetap cepat
        'profileIndex' => [], // nama huruf kecil => .id
    ];

    /* Profil hotspot */
    $profileDefaults = [
        'address-pool' => 'none', 'idle-timeout' => 'none', 'keepalive-timeout' => '2m',
        'status-autorefresh' => '1m', 'shared-users' => '1', 'mac-cookie-timeout' => '3d',
        'rate-limit' => '', 'session-timeout' => '', 'transparent-proxy' => 'no',
        'open-status-page' => 'always', 'advertise' => 'no', 'on-login' => '', 'comment' => '',
    ];
    foreach ([
        ['name' => 'default'],
        ['name' => 'Harian', 'rate-limit' => '2M/2M', 'session-timeout' => '1d 00:00:00', 'comment' => 'Voucher satu hari'],
        ['name' => 'Mingguan', 'rate-limit' => '5M/5M', 'session-timeout' => '7d 00:00:00', 'comment' => 'Voucher satu minggu'],
        ['name' => 'Bulanan', 'rate-limit' => '10M/10M', 'shared-users' => '2', 'session-timeout' => '30d 00:00:00', 'comment' => 'Pelanggan bulanan'],
        ['name' => 'Gratis', 'rate-limit' => '512k/512k', 'session-timeout' => '00:30:00', 'comment' => 'Trial tiga puluh menit'],
    ] as $profile) {
        $id = seed_row($state, '/ip/hotspot/user/profile', array_merge($profileDefaults, $profile));
        $state['profileIndex'][strtolower($profile['name'])] = $id;
    }

    /* User hotspot */
    $userDefaults = [
        'server' => 'hotspot1', 'password' => '', 'profile' => 'default', 'mac-address' => '',
        'limit-uptime' => '', 'limit-bytes-in' => '0', 'limit-bytes-out' => '0',
        'limit-bytes-total' => '0', 'uptime' => '00:00:00', 'bytes-in' => '0',
        'bytes-out' => '0', 'packets-in' => '0', 'packets-out' => '0',
        'dynamic' => 'no', 'disabled' => 'no', 'comment' => '',
    ];
    foreach ([
        ['name' => 'demo', 'password' => 'demo123', 'profile' => 'Harian', 'uptime' => '01:12:03',
         'bytes-in' => '18432000', 'bytes-out' => '92160000', 'packets-in' => '24110', 'packets-out' => '58240',
         'comment' => 'Akun demo'],
        ['name' => 'AB3K9XYZ', 'password' => 'AB3K9XYZ', 'profile' => 'Harian', 'limit-uptime' => '1d 00:00:00',
         'uptime' => '00:47:19', 'bytes-in' => '7340032', 'bytes-out' => '41943040',
         'packets-in' => '9120', 'packets-out' => '30118', 'comment' => 'voucher mock-batch'],
        ['name' => 'budi', 'password' => 'budi1234', 'profile' => 'Bulanan', 'mac-address' => '8C:3B:AD:11:22:33',
         'uptime' => '12d 03:41:52', 'bytes-in' => '1073741824', 'bytes-out' => '5368709120',
         'packets-in' => '1204000', 'packets-out' => '4102000', 'comment' => 'Pelanggan bulanan'],
        ['name' => 'siti', 'password' => 'siti1234', 'profile' => 'Mingguan', 'disabled' => 'yes',
         'comment' => 'Nonaktif sementara'],
        ['name' => 'tamu', 'password' => 'tamu', 'profile' => 'Gratis', 'comment' => 'Trial'],
    ] as $user) {
        $row = array_merge($userDefaults, $user);
        $id = seed_row($state, '/ip/hotspot/user', $row);
        $state['userIndex'][strtolower($row['name']) . '|' . strtolower($row['server'])] = $id;
    }

    /* Sesi aktif, host, dan ip-binding yang saling terkait */
    $activeDefaults = [
        'server' => 'hotspot1', 'radius' => 'no', 'idle-time' => '00:00:04',
        'session-time-left' => '', 'bytes-in' => '0', 'bytes-out' => '0',
        'packets-in' => '0', 'packets-out' => '0', 'login-by' => 'http-chap', 'comment' => '',
        '_uptimeBase' => 0, '_bytesInRate' => 12000, '_bytesOutRate' => 48000,
    ];
    foreach ([
        ['user' => 'demo', 'address' => '10.5.50.23', 'mac-address' => 'A4:5E:60:01:02:03',
         'uptime' => '01:12:03', '_uptimeBase' => 4323, 'session-time-left' => '22:47:57',
         'bytes-in' => '18432000', 'bytes-out' => '92160000', 'packets-in' => '24110', 'packets-out' => '58240'],
        ['user' => 'AB3K9XYZ', 'address' => '10.5.50.24', 'mac-address' => 'F0:9F:C2:44:55:66',
         'uptime' => '00:47:19', '_uptimeBase' => 2839, 'session-time-left' => '23:12:41',
         'bytes-in' => '7340032', 'bytes-out' => '41943040', 'packets-in' => '9120', 'packets-out' => '30118',
         'login-by' => 'http-pap'],
        ['user' => 'budi', 'address' => '10.5.50.10', 'mac-address' => '8C:3B:AD:11:22:33',
         'uptime' => '05:26:40', '_uptimeBase' => 19600, 'session-time-left' => '',
         'bytes-in' => '268435456', 'bytes-out' => '1073741824', 'packets-in' => '301000', 'packets-out' => '802000',
         'login-by' => 'mac-cookie'],
    ] as $active) {
        seed_row($state, '/ip/hotspot/active', array_merge($activeDefaults, $active));
    }

    $hostDefaults = [
        'server' => 'hotspot1', 'uptime' => '01:00:00', 'idle-time' => '00:00:05',
        'bytes-in' => '0', 'bytes-out' => '0', 'packets-in' => '0', 'packets-out' => '0',
        'dhcp' => 'yes', 'static' => 'no', 'authorized' => 'no', 'bypassed' => 'no', 'comment' => '',
    ];
    foreach ([
        ['mac-address' => 'A4:5E:60:01:02:03', 'address' => '10.5.50.23', 'to-address' => '10.5.50.23',
         'authorized' => 'yes', 'bytes-in' => '18432000', 'bytes-out' => '92160000'],
        ['mac-address' => 'F0:9F:C2:44:55:66', 'address' => '10.5.50.24', 'to-address' => '10.5.50.24',
         'authorized' => 'yes', 'bytes-in' => '7340032', 'bytes-out' => '41943040'],
        ['mac-address' => '8C:3B:AD:11:22:33', 'address' => '10.5.50.10', 'to-address' => '10.5.50.10',
         'authorized' => 'yes', 'bytes-in' => '268435456', 'bytes-out' => '1073741824'],
        ['mac-address' => '3C:7A:9F:77:88:99', 'address' => '10.5.50.31', 'to-address' => '10.5.50.31',
         'comment' => 'Belum login'],
        ['mac-address' => '00:1B:A9:10:20:30', 'address' => '10.5.50.5', 'to-address' => '10.5.50.5',
         'dhcp' => 'no', 'static' => 'yes', 'bypassed' => 'yes', 'comment' => 'Printer kasir'],
    ] as $host) {
        seed_row($state, '/ip/hotspot/host', array_merge($hostDefaults, $host));
    }

    $bindingDefaults = [
        'mac-address' => '', 'address' => '', 'to-address' => '', 'server' => 'all',
        'type' => 'regular', 'disabled' => 'no', 'comment' => '',
    ];
    foreach ([
        ['mac-address' => '00:1B:A9:10:20:30', 'address' => '10.5.50.5', 'to-address' => '10.5.50.5',
         'type' => 'bypassed', 'comment' => 'Printer kasir'],
        ['mac-address' => '00:12:41:AA:BB:CC', 'address' => '10.5.50.6', 'to-address' => '10.5.50.6',
         'type' => 'bypassed', 'comment' => 'CCTV depan'],
        ['mac-address' => 'DE:AD:BE:EF:00:01', 'type' => 'blocked', 'comment' => 'Diblokir karena abuse'],
        ['address' => '10.5.50.50', 'to-address' => '10.5.50.50', 'type' => 'regular', 'comment' => 'Server lokal'],
    ] as $binding) {
        seed_row($state, '/ip/hotspot/ip-binding', array_merge($bindingDefaults, $binding));
    }

    /* Server dan profil server hotspot, pool, alamat, DHCP */
    seed_row($state, '/ip/hotspot/profile', [
        'name' => 'hsprof1', 'hotspot-address' => '10.5.50.1', 'dns-name' => 'login.vandiza.local',
        'html-directory' => 'hotspot', 'login-by' => 'cookie,http-chap,http-pap',
        'http-cookie-lifetime' => '3d', 'rate-limit' => '', 'comment' => '',
    ]);
    seed_row($state, '/ip/hotspot/server', [
        'name' => 'hotspot1', 'interface' => 'bridge-hotspot', 'address-pool' => 'hs-pool-1',
        'profile' => 'hsprof1', 'idle-timeout' => '5m', 'keepalive-timeout' => '2m',
        'addresses-per-mac' => '2', 'disabled' => 'no', 'invalid' => 'no', 'comment' => '',
    ]);
    seed_row($state, '/ip/pool', [
        'name' => 'hs-pool-1', 'ranges' => '10.5.50.10-10.5.50.254', 'next-pool' => 'none', 'comment' => '',
    ]);
    foreach ([
        ['address' => '192.168.1.2/24', 'network' => '192.168.1.0', 'interface' => 'ether1',
         'actual-interface' => 'ether1', 'dynamic' => 'yes', 'disabled' => 'no', 'invalid' => 'no', 'comment' => 'WAN'],
        ['address' => '10.5.50.1/24', 'network' => '10.5.50.0', 'interface' => 'bridge-hotspot',
         'actual-interface' => 'bridge-hotspot', 'dynamic' => 'no', 'disabled' => 'no', 'invalid' => 'no', 'comment' => 'Gateway hotspot'],
    ] as $address) {
        seed_row($state, '/ip/address', $address);
    }
    seed_row($state, '/ip/dhcp-server', [
        'name' => 'dhcp-hotspot', 'interface' => 'bridge-hotspot', 'lease-time' => '1d',
        'address-pool' => 'hs-pool-1', 'authoritative' => 'yes', 'disabled' => 'no',
        'invalid' => 'no', 'comment' => '',
    ]);

    $leaseDefaults = [
        'client-id' => '', 'address-lists' => '', 'server' => 'dhcp-hotspot', 'dhcp-option' => '',
        'status' => 'bound', 'expires-after' => '23:41:08', 'last-seen' => '00:00:12',
        'active-client-id' => '', 'active-server' => 'dhcp-hotspot', 'host-name' => '',
        'dynamic' => 'yes', 'blocked' => 'no', 'disabled' => 'no', 'radius' => 'no', 'comment' => '',
    ];
    foreach ([
        ['address' => '10.5.50.10', 'mac-address' => '8C:3B:AD:11:22:33', 'host-name' => 'android-budi',
         'active-address' => '10.5.50.10', 'active-mac-address' => '8C:3B:AD:11:22:33'],
        ['address' => '10.5.50.23', 'mac-address' => 'A4:5E:60:01:02:03', 'host-name' => 'DESKTOP-DEMO',
         'active-address' => '10.5.50.23', 'active-mac-address' => 'A4:5E:60:01:02:03'],
        ['address' => '10.5.50.24', 'mac-address' => 'F0:9F:C2:44:55:66', 'host-name' => 'android-9fc244',
         'active-address' => '10.5.50.24', 'active-mac-address' => 'F0:9F:C2:44:55:66'],
        ['address' => '10.5.50.31', 'mac-address' => '3C:7A:9F:77:88:99', 'host-name' => 'android-tamu',
         'status' => 'waiting', 'expires-after' => '', 'active-address' => '', 'active-mac-address' => ''],
        ['address' => '10.5.50.5', 'mac-address' => '00:1B:A9:10:20:30', 'host-name' => 'printer-kasir',
         'dynamic' => 'no', 'active-address' => '10.5.50.5', 'active-mac-address' => '00:1B:A9:10:20:30',
         'comment' => 'Printer kasir'],
    ] as $lease) {
        seed_row($state, '/ip/dhcp-server/lease', array_merge($leaseDefaults, $lease));
    }

    /* Interface dengan counter yang bergerak mengikuti waktu */
    $interfaceDefaults = [
        'mtu' => '1500', 'actual-mtu' => '1500', 'l2mtu' => '1598', 'max-l2mtu' => '2028',
        'running' => 'yes', 'disabled' => 'no', 'link-downs' => '0', 'comment' => '',
        '_link' => 'yes', '_rxRate' => 2000000, '_txRate' => 8000000,
        '_rxByteBase' => 100000000, '_txByteBase' => 400000000,
        '_rxPacketBase' => 900000, '_txPacketBase' => 1400000,
    ];
    foreach ([
        ['name' => 'ether1', 'type' => 'ether', 'mac-address' => '64:D1:54:00:00:01', 'comment' => 'WAN',
         'link-downs' => '2', '_rxRate' => 42000000, '_txRate' => 9000000,
         '_rxByteBase' => 7516192768, '_txByteBase' => 1610612736,
         '_rxPacketBase' => 8200000, '_txPacketBase' => 3100000],
        ['name' => 'ether2', 'type' => 'ether', 'mac-address' => '64:D1:54:00:00:02', 'comment' => 'Hotspot LAN',
         '_rxRate' => 9000000, '_txRate' => 42000000,
         '_rxByteBase' => 1610612736, '_txByteBase' => 7516192768,
         '_rxPacketBase' => 3100000, '_txPacketBase' => 8200000],
        ['name' => 'ether3', 'type' => 'ether', 'mac-address' => '64:D1:54:00:00:03', 'comment' => 'Cadangan',
         'running' => 'no', '_link' => 'no', '_rxRate' => 0, '_txRate' => 0,
         '_rxByteBase' => 0, '_txByteBase' => 0, '_rxPacketBase' => 0, '_txPacketBase' => 0],
        ['name' => 'wlan1', 'type' => 'wlan', 'mac-address' => '64:D1:54:00:00:04', 'comment' => 'Hotspot nirkabel',
         'ssid' => 'VandizaNet-Hotspot', '_rxRate' => 3000000, '_txRate' => 12000000],
        ['name' => 'bridge-hotspot', 'type' => 'bridge', 'mac-address' => '64:D1:54:00:00:02',
         'comment' => 'Bridge hotspot', '_rxRate' => 12000000, '_txRate' => 54000000],
    ] as $interface) {
        seed_row($state, '/interface', array_merge($interfaceDefaults, $interface));
    }

    seed_row($state, '/queue/simple', [
        'name' => 'hotspot-budi', 'target' => '10.5.50.10/32', 'parent' => 'none',
        'max-limit' => '10M/10M', 'limit-at' => '0/0', 'burst-limit' => '0/0',
        'bytes' => '1073741824/268435456', 'packets' => '802000/301000',
        'disabled' => 'no', 'dynamic' => 'no', 'invalid' => 'no', 'comment' => 'Pelanggan bulanan',
    ]);

    /* Berkas dan log */
    $created = jakarta_now($state)->modify('-1 day')->format('Y-m-d H:i:s');
    foreach ([
        ['name' => 'hotspot', 'type' => 'directory', 'size' => '0', 'creation-time' => $created, 'comment' => ''],
        ['name' => 'hotspot/login.html', 'type' => 'file', 'size' => '18432', 'creation-time' => $created, 'comment' => ''],
        ['name' => 'hotspot/alogin.html', 'type' => 'file', 'size' => '9216', 'creation-time' => $created, 'comment' => ''],
        ['name' => 'hotspot/status.html', 'type' => 'file', 'size' => '12288', 'creation-time' => $created, 'comment' => ''],
        ['name' => 'mikhmon-backup-awal.backup', 'type' => 'file', 'size' => '51200', 'creation-time' => $created, 'comment' => ''],
    ] as $file) {
        seed_row($state, '/file', $file);
    }

    seed_row($state, '/system/routerboard', [
        'routerboard' => 'yes', 'model' => 'hAP ac2', 'serial-number' => 'MOCK1234567',
        'firmware-type' => 'ipq4000L', 'factory-firmware' => '7.15',
        'current-firmware' => '7.25.3', 'upgrade-firmware' => '7.25.3',
    ]);
    foreach (['routeros', 'wireless'] as $package) {
        seed_row($state, '/system/package', [
            'name' => $package, 'version' => '7.25.3',
            'build-time' => '2026-12-01 09:00:00', 'scheduled' => '', 'disabled' => 'no',
        ]);
    }

    $now = jakarta_now($state);
    foreach ([
        [3600, 'system,info', 'router rebooted'],
        [3540, 'interface,info', 'ether1 link up (speed 1G, full duplex)'],
        [3480, 'dhcp,info', 'dhcp-hotspot assigned 10.5.50.23 to A4:5E:60:01:02:03'],
        [3420, 'hotspot,info,debug', 'demo (10.5.50.23): logged in'],
        [1800, 'hotspot,info,debug', 'AB3K9XYZ (10.5.50.24): logged in'],
        [900, 'hotspot,info,debug', 'budi (10.5.50.10): logged in'],
        [300, 'dhcp,info', 'dhcp-hotspot assigned 10.5.50.31 to 3C:7A:9F:77:88:99'],
        [60, 'system,info', 'user api logged in from 127.0.0.1 via api'],
    ] as [$age, $topics, $message]) {
        $id = '*' . strtoupper(dechex($state['collections']['/log']['next']++));
        $state['collections']['/log']['rows'][$id] = [
            '.id' => $id,
            'time' => $now->modify("-$age seconds")->format('H:i:s'),
            'topics' => $topics,
            'message' => $message,
        ];
    }

    return $state;
}

/* ------------------------------------------------------------------ */
/* Query, proplist, dan baris dinamis                                  */
/* ------------------------------------------------------------------ */

function parse_words(array $words): array
{
    $args = [];
    $queries = [];
    foreach (array_slice($words, 1) as $word) {
        if (str_starts_with($word, '=')) {
            $parts = explode('=', substr($word, 1), 2);
            $args[$parts[0]] = $parts[1] ?? '';
        } elseif (str_starts_with($word, '?')) {
            $queries[] = substr($word, 1);
        }
    }
    return [$args, $queries];
}

function normalize_bool(string $value): string
{
    return match (strtolower($value)) {
        'true' => 'yes',
        'false' => 'no',
        default => strtolower($value),
    };
}

function query_matches(array $row, array $queries): bool
{
    $result = null;
    $combineOr = false;
    $negate = false;
    foreach ($queries as $query) {
        if ($query === '#&') { $combineOr = false; continue; }
        if ($query === '#|') { $combineOr = true; continue; }
        if ($query === '#!') { $negate = true; continue; }

        if (preg_match('/^([<>-]?)([^=]+)(?:=(.*))?$/s', $query, $m) !== 1) {
            $match = false;
        } else {
            [, $op, $key] = $m;
            $expected = $m[3] ?? null;
            $actual = $row[$key] ?? null;
            if ($expected === null) {
                $match = $op === '-'
                    ? ($actual === null || $actual === '')
                    : ($actual !== null && $actual !== '');
            } elseif ($actual === null) {
                $match = false;
            } elseif ($key === 'topics') {
                $have = array_map('trim', explode(',', $actual));
                $want = array_map('trim', explode(',', $expected));
                $match = array_diff($want, $have) === [];
            } elseif ($op === '<' || $op === '>') {
                $cmp = is_numeric($actual) && is_numeric($expected)
                    ? ((float)$actual <=> (float)$expected)
                    : strcmp($actual, $expected);
                $match = $op === '<' ? $cmp < 0 : $cmp > 0;
            } else {
                $match = normalize_bool($actual) === normalize_bool($expected);
                if ($op === '-') {
                    $match = !$match;
                }
            }
        }
        if ($negate) {
            $match = !$match;
            $negate = false;
        }
        $result = $result === null ? $match : ($combineOr ? ($result || $match) : ($result && $match));
        $combineOr = false;
    }
    return $result ?? true;
}

function apply_proplist(array $row, array $args): array
{
    $visible = array_filter($row, static fn($key) => !str_starts_with((string)$key, '_'), ARRAY_FILTER_USE_KEY);
    if (!isset($args['.proplist']) || $args['.proplist'] === '') {
        return $visible;
    }
    $out = [];
    foreach (explode(',', $args['.proplist']) as $key) {
        $key = trim($key);
        if (array_key_exists($key, $visible)) {
            $out[$key] = $visible[$key];
        }
    }
    return $out;
}

function dynamic_row(array $state, string $path, array $row, array $args): array
{
    $elapsed = max(0, time() - $state['startedAt']);
    if ($path === '/interface' || str_starts_with($path, '/interface/')) {
        $row['running'] = ($row['disabled'] ?? 'no') === 'yes' ? 'no' : ($row['_link'] ?? 'yes');
        $wantsStats = array_key_exists('stats', $args)
            || (isset($args['.proplist']) && preg_match('/(rx|tx)-(byte|packet|error|drop)/', $args['.proplist']) === 1);
        if ($wantsStats) {
            $active = $row['running'] === 'yes';
            $rxBytes = (int)($row['_rxByteBase'] ?? 0) + ($active ? intdiv($elapsed * (int)($row['_rxRate'] ?? 0), 8) : 0);
            $txBytes = (int)($row['_txByteBase'] ?? 0) + ($active ? intdiv($elapsed * (int)($row['_txRate'] ?? 0), 8) : 0);
            $row['rx-byte'] = (string)$rxBytes;
            $row['tx-byte'] = (string)$txBytes;
            $row['rx-packet'] = (string)((int)($row['_rxPacketBase'] ?? 0) + ($active ? $elapsed * 900 : 0));
            $row['tx-packet'] = (string)((int)($row['_txPacketBase'] ?? 0) + ($active ? $elapsed * 1400 : 0));
            $row['rx-error'] = '0';
            $row['tx-error'] = '0';
            $row['rx-drop'] = '0';
            $row['tx-drop'] = '0';
            $row['tx-queue-drop'] = '0';
            $row['fp-rx-byte'] = $row['rx-byte'];
            $row['fp-tx-byte'] = $row['tx-byte'];
            $row['fp-rx-packet'] = $row['rx-packet'];
            $row['fp-tx-packet'] = $row['tx-packet'];
        }
    }
    if ($path === '/ip/hotspot/active') {
        $row['uptime'] = fmt_duration((int)($row['_uptimeBase'] ?? 0) + $elapsed);
        $row['bytes-in'] = (string)((int)($row['bytes-in'] ?? 0) + $elapsed * (int)($row['_bytesInRate'] ?? 0));
        $row['bytes-out'] = (string)((int)($row['bytes-out'] ?? 0) + $elapsed * (int)($row['_bytesOutRate'] ?? 0));
    }
    return $row;
}

/* ------------------------------------------------------------------ */
/* Efek samping antar koleksi                                          */
/* ------------------------------------------------------------------ */

function sync_host_bypass(array &$state): void
{
    $bindings = $state['collections']['/ip/hotspot/ip-binding']['rows'];
    foreach ($state['collections']['/ip/hotspot/host']['rows'] as $hostId => $host) {
        $bypassed = 'no';
        foreach ($bindings as $binding) {
            if (($binding['type'] ?? '') !== 'bypassed' || ($binding['disabled'] ?? 'no') === 'yes') {
                continue;
            }
            $macMatches = ($binding['mac-address'] ?? '') !== ''
                && strcasecmp($binding['mac-address'], $host['mac-address'] ?? '') === 0;
            $addressMatches = ($binding['address'] ?? '') !== ''
                && ($binding['address'] ?? '') === ($host['address'] ?? '');
            if ($macMatches || $addressMatches) {
                $bypassed = 'yes';
                break;
            }
        }
        $state['collections']['/ip/hotspot/host']['rows'][$hostId]['bypassed'] = $bypassed;
    }
}

function unauthorize_host(array &$state, array $active): void
{
    foreach ($state['collections']['/ip/hotspot/host']['rows'] as $hostId => $host) {
        $sameMac = ($active['mac-address'] ?? '') !== ''
            && strcasecmp($active['mac-address'], $host['mac-address'] ?? '') === 0;
        $sameAddress = ($active['address'] ?? '') !== ''
            && ($active['address'] ?? '') === ($host['address'] ?? '');
        if ($sameMac || $sameAddress) {
            $state['collections']['/ip/hotspot/host']['rows'][$hostId]['authorized'] = 'no';
        }
    }
}

function rebuild_indexes(array &$state): void
{
    $state['userIndex'] = [];
    foreach ($state['collections']['/ip/hotspot/user']['rows'] as $id => $row) {
        $state['userIndex'][strtolower($row['name'] ?? '') . '|' . strtolower($row['server'] ?? 'all')] = $id;
    }
    $state['profileIndex'] = [];
    foreach ($state['collections']['/ip/hotspot/user/profile']['rows'] as $id => $row) {
        $state['profileIndex'][strtolower($row['name'] ?? '')] = $id;
    }
}

/* ------------------------------------------------------------------ */
/* Penanganan perintah                                                 */
/* ------------------------------------------------------------------ */

function collection_defaults(string $path, array $args): array
{
    return match ($path) {
        '/ip/hotspot/user' => [
            'server' => 'all', 'password' => '', 'profile' => 'default', 'mac-address' => '',
            'limit-uptime' => '', 'limit-bytes-in' => '0', 'limit-bytes-out' => '0',
            'limit-bytes-total' => '0', 'uptime' => '00:00:00', 'bytes-in' => '0',
            'bytes-out' => '0', 'packets-in' => '0', 'packets-out' => '0',
            'dynamic' => 'no', 'disabled' => 'no', 'comment' => '',
        ],
        '/ip/hotspot/user/profile' => [
            'address-pool' => 'none', 'idle-timeout' => 'none', 'keepalive-timeout' => '2m',
            'status-autorefresh' => '1m', 'shared-users' => '1', 'mac-cookie-timeout' => '3d',
            'rate-limit' => '', 'session-timeout' => '', 'transparent-proxy' => 'no',
            'open-status-page' => 'always', 'advertise' => 'no', 'on-login' => '', 'comment' => '',
        ],
        '/ip/hotspot/active' => [
            'server' => 'hotspot1', 'user' => '', 'address' => '', 'mac-address' => '',
            'uptime' => '00:00:00', 'idle-time' => '00:00:00', 'session-time-left' => '',
            'bytes-in' => '0', 'bytes-out' => '0', 'packets-in' => '0', 'packets-out' => '0',
            'radius' => 'no', 'login-by' => 'http-chap', 'comment' => '',
            '_uptimeBase' => 0, '_bytesInRate' => 12000, '_bytesOutRate' => 48000,
        ],
        '/ip/hotspot/host' => [
            'server' => 'hotspot1', 'mac-address' => '', 'address' => '', 'to-address' => '',
            'uptime' => '00:00:00', 'idle-time' => '00:00:00', 'bytes-in' => '0',
            'bytes-out' => '0', 'packets-in' => '0', 'packets-out' => '0', 'dhcp' => 'yes',
            'static' => 'no', 'authorized' => 'no', 'bypassed' => 'no', 'comment' => '',
        ],
        '/ip/hotspot/ip-binding' => [
            'mac-address' => '', 'address' => '', 'to-address' => '', 'server' => 'all',
            'type' => 'regular', 'disabled' => 'no', 'comment' => '',
        ],
        '/ip/dhcp-server/lease' => [
            'address' => '', 'mac-address' => '', 'client-id' => '', 'address-lists' => '',
            'server' => 'dhcp-hotspot', 'dhcp-option' => '', 'status' => 'bound',
            'expires-after' => '23:59:59', 'last-seen' => '00:00:00', 'active-address' => '',
            'active-mac-address' => '', 'active-client-id' => '', 'active-server' => 'dhcp-hotspot',
            'host-name' => '', 'dynamic' => 'yes', 'blocked' => 'no', 'disabled' => 'no',
            'radius' => 'no', 'comment' => '',
        ],
        '/ip/address' => [
            'address' => '', 'network' => '', 'interface' => '', 'actual-interface' => '',
            'dynamic' => 'no', 'disabled' => 'no', 'invalid' => 'no', 'comment' => '',
        ],
        '/ip/pool' => ['name' => '', 'ranges' => '', 'next-pool' => 'none', 'comment' => ''],
        '/queue/simple' => [
            'name' => '', 'target' => '', 'parent' => 'none', 'max-limit' => '0/0',
            'limit-at' => '0/0', 'burst-limit' => '0/0', 'bytes' => '0/0', 'packets' => '0/0',
            'disabled' => 'no', 'dynamic' => 'no', 'invalid' => 'no', 'comment' => '',
        ],
        default => ['comment' => ''],
    };
}

function resolve_target_ids(array $state, string $path, array $args): ?array
{
    $rows = $state['collections'][$path]['rows'];
    $ids = [];
    if (!empty($args['.id'])) {
        $ids = array_map('trim', explode(',', $args['.id']));
    } elseif (isset($args['numbers']) && $args['numbers'] !== '') {
        $ordered = array_keys($rows);
        foreach (explode(',', $args['numbers']) as $number) {
            $index = (int)trim($number);
            if (!isset($ordered[$index])) {
                return null;
            }
            $ids[] = $ordered[$index];
        }
    } elseif (!empty($args['name'])) {
        foreach ($rows as $id => $row) {
            if (($row['name'] ?? null) === $args['name'] || ($row['user'] ?? null) === $args['name']) {
                $ids[] = $id;
                break;
            }
        }
    }
    if ($ids === []) {
        return null;
    }
    foreach ($ids as $id) {
        if (!isset($rows[$id])) {
            return null;
        }
    }
    return $ids;
}

function handle_collection(array &$state, string $path, string $verb, array $args, array $queries, array &$stats): array
{
    $collection = &$state['collections'][$path];
    if (!in_array($verb, $collection['verbs'], true)) {
        return trap_sentence("no such command or directory ($verb)");
    }

    if ($verb === 'print') {
        $rows = [];
        foreach ($collection['rows'] as $row) {
            if ($path === '/interface/ethernet' && ($row['type'] ?? '') !== 'ether') continue;
            if ($path === '/interface/wireless' && ($row['type'] ?? '') !== 'wlan') continue;
            $dynamic = dynamic_row($state, $path, $row, $args);
            if (query_matches($dynamic, $queries)) {
                $rows[] = $dynamic;
            }
        }
        if (array_key_exists('count-only', $args)) {
            return [done_sentence((string)count($rows))];
        }
        $sentences = array_map(
            static fn(array $row): array => re_sentence(apply_proplist($row, $args)),
            $rows
        );
        $sentences[] = done_sentence();
        return $sentences;
    }

    if ($verb === 'monitor-traffic') {
        $names = array_filter(array_map('trim', explode(',', $args['interface'] ?? '')));
        if ($names === [] && !empty($args['.id'])) {
            $names = array_map('trim', explode(',', $args['.id']));
        }
        if ($names === []) {
            return trap_sentence('missing interface');
        }
        $sentences = [];
        foreach ($names as $name) {
            $found = null;
            foreach ($collection['rows'] as $id => $row) {
                if ($id === $name || ($row['name'] ?? '') === $name) {
                    $found = $row;
                    break;
                }
            }
            if ($found === null) {
                return trap_sentence('no such item');
            }
            $running = ($found['disabled'] ?? 'no') !== 'yes' && ($found['_link'] ?? 'yes') === 'yes';
            $wave = 0.75 + 0.25 * sin(time() / 7 + crc32($found['name']) % 10);
            $rx = $running ? (int)round((int)($found['_rxRate'] ?? 0) * $wave) : 0;
            $tx = $running ? (int)round((int)($found['_txRate'] ?? 0) * (1.25 - 0.25 * sin(time() / 9))) : 0;
            $sentences[] = re_sentence([
                'name' => $found['name'],
                'rx-bits-per-second' => (string)$rx,
                'tx-bits-per-second' => (string)$tx,
                'rx-packets-per-second' => (string)intdiv($rx, 8000),
                'tx-packets-per-second' => (string)intdiv($tx, 8000),
                'fp-rx-bits-per-second' => (string)$rx,
                'fp-tx-bits-per-second' => (string)$tx,
                'fp-rx-packets-per-second' => (string)intdiv($rx, 8000),
                'fp-tx-packets-per-second' => (string)intdiv($tx, 8000),
            ]);
        }
        // Mock selalu mengirim satu sampel lalu selesai, baik dengan =once=
        // maupun tanpa, agar klien test tidak menggantung menunggu stream.
        $sentences[] = done_sentence();
        return $sentences;
    }

    if ($verb === 'add') {
        $values = $args;
        unset($values['.id'], $values['numbers'], $values['.tag'], $values['.proplist']);
        $row = array_merge(collection_defaults($path, $args), $values);

        if ($path === '/ip/hotspot/user') {
            if (($row['name'] ?? '') === '') {
                return trap_sentence('failure: name required');
            }
            $key = strtolower($row['name']) . '|' . strtolower($row['server'] ?: 'all');
            if (isset($state['userIndex'][$key])) {
                return trap_sentence('failure: already have user with this name for this server');
            }
        }
        if ($path === '/ip/hotspot/user/profile') {
            if (($row['name'] ?? '') === '') {
                return trap_sentence('failure: name required');
            }
            if (isset($state['profileIndex'][strtolower($row['name'])])) {
                return trap_sentence('failure: already have profile with this name');
            }
        }
        if ($path === '/ip/hotspot/ip-binding') {
            if (($row['mac-address'] ?? '') === '' && ($row['address'] ?? '') === '') {
                return trap_sentence('failure: mac-address or address required');
            }
            if (!in_array($row['type'], ['bypassed', 'blocked', 'regular'], true)) {
                return trap_sentence('failure: invalid type');
            }
            if (($row['to-address'] ?? '') === '' && ($row['address'] ?? '') !== '') {
                $row['to-address'] = $row['address'];
            }
        }
        if ($path === '/ip/dhcp-server/lease' && (($row['address'] ?? '') === '' || ($row['mac-address'] ?? '') === '')) {
            return trap_sentence('failure: address and mac-address required');
        }
        if ($path === '/ip/hotspot/host' && ($row['to-address'] ?? '') === '') {
            $row['to-address'] = $row['address'] ?? '';
        }
        if ($path === '/ip/dhcp-server/lease') {
            if (($row['active-address'] ?? '') === '') $row['active-address'] = $row['address'];
            if (($row['active-mac-address'] ?? '') === '') $row['active-mac-address'] = $row['mac-address'];
        }

        $id = '*' . strtoupper(dechex($collection['next']++));
        $collection['rows'][$id] = ['.id' => $id] + $row;
        if ($path === '/ip/hotspot/user') {
            $state['userIndex'][strtolower($row['name']) . '|' . strtolower($row['server'] ?: 'all')] = $id;
            $stats['users']++;
        }
        if ($path === '/ip/hotspot/user/profile') {
            $state['profileIndex'][strtolower($row['name'])] = $id;
            $stats['profiles']++;
        }
        if ($path === '/ip/hotspot/ip-binding' || $path === '/ip/hotspot/host') {
            sync_host_bypass($state);
        }
        if ($path === '/ip/hotspot/active') {
            $hostExists = false;
            foreach ($state['collections']['/ip/hotspot/host']['rows'] as $hostId => $host) {
                if (strcasecmp($host['mac-address'] ?? '', $row['mac-address'] ?? '') === 0
                    || ($row['address'] ?? '') !== '' && ($host['address'] ?? '') === $row['address']) {
                    $state['collections']['/ip/hotspot/host']['rows'][$hostId]['authorized'] = 'yes';
                    $hostExists = true;
                }
            }
            if (!$hostExists && (($row['mac-address'] ?? '') !== '' || ($row['address'] ?? '') !== '')) {
                seed_row($state, '/ip/hotspot/host', array_merge(collection_defaults('/ip/hotspot/host', []), [
                    'server' => $row['server'], 'mac-address' => $row['mac-address'],
                    'address' => $row['address'], 'to-address' => $row['address'], 'authorized' => 'yes',
                ]));
            }
            sync_host_bypass($state);
            add_log($state, 'hotspot,info,debug', ($row['user'] ?: 'unknown') . ' (' . ($row['address'] ?: '-') . '): logged in');
        }
        return [done_sentence($id)];
    }

    $ids = resolve_target_ids($state, $path, $args);
    if ($ids === null) {
        return trap_sentence('no such item');
    }

    if ($verb === 'remove') {
        foreach ($ids as $id) {
            $row = $collection['rows'][$id];
            if ($path === '/ip/hotspot/user/profile' && ($row['name'] ?? '') === 'default') {
                return trap_sentence('failure: cannot remove default profile');
            }
            if ($path === '/file' && ($row['type'] ?? '') === 'directory') {
                return trap_sentence('failure: cannot remove directory');
            }
        }
        foreach ($ids as $id) {
            $row = $collection['rows'][$id];
            unset($collection['rows'][$id]);
            if ($path === '/ip/hotspot/active') {
                unauthorize_host($state, $row);
                add_log($state, 'hotspot,info,debug', ($row['user'] ?: 'unknown') . ' (' . ($row['address'] ?: '-') . '): logged out');
            }
            if ($path === '/ip/hotspot/user') {
                foreach ($state['collections']['/ip/hotspot/active']['rows'] as $activeId => $active) {
                    if (($active['user'] ?? '') === ($row['name'] ?? '')) {
                        unset($state['collections']['/ip/hotspot/active']['rows'][$activeId]);
                        unauthorize_host($state, $active);
                    }
                }
            }
            if ($path === '/ip/dhcp-server/lease') {
                add_log($state, 'dhcp,info', 'lease ' . ($row['address'] ?? '') . ' removed');
            }
        }
        if ($path === '/ip/hotspot/user' || $path === '/ip/hotspot/user/profile') {
            rebuild_indexes($state);
        }
        if ($path === '/ip/hotspot/ip-binding') {
            sync_host_bypass($state);
        }
        return [done_sentence()];
    }

    if ($verb === 'make-static') {
        foreach ($ids as $id) {
            $collection['rows'][$id]['dynamic'] = 'no';
            add_log($state, 'dhcp,info', 'lease ' . ($collection['rows'][$id]['address'] ?? '') . ' made static');
        }
        return [done_sentence()];
    }

    if ($verb === 'enable' || $verb === 'disable') {
        foreach ($ids as $id) {
            $collection['rows'][$id]['disabled'] = $verb === 'disable' ? 'yes' : 'no';
            if ($path === '/ip/hotspot/user') {
                add_log($state, 'hotspot,info', 'user ' . ($collection['rows'][$id]['name'] ?? '') . ' ' . ($verb === 'disable' ? 'disabled' : 'enabled'));
            }
        }
        if ($path === '/ip/hotspot/ip-binding') {
            sync_host_bypass($state);
        }
        return [done_sentence()];
    }

    if ($verb === 'set') {
        $values = $args;
        unset($values['.id'], $values['numbers'], $values['.tag'], $values['.proplist']);
        // set dengan =name= sebagai penunjuk target tidak ikut mengganti nama
        // kecuali target juga disebut lewat .id atau numbers.
        if (empty($args['.id']) && !isset($args['numbers'])) {
            unset($values['name']);
        }
        if ($path === '/ip/hotspot/ip-binding' && isset($values['type'])
            && !in_array($values['type'], ['bypassed', 'blocked', 'regular'], true)) {
            return trap_sentence('failure: invalid type');
        }
        foreach ($ids as $id) {
            foreach ($values as $key => $value) {
                $collection['rows'][$id][$key] = $value;
            }
            if ($path === '/ip/hotspot/user' && isset($values['disabled'])) {
                add_log($state, 'hotspot,info', 'user ' . ($collection['rows'][$id]['name'] ?? '')
                    . ' ' . ($values['disabled'] === 'yes' ? 'disabled' : 'enabled'));
            }
        }
        if ($path === '/ip/hotspot/user' || $path === '/ip/hotspot/user/profile') {
            rebuild_indexes($state);
        }
        if ($path === '/ip/hotspot/ip-binding' || $path === '/ip/hotspot/host') {
            sync_host_bypass($state);
        }
        return [done_sentence()];
    }

    return trap_sentence("no such command or directory ($verb)");
}

function system_row(array $state, string $command): ?array
{
    $elapsed = max(0, time() - $state['startedAt']);
    return match ($command) {
        '/system/resource/print' => [
            'uptime' => fmt_duration(3 * 86400 + 4 * 3600 + 12 * 60 + $elapsed),
            'version' => '7.25.3 (stable)',
            'build-time' => '2026-12-01 09:00:00',
            'factory-software' => '7.15',
            'free-memory' => (string)(201326592 - ($elapsed % 60) * 1024),
            'total-memory' => '268435456',
            'cpu' => 'ARMv7',
            'cpu-count' => '4',
            'cpu-frequency' => '716',
            'cpu-load' => (string)(7 + ($elapsed % 9)),
            'free-hdd-space' => '134217728',
            'total-hdd-space' => '268435456',
            'write-sect-since-reboot' => (string)(12000 + $elapsed),
            'write-sect-total' => (string)(480000 + $elapsed),
            'bad-blocks' => '0',
            'architecture-name' => 'arm',
            'board-name' => 'hAP ac2',
            'platform' => 'MikroTik',
        ],
        '/system/identity/print' => ['name' => $state['identity']],
        '/system/clock/print' => (static function () use ($state): array {
            $now = jakarta_now($state);
            return [
                'time' => $now->format('H:i:s'),
                'date' => $now->format('Y-m-d'),
                'time-zone-autodetect' => 'no',
                'time-zone-name' => $state['timeZone'],
                'gmt-offset' => $now->format('P'),
                'dst-active' => 'no',
            ];
        })(),
        default => null,
    };
}

function handle_command(array &$state, array $words, array &$stats, $requiredPassword): array
{
    $command = rtrim(strtolower($words[0]), '/');
    if ($command === '') {
        $command = '/';
    }
    [$args, $queries] = parse_words($words);

    if ($command === '/login') {
        if (!isset($args['name'])) {
            // Login gaya lama RouterOS sebelum 6.43: kirim challenge dulu.
            return [['!done', '=ret=' . bin2hex(random_bytes(16))]];
        }
        if ($args['name'] === ''
            || ($requiredPassword !== false && $requiredPassword !== ''
                && !hash_equals((string)$requiredPassword, (string)($args['password'] ?? '')))) {
            return trap_sentence('invalid user name or password (6)');
        }
        $stats['logins']++;
        return [done_sentence()];
    }
    if ($command === '/quit' || $command === '/cancel') {
        return [done_sentence()];
    }

    $systemRow = system_row($state, $command);
    if ($systemRow !== null) {
        if (array_key_exists('count-only', $args)) {
            return [done_sentence('1')];
        }
        return [re_sentence(apply_proplist($systemRow, $args)), done_sentence()];
    }
    if ($command === '/system/identity/set') {
        if (($args['name'] ?? '') === '') {
            return trap_sentence('failure: name required');
        }
        $state['identity'] = $args['name'];
        add_log($state, 'system,info', 'identity changed to ' . $args['name']);
        return [done_sentence()];
    }
    if ($command === '/system/clock/set') {
        if (!empty($args['time-zone-name'])) {
            try {
                new DateTimeZone($args['time-zone-name']);
                $state['timeZone'] = $args['time-zone-name'];
            } catch (Throwable) {
                return trap_sentence('failure: invalid time-zone-name');
            }
        }
        if (!empty($args['time']) || !empty($args['date'])) {
            $now = jakarta_now($state);
            $date = $args['date'] ?? $now->format('Y-m-d');
            $time = $args['time'] ?? $now->format('H:i:s');
            $target = DateTimeImmutable::createFromFormat(
                'Y-m-d H:i:s',
                "$date $time",
                new DateTimeZone($state['timeZone'])
            );
            if ($target === false) {
                return trap_sentence('failure: invalid date or time');
            }
            $state['clockOffset'] = $target->getTimestamp() - time();
        }
        return [done_sentence()];
    }
    if ($command === '/system/backup/save') {
        $name = trim((string)($args['name'] ?? ''));
        if ($name === '') {
            $name = 'MikroTik-' . jakarta_now($state)->format('Ymd-His');
        }
        if (!str_ends_with(strtolower($name), '.backup')) {
            $name .= '.backup';
        }
        $now = jakarta_now($state)->format('Y-m-d H:i:s');
        $found = null;
        foreach ($state['collections']['/file']['rows'] as $id => $row) {
            if (($row['name'] ?? '') === $name) {
                $found = $id;
                break;
            }
        }
        if ($found !== null) {
            $state['collections']['/file']['rows'][$found]['size'] = '53248';
            $state['collections']['/file']['rows'][$found]['creation-time'] = $now;
        } else {
            seed_row($state, '/file', [
                'name' => $name, 'type' => 'file', 'size' => '53248',
                'creation-time' => $now, 'comment' => '',
            ]);
        }
        add_log($state, 'system,info', 'backup saved: ' . $name);
        return [done_sentence()];
    }

    $slash = strrpos($command, '/');
    if ($slash !== false) {
        $path = substr($command, 0, $slash);
        $verb = substr($command, $slash + 1);
        if (isset($state['collections'][$path])) {
            return handle_collection($state, $path, $verb, $args, $queries, $stats);
        }
    }

    return trap_sentence("no such command or directory ($command)");
}

/* ------------------------------------------------------------------ */
/* Loop koneksi berurutan                                              */
/* ------------------------------------------------------------------ */

$state = initial_state();

while (true) {
    $conn = @stream_socket_accept($server, 3600);
    if (!$conn) {
        if ($maxConnections > 0 && $stats['connections'] >= $maxConnections) {
            break;
        }
        continue;
    }
    $stats['connections']++;
    $writeStats();
    stream_set_timeout($conn, $idleTimeout);
    if (function_exists('socket_import_stream')) {
        $rawSocket = @socket_import_stream($conn);
        if ($rawSocket) {
            @socket_set_option($rawSocket, SOL_TCP, TCP_NODELAY, 1);
        }
    }

    while (true) {
        $words = [];
        $closed = false;
        while (true) {
            $word = read_word($conn);
            if ($word === null) {
                $closed = true;
                break;
            }
            if ($word === '') {
                break;
            }
            $words[] = $word;
        }
        if ($closed) {
            break;
        }
        if ($words === []) {
            continue;
        }
        $before = $stats;
        $sentences = handle_command($state, $words, $stats, $requiredPassword);
        if ($stats !== $before) {
            $writeStats();
        }
        [$args] = parse_words($words);
        if (!reply($conn, $sentences, $args['.tag'] ?? null)) {
            break;
        }
        if (strtolower($words[0]) === '/quit') {
            break;
        }
    }

    fclose($conn);
    $writeStats();
    if ($maxConnections > 0 && $stats['connections'] >= $maxConnections) {
        break;
    }
}

fclose($server);
