<?php
declare(strict_types=1);
/**
 * Uji ke mock RouterOS lokal.
 *
 * Jalankan mock dulu di terminal lain:
 *   php tests/mock_routeros.php 18728 /tmp/mock-stats.json
 *
 * Lalu pilih salah satu:
 *   php tests/routeros_mock.php [jumlah] [port]
 *       Uji batch voucher seperti semula, default 1000 user di port 18728.
 *   php tests/routeros_mock.php self-test [port]
 *       Uji perintah mock: system resource/identity/clock, hotspot
 *       active/host/user/profile, interface print/stats/monitor-traffic,
 *       log, dhcp-server lease, ip-binding, file, dan system backup save.
 *       Termasuk perubahan state disconnect, disable/enable, bypass,
 *       make-static, serta dua koneksi berurutan dengan state yang sama.
 */

if (in_array($argv[1] ?? '', ['self-test', '--self-test'], true)) {
    require dirname(__DIR__) . '/src/routeros.php';

    $port = (int)($argv[2] ?? (getenv('MOCK_ROUTEROS_PORT') ?: 18728));
    $host = getenv('MOCK_ROUTEROS_HOST') ?: '127.0.0.1';
    $suffix = bin2hex(random_bytes(3));
    $pass = 0;
    $fail = 0;
    $check = static function (string $name, bool $ok) use (&$pass, &$fail): void {
        echo ($ok ? 'LULUS ' : 'GAGAL ') . $name . "\n";
        $ok ? $pass++ : $fail++;
    };
    $connect = static function () use ($host, $port): ?RouterOsClient {
        // allowPrivate=true agar self-test tidak bergantung bootstrap aplikasi.
        $client = new RouterOsClient($host, $port, 'api', 'secret', false, true);
        $result = $client->connect();
        if (!$result['ok']) {
            fwrite(STDERR, $result['message'] . "\n");
            return null;
        }
        return $client;
    };
    $rows = static function (RouterOsClient $client, array $words): array {
        $out = [];
        foreach ($client->talk($words) as $row) {
            if (isset($row['!re'])) {
                unset($row['!re']);
                $out[] = $row;
            }
        }
        return $out;
    };
    $ret = static function (RouterOsClient $client, array $words): ?string {
        foreach ($client->talk($words) as $row) {
            if (isset($row['!done']) && isset($row['ret'])) {
                return (string)$row['ret'];
            }
        }
        return null;
    };
    $trapped = static function (array $response): bool {
        foreach ($response as $row) {
            if (isset($row['!trap']) || isset($row['!fatal'])) {
                return true;
            }
        }
        return false;
    };
    $one = static function (RouterOsClient $client, array $words) use ($rows): ?array {
        $found = $rows($client, $words);
        return $found[0] ?? null;
    };

    $client = $connect();
    if ($client === null) {
        fwrite(STDERR, "Mock belum jalan? Jalankan: php tests/mock_routeros.php $port /tmp/mock-stats.json\n");
        exit(1);
    }

    try {
        /* System */
        $resource = $one($client, ['/system/resource/print']);
        $check('system resource print', ($resource['version'] ?? '') !== '' && ($resource['board-name'] ?? '') !== '');
        $identity = $one($client, ['/system/identity/print']);
        $check('system identity print', ($identity['name'] ?? '') !== '');
        $clock = $one($client, ['/system/clock/print']);
        $check('system clock print', preg_match('/^\d{2}:\d{2}:\d{2}$/', $clock['time'] ?? '') === 1
            && ($clock['time-zone-name'] ?? '') !== '');

        /* Profil: add, print query, set */
        $profile = 'Uji-' . $suffix;
        $profileId = $ret($client, ['/ip/hotspot/user/profile/add', '=name=' . $profile,
            '=rate-limit=3M/3M', '=shared-users=1', '=session-timeout=1d 00:00:00']);
        $check('hotspot profile add', $profileId !== null && str_starts_with($profileId, '*'));
        $profileRow = $one($client, ['/ip/hotspot/user/profile/print', '?name=' . $profile]);
        $check('hotspot profile print query', ($profileRow['rate-limit'] ?? '') === '3M/3M');
        $client->talk(['/ip/hotspot/user/profile/set', '=.id=' . $profileId, '=rate-limit=4M/4M']);
        $profileRow = $one($client, ['/ip/hotspot/user/profile/print', '?name=' . $profile]);
        $check('hotspot profile set', ($profileRow['rate-limit'] ?? '') === '4M/4M');

        /* User: add, duplikat trap, disable/enable dua cara */
        $user = 'uji-' . $suffix;
        $userId = $ret($client, ['/ip/hotspot/user/add', '=name=' . $user, '=password=rahasia',
            '=profile=' . $profile, '=server=hotspot1', '=comment=user self-test']);
        $check('hotspot user add', $userId !== null && str_starts_with($userId, '*'));
        $duplicate = $client->talk(['/ip/hotspot/user/add', '=name=' . $user,
            '=password=rahasia', '=profile=' . $profile, '=server=hotspot1']);
        $check('hotspot user add duplikat trap', $trapped($duplicate));
        $userRow = $one($client, ['/ip/hotspot/user/print', '?name=' . $user]);
        $check('perintah sesudah trap tetap selaras', ($userRow['profile'] ?? '') === $profile);

        $client->talk(['/ip/hotspot/user/set', '=.id=' . $userId, '=disabled=yes']);
        $userRow = $one($client, ['/ip/hotspot/user/print', '?name=' . $user]);
        $check('hotspot user set disabled=yes', ($userRow['disabled'] ?? '') === 'yes');
        $client->talk(['/ip/hotspot/user/enable', '=.id=' . $userId]);
        $userRow = $one($client, ['/ip/hotspot/user/print', '?name=' . $user]);
        $check('hotspot user enable', ($userRow['disabled'] ?? '') === 'no');
        $client->talk(['/ip/hotspot/user/disable', '=.id=' . $userId]);
        $userRow = $one($client, ['/ip/hotspot/user/print', '?name=' . $user]);
        $check('hotspot user disable', ($userRow['disabled'] ?? '') === 'yes');
        $client->talk(['/ip/hotspot/user/set', '=.id=' . $userId, '=disabled=no']);

        /* Active dan host: sesi dibuat, lalu disconnect lewat remove */
        $mac = '02:00:00:' . strtoupper(substr($suffix, 0, 2)) . ':'
            . strtoupper(substr($suffix, 2, 2)) . ':' . strtoupper(substr($suffix, 4, 2));
        $address = '10.5.51.' . (20 + (hexdec(substr($suffix, 0, 2)) % 200));
        $activeId = $ret($client, ['/ip/hotspot/active/add', '=user=' . $user,
            '=address=' . $address, '=mac-address=' . $mac, '=server=hotspot1']);
        $activeRow = $one($client, ['/ip/hotspot/active/print', '?user=' . $user]);
        $check('hotspot active add dan print', $activeId !== null && ($activeRow['address'] ?? '') === $address);
        $activeCount = $ret($client, ['/ip/hotspot/active/print', '=count-only=']);
        $check('hotspot active print count-only', $activeCount !== null && (int)$activeCount >= 1);
        $hostRow = $one($client, ['/ip/hotspot/host/print', '?mac-address=' . $mac]);
        $check('hotspot host print authorized', ($hostRow['authorized'] ?? '') === 'yes');
        $client->talk(['/ip/hotspot/active/remove', '=.id=' . $activeId]);
        $check('hotspot active remove disconnect',
            $one($client, ['/ip/hotspot/active/print', '?user=' . $user]) === null);
        $hostRow = $one($client, ['/ip/hotspot/host/print', '?mac-address=' . $mac]);
        $check('host tidak authorized sesudah disconnect', ($hostRow['authorized'] ?? '') === 'no');

        /* Interface dan log */
        $interfaces = $rows($client, ['/interface/print']);
        $check('interface print', count($interfaces) >= 3
            && in_array('ether1', array_column($interfaces, 'name'), true));
        $ether = $one($client, ['/interface/print', '=stats=', '?name=ether1']);
        $check('interface print stats', isset($ether['rx-byte'], $ether['tx-byte'])
            && (int)$ether['rx-byte'] > 0);
        $traffic = $one($client, ['/interface/monitor-traffic', '=interface=ether1', '=once=']);
        $check('interface monitor-traffic once', isset($traffic['rx-bits-per-second'], $traffic['tx-bits-per-second']));
        $logs = $rows($client, ['/log/print']);
        $check('log print', $logs !== [] && isset($logs[0]['topics'], $logs[0]['message']));
        $hotspotLogs = $rows($client, ['/log/print', '?topics=hotspot']);
        $check('log print filter topics', $hotspotLogs !== []);

        /* DHCP lease: add, make-static, remove */
        $leaseId = $ret($client, ['/ip/dhcp-server/lease/add', '=address=' . $address,
            '=mac-address=' . $mac, '=host-name=self-test', '=server=dhcp-hotspot']);
        $leaseRow = $one($client, ['/ip/dhcp-server/lease/print', '?mac-address=' . $mac]);
        $check('dhcp lease add dan print', $leaseId !== null && ($leaseRow['dynamic'] ?? '') === 'yes');
        $client->talk(['/ip/dhcp-server/lease/make-static', '=.id=' . $leaseId]);
        $leaseRow = $one($client, ['/ip/dhcp-server/lease/print', '?mac-address=' . $mac]);
        $check('dhcp lease make-static', ($leaseRow['dynamic'] ?? '') === 'no');
        $client->talk(['/ip/dhcp-server/lease/remove', '=.id=' . $leaseId]);
        $check('dhcp lease remove',
            $one($client, ['/ip/dhcp-server/lease/print', '?mac-address=' . $mac]) === null);

        /* IP binding bypass mengubah state host */
        $bindingId = $ret($client, ['/ip/hotspot/ip-binding/add', '=mac-address=' . $mac,
            '=address=' . $address, '=type=bypassed', '=comment=self-test bypass']);
        $hostRow = $one($client, ['/ip/hotspot/host/print', '?mac-address=' . $mac]);
        $check('ip-binding add bypassed', $bindingId !== null && ($hostRow['bypassed'] ?? '') === 'yes');
        $client->talk(['/ip/hotspot/ip-binding/set', '=.id=' . $bindingId, '=disabled=yes']);
        $hostRow = $one($client, ['/ip/hotspot/host/print', '?mac-address=' . $mac]);
        $check('ip-binding set disabled melepas bypass', ($hostRow['bypassed'] ?? '') === 'no');
        $client->talk(['/ip/hotspot/ip-binding/enable', '=.id=' . $bindingId]);
        $hostRow = $one($client, ['/ip/hotspot/host/print', '?mac-address=' . $mac]);
        $check('ip-binding enable mengembalikan bypass', ($hostRow['bypassed'] ?? '') === 'yes');
        $client->talk(['/ip/hotspot/ip-binding/remove', '=.id=' . $bindingId]);
        $hostRow = $one($client, ['/ip/hotspot/host/print', '?mac-address=' . $mac]);
        $check('ip-binding remove melepas bypass', ($hostRow['bypassed'] ?? '') === 'no'
            && $one($client, ['/ip/hotspot/ip-binding/print', '?mac-address=' . $mac]) === null);

        /* File dan backup */
        $files = $rows($client, ['/file/print']);
        $check('file print', in_array('hotspot/login.html', array_column($files, 'name'), true));
        $backupName = 'self-test-' . $suffix;
        $backup = $client->talk(['/system/backup/save', '=name=' . $backupName, '=dont-encrypt=yes']);
        $backupFile = $one($client, ['/file/print', '?name=' . $backupName . '.backup']);
        $check('system backup save membuat berkas', !$trapped($backup) && $backupFile !== null
            && (int)($backupFile['size'] ?? 0) > 0);

        /* User penanda untuk membuktikan state antar koneksi */
        $marker = 'penanda-' . $suffix;
        $markerId = $ret($client, ['/ip/hotspot/user/add', '=name=' . $marker,
            '=password=rahasia', '=profile=' . $profile, '=server=hotspot1']);
        $check('user penanda dibuat di koneksi pertama', $markerId !== null);
    } finally {
        $client->close();
    }

    $second = $connect();
    if ($second === null) {
        $check('koneksi kedua berurutan', false);
    } else {
        try {
            $markerRow = $one($second, ['/ip/hotspot/user/print', '?name=' . $marker]);
            $check('state bertahan di koneksi kedua', $markerRow !== null);
            $second->talk(['/ip/hotspot/user/remove', '=.id=' . $markerId]);
            $second->talk(['/ip/hotspot/user/remove', '=.id=' . $userId]);
            $check('hotspot user remove',
                $one($second, ['/ip/hotspot/user/print', '?name=' . $user]) === null);
            $second->talk(['/ip/hotspot/user/profile/remove', '=.id=' . $profileId]);
            $check('hotspot profile remove',
                $one($second, ['/ip/hotspot/user/profile/print', '?name=' . $profile]) === null);
        } finally {
            $second->close();
        }
    }

    echo "\nHasil self-test mock RouterOS: $pass lulus, $fail gagal\n";
    exit($fail === 0 ? 0 : 1);
}

$qty = max(1, min(5000, (int)($argv[1] ?? 1000)));
$port = (int)($argv[2] ?? 18728);
$tmp = sys_get_temp_dir() . '/mikhmon_router_mock_' . bin2hex(random_bytes(4));
mkdir($tmp . '/tenants', 0770, true);
putenv('MIKHMON_ENV=testing');
putenv('MIKHMON_STORAGE=' . $tmp);
putenv('MIKHMON_APP_KEY=test-app-key-minimal-32-karakter-123456');
putenv('MIKHMON_ALLOW_PRIVATE_ROUTER=1');
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/routeros.php';
require dirname(__DIR__) . '/src/sync.php';

$db = tenant_db(1);
$db->prepare("INSERT INTO routers(name,host,api_port,username,pass_enc,mode,created_at) VALUES(?,?,?,?,?,?,?)")
    ->execute(['Mock', '127.0.0.1', $port, 'api', encrypt_secret('secret'), 'nyata', date('c')]);
$batch = 'mock-batch';
$db->beginTransaction();
$ins = $db->prepare("INSERT INTO vouchers(code,username,password,profile,price,validity,batch,created_at,validity_minutes,sync_status) VALUES(?,?,?,?,?,?,?,?,?,'pending')");
$seen = [];
while (count($seen) < $qty) {
    $code = voucher_code(8);
    if (isset($seen[$code])) continue;
    $seen[$code] = true;
    $ins->execute([$code, $code, $code, 'Harian', 5000, '1 hari', $batch, date('c'), 1440]);
}
enqueue_sync_job($db, 'voucher_batch', ['batch' => $batch]);
$db->commit();
$start = microtime(true);
$result = sync_voucher_batch($db, $batch);
$elapsed = microtime(true) - $start;
$synced = (int)$db->query("SELECT COUNT(*) c FROM vouchers WHERE batch='mock-batch' AND sync_status='synced'")->fetch()['c'];
printf("Sinkronisasi mock RouterOS %d user: %.3f detik, tersinkron %d, hasil %s\n",
    $qty, $elapsed, $synced, $result['message']);
exit(!empty($result['ok']) && $synced === $qty ? 0 : 1);
