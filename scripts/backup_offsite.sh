#!/usr/bin/env sh
# Enkripsi bundle backup Mikhmon lalu kirim keluar server.
#   ./scripts/backup_offsite.sh /path/folder-bundle
#   ./scripts/backup_offsite.sh --dry-run /path/folder-bundle
#
# Bawaan sekarang execute, bukan dry-run. Dry-run hanya bila diminta
# eksplisit. Folder sumber adalah bundle dari scripts/backup_host.sh
# (bundle-manifest.txt) atau folder backup aplikasi lama
# (manifest.json), keduanya wajib punya SHA256SUMS dan COMPLETE.
#
# Konfigurasi lewat environment host atau /etc/mikhmon/monitor.env,
# tidak pernah di repo:
#   MIKHMON_BACKUP_GPG_RECIPIENT     fingerprint kunci publik recovery
#                                    Mikhmon. Kunci privat tidak pernah
#                                    di server ini, dipegang Bagus.
#   MIKHMON_BACKUP_GPG_PUBLIC_KEY_FILE berkas kunci publik .asc yang
#                                    diimpor ke keyring sementara tiap jalan.
#   MIKHMON_BACKUP_AGE_RECIPIENT     alternatif age1... bila age dipakai.
#   MIKHMON_BACKUP_PASSPHRASE_FILE   alternatif terakhir openssl, berkas
#                                    mode 600 di server.
#   MIKHMON_BACKUP_UPLOAD_DEST       tujuan, contoh friday@host:/ untuk
#                                    rsync rrsync, user@host:/srv/backup
#                                    untuk scp, remote:bucket untuk rclone.
#   MIKHMON_BACKUP_UPLOAD_TOOL       rsync, scp, atau rclone.
#   MIKHMON_BACKUP_SSH_KEY           kunci SSH khusus upload, mode 600.
#   MIKHMON_BACKUP_LOCAL_DIR         folder arsip terenkripsi lokal,
#                                    bawaan backups-offsite.
#   MIKHMON_BACKUP_LOCAL_KEEP        arsip lokal yang dipertahankan, 7.
#   MIKHMON_BACKUP_ALLOW_LOCAL_ONLY  1 hanya untuk uji, tanpa tujuan
#                                    offsite script gagal tertutup.
#
# Plaintext hanya hidup di folder sementara mode 700 dan dihapus trap.
# Yang tertinggal di host hanya arsip terenkripsi mode 600, checksumnya,
# dan penanda .last-offsite-success untuk monitoring umur backup.
set -eu
cd "$(dirname "$0")/.."
. ./scripts/compose_profile.sh
mikhmon_load_host_env

EXECUTE=1
BACKUP_DIR=""
for arg in "$@"; do
  case "$arg" in
    --execute) EXECUTE=1 ;;
    --dry-run) EXECUTE=0 ;;
    *) BACKUP_DIR="$arg" ;;
  esac
done
if [ -z "$BACKUP_DIR" ] || [ ! -d "$BACKUP_DIR" ]; then
  echo "Pakai: ./scripts/backup_offsite.sh [--dry-run] /path/folder-bundle" >&2
  exit 2
fi
if [ ! -f "$BACKUP_DIR/SHA256SUMS" ] || [ ! -f "$BACKUP_DIR/COMPLETE" ] \
   || { [ ! -f "$BACKUP_DIR/bundle-manifest.txt" ] && [ ! -f "$BACKUP_DIR/manifest.json" ]; }; then
  echo "Ditolak: folder bukan bundle atau backup lengkap, manifest atau SHA256SUMS atau COMPLETE hilang." >&2
  exit 1
fi

GPG_RECIPIENT="${MIKHMON_BACKUP_GPG_RECIPIENT:-}"
GPG_PUBLIC_KEY_FILE="${MIKHMON_BACKUP_GPG_PUBLIC_KEY_FILE:-}"
AGE_RECIPIENT="${MIKHMON_BACKUP_AGE_RECIPIENT:-GANTI_DENGAN_KUNCI_PUBLIK_AGE}"
PASSPHRASE_FILE="${MIKHMON_BACKUP_PASSPHRASE_FILE:-}"
DEST="${MIKHMON_BACKUP_UPLOAD_DEST:-GANTI_DENGAN_TUJUAN_BACKUP_LUAR_SERVER}"
TOOL="${MIKHMON_BACKUP_UPLOAD_TOOL:-rsync}"
SSH_KEY="${MIKHMON_BACKUP_SSH_KEY:-}"
SSH_PORT="${MIKHMON_BACKUP_SSH_PORT:-22}"
SSH_KNOWN_HOSTS="${MIKHMON_BACKUP_SSH_KNOWN_HOSTS:-}"
LOCAL_DIR="${MIKHMON_BACKUP_LOCAL_DIR:-backups-offsite}"
LOCAL_KEEP="${MIKHMON_BACKUP_LOCAL_KEEP:-7}"
NAME="$(basename "$BACKUP_DIR")"
case "$NAME" in
  ''|-*|*[!A-Za-z0-9._-]*)
    echo "Ditolak: nama folder backup tidak aman: $NAME" >&2
    exit 1
    ;;
esac
case "$SSH_PORT" in
  ''|*[!0-9]*)
    echo "Ditolak: MIKHMON_BACKUP_SSH_PORT harus angka." >&2
    exit 1
    ;;
esac
case "$LOCAL_KEEP" in
  ''|*[!0-9]*)
    echo "Ditolak: MIKHMON_BACKUP_LOCAL_KEEP harus angka." >&2
    exit 1
    ;;
esac

METHOD=""
EXT=""
if [ -n "$GPG_RECIPIENT" ]; then
  METHOD="gpg"; EXT="tar.gz.gpg"
elif [ "${AGE_RECIPIENT#age1}" != "$AGE_RECIPIENT" ]; then
  METHOD="age"; EXT="tar.gz.age"
elif [ -n "$PASSPHRASE_FILE" ]; then
  METHOD="openssl"; EXT="tar.gz.enc"
fi
ARCHIVE="${NAME}.${EXT:-tar.gz.terenkripsi}"

echo "Rencana backup luar server:"
echo "  sumber   : $BACKUP_DIR"
echo "  arsip    : $ARCHIVE"
echo "  metode   : ${METHOD:-belum dikonfigurasi}"
echo "  alat     : $TOOL"
echo "  tujuan   : $DEST"
echo "  lokal    : $LOCAL_DIR"

if [ "$EXECUTE" != "1" ]; then
  echo "Dry-run selesai. Tidak ada arsip dibuat dan tidak ada jaringan dipakai."
  exit 0
fi

# Gagal tertutup sebelum plaintext dibuat bila konfigurasi belum nyata.
if [ -z "$METHOD" ]; then
  echo "Ditolak: enkripsi belum dikonfigurasi. Isi MIKHMON_BACKUP_GPG_RECIPIENT" >&2
  echo "dan MIKHMON_BACKUP_GPG_PUBLIC_KEY_FILE, atau MIKHMON_BACKUP_AGE_RECIPIENT," >&2
  echo "di /etc/mikhmon/monitor.env. Kunci privat tidak pernah di server ini." >&2
  exit 1
fi
case "$DEST" in
  *GANTI*|*EXAMPLE*|*placeholder*|"")
    if [ "${MIKHMON_BACKUP_ALLOW_LOCAL_ONLY:-0}" != "1" ]; then
      echo "Ditolak: MIKHMON_BACKUP_UPLOAD_DEST masih placeholder, backup luar" >&2
      echo "server belum nyata. Isi tujuan di /etc/mikhmon/monitor.env." >&2
      exit 1
    fi
    echo "Peringatan: mode lokal saja atas MIKHMON_BACKUP_ALLOW_LOCAL_ONLY=1." >&2
    DEST=""
    ;;
esac
command -v tar >/dev/null 2>&1 || { echo "Ditolak: tar tidak terpasang." >&2; exit 1; }
case "$METHOD" in
  gpg) command -v gpg >/dev/null 2>&1 || { echo "Ditolak: gpg tidak terpasang." >&2; exit 1; } ;;
  age) command -v age >/dev/null 2>&1 || { echo "Ditolak: age tidak terpasang." >&2; exit 1; } ;;
  openssl)
    command -v openssl >/dev/null 2>&1 || { echo "Ditolak: openssl tidak terpasang." >&2; exit 1; }
    [ -f "$PASSPHRASE_FILE" ] || { echo "Ditolak: berkas passphrase tidak ditemukan." >&2; exit 1; }
    ;;
esac

# Verifikasi checksum sebelum mengenkripsi, dari dalam folder bundle.
( cd "$BACKUP_DIR" && sha256sum -c SHA256SUMS >/dev/null )
echo "Checksum bundle lulus sebelum enkripsi."

umask 077
WORK="$(mktemp -d)"
chmod 700 "$WORK"
trap 'rm -rf "$WORK"' EXIT INT TERM
tar -czf "$WORK/$NAME.tar.gz" -C "$(dirname "$BACKUP_DIR")" "$NAME"
case "$METHOD" in
  gpg)
    GNUPGHOME="$WORK/gnupg"
    export GNUPGHOME
    mkdir -p "$GNUPGHOME"; chmod 700 "$GNUPGHOME"
    if [ -n "$GPG_PUBLIC_KEY_FILE" ]; then
      [ -f "$GPG_PUBLIC_KEY_FILE" ] || { echo "Ditolak: kunci publik GPG tidak ditemukan: $GPG_PUBLIC_KEY_FILE" >&2; exit 1; }
      gpg --batch --quiet --import "$GPG_PUBLIC_KEY_FILE"
    fi
    gpg --batch --yes --trust-model always --encrypt \
      --recipient "$GPG_RECIPIENT" --output "$WORK/$ARCHIVE" "$WORK/$NAME.tar.gz"
    ;;
  age)
    age -r "$AGE_RECIPIENT" -o "$WORK/$ARCHIVE" "$WORK/$NAME.tar.gz"
    ;;
  openssl)
    openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt \
      -pass "file:$PASSPHRASE_FILE" -in "$WORK/$NAME.tar.gz" -out "$WORK/$ARCHIVE"
    ;;
esac
rm -f "$WORK/$NAME.tar.gz"
chmod 600 "$WORK/$ARCHIVE"
( cd "$WORK" && sha256sum "$ARCHIVE" > "$ARCHIVE.sha256" )
ARCHIVE_SHA="$(cut -d' ' -f1 "$WORK/$ARCHIVE.sha256")"
echo "Arsip terenkripsi siap: $ARCHIVE sha256=$ARCHIVE_SHA"

mkdir -p "$LOCAL_DIR"
chmod 700 "$LOCAL_DIR" 2>/dev/null || true
cp "$WORK/$ARCHIVE" "$LOCAL_DIR/.$ARCHIVE.tmp"
chmod 600 "$LOCAL_DIR/.$ARCHIVE.tmp"
mv "$LOCAL_DIR/.$ARCHIVE.tmp" "$LOCAL_DIR/$ARCHIVE"
cp "$WORK/$ARCHIVE.sha256" "$LOCAL_DIR/$ARCHIVE.sha256"
chmod 600 "$LOCAL_DIR/$ARCHIVE.sha256"

if [ -n "$DEST" ]; then
  if [ -n "$SSH_KNOWN_HOSTS" ]; then
    [ -f "$SSH_KNOWN_HOSTS" ] || { echo "Ditolak: berkas known_hosts SSH tidak ditemukan." >&2; exit 1; }
    SSH_HOSTKEY_OPTS="-o StrictHostKeyChecking=yes -o UserKnownHostsFile=$SSH_KNOWN_HOSTS"
  else
    SSH_HOSTKEY_OPTS="-o StrictHostKeyChecking=accept-new"
  fi
  SSH_CMD="ssh -o IdentitiesOnly=yes $SSH_HOSTKEY_OPTS -o ConnectTimeout=20 -p $SSH_PORT"
  if [ -n "$SSH_KEY" ]; then
    [ -f "$SSH_KEY" ] || { echo "Ditolak: kunci SSH backup tidak ditemukan." >&2; exit 1; }
    SSH_CMD="$SSH_CMD -i $SSH_KEY"
  fi
  case "$TOOL" in
    rsync)
      command -v rsync >/dev/null 2>&1 || { echo "Ditolak: rsync tidak terpasang." >&2; exit 1; }
      # Tujuan rrsync di host backup membatasi kunci ini hanya menulis
      # folder backup di sana, tanpa shell.
      rsync -a --timeout=120 -e "$SSH_CMD" -- \
        "$WORK/$ARCHIVE" "$WORK/$ARCHIVE.sha256" "$DEST"
      # Verifikasi checksum di tujuan sesudah rsync. Dry-run dengan
      # --checksum membandingkan isi tujuan lewat protokol rsync
      # tanpa shell dan tanpa menulis: keluaran itemize kosong
      # berarti arsip dan checksum di tujuan sama persis. Bila masih
      # ada yang akan ditransfer, tujuan belum terbukti dan penanda
      # sukses tidak ditulis.
      VERIFY_OUT="$(rsync -a --checksum --dry-run --itemize-changes --timeout=120 -e "$SSH_CMD" -- \
        "$WORK/$ARCHIVE" "$WORK/$ARCHIVE.sha256" "$DEST")"
      if [ -n "$VERIFY_OUT" ]; then
        echo "Ditolak: verifikasi checksum di tujuan rsync gagal, tujuan berbeda dari arsip lokal:" >&2
        echo "$VERIFY_OUT" >&2
        exit 1
      fi
      echo "Checksum arsip di tujuan rsync terverifikasi sama: $ARCHIVE sha256=$ARCHIVE_SHA"
      ;;
    scp)
      # shellcheck disable=SC2086
      scp -P "$SSH_PORT" ${SSH_KEY:+-i "$SSH_KEY"} -o IdentitiesOnly=yes \
        $SSH_HOSTKEY_OPTS -- \
        "$WORK/$ARCHIVE" "$WORK/$ARCHIVE.sha256" "$DEST/"
      # Tujuan scp punya shell, checksum dihitung ulang di sana dengan
      # validasi jalur ketat agar tidak ada injeksi perintah remote.
      DEST_HOST="${DEST%%:*}"
      DEST_PATH="${DEST#*:}"
      case "$DEST_PATH" in
        ''|*[!A-Za-z0-9._/@~+-]*)
          echo "Ditolak: jalur tujuan scp memuat karakter tidak aman." >&2
          exit 1
          ;;
      esac
      DEST_SHA="$($SSH_CMD "$DEST_HOST" "sha256sum -- '$DEST_PATH/$ARCHIVE'" | cut -d' ' -f1)"
      if [ "$DEST_SHA" != "$ARCHIVE_SHA" ]; then
        echo "Ditolak: checksum arsip di tujuan scp tidak cocok." >&2
        exit 1
      fi
      echo "Checksum arsip di tujuan scp terverifikasi sama: $ARCHIVE sha256=$ARCHIVE_SHA"
      ;;
    rclone)
      command -v rclone >/dev/null 2>&1 || { echo "Ditolak: rclone tidak terpasang." >&2; exit 1; }
      rclone copyto "$WORK/$ARCHIVE" "$DEST/$ARCHIVE"
      rclone copyto "$WORK/$ARCHIVE.sha256" "$DEST/$ARCHIVE.sha256"
      DEST_SHA="$(rclone hashsum sha256 "$DEST/$ARCHIVE" | cut -d' ' -f1)"
      if [ "$DEST_SHA" != "$ARCHIVE_SHA" ]; then
        echo "Ditolak: checksum arsip di tujuan rclone tidak cocok atau tidak terbaca." >&2
        exit 1
      fi
      echo "Checksum arsip di tujuan rclone terverifikasi sama: $ARCHIVE sha256=$ARCHIVE_SHA"
      ;;
    *)
      echo "Ditolak: MIKHMON_BACKUP_UPLOAD_TOOL hanya rsync, scp, atau rclone." >&2
      exit 1
      ;;
  esac
  echo "Backup luar server terkirim: $DEST/$ARCHIVE"
  MARKER="${MIKHMON_BACKUP_OFFSITE_MARKER:-$LOCAL_DIR/.last-offsite-success}"
  printf 'at=%s\narchive=%s\nsha256=%s\ndest=%s\n' \
    "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$ARCHIVE" "$ARCHIVE_SHA" "$DEST" > "$MARKER.tmp"
  chmod 600 "$MARKER.tmp"
  mv "$MARKER.tmp" "$MARKER"
fi

# Retensi arsip terenkripsi lokal, yang di luar server mengikuti
# retensi host backup. Plaintext tidak pernah masuk folder ini.
ls -t "$LOCAL_DIR"/*.tar.gz.gpg "$LOCAL_DIR"/*.tar.gz.age "$LOCAL_DIR"/*.tar.gz.enc 2>/dev/null \
  | tail -n "+$((LOCAL_KEEP + 1))" | while IFS= read -r old; do
      rm -f "$old" "$old.sha256"
      echo "Arsip lokal lama dihapus retensi: $old"
    done

echo "BACKUP_ARCHIVE=$LOCAL_DIR/$ARCHIVE"
echo "BACKUP_ARCHIVE_SHA256=$ARCHIVE_SHA"
