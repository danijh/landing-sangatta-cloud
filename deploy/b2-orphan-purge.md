# B2 orphan purge — hapus data client setelah grace + retensi

Script `deploy/b2-orphan-purge.py` menghapus data FileBrowser client yang
sudah melewati **grace period + masa retensi**.

## Alur

1. `writeFilebrowserStorageSpec` (fossbilling-auth.php) menulis scope yang
   grace-nya habis ke `decommission` dalam
   `storage/filebrowser-storage/<client_id>.json`.
2. Script membaca `decommission` tiap run, mencatat `first_seen` di
   `storage/filebrowser-purge/<hash>.json` — **retensi dihitung dari
   first-seen**, default 30 hari (`--retention-days`).
3. Setelah retensi lewat → semua object di bawah prefix scope
   (mis. `clients/test/u3/`) dihapus dari bucket B2 via S3 API.
4. Kalau client renew selama retensi, scope-nya muncul lagi di `scopes`
   spec → purge **dibatalkan otomatis** dan marker dihapus. Data tidak
   pernah disentuh selama itu.

Hanya source `/s3/<bucket>/<prefix>` yang diproses — source non-S3
di-skip dengan peringatan.

## Credential

Sama seperti `b2-prefix-cleanup.py` — key B2 dari env container
`filebrowser-quantum` (lihat `deploy/b2-cleanup.md`).

## Cara jalan

Dry-run (selalu aman, tidak menghapus):

```bash
cd /home/danijh/Projects/website-jfs
B2_KEY_ID="004d2ff148114ac0000000017" \
B2_APP_KEY="<nilai B2_APP_KEY_TEST>" \
python3 deploy/b2-orphan-purge.py --storage-dir storage
```

Hapus beneran:

```bash
python3 deploy/b2-orphan-purge.py --storage-dir storage --apply
```

Retensi custom:

```bash
python3 deploy/b2-orphan-purge.py --storage-dir storage --retention-days 14 --apply
```

## Cron

Sudah dipasang harian 04:20 (user danijh):

```
20 4 * * * B2_KEY_ID=... B2_APP_KEY=... python3 .../b2-orphan-purge.py --storage-dir .../storage --apply >> .../storage/filebrowser-orphan-purge.log 2>&1
```

## Catatan

- Marker `first_seen` dibuat saat decommission **pertama kali terlihat**,
  termasuk saat dry-run — jadi jam retensi mulai berjalan sejak scope
  masuk decommission, bukan sejak script diaktifkan.
- Index FileBrowser tidak dibersihkan eksplisit — object yang dihapus
  hilang dari listing saat indexer rescan; user terkait sudah tidak punya
  scope jadi tidak terlihat siapapun.
- scope `/u<cid>` di source non-S3 (mis. sisa `/juicefs/*`) tidak ikut
  terhapus — penanganannya manual.
- Enkripsi FBQENC tidak relevan di sini: object adalah ciphertext opaque,
  dihapus sebagai blob apa adanya.
