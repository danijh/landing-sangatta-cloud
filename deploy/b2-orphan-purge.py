#!/usr/bin/env python3
"""Hapus data client FileBrowser yang sudah lewat grace + retensi.

Alur:
  1. Baca storage/filebrowser-storage/*.json → entri `decommission`
     (scope yang grace period-nya sudah habis, ditulis
     writeFilebrowserStorageSpec di fossbilling-auth.php).
  2. Tandai first-seen di storage/filebrowser-purge/<key>.json — retensi
     dihitung dari sini (default 30 hari, --retention-days).
  3. Setelah retensi lewat → hapus SEMUA object di bawah prefix scope
     (mis. clients/test/u3/) di bucket B2 via S3 API.
  4. Scope yang sudah tidak lagi decommission (client renew) di-skip dan
     marker-nya dihapus — data tidak pernah disentuh.

Hanya source backend /s3/<bucket>/<prefix> yang diproses; source lain
(dulu /juicefs/*) di-skip dengan peringatan.

Default DRY-RUN. Tambahkan --apply untuk benar-benar menghapus.

Credentials:
    export B2_KEY_ID="..."   # accessKey source /s3/fb-main/clients/test
    export B2_APP_KEY="..."  # lihat deploy/b2-cleanup.md

Contoh:
    python3 deploy/b2-orphan-purge.py --storage-dir storage
    python3 deploy/b2-orphan-purge.py --storage-dir storage --apply
    python3 deploy/b2-orphan-purge.py --storage-dir storage --retention-days 14 --apply
"""

import argparse
import datetime
import hashlib
import hmac
import json
import os
import sys
import urllib.error
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET

HOST = "s3.us-west-004.backblazeb2.com"
REGION = "us-west-004"
NS = "{http://s3.amazonaws.com/doc/2006-03-01/}"


def _sign(key: bytes, msg: str) -> bytes:
    return hmac.new(key, msg.encode(), hashlib.sha256).digest()


def _creds() -> tuple[str, str]:
    ak = os.environ.get("B2_KEY_ID", "")
    sk = os.environ.get("B2_APP_KEY", "")
    if not ak or not sk:
        sys.exit("Set env B2_KEY_ID dan B2_APP_KEY dulu (lihat deploy/b2-cleanup.md).")
    return ak, sk


def _request(method: str, bucket: str, path: str, query: str, ak: str, sk: str) -> bytes:
    now = datetime.datetime.now(datetime.timezone.utc)
    amz = now.strftime("%Y%m%dT%H%M%SZ")
    ds = now.strftime("%Y%m%d")
    payload_hash = hashlib.sha256(b"").hexdigest()
    ch = f"host:{HOST}\nx-amz-content-sha256:{payload_hash}\nx-amz-date:{amz}\n"
    sh = "host;x-amz-content-sha256;x-amz-date"
    canon_path = "/" + "/".join(
        urllib.parse.quote(seg, safe="") for seg in (bucket + path).split("/") if seg != ""
    )
    cr = f"{method}\n{canon_path}\n{query}\n{ch}\n{sh}\n{payload_hash}"
    scope = f"{ds}/{REGION}/s3/aws4_request"
    sts = (
        "AWS4-HMAC-SHA256\n" + amz + "\n" + scope + "\n"
        + hashlib.sha256(cr.encode()).hexdigest()
    )
    k = _sign(_sign(_sign(_sign(("AWS4" + sk).encode(), ds), REGION), "s3"), "aws4_request")
    sig = hmac.new(k, sts.encode(), hashlib.sha256).hexdigest()
    auth = (
        f"AWS4-HMAC-SHA256 Credential={ak}/{scope},"
        f"SignedHeaders={sh},Signature={sig}"
    )
    req = urllib.request.Request(
        f"https://{HOST}{canon_path}?{query}",
        headers={"host": HOST, "x-amz-content-sha256": payload_hash,
                 "x-amz-date": amz, "Authorization": auth},
        method=method,
    )
    try:
        return urllib.request.urlopen(req, timeout=60).read()
    except urllib.error.HTTPError as e:
        sys.exit(f"S3 {method} {canon_path} gagal: {e.code} {e.read().decode()[:500]}")


def _qs(params: dict) -> str:
    return "&".join(
        f"{urllib.parse.quote(k, safe='')}={urllib.parse.quote(v, safe='')}"
        for k, v in sorted(params.items())
    )


def s3_bucket_prefix(source: str) -> tuple[str, str] | None:
    """'/s3/fb-main/clients/test' atau 's3://fb-main/clients/test' → (bucket, prefix)."""
    s = source.strip()
    if s.startswith("s3://"):
        s = "/" + s[5:]
    if not s.startswith("/s3/"):
        return None
    rest = s[len("/s3/"):].strip("/")
    if "/" not in rest:
        return None
    bucket, prefix = rest.split("/", 1)
    return bucket, prefix.strip("/") + "/"


def list_keys(bucket: str, prefix: str, ak: str, sk: str) -> list[str]:
    keys = []
    token = None
    while True:
        params = {"list-type": "2", "prefix": prefix, "max-keys": "1000"}
        if token:
            params["continuation-token"] = token
        root = ET.fromstring(_request("GET", bucket, "", _qs(params), ak, sk))
        for c in root.findall(NS + "Contents"):
            keys.append(c.find(NS + "Key").text)
        if root.find(NS + "IsTruncated").text != "true":
            break
        token = root.find(NS + "NextContinuationToken").text
    return keys


def delete_key(bucket: str, key: str, ak: str, sk: str) -> None:
    path = "/" + "/".join(urllib.parse.quote(seg, safe="") for seg in key.split("/"))
    _request("DELETE", bucket, path, "", ak, sk)


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--storage-dir", default="storage",
                    help="Direktori storage website-jfs (berisi filebrowser-storage/)")
    ap.add_argument("--retention-days", type=float, default=30.0,
                    help="Hari retensi setelah decommission sebelum hapus (default 30)")
    ap.add_argument("--apply", action="store_true",
                    help="Benar-benar menghapus (default: dry-run)")
    args = ap.parse_args()

    spec_dir = os.path.join(args.storage_dir, "filebrowser-storage")
    marker_dir = os.path.join(args.storage_dir, "filebrowser-purge")
    os.makedirs(marker_dir, exist_ok=True)
    if not os.path.isdir(spec_dir):
        sys.exit(f"Spec dir tidak ada: {spec_dir}")

    ak, sk = _creds()
    now = datetime.datetime.now(datetime.timezone.utc)
    retention = datetime.timedelta(days=args.retention_days)

    # Kumpulkan decommission per spec + scope aktif (untuk cross-check).
    pending = {}   # marker_key -> {client_id, source, scope, bucket, prefix}
    active_scopes = set()
    for fname in sorted(os.listdir(spec_dir)):
        if not fname.endswith(".json"):
            continue
        path = os.path.join(spec_dir, fname)
        try:
            spec = json.load(open(path))
        except Exception:
            continue
        cid = spec.get("client_id")
        for s in spec.get("scopes") or []:
            src = s.get("source", "")
            sc = s.get("scope", "")
            if src and sc:
                active_scopes.add((src, sc))
        for d in spec.get("decommission") or []:
            src = d.get("source", "")
            sc = d.get("scope", "")
            if not src or not sc:
                continue
            bp = s3_bucket_prefix(src)
            if bp is None:
                print(f".. lewati non-S3 decommission client {cid}: {src}{sc}")
                continue
            bucket, prefix = bp
            key = hashlib.sha1(f"{cid}|{src}|{sc}".encode()).hexdigest()[:16]
            pending[key] = {
                "client_id": cid, "source": src, "scope": sc,
                "bucket": bucket, "prefix": prefix + sc.strip("/") + "/",
                "marker": os.path.join(marker_dir, f"{key}.json"),
            }

    # Marker untuk entri yang sudah tidak decommission → hapus (client pulih).
    for fname in os.listdir(marker_dir):
        if fname.endswith(".json") and fname[:-5] not in pending:
            # Hanya hapus marker yang key-nya tidak ada lagi; marker dibuat
            # hanya untuk decommission, jadi aman dihapus.
            os.remove(os.path.join(marker_dir, fname))

    purged = 0
    for key, item in sorted(pending.items(), key=lambda kv: str(kv[1]["client_id"])):
        marker = item["marker"]
        first_seen = None
        if os.path.exists(marker):
            try:
                first_seen = datetime.datetime.fromisoformat(
                    json.load(open(marker)).get("first_seen", ""))
            except Exception:
                first_seen = None
        if first_seen is None:
            first_seen = now
            if not args.apply:
                print(f"[dry] mulai retensi client {item['client_id']} {item['source']}{item['scope']}")
            with open(marker, "w") as fh:
                json.dump({
                    "client_id": item["client_id"],
                    "source": item["source"], "scope": item["scope"],
                    "first_seen": first_seen.isoformat(),
                }, fh)
            continue

        age = now - first_seen
        remaining = retention - age
        label = f"client {item['client_id']} {item['bucket']}/{item['prefix']}"
        if remaining > datetime.timedelta(0):
            print(f".. retensi {label}: sisa {remaining.days}h{remaining.seconds//3600 % 24:02d}j")
            continue

        # Cross-check: scope tidak boleh muncul lagi di 'scopes' manapun.
        if (item["source"], item["scope"]) in active_scopes:
            print(f"!! {label}: scope aktif kembali — purge dibatalkan")
            os.remove(marker)
            continue

        keys = list_keys(item["bucket"], item["prefix"], ak, sk)
        total = len(keys)
        size = 0
        print(f"{'HAPUS' if args.apply else '[dry] HAPUS'} {label}: {total} objects")
        if args.apply:
            for i, k in enumerate(keys, 1):
                delete_key(item["bucket"], k, ak, sk)
                size += 1
                if i % 500 == 0:
                    print(f"   ... {i}/{total}")
            os.remove(marker)
            purged += 1
            print(f"   selesai: {total} object dihapus")

    print(f"Selesai. {'Dihapus: ' + str(purged) + ' scope' if args.apply else '(dry-run — jalankan --apply untuk menghapus)'}")


if __name__ == "__main__":
    main()
