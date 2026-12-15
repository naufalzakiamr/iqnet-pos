<?php

namespace Tests\Feature;

use App\Models\User;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ImportInventoryWorkbookTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_uses_opening_stock_and_only_movements_through_the_reference_date(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'super_admin']);
        config(['pos.super_admin_email' => $admin->email]);
        $file = $this->makeWorkbook();

        try {
            $exitCode = Artisan::call('pos:import-inventory-workbook', [
                'file' => $file,
                '--confirm' => true,
            ]);

            $this->assertSame(0, $exitCode, Artisan::output());
            $this->assertDatabaseCount('iqnet_products', 3);
            $this->assertDatabaseCount('iqnet_brands', 2);
            $this->assertDatabaseCount('iqnet_stock_movements', 4);
            $this->assertDatabaseCount('iqnet_product_imports', 1);
            $this->assertDatabaseHas('iqnet_products', [
                'sku' => 'TB-TEST-01',
                'name' => 'Sepatu Bola Nike Seri 01 (Ukuran 38)',
                'stock' => 2,
                'category' => 'Sepatu Bola',
                'unit' => 'pasang',
            ]);
            $this->assertDatabaseHas('iqnet_products', ['sku' => 'TB-TEST-02', 'stock' => 2]);
            $this->assertDatabaseHas('iqnet_products', ['sku' => 'TB-TEST-03', 'stock' => 1]);
            $this->assertDatabaseHas('iqnet_stock_movements', [
                'type' => 'Penjualan',
                'quantity' => -1,
                'stock_before' => 3,
                'stock_after' => 2,
                'note' => 'OUT-TEST-01 | Penjualan',
            ]);
            $this->assertDatabaseHas('iqnet_stock_movements', [
                'type' => 'Pembelian',
                'quantity' => 2,
                'stock_before' => 0,
                'stock_after' => 2,
                'note' => 'IN-TEST-01 | Pembelian',
            ]);
            $this->assertDatabaseCount('iqnet_transactions', 0);

            $import = DB::table('iqnet_product_imports')->first();
            $this->assertTrue(Storage::disk('local')->exists($import->excel_path));

            $rerunCode = Artisan::call('pos:import-inventory-workbook', [
                'file' => $file,
                '--confirm' => true,
            ]);
            $this->assertSame(1, $rerunCode);
            $this->assertDatabaseCount('iqnet_stock_movements', 4);
            $this->assertDatabaseCount('iqnet_product_imports', 1);
        } finally {
            @unlink($file);
        }
    }

    public function test_import_rejects_a_summary_that_does_not_match_the_full_workbook(): void
    {
        Storage::fake('local');
        $file = $this->makeWorkbook(summaryMismatch: true);

        try {
            $exitCode = Artisan::call('pos:import-inventory-workbook', [
                'file' => $file,
                '--dry-run' => true,
            ]);

            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString('saldo tidak cocok', Artisan::output());
            $this->assertDatabaseCount('iqnet_products', 0);
            $this->assertDatabaseCount('iqnet_stock_movements', 0);
        } finally {
            @unlink($file);
        }
    }

    private function makeWorkbook(bool $summaryMismatch = false): string
    {
        $products = [
            ['TB-TEST-01', 'Nike', 'Sepatu Bola Nike Seri 01', '38', 3, 100000, 150000, 1],
            ['TB-TEST-02', 'Nike', 'Sepatu Bola Nike Seri 02', '39', '0', 100000, 150000, 1],
            ['TB-TEST-03', 'Puma', 'Sepatu Bola Puma Seri 01', '40', 1, 120000, 180000, 1],
        ];
        $stockDate = ExcelDate::PHPToExcel(new DateTimeImmutable('2026-12-12'));
        $futureDate = ExcelDate::PHPToExcel(new DateTimeImmutable('2027-01-01'));
        $movements = [
            [$stockDate, 'OUT-TEST-01', 'TB-TEST-01', 'Nike', 'Sepatu Bola Nike Seri 01', '38', 'Barang Keluar', 1, 150000, 150000, 'Penjualan'],
            [$stockDate, 'IN-TEST-01', 'TB-TEST-02', 'Nike', 'Sepatu Bola Nike Seri 02', '39', 'Barang Masuk', 2, 100000, 200000, 'Pembelian'],
            [$futureDate, 'OUT-TEST-02', 'TB-TEST-02', 'Nike', 'Sepatu Bola Nike Seri 02', '39', 'Barang Keluar', 1, 150000, 150000, 'Penjualan'],
        ];
        $summary = [
            ['TB-TEST-01', 'Nike', 'Sepatu Bola Nike Seri 01', '38', 3, 1, '0', 1, 2, 'Aman'],
            ['TB-TEST-02', 'Nike', 'Sepatu Bola Nike Seri 02', '39', '0', 1, 2, 1, $summaryMismatch ? 2 : 1, 'Aman'],
            ['TB-TEST-03', 'Puma', 'Sepatu Bola Puma Seri 01', '40', 1, 1, '0', '0', 1, 'Aman'],
        ];

        $spreadsheet = new Spreadsheet;
        $masterSheet = $spreadsheet->getActiveSheet();
        $masterSheet->setTitle('Master Barang');
        $masterSheet->fromArray(array_merge([[
            'Kode Barang', 'Brand', 'Nama Barang', 'Ukuran', 'Stok Awal (12-12-2026)',
            'Harga Beli (Rp)', 'Harga Jual (Rp)', 'Stok Minimum',
        ]], $products));

        $movementSheet = $spreadsheet->createSheet();
        $movementSheet->setTitle('Mutasi Stok');
        $movementSheet->fromArray(array_merge([[
            'Tanggal', 'No. Referensi', 'Kode Barang', 'Brand', 'Nama Barang', 'Ukuran',
            'Jenis Mutasi', 'Jumlah', 'Harga Satuan (Rp)', 'Total (Rp)', 'Keterangan',
        ]], $movements));

        $summarySheet = $spreadsheet->createSheet();
        $summarySheet->setTitle('Ringkasan Stok');
        $summarySheet->fromArray(array_merge([[
            'Kode Barang', 'Brand', 'Nama Barang', 'Ukuran', 'Stok Awal (12-12-2026)',
            'Stok Minimum', 'Barang Masuk', 'Barang Keluar', 'Stok Akhir (12-12-2027)', 'Status Stok',
        ]], $summary));

        $path = tempnam(sys_get_temp_dir(), 'pos-inventory-');
        if ($path === false) {
            throw new \RuntimeException('Could not allocate a temporary workbook path.');
        }
        $xlsxPath = $path.'.xlsx';
        unlink($path);
        (new Xlsx($spreadsheet))->save($xlsxPath);
        $spreadsheet->disconnectWorksheets();

        return $xlsxPath;
    }
}
