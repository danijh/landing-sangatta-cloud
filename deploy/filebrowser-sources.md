# Menambah source storage per kategori produk

Setiap **kategori produk** FOSSBilling yang punya produk storage
(`config.storage` terisi) menjadi SATU source FileBrowser tersendiri.
Nama source = title kategori; scope user selalu `/u<client_id>`; layout
object B2 = `clients/<slug-kategori>/u<client_id>/`. Antar kategori
terisolasi penuh — user bisa punya paket di satu, beberapa, atau semua
kategori sekaligus.

## Resolusi otomatis (sudah di kode)

`storageProductInfoFromFbProduct()` di `public/api/fossbilling-auth.php`:

1. `config.storage_source` di produk → slug eksplisit (override manual,
   menang atas kategori).
2. Kosong → **slug kategori** (`filebrowserSlugify(category.title)`).
3. Kosong → slug produk (fallback lama).

`filebrowserSourcePath()` memetakan:

- slug ada di `storage/filebrowser.php → source_paths` → path eksplisit.
- slug = slug kategori produk → `s3_category_root` + `/` + slug
  (default `/s3/fb-main/clients`).
- lainnya → `FILEBROWSER_SOURCE` + `/` + slug (legacy `/juicefs/*`).

Jadi untuk kategori baru cukup: buat kategori + produk storage di admin
FOSSBilling — spec/scope/kuota/grace/purge mengikuti otomatis. Yang harus
dilakukan manual hanyalah **mendaftarkan source-nya di FileBrowser**
(satu kali per kategori).

## Prasyarat: key B2 bersama `fb-clients`

Semua source kategori memakai SATU app key B2 `fb-clients`
(keyID `004d2ff148114ac0000000018`) yang di-scope ke prefix `clients/`
— dibuat via `filebrowser b2 provision`. Secret-nya disimpan sebagai
`B2_APP_KEY_CLIENTS` di `.env` dan diteruskan ke container lewat
`docker-compose.yml` (`environment:`). Kalau env ini hilang, SEMUA
source kategori gagal auth — jangan dihapus.

## Cara menambah source kategori baru

Contoh: kategori baru "Enterprise" → slug `enterprise` → prefix
`clients/enterprise/` → path backend `/s3/fb-main/clients/enterprise`.

### 1. Pastikan produk storage di kategori itu enabled

Di admin FOSSBilling: produk → `config.storage` = kuota (mis. `1 TB`),
`config.storage_grace_hours` opsional. `storage_source` dikosongkan
agar fallback ke slug kategori.

### 2. Tambahkan entry di `data/config/config.yaml`

Di `server.sources`, sejajar entry S3 lain:

```yaml
    - path: "s3://fb-main/clients/enterprise"
      name: "Enterprise"
      config:
        defaultEnabled: false
        s3:
          endpoint: "https://s3.us-west-004.backblazeb2.com"
          region: "us-west-004"
          accessKey: "004d2ff148114ac0000000018"
          secretKey: ${B2_APP_KEY_CLIENTS}
          presignTTLSeconds: 900
```

- `path` = `s3://<bucket>/clients/<slug-kategori>` — HARUS sama persis
  dengan hasil `filebrowserSourcePath()` (slug = slugify title kategori).
- `name` = title kategori persis (tampil di sidebar FileBrowser).
- `accessKey`/`secretKey` = key `fb-clients` (sama untuk semua kategori).

Alternatif key per-kategori (isolasi lebih ketat): jalankan
`docker exec -e B2_KEY_ID=... -e B2_APP_KEY=... filebrowser-quantum
filebrowser b2 provision <slug> --bucket fb-main --prefix clients/<slug>/`
lalu pakai keyID/secret baru + env var baru di `.env`/compose. Untuk
kebanyakan kasus key bersama sudah cukup — isolasi user tetap ditegakkan
scope FileBrowser, bukan key B2.

### 3. Restart container (wajib — sources hanya dibaca saat boot)

```bash
cd /media/sda1/Projects/filebrowser-quantum
docker compose up -d      # env berubah → recreate; config.yaml di-mount
# atau bila hanya config.yaml berubah:
docker restart filebrowser-quantum
```

Verifikasi:

```bash
docker logs filebrowser-quantum --tail 20 | grep -i source
docker exec filebrowser-quantum filebrowser user list | head
```

### 4. Tidak ada langkah lain

`filebrowser-storage-sync.sh` (cron tiap menit) membaca spec yang kini
memuat `/s3/fb-main/clients/enterprise` dan otomatis `scope-sync` +
`quota-sync` user yang punya order di kategori itu. Sidebar link muncul
sendiri. Sampai source didaftarkan, scope-sync untuk path itu gagal
dengan pesan "gagal/dilewati — coba lagi nanti" di
`storage/filebrowser-storage-sync.log` — normal, akan berhasil begitu
source terdaftar + restart.

## Migrasi data antar prefix (bila perlu memindah object lama)

```bash
B2_KEY_ID=004d2ff148114ac0000000018 B2_APP_KEY=<B2_APP_KEY_CLIENTS> \
python3 deploy/b2-prefix-copy.py --bucket fb-main \
    --from clients/test/u1/ --to clients/personal/u1/ --apply --delete-source
```

Script ini pakai key `fb-clients` (bisa akses semua `clients/`). Key
per-source (mis. `...017` untuk `clients/test/`) TIDAK bisa copy lintas
prefix — pakai fb-clients untuk migrasi.

## Catatan

- Source yang tidak lagi dipakai kategori manapun dibiarkan di config —
  scope-sync replace semantics tetap mencabut scope user darinya.
- Data client = ciphertext FBQENC opaque; memindah/menghapus object
  tidak memerlukan penanganan kunci.
- Penghapusan pasca-grace tetap jalan via `deploy/b2-orphan-purge.py` —
  ia membaca `decommission` dari spec dan menghapus prefix scope
  (`clients/<kategori>/u<cid>/`) setelah retensi.
