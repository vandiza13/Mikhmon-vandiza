#!/usr/bin/env sh
# Enkripsi backup dengan age lalu kirim keluar server.
# Bawaan dry-run: hanya mencetak rencana, tidak membuat arsip, tidak jaringan.
#   ./scripts/backup_offsite.sh /path/folder-backup
#   ./scripts/backup_offsite.sh --execute /path/folder-backup
#
# Konfigurasi lewat environment host, bukan repo:
#   MIKHMON_BACKUP_AGE_RECIPIENT  kunci publik age penerima (age1...).
#                                 Kunci privat tidak pernah di server ini.
#   MIKHMON_BACKUP_UPLOAD_DEST    tujuan rclone, contoh remote:bucket/mikhmon
#                                 atau scp, contoh user@host:/srv/backup
#   MIKHMON_BACKUP_UPLOAD_TOOL    rclone atau scp, bawaan rclone.
# Selama tujuan dan penerima belum dipilih Bagus, nilai placeholder membuat
# mode execute menolak jalan. Script ini tidak menyimpan secret apa pun.
set -eu
cd "$(dirname "$0")/.."

EXECUTE=0
BACKUP_DIR=""
for arg in "$@"; do
  case "$arg" in
    --execute) EXECUTE=1 ;;
    --dry-run) EXECUTE=0 ;;
    *) BACKUP_DIR="$arg" ;;
  esac
done
if [ -z "$BACKUP_DIR" ] || [ ! -d "$BACKUP_DIR" ]; then
  echo "Pakai: ./scripts/backup_offsite.sh [--execute] /path/folder-backup" >&2
  exit 2
fi
if [ ! -f "$BACKUP_DIR/manifest.json" ] || [ ! -f "$BACKUP_DIR/SHA256SUMS" ] || [ ! -f "$BACKUP_DIR/COMPLETE" ]; then
  echo "Ditolak: folder bukan backup lengkap v2, manifest atau SHA256SUMS atau COMPLETE hilang." >&2
  exit 1
fi

RECIPIENT="${MIKHMON_BACKUP_AGE_RECIPIENT:-GANTI_DENGAN_KUNCI_PUBLIK_AGE}"
DEST="${MIKHMON_BACKUP_UPLOAD_DEST:-GANTI_DENGAN_TUJUAN_BACKUP_LUAR_SERVER}"
TOOL="${MIKHMON_BACKUP_UPLOAD_TOOL:-rclone}"
NAME="$(basename "$BACKUP_DIR")"
ARCHIVE="${NAME}.tar.gz.age"

echo "Rencana backup luar server:"
echo "  sumber   : $BACKUP_DIR"
echo "  arsip    : $ARCHIVE (tar.gz lalu age)"
echo "  penerima : $RECIPIENT"
echo "  alat     : $TOOL"
echo "  tujuan   : $DEST"

if [ "$EXECUTE" != "1" ]; then
  echo "Dry-run selesai. Tidak ada arsip dibuat dan tidak ada jaringan dipakai."
  echo "Jalankan dengan --execute sesudah tujuan dan kunci dipilih Bagus."
  exit 0
fi

case "$RECIPIENT" in
  age1*) ;;
  *) echo "Ditolak: MIKHMON_BACKUP_AGE_RECIPIENT belum kunci publik age yang sah." >&2; exit 1 ;;
esac
case "$DEST" in
  *GANTI*|*EXAMPLE*|*placeholder*|"")
    echo "Ditolak: MIKHMON_BACKUP_UPLOAD_DEST masih placeholder." >&2; exit 1 ;;
esac
command -v age >/dev/null 2>&1 || { echo "Ditolak: perintah age tidak terpasang di host." >&2; exit 1; }
command -v tar >/dev/null 2>&1 || { echo "Ditolak: perintah tar tidak terpasang di host." >&2; exit 1; }

# Verifikasi checksum sebelum mengenkripsi, dari dalam folder backup.
( cd "$BACKUP_DIR" && sha256sum -c SHA256SUMS >/dev/null )
echo "Checksum backup lulus sebelum enkripsi."

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT INT TERM
tar -czf "$WORK/$NAME.tar.gz" -C "$(dirname "$BACKUP_DIR")" "$NAME"
age -r "$RECIPIENT" -o "$WORK/$ARCHIVE" "$WORK/$NAME.tar.gz"
rm -f "$WORK/$NAME.tar.gz"
sha256sum "$WORK/$ARCHIVE" > "$WORK/$ARCHIVE.sha256"
echo "Arsip terenkripsi siap: $ARCHIVE"

case "$TOOL" in
  rclone)
    command -v rclone >/dev/null 2>&1 || { echo "Ditolak: rclone tidak terpasang." >&2; exit 1; }
    rclone copyto "$WORK/$ARCHIVE" "$DEST/$ARCHIVE"
    rclone copyto "$WORK/$ARCHIVE.sha256" "$DEST/$ARCHIVE.sha256"
    ;;
  scp)
    scp "$WORK/$ARCHIVE" "$WORK/$ARCHIVE.sha256" "$DEST/"
    ;;
  *)
    echo "Ditolak: MIKHMON_BACKUP_UPLOAD_TOOL hanya rclone atau scp." >&2
    exit 1
    ;;
esac
echo "Backup luar server terkirim: $DEST/$ARCHIVE"
echo "Catat tanggal kirim untuk monitoring umur backup luar server."
