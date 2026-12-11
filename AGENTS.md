# website-jfs — catatan proyek

## Integrasi FileBrowser Quantum (pengganti Nextcloud)

Nextcloud sudah dihapus total dari project ini. Penyimpanan client sekarang
dikelola FileBrowser Quantum (`/media/sda1/Projects/filebrowser-quantum`,
container `filebrowser-quantum`, UI di `http://localhost:8030`).

### Model source: SATU source S3 PER KATEGORI produk storage

Setiap kategori produk FOSSBilling yang punya produk storage menjadi
source FileBrowser tersendiri — nama = title kategori, scope user
`/u<client_id>`, layout B2 `clients/<slug-kategori>/u<client_id>/`.
Kategori saling terisolasi penuh; user bisa aktif di satu/beberapa/
semua kategori. Source baru TIDAK bisa dibuat runtime — harus tambah
entry `server.sources` di config.yaml + restart container (tutorial:
`deploy/filebrowser-sources.md`).

Resolusi `source_slug` (storageProductInfoFromFbProduct):
`config.storage_source` (override manual) → slug kategori produk
(`filebrowserSlugify(category.title)`) → slug produk (fallback lama).
`filebrowserSourcePath()`: `source_paths` eksplisit → slug kategori →
`s3_category_root` (`/s3/fb-main/clients`) → fallback `FILEBROWSER_SOURCE`.

- `personal-storage` → `/s3/fb-main/clients/personal` (data sudah
  dimigrasi dari `clients/test/` via `deploy/b2-prefix-copy.py`).
- Semua source kategori memakai SATU app key B2 `fb-clients`
  (keyID `...018`, scoped prefix `clients/`); secret = env
  `B2_APP_KEY_CLIENTS` di `.env` + `docker-compose.yml`.
- `test` → `/s3/fb-main/clients/test` dan `testclient` →
  `/s3/fb-main/clients/testclient` tetap untuk test manual.
- `/s3/fb-main/clients/test` ada di `revocation_source_paths` — scope
  layout lama dicabut otomatis oleh sync.
- `revocation_source_paths` juga berisi `/juicefs/*` lama — ikut ditulis
  ke `spec.sources` agar sync me-revoke (replace semantics) tiap run.

Semua entry `/juicefs/*` di `config.yaml` FileBrowser sekarang
`config.disabled: true` — source tidak dimuat, jadi tidak bisa dipakai untuk
akses baru. Scope user SELALU `/u<client_id>` di dalam source S3.

- Menambah produk storage baru: isi `config.storage_source` dengan slug yang
  SUDAH ada di `source_paths` (mis. `personal-storage`) agar satu source S3
  dipakai bersama; atau tambah mapping baru + entry `server.sources` S3 di
  `config.yaml` bila memang butuh backend terpisah.
- `FILEBROWSER_SOURCE` (env, default `/juicefs`) = fallback root untuk slug
  yang tidak ada di `source_paths`, BUKAN source storage aktif.

### Environment (wajib untuk php-fpm / php -S)

- `FILEBROWSER_URL` — base URL filebrowser (default contoh `http://127.0.0.1:8030`)
- `FILEBROWSER_JWT_SECRET` — HS256 secret, HARUS sama dengan
  `auth.methods.jwt.secret` di `filebrowser-quantum/data/config/config.yaml`
- `FILEBROWSER_SOURCE` — root prefix source produk (default `/juicefs`)
- `FILEBROWSER_JWT_TTL` — opsional, default 600 detik
- `FILEBROWSER_PROVISION_SECRET` — HMAC webhook provisioning akun
- `STORAGE_REFRESH_TOKEN` — token admin untuk `action=storage-refresh`

Env produksi php-fpm ada di `/etc/php/8.4/fpm/admin-secrets.env` (root-only).

### Alur data

1. Signup FOSSBilling → modul `Filebrowserhook` (repo sangatta-cloud) →
   `public/api/filebrowser-provision.php` → antre `storage/filebrowser-provision/`
   → cron `deploy/filebrowser-provision.sh` → `docker exec filebrowser-quantum
   filebrowser user set <email> --password-hash <hash>`.
2. Dashboard memuat `action=services` → `writeFilebrowserStorageSpec()` menulis
   `storage/filebrowser-storage/<client_id>.json` (format v2: `sources` = semua
   source produk, `scopes` = [{source, scope:/u<cid>, quotaBytes, grace,
   permissions?}] per order aktif/grace). `action=storage-refresh` (cron
   admin) mengisi spec untuk
   SEMUA client.
3. Cron `deploy/filebrowser-storage-sync.sh` membaca spec → per source:
   `user scope-sync --source <src>` (replace semantics — scope yang tidak ada
   di spec otomatis tercabut) + `user quota-sync` (FolderQuota meter
   `index_size`) → menulis `storage/filebrowser-state/<cid>.json`
   (key `"<source>::<scope>"`) untuk dashboard. `mkdir -p` hanya untuk path
   non-S3; source `/s3/*` dilewati (folder dibuat implisit oleh object key).
   `used_bytes` untuk source lokal tetap `du` via `FB_HOST_MAP`; untuk
   source non-lokal (S3) dibaca dari index FileBrowser — `index_info`
   (di `database.sqlite`) memetakan backend path → nama source index,
   lalu `index_items` (di `tmp/sql/index_all.db`, env `FB_INDEX_DB`)
   memberi size rollup folder scope. Limit tetap ditegakkan FileBrowser.
   Grace period: scope tanpa order aktif mengirim `permissions`
   read-only ({view,download} saja — modify/delete/create false) dan
   `quotaBytes` = maks kuota paket grace (bukan jumlah, dan diabaikan bila
   source yang sama punya order aktif). Perilaku berlaku PER SOURCE —
   source lain dengan order aktif tetap full access.
4. Sidebar link per produk dibuat OTOMATIS oleh `scope-sync`
   (`PrepareSidebarLinksForPersist` → `EnsureSidebarLinksFromScopes`),
   tersimpan di `settings.sidebarLinks` user_data.
5. Menu sidebar **Storage** tampil selama client masih punya akses
   FileBrowser: order storage aktif MAUPUN expired tapi masih dalam grace
   period (`hasActiveStoragePackage` — anchor `expires_at` fallback
   `canceled_at`/`created_at` + `storage.grace_hours` default 720 jam,
   mirror logika `writeFilebrowserStorageSpec`). Menu hilang setelah grace
   habis. →
   `action=storage-url` → JWT HS256 (`sub`=email) → iframe
   `FILEBROWSER_URL/?jwt=...` full-page di area konten (bukan modal).
   JWT fresh di-mint tiap kali menu dibuka; session cookie FileBrowser
   (~24 jam) membuat iframe tetap login tanpa refresh. Tombol Storage di
   detail layanan juga `openPage('storage')`.

### Perintah filebrowser CLI kustom (di repo filebrowser-quantum)

- `filebrowser user set <user> --password-hash <bcrypt>`
- `filebrowser user scope-sync <user> --source <src> --scopes '<json>'`
- `filebrowser user quota-sync <user> --source <src> --quotas '<json>'`

Catatan: command `user scope-sync|quota-sync` hanya bisa jalan lewat
`docker exec` (butuh DB lokal). Meter `index_size`/`index_scope` diizinkan
dari CLI (validasi index di-bypass saat `IsCLIMode`); counter
`quota_counters` TIDAK terisi untuk meter index — `used_bytes` dashboard
untuk source lokal dihitung `du` host oleh sync script, untuk S3 dibaca
dari `index_items` (size rollup folder) via `FB_INDEX_DB`; limit kuota
tetap enforced oleh index FileBrowser.

### Isolasi antar client (PENTING)

- `auth.methods.jwt.disableUserCreation: true` di `config.yaml` — JWT untuk
  email tanpa akun ditolak 403. Akun HANYA dibuat via provisioning
  (`user set --password-hash`). Tanpa ini Quantum auto-create user dengan
  scope default → bisa melihat seluruh source.
- Semua `server.sources[*].config.defaultEnabled: false` — user baru tidak
  pernah dapat scope default; akses hanya via `scope-sync`.
- `/srv` juga `defaultEnabled: false` dan scope client sudah dicabut —
  TIDAK ada user non-admin yang punya akses ke folder shared manapun.
- Scope client = `/u<cid>` di dalam SATU source produk. User tidak bisa
  mengakses source lain (403) maupun folder `/u<cid lain>` di source yang
  sama (path di-resolve di bawah scope → 404).
- TIDAK ada user (termasuk admin) yang bisa browsing file client lain —
  scope ditegakkan untuk semua request file (admin flag hanya untuk API
  panel admin). Folder admin/danijh lama dipindah ke
  `/media/sda1/juicefs/_attic/`.
- Perubahan via CLI (`user set|scope-sync|quota-sync|promote`) memberitahu
  server lewat sentinel `database.sqlite.external-change` → server reload
  user cache + folder quotas dalam ~2-4 detik, tanpa restart. Jangan edit
  DB langsung (sqlite3) — cache tidak akan ke-reload.

### Migrasi data (sudah dilakukan 2026-11-27)

Layout lama `/juicefs/u<cid>/<Nama Produk>/` → layout baru
`/juicefs/<slug>/u<cid>/`. Data client dipindah; sisa `u12`, `u_admin`,
`u_danijh`, file lepas → `/media/sda1/juicefs/_attic/`. Scope & kuota
source `/juicefs` lama sudah dicabut dari semua user.

### Insiden 2026-11-30: metadata JuiceFS hilang → reformat

- Redis `juicefs-redis` di-recreate dengan `--appendonly yes`; karena
  `appendonlydir` kosong, Redis start dengan dataset kosong dan mengabaikan
  `dump.rdb` lama → seluruh metadata JuiceFS (inode/chunk map) hilang.
- Recovery gagal → volume di-**format ulang** (UUID baru
  `e6c0b37c-e2b5-4343-bfd3-a0266f2f244c`). Semua file client saat itu hilang;
  object B2 lama (1768 objects di prefix `jfs/`) sudah dihapus manual via B2
  API agar `juicefs format` bisa jalan. File `.sqlite` hasil carving photoref
  di `/media/sda1/f*.sqlite` adalah artefak recovery, bukan data JuiceFS —
  boleh dihapus.
- Pelajaran: JANGAN recreate container `juicefs-redis` sembarangan. Kalau
  perlu ubah command/env, pertimbangkan `redis-cli BGREWRITEAOF` atau dump
  metadata (`juicefs dump`) sebagai backup dulu.
- AOF kini aktif permanen (`appendonly yes --appendfsync everysec` di
  `/home/danijh/Projects/juicefs/docker-compose.yml`).
- Setelah reformat, folder produk + `/u<cid>` dibuat ulang otomatis oleh
  `filebrowser-storage-sync.sh` (mkdir -p per scope) — tidak perlu tindakan.

### Garbage collection JuiceFS (cron mingguan)

- Cron `17 4 * * 0` menjalankan
  `docker exec juicefs juicefs gc redis://redis:6379/1 --compact --delete`
  (log `storage/juicefs-gc.log`). Tanpa flag, `juicefs gc` hanya laporan —
  `--delete` membuang leaked objects (bekas file terhapus client),
  `--compact` merapikan slice kecil. Ini SATU-SATUNYA reclaim space B2
  otomatis — dedup hardlink sudah dibatalkan.

### Verifikasi

- `php -l public/api/fossbilling-auth.php`
- `bash -n deploy/filebrowser-storage-sync.sh`
- `npm run build` (vite + prerender)
- Cron: dua job `* * * * *` untuk `filebrowser-provision.sh` dan
  `filebrowser-storage-sync.sh` (user danijh).

## Perubahan paket storage (upgrade prorata / downgrade terjadwal)

Model baru: semua produk storage satu kategori berbagi SATU source
FileBrowser (config produk: `storage_source` sama, mis. `cloud-storage`);
kuota mengikuti paket aktif — seperti Google Drive. Upgrade tidak
memindahkan file karena scope `/u<cid>` tetap di source yang sama.

### Produk & tier

- Tier ditentukan `quota_bytes` dari `config.storage` produk FOSSBilling,
  dikelompokkan per `storage_source`. Upgrade = kuota lebih besar,
  downgrade = lebih kecil (otomatis, tanpa hardcode nama produk).
- Wajib: `storage_source` ketiga produk (starter/creative/pro) diisi slug
  yang SAMA di admin FOSSBilling, masing-masing `config.storage` =
  "40 GB"/"110 GB"/"450 GB".
- Periode storage: bulanan pakai `30D` (tepat 30 hari, bukan bulan kalender)
  dan tahunan `1Y` (tetap kalender). `1M` tidak dipakai lagi untuk produk
  storage; order aktif sudah dimigrasikan ke `30D`. `storageTargetPrice`
  fallback ke `['30D','1M','1Y']` agar order lama tetap dapat harga bulanan.

### Ubah paket: satu tombol per target (popup Ubah Paket)

`GET action=storage-options` mengembalikan per order `options[]` berisi
`direction`, `product_id`, `title`, `quota`, `period_price` (harga penuh
periode order). UI menampilkan nama paket + SATU tombol Upgrade/Downgrade;
klik langsung membuat invoice dan membuka popup bayar tagihan — tanpa
keterangan prorata/durasi.

### Tukar paket (upgrade & downgrade sama-sama berbayar)

- `POST action=storage-upgrade` / `storage-downgrade` — keduanya membuat
  invoice one-off via admin `invoice/prepare` dengan harga PENUH paket
  tujuan untuk periode order yang sama (`storageTargetPrice`). Arah
  divalidasi dari `quota_bytes` (upgrade = kuota lebih besar).
- Setelah invoice lunas, `applyPaidStorageUpgrades()` menukar
  `product_id`/`title`/`price` via `order/update` DAN mengeset
  `expires_at` baru = now + periode penuh paket baru + bonus konversi
  (`storageChangeExpiresAt` → `storageBonusSeconds`). Bonus =
  `(sisa/periode_order) × order.price ÷ harga_target_per_periode ×
  detik_periode_target` — nilai sisa paket lama menjadi hari tambahan di
  paket baru. `price` WAJIB diupdate (renewal memakai `order.price`).
- Pending disimpan di `storage/storage-changes/<cid>.json` key `upgrades`
  (sekarang dipakai untuk kedua arah); swap dideteksi lazy di `services`
  dan `storage-refresh`.
- Charge 0 (harga target nol) → swap langsung tanpa invoice.
- `POST action=storage-change-cancel {order_id, kind}` — kind `upgrade`
  membatalkan invoice pending; kind `downgrade` hanya untuk record
  downgrade terjadwal LEGACY (model lama, tidak lagi dibuat).

### Downgrade terjadwal (LEGACY — tidak dipakai UI lagi)

`changes['downgrades']` + `applyStorageDowngradeOverrides` + branch
`storage-downgrade` lama sudah dihapus; record lama yang masih pending
tetap dihormati sampai `effective_at` (override spec) dan bisa dibatalkan
via `storage-change-cancel kind=downgrade`. Model baru: downgrade dibayar
seperti upgrade, langsung aktif setelah invoice lunas.

### Auto-pay invoice unpaid dari saldo (cron FOSSBilling)

`Cron/Service.php` di fossbilling-mdb/deploy menjalankan
`invoice_batch_pay_with_credits` tiap cron run (tiap 5 menit, cron di dalam
container app). Semua invoice `unpaid` yang diterbitkan (renewal reguler,
invoice tukar paket `storage-upgrade`/`storage-downgrade`, perpanjangan
`renew-pay`, tagihan manual admin) otomatis dipotong saldo client bila saldo
mencukupi — invoice deposit/top-up di-skip oleh `findAllUnpaid`. Setelah
invoice lunas, swap paket/perpanjangan teraplikasi lazy lewat
`applyPaidStorageUpgrades`/`applyPaidRenewals`. Kelebihan bayar ikut
ter-cover otomatis: patch `Komerce.php` — bila callback gateway masuk untuk
invoice yang sudah `paid`, selisihnya (`min(total invoice, diterima)`) langsung
dikembalikan ke dompet client via `addFunds` + note di transaksi, bukan
hangus. Tidak perlu refund manual.

### Perpanjangan layanan manual (popup Perpanjang)

Tombol **Perpanjang** di detail layanan membuka popup (bukan redirect ke
halaman Order). `GET action=renew-options&order_id=` mengembalikan opsi
1/3/6/12 bulan — harga = bulan × harga bulanan paket (`renewalMonthlyPrice`:
periode `1M`/`30D` enabled; 12 bulan = 30D × 12, BUKAN harga 1Y).
`POST action=renew-pay {order_id, months}` membuat invoice one-off
(`invoice/prepare`); pending dicatat di `storage/storage-changes/<cid>.json`
key `renewals`. Setelah lunas, `applyPaidRenewals()` (dipanggil di `services`
dan `storage-refresh`) memperpanjang `expires_at` order N×30 hari dari
`max(now, expires_at)` — `order.price`/`product_id` tidak berubah, jadi
renewal reguler FOSSBilling tetap menagih periode paket. Pending renewal
dibatalkan via `storage-change-cancel kind=renewal`.

### Patch core FOSSBilling (wajib di-deploy)

`fossbilling-mdb` / `/opt/sangatta-cloud`: `Order/Service::updateOrder()`
kini menerima `product_id` (validasi produk ada) + docblock
`Order/Api/Admin`; adapter `Komerce` menerima selisih underpayment < Rp 1
untuk invoice IDR (sen tidak bisa disettle gateway). Image app di
`/opt/sangatta-cloud` harus di-rebuild (`docker compose build app`)
agar `order/update product_id` dan patch Komerce berfungsi — tanpa patch
ini upgrade/downgrade akan gagal 502 atau invoice bersen tidak lunas.

Catatan periode: `1M` di FOSSBilling = bulan kalender (`strtotime +1
month`), jadi bisa 28–31 hari. Kalau mau tiap siklus tepat 30 hari untuk
produk storage, pakai period `30D` (bukan `1M`) di pricing produk — jangan
ubah `Period` global karena berdampak ke semua produk.

### Satu paket aktif per kategori storage

- Kategori = `storage_source` (`source_slug`). Satu kategori hanya boleh
  punya SATU order aktif/paid — paket berbeda dalam kategori sama TIDAK
  boleh menjadi order baru (dulu kuota menjumlah: 40+110=150 GB).
- Produk yang SAMA tetap boleh dibeli ulang = perpanjangan/tambah durasi
  (digabung `mergeDuplicateServiceOrders`).
- `storagePurchaseConflict()` menolak `cart-add`/`checkout`/
  `checkout-balance` (409 `storage_change`) bila produk storage baru
  satu kategori dengan order aktif berbeda product_id, atau bila dua
  produk storage satu kategori masuk keranjang bersamaan. Frontend
  membuka popup Ubah Paket untuk order terkait.
- `reconcileDuplicateStorageOrders()` (dipanggil di `services` &
  `storage-refresh`) membatalkan order ganda warisan bug: per source_slug
  dengan ≥2 product_id berbeda, pemenang = kuota terbesar (seri expires_at
  terjauh); order ber-product_id sama dengan pemenang dibiarkan untuk
  digabung perpanjangan.
- Batasan: ubah paket tetap memakai periode order saat ini — pembelian
  storage dengan periode berbeda saat order aktif akan diarahkan ke Ubah
  Paket (periode tidak ikut berubah).

### Catatan edge case

- Kalau invoice renewal lama sudah PAID sebelum downgrade → `expires_at`
  sudah mencakup periode paket lama; downgrade efektif setelah itu
  (benar secara bisnis).
- Pending upgrade untuk order yang dibatalkan dibuang otomatis.
- `mergeDuplicateServiceOrders` tidak terpengaruh (group by product_id;
  order hasil swap tetap satu order).
