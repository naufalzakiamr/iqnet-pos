<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\PaymentImportService;
use App\Services\TransactionImportService;
use Dompdf\Dompdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Exception as SpreadsheetReaderException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Illuminate\Support\Str;

class PosController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials)) {
            throw ValidationException::withMessages(['email' => 'Email atau kata sandi tidak sesuai.']);
        }

        $user = $request->user();
        $user->role = $this->roleForEmail($user->email);
        $user->save();
        $request->session()->regenerate();

        return response()->json(['user' => $user]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Anda telah keluar.']);
    }

    public function bootstrap(Request $request): JsonResponse
    {
        $today = now()->toDateString();
        $user = $request->user();
        $user->role = $this->roleForEmail($user->email);
        $isSuperAdmin = $user->role === 'super_admin';
        $products = $this->productQuery();

        if (! $isSuperAdmin) {
            $products->select(
                'iqnet_products.id',
                'iqnet_products.sku',
                'iqnet_products.name',
                'iqnet_products.category',
                'iqnet_products.selling_price',
                'iqnet_products.stock',
                'iqnet_products.unit',
                'iqnet_products.active',
                'iqnet_products.image_path',
                'iqnet_brands.name as brand_name',
            );
        }

        $summary = $isSuperAdmin
            ? [
                'purchases' => DB::table('iqnet_transactions')->where('cancelled', false)->where('type', 'purchase')->count(),
                'sales' => DB::table('iqnet_transactions')->where('cancelled', false)->where('type', 'sale')->count(),
                'products' => DB::table('iqnet_products')->where('active', true)->count(),
                'stock' => DB::table('iqnet_products')->where('active', true)->sum('stock'),
                'low_stock' => DB::table('iqnet_products')->where('active', true)->whereColumn('stock', '<=', 'minimum_stock')->count(),
                'today_purchases' => DB::table('iqnet_transactions')->where('cancelled', false)->where('type', 'purchase')->whereDate('transaction_date', $today)->sum('total'),
                'today_sales' => DB::table('iqnet_transactions')->where('cancelled', false)->where('type', 'sale')->whereDate('transaction_date', $today)->sum('total'),
                'sales_by_day' => DB::table('iqnet_transactions')
                    ->where('cancelled', false)->where('type', 'sale')
                    ->whereBetween('transaction_date', [now()->subDays(6)->toDateString(), $today])
                    ->selectRaw('transaction_date, SUM(total) as total')
                    ->groupBy('transaction_date')->pluck('total', 'transaction_date')
                    ->map(fn ($total) => (float) $total),
            ]
            : [
                'products' => DB::table('iqnet_products')->where('active', true)->count(),
                'suppliers' => DB::table('iqnet_suppliers')->count(),
                'customers' => DB::table('iqnet_transactions')->where('type', 'sale')
                    ->where('cancelled', false)->whereNotNull('customer_name')->where('customer_name', '!=', '')
                    ->distinct()->count('customer_name'),
                'users' => User::query()->count(),
            ];

        $response = [
            'user' => $user,
            'products' => $products->get(),
            'summary' => $summary,
        ];

        if ($isSuperAdmin) {
            $response += [
                'brands' => DB::table('iqnet_brands')->orderBy('name')->get(),
                'suppliers' => DB::table('iqnet_suppliers')->orderBy('name')->get(),
                'transactions' => $this->hydrateTransactions(
                    $this->transactionQuery()->where('iqnet_transactions.cancelled', false)
                        ->orderByDesc('iqnet_transactions.transaction_date')
                        ->orderByDesc('iqnet_transactions.id')->limit(10)->get(),
                ),
                'movements' => DB::table('iqnet_stock_movements')
                    ->join('iqnet_products', 'iqnet_products.id', '=', 'iqnet_stock_movements.product_id')
                    ->leftJoin('users', 'users.id', '=', 'iqnet_stock_movements.user_id')
                    ->select('iqnet_stock_movements.*', 'iqnet_products.name as product_name', 'iqnet_products.sku', 'users.name as user_name')
                    ->orderByDesc('iqnet_stock_movements.created_at')->get(),
                'users' => User::query()->select('id', 'name', 'email', 'role')->orderBy('name')->get(),
                'product_imports' => DB::table('iqnet_product_imports')->orderByDesc('id')->limit(10)->get(),
                'transaction_imports' => DB::table('iqnet_transaction_imports')->orderByDesc('id')->limit(10)->get(),
                'payment_imports' => DB::table('iqnet_payment_imports')->orderByDesc('id')->limit(10)->get(),
            ];
        }

        return response()->json($response);
    }

    public function transactionHistory(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);
        $filters = $request->validate([
            'type' => ['required', 'in:purchase,sale'],
            'query' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'in:Lunas,Belum Lunas,Dibayar Sebagian,Dibatalkan'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $transactions = $this->transactionQuery()->where('iqnet_transactions.type', $filters['type']);
        if (! empty($filters['status'])) {
            $transactions->where('iqnet_transactions.status', $filters['status']);
        }
        if (! empty($filters['query'])) {
            $search = '%'.$filters['query'].'%';
            $transactions->where(function ($query) use ($search) {
                $query->where('iqnet_transactions.invoice_number', 'like', $search)
                    ->orWhere('iqnet_transactions.customer_name', 'like', $search)
                    ->orWhere('iqnet_suppliers.name', 'like', $search)
                    ->orWhere('iqnet_brands.name', 'like', $search);
            });
        }

        $page = $transactions->orderByDesc('iqnet_transactions.transaction_date')
            ->orderByDesc('iqnet_transactions.id')
            ->paginate(50);

        return response()->json([
            'transactions' => $this->hydrateTransactions($page->getCollection()),
            'total' => $page->total(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
        ]);
    }

    public function products(Request $request): JsonResponse
    {
        $products = $this->productQuery();
        if ($this->roleForEmail($request->user()->email) !== 'super_admin') {
            $products->select(
                'iqnet_products.id',
                'iqnet_products.sku',
                'iqnet_products.name',
                'iqnet_products.category',
                'iqnet_products.selling_price',
                'iqnet_products.stock',
                'iqnet_products.unit',
                'iqnet_products.active',
                'iqnet_products.image_path',
                'iqnet_brands.name as brand_name',
            );
        }

        return response()->json($products->get());
    }

    public function productImage(int $product)
    {
        $imagePath = DB::table('iqnet_products')->where('id', $product)->value('image_path');
        abort_unless($imagePath && Storage::disk('public')->exists($imagePath), 404);

        return Storage::disk('public')->response($imagePath);
    }

    public function saveProduct(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);
        $data = $request->validate([
            'id' => ['nullable', 'integer', 'exists:iqnet_products,id'],
            'sku' => ['required', 'string', 'max:80', 'unique:iqnet_products,sku,'.($request->id ?? 'NULL')],
            'name' => ['required', 'string', 'max:180'],
            'brand_id' => ['nullable', 'integer', 'exists:iqnet_brands,id'],
            'category' => ['required', 'string', 'max:100'],
            'purchase_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            'minimum_stock' => ['required', 'integer', 'min:0'],
            'unit' => ['required', 'string', 'max:30'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $newImagePath = null;
        if ($request->hasFile('image')) {
            $newImagePath = $request->file('image')->store('products', 'public');
            if (! $newImagePath) {
                throw new \RuntimeException('Foto produk gagal disimpan.');
            }
        }

        $oldImagePath = null;
        $saved = false;
        try {
            $product = DB::transaction(function () use ($data, $newImagePath, &$oldImagePath) {
                $values = [
                    'sku' => $data['sku'], 'name' => $data['name'], 'brand_id' => $data['brand_id'] ?? null,
                    'category' => $data['category'], 'purchase_price' => $data['purchase_price'],
                    'selling_price' => $data['selling_price'], 'minimum_stock' => $data['minimum_stock'],
                    'unit' => $data['unit'], 'updated_at' => now(),
                ];

                if (! empty($data['id'])) {
                    $existing = DB::table('iqnet_products')->where('id', $data['id'])->first();
                    abort_unless($existing, 404);
                    $oldImagePath = $existing->image_path;
                    if ($newImagePath) {
                        $values['image_path'] = $newImagePath;
                    }
                    DB::table('iqnet_products')->where('id', $data['id'])->update($values);
                    $id = $data['id'];
                } else {
                    $id = DB::table('iqnet_products')->insertGetId([
                        ...$values,
                        'image_path' => $newImagePath,
                        'stock' => 0,
                        'active' => true,
                        'created_at' => now(),
                    ]);
                }

                return $this->productQuery()->where('iqnet_products.id', $id)->first();
            });
            $saved = true;
        } finally {
            if (! $saved && $newImagePath && ! Storage::disk('public')->delete($newImagePath)) {
                Log::warning('Foto produk sementara gagal dibersihkan setelah penyimpanan gagal.');
            }
        }

        if ($newImagePath && $oldImagePath && ! Storage::disk('public')->delete($oldImagePath)) {
            Log::warning('Foto produk lama gagal dibersihkan setelah foto baru disimpan.');
        }

        return response()->json(['product' => $product, 'products' => $this->productQuery()->get()]);
    }

    public function deleteProduct(Request $request, int $product): JsonResponse
    {
        $this->requireSuperAdmin($request);
        $exists = DB::table('iqnet_products')->where('id', $product)->exists();
        abort_unless($exists, 404);
        DB::table('iqnet_products')->where('id', $product)->update(['active' => false, 'updated_at' => now()]);

        return response()->json(['products' => $this->productQuery()->get()]);
    }

    public function downloadProductImportTemplate(Request $request)
    {
        $this->requireSuperAdmin($request);
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray([
            ['SKU', 'Nama Barang', 'Brand', 'Kategori', 'Harga Beli', 'Harga Jual', 'Stok Minimum', 'Satuan', 'Stok'],
        ]);
        $spreadsheet->getActiveSheet()->getStyle('A:A')->getNumberFormat()->setFormatCode('@');

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'template-produk.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function importProducts(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);
        $data = $request->validate([
            'excel' => ['required', 'file', 'mimes:xlsx,xls', 'max:20480'],
            'pdf' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
        ]);
        $rows = $this->readProductImportRows($data['excel']);

        $excelPath = $data['excel']->store('product-imports', 'local');
        if (! $excelPath) {
            throw new \RuntimeException('File Excel gagal disimpan.');
        }
        $pdfPath = null;
        if ($request->hasFile('pdf')) {
            $pdfPath = $data['pdf']->store('product-imports', 'local');
            if (! $pdfPath) {
                if (! Storage::disk('local')->delete($excelPath)) {
                    Log::warning('File Excel sementara gagal dibersihkan setelah penyimpanan PDF gagal.');
                }
                throw new \RuntimeException('File PDF gagal disimpan.');
            }
        }

        $saved = false;
        try {
            $importId = DB::transaction(function () use ($data, $excelPath, $pdfPath, $rows, $request) {
                $importId = DB::table('iqnet_product_imports')->insertGetId([
                    'excel_path' => $excelPath,
                    'excel_name' => $data['excel']->getClientOriginalName(),
                    'pdf_path' => $pdfPath,
                    'pdf_name' => $request->file('pdf')?->getClientOriginalName(),
                    'created_count' => 0,
                    'updated_count' => 0,
                    'user_id' => $request->user()->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $createdCount = 0;
                $updatedCount = 0;

                foreach ($rows as $row) {
                    $brandId = null;
                    if ($row['brand']) {
                        $brandId = DB::table('iqnet_brands')
                            ->whereRaw('LOWER(name) = ?', [strtolower($row['brand'])])
                            ->value('id');
                        if (! $brandId) {
                            $brandId = DB::table('iqnet_brands')->insertGetId([
                                'name' => $row['brand'],
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        }
                    }

                    $existing = DB::table('iqnet_products')->where('sku', $row['sku'])->lockForUpdate()->first();
                    $attributes = [
                        'name' => $row['name'],
                        'brand_id' => $row['brand'] ? $brandId : ($existing->brand_id ?? null),
                        'category' => $row['category'],
                        'purchase_price' => $row['purchase_price'],
                        'selling_price' => $row['selling_price'],
                        'minimum_stock' => $row['minimum_stock'],
                        'unit' => $row['unit'],
                        'active' => true,
                        'updated_at' => now(),
                    ];

                    if ($existing) {
                        DB::table('iqnet_products')->where('id', $existing->id)->update($attributes);
                        $product = (object) ['id' => $existing->id, 'stock' => (int) $existing->stock];
                        $updatedCount++;
                    } else {
                        $productId = DB::table('iqnet_products')->insertGetId([
                            ...$attributes,
                            'sku' => $row['sku'],
                            'stock' => 0,
                            'image_path' => null,
                            'created_at' => now(),
                        ]);
                        $product = (object) ['id' => $productId, 'stock' => 0];
                        $createdCount++;
                    }

                    $stockDelta = $row['stock'] - $product->stock;
                    if ($stockDelta !== 0) {
                        $this->recordMovement(
                            $product,
                            $stockDelta,
                            'Penyesuaian',
                            $request->user()->id,
                            null,
                            "Impor Excel #{$importId}"
                        );
                    }
                }

                DB::table('iqnet_product_imports')->where('id', $importId)->update([
                    'created_count' => $createdCount,
                    'updated_count' => $updatedCount,
                    'updated_at' => now(),
                ]);

                return $importId;
            });
            $saved = true;
        } finally {
            if (! $saved) {
                foreach (array_filter([$excelPath, $pdfPath]) as $path) {
                    if (! Storage::disk('local')->delete($path)) {
                        Log::warning('File impor sementara gagal dibersihkan setelah proses impor gagal.');
                    }
                }
            }
        }

        return response()->json([
            'import' => DB::table('iqnet_product_imports')->where('id', $importId)->first(),
            'products' => $this->productQuery()->get(),
        ]);
    }

    public function productImportFile(Request $request, int $import, string $format)
    {
        $this->requireSuperAdmin($request);
        $batch = DB::table('iqnet_product_imports')->where('id', $import)->first();
        abort_unless($batch, 404);

        [$path, $name] = match ($format) {
            'excel' => [$batch->excel_path, $batch->excel_name],
            'pdf' => [$batch->pdf_path, $batch->pdf_name],
            default => [null, null],
        };
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, basename($name));
    }

    public function downloadTransactionImportExcelTemplate(Request $request)
    {
        $this->requireSuperAdmin($request);
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Transaksi');
        $sheet->fromArray([[
            'No. Invoice', 'Tanggal', 'Nama Pelanggan', 'Metode Pembayaran',
            'Uang Diterima', 'SKU', 'Jumlah', 'Harga Satuan',
        ]]);
        $sheet->getStyle('A:A')->getNumberFormat()->setFormatCode('@');
        $sheet->getStyle('B:B')->getNumberFormat()->setFormatCode('@');
        $sheet->getStyle('F:F')->getNumberFormat()->setFormatCode('@');
        foreach (range('A', 'H') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'template-transaksi.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function downloadTransactionImportPdfTemplate(Request $request)
    {
        $this->requireSuperAdmin($request);
        $html = <<<'HTML'
            <!doctype html>
            <html lang="id">
            <head><meta charset="utf-8"><style>
                body { font-family: DejaVu Sans, sans-serif; font-size: 11pt; line-height: 1.5; }
                h1 { font-size: 18pt; }
                .block { margin: 18px 0; padding: 14px; border: 1px solid #777; }
                .note { color: #555; font-size: 9pt; }
            </style></head>
            <body>
                <h1>Template PDF Impor Riwayat Penjualan</h1>
                <p class="note">PDF harus berisi teks yang dapat dipilih, bukan hasil scan. Gunakan satu blok penanda awal sampai penanda akhir untuk setiap invoice. Untuk beberapa barang, tulis satu baris Item untuk setiap SKU. Ganti semua nilai contoh sebelum diimpor.</p>
                <div class="block">
                    <p>BEGIN_INVOICE</p>
                    <p>No. Invoice: INV-J-20261212-0001</p>
                    <p>Tanggal: 2026-12-12</p>
                    <p>Nama Pelanggan: Contoh Pelanggan</p>
                    <p>Metode Pembayaran: Tunai</p>
                    <p>Uang Diterima: 250000</p>
                    <p>Item: SKU-CONTOH | 1 | 250000</p>
                    <p>END_INVOICE</p>
                </div>
                <p class="note">Kolom item: SKU | jumlah | harga satuan. Gunakan angka tanpa pemisah ribuan. SKU harus sudah terdaftar pada katalog. Impor hanya menambah riwayat transaksi dan tidak mengubah stok.</p>
            </body>
            </html>
            HTML;

        $pdf = new Dompdf(['isRemoteEnabled' => false]);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="template-transaksi.pdf"',
        ]);
    }

    public function previewTransactionImport(Request $request, TransactionImportService $importer): JsonResponse
    {
        $this->requireSuperAdmin($request);
        $data = $this->validateTransactionImportFiles($request);
        $transactions = $importer->preview($data['excel'] ?? null, $data['pdf'] ?? null);

        return response()->json([
            'transactions' => $transactions,
            'transactions_count' => count($transactions),
            'total' => array_sum(array_column($transactions, 'total')),
        ]);
    }

    public function importTransactions(Request $request, TransactionImportService $importer): JsonResponse
    {
        $this->requireSuperAdmin($request);
        $data = $this->validateTransactionImportFiles($request);
        $transactions = $importer->preview($data['excel'] ?? null, $data['pdf'] ?? null);
        $storedPaths = [];
        $saved = false;

        try {
            $excelPath = isset($data['excel']) ? $data['excel']->store('transaction-imports', 'local') : null;
            if (isset($data['excel']) && ! $excelPath) {
                throw new \RuntimeException('File Excel gagal disimpan.');
            }
            if ($excelPath) {
                $storedPaths[] = $excelPath;
            }

            $pdfPath = isset($data['pdf']) ? $data['pdf']->store('transaction-imports', 'local') : null;
            if (isset($data['pdf']) && ! $pdfPath) {
                throw new \RuntimeException('File PDF gagal disimpan.');
            }
            if ($pdfPath) {
                $storedPaths[] = $pdfPath;
            }

            $importId = DB::transaction(function () use ($data, $excelPath, $pdfPath, $transactions, $request) {
                $importId = DB::table('iqnet_transaction_imports')->insertGetId([
                    'excel_path' => $excelPath,
                    'excel_name' => isset($data['excel']) ? $data['excel']->getClientOriginalName() : null,
                    'pdf_path' => $pdfPath,
                    'pdf_name' => isset($data['pdf']) ? $data['pdf']->getClientOriginalName() : null,
                    'transactions_count' => count($transactions),
                    'user_id' => $request->user()->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                foreach ($transactions as $transaction) {
                    $transactionId = DB::table('iqnet_transactions')->insertGetId([
                        'type' => 'sale',
                        'invoice_number' => $transaction['invoice_number'],
                        'transaction_date' => $transaction['transaction_date'],
                        'supplier_id' => null,
                        'customer_name' => $transaction['customer_name'],
                        'payment_method' => $transaction['payment_method'],
                        'total' => $transaction['total'],
                        'amount_paid' => $transaction['total'],
                        'cash_received' => $transaction['amount_received'],
                        'change_amount' => $transaction['change_amount'],
                        'status' => 'Lunas',
                        'cancelled' => false,
                        'user_id' => $request->user()->id,
                        'import_id' => $importId,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    foreach ($transaction['items'] as $item) {
                        DB::table('iqnet_transaction_items')->insert([
                            'transaction_id' => $transactionId,
                            'product_id' => $item['product_id'],
                            'product_name' => $item['product_name'],
                            'brand_name' => $item['brand_name'],
                            'quantity' => $item['quantity'],
                            'unit_price' => $item['unit_price'],
                            'subtotal' => $item['subtotal'],
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }

                    DB::table('iqnet_payments')->insert([
                        'transaction_id' => $transactionId,
                        'amount' => $transaction['total'],
                        'payment_date' => $transaction['transaction_date'],
                        'method' => $transaction['payment_method'],
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                return $importId;
            });
            $saved = true;
        } finally {
            if (! $saved) {
                foreach ($storedPaths as $path) {
                    if (! Storage::disk('local')->delete($path)) {
                        Log::warning('File impor transaksi gagal dibersihkan setelah proses impor gagal.');
                    }
                }
            }
        }

        return response()->json([
            'import' => DB::table('iqnet_transaction_imports')->where('id', $importId)->first(),
        ], 201);
    }

    public function transactionImportFile(Request $request, int $import, string $format)
    {
        $this->requireSuperAdmin($request);
        $batch = DB::table('iqnet_transaction_imports')->where('id', $import)->first();
        abort_unless($batch, 404);

        [$path, $name] = match ($format) {
            'excel' => [$batch->excel_path, $batch->excel_name],
            'pdf' => [$batch->pdf_path, $batch->pdf_name],
            default => [null, null],
        };
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, basename($name));
    }

    public function downloadPaymentImportExcelTemplate(Request $request)
    {
        $this->requireSuperAdmin($request);
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Pembayaran');
        $sheet->fromArray([['Brand', 'No.Invoice', 'Tanggal Bayar', 'Jumlah']]);
        $sheet->getStyle('A:B')->getNumberFormat()->setFormatCode('@');
        $sheet->getStyle('C:C')->getNumberFormat()->setFormatCode('@');
        foreach (range('A', 'D') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'template-pembayaran.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function downloadPaymentImportPdfTemplate(Request $request)
    {
        $this->requireSuperAdmin($request);
        $html = <<<'HTML'
            <!doctype html>
            <html lang="id">
            <head><meta charset="utf-8"><style>
                body { font-family: DejaVu Sans, sans-serif; font-size: 11pt; line-height: 1.5; }
                h1 { font-size: 18pt; }
                .block { margin: 18px 0; padding: 14px; border: 1px solid #777; }
                .note { color: #555; font-size: 9pt; }
            </style></head>
            <body>
                <h1>Template PDF Impor Pembayaran</h1>
                <p class="note">Gunakan PDF digital dengan teks yang dapat dipilih, bukan hasil scan. Buat satu blok untuk setiap pembayaran dan ganti nilai contoh. Brand dicatat sebagai teks. Nomor invoice harus merujuk ke invoice pembelian yang sudah ada.</p>
                <div class="block">
                    <p>BEGIN_PAYMENT</p>
                    <p>Brand: Contoh Brand</p>
                    <p>No.Invoice: INV-B-20261212-0001</p>
                    <p>Tanggal Bayar: 2026-12-12</p>
                    <p>Jumlah: 250000</p>
                    <p>END_PAYMENT</p>
                </div>
                <p class="note">Jumlah harus lebih besar dari nol dan tidak boleh melebihi sisa tagihan. Gunakan angka tanpa pemisah ribuan.</p>
            </body>
            </html>
            HTML;

        $pdf = new Dompdf(['isRemoteEnabled' => false]);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="template-pembayaran.pdf"',
        ]);
    }

    public function previewPaymentImport(Request $request, PaymentImportService $importer): JsonResponse
    {
        $this->requireSuperAdmin($request);
        $data = $this->validatePaymentImportFiles($request);
        $payments = $importer->preview($data['excel'] ?? null, $data['pdf'] ?? null);

        return response()->json([
            'payments' => $payments,
            'payments_count' => count($payments),
            'total' => array_sum(array_column($payments, 'amount')),
        ]);
    }

    public function importPayments(Request $request, PaymentImportService $importer): JsonResponse
    {
        $this->requireSuperAdmin($request);
        $data = $this->validatePaymentImportFiles($request);
        $payments = $importer->preview($data['excel'] ?? null, $data['pdf'] ?? null);
        $storedPaths = [];
        $saved = false;

        try {
            $excelPath = isset($data['excel']) ? $data['excel']->store('payment-imports', 'local') : null;
            if (isset($data['excel']) && ! $excelPath) {
                throw new \RuntimeException('File Excel gagal disimpan.');
            }
            if ($excelPath) {
                $storedPaths[] = $excelPath;
            }

            $pdfPath = isset($data['pdf']) ? $data['pdf']->store('payment-imports', 'local') : null;
            if (isset($data['pdf']) && ! $pdfPath) {
                throw new \RuntimeException('File PDF gagal disimpan.');
            }
            if ($pdfPath) {
                $storedPaths[] = $pdfPath;
            }

            $importId = DB::transaction(function () use ($data, $excelPath, $pdfPath, $payments, $request) {
                $importId = DB::table('iqnet_payment_imports')->insertGetId([
                    'excel_path' => $excelPath,
                    'excel_name' => isset($data['excel']) ? $data['excel']->getClientOriginalName() : null,
                    'pdf_path' => $pdfPath,
                    'pdf_name' => isset($data['pdf']) ? $data['pdf']->getClientOriginalName() : null,
                    'payments_count' => count($payments),
                    'user_id' => $request->user()->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                foreach ($payments as $payment) {
                    $invoice = DB::table('iqnet_transactions')->where('id', $payment['transaction_id'])
                        ->lockForUpdate()->first();
                    if (! $invoice || $invoice->type !== 'purchase' || $invoice->cancelled) {
                        throw ValidationException::withMessages([
                            'invoice' => 'Invoice pembelian sudah tidak tersedia atau telah dibatalkan.',
                        ]);
                    }

                    $newPaid = round((float) $invoice->amount_paid + $payment['amount'], 2);
                    if ($newPaid > (float) $invoice->total) {
                        throw ValidationException::withMessages([
                            'amount' => 'Jumlah pembayaran melebihi sisa tagihan invoice '.$invoice->invoice_number.'.',
                        ]);
                    }

                    DB::table('iqnet_payments')->insert([
                        'transaction_id' => $invoice->id,
                        'amount' => $payment['amount'],
                        'payment_date' => $payment['payment_date'],
                        'method' => $payment['payment_method'],
                        'brand_name' => $payment['brand'],
                        'import_id' => $importId,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    DB::table('iqnet_transactions')->where('id', $invoice->id)->update([
                        'amount_paid' => $newPaid,
                        'status' => $this->paymentStatus($invoice->total, $newPaid),
                        'updated_at' => now(),
                    ]);
                }

                return $importId;
            });
            $saved = true;
        } finally {
            if (! $saved) {
                foreach ($storedPaths as $path) {
                    if (! Storage::disk('local')->delete($path)) {
                        Log::warning('File impor pembayaran gagal dibersihkan setelah proses impor gagal.');
                    }
                }
            }
        }

        return response()->json([
            'import' => DB::table('iqnet_payment_imports')->where('id', $importId)->first(),
        ], 201);
    }

    public function paymentImportFile(Request $request, int $import, string $format)
    {
        $this->requireSuperAdmin($request);
        $batch = DB::table('iqnet_payment_imports')->where('id', $import)->first();
        abort_unless($batch, 404);

        [$path, $name] = match ($format) {
            'excel' => [$batch->excel_path, $batch->excel_name],
            'pdf' => [$batch->pdf_path, $batch->pdf_name],
            default => [null, null],
        };
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, basename($name));
    }

    private function validatePaymentImportFiles(Request $request): array
    {
        $data = $request->validate([
            'excel' => ['nullable', 'file', 'mimes:xlsx,xls', 'max:20480'],
            'pdf' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
        ]);

        if (! $request->hasFile('excel') && ! $request->hasFile('pdf')) {
            throw ValidationException::withMessages(['files' => 'Unggah file Excel, PDF, atau keduanya.']);
        }

        return $data;
    }

    private function validateTransactionImportFiles(Request $request): array
    {
        $data = $request->validate([
            'excel' => ['nullable', 'file', 'mimes:xlsx,xls', 'max:20480'],
            'pdf' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
        ]);

        if (! $request->hasFile('excel') && ! $request->hasFile('pdf')) {
            throw ValidationException::withMessages(['files' => 'Unggah file Excel, PDF, atau keduanya.']);
        }

        return $data;
    }

    private function readProductImportRows(UploadedFile $file): array
    {
        try {
            $reader = IOFactory::createReaderForFile($file->getRealPath());
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($file->getRealPath());
        } catch (SpreadsheetReaderException) {
            throw ValidationException::withMessages(['excel' => 'File Excel tidak dapat dibaca.']);
        }

        $sheetRows = $spreadsheet->getActiveSheet()->toArray(null, false, false, false);
        $spreadsheet->disconnectWorksheets();
        if (count($sheetRows) < 2) {
            throw ValidationException::withMessages(['excel' => 'File Excel harus memiliki judul kolom dan minimal satu baris barang.']);
        }
        if (count($sheetRows) > 5001) {
            throw ValidationException::withMessages(['excel' => 'File Excel maksimal berisi 5.000 baris barang.']);
        }

        $aliases = [
            'sku' => ['sku', 'kode_sku', 'kode_barang'],
            'name' => ['nama', 'nama_barang', 'name', 'product_name'],
            'brand' => ['brand', 'merek', 'nama_brand'],
            'category' => ['kategori', 'category'],
            'purchase_price' => ['harga_beli', 'purchase_price'],
            'selling_price' => ['harga_jual', 'selling_price'],
            'minimum_stock' => ['stok_minimum', 'minimum_stock', 'stok_min'],
            'unit' => ['satuan', 'unit'],
            'stock' => ['stok', 'stock'],
        ];
        $columns = [];
        foreach (array_values($sheetRows[0]) as $index => $header) {
            $normalized = Str::slug((string) $header, '_');
            foreach ($aliases as $field => $names) {
                if (! isset($columns[$field]) && in_array($normalized, $names, true)) {
                    $columns[$field] = $index;
                }
            }
        }

        $required = array_diff(array_keys($aliases), ['brand']);
        $missing = array_diff($required, array_keys($columns));
        if ($missing) {
            throw ValidationException::withMessages([
                'excel' => 'Kolom wajib tidak ditemukan: '.implode(', ', $missing).'.',
            ]);
        }

        $rules = [
            'sku' => ['required', 'string', 'max:80'],
            'name' => ['required', 'string', 'max:180'],
            'brand' => ['nullable', 'string', 'max:120'],
            'category' => ['required', 'string', 'max:100'],
            'purchase_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            'minimum_stock' => ['required', 'integer', 'min:0'],
            'unit' => ['required', 'string', 'max:30'],
            'stock' => ['required', 'integer', 'min:0'],
        ];
        $rows = [];
        $errors = [];
        $seenSkus = [];
        foreach (array_slice($sheetRows, 1, null, true) as $index => $cells) {
            if (! array_filter($cells, fn ($value) => $value !== null && trim((string) $value) !== '')) {
                continue;
            }

            $row = [];
            foreach ($aliases as $field => $_) {
                $row[$field] = isset($columns[$field]) ? ($cells[$columns[$field]] ?? null) : null;
            }
            foreach (['sku', 'name', 'brand', 'category', 'unit'] as $field) {
                $row[$field] = trim((string) ($row[$field] ?? ''));
            }
            if ($row['brand'] === '') {
                $row['brand'] = null;
            }

            $rowNumber = $index + 1;
            $validator = Validator::make($row, $rules);
            if ($validator->fails()) {
                $errors[] = 'Baris '.$rowNumber.': '.implode(' ', $validator->errors()->all());
                continue;
            }

            $normalizedSku = strtolower($row['sku']);
            if (isset($seenSkus[$normalizedSku])) {
                $errors[] = 'SKU duplikat pada baris '.$rowNumber.': '.$row['sku'].'.';
                continue;
            }
            $seenSkus[$normalizedSku] = true;
            $rows[] = $row;
        }

        if ($errors) {
            throw ValidationException::withMessages(['excel' => $errors]);
        }
        if (! $rows) {
            throw ValidationException::withMessages(['excel' => 'Tidak ada baris barang valid untuk diimpor.']);
        }

        return $rows;
    }

    public function saveBrand(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);
        $data = $request->validate([
            'id' => ['nullable', 'integer', 'exists:iqnet_brands,id'],
            'name' => ['required', 'string', 'max:120', 'unique:iqnet_brands,name,'.($request->id ?? 'NULL')],
        ]);
        if (! empty($data['id'])) {
            DB::table('iqnet_brands')->where('id', $data['id'])->update(['name' => $data['name'], 'updated_at' => now()]);
        } else {
            DB::table('iqnet_brands')->insert(['name' => $data['name'], 'created_at' => now(), 'updated_at' => now()]);
        }

        return response()->json(['brands' => DB::table('iqnet_brands')->orderBy('name')->get()]);
    }

    public function deleteBrand(Request $request, int $brand): JsonResponse
    {
        $this->requireSuperAdmin($request);
        DB::table('iqnet_brands')->where('id', $brand)->delete();

        return response()->json(['brands' => DB::table('iqnet_brands')->orderBy('name')->get()]);
    }

    public function createTransaction(Request $request): JsonResponse
    {
        $type = $request->input('type');
        if ($type === 'purchase') {
            $this->requireSuperAdmin($request);
        }

        $data = $request->validate([
            'type' => ['required', 'in:purchase,sale'],
            'invoice_number' => ['required', 'string', 'max:100', 'unique:iqnet_transactions,invoice_number'],
            'transaction_date' => ['required', 'date'],
            'supplier_name' => ['required_if:type,purchase', 'nullable', 'string', 'max:180'],
            'customer_name' => ['nullable', 'string', 'max:180'],
            'payment_method' => ['required_if:type,sale', 'nullable', 'in:Tunai,Transfer,QRIS,Debit,Kredit'],
            'amount_paid' => ['required_if:type,purchase', 'nullable', 'numeric', 'min:0'],
            'amount_received' => ['required_if:type,sale', 'nullable', 'numeric', 'min:0'],
            'payment_date' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:iqnet_products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
        ]);

        $transaction = DB::transaction(function () use ($data, $request) {
            $items = [];
            $total = 0;
            foreach ($data['items'] as $line) {
                $product = DB::table('iqnet_products')->where('id', $line['product_id'])->lockForUpdate()->first();
                if (! $product || ! $product->active) {
                    throw ValidationException::withMessages(['items' => 'Barang tidak aktif atau tidak ditemukan.']);
                }
                if ($data['type'] === 'sale' && $product->stock < $line['quantity']) {
                    throw ValidationException::withMessages(['items' => "Stok {$product->name} tidak mencukupi. Tersedia {$product->stock} {$product->unit}"]);
                }
                $price = $data['type'] === 'sale' ? (float) $product->selling_price : (float) ($line['unit_price'] ?? $product->purchase_price);
                $subtotal = $price * (int) $line['quantity'];
                $total += $subtotal;
                $items[] = ['product' => $product, 'quantity' => (int) $line['quantity'], 'price' => $price, 'subtotal' => $subtotal];
            }

            if ($data['type'] === 'purchase' && $data['amount_paid'] > $total) {
                throw ValidationException::withMessages(['amount_paid' => 'Jumlah dibayar tidak boleh melebihi total pembelian.']);
            }
            $cashReceived = $data['type'] === 'sale' ? (float) $data['amount_received'] : null;
            if ($data['type'] === 'sale' && $cashReceived < $total) {
                throw ValidationException::withMessages(['amount_received' => 'Penjualan harus dibayar lunas; jumlah diterima tidak boleh kurang dari total.']);
            }
            if ($data['type'] === 'sale' && $data['payment_method'] !== 'Tunai' && $cashReceived > $total) {
                throw ValidationException::withMessages(['amount_received' => 'Pembayaran non-tunai harus sama dengan total transaksi.']);
            }

            $supplierId = null;
            if ($data['type'] === 'purchase') {
                $supplierId = DB::table('iqnet_suppliers')->where('name', $data['supplier_name'])->value('id');
                if (! $supplierId) {
                    $supplierId = DB::table('iqnet_suppliers')->insertGetId([
                        'name' => $data['supplier_name'], 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
            $paid = $data['type'] === 'sale' ? $total : (float) $data['amount_paid'];
            $change = $data['type'] === 'sale' && $data['payment_method'] === 'Tunai'
                ? $cashReceived - $total
                : 0;
            $status = $this->paymentStatus($total, $paid);
            $transactionId = DB::table('iqnet_transactions')->insertGetId([
                'type' => $data['type'], 'invoice_number' => $data['invoice_number'],
                'transaction_date' => $data['transaction_date'], 'supplier_id' => $supplierId,
                'customer_name' => $data['customer_name'] ?? null,
                'payment_method' => $data['payment_method'] ?? null, 'total' => $total,
                'amount_paid' => $paid, 'cash_received' => $cashReceived, 'change_amount' => $change,
                'status' => $status, 'cancelled' => false,
                'user_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);

            foreach ($items as $line) {
                DB::table('iqnet_transaction_items')->insert([
                    'transaction_id' => $transactionId, 'product_id' => $line['product']->id,
                    'product_name' => $line['product']->name,
                    'brand_name' => DB::table('iqnet_brands')->where('id', $line['product']->brand_id)->value('name'),
                    'quantity' => $line['quantity'], 'unit_price' => $line['price'], 'subtotal' => $line['subtotal'],
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->recordMovement(
                    $line['product'], $data['type'] === 'purchase' ? $line['quantity'] : -$line['quantity'],
                    $data['type'] === 'purchase' ? 'Pembelian' : 'Penjualan',
                    $request->user()->id, $transactionId, $data['invoice_number'],
                );
                if ($data['type'] === 'purchase') {
                    DB::table('iqnet_products')->where('id', $line['product']->id)->update([
                        'purchase_price' => $line['price'], 'updated_at' => now(),
                    ]);
                }
            }
            if ($paid > 0) {
                DB::table('iqnet_payments')->insert([
                    'transaction_id' => $transactionId, 'amount' => $paid,
                    'payment_date' => $data['payment_date'] ?? $data['transaction_date'],
                    'method' => $data['payment_method'] ?? null, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return $transactionId;
        });

        return response()->json(['transaction' => $this->hydrateTransaction($this->transactionQuery()->where('iqnet_transactions.id', $transaction)->first())], 201);
    }

    public function addPayment(Request $request, int $transaction): JsonResponse
    {
        $this->requireSuperAdmin($request);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_date' => ['required', 'date'],
            'method' => ['nullable', 'in:Tunai,Transfer,QRIS,Debit,Kredit'],
        ]);
        DB::transaction(function () use ($transaction, $data, $request) {
            $record = DB::table('iqnet_transactions')->where('id', $transaction)->lockForUpdate()->first();
            abort_unless($record && ! $record->cancelled, 404);
            abort_if($record->type === 'sale', 422, 'Penjualan harus lunas saat transaksi dibuat dan tidak menerima pembayaran susulan.');
            if ($record->type === 'purchase' && $record->amount_paid + $data['amount'] > $record->total) {
                throw ValidationException::withMessages(['amount' => 'Jumlah pembayaran melebihi sisa tagihan.']);
            }
            $newPaid = (float) $record->amount_paid + (float) $data['amount'];
            DB::table('iqnet_payments')->insert([
                'transaction_id' => $transaction, 'amount' => $data['amount'],
                'payment_date' => $data['payment_date'], 'method' => $data['method'] ?? $record->payment_method,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('iqnet_transactions')->where('id', $transaction)->update([
                'amount_paid' => $newPaid, 'status' => $this->paymentStatus($record->total, $newPaid),
                'updated_at' => now(),
            ]);
        });

        return response()->json(['transaction' => $this->hydrateTransaction($this->transactionQuery()->where('iqnet_transactions.id', $transaction)->first())]);
    }

    public function cancelTransaction(Request $request, int $transaction): JsonResponse
    {
        $this->requireSuperAdmin($request);
        DB::transaction(function () use ($transaction, $request) {
            $record = DB::table('iqnet_transactions')->where('id', $transaction)->lockForUpdate()->first();
            abort_unless($record && ! $record->cancelled, 404);
            if (! $record->import_id) {
                $lines = DB::table('iqnet_transaction_items')->where('transaction_id', $transaction)->get();
                foreach ($lines as $line) {
                    $product = DB::table('iqnet_products')->where('id', $line->product_id)->lockForUpdate()->first();
                    $delta = $record->type === 'purchase' ? -$line->quantity : $line->quantity;
                    if ($product->stock + $delta < 0) {
                        throw ValidationException::withMessages([
                            'transaction' => "Pembelian tidak dapat dibatalkan karena stok {$product->name} sudah digunakan.",
                        ]);
                    }
                    $this->recordMovement($product, $delta, 'Pembatalan', $request->user()->id, $transaction, $record->invoice_number);
                }
            }
            DB::table('iqnet_transactions')->where('id', $transaction)->update([
                'cancelled' => true, 'status' => 'Dibatalkan', 'updated_at' => now(),
            ]);
        });

        return response()->json(['message' => 'Transaksi dibatalkan.']);
    }

    public function adjustStock(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:iqnet_products,id'],
            'quantity' => ['required', 'integer', 'not_in:0'],
            'note' => ['required', 'string', 'max:200'],
        ]);
        DB::transaction(function () use ($data, $request) {
            $product = DB::table('iqnet_products')->where('id', $data['product_id'])->lockForUpdate()->first();
            if ($product->stock + $data['quantity'] < 0) {
                throw ValidationException::withMessages(['quantity' => 'Stok tidak boleh menjadi negatif.']);
            }
            $this->recordMovement($product, (int) $data['quantity'], 'Penyesuaian', $request->user()->id, null, $data['note']);
        });

        return response()->json(['products' => $this->productQuery()->get()]);
    }

    public function createUser(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:180', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6'],
        ]);
        User::query()->create([
            'name' => $data['name'], 'email' => $data['email'],
            'password' => Hash::make($data['password']), 'role' => $this->roleForEmail($data['email']),
        ]);

        return response()->json(['users' => User::query()->select('id', 'name', 'email', 'role')->orderBy('name')->get()], 201);
    }

    public function deleteUser(Request $request, int $user): JsonResponse
    {
        $this->requireSuperAdmin($request);
        abort_if($request->user()->id === $user, 422, 'Akun yang sedang digunakan tidak dapat dihapus.');
        $target = User::query()->findOrFail($user);
        abort_if($target->role === 'super_admin' && User::query()->where('role', 'super_admin')->count() <= 1, 422, 'Minimal harus ada satu Super Admin.');
        if (DB::table('iqnet_transactions')->where('user_id', $user)->exists()
            || DB::table('iqnet_product_imports')->where('user_id', $user)->exists()
            || DB::table('iqnet_transaction_imports')->where('user_id', $user)->exists()
            || DB::table('iqnet_payment_imports')->where('user_id', $user)->exists()) {
            throw ValidationException::withMessages(['user' => 'Akun ini memiliki riwayat transaksi atau impor dan tidak dapat dihapus.']);
        }
        $target->delete();

        return response()->json(['users' => User::query()->select('id', 'name', 'email', 'role')->orderBy('name')->get()]);
    }

    private function productQuery()
    {
        return DB::table('iqnet_products')->leftJoin('iqnet_brands', 'iqnet_brands.id', '=', 'iqnet_products.brand_id')
            ->where('iqnet_products.active', true)
            ->select('iqnet_products.*', 'iqnet_brands.name as brand_name')
            ->orderBy('iqnet_products.name');
    }

    private function transactionQuery()
    {
        return DB::table('iqnet_transactions')
            ->leftJoin('iqnet_suppliers', 'iqnet_suppliers.id', '=', 'iqnet_transactions.supplier_id')
            ->leftJoin('iqnet_brands', 'iqnet_brands.id', '=', 'iqnet_transactions.brand_id')
            ->leftJoin('users', 'users.id', '=', 'iqnet_transactions.user_id')
            ->select('iqnet_transactions.*', 'iqnet_suppliers.name as supplier_name', 'iqnet_brands.name as brand_name', 'users.name as user_name');
    }

    private function hydrateTransaction(?object $transaction): ?object
    {
        if (! $transaction) {
            return null;
        }

        return $this->hydrateTransactions(collect([$transaction]))->first();
    }

    private function hydrateTransactions($transactions)
    {
        if ($transactions->isEmpty()) {
            return $transactions;
        }

        $transactionIds = $transactions->pluck('id');
        $items = DB::table('iqnet_transaction_items')->whereIn('transaction_id', $transactionIds)->get()
            ->groupBy('transaction_id');
        $payments = DB::table('iqnet_payments')->whereIn('transaction_id', $transactionIds)
            ->orderBy('payment_date')->get()->groupBy('transaction_id');

        return $transactions->map(function ($transaction) use ($items, $payments) {
            $transaction->total = (float) $transaction->total;
            $transaction->amount_paid = (float) $transaction->amount_paid;
            $transaction->items = $items->get($transaction->id, collect())->map(function ($item) {
                $item->quantity = (int) $item->quantity;
                $item->unit_price = (float) $item->unit_price;
                $item->subtotal = (float) $item->subtotal;

                return $item;
            });
            $transaction->payments = $payments->get($transaction->id, collect())->map(function ($payment) {
                $payment->amount = (float) $payment->amount;

                return $payment;
            });

            return $transaction;
        });
    }

    private function paymentStatus(float|string $total, float|string $paid): string
    {
        if ((float) $paid <= 0) {
            return 'Belum Lunas';
        }

        return (float) $paid >= (float) $total ? 'Lunas' : 'Dibayar Sebagian';
    }

    private function recordMovement(object $product, int $delta, string $type, int $userId, ?int $transactionId, ?string $note): void
    {
        $after = (int) $product->stock + $delta;
        DB::table('iqnet_products')->where('id', $product->id)->update(['stock' => $after, 'updated_at' => now()]);
        DB::table('iqnet_stock_movements')->insert([
            'product_id' => $product->id, 'transaction_id' => $transactionId, 'user_id' => $userId,
            'type' => $type, 'quantity' => $delta, 'stock_before' => $product->stock,
            'stock_after' => $after, 'note' => $note, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $product->stock = $after;
    }

    private function requireSuperAdmin(Request $request): void
    {
        abort_unless($this->roleForEmail($request->user()->email) === 'super_admin', 403, 'Akses ini hanya untuk Super Admin.');
    }

    private function roleForEmail(string $email): string
    {
        return strtolower($email) === config('pos.super_admin_email') ? 'super_admin' : 'admin';
    }
}
