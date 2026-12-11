#!/usr/bin/env bash
# Sinkronisasi storage FileBrowser Quantum untuk client FOSSBilling.
#
# Jalan via cron bareng filebrowser-provision.sh:
#   * * * * * /path/website-jfs/deploy/filebrowser-storage-sync.sh /path/website-jfs/storage >> /var/log/filebrowser-storage-sync.log 2>&1
#
# Input:
#   <storage-dir>/filebrowser-storage/<client_id>.json — ditulis
#   public/api/fossbilling-auth.php (action services / storage-refresh),
#   format v2 (satu FileBrowser source per produk storage):
#     {"client_id":N,"username":"user@example.com",
#      "sources":["/juicefs/global-vault","/juicefs/global-turbo"],
#      "scopes":[{"source":"/juicefs/global-vault","scope":"/u12",
#                 "name":"Global Vault 1 TB","quotaBytes":1073741824,
#                 "grace":false}],
#      "decommission":[{"source":"...","scope":"/u12"}],"updated_at":"..."}
#
# Output:
#   <storage-dir>/filebrowser-state/<client_id>.json — dibaca action services:
#     {"username":"...","quotas":{"/juicefs/global-vault::/u12":
#        {"used_bytes":N,"limit_bytes":N}},"updated_at":"..."}
#
# Environment opsional:
#   FB_CONTAINER   — nama container filebrowser (default: filebrowser-quantum)
#   FB_BINARY      — path binary di dalam container (default: filebrowser)
#   FB_DB          — path host ke database.sqlite filebrowser untuk membaca
#                    pemakaian kuota (quota_counters) dan index_info (nama
#                    source index). Kosong → fallback du saja.
#   FB_INDEX_DB    — path host ke index_all.db filebrowser untuk membaca
#                    pemakaian kuota source non-lokal (S3) dari index_items.
#                    Default: ../tmp/sql/index_all.db relatif ke FB_DB.
#   FB_HOST_MAP    — pasangan "<container-prefix>=<host-prefix>" dipisah koma,
#                    untuk mengubah path backend (mis. /juicefs) ke path host
#                    saat menghitung used_bytes dengan du. Default:
#                    "/juicefs=/media/sda1/juicefs". Kosong → pakai FB_DB saja.
#
# Perilaku:
#   - Setiap source produk di-sync terpisah: scope user = /u<client_id> di
#     dalam source produk tsb (`filebrowser user scope-sync --source <src>`).
#     Karena scope-sync me-replace semua scope user untuk source tersebut,
#     scope yang tidak ada di spec otomatis tercabut (revokasi grace habis).
#   - Kuota per (user, source, /u<cid>) via `filebrowser user quota-sync`
#     (FolderQuota user-bound, meter index_size — akurat termasuk file lama).
#   - Folder fisik dibuat dengan mkdir -p di <source><scope> di container.
#   - 'sources' berisi SEMUA source produk yang dikenal agar client yang
#     kehilangan semua order tetap di-revoke di tiap source.
#   - decommission hanya informatif — revokasi sudah ditangani replace
#     semantics di atas. DATA TIDAK PERNAH DIHAPUS.
#   - spec untuk user yang belum ada di filebrowser dibiarkan (dicoba lagi
#     run berikutnya — user dibuat oleh filebrowser-provision.sh).

set -euo pipefail

STORAGE_DIR="$(cd "${1:?Usage: $0 <website-storage-dir>}" && pwd)"
SPEC_DIR="$STORAGE_DIR/filebrowser-storage"
STATE_DIR="$STORAGE_DIR/filebrowser-state"
FB_CONTAINER="${FB_CONTAINER:-filebrowser-quantum}"
FB_BINARY="${FB_BINARY:-filebrowser}"
FB_DB="${FB_DB:-}"
FB_INDEX_DB="${FB_INDEX_DB:-}"
if [ -z "$FB_INDEX_DB" ] && [ -n "$FB_DB" ]; then
    FB_INDEX_DB="$(dirname "$FB_DB")/../tmp/sql/index_all.db"
fi
FB_HOST_MAP="${FB_HOST_MAP-/juicefs=/media/sda1/juicefs}"

[ -d "$SPEC_DIR" ] || exit 0
command -v php >/dev/null || { echo "php CLI dibutuhkan"; exit 1; }
command -v docker >/dev/null || { echo "docker CLI dibutuhkan"; exit 1; }

mkdir -p "$STATE_DIR"

fb_cli() {
    docker exec "$FB_CONTAINER" "$FB_BINARY" --no-input "$@"
}

host_path() {
    # $1 = backend path di container → path host via FB_HOST_MAP
    local p="$1" pair cpre hpre
    local IFS=','
    for pair in $FB_HOST_MAP; do
        cpre="${pair%%=*}"; hpre="${pair#*=}"
        [ "$cpre" = "$hpre" ] && continue
        case "$p" in
            "$cpre"|"$cpre"/*) printf '%s%s\n' "$hpre" "${p#"$cpre"}"; return ;;
        esac
    done
    printf '%s\n' "$p"
}

quota_usage() {
    # $1 = username, $2 = source backend path, $3 = quota path (/u<cid>)
    # Meter index_size tidak mengisi quota_counters — hitung dari filesystem
    # (source lokal) atau index DB FileBrowser (source S3).
    local host; host="$(host_path "$2$3")"
    if [ -d "$host" ]; then
        du -sb "$host" 2>/dev/null | awk '{print $1}' && return
    fi
    # Source non-lokal (S3): tidak ada path host untuk du dan meter index_size
    # tidak mengisi quota_counters. Usage dibaca dari index FileBrowser:
    # index_info (di FB_DB) memetakan backend path -> nama source index,
    # index_items (di FB_INDEX_DB) menyimpan size rollup per folder.
    if [ -n "$FB_INDEX_DB" ] && [ -f "$FB_INDEX_DB" ] && [ -n "$FB_DB" ] && [ -f "$FB_DB" ]; then
        local src_esc path_esc idx_source idx_path idx_size idx_source_esc idx_path_esc
        src_esc="${2//\'/\'\'}"; path_esc="${3//\'/\'\'}"
        idx_source="$(sqlite3 "file:$FB_DB?mode=ro" \
            "SELECT source FROM index_info WHERE path = '$src_esc' LIMIT 1" 2>/dev/null)"
        if [ -n "$idx_source" ]; then
            idx_path="${path_esc%/}/"
            idx_source_esc="${idx_source//\'/\'\'}"; idx_path_esc="${idx_path//\'/\'\'}"
            idx_size="$(sqlite3 "file:$FB_INDEX_DB?immutable=1" \
                "SELECT size FROM index_items WHERE source = '$idx_source_esc' AND path = '$idx_path_esc' AND is_dir = 1 LIMIT 1" 2>/dev/null)"
            if [ -z "$idx_size" ]; then
                idx_size="$(sqlite3 "file:$FB_INDEX_DB?immutable=1" \
                    "SELECT COALESCE(SUM(size),0) FROM index_items WHERE source = '$idx_source_esc' AND is_dir = 0 AND path LIKE '$idx_path_esc%'" 2>/dev/null)"
            fi
            case "$idx_size" in
                ''|*[!0-9]*) idx_size=0 ;;
            esac
            echo "$idx_size"; return
        fi
    fi
    [ -n "$FB_DB" ] && [ -f "$FB_DB" ] || { echo 0; return; }
    local user="${1//\'/\'\'}" source="${2//\'/\'\'}" path="${3//\'/\'\'}"
    sqlite3 "file:$FB_DB?mode=ro" \
        "SELECT COALESCE(c.used_bytes,0) FROM quotas q
         LEFT JOIN quota_counters c ON c.quota_id = q.id
         WHERE q.source = '$source' AND q.path = '$path'
           AND q.user_id = (SELECT user_id FROM users WHERE username = '$user')" \
        2>/dev/null | grep -E '^[0-9]+$' || echo 0
}

shopt -s nullglob
for spec in "$SPEC_DIR"/*.json; do
    CLIENT_ID="$(basename "$spec" .json)"
    case "$CLIENT_ID" in ''|*[!0-9]*) continue ;; esac

    # Ekstrak field utama; spec cacat dipindah ke failed/ agar tidak loop.
    eval "$(php -r '
        $r = json_decode(file_get_contents($argv[1]), true);
        $cid  = is_array($r) ? (int)($r["client_id"] ?? 0) : 0;
        $user = is_array($r) ? trim((string)($r["username"] ?? "")) : "";
        $srcs = is_array($r) && is_array($r["sources"] ?? null) ? $r["sources"] : [];
        $sc   = is_array($r) && is_array($r["scopes"] ?? null) ? $r["scopes"] : [];
        $ok = $cid > 0 && filter_var($user, FILTER_VALIDATE_EMAIL);
        if (!$ok) { echo "INVALID=1\n"; exit; }
        echo "USERNAME=" . escapeshellarg($user) . "\n";
        // Normalisasi: scopes valid = punya source+scope path absolut.
        // scopes_by_source: {"<src>": {"access":[...], "quotas":[...]}}
        $bySource = [];
        foreach ($srcs as $s) {
            $s = is_string($s) ? trim($s) : "";
            if ($s !== "" && str_starts_with($s, "/")) $bySource[$s] = ["access" => [], "quotas" => []];
        }
        foreach ($sc as $s) {
            if (!is_array($s)) continue;
            $src = trim((string)($s["source"] ?? ""));
            $p = trim((string)($s["scope"] ?? ""));
            if ($src === "" || $p === "" || !str_starts_with($p, "/")) continue;
            if (!isset($bySource[$src])) $bySource[$src] = ["access" => [], "quotas" => []];
            $accessEntry = ["scope" => $p];
            // permissions opsional per scope (mis. read-only saat grace
            // period) — diteruskan ke `user scope-sync`.
            if (isset($s["permissions"]) && is_array($s["permissions"])) {
                $accessEntry["permissions"] = $s["permissions"];
            }
            $bySource[$src]["access"][] = $accessEntry;
            $qb = (int)($s["quotaBytes"] ?? 0);
            // meter index_size: akurat termasuk file yang sudah ada (index
            // dimuat di server; CLI fallback ke accounted bila index belum siap).
            if ($qb > 0) $bySource[$src]["quotas"][] = ["path" => $p, "limitBytes" => $qb, "meter" => "index_size"];
        }
        echo "BYSOURCE_JSON=" . escapeshellarg(json_encode($bySource)) . "\n";
    ' "$spec")"

    if [ "${INVALID:-0}" = "1" ] || [ -z "${USERNAME:-}" ]; then
        mkdir -p "$SPEC_DIR/failed"
        mv "$spec" "$SPEC_DIR/failed/$CLIENT_ID.json"
        echo "!! spec $CLIENT_ID tidak valid — dipindah ke failed/"
        continue
    fi

    # php mencetak per source: "<src>\t<access-json>\t<quotas-json>\t<mkdir-paths>"
    ROWS="$(BYSOURCE="$BYSOURCE_JSON" php -r '
        $by = json_decode(getenv("BYSOURCE"), true) ?: [];
        foreach ($by as $src => $g) {
            $access = json_encode($g["access"] ?? []);
            $quotas = json_encode($g["quotas"] ?? []);
            $dirs = [];
            foreach (($g["access"] ?? []) as $a) {
                $p = (string)($a["scope"] ?? "");
                if (preg_match("#^/u[0-9]+$#", $p)) $dirs[] = $src . $p;
            }
            echo $src, "\t", $access, "\t", $quotas, "\t", implode(" ", $dirs), "\n";
        }')"

    while IFS=$'\t' read -r source access_json quotas_json dirs; do
        [ -n "$source" ] || continue
        # Buat folder fisik (di dalam container) untuk tiap scope /u<cid>.
        # Source S3 (/s3/...) tidak punya filesystem lokal — folder dibuat
        # implisit oleh object key, jadi mkdir dilewati.
        for d in $dirs; do
            case "$d" in
                /s3/*|s3://*) continue ;;
            esac
            docker exec "$FB_CONTAINER" mkdir -p "$d" >/dev/null 2>&1 \
                || echo "!! GAGAL mkdir $d (client $CLIENT_ID)"
        done

        if ! fb_cli user scope-sync "$USERNAME" --source "$source" --scopes "$access_json" >/dev/null 2>&1; then
            echo ".. scope-sync $USERNAME @ $source (client $CLIENT_ID) gagal/dilewati — coba lagi nanti"
            continue
        fi
        if ! fb_cli user quota-sync "$USERNAME" --source "$source" --quotas "$quotas_json" >/dev/null 2>&1; then
            echo "!! quota-sync $USERNAME @ $source (client $CLIENT_ID) gagal — scope tetap aktif"
        fi
    done <<< "$ROWS"

    # Tulis state file untuk dashboard: limit dari spec, used_bytes dari
    # quota_counters (bila FB_DB diset) per "<source>::<scope>".
    USED_TSV="$(mktemp)"
    BYSOURCE="$BYSOURCE_JSON" php -r '
        $by = json_decode(getenv("BYSOURCE"), true) ?: [];
        foreach ($by as $src => $g) {
            foreach (($g["quotas"] ?? []) as $q) {
                $p = (string)($q["path"] ?? "");
                $qb = (int)($q["limitBytes"] ?? 0);
                if ($p !== "" && $qb > 0) echo $src, "::", $p, "\t", $qb, "\n";
            }
        }' > "$USED_TSV"

    while IFS=$'\t' read -r qkey qbytes; do
        [ -n "$qkey" ] || continue
        qsrc="${qkey%%::*}"; qpath="${qkey##*::}"
        used="$(quota_usage "$USERNAME" "$qsrc" "$qpath")"
        printf '%s\t%s\t%s\n' "$qkey" "$qbytes" "$used" >> "$USED_TSV.used"
    done < "$USED_TSV"

    BYSOURCE="$BYSOURCE_JSON" php -r '
        $r = json_decode(file_get_contents($argv[1]), true);
        $by = json_decode(getenv("BYSOURCE"), true) ?: [];
        $used = [];
        $fh = @fopen($argv[2], "r");
        if ($fh) {
            while (($line = fgets($fh)) !== false) {
                $cols = explode("\t", trim($line));
                if (count($cols) === 3) $used[$cols[0]] = (int) $cols[2];
            }
            fclose($fh);
        }
        $quotas = [];
        foreach ($by as $src => $g) {
            foreach (($g["quotas"] ?? []) as $q) {
                $p = (string)($q["path"] ?? "");
                $qb = (int)($q["limitBytes"] ?? 0);
                if ($p === "" || $qb <= 0) continue;
                $key = $src . "::" . $p;
                $quotas[$key] = ["limit_bytes" => $qb, "used_bytes" => $used[$key] ?? 0];
            }
        }
        $out = ["username" => (string)($r["username"] ?? ""),
                "quotas" => $quotas, "updated_at" => date("c")];
        file_put_contents($argv[3], json_encode($out, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
    ' "$spec" "$USED_TSV.used" "$STATE_DIR/$CLIENT_ID.json"
    rm -f "$USED_TSV" "$USED_TSV.used"

    echo "storage client $CLIENT_ID ($USERNAME): $(BYSOURCE="$BYSOURCE_JSON" php -r '$j=json_decode(getenv("BYSOURCE"),true);$n=0;foreach((array)$j as $g){$n+=count($g["quotas"]??[]);}echo $n;') scope/kuota tersinkron"
done
