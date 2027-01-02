<?php
declare(strict_types=1);
/**
 * Verifikasi atau restore backup Mikhmon.
 *   php scripts/restore.php --verify /path/backup
 *   php scripts/restore.php [--allow-newer] [--no-queue-hold] /path/backup /path/storage-baru
 *   php scripts/restore.php --verify /path/bundle
 *   php scripts/restore.php /path/bundle /path/storage-baru /path/host-baru
 *
 * Bundle dari backup_host.sh diverifikasi utuh lebih dulu, checksum
 * seluruh berkas, backup aplikasi di dalamnya, host/.env termasuk
 * MIKHMON_APP_KEY, dan state agent VPN. Restore bundle menulis storage
 * aplikasi ke tujuan kedua dan salinan host plus vpn-state ke tujuan
 * ketiga yang wajib folder baru, mode 600 untuk .env dan kunci.
 *
 * Restore menolak: path manifest di luar pola aman, symlink, backup tanpa
 * central, versi lebih baru dari aplikasi, checksum atau hitungan tidak
 * cocok, berkas asing, dan tujuan yang sudah berisi apa pun. Penyalinan
 * lewat staging saudara lalu rename atomik, jadi tujuan tidak pernah
 * setengah jadi. Sesudah restore antrean ditahan secara bawaan agar email
 * dan sinkronisasi lama tidak terkirim ulang sebelum operator memeriksa.
 * Laporan isi ditulis ke RESTORE-REPORT.json di storage hasil restore.
 */
require __DIR__ . '/backup_lib.php';

$verifyOnly = false;
$allowNewer = false;
$queueHold = true;
$positional = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--verify') $verifyOnly = true;
    elseif ($arg === '--allow-newer') $allowNewer = true;
    elseif ($arg === '--no-queue-hold') $queueHold = false;
    elseif (str_starts_with($arg, '--')) bk_fail("Argumen tidak dikenal: $arg", 2);
    else $positional[] = $arg;
}
$backup = $positional[0] ?? '';
$target = $positional[1] ?? '';
$hostTarget = $positional[2] ?? '';
if ($backup === '') bk_fail('Folder backup wajib diisi.', 2);

$bundleReport = null;
$bundleDir = '';
if (is_file($backup . '/bundle-manifest.txt')) {
    try {
        [$innerBackup, $bundleReport] = bk_verify_bundle($backup);
    } catch (Throwable $ex) {
        bk_fail('Bundle tidak valid: ' . $ex->getMessage());
    }
    echo 'Bundle valid: ' . json_encode($bundleReport, JSON_UNESCAPED_SLASHES) . "\n";
    $bundleDir = $backup;
    $backup = $innerBackup;
}

try {
    [$manifest, $report] = bk_verify_backup($backup, $allowNewer);
} catch (Throwable $ex) {
    bk_fail('Backup tidak valid: ' . $ex->getMessage());
}
echo 'Backup valid: ' . $report['files'] . ' berkas, ' . $report['tenants']
    . ' tenant, versi ' . $report['version'] . ', commit ' . $report['git_commit']
    . ', dibuat ' . $report['created_at'] . ".\n";
echo 'Laporan isi: ' . json_encode($report, JSON_UNESCAPED_SLASHES) . "\n";
if ($verifyOnly) exit(0);

if ($target === '') bk_fail('Folder storage tujuan wajib diisi.', 2);
// Tujuan host divalidasi sebelum storage direstore. Bundle yang
// storage-nya sudah terlanjur direstore tetapi tujuan hostnya
// ternyata terisi atau symlink meninggalkan pemulihan setengah jadi.
if ($bundleDir !== '' && $hostTarget !== '') {
    if (is_link($hostTarget)) bk_fail('Tujuan host restore berupa symlink ditolak.', 2);
    if (file_exists($hostTarget)) {
        if (!is_dir($hostTarget)) bk_fail('Tujuan host restore sudah ada dan bukan folder.', 2);
        $isiHost = array_diff(scandir($hostTarget) ?: [], ['.', '..']);
        if ($isiHost !== []) bk_fail('Restore ditolak, folder tujuan host tidak kosong. Pakai folder baru.', 2);
    }
    $hostParent = dirname($hostTarget);
    if (!is_dir($hostParent)) bk_fail("Folder induk tujuan host tidak ada: $hostParent", 2);
    $canonicalHost = rtrim((string)realpath($hostParent), '/') . '/' . basename($hostTarget);
    $canonicalBundle = rtrim((string)realpath($bundleDir), '/');
    $canonicalStorageParent = rtrim((string)realpath(dirname($target)), '/');
    $canonicalStorage = $canonicalStorageParent . '/' . basename($target);
    if ($canonicalHost === $canonicalBundle
        || str_starts_with($canonicalHost, $canonicalBundle . '/')
        || str_starts_with($canonicalBundle, $canonicalHost . '/')
        || $canonicalHost === $canonicalStorage
        || str_starts_with($canonicalHost, $canonicalStorage . '/')
        || str_starts_with($canonicalStorage, $canonicalHost . '/')) {
        bk_fail('Tujuan host tidak boleh berada di dalam bundle atau tujuan storage.', 2);
    }
}
if (is_link($target)) bk_fail('Tujuan restore berupa symlink ditolak.', 2);
if (file_exists($target)) {
    if (!is_dir($target)) bk_fail('Tujuan restore sudah ada dan bukan folder.', 2);
    $isi = array_diff(scandir($target) ?: [], ['.', '..']);
    if ($isi !== []) bk_fail('Restore ditolak, folder tujuan tidak kosong. Pakai folder baru.', 2);
}
$parent = dirname($target);
if (!is_dir($parent)) bk_fail("Folder induk tujuan tidak ada: $parent", 2);
// Tujuan di dalam backup atau backup di dalam tujuan sama sama berbahaya.
$canonicalTarget = rtrim((string)realpath($parent), '/') . '/' . basename($target);
$canonicalBackup = rtrim((string)realpath($backup), '/');
if ($canonicalTarget === $canonicalBackup
    || str_starts_with($canonicalTarget, $canonicalBackup . '/')
    || str_starts_with($canonicalBackup, $canonicalTarget . '/')) {
    bk_fail('Tujuan dan folder backup tidak boleh saling berada di dalam.', 2);
}

$staging = $parent . '/.restore-partial-' . basename($target) . '-'
    . getmypid() . '-' . bin2hex(random_bytes(3));
try {
    if (!mkdir($staging, 0770)) throw new RuntimeException('Staging restore tidak bisa dibuat.');
    mkdir($staging . '/tenants', 0770);
    foreach (array_keys($manifest['files']) as $name) {
        $dest = $staging . '/' . $name;
        if (!is_dir(dirname($dest))) mkdir(dirname($dest), 0770, true);
        $tmp = $dest . '.tmp-' . getmypid();
        if (!copy($backup . '/' . $name, $tmp)) throw new RuntimeException("Gagal menyalin $name");
        bk_fsync($tmp);
        @chmod($tmp, 0660);
        rename($tmp, $dest);
        if (!hash_equals((string)$manifest['files'][$name]['sha256'], (string)hash_file('sha256', $dest))) {
            throw new RuntimeException("Checksum hasil salinan tidak cocok: $name");
        }
    }
    $report['restored_at'] = gmdate('c');
    $report['queue_hold'] = $queueHold;
    bk_atomic_write(
        $staging . '/RESTORE-REPORT.json',
        json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
    );
    if ($queueHold) {
        bk_atomic_write(
            $staging . '/.queue-hold',
            'restore ' . gmdate('c') . " antrean lama ditahan sampai operator melepas\n"
        );
    }
    // Tujuan kosong yang sudah ada dilepas dulu agar rename tetap atomik.
    if (is_dir($target)) {
        $isi = array_diff(scandir($target) ?: [], ['.', '..']);
        if ($isi !== []) throw new RuntimeException('Folder tujuan terisi di tengah restore, dibatalkan.');
        rmdir($target);
    }
    if (!rename($staging, $target)) throw new RuntimeException('Rename hasil restore gagal.');
} catch (Throwable $ex) {
    if (is_dir($staging)) {
        try { bk_delete_tree($staging, $parent); } catch (Throwable) { }
    }
    bk_fail('Restore gagal, tujuan tidak diubah: ' . $ex->getMessage());
}
echo "Restore selesai ke $target\n";
if ($bundleDir !== '') {
    if ($hostTarget === '') {
        echo "Peringatan: state VPN dan host/.env bundle belum direstore, beri folder tujuan ketiga.\n";
    } else {
        if (is_link($hostTarget) || (file_exists($hostTarget)
            && array_diff(scandir($hostTarget) ?: [], ['.', '..']) !== [])) {
            bk_fail('Tujuan host restore wajib folder baru atau kosong.', 2);
        }
        $prevUmask = umask(0077);
        $hostParent = dirname($hostTarget);
        $hostStaging = $hostParent . '/.restore-host-partial-' . basename($hostTarget) . '-'
            . getmypid() . '-' . bin2hex(random_bytes(3));
        $bundleSums = [];
        $bundleSumFile = $bundleDir . '/SHA256SUMS';
        if (is_file($bundleSumFile)) {
            foreach (file($bundleSumFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                if (preg_match('/^([a-f0-9]{64})\s+\.?\/?(.+)$/', trim($line), $m)) {
                    $bundleSums[$m[2]] = $m[1];
                }
            }
        }
        try {
            if (!mkdir($hostStaging, 0700, true)) {
                throw new RuntimeException('Folder staging tujuan host tidak bisa dibuat.');
            }
            @chmod($hostStaging, 0700);
            foreach (['host', 'vpn-state'] as $part) {
                $srcDir = $bundleDir . '/' . $part;
                if (is_link($srcDir)) throw new RuntimeException("Symlink di bundle ditolak: $part");
                if (!is_dir($srcDir)) continue;
                $it = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::SELF_FIRST
                );
                foreach ($it as $file) {
                    $rel = $part . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($srcDir) + 1));
                    if (!bk_rel_path_ok($rel)) throw new RuntimeException("Jalur tidak aman di bundle: $rel");
                    // Periksa isLink() SEBELUM isDir() karena SplFileInfo::isDir()
                    // bernilai true untuk symlink menuju direktori.
                    if ($file->isLink()) throw new RuntimeException("Symlink di bundle ditolak: $rel");
                    $dest = $hostStaging . '/' . $rel;
                    if ($file->isDir()) {
                        if (!is_dir($dest)) mkdir($dest, 0700, true);
                        @chmod($dest, 0700);
                        continue;
                    }
                    if (!is_dir(dirname($dest))) mkdir(dirname($dest), 0700, true);
                    if (!copy($file->getPathname(), $dest)) throw new RuntimeException("Gagal menyalin $rel");
                    @chmod($dest, 0600);
                    bk_fsync($dest);
                    if (isset($bundleSums[$rel])
                        && !hash_equals($bundleSums[$rel], (string)hash_file('sha256', $dest))) {
                        throw new RuntimeException("Checksum hasil salinan host/VPN tidak cocok: $rel");
                    }
                }
            }
            if (is_dir($hostTarget)) {
                $isiHostNow = array_diff(scandir($hostTarget) ?: [], ['.', '..']);
                if ($isiHostNow !== []) throw new RuntimeException('Folder tujuan host terisi di tengah restore.');
                rmdir($hostTarget);
            }
            if (!rename($hostStaging, $hostTarget)) {
                throw new RuntimeException('Rename hasil restore host gagal.');
            }
            @chmod($hostTarget, 0700);
        } catch (Throwable $ex) {
            umask($prevUmask);
            if (is_dir($hostStaging)) {
                try { bk_delete_tree($hostStaging, $hostParent); } catch (Throwable) { }
            }
            bk_fail('Restore host/VPN gagal, tujuan tidak diubah: ' . $ex->getMessage());
        }
        umask($prevUmask);
        echo "Restore host dan state VPN selesai ke $hostTarget mode 600.\n";
        echo "Pasang .env dan state agent hanya di host pemulihan terisolasi, jangan nyalakan hub ganda.\n";
    }
}
if ($queueHold) {
    echo "Antrean ditahan. Periksa antrean lama, lalu lepas dengan php scripts/queue_hold.php off\n";
}
