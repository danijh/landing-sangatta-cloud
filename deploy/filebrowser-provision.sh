#!/usr/bin/env bash
# Provisioning akun filebrowser-quantum untuk client FOSSBilling baru.
#
# Jalan sebagai user yang punya akses docker (mis. danijh / root), via cron:
#   * * * * * /path/website-jfs/deploy/filebrowser-provision.sh /path/website-jfs/storage >> /var/log/filebrowser-provision.log 2>&1
#
# Input:
#   <storage-dir>/filebrowser-provision/<client_id>.json — ditulis endpoint
#   public/api/filebrowser-provision.php setiap ada client baru di FOSSBilling:
#     {"client_id":N,"email":"...","first_name":"...","last_name":"...",
#      "pass_hash":"$2y$...","received_at":T}
#
# Environment opsional:
#   FB_CONTAINER  — nama container filebrowser (default: filebrowser-quantum)
#   FB_BINARY     — path binary di dalam container (default: filebrowser)
#
# Username filebrowser = email FOSSBilling. Password = hash bcrypt FOSSBilling
# yang disalin apa adanya (Go bcrypt kompatibel dengan $2y$).

set -euo pipefail

STORAGE_DIR="$(cd "${1:?Usage: $0 <website-storage-dir>}" && pwd)"
QUEUE="$STORAGE_DIR/filebrowser-provision"
FB_CONTAINER="${FB_CONTAINER:-filebrowser-quantum}"
FB_BINARY="${FB_BINARY:-filebrowser}"

[ -d "$QUEUE" ] || exit 0
command -v php >/dev/null || { echo "php CLI dibutuhkan"; exit 1; }
command -v docker >/dev/null || { echo "docker CLI dibutuhkan"; exit 1; }

shopt -s nullglob
for record in "$QUEUE"/*.json; do
    CLIENT_ID="$(basename "$record" .json)"

    # Validasi + ekstrak field; record cacat dipindah ke failed/ agar tidak loop.
    read -r EMAIL PASS_HASH <<<"$(php -r '
        $r = json_decode(file_get_contents($argv[1]), true);
        $email = is_array($r) ? trim((string)($r["email"] ?? "")) : "";
        $hash  = is_array($r) ? (string)($r["pass_hash"] ?? "") : "";
        $ok = $email !== "" && filter_var($email, FILTER_VALIDATE_EMAIL)
            && preg_match("/^\\$2[aby]\\$\\d{2}\\$[.\\/A-Za-z0-9]{53}$/", $hash) === 1;
        echo ($ok ? $email . " " . $hash : "INVALID");
    ' "$record")"

    if [ "$EMAIL" = "INVALID" ] || [ -z "$EMAIL" ]; then
        mkdir -p "$QUEUE/failed"
        mv "$record" "$QUEUE/failed/$CLIENT_ID.json"
        echo "!! record $CLIENT_ID tidak valid — dipindah ke failed/"
        continue
    fi

    if docker exec "$FB_CONTAINER" "$FB_BINARY" --no-input user set "$EMAIL" --password-hash "$PASS_HASH" >/dev/null 2>&1; then
        rm -f "$record"
        echo "user $EMAIL diprovision (client $CLIENT_ID)"
    else
        echo "!! GAGAL provision $EMAIL (client $CLIENT_ID) — akan dicoba lagi"
    fi
done
