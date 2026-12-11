# B2 prefix cleanup — hapus object lepas di storage FileBrowser

Script `deploy/b2-prefix-cleanup.py` menghapus object yang letaknya
**langsung di root prefix** bucket B2 (mis. `clients/test/image_xxx.jpg`),
yang tidak berada di dalam folder `u<client_id>/` mana pun.

Kenapa aman: scope FileBrowser client selalu `/u<client_id>` di dalam
source, jadi object di root prefix tidak bisa diakses client manapun —
ini data yatim (sisa upload test, file yang lolos dari folder scope).

Script **tidak menyentuh** folder `u<N>/` — hanya melaporkannya.

## Credential

Key B2 ada di env container `filebrowser-quantum` (sama dengan yang dipakai
source S3 di `config.yaml`). Ambil dengan:

```bash
docker inspect filebrowser-quantum --format '{{range .Config.Env}}{{println .}}{{end}}' \
  | grep '^B2_APP_KEY_TEST='
```

Lalu export (ganti nilainya):

```bash
export B2_KEY_ID="004d2ff148114ac0000000017"   # accessKey source /s3/fb-main/clients/test
export B2_APP_KEY="<nilai B2_APP_KEY_TEST>"
```

Untuk prefix `clients/testclient/` pakai key `...0016` + `B2_APP_KEY_TESTCLIENT`.

## Cara jalan

Dry-run dulu (hanya laporan, tidak menghapus):

```bash
cd /home/danijh/Projects/website-jfs
python3 deploy/b2-prefix-cleanup.py --prefix clients/test/
```

Hapus beneran:

```bash
python3 deploy/b2-prefix-cleanup.py --prefix clients/test/ --apply
```

Prefix lain:

```bash
python3 deploy/b2-prefix-cleanup.py --prefix clients/testclient/ --apply
```

## Catatan

- Hanya butuh Python 3 stdlib — tanpa boto3/aws-cli.
- Object di dalam `u<N>/` TIDAK pernah dihapus script ini. Penghapusan
  folder client (setelah grace habis) adalah tugas terpisah — lihat
  diskusi grace period di AGENTS.md.
- Daftar folder + ukuran selalu dicetak sebelum eksekusi, jadi hasilnya
  bisa dicek dulu di mode dry-run.
