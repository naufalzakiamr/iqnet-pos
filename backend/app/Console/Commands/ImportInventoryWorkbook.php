<?php

namespace App\Console\Commands;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Console\Command;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Exception as SpreadsheetReaderException;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

class ImportInventoryWorkbook extends Command
{
    protected $signature = 'pos:import-inventory-workbook
        {file : Path to the inventory workbook}
        {--confirm : Import products and stock movements through 2026-12-12}
        {--dry-run : Validate the workbook and print its summary without changing data}';

    protected $description = 'Import products and opening stock from the inventory workbook';

    private const STOCK_DATE = '2026-12-12';

    private const MASTER_HEADERS = [
        'Kode Barang', 'Brand', 'Nama Barang', 'Ukuran', 'Stok Awal (12-12-2026)',
        'Harga Beli (Rp)', 'Harga Jual (Rp)', 'Stok Minimum',
    ];

    private const MOVEMENT_HEADERS = [
        'Tanggal', 'No. Referensi', 'Kode Barang', 'Brand', 'Nama Barang', 'Ukuran',
        'Jenis Mutasi', 'Jumlah', 'Harga Satuan (Rp)', 'Total (Rp)', 'Keterangan',
    ];

    private const SUMMARY_HEADERS = [
        'Kode Barang', 'Brand', 'Nama Barang', 'Ukuran', 'Stok Awal (12-12-2026)',
        'Stok Minimum', 'Barang Masuk', 'Barang Keluar', 'Stok Akhir (12-12-2027)', 'Status Stok',
    ];

    public function handle(): int
    {
        $file = realpath($this->argument('file'));
        if (! $file || ! is_file($file)) {
            $this->error('File Excel tidak ditemukan.');

            return self::FAILURE;
        }

        try {
            $inventory = $this->readInventoryWorkbook($file);
        } catch (Throwable $exception) {
            $this->error('Validasi workbook gagal: '.$exception->getMessage());

            return self::FAILURE;
        }

        $existingSkus = DB::table('iqnet_products')
            ->whereIn('sku', array_column($inventory['products'], 'sku'))
            ->pluck('sku')
            ->all();
        if ($existingSkus) {
            $this->error('Impor dibatalkan karena SKU berikut sudah ada: '.implode(', ', array_slice($existingSkus, 0, 10)));

            return self::FAILURE;
        }

        $this->info(sprintf(
            '%d produk | %d brand | %d mutasi sampai %s | stok akhir %s pasang',
            count($inventory['products']),
            count($inventory['brands']),
            count($inventory['movements']),
            self::STOCK_DATE,
            number_format($inventory['stock_total'], 0, ',', '.'),
        ));
        if ($inventory['future_movement_count'] > 0) {
            $this->line(sprintf(
                '%d mutasi setelah %s tidak akan diterapkan.',
                $inventory['future_movement_count'],
                self::STOCK_DATE,
            ));
        }

        if ($this->option('dry-run')) {
            $this->info('Dry run selesai. Tidak ada data yang diubah.');

            return self::SUCCESS;
        }
        if (! $this->option('confirm')) {
            $this->error('Jalankan kembali dengan --confirm setelah meninjau ringkasan impor.');

            return self::FAILURE;
        }

        $superAdmin = DB::table('users')
            ->whereRaw('LOWER(email) = ?', [config('pos.super_admin_email')])
            ->first(['id']);
        if (! $superAdmin) {
            $this->error('Akun Super Admin yang dikonfigurasi tidak ditemukan; data tidak diubah.');

            return self::FAILURE;
        }

        $storedPath = Storage::disk('local')->putFile(
            'product-imports',
            new File($file),
        );
        if (! $storedPath) {
            $this->error('File sumber tidak dapat disimpan ke arsip impor.');

            return self::FAILURE;
        }

        $saved = false;
        try {
            $importId = DB::transaction(function () use ($file, $inventory, $storedPath, $superAdmin) {
                $now = now();
                $importId = DB::table('iqnet_product_imports')->insertGetId([
                    'excel_path' => $storedPath,
                    'excel_name' => basename($file),
                    'pdf_path' => null,
                    'pdf_name' => null,
                    'created_count' => count($inventory['products']),
                    'updated_count' => 0,
                    'user_id' => $superAdmin->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $brandIds = [];
                foreach ($inventory['brands'] as $brand) {
                    $existingBrand = DB::table('iqnet_brands')
                        ->whereRaw('LOWER(name) = ?', [mb_strtolower($brand)])
                        ->first(['id']);
                    $brandIds[mb_strtolower($brand)] = $existingBrand->id ?? DB::table('iqnet_brands')->insertGetId([
                        'name' => $brand,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                $productIds = [];
                foreach ($inventory['products'] as $sku => $product) {
                    $productIds[$sku] = DB::table('iqnet_products')->insertGetId([
                        'sku' => $product['sku'],
                        'name' => $product['name'].' (Ukuran '.$product['size'].')',
                        'brand_id' => $brandIds[mb_strtolower($product['brand'])],
                        'category' => 'Sepatu Bola',
                        'purchase_price' => $product['purchase_price'],
                        'selling_price' => $product['selling_price'],
                        'stock' => 0,
                        'minimum_stock' => $product['minimum_stock'],
                        'unit' => 'pasang',
                        'image_path' => null,
                        'active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    if ($product['opening_stock'] > 0) {
                        $this->insertMovement(
                            $productIds[$sku],
                            $superAdmin->id,
                            'Stok Awal',
                            $product['opening_stock'],
                            0,
                            $product['opening_stock'],
                            'Stok awal '.self::STOCK_DATE.' dari workbook',
                            self::STOCK_DATE,
                        );
                    }
                }

                $stocks = array_map(fn (array $product) => $product['opening_stock'], $inventory['products']);
                foreach ($inventory['movements'] as $movement) {
                    $sku = $movement['sku'];
                    $before = $stocks[$sku];
                    $delta = $movement['type'] === 'Barang Masuk' ? $movement['quantity'] : -$movement['quantity'];
                    $after = $before + $delta;
                    $stocks[$sku] = $after;
                    $note = trim($movement['reference'].' | '.$movement['note']);

                    $this->insertMovement(
                        $productIds[$sku],
                        $superAdmin->id,
                        $movement['type'] === 'Barang Masuk' ? 'Pembelian' : 'Penjualan',
                        $delta,
                        $before,
                        $after,
                        Str::limit($note, 255, ''),
                        $movement['date'],
                    );
                }

                foreach ($stocks as $sku => $stock) {
                    DB::table('iqnet_products')->where('id', $productIds[$sku])->update([
                        'stock' => $stock,
                        'updated_at' => $now,
                    ]);
                }

                return $importId;
            });
            $saved = true;
        } catch (Throwable $exception) {
            $this->error('Impor gagal: '.$exception->getMessage());

            return self::FAILURE;
        } finally {
            if (! $saved && ! Storage::disk('local')->delete($storedPath)) {
                Log::warning('Arsip workbook gagal dibersihkan setelah impor inventaris gagal.');
            }
        }

        $this->info(sprintf(
            'Impor #%d selesai: %d barang, %d brand, %d mutasi stok. Riwayat transaksi tidak diubah.',
            $importId,
            count($inventory['products']),
            count($inventory['brands']),
            count($inventory['movements']),
        ));

        return self::SUCCESS;
    }

    private function readInventoryWorkbook(string $file): array
    {
        try {
            $reader = IOFactory::createReaderForFile($file);
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($file);
        } catch (SpreadsheetReaderException $exception) {
            throw new \InvalidArgumentException('File Excel tidak dapat dibaca.', previous: $exception);
        }

        try {
            $masterRows = $this->readSheetRows($spreadsheet, 'Master Barang', self::MASTER_HEADERS);
            $movementRows = $this->readSheetRows($spreadsheet, 'Mutasi Stok', self::MOVEMENT_HEADERS);
            $summaryRows = $this->readSheetRows($spreadsheet, 'Ringkasan Stok', self::SUMMARY_HEADERS);
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        if (count($masterRows) > 5001) {
            throw new \InvalidArgumentException('Master Barang maksimal berisi 5.000 produk.');
        }

        $products = [];
        $brands = [];
        foreach (array_slice($masterRows, 1, null, true) as $index => $row) {
            if ($this->isBlankRow($row)) {
                continue;
            }
            $rowNumber = $index + 1;
            $sku = $this->requiredText($row[0] ?? null, 'Kode Barang', 'Master Barang', $rowNumber);
            $normalizedSku = mb_strtolower($sku);
            if (isset($products[$normalizedSku])) {
                throw new \InvalidArgumentException("Master Barang baris {$rowNumber}: SKU duplikat {$sku}.");
            }

            $brand = $this->requiredText($row[1] ?? null, 'Brand', 'Master Barang', $rowNumber);
            $name = $this->requiredText($row[2] ?? null, 'Nama Barang', 'Master Barang', $rowNumber);
            $size = $this->requiredText($row[3] ?? null, 'Ukuran', 'Master Barang', $rowNumber);
            $products[$normalizedSku] = [
                'sku' => $sku,
                'brand' => $brand,
                'name' => $name,
                'size' => $size,
                'opening_stock' => $this->integerValue($row[4] ?? null, 'Stok Awal', 'Master Barang', $rowNumber),
                'purchase_price' => $this->moneyValue($row[5] ?? null, 'Harga Beli', 'Master Barang', $rowNumber),
                'selling_price' => $this->moneyValue($row[6] ?? null, 'Harga Jual', 'Master Barang', $rowNumber),
                'minimum_stock' => $this->integerValue($row[7] ?? null, 'Stok Minimum', 'Master Barang', $rowNumber),
            ];
            $brands[mb_strtolower($brand)] = $brand;
        }
        if (! $products) {
            throw new \InvalidArgumentException('Master Barang tidak memiliki produk.');
        }

        $movements = [];
        $fullTotals = [];
        $seenReferences = [];
        $futureMovementCount = 0;
        foreach (array_slice($movementRows, 1, null, true) as $index => $row) {
            if ($this->isBlankRow($row)) {
                continue;
            }
            $rowNumber = $index + 1;
            $date = $this->normalizeDate($row[0] ?? null, 'Mutasi Stok', $rowNumber);
            if ($date < self::STOCK_DATE) {
                throw new \InvalidArgumentException("Mutasi Stok baris {$rowNumber}: tanggal lebih awal dari stok awal.");
            }

            $reference = $this->requiredText($row[1] ?? null, 'No. Referensi', 'Mutasi Stok', $rowNumber);
            $normalizedReference = mb_strtolower($reference);
            if (isset($seenReferences[$normalizedReference])) {
                throw new \InvalidArgumentException("Mutasi Stok baris {$rowNumber}: referensi duplikat {$reference}.");
            }
            $seenReferences[$normalizedReference] = true;

            $sku = $this->requiredText($row[2] ?? null, 'Kode Barang', 'Mutasi Stok', $rowNumber);
            $normalizedSku = mb_strtolower($sku);
            if (! isset($products[$normalizedSku])) {
                throw new \InvalidArgumentException("Mutasi Stok baris {$rowNumber}: SKU {$sku} tidak ada di Master Barang.");
            }
            $product = $products[$normalizedSku];
            if (mb_strtolower(trim((string) ($row[3] ?? ''))) !== mb_strtolower($product['brand'])
                || trim((string) ($row[4] ?? '')) !== $product['name']
                || trim((string) ($row[5] ?? '')) !== $product['size']) {
                throw new \InvalidArgumentException("Mutasi Stok baris {$rowNumber}: identitas barang tidak cocok dengan Master Barang.");
            }

            $type = $this->requiredText($row[6] ?? null, 'Jenis Mutasi', 'Mutasi Stok', $rowNumber);
            if (! in_array($type, ['Barang Masuk', 'Barang Keluar'], true)) {
                throw new \InvalidArgumentException("Mutasi Stok baris {$rowNumber}: jenis mutasi {$type} tidak dikenal.");
            }
            $quantity = $this->integerValue($row[7] ?? null, 'Jumlah', 'Mutasi Stok', $rowNumber, 1);
            $movement = [
                'date' => $date,
                'reference' => $reference,
                'sku' => $normalizedSku,
                'type' => $type,
                'quantity' => $quantity,
                'note' => trim((string) ($row[10] ?? '')),
                'row_number' => $rowNumber,
            ];

            $fullTotals[$normalizedSku][$type] = ($fullTotals[$normalizedSku][$type] ?? 0) + $quantity;
            if ($date <= self::STOCK_DATE) {
                $movements[] = $movement;
            } else {
                $futureMovementCount++;
            }
        }

        foreach ($products as $sku => &$product) {
            $product['stock'] = $product['opening_stock'];
        }
        unset($product);
        usort($movements, fn (array $left, array $right) => strcmp($left['date'], $right['date']) ?: ($left['row_number'] <=> $right['row_number']));
        foreach ($movements as $movement) {
            $delta = $movement['type'] === 'Barang Masuk' ? $movement['quantity'] : -$movement['quantity'];
            $products[$movement['sku']]['stock'] += $delta;
            if ($products[$movement['sku']]['stock'] < 0) {
                throw new \InvalidArgumentException(
                    "Mutasi Stok baris {$movement['row_number']}: stok {$products[$movement['sku']]['sku']} menjadi negatif.",
                );
            }
        }

        $summaryBySku = [];
        foreach (array_slice($summaryRows, 1, null, true) as $index => $row) {
            if ($this->isBlankRow($row)) {
                continue;
            }
            $rowNumber = $index + 1;
            $sku = $this->requiredText($row[0] ?? null, 'Kode Barang', 'Ringkasan Stok', $rowNumber);
            $normalizedSku = mb_strtolower($sku);
            if (! isset($products[$normalizedSku]) || isset($summaryBySku[$normalizedSku])) {
                throw new \InvalidArgumentException("Ringkasan Stok baris {$rowNumber}: SKU {$sku} tidak dikenal atau duplikat.");
            }

            $opening = $this->integerValue($row[4] ?? null, 'Stok Awal', 'Ringkasan Stok', $rowNumber);
            $incoming = $this->integerValue($row[6] ?? null, 'Barang Masuk', 'Ringkasan Stok', $rowNumber);
            $outgoing = $this->integerValue($row[7] ?? null, 'Barang Keluar', 'Ringkasan Stok', $rowNumber);
            $ending = $this->integerValue($row[8] ?? null, 'Stok Akhir', 'Ringkasan Stok', $rowNumber);
            $expectedIncoming = $fullTotals[$normalizedSku]['Barang Masuk'] ?? 0;
            $expectedOutgoing = $fullTotals[$normalizedSku]['Barang Keluar'] ?? 0;
            if ($opening !== $products[$normalizedSku]['opening_stock']
                || $incoming !== $expectedIncoming
                || $outgoing !== $expectedOutgoing
                || $ending !== $opening + $incoming - $outgoing) {
                throw new \InvalidArgumentException("Ringkasan Stok baris {$rowNumber}: saldo tidak cocok dengan Master Barang dan Mutasi Stok.");
            }
            $summaryBySku[$normalizedSku] = true;
        }
        if (count($summaryBySku) !== count($products)) {
            throw new \InvalidArgumentException('Ringkasan Stok harus memiliki satu baris untuk setiap produk.');
        }

        return [
            'products' => $products,
            'brands' => array_values($brands),
            'movements' => $movements,
            'future_movement_count' => $futureMovementCount,
            'stock_total' => array_sum(array_column($products, 'stock')),
        ];
    }

    private function readSheetRows(object $spreadsheet, string $sheetName, array $headers): array
    {
        $sheet = $spreadsheet->getSheetByName($sheetName);
        if (! $sheet) {
            throw new \InvalidArgumentException("Sheet {$sheetName} tidak ditemukan.");
        }
        $rows = $sheet->toArray(null, true, false, false);
        if (! isset($rows[0]) || array_slice($rows[0], 0, count($headers)) !== $headers) {
            throw new \InvalidArgumentException("Header sheet {$sheetName} tidak sesuai format workbook inventaris.");
        }

        return $rows;
    }

    private function isBlankRow(array $row): bool
    {
        foreach ($row as $value) {
            if ($value !== null && (! is_string($value) || trim($value) !== '')) {
                return false;
            }
        }

        return true;
    }

    private function requiredText(mixed $value, string $field, string $sheet, int $row): string
    {
        if (! is_scalar($value) || trim((string) $value) === '') {
            throw new \InvalidArgumentException("{$sheet} baris {$row}: {$field} wajib diisi.");
        }

        return trim((string) $value);
    }

    private function integerValue(mixed $value, string $field, string $sheet, int $row, int $minimum = 0): int
    {
        if (! is_numeric($value) || ! is_finite((float) $value) || floor((float) $value) !== (float) $value || (float) $value < $minimum) {
            throw new \InvalidArgumentException("{$sheet} baris {$row}: {$field} harus bilangan bulat minimal {$minimum}.");
        }

        return (int) $value;
    }

    private function moneyValue(mixed $value, string $field, string $sheet, int $row): float
    {
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0) {
            throw new \InvalidArgumentException("{$sheet} baris {$row}: {$field} harus angka nol atau lebih.");
        }

        return round((float) $value, 2);
    }

    private function normalizeDate(mixed $value, string $sheet, int $row): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_numeric($value) && (float) $value > 0 && (float) $value < 100000) {
            return ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d');
        }

        $dateText = trim((string) $value);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateText);
        $errors = DateTimeImmutable::getLastErrors();
        if (! $date || ($errors && ($errors['warning_count'] || $errors['error_count']))
            || $date->format('Y-m-d') !== $dateText) {
            throw new \InvalidArgumentException("{$sheet} baris {$row}: Tanggal bukan tanggal Excel atau YYYY-MM-DD yang valid.");
        }

        return $date->format('Y-m-d');
    }

    private function insertMovement(
        int $productId,
        int $userId,
        string $type,
        int $quantity,
        int $stockBefore,
        int $stockAfter,
        string $note,
        string $date,
    ): void {
        $timestamp = $date.' 00:00:00';
        DB::table('iqnet_stock_movements')->insert([
            'product_id' => $productId,
            'transaction_id' => null,
            'user_id' => $userId,
            'type' => $type,
            'quantity' => $quantity,
            'stock_before' => $stockBefore,
            'stock_after' => $stockAfter,
            'note' => $note,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
    }
}
