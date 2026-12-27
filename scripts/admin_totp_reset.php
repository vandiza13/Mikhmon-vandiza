<?php
declare(strict_types=1);
/**
 * Reset darurat TOTP admin, hanya CLI lokal.
 *
 * Pakai hanya lewat akses shell server Bagus atau operator berwenang,
 * misalnya di dalam container aplikasi pada host Mikhmon:
 *
 *   php scripts/admin_totp_reset.php --email=admin@vandiza.com --konfirmasi=RESET-TOTP-ADMIN
 *
 * Skrip ini tidak punya rute web dan menolak dijalankan lewat web.
 * Argumen konfirmasi eksplisit dan email admin aktif yang persis wajib
 * ada. Reset menghapus secret TOTP dan semua recovery codes, menaikkan
 * versi sesi agar sesi penuh dan sesi terbatas lama gugur, dan mencatat
 * audit admin_totp_reset_darurat tanpa secret atau kode. Sesudah reset,
 * mode totp tetap memaksa aktivasi TOTP baru pada login berikutnya.
 * Reset ini tidak mengubah god VPN dan tidak melemahkannya.
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("Skrip ini hanya boleh dijalankan lewat CLI lokal.\n");
}
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/auth.php';

$email = '';
$konfirmasi = '';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--email=')) $email = strtolower(trim(substr($arg, 8)));
    elseif (str_starts_with($arg, '--konfirmasi=')) $konfirmasi = substr($arg, 13);
    else {
        fwrite(STDERR, "Argumen tidak dikenal: $arg\n");
        exit(2);
    }
}
if ($email === '' || $konfirmasi !== 'RESET-TOTP-ADMIN') {
    fwrite(STDERR, "Reset ditolak. Wajib --email=<email admin aktif> dan --konfirmasi=RESET-TOTP-ADMIN.\n");
    exit(2);
}
$admin = account_by_email($email);
if (!$admin || ($admin['role'] ?? '') !== 'admin'
    || ($admin['status'] ?? 'active') !== 'active') {
    fwrite(STDERR, "Reset ditolak. Email itu bukan admin aktif.\n");
    exit(1);
}
if (!admin_totp_reset_account((int)$admin['id'], 'cli lokal operator berwenang')) {
    fwrite(STDERR, "Reset TOTP admin gagal.\n");
    exit(1);
}
echo "TOTP dan recovery codes admin $email sudah dihapus, sesi lama dicabut.\n";
echo "Login berikutnya pada mode totp wajib aktivasi TOTP baru sebelum panel dibuka.\n";
