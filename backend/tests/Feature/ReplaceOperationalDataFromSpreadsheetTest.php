<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ReplaceOperationalDataFromSpreadsheetTest extends TestCase
{
    use RefreshDatabase;

    public function test_replacing_operational_data_preserves_users_and_imports_summary_sales_without_stock_items(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $superAdmin = User::factory()->create([
            'email' => config('pos.super_admin_email'),
            'role' => 'super_admin',
        ]);
        User::factory()->create(['email' => 'cashier@example.com', 'role' => 'admin']);

        $oldBrand = DB::table('iqnet_brands')->insertGetId([
            'name' => 'Brand Lama',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Storage::disk('public')->put('products/old.jpg', 'old image');
        $productId = DB::table('iqnet_products')->insertGetId([
            'sku' => 'OLD-001',
            'name' => 'Produk Lama',
            'brand_id' => $oldBrand,
            'image_path' => 'products/old.jpg',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('iqnet_transactions')->insert([
            'type' => 'sale',
            'invoice_number' => 'OLD-INV-001',
            'transaction_date' => '2025-01-01',
            'brand_id' => $oldBrand,
            'total' => 100,
            'amount_paid' => 100,
            'status' => 'Lunas',
            'cancelled' => false,
            'user_id' => $superAdmin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('iqnet_stock_movements')->insert([
            'product_id' => $productId,
            'user_id' => $superAdmin->id,
            'type' => 'Penyesuaian',
            'quantity' => 1,
            'stock_before' => 0,
            'stock_after' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Storage::disk('local')->put('payment-imports/old.xlsx', 'old import');
        Storage::disk('local')->put('transaction-imports/orphan.xlsx', 'orphan import');
        DB::table('iqnet_payment_imports')->insert([
            'excel_path' => 'payment-imports/old.xlsx',
            'excel_name' => 'old.xlsx',
            'payments_count' => 0,
            'user_id' => $superAdmin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $file = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pos-summary-'.uniqid('', true).'.xlsx';
        $workbook = new Spreadsheet;
        $workbook->getActiveSheet()->fromArray([
            ['Brand', 'No.Invoice', 'Tanggal Bayar', 'Jumlah'],
            ['Nike', 'HISTORY-001', ExcelDate::PHPToExcel(new \DateTimeImmutable('2021-12-12')), 440000],
            ['Specs', 'HISTORY-002', ExcelDate::PHPToExcel(new \DateTimeImmutable('2021-12-13')), 1250000],
        ]);
        (new Xlsx($workbook))->save($file);
        $workbook->disconnectWorksheets();

        try {
            $exitCode = Artisan::call('pos:replace-operational-data', [
                'file' => $file,
                '--confirm' => true,
            ]);

            $this->assertSame(0, $exitCode, Artisan::output());
            $this->assertDatabaseCount('users', 2);
            $this->assertDatabaseCount('iqnet_brands', 2);
            $this->assertDatabaseCount('iqnet_products', 0);
            $this->assertDatabaseCount('iqnet_suppliers', 0);
            $this->assertDatabaseCount('iqnet_transactions', 2);
            $this->assertDatabaseCount('iqnet_transaction_items', 0);
            $this->assertDatabaseCount('iqnet_payments', 2);
            $this->assertDatabaseCount('iqnet_stock_movements', 0);
            $this->assertDatabaseCount('iqnet_product_imports', 0);
            $this->assertDatabaseCount('iqnet_payment_imports', 0);
            $this->assertDatabaseCount('iqnet_transaction_imports', 1);
            $this->assertDatabaseHas('iqnet_transactions', [
                'invoice_number' => 'HISTORY-001',
                'transaction_date' => '2021-12-12',
                'total' => 440000,
                'status' => 'Lunas',
            ]);
            $this->assertDatabaseHas('iqnet_brands', ['name' => 'Nike']);
            $this->actingAs($superAdmin)->getJson('/api/transactions/history?type=sale&query=Specs')
                ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('transactions.0.brand_name', 'Specs')
                ->assertJsonPath('transactions.0.items', []);
            Storage::disk('public')->assertMissing('products/old.jpg');
            Storage::disk('local')->assertMissing('payment-imports/old.xlsx');
            Storage::disk('local')->assertMissing('transaction-imports/orphan.xlsx');
            Storage::disk('local')->assertExists(DB::table('iqnet_transaction_imports')->value('excel_path'));
        } finally {
            if (is_file($file) && ! unlink($file)) {
                $this->fail('Temporary test workbook could not be removed.');
            }
        }
    }

    public function test_replacement_requires_explicit_confirmation(): void
    {
        DB::table('iqnet_brands')->insert([
            'name' => 'Brand Tetap',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $exitCode = Artisan::call('pos:replace-operational-data', [
            'file' => 'missing.xlsx',
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertDatabaseHas('iqnet_brands', ['name' => 'Brand Tetap']);
    }
}
