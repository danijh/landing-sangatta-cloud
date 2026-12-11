#!/usr/bin/env python3
"""Copy semua object S3 dari satu prefix ke prefix lain (server-side
CopyObject, tanpa download/upload). Dipakai untuk migrasi layout storage,
mis. clients/test/u3/ -> clients/personal/u3/.

Default DRY-RUN (hanya list + hitung). --apply untuk benar-benar copy.
--delete-source menghapus object sumber SETELAH copy berhasil diverifikasi
(size sama) — tetap hati-hati, gunakan hanya untuk migrasi final.

Credentials (env):
    B2_KEY_ID / B2_APP_KEY  — key dengan read+write pada kedua prefix
    (untuk migrasi lintas kategori pakai key fb-clients scoped clients/;
    key per-source seperti fb-test hanya bisa akses prefix-nya sendiri)

Contoh:
    B2_KEY_ID=... B2_APP_KEY=... python3 deploy/b2-prefix-copy.py \
        --bucket fb-main --from clients/test/u1/ --to clients/personal/u1/
    ... --apply --delete-source
"""

import argparse
import datetime
import hashlib
import hmac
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
        sys.exit("Set env B2_KEY_ID dan B2_APP_KEY dulu.")
    return ak, sk


def _request(method: str, bucket: str, path: str, query: str,
             ak: str, sk: str, headers: dict | None = None) -> bytes:
    now = datetime.datetime.now(datetime.timezone.utc)
    amz = now.strftime("%Y%m%dT%H%M%SZ")
    ds = now.strftime("%Y%m%d")
    payload_hash = hashlib.sha256(b"").hexdigest()
    hdrs = {"host": HOST, "x-amz-content-sha256": payload_hash,
            "x-amz-date": amz}
    if headers:
        hdrs.update(headers)
    signed = ";".join(sorted(hdrs))
    ch = "".join(f"{k}:{hdrs[k]}\n" for k in sorted(hdrs))
    canon_path = "/" + "/".join(
        urllib.parse.quote(seg, safe="") for seg in (bucket + path).split("/") if seg != ""
    )
    cr = f"{method}\n{canon_path}\n{query}\n{ch}\n{signed}\n{payload_hash}"
    scope = f"{ds}/{REGION}/s3/aws4_request"
    sts = ("AWS4-HMAC-SHA256\n" + amz + "\n" + scope + "\n"
           + hashlib.sha256(cr.encode()).hexdigest())
    k = _sign(_sign(_sign(_sign(("AWS4" + sk).encode(), ds), REGION), "s3"), "aws4_request")
    sig = hmac.new(k, sts.encode(), hashlib.sha256).hexdigest()
    hdrs["Authorization"] = (
        f"AWS4-HMAC-SHA256 Credential={ak}/{scope},"
        f"SignedHeaders={signed},Signature={sig}"
    )
    req = urllib.request.Request(
        f"https://{HOST}{canon_path}?{query}", headers=hdrs, method=method,
    )
    try:
        return urllib.request.urlopen(req, timeout=120).read()
    except urllib.error.HTTPError as e:
        sys.exit(f"S3 {method} {canon_path} gagal: {e.code} {e.read().decode()[:500]}")


def _qs(params: dict) -> str:
    return "&".join(
        f"{urllib.parse.quote(k, safe='')}={urllib.parse.quote(v, safe='')}"
        for k, v in sorted(params.items())
    )


def list_keys(bucket: str, prefix: str, ak: str, sk: str) -> list[tuple[str, int]]:
    """Return [(key, size)]."""
    out = []
    token = None
    while True:
        params = {"list-type": "2", "prefix": prefix, "max-keys": "1000"}
        if token:
            params["continuation-token"] = token
        root = ET.fromstring(_request("GET", bucket, "", _qs(params), ak, sk))
        for c in root.findall(NS + "Contents"):
            out.append((c.find(NS + "Key").text,
                        int(c.find(NS + "Size").text)))
        if root.find(NS + "IsTruncated").text != "true":
            break
        token = root.find(NS + "NextContinuationToken").text
    return out


def copy_key(bucket: str, src_key: str, dst_key: str, ak: str, sk: str) -> None:
    path = "/" + "/".join(
        urllib.parse.quote(seg, safe="") for seg in dst_key.split("/")
    )
    copy_src = "/" + urllib.parse.quote(bucket, safe="") + "/" + "/".join(
        urllib.parse.quote(seg, safe="") for seg in src_key.split("/")
    )
    _request("PUT", bucket, path, "", ak, sk,
             headers={"x-amz-copy-source": copy_src})


def delete_key(bucket: str, key: str, ak: str, sk: str) -> None:
    path = "/" + "/".join(
        urllib.parse.quote(seg, safe="") for seg in key.split("/")
    )
    _request("DELETE", bucket, path, "", ak, sk)


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--bucket", required=True)
    ap.add_argument("--from", dest="src", required=True,
                    help="Prefix sumber, mis. clients/test/u1/")
    ap.add_argument("--to", dest="dst", required=True,
                    help="Prefix tujuan, mis. clients/personal/u1/")
    ap.add_argument("--apply", action="store_true",
                    help="Benar-benar copy (default: dry-run)")
    ap.add_argument("--delete-source", action="store_true",
                    help="Hapus object sumber setelah copy terverifikasi")
    args = ap.parse_args()

    src_prefix = args.src.strip("/") + "/"
    dst_prefix = args.dst.strip("/") + "/"
    if src_prefix == dst_prefix:
        sys.exit("Prefix sumber dan tujuan sama.")

    ak, sk = _creds()
    src = list_keys(args.bucket, src_prefix, ak, sk)
    existing_dst = {k for k, _ in list_keys(args.bucket, dst_prefix, ak, sk)}
    total = sum(s for _, s in src)
    print(f"{len(src)} objects, {total/1048576:.1f} MiB: {src_prefix} -> {dst_prefix}")

    if not args.apply:
        for k, s in src[:20]:
            print(f"  {k} ({s} B)")
        if len(src) > 20:
            print(f"  ... +{len(src)-20} lainnya")
        print("(dry-run — tambahkan --apply untuk copy)")
        return

    copied = skipped = 0
    for i, (key, size) in enumerate(src, 1):
        rel = key[len(src_prefix):]
        dst_key = dst_prefix + rel
        if dst_key in existing_dst:
            skipped += 1
            continue
        copy_key(args.bucket, key, dst_key, ak, sk)
        copied += 1
        if i % 100 == 0:
            print(f"   ... {i}/{len(src)}")
    print(f"copy selesai: {copied} object, {skipped} sudah ada")

    if args.delete_source:
        # Verifikasi: semua object sumber harus sudah ada di tujuan.
        dst_now = {k: s for k, s in list_keys(args.bucket, dst_prefix, ak, sk)}
        missing = [k for k, s in src
                   if dst_now.get(dst_prefix + k[len(src_prefix):]) != s]
        if missing:
            sys.exit(f"BATAL hapus sumber: {len(missing)} object belum terverifikasi di tujuan")
        for k, _ in src:
            delete_key(args.bucket, k, ak, sk)
        print(f"sumber dihapus: {len(src)} object")


if __name__ == "__main__":
    main()
