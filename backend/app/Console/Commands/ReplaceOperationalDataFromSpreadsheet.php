<?php

namespace App\Console\Commands;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Console\Command;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Exception as SpreadsheetReaderException;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

class ReplaceOperationalDataFromSpreadsheet extends Command
{
    protected $signature = 'pos:replace-operational-data
        {file : Path to the Excel workbook}
        {--confirm : Replace all POS operational data while retaining user accounts}
        {--dry-run : Validate the workbook and print its summary without changing data}';

    protected $description = 'Replace POS operational data with summary sales from an Excel workbook';

    private const MAX_ROWS = 100000;

    private const READ_CHUNK_SIZE = 10000;

    public function handle(): int
    {
        if (! $this->option('confirm') && ! $this->option('dry-run')) {
            $this->error('This operation replaces POS operational data. Re-run with --confirm after reviewing the scope.');

            return self::FAILURE;
        }

        $file = realpath($this->argument('file'));
        if (! $file || ! is_file($file)) {
            $this->error('File Excel tidak ditemukan.');

            return self::FAILURE;
        }

        ini_set('memory_limit', '512M');

        try {
            $validation = $this->validateWorkbook($file);
        } catch (SpreadsheetReaderException $exception) {
            $this->error('File Excel tidak dapat dibaca: '.$exception->getMessage());

            return self::FAILURE;
        }

        if ($validation['errors']) {
            foreach (array_slice($validation['errors'], 0, 10) as $error) {
                $this->error($error);
            }
            if (count($validation['errors']) > 10) {
                $this->error('Dan '.(count($validation['errors']) - 10).' kesalahan lainnya.');
            }
            $this->removeTemporaryFile($validation['temporary_path']);

            return self::FAILURE;
        }

        $this->info(sprintf(
            '%s transaksi valid | %d brand | total %s | tanggal %s s.d. %s',
            number_format($validation['transactions_count']),
            count($validation['brands']),
            number_format($validation['total'], 2, ',', '.'),
            $validation['date_min'],
            $validation['date_max'],
        ));

        if ($this->option('dry-run')) {
            $this->removeTemporaryFile($validation['temporary_path']);
            $this->info('Dry run selesai. Tidak ada data yang diubah.');

            return self::SUCCESS;
        }

        $superAdmin = DB::table('users')
            ->whereRaw('LOWER(email) = ?', [config('pos.super_admin_email')])
            ->first(['id']);
        if (! $superAdmin) {
            $this->removeTemporaryFile($validation['temporary_path']);
            $this->error('Akun Super Admin yang dikonfigurasi tidak ditemukan; data tidak diubah.');

            return self::FAILURE;
        }

        $storedName = 'history-'.Str::uuid().'.'.strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $storedPath = Storage::disk('local')->putFileAs(
            'transaction-imports',
            new File($file),
            $storedName,
        );
        if (! $storedPath) {
            $this->removeTemporaryFile($validation['temporary_path']);
            $this->error('File sumber tidak dapat disimpan ke arsip impor.');

            return self::FAILURE;
        }

        try {
            $oldFiles = DB::transaction(function () use ($file, $storedPath, $validation, $superAdmin) {
                $oldFiles = $this->collectOldFiles($storedPath);

                DB::table('iqnet_payments')->delete();
                DB::table('iqnet_transaction_items')->delete();
                DB::table('iqnet_stock_movements')->delete();
                DB::table('iqnet_transactions')->delete();
                DB::table('iqnet_product_imports')->delete();
                DB::table('iqnet_payment_imports')->delete();
                DB::table('iqnet_transaction_imports')->delete();
                DB::table('iqnet_products')->delete();
                DB::table('iqnet_suppliers')->delete();
                DB::table('iqnet_brands')->delete();

                $now = now();
                foreach (array_chunk(array_values($validation['brands']), 500) as $brandBatch) {
                    DB::table('iqnet_brands')->insert(array_map(
                        fn (string $name) => ['name' => $name, 'created_at' => $now, 'updated_at' => $now],
                        $brandBatch,
                    ));
                }

                $brandIds = [];
                foreach (DB::table('iqnet_brands')->get(['id', 'name']) as $brand) {
                    $brandIds[mb_strtolower($brand->name)] = $brand->id;
                }

                $importId = DB::table('iqnet_transaction_imports')->insertGetId([
                    'excel_path' => $storedPath,
                    'excel_name' => basename($file),
                    'pdf_path' => null,
                    'pdf_name' => null,
                    'transactions_count' => $validation['transactions_count'],
                    'user_id' => $superAdmin->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->insertTransactions(
                    $validation['temporary_path'],
                    $brandIds,
                    $importId,
                    (int) $superAdmin->id,
                );

                return $oldFiles;
            });
        } catch (Throwable $exception) {
            if (! Storage::disk('local')->delete($storedPath)) {
                $this->warn('File arsip impor gagal dibersihkan setelah proses dibatalkan.');
            }
            $this->removeTemporaryFile($validation['temporary_path']);

            throw $exception;
        }

        foreach ($oldFiles['local'] as $path) {
            if (! Storage::disk('local')->delete($path)) {
                $this->warn('File arsip lama gagal dihapus: '.$path);
            }
        }
        foreach ($oldFiles['public'] as $path) {
            if (! Storage::disk('public')->delete($path)) {
                $this->warn('File gambar produk lama gagal dihapus: '.$path);
            }
        }
        $this->removeTemporaryFile($validation['temporary_path']);

        $this->info('Data operasional lama telah diganti. Akun pengguna tetap dipertahankan; stok dan rincian barang tidak diimpor.');

        return self::SUCCESS;
    }

    private function validateWorkbook(string $file): array
    {
        $reader = IOFactory::createReaderForFile($file);
        $reader->setReadDataOnly(true);
        $sheets = $reader->listWorksheetInfo($file);
        $sheetInfo = $sheets[0] ?? null;

        if (! $sheetInfo || $sheetInfo['totalRows'] < 2 || $sheetInfo['totalRows'] > self::MAX_ROWS + 1
            || $sheetInfo['totalColumns'] < 4) {
            return [
                'errors' => ['Excel harus memiliki judul kolom dan maksimal '.number_format(self::MAX_ROWS).' baris transaksi pada empat kolom pertama.'],
                'temporary_path' => '',
            ];
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'pos-history-');
        if ($temporaryPath === false) {
            throw new \RuntimeException('Temporary file for workbook validation could not be created.');
        }
        $output = fopen($temporaryPath, 'wb');
        if ($output === false) {
            throw new \RuntimeException('Temporary file for workbook validation could not be opened.');
        }

        $errors = [];
        $brands = [];
        $seenInvoices = [];
        $transactionsCount = 0;
        $total = 0.0;
        $dateMin = null;
        $dateMax = null;
        $worksheetName = $sheetInfo['worksheetName'];

        try {
            for ($start = 1; $start <= $sheetInfo['totalRows']; $start += self::READ_CHUNK_SIZE) {
                $end = min($start + self::READ_CHUNK_SIZE - 1, $sheetInfo['totalRows']);
                $reader->setReadFilter(new class($start, $end) implements IReadFilter
                {
                    public function __construct(private int $start, private int $end) {}

                    public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                    {
                        return $row >= $this->start && $row <= $this->end
                            && in_array($columnAddress, ['A', 'B', 'C', 'D'], true);
                    }
                });

                $spreadsheet = $reader->load($file);
                $sheet = $spreadsheet->getSheetByName($worksheetName);
                if (! $sheet) {
                    $spreadsheet->disconnectWorksheets();
                    throw new \RuntimeException('The first worksheet disappeared while reading the workbook.');
                }

                $rows = $sheet->rangeToArray('A'.$start.':D'.$end, null, true, false);
                if ($start === 1) {
                    $headers = array_map(
                        fn ($value) => Str::slug(str_replace('.', ' ', trim((string) $value)), '_'),
                        array_slice($rows[0] ?? [], 0, 4),
                    );
                    if ($headers !== ['brand', 'no_invoice', 'tanggal_bayar', 'jumlah']) {
                        $errors[] = 'Kolom Excel harus berurutan: Brand, No.Invoice, Tanggal Bayar, Jumlah.';
                    }
                }

                foreach ($rows as $offset => $cells) {
                    $rowNumber = $start + $offset;
                    if ($rowNumber === 1 || ! array_filter($cells, fn ($value) => $value !== null && trim((string) $value) !== '')) {
                        continue;
                    }

                    $brand = trim((string) ($cells[0] ?? ''));
                    $invoice = trim((string) ($cells[1] ?? ''));
                    $amount = $cells[3] ?? null;

                    if ($brand === '' || mb_strlen($brand) > 180) {
                        $errors[] = 'Baris '.$rowNumber.': Brand wajib diisi dan maksimal 180 karakter.';

                        continue;
                    }
                    if ($invoice === '' || mb_strlen($invoice) > 100) {
                        $errors[] = 'Baris '.$rowNumber.': No.Invoice wajib diisi dan maksimal 100 karakter.';

                        continue;
                    }
                    $invoiceKey = mb_strtolower($invoice);
                    if (isset($seenInvoices[$invoiceKey])) {
                        $errors[] = 'Baris '.$rowNumber.': No.Invoice '.$invoice.' duplikat (pertama pada baris '.$seenInvoices[$invoiceKey].').';

                        continue;
                    }
                    if (! is_numeric($amount) || ! is_finite((float) $amount) || (float) $amount <= 0
                        || (float) $amount > 999999999999.99) {
                        $errors[] = 'Baris '.$rowNumber.': Jumlah harus angka positif yang sesuai batas penyimpanan.';

                        continue;
                    }

                    try {
                        $date = $this->normalizeDate($cells[2] ?? null);
                    } catch (\InvalidArgumentException $exception) {
                        $errors[] = 'Baris '.$rowNumber.': '.$exception->getMessage();

                        continue;
                    }

                    $seenInvoices[$invoiceKey] = $rowNumber;
                    $brandKey = mb_strtolower($brand);
                    $brands[$brandKey] = $brands[$brandKey] ?? $brand;
                    $amount = round((float) $amount, 2);
                    $record = ['brand' => $brand, 'invoice' => $invoice, 'date' => $date, 'amount' => $amount];
                    if (fwrite($output, json_encode($record, JSON_THROW_ON_ERROR).PHP_EOL) === false) {
                        throw new \RuntimeException('Validated workbook records could not be written to the temporary file.');
                    }

                    $transactionsCount++;
                    $total += $amount;
                    $dateMin = $dateMin === null || $date < $dateMin ? $date : $dateMin;
                    $dateMax = $dateMax === null || $date > $dateMax ? $date : $dateMax;
                }

                $spreadsheet->disconnectWorksheets();
                unset($rows, $sheet, $spreadsheet);
                gc_collect_cycles();
            }
        } catch (Throwable $exception) {
            fclose($output);
            $this->removeTemporaryFile($temporaryPath);
            throw $exception;
        }

        fclose($output);
        if ($transactionsCount === 0) {
            $errors[] = 'Workbook tidak berisi transaksi yang dapat diimpor.';
        }
        if ($errors) {
            $this->removeTemporaryFile($temporaryPath);
        }

        return [
            'errors' => $errors,
            'temporary_path' => $errors ? '' : $temporaryPath,
            'brands' => $brands,
            'transactions_count' => $transactionsCount,
            'total' => $total,
            'date_min' => $dateMin ?? '—',
            'date_max' => $dateMax ?? '—',
        ];
    }

    private function normalizeDate(mixed $value): string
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
            throw new \InvalidArgumentException('Tanggal Bayar bukan tanggal Excel atau YYYY-MM-DD yang valid.');
        }

        return $date->format('Y-m-d');
    }

    private function insertTransactions(string $temporaryPath, array $brandIds, int $importId, int $userId): void
    {
        $input = fopen($temporaryPath, 'rb');
        if ($input === false) {
            throw new \RuntimeException('Validated records could not be reopened for import.');
        }

        $transactions = [];
        $payments = [];
        $now = now();

        try {
            while (($line = fgets($input)) !== false) {
                $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $brandKey = mb_strtolower($record['brand']);
                if (! isset($brandIds[$brandKey])) {
                    throw new \RuntimeException('Validated brand '.$record['brand'].' was not saved.');
                }

                $transactions[] = [
                    'type' => 'sale',
                    'invoice_number' => $record['invoice'],
                    'transaction_date' => $record['date'],
                    'supplier_id' => null,
                    'customer_name' => null,
                    'payment_method' => null,
                    'total' => $record['amount'],
                    'amount_paid' => $record['amount'],
                    'cash_received' => $record['amount'],
                    'change_amount' => 0,
                    'status' => 'Lunas',
                    'cancelled' => false,
                    'user_id' => $userId,
                    'import_id' => $importId,
                    'brand_id' => $brandIds[$brandKey],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $payments[] = [
                    'invoice_number' => $record['invoice'],
                    'amount' => $record['amount'],
                    'payment_date' => $record['date'],
                    'method' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                if (count($transactions) === 500) {
                    $this->insertBatch($transactions, $payments);
                    $transactions = [];
                    $payments = [];
                }
            }

            if ($transactions) {
                $this->insertBatch($transactions, $payments);
            }
        } finally {
            fclose($input);
        }
    }

    private function insertBatch(array $transactions, array $payments): void
    {
        DB::table('iqnet_transactions')->insert($transactions);
        $invoiceNumbers = array_column($transactions, 'invoice_number');
        $transactionIds = DB::table('iqnet_transactions')
            ->whereIn('invoice_number', $invoiceNumbers)
            ->pluck('id', 'invoice_number');

        $paymentRows = [];
        foreach ($payments as $payment) {
            $transactionId = $transactionIds->get($payment['invoice_number']);
            if (! $transactionId) {
                throw new \RuntimeException('Imported transaction '.$payment['invoice_number'].' could not be resolved.');
            }

            unset($payment['invoice_number']);
            $paymentRows[] = [
                ...$payment,
                'transaction_id' => $transactionId,
            ];
        }

        DB::table('iqnet_payments')->insert($paymentRows);
    }

    private function collectOldFiles(string $storedPath): array
    {
        $local = [];
        foreach ([
            ['iqnet_product_imports', ['excel_path', 'pdf_path']],
            ['iqnet_transaction_imports', ['excel_path', 'pdf_path']],
            ['iqnet_payment_imports', ['excel_path', 'pdf_path']],
        ] as [$table, $columns]) {
            foreach ($columns as $column) {
                $local = [
                    ...$local,
                    ...DB::table($table)->whereNotNull($column)->pluck($column)->all(),
                ];
            }
        }
        foreach (['product-imports', 'transaction-imports', 'payment-imports'] as $directory) {
            $local = [...$local, ...Storage::disk('local')->files($directory)];
        }

        return [
            'local' => array_values(array_diff(array_unique(array_filter($local)), [$storedPath])),
            'public' => array_values(array_unique([
                ...array_filter(DB::table('iqnet_products')->whereNotNull('image_path')->pluck('image_path')->all()),
                ...Storage::disk('public')->files('products'),
            ])),
        ];
    }

    private function removeTemporaryFile(string $path): void
    {
        if ($path !== '' && is_file($path) && ! unlink($path)) {
            $this->warn('Temporary file could not be removed: '.$path);
        }
    }
}
