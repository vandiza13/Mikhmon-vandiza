#!/usr/bin/env python3
"""Test gerbang backup, restore, rollback, monitoring Mikhmon.

Jalankan: python3 tests/backup_ops_test.py
Tidak butuh PHP, Docker, host, atau jaringan. Bagian dummy membuat SQLite
sungguhan dan manifest v2 dengan aturan yang sama seperti backup_lib.php,
lalu membuktikan verifikasi, sanitasi path, restore atomik, tahan antrean,
dan pilihan retensi. Bagian statis memeriksa script repo memuat gerbangnya.
PHP dan Docker absen di mesin uji dicatat, bukan disembunyikan.
"""
import hashlib
import json
import pathlib
import re
import shutil
import sqlite3
import subprocess
import sys
import tempfile

ROOT = pathlib.Path(__file__).resolve().parent.parent
failures = []


def check(name, condition):
    print(("LULUS " if condition else "GAGAL ") + name)
    if not condition:
        failures.append(name)


def read(path):
    return (ROOT / path).read_text(encoding="utf-8")


print("INFO php tersedia:", shutil.which("php") is not None)
print("INFO docker tersedia:", shutil.which("docker") is not None)
print("INFO age tersedia:", shutil.which("age") is not None)

# --- Dummy backup manifest v2 ---
REL_PATTERNS = [
    r"^[A-Za-z0-9][A-Za-z0-9._-]*\.sqlite$",
    r"^tenants/[A-Za-z0-9][A-Za-z0-9._-]*\.sqlite$",
    r"^payment_qr/[A-Za-z0-9][A-Za-z0-9._-]*$",
    r"^payment_proofs/[A-Za-z0-9][A-Za-z0-9._-]*$",
]


def rel_ok(name):
    if not name or "\\" in name or name.startswith("/") or ".." in name:
        return False
    return any(re.match(p, name) for p in REL_PATTERNS)


for bad in ["../central.sqlite", "/etc/passwd", "tenants/../../x.sqlite",
            "tenants/a/b.sqlite", ".env", "payment_qr/../x", "a\\b.sqlite", ""]:
    check("sanitasi menolak " + repr(bad), not rel_ok(bad))
for good in ["central.sqlite", "tenants/tenant-1.sqlite",
             "payment_qr/qris-statis.png", "payment_proofs/bukti-1.jpg"]:
    check("sanitasi menerima " + good, rel_ok(good))

with tempfile.TemporaryDirectory() as td:
    td = pathlib.Path(td)
    staging = td / ".partial-backup-dummy"
    (staging / "tenants").mkdir(parents=True)
    (staging / "payment_proofs").mkdir()
    central = sqlite3.connect(staging / "central.sqlite")
    central.executescript(
        "CREATE TABLE accounts(id INTEGER PRIMARY KEY, email TEXT);"
        "CREATE TABLE email_outbox(id INTEGER PRIMARY KEY, status TEXT, created_at TEXT);"
        "INSERT INTO accounts VALUES(1,'a@contoh'),(2,'b@contoh');"
        "INSERT INTO email_outbox VALUES(1,'pending','2026-12-27T00:00:00+00:00');"
    )
    central.commit(); central.close()
    tenant = sqlite3.connect(staging / "tenants" / "tenant-1.sqlite")
    tenant.executescript(
        "CREATE TABLE vouchers(id INTEGER PRIMARY KEY, code TEXT);"
        "CREATE TABLE sync_jobs(id INTEGER PRIMARY KEY, status TEXT, created_at TEXT);"
        "INSERT INTO vouchers VALUES(1,'AAA'),(2,'BBB'),(3,'CCC');"
        "INSERT INTO sync_jobs VALUES(1,'pending','2026-12-27T00:00:00+00:00');"
    )
    tenant.commit(); tenant.close()
    (staging / "payment_proofs" / "bukti-1.jpg").write_bytes(b"dummy-bukti")

    files = {}
    for rel in ["central.sqlite", "tenants/tenant-1.sqlite", "payment_proofs/bukti-1.jpg"]:
        data = (staging / rel).read_bytes()
        files[rel] = {"sha256": hashlib.sha256(data).hexdigest(), "bytes": len(data)}
    manifest = {
        "schema_version": 2, "created_at": "2026-12-27T00:00:00+00:00",
        "version": "0.13.0", "git_commit": "dummy1234567", "image_tag": "0.13.0-dummy",
        "counts": {
            "files": 3, "tenants": 1,
            "total_bytes": sum(f["bytes"] for f in files.values()),
            "tables": {"central": {"accounts": 2, "email_outbox": 1},
                       "tenants_aggregate": {"vouchers": 3, "sync_jobs": 1}},
            "queue": {"email_pending": 1, "email_failed": 0,
                      "sync_pending": 1, "sync_failed": 0},
        },
        "files": files,
    }
    manifest_json = json.dumps(manifest, indent=2) + "\n"
    (staging / "manifest.json").write_text(manifest_json)
    sums = "".join(f"{m['sha256']}  {n}\n" for n, m in files.items())
    sums += f"{hashlib.sha256(manifest_json.encode()).hexdigest()}  manifest.json\n"
    (staging / "SHA256SUMS").write_text(sums)
    (staging / "COMPLETE").write_text("2026-12-27T00:00:00+00:00\n")
    final = td / "backup-20261227-000000-dummy"
    staging.rename(final)
    check("staging rename atomik menjadi backup final", final.is_dir() and not staging.exists())

    # Verifikasi dummy: checksum, integrity, hitungan.
    ok = True
    for rel, meta in files.items():
        data = (final / rel).read_bytes()
        ok = ok and hashlib.sha256(data).hexdigest() == meta["sha256"] and len(data) == meta["bytes"]
    check("dummy checksum dan ukuran cocok", ok)
    for rel in ["central.sqlite", "tenants/tenant-1.sqlite"]:
        con = sqlite3.connect(f"file:{final / rel}?mode=ro", uri=True)
        ok = con.execute("PRAGMA integrity_check").fetchone()[0] == "ok"
        con.close()
        check("dummy integrity " + rel, ok)
    con = sqlite3.connect(f"file:{final / 'central.sqlite'}?mode=ro", uri=True)
    check("dummy hitungan akun cocok manifest",
          con.execute("SELECT COUNT(*) FROM accounts").fetchone()[0]
          == manifest["counts"]["tables"]["central"]["accounts"])
    con.close()
    listed = dict(line.split("  ")[::-1] for line in sums.strip().splitlines())
    check("dummy SHA256SUMS memuat manifest",
          listed["manifest.json"] == hashlib.sha256(manifest_json.encode()).hexdigest())

    # Restore dummy: staging saudara, rename, laporan isi, tahan antrean.
    target = td / "storage-baru"
    rstaging = td / ".restore-partial-storage-baru-dummy"
    rstaging.mkdir()
    for rel in files:
        dest = rstaging / rel
        dest.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(final / rel, dest)
    (rstaging / "RESTORE-REPORT.json").write_text(json.dumps({"queue_hold": True}))
    (rstaging / ".queue-hold").write_text("restore dummy\n")
    rstaging.rename(target)
    check("dummy restore atomik dan antrean ditahan",
          (target / "central.sqlite").is_file() and (target / ".queue-hold").is_file()
          and (target / "RESTORE-REPORT.json").is_file())

    # Retensi dummy: sisakan minimum terbaru walau semua lewat umur.
    names = [f"backup-2026{i:04d}" for i in range(6)]  # urut lama ke baru
    keep_min, lewat_umur = 3, set(names)
    hapus = [n for i, n in enumerate(reversed(names)) if i >= keep_min and n in lewat_umur]
    check("dummy retensi menyisakan minimum terbaru",
          sorted(hapus) == names[:3])

# --- Statis: gerbang di script repo ---
backup = read("scripts/backup.php")
for needle in ["flock($lockFh, LOCK_EX | LOCK_NB)", "disk_free_space",
               ".partial-backup-", "rename($staging, $final)", "'schema_version' => 2",
               "git_commit", "SHA256SUMS", "COMPLETE", "BACKUP_PATH=",
               "MIKHMON_BACKUP_KEEP_MIN", "bk_verify_backup($staging)",
               "central.sqlite tidak ada"]:
    check("backup.php memuat " + needle, needle in backup)
lib = read("scripts/backup_lib.php")
for needle in ["bk_rel_path_ok", "is_link", "bk_inside", "foreign_key_check",
               "Hitungan manifest tidak cocok", "Berkas asing di dalam backup",
               "Backup tanpa central.sqlite ditolak", "mode=ro",
               "versi lebih baru"]:
    check("backup_lib.php memuat " + needle, needle in lib)
restore = read("scripts/restore.php")
for needle in [".restore-partial-", "RESTORE-REPORT.json", ".queue-hold",
               "--no-queue-hold", "--allow-newer", "folder tujuan tidak kosong",
               "rename($staging, $target)"]:
    check("restore.php memuat " + needle, needle in restore)
worker = read("scripts/worker.php")
check("worker menahan antrean tetapi heartbeat jalan",
      ".queue-hold" in worker and "worker-heartbeat" in worker
      and worker.index(".queue-hold") < worker.index("process_email_outbox()"))
deploy = read("scripts/deploy.sh")
check("deploy backup tidak ditelan kegagalannya",
      "backup.php --label=deploy" in deploy and "backup.php" not in deploy.split("|| true")[0].splitlines()[-1]
      and "backup-before-deploy || true" not in deploy)
for needle in ["MIKHMON_IMAGE_TAG=\"${VERSION}-${GIT_COMMIT}\"",
               "deploy-state", "previous.env", "current.env",
               "Rollback otomatis", "queue_hold.php on deploy",
               "MIKHMON_DEPLOY_ALLOW_NO_BACKUP", "smoke.sh",
               "restore.php --verify"]:
    check("deploy.sh memuat " + needle, needle in deploy)
rollback = read("scripts/rollback.sh")
for needle in ["previous.env", "before-rollback", "tidak ada di host ini",
               "Database tidak direstore otomatis", "smoke.sh"]:
    check("rollback.sh memuat " + needle, needle in rollback)
smoke = read("scripts/smoke.sh")
for needle in ["healthz", "readyz", "MIKHMON_EXPECTED_VERSION", "worker-heartbeat"]:
    check("smoke.sh memuat " + needle, needle in smoke)
offsite = read("scripts/backup_offsite.sh")
for needle in ["Dry-run selesai", "GANTI_DENGAN_KUNCI_PUBLIK_AGE",
               "GANTI_DENGAN_TUJUAN_BACKUP_LUAR_SERVER", "age -r",
               "sha256sum -c SHA256SUMS", "Kunci privat tidak pernah"]:
    check("backup_offsite.sh memuat " + needle, needle in offsite)
check("offsite execute menolak placeholder",
      'case "$DEST" in' in offsite and "*GANTI*" in offsite)
monitor = read("scripts/monitor_check.sh")
for needle in ["RESULT=CRIT", "backup_age_hours", "queue=", "tls_days_left",
               "heartbeat worker", "disk_pct"]:
    check("monitor_check.sh memuat " + needle, needle in monitor)
alert = read("scripts/alert_notify.sh")
check("alert dry-run bawaan tanpa token tertanam",
      "Dry-run alert $LEVEL" in alert and "MIKHMON_ALERT_WEBHOOK_URL" in alert
      and not re.search(r"(Bearer [A-Za-z0-9]|https://hooks\.)", alert))
for path in ["deploy/systemd/mikhmon-backup.service",
             "deploy/systemd/mikhmon-backup.timer",
             "deploy/systemd/mikhmon-monitor.service",
             "deploy/systemd/mikhmon-monitor.timer",
             "deploy/monitoring/alert.env.example",
             "docs/backup-restore-rollback-monitoring.md"]:
    check("berkas ada " + path, (ROOT / path).is_file())
check("timer backup nilai production nyata tanpa placeholder",
      "GANTI_USER_HOST" not in read("deploy/systemd/mikhmon-backup.service"))
compose = read("docker-compose.yml")
check("compose meneruskan commit dan tahan antrean",
      compose.count("MIKHMON_GIT_COMMIT") >= 4 and "MIKHMON_QUEUE_HOLD" in compose)
check("Dockerfile label commit", "org.opencontainers.image.revision" in read("Dockerfile"))
check("env contoh gerbang backup tanpa secret baru",
      "MIKHMON_BACKUP_KEEP_MIN=3" in read(".env.example")
      and "MIKHMON_QUEUE_HOLD=0" in read(".env.example"))

for script in ["deploy.sh", "rollback.sh", "smoke.sh", "backup_offsite.sh",
               "monitor_check.sh", "alert_notify.sh"]:
    proc = subprocess.run(["sh", "-n", str(ROOT / "scripts" / script)],
                          capture_output=True, text=True)
    check("sintaks sh " + script, proc.returncode == 0)

# Gerbang audit ulang backup dan alert.
backup_host = read("scripts/backup_host.sh")
for needle in ["host/monitor.env", "backup-ssh-key", "gpg-public.asc",
               "mikhmon-backup.service", "mikhmon-monitor.service",
               "mikhmon-backup-alert.service", "/etc/caddy/Caddyfile",
               "/etc/nftables.conf", "bundle_schema=2",
               "image_app=", "image_worker=", "image_agent=",
               "ca.key", "server.key", "auth.json", "material tenant"]:
    check("backup_host audit memuat " + needle, needle in backup_host)
check("manifest bundle bukan tag .env basi",
      'IMAGE_TAG="$(grep' not in backup_host)
offsite2 = read("scripts/backup_offsite.sh")
for needle in ["--checksum --dry-run --itemize-changes",
               "Checksum arsip di tujuan rsync terverifikasi",
               "Checksum arsip di tujuan scp terverifikasi",
               "Checksum arsip di tujuan rclone terverifikasi"]:
    check("backup_offsite audit memuat " + needle, needle in offsite2)
lib2 = read("scripts/backup_lib.php")
for needle in ["ca.crt", "ca.key", "server.crt", "server.key",
               "material peer aktif", "bundle_schema",
               "Bundle schema 2 tanpa host/"]:
    check("backup_lib audit memuat " + needle, needle in lib2)
restore2 = read("scripts/restore.php")
check("tujuan host divalidasi sebelum storage direstore",
      restore2.index("Tujuan host divalidasi sebelum storage")
      < restore2.index("$staging = $parent"))
monitor2 = read("scripts/monitor_check.sh")
check("kanal dan backup belum terkonfigurasi adalah CRIT",
      'crit "tujuan backup luar server belum dikonfigurasi' in monitor2
      and 'crit "kanal alert belum dikonfigurasi' in monitor2
      and 'crit "mikhmon-backup.service dalam keadaan gagal"' in monitor2)
alert2 = read("scripts/alert_notify.sh")
for needle in ["--run-monitor", "--backup-failed", "NORMALIZED=",
               "s/[0-9]+([.,][0-9]+)?/N/g", 'LEVEL="WARN"']:
    check("alert audit memuat " + needle, needle in alert2)
check("unit backup OnFailure alert segera",
      "OnFailure=mikhmon-backup-alert.service"
      in read("deploy/systemd/mikhmon-backup.service")
      and "--backup-failed" in read("deploy/systemd/mikhmon-backup-alert.service"))
check("unit monitor tidak gagal bila alert terkirim",
      "--run-monitor" in read("deploy/systemd/mikhmon-monitor.service")
      and "tidak membuat unit" in alert2)

if failures:
    print("\nHasil: %d gagal" % len(failures))
    sys.exit(1)
print("\nHasil: semua test gerbang backup lulus")
