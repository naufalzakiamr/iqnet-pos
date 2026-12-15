<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Dompdf\Dompdf;
use Smalot\PdfParser\Parser as PdfParser;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class PosFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_sale_reduces_stock_and_refuses_to_oversell(): void
    {
        [$user, $product] = $this->makeInventory();

        $response = $this->actingAs($user)->postJson('/api/transactions', [
            'type' => 'sale',
            'invoice_number' => 'INV-J-TEST-001',
            'transaction_date' => '2026-12-09',
            'amount_received' => 30000,
            'payment_date' => '2026-12-09',
            'payment_method' => 'Tunai',
            'items' => [['product_id' => $product, 'quantity' => 2]],
        ])->assertCreated()
            ->assertJsonPath('transaction.total', 25000)
            ->assertJsonPath('transaction.amount_paid', 25000)
            ->assertJsonPath('transaction.cash_received', 30000)
            ->assertJsonPath('transaction.change_amount', 5000)
            ->assertJsonPath('transaction.status', 'Lunas');

        $this->assertDatabaseHas('iqnet_products', ['id' => $product, 'stock' => 1]);
        $this->assertDatabaseHas('iqnet_payments', [
            'transaction_id' => $response->json('transaction.id'), 'amount' => 25000,
        ]);
        $this->assertDatabaseHas('iqnet_stock_movements', [
            'product_id' => $product, 'type' => 'Penjualan', 'quantity' => -2,
            'stock_before' => 3, 'stock_after' => 1,
        ]);

        $this->actingAs($user)->postJson('/api/transactions', [
            'type' => 'sale',
            'invoice_number' => 'INV-J-TEST-002',
            'transaction_date' => '2026-12-09',
            'amount_received' => 0,
            'payment_method' => 'Tunai',
            'items' => [['product_id' => $product, 'quantity' => 2]],
        ])->assertUnprocessable();

        $this->assertDatabaseHas('iqnet_products', ['id' => $product, 'stock' => 1]);
    }

    public function test_purchase_adds_stock_and_records_installment_payments(): void
    {
        [$user, $product] = $this->makeInventory('super_admin');

        $response = $this->actingAs($user)->postJson('/api/transactions', [
            'type' => 'purchase',
            'invoice_number' => 'INV-B-TEST-001',
            'transaction_date' => '2026-12-09',
            'supplier_name' => 'Supplier Uji',
            'amount_paid' => 10000,
            'payment_date' => '2026-12-09',
            'items' => [['product_id' => $product, 'quantity' => 3, 'unit_price' => 10000]],
        ])->assertCreated()->assertJsonPath('transaction.status', 'Dibayar Sebagian');

        $transactionId = $response->json('transaction.id');
        $this->assertDatabaseHas('iqnet_products', ['id' => $product, 'stock' => 6]);

        $this->actingAs($user)->postJson("/api/transactions/{$transactionId}/payments", [
            'amount' => 20000,
            'payment_date' => '2026-12-10',
            'method' => 'Transfer',
        ])->assertOk()->assertJsonPath('transaction.status', 'Lunas');

        $this->assertDatabaseCount('iqnet_payments', 2);
    }

    public function test_cancelling_a_sale_restores_stock_and_keeps_movement_history(): void
    {
        [$user, $product] = $this->makeInventory('super_admin');
        $response = $this->actingAs($user)->postJson('/api/transactions', [
            'type' => 'sale',
            'invoice_number' => 'INV-J-TEST-003',
            'transaction_date' => '2026-12-09',
            'amount_received' => 25000,
            'payment_date' => '2026-12-09',
            'payment_method' => 'Tunai',
            'items' => [['product_id' => $product, 'quantity' => 2]],
        ])->assertCreated();

        $transactionId = $response->json('transaction.id');
        $this->actingAs($user)->postJson("/api/transactions/{$transactionId}/cancel")->assertOk();

        $this->assertDatabaseHas('iqnet_products', ['id' => $product, 'stock' => 3]);
        $this->assertDatabaseHas('iqnet_transactions', ['id' => $transactionId, 'cancelled' => true]);
        $this->assertDatabaseHas('iqnet_stock_movements', [
            'transaction_id' => $transactionId, 'type' => 'Pembatalan', 'quantity' => 2,
            'stock_before' => 1, 'stock_after' => 3,
        ]);
    }

    public function test_login_role_is_determined_by_the_configured_email(): void
    {
        $superAdmin = User::factory()->create([
            'name' => 'IQNETSPORT Super Admin',
            'email' => config('pos.super_admin_email'),
            'password' => 'super-secret',
            'role' => 'admin',
        ]);
        $admin = User::factory()->create([
            'name' => 'Naufal Zaki Ammar',
            'email' => 'admin@example.com',
            'password' => 'admin-secret',
            'role' => 'super_admin',
        ]);

        $this->postJson('/api/login', [
            'email' => $superAdmin->email,
            'password' => 'super-secret',
        ])->assertOk()->assertJsonPath('user.role', 'super_admin');

        $this->postJson('/api/login', [
            'email' => $admin->email,
            'password' => 'admin-secret',
        ])->assertOk()->assertJsonPath('user.role', 'admin');
    }

    public function test_super_admin_can_upload_and_view_a_product_image(): void
    {
        Storage::fake('public');
        [$superAdmin] = $this->makeInventory('super_admin');

        $response = $this->actingAs($superAdmin)->post('/api/products', [
            'sku' => 'SKU-IMAGE-001',
            'name' => 'Produk Foto',
            'category' => 'Uji',
            'purchase_price' => 10000,
            'selling_price' => 15000,
            'minimum_stock' => 1,
            'unit' => 'pcs',
            'image' => UploadedFile::fake()->image('produk.jpg'),
        ], ['Accept' => 'application/json'])->assertOk();

        $productId = $response->json('product.id');
        $imagePath = $response->json('product.image_path');
        $this->assertNotEmpty($imagePath);
        $this->assertDatabaseHas('iqnet_products', ['id' => $productId, 'image_path' => $imagePath]);
        Storage::disk('public')->assertExists($imagePath);

        $this->actingAs($superAdmin)->get("/api/products/{$productId}/image")->assertOk();
    }

    public function test_user_admin_cannot_upload_a_product_image(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'email' => fake()->unique()->safeEmail(),
        ]);

        $this->actingAs($admin)->postJson('/api/products', [])->assertForbidden();
    }

    public function test_user_admin_receives_only_sales_entry_data_and_safe_product_fields(): void
    {
        [$admin, $product] = $this->makeInventory();
        DB::table('iqnet_suppliers')->insert([
            'name' => 'Supplier Uji', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->actingAs($admin)->getJson('/api/bootstrap')
            ->assertOk()
            ->assertJsonMissingPath('transactions')
            ->assertJsonMissingPath('movements')
            ->assertJsonMissingPath('suppliers')
            ->assertJsonMissingPath('brands')
            ->assertJsonMissingPath('users')
            ->assertJsonPath('summary.products', 1)
            ->assertJsonPath('summary.suppliers', 1)
            ->assertJsonPath('summary.customers', 0)
            ->assertJsonPath('summary.users', 1);

        $this->assertEqualsCanonicalizing(
            ['products', 'suppliers', 'customers', 'users'],
            array_keys($response->json('summary'))
        );
        $this->assertArrayNotHasKey('purchase_price', $response->json("products.0"));
        $this->assertArrayNotHasKey('minimum_stock', $response->json("products.0"));

        $this->actingAs($admin)->getJson('/api/products')
            ->assertOk()
            ->assertJsonMissingPath('0.purchase_price')
            ->assertJsonPath('0.id', $product)
            ->assertJsonPath('0.selling_price', 12500);
    }

    public function test_super_admin_bootstrap_keeps_full_management_data(): void
    {
        [$superAdmin] = $this->makeInventory('super_admin');

        $this->actingAs($superAdmin)->getJson('/api/bootstrap')
            ->assertOk()
            ->assertJsonPath('products.0.purchase_price', 8000)
            ->assertJsonStructure(['transactions', 'movements', 'suppliers', 'brands', 'users', 'product_imports']);
    }

    public function test_super_admin_import_reactivates_products_and_records_stock_changes(): void
    {
        Storage::fake('local');
        [$superAdmin, $product] = $this->makeInventory('super_admin');
        DB::table('iqnet_products')->where('id', $product)->update(['active' => false, 'stock' => 0]);

        $response = $this->actingAs($superAdmin)->post('/api/products/import', [
            'excel' => $this->makeProductExcelUpload([[
                'SKU-TEST-001', 'Produk Diimpor', 'Brand Uji', 'Uji', 8000, 12500, 2, 'pcs', 8,
            ]]),
            'pdf' => UploadedFile::fake()->createWithContent('nota-asal.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF"),
        ], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('import.created_count', 0)
            ->assertJsonPath('import.updated_count', 1);

        $import = $response->json('import');
        $this->assertDatabaseHas('iqnet_products', [
            'id' => $product,
            'name' => 'Produk Diimpor',
            'active' => true,
            'stock' => 8,
        ]);
        $this->assertDatabaseHas('iqnet_stock_movements', [
            'product_id' => $product,
            'type' => 'Penyesuaian',
            'quantity' => 8,
            'note' => 'Impor Excel #'.$import['id'],
        ]);
        Storage::disk('local')->assertExists($import['excel_path']);
        Storage::disk('local')->assertExists($import['pdf_path']);
        $this->actingAs($superAdmin)->get("/api/products/imports/{$import['id']}/file/excel")->assertOk();
        $this->actingAs($superAdmin)->get("/api/products/imports/{$import['id']}/file/pdf")->assertOk();
    }

    public function test_super_admin_can_download_the_product_import_template(): void
    {
        [$superAdmin] = $this->makeInventory('super_admin');

        $response = $this->actingAs($superAdmin)->get('/api/products/import/template')->assertOk();

        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $response->headers->get('content-type')
        );
        $this->assertStringContainsString('template-produk.xlsx', $response->headers->get('content-disposition'));
    }

    public function test_super_admin_can_download_transaction_templates(): void
    {
        [$superAdmin] = $this->makeInventory('super_admin');

        $excel = $this->actingAs($superAdmin)->get('/api/transactions/import/template/excel')->assertOk();
        $this->assertStringContainsString('template-transaksi.xlsx', $excel->headers->get('content-disposition'));

        $pdf = $this->actingAs($superAdmin)->get('/api/transactions/import/template/pdf')->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('content-type'));
        $text = (new PdfParser())->parseContent($pdf->getContent())->getText();
        $this->assertStringContainsString('BEGIN_INVOICE', $text);
        $this->assertStringContainsString('END_INVOICE', $text);
    }

    public function test_super_admin_can_preview_and_import_matching_excel_and_pdf_without_changing_stock(): void
    {
        Storage::fake('local');
        [$superAdmin, $product] = $this->makeInventory('super_admin');
        $rows = [
            ['INV-J-IMPORT-001', '2026-12-10', 'Pelanggan Uji', 'Tunai', 30000, 'SKU-TEST-001', 1, 12500],
            ['INV-J-IMPORT-001', '2026-12-10', 'Pelanggan Uji', 'Tunai', 30000, 'SKU-TEST-001', 1, 12500],
        ];
        $pdf = $this->makeTransactionPdfUpload('INV-J-IMPORT-001', '2026-12-10', 'Pelanggan Uji', 'Tunai', 30000, [
            ['SKU-TEST-001', 1, 12500],
            ['SKU-TEST-001', 1, 12500],
        ]);

        $this->actingAs($superAdmin)->post('/api/transactions/import/preview', [
            'excel' => $this->makeTransactionExcelUpload($rows),
            'pdf' => $pdf,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('transactions_count', 1)
            ->assertJsonPath('transactions.0.invoice_number', 'INV-J-IMPORT-001')
            ->assertJsonPath('transactions.0.total', 25000);

        $response = $this->actingAs($superAdmin)->post('/api/transactions/import', [
            'excel' => $this->makeTransactionExcelUpload($rows),
            'pdf' => $this->makeTransactionPdfUpload('INV-J-IMPORT-001', '2026-12-10', 'Pelanggan Uji', 'Tunai', 30000, [
                ['SKU-TEST-001', 1, 12500],
                ['SKU-TEST-001', 1, 12500],
            ]),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('import.transactions_count', 1);

        $importId = $response->json('import.id');
        $transaction = DB::table('iqnet_transactions')->where('invoice_number', 'INV-J-IMPORT-001')->first();
        $this->assertSame($importId, $transaction->import_id);
        $this->assertSame(25000.0, (float) $transaction->total);
        $this->assertSame(30000.0, (float) $transaction->cash_received);
        $this->assertSame(5000.0, (float) $transaction->change_amount);
        $this->assertDatabaseCount('iqnet_transaction_items', 2);
        $this->assertDatabaseCount('iqnet_payments', 1);
        $this->assertDatabaseCount('iqnet_stock_movements', 0);
        $this->assertDatabaseHas('iqnet_products', ['id' => $product, 'stock' => 3]);
        Storage::disk('local')->assertExists($response->json('import.excel_path'));
        Storage::disk('local')->assertExists($response->json('import.pdf_path'));

        $this->actingAs($superAdmin)->postJson("/api/transactions/{$transaction->id}/cancel")->assertOk();
        $this->assertDatabaseHas('iqnet_products', ['id' => $product, 'stock' => 3]);
        $this->assertDatabaseCount('iqnet_stock_movements', 0);
    }

    public function test_transaction_import_rejects_mismatched_sources_and_existing_invoice_numbers(): void
    {
        [$superAdmin] = $this->makeInventory('super_admin');
        $rows = [['INV-J-IMPORT-002', '2026-12-10', 'Pelanggan Uji', 'Tunai', 12500, 'SKU-TEST-001', 1, 12500]];

        $this->actingAs($superAdmin)->post('/api/transactions/import/preview', [
            'excel' => $this->makeTransactionExcelUpload($rows),
            'pdf' => $this->makeTransactionPdfUpload('INV-J-IMPORT-002', '2026-12-10', 'Pelanggan Uji', 'Tunai', 15000, [
                ['SKU-TEST-001', 1, 12500],
            ]),
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->actingAs($superAdmin)->post('/api/transactions/import', [
            'excel' => $this->makeTransactionExcelUpload($rows),
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->actingAs($superAdmin)->post('/api/transactions/import/preview', [
            'excel' => $this->makeTransactionExcelUpload($rows),
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->assertDatabaseCount('iqnet_transactions', 1);
    }

    public function test_user_admin_cannot_preview_or_import_transactions(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'email' => fake()->unique()->safeEmail(),
        ]);

        $this->actingAs($admin)->get('/api/transactions/import/template/pdf')->assertForbidden();
        $this->actingAs($admin)->postJson('/api/transactions/import/preview', [])->assertForbidden();
        $this->actingAs($admin)->postJson('/api/transactions/import', [])->assertForbidden();
    }

    public function test_super_admin_can_download_payment_templates_with_the_requested_columns(): void
    {
        [$superAdmin] = $this->makeInventory('super_admin');

        $excel = $this->actingAs($superAdmin)->get('/api/payments/import/template/excel')->assertOk();
        $this->assertStringContainsString('template-pembayaran.xlsx', $excel->headers->get('content-disposition'));
        $temporaryFile = tempnam(sys_get_temp_dir(), 'payment-template');
        file_put_contents($temporaryFile, $excel->streamedContent());
        $spreadsheet = IOFactory::load($temporaryFile);
        $this->assertSame(['Brand', 'No.Invoice', 'Tanggal Bayar', 'Jumlah'], $spreadsheet->getActiveSheet()->rangeToArray('A1:D1')[0]);
        $spreadsheet->disconnectWorksheets();
        unlink($temporaryFile);

        $pdf = $this->actingAs($superAdmin)->get('/api/payments/import/template/pdf')->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('content-type'));
        $text = (new PdfParser())->parseContent($pdf->getContent())->getText();
        $this->assertStringContainsString('No.Invoice:', $text);
        $this->assertStringContainsString('Tanggal Bayar:', $text);
    }

    public function test_super_admin_can_preview_and_import_payment_rows_without_changing_stock(): void
    {
        Storage::fake('local');
        [$superAdmin, $product] = $this->makeInventory('super_admin');
        $this->actingAs($superAdmin)->postJson('/api/transactions', [
            'type' => 'purchase',
            'invoice_number' => 'INV-B-PAY-001',
            'transaction_date' => '2026-12-01',
            'supplier_name' => 'Supplier Uji',
            'amount_paid' => 0,
            'items' => [['product_id' => $product, 'quantity' => 2, 'unit_price' => 10000]],
        ])->assertCreated();
        $stockBefore = DB::table('iqnet_products')->where('id', $product)->value('stock');
        $movementsBefore = DB::table('iqnet_stock_movements')->count();
        $rows = [
            ['Nike', 'INV-B-PAY-001', '2026-12-10', 5000],
            ['Nike', 'INV-B-PAY-001', '2026-12-11', 15000],
        ];
        $pdfPayments = [
            ['Nike', 'INV-B-PAY-001', '2026-12-10', 5000],
            ['Nike', 'INV-B-PAY-001', '2026-12-11', 15000],
        ];

        $this->actingAs($superAdmin)->post('/api/payments/import/preview', [
            'excel' => $this->makePaymentExcelUpload($rows),
            'pdf' => $this->makePaymentPdfUpload($pdfPayments),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('payments_count', 2)
            ->assertJsonPath('payments.0.brand', 'Nike')
            ->assertJsonPath('payments.0.invoice_number', 'INV-B-PAY-001')
            ->assertJsonPath('payments.0.remaining_after', 15000)
            ->assertJsonPath('payments.1.remaining_after', 0);

        $response = $this->actingAs($superAdmin)->post('/api/payments/import', [
            'excel' => $this->makePaymentExcelUpload($rows),
            'pdf' => $this->makePaymentPdfUpload($pdfPayments),
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('import.payments_count', 2);

        $importId = $response->json('import.id');
        $this->assertDatabaseHas('iqnet_payments', [
            'transaction_id' => DB::table('iqnet_transactions')->where('invoice_number', 'INV-B-PAY-001')->value('id'),
            'brand_name' => 'Nike',
            'import_id' => $importId,
            'amount' => 5000,
        ]);
        $this->assertDatabaseHas('iqnet_transactions', [
            'invoice_number' => 'INV-B-PAY-001',
            'amount_paid' => 20000,
            'status' => 'Lunas',
        ]);
        $this->assertDatabaseHas('iqnet_products', ['id' => $product, 'stock' => $stockBefore]);
        $this->assertSame($movementsBefore, DB::table('iqnet_stock_movements')->count());
        Storage::disk('local')->assertExists($response->json('import.excel_path'));
        Storage::disk('local')->assertExists($response->json('import.pdf_path'));

        $this->actingAs($superAdmin)->getJson('/api/bootstrap')
            ->assertOk()
            ->assertJsonPath('transactions.0.payments.0.brand_name', 'Nike');
    }

    public function test_payment_import_rejects_mismatched_brand_and_overpayment(): void
    {
        [$superAdmin, $product] = $this->makeInventory('super_admin');
        $this->actingAs($superAdmin)->postJson('/api/transactions', [
            'type' => 'purchase',
            'invoice_number' => 'INV-B-PAY-002',
            'transaction_date' => '2026-12-01',
            'supplier_name' => 'Supplier Uji',
            'amount_paid' => 0,
            'items' => [['product_id' => $product, 'quantity' => 1, 'unit_price' => 10000]],
        ])->assertCreated();
        $rows = [['Nike', 'INV-B-PAY-002', '2026-12-10', 6000]];

        $this->actingAs($superAdmin)->post('/api/payments/import/preview', [
            'excel' => $this->makePaymentExcelUpload($rows),
            'pdf' => $this->makePaymentPdfUpload([['Adidas', 'INV-B-PAY-002', '2026-12-10', 6000]]),
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->actingAs($superAdmin)->post('/api/payments/import/preview', [
            'excel' => $this->makePaymentExcelUpload([
                ['Nike', 'INV-B-PAY-002', '2026-12-10', 6000],
                ['Nike', 'INV-B-PAY-002', '2026-12-11', 5000],
            ]),
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->assertDatabaseCount('iqnet_payments', 0);
    }

    public function test_user_admin_cannot_access_payment_import(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'email' => fake()->unique()->safeEmail(),
        ]);

        $this->actingAs($admin)->get('/api/payments/import/template/excel')->assertForbidden();
        $this->actingAs($admin)->postJson('/api/payments/import/preview', [])->assertForbidden();
        $this->actingAs($admin)->postJson('/api/payments/import', [])->assertForbidden();
    }

    public function test_user_admin_cannot_import_products(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'email' => fake()->unique()->safeEmail(),
        ]);

        $this->actingAs($admin)->postJson('/api/products/import', [])->assertForbidden();
    }

    public function test_only_super_admin_can_record_stock_in_or_purchase(): void
    {
        [$admin, $product] = $this->makeInventory();

        $this->actingAs($admin)->postJson('/api/stock-adjustments', [
            'product_id' => $product,
            'quantity' => 5,
            'note' => 'Barang masuk',
        ])->assertForbidden();

        $this->actingAs($admin)->postJson('/api/transactions', [
            'type' => 'purchase',
            'invoice_number' => 'INV-B-ADMIN-001',
            'transaction_date' => '2026-12-09',
            'supplier_name' => 'Supplier Uji',
            'amount_paid' => 25000,
            'items' => [['product_id' => $product, 'quantity' => 1, 'unit_price' => 25000]],
        ])->assertForbidden();

        $this->assertDatabaseHas('iqnet_products', ['id' => $product, 'stock' => 3]);
    }

    public function test_only_super_admin_can_record_purchase_installment_payments(): void
    {
        [$superAdmin, $product] = $this->makeInventory('super_admin');
        $purchase = $this->actingAs($superAdmin)->postJson('/api/transactions', [
            'type' => 'purchase',
            'invoice_number' => 'INV-B-ADMIN-PAYMENT-001',
            'transaction_date' => '2026-12-09',
            'supplier_name' => 'Supplier Uji',
            'amount_paid' => 0,
            'items' => [['product_id' => $product, 'quantity' => 1, 'unit_price' => 25000]],
        ])->assertCreated()->json('transaction.id');

        $admin = User::factory()->create([
            'role' => 'admin',
            'email' => fake()->unique()->safeEmail(),
        ]);
        $this->actingAs($admin)->postJson("/api/transactions/{$purchase}/payments", [
            'amount' => 10000,
            'payment_date' => '2026-12-10',
        ])->assertForbidden();
    }

    public function test_non_cash_sale_must_be_paid_exactly_in_full(): void
    {
        [$admin, $product] = $this->makeInventory();

        $this->actingAs($admin)->postJson('/api/transactions', [
            'type' => 'sale',
            'invoice_number' => 'INV-J-TRANSFER-001',
            'transaction_date' => '2026-12-09',
            'amount_received' => 30000,
            'payment_date' => '2026-12-09',
            'payment_method' => 'Transfer',
            'items' => [['product_id' => $product, 'quantity' => 2]],
        ])->assertUnprocessable();
    }

    private function makeInventory(string $role = 'admin'): array
    {
        $user = User::factory()->create([
            'role' => $role,
            'email' => $role === 'super_admin' ? config('pos.super_admin_email') : fake()->unique()->safeEmail(),
        ]);
        $brand = DB::table('iqnet_brands')->insertGetId([
            'name' => 'Brand Uji', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $product = DB::table('iqnet_products')->insertGetId([
            'sku' => 'SKU-TEST-001', 'name' => 'Produk Uji', 'brand_id' => $brand,
            'category' => 'Uji', 'purchase_price' => 8000, 'selling_price' => 12500,
            'stock' => 3, 'minimum_stock' => 1, 'unit' => 'pcs', 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$user, $product];
    }

    private function makeProductExcelUpload(array $products): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray(array_merge([
            ['SKU', 'Nama Barang', 'Brand', 'Kategori', 'Harga Beli', 'Harga Jual', 'Stok Minimum', 'Satuan', 'Stok'],
        ], $products));
        ob_start();
        (new Xlsx($spreadsheet))->save('php://output');
        $contents = ob_get_clean();
        $spreadsheet->disconnectWorksheets();

        return UploadedFile::fake()->createWithContent('produk.xlsx', $contents);
    }

    private function makeTransactionExcelUpload(array $transactions): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray(array_merge([
            ['No. Invoice', 'Tanggal', 'Nama Pelanggan', 'Metode Pembayaran', 'Uang Diterima', 'SKU', 'Jumlah', 'Harga Satuan'],
        ], $transactions));
        ob_start();
        (new Xlsx($spreadsheet))->save('php://output');
        $contents = ob_get_clean();
        $spreadsheet->disconnectWorksheets();

        return UploadedFile::fake()->createWithContent('transaksi.xlsx', $contents);
    }

    private function makeTransactionPdfUpload(
        string $invoice,
        string $date,
        string $customer,
        string $method,
        int $amountReceived,
        array $items
    ): UploadedFile {
        $itemLines = implode("\n", array_map(
            fn ($item) => "Item: {$item[0]} | {$item[1]} | {$item[2]}",
            $items
        ));
        $content = "BEGIN_INVOICE\nNo. Invoice: {$invoice}\nTanggal: {$date}\nNama Pelanggan: {$customer}\nMetode Pembayaran: {$method}\nUang Diterima: {$amountReceived}\n{$itemLines}\nEND_INVOICE";
        $html = '<html><body><pre>'.htmlspecialchars($content, ENT_QUOTES, 'UTF-8').'</pre></body></html>';
        $renderer = new Dompdf();
        $renderer->loadHtml($html, 'UTF-8');
        $renderer->render();

        return UploadedFile::fake()->createWithContent('transaksi.pdf', $renderer->output());
    }

    private function makePaymentExcelUpload(array $payments): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray(array_merge([
            ['Brand', 'No.Invoice', 'Tanggal Bayar', 'Jumlah'],
        ], $payments));
        ob_start();
        (new Xlsx($spreadsheet))->save('php://output');
        $contents = ob_get_clean();
        $spreadsheet->disconnectWorksheets();

        return UploadedFile::fake()->createWithContent('pembayaran.xlsx', $contents);
    }

    private function makePaymentPdfUpload(array $payments): UploadedFile
    {
        $blocks = array_map(fn ($payment) => implode("\n", [
            'BEGIN_PAYMENT',
            "Brand: {$payment[0]}",
            "No.Invoice: {$payment[1]}",
            "Tanggal Bayar: {$payment[2]}",
            "Jumlah: {$payment[3]}",
            'END_PAYMENT',
        ]), $payments);
        $content = implode("\n", $blocks);
        $html = '<html><body><pre>'.htmlspecialchars($content, ENT_QUOTES, 'UTF-8').'</pre></body></html>';
        $renderer = new Dompdf();
        $renderer->loadHtml($html, 'UTF-8');
        $renderer->render();

        return UploadedFile::fake()->createWithContent('pembayaran.pdf', $renderer->output());
    }
}
