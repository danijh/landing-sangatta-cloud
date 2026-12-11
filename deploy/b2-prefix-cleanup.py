#!/usr/bin/env python3
"""Hapus object "lepas" (bukan di dalam folder u<N>/) di prefix B2 FileBrowser.

Scope client FileBrowser selalu /u<client_id>, jadi object yang letaknya
langsung di root prefix (mis. clients/test/image_xxx.jpg) tidak bisa
diakses scope manapun — aman dihapus.

Default DRY-RUN. Tambahkan --apply untuk benar-benar menghapus.

Credentials (JANGAN di-hardcode):
    export B2_KEY_ID="004d2ff148114ac0000000017"
    export B2_APP_KEY="..."   # lihat deploy/b2-cleanup.md

Contoh:
    python3 deploy/b2-prefix-cleanup.py --prefix clients/test/
    python3 deploy/b2-prefix-cleanup.py --prefix clients/test/ --apply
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
BUCKET = "fb-main"
NS = "{http://s3.amazonaws.com/doc/2006-03-01/}"


def _sign(key: bytes, msg: str) -> bytes:
    return hmac.new(key, msg.encode(), hashlib.sha256).digest()


def _creds() -> tuple[str, str]:
    ak = os.environ.get("B2_KEY_ID", "")
    sk = os.environ.get("B2_APP_KEY", "")
    if not ak or not sk:
        sys.exit("Set env B2_KEY_ID dan B2_APP_KEY dulu (lihat deploy/b2-cleanup.md).")
    return ak, sk


def _request(method: str, path: str, query: str, ak: str, sk: str) -> bytes:
    now = datetime.datetime.now(datetime.timezone.utc)
    amz = now.strftime("%Y%m%dT%H%M%SZ")
    ds = now.strftime("%Y%m%d")
    payload_hash = hashlib.sha256(b"").hexdigest()
    ch = f"host:{HOST}\nx-amz-content-sha256:{payload_hash}\nx-amz-date:{amz}\n"
    sh = "host;x-amz-content-sha256;x-amz-date"
    cr = f"{method}\n/{BUCKET}{path}\n{query}\n{ch}\n{sh}\n{payload_hash}"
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
        f"https://{HOST}/{BUCKET}{path}?{query}",
        headers={"host": HOST, "x-amz-content-sha256": payload_hash,
                 "x-amz-date": amz, "Authorization": auth},
        method=method,
    )
    try:
        return urllib.request.urlopen(req, timeout=60).read()
    except urllib.error.HTTPError as e:
        sys.exit(f"S3 {method} {path} gagal: {e.code} {e.read().decode()[:500]}")


def _qs(params: dict) -> str:
    return "&".join(
        f"{urllib.parse.quote(k, safe='')}={urllib.parse.quote(v, safe='')}"
        for k, v in sorted(params.items())
    )


def list_objects(prefix: str, ak: str, sk: str) -> list[tuple[str, int]]:
    """List semua object di bawah prefix (tanpa delimiter)."""
    out = []
    token = None
    while True:
        params = {"list-type": "2", "prefix": prefix, "max-keys": "1000"}
        if token:
            params["continuation-token"] = token
        root = ET.fromstring(_request("GET", "", _qs(params), ak, sk))
        for c in root.findall(NS + "Contents"):
            out.append((c.find(NS + "Key").text, int(c.find(NS + "Size").text)))
        if root.find(NS + "IsTruncated").text != "true":
            break
        token = root.find(NS + "NextContinuationToken").text
    return out


def delete_object(key: str, ak: str, sk: str) -> None:
    # Object key di-encode per segment path; slash tetap literal.
    path = "/" + "/".join(urllib.parse.quote(seg, safe="") for seg in key.split("/"))
    _request("DELETE", path, "", ak, sk)


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--prefix", default="clients/test/",
                    help="Prefix bucket yang discan (default clients/test/)")
    ap.add_argument("--apply", action="store_true",
                    help="Benar-benar menghapus (default: dry-run)")
    args = ap.parse_args()

    prefix = args.prefix if args.prefix.endswith("/") else args.prefix + "/"
    ak, sk = _creds()

    loose = []
    folders = {}
    for key, size in list_objects(prefix, ak, sk):
        rel = key[len(prefix):]
        if "/" in rel:
            top = rel.split("/", 1)[0]
            n, b = folders.get(top, (0, 0))
            folders[top] = (n + 1, b + size)
        else:
            loose.append((key, size))

    print(f"Prefix: {BUCKET}/{prefix}")
    print("Folder u<N>/ (TIDAK disentuh):")
    for name in sorted(folders):
        n, b = folders[name]
        print(f"  {name}/: {n} objects, {b} bytes ({b / 1073741824:.3f} GiB)")
    print(f"Object lepas di root: {len(loose)}")
    for key, size in loose:
        print(f"  {key}  ({size} bytes)")

    if not loose:
        print("Tidak ada yang perlu dihapus.")
        return
    if not args.apply:
        print("\nDRY-RUN — jalankan dengan --apply untuk menghapus.")
        return

    for key, _ in loose:
        delete_object(key, ak, sk)
        print(f"dihapus: {key}")
    print(f"Selesai: {len(loose)} object dihapus.")


if __name__ == "__main__":
    main()
