# IQNETSPORT POS

Aplikasi POS berbahasa Indonesia untuk toko sepatu IQNETSPORT: pembelian, penjualan, dan inventory, dengan Laravel 12, MySQL, serta React/Vite.

Tabel POS memakai awalan `iqnet_` agar tidak berbenturan dengan tabel katalog atau transaksi dari aplikasi toko lain dalam database yang sama. Tabel lama seperti `products` tidak diubah atau dihapus. Jika migrasi sebelumnya sempat berhenti di tengah, jalankan kembali `php artisan migrate --seed`; migrasi POS memeriksa tabelnya sebelum membuatnya.

## Menjalankan aplikasi

Persyaratan: PHP 8.2+, Composer, MySQL, dan Node.js yang didukung oleh Vite 8.

1. Buat database MySQL kosong, lalu konfigurasi koneksi database di `backend/.env` sesuai mesin Anda. Jangan membagikan berkas `.env`.
2. Siapkan backend:

   ```powershell
   cd backend
   composer install
   php artisan key:generate
   php artisan migrate --seed
   php artisan serve --host 127.0.0.1 --port 8000
   ```

3. Di terminal lain, jalankan frontend:

   ```powershell
   cd frontend
   npm install
   npm run dev -- --host 127.0.0.1
   ```

4. Buka alamat Vite yang ditampilkan (umumnya `http://127.0.0.1:5173`). Proxy `/api` mengarah ke Laravel di port 8000.

Untuk menjalankan frontend hasil build melalui Laravel pada satu origin, jalankan `npm run build` dari folder `frontend`, lalu buka `http://127.0.0.1:8000`. Hasil build ditempatkan di `backend/public/app`.

### Akun

Atur kredensial berikut pada `backend/.env` sebelum menjalankan `php artisan migrate --seed`:

| Role | Nama | Email |
|---|---|---|
| Super Admin | IQNETSPORT Super Admin | `superadmin@iqnetsport.id` |

Seeder hanya membuat akun Super Admin. Super Admin dapat membuat akun User Admin melalui menu Manajemen User; role `admin` tetap digunakan untuk semua akun selain email Super Admin yang dikonfigurasi. Migrasi menghapus akun User Admin bawaan hanya jika akun tersebut belum memiliki transaksi atau riwayat pergerakan stok. Jika ada riwayat terkait, migrasi mempertahankan akun dan catatannya.

Semua produk yang sudah ada akan diarsipkan oleh migrasi: produk dinonaktifkan, stok dijadikan nol, dan perubahan stok dicatat sebagai penyesuaian agar riwayat transaksi tetap utuh. Seeder tidak lagi menambahkan produk contoh. Impor produk Super Admin tersedia di menu Data Barang: unggah `.xlsx`/`.xls` (maks. 20 MB) dan lampiran PDF opsional (maks. 20 MB). SKU yang sudah ada akan diperbarui, diaktifkan kembali, dan stok disesuaikan dengan catatan pergerakan. Unduh template Excel dari formulir impor. Kolom wajib: SKU, Nama Barang, Kategori, Harga Beli, Harga Jual, Stok Minimum, Satuan, dan Stok; Brand opsional.

Super Admin juga dapat mengunggah foto produk JPG, PNG, atau WebP hingga 5 MB dari formulir Tambah/Edit Barang. File impor disimpan privat dan hanya dapat diakses Super Admin yang sudah login.

Impor riwayat penjualan tersedia untuk Super Admin pada menu **Penjualan > Riwayat Penjualan**. Unggah file Excel dan/atau PDF teks digital, lalu periksa pratinjau sebelum menyimpan. Template Excel dan PDF dapat diunduh dari formulir impor. Excel memakai satu baris per barang dengan kolom No. Invoice, Tanggal (`YYYY-MM-DD`), Nama Pelanggan, Metode Pembayaran, Uang Diterima, SKU, Jumlah, dan Harga Satuan. Ulangi data invoice untuk setiap barang. PDF memakai blok `BEGIN_INVOICE` dan `END_INVOICE`, dengan satu baris `Item: SKU | jumlah | harga_satuan` per barang. Jika invoice sama ada pada kedua file, data digabung; jika berbeda, impor ditolak. SKU harus sudah ada dan nomor invoice belum pernah digunakan. Impor hanya menambah riwayat penjualan dan tidak mengubah stok; pembatalan transaksi impor juga tidak mengubah stok. File sumber disimpan privat. Riwayat transaksi ditampilkan 50 baris per halaman agar tetap responsif untuk data besar.

Untuk **mengganti seluruh data operasional POS satu kali** dengan workbook ringkasan berkolom `Brand`, `No.Invoice`, `Tanggal Bayar`, `Jumlah`, gunakan perintah Artisan dari folder `backend`:

```powershell
php artisan pos:replace-operational-data "C:\path\ke\data.xlsx" --dry-run
php artisan pos:replace-operational-data "C:\path\ke\data.xlsx" --confirm
```

Periksa hasil `--dry-run` terlebih dahulu. Perintah dengan `--confirm` menghapus transaksi, pembayaran, barang, supplier, brand lama, riwayat stok, log impor, serta file impor/gambar produk yang terkait, tetapi **mempertahankan semua akun pengguna**. File harus memiliki maksimal 100.000 baris transaksi dan nomor invoice unik. Data dimasukkan sebagai riwayat penjualan lunas berisi tanggal, invoice, brand, dan total; file tersebut tidak menyediakan rincian barang/qty/metode pembayaran, sehingga produk tidak dibuat dan stok tidak berubah. Salinan workbook baru disimpan privat sebagai arsip impor.

Untuk memasukkan workbook inventaris dengan sheet **Master Barang**, **Mutasi Stok**, dan **Ringkasan Stok**, jalankan dari folder `backend`:

```powershell
php artisan pos:import-inventory-workbook "C:\path\ke\data_barang.xlsx" --dry-run
php artisan pos:import-inventory-workbook "C:\path\ke\data_barang.xlsx" --confirm
```

Perintah memakai stok awal bertanggal 12-12-2026 dan hanya menerapkan mutasi sampai tanggal tersebut; mutasi 2027 tidak mengubah stok saat ini. Sheet ringkasan dipakai untuk memvalidasi proyeksi, bukan menetapkan stok. Ukuran ditambahkan ke nama produk, kategori diisi `Sepatu Bola`, dan satuan `pasang`. Brand yang sudah ada akan dipakai kembali, SKU yang sudah terdaftar membuat impor ditolak, file sumber disimpan privat, dan riwayat transaksi tidak diubah.

Impor pembayaran invoice pembelian tersedia untuk Super Admin pada **Pembelian > Riwayat Pembelian**. Template Excel dan PDF mengikuti kolom **Brand, No.Invoice, Tanggal Bayar, Jumlah**. Satu baris/blok mencatat satu pembayaran untuk invoice pembelian yang sudah tercatat; Brand disimpan sebagai teks tanpa pencocokan. PDF harus berupa PDF teks digital. Pratinjau memeriksa sisa tagihan dan menolak pembayaran yang melebihi saldo. Impor memperbarui jumlah dibayar/status invoice, tidak mengubah stok, dan menyimpan file sumber secara privat. Template impor produk tetap memakai kolom data produk termasuk Brand.

Login menggunakan email dan kata sandi yang dimasukkan pengguna. Role ditentukan otomatis dari email Super Admin yang dikonfigurasi; akun User Admin dibuat manual oleh Super Admin.

Dashboard User Admin hanya menampilkan ringkasan jumlah barang, supplier, pelanggan, dan pengguna serta formulir input penjualan. Data yang dikirim ke User Admin hanya mencakup informasi barang yang diperlukan untuk mencatat penjualan; pembelian, riwayat, stok, impor, dan manajemen tetap tersedia untuk Super Admin.

Atur `POS_SUPER_ADMIN_PASSWORD` pada `.env` lokal; jangan bagikan atau commit file tersebut. `POS_LEGACY_ADMIN_EMAIL` dipakai oleh migrasi satu kali untuk mengenali akun User Admin bawaan yang lama.

## Validasi

Pastikan ekstensi `pdo_sqlite` aktif pada PHP CLI agar tes memakai SQLite sementara, bukan database toko.

```powershell
cd backend
php artisan test
```

Tes alur POS menggunakan database testing yang dikonfigurasi untuk pengujian, terpisah dari database toko.
=======
# iqnet-pos
00ccd1f69478e462fc739f01157516f0a676c412
