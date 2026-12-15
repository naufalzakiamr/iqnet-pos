<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Exception as SpreadsheetReaderException;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Smalot\PdfParser\Parser as PdfParser;
use Illuminate\Support\Str;

class TransactionImportService
{
    public function preview(?UploadedFile $excel, ?UploadedFile $pdf): array
    {
        if (! $excel && ! $pdf) {
            throw ValidationException::withMessages(['files' => 'Unggah file Excel, PDF, atau keduanya.']);
        }

        $sources = [];
        if ($excel) {
            $sources['excel'] = $this->readExcel($excel);
        }
        if ($pdf) {
            $sources['pdf'] = $this->readPdf($pdf);
        }

        $transactions = $this->combineSources($sources);
        if (! $transactions) {
            throw ValidationException::withMessages(['files' => 'Tidak ada transaksi yang dapat dibaca dari file.']);
        }

        return $this->resolveProductsAndValidate($transactions);
    }

    private function readExcel(UploadedFile $file): array
    {
        try {
            $reader = IOFactory::createReaderForFile($file->getRealPath());
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($file->getRealPath());
        } catch (SpreadsheetReaderException) {
            throw ValidationException::withMessages(['excel' => 'File Excel tidak dapat dibaca.']);
        }

        $rows = $spreadsheet->getActiveSheet()->toArray(null, false, false, false);
        $spreadsheet->disconnectWorksheets();
        if (count($rows) < 2) {
            throw ValidationException::withMessages(['excel' => 'File Excel harus memiliki judul kolom dan minimal satu baris barang.']);
        }
        if (count($rows) > 5001) {
            throw ValidationException::withMessages(['excel' => 'File Excel maksimal berisi 5.000 baris barang.']);
        }

        $aliases = [
            'invoice_number' => ['no_invoice', 'nomor_invoice', 'invoice_number', 'invoice'],
            'transaction_date' => ['tanggal', 'tanggal_transaksi', 'transaction_date'],
            'customer_name' => ['nama_pelanggan', 'pelanggan', 'customer_name'],
            'payment_method' => ['metode_pembayaran', 'payment_method'],
            'amount_received' => ['uang_diterima', 'jumlah_diterima', 'amount_received'],
            'sku' => ['sku', 'kode_sku', 'kode_barang'],
            'quantity' => ['jumlah', 'qty', 'quantity'],
            'unit_price' => ['harga_satuan', 'unit_price'],
        ];
        $columns = [];
        foreach (array_values($rows[0]) as $index => $header) {
            $normalized = Str::slug((string) $header, '_');
            foreach ($aliases as $field => $names) {
                if (! isset($columns[$field]) && in_array($normalized, $names, true)) {
                    $columns[$field] = $index;
                }
            }
        }

        $required = array_diff(array_keys($aliases), ['customer_name']);
        $missing = array_diff($required, array_keys($columns));
        if ($missing) {
            throw ValidationException::withMessages([
                'excel' => 'Kolom wajib tidak ditemukan: '.implode(', ', $missing).'. Unduh template transaksi untuk format yang benar.',
            ]);
        }

        $records = [];
        $errors = [];
        foreach (array_slice($rows, 1, null, true) as $index => $cells) {
            if (! array_filter($cells, fn ($value) => $value !== null && trim((string) $value) !== '')) {
                continue;
            }

            $record = [];
            foreach ($aliases as $field => $_) {
                $record[$field] = isset($columns[$field]) ? ($cells[$columns[$field]] ?? null) : null;
            }
            $record['transaction_date'] = $this->normalizeExcelDate($record['transaction_date']);
            $record['row_number'] = $index + 1;
            $records[] = $record;
        }

        return $this->groupRows($records, 'excel', $errors);
    }

    private function readPdf(UploadedFile $file): array
    {
        try {
            $text = (new PdfParser())->parseFile($file->getRealPath())->getText();
        } catch (\Exception) {
            throw ValidationException::withMessages(['pdf' => 'PDF tidak dapat dibaca. Gunakan PDF teks, bukan hasil scan, dan ikuti template transaksi.']);
        }

        preg_match_all('/BEGIN_INVOICE(.*?)END_INVOICE/is', $text, $blocks);
        if (count($blocks[1]) > 1000) {
            throw ValidationException::withMessages(['pdf' => 'PDF maksimal berisi 1.000 transaksi.']);
        }
        if (! $blocks[1]) {
            throw ValidationException::withMessages(['pdf' => 'Blok transaksi tidak ditemukan. Pastikan PDF mengikuti template transaksi.']);
        }

        $records = [];
        $errors = [];
        foreach ($blocks[1] as $index => $block) {
            $fields = [];
            foreach ([
                'invoice_number' => 'No\\. Invoice',
                'transaction_date' => 'Tanggal',
                'customer_name' => 'Nama Pelanggan',
                'payment_method' => 'Metode Pembayaran',
                'amount_received' => 'Uang Diterima',
            ] as $field => $label) {
                if (preg_match('/^'.$label.'\\s*:\\s*(.*?)\\s*$/im', $block, $match)) {
                    $fields[$field] = trim($match[1]);
                }
            }

            preg_match_all('/^Item\\s*:\\s*([^|\\r\\n]+)\\s*\\|\\s*(\\d+)\\s*\\|\\s*([0-9]+(?:\\.[0-9]{1,2})?)\\s*$/im', $block, $items, PREG_SET_ORDER);
            if (! $items) {
                $errors[] = 'Blok PDF '.($index + 1).': format item tidak valid.';
                continue;
            }

            foreach ($items as $item) {
                $records[] = [
                    ...$fields,
                    'sku' => trim($item[1]),
                    'quantity' => $item[2],
                    'unit_price' => $item[3],
                    'row_number' => $index + 1,
                ];
            }
        }

        return $this->groupRows($records, 'pdf', $errors);
    }

    private function groupRows(array $records, string $source, array $errors): array
    {
        $rules = [
            'invoice_number' => ['required', 'string', 'max:100'],
            'transaction_date' => ['required', 'date_format:Y-m-d'],
            'customer_name' => ['nullable', 'string', 'max:180'],
            'payment_method' => ['required', 'in:Tunai,Transfer,QRIS,Debit,Kredit'],
            'amount_received' => ['required', 'numeric', 'min:0'],
            'sku' => ['required', 'string', 'max:80'],
            'quantity' => ['required', 'integer', 'min:1'],
            'unit_price' => ['required', 'numeric', 'min:0'],
        ];
        $transactions = [];

        foreach ($records as $record) {
            $rowNumber = $record['row_number'];
            unset($record['row_number']);
            $record['invoice_number'] = trim((string) ($record['invoice_number'] ?? ''));
            $record['transaction_date'] = trim((string) ($record['transaction_date'] ?? ''));
            $record['customer_name'] = trim((string) ($record['customer_name'] ?? ''));
            $record['payment_method'] = trim((string) ($record['payment_method'] ?? ''));
            $record['sku'] = trim((string) ($record['sku'] ?? ''));
            $validator = Validator::make($record, $rules);
            if ($validator->fails()) {
                $errors[] = strtoupper($source).' baris/blok '.$rowNumber.': '.implode(' ', $validator->errors()->all());
                continue;
            }

            $key = strtolower($record['invoice_number']);
            $header = [
                'invoice_number' => $record['invoice_number'],
                'transaction_date' => $record['transaction_date'],
                'customer_name' => $record['customer_name'] !== '' ? $record['customer_name'] : null,
                'payment_method' => $record['payment_method'],
                'amount_received' => round((float) $record['amount_received'], 2),
            ];
            $item = [
                'sku' => $record['sku'],
                'quantity' => (int) $record['quantity'],
                'unit_price' => round((float) $record['unit_price'], 2),
            ];

            if (! isset($transactions[$key])) {
                $transactions[$key] = [...$header, 'items' => []];
            } elseif ($this->headerSignature($transactions[$key]) !== $this->headerSignature($header)) {
                $errors[] = strtoupper($source).' invoice '.$record['invoice_number'].': informasi header berbeda antarbaris.';
                continue;
            }
            $transactions[$key]['items'][] = $item;
        }

        if ($errors) {
            throw ValidationException::withMessages([$source => $errors]);
        }

        return array_values($transactions);
    }

    private function combineSources(array $sources): array
    {
        $combined = [];
        $errors = [];
        foreach ($sources as $source => $transactions) {
            foreach ($transactions as $transaction) {
                $key = strtolower($transaction['invoice_number']);
                if (! isset($combined[$key])) {
                    $combined[$key] = $transaction;
                    continue;
                }

                if ($this->transactionSignature($combined[$key]) !== $this->transactionSignature($transaction)) {
                    $errors[] = 'Invoice '.$transaction['invoice_number'].' memiliki data berbeda antara Excel dan PDF.';
                }
            }
        }

        if ($errors) {
            throw ValidationException::withMessages(['files' => $errors]);
        }

        return array_values($combined);
    }

    private function resolveProductsAndValidate(array $transactions): array
    {
        $products = DB::table('iqnet_products')
            ->leftJoin('iqnet_brands', 'iqnet_brands.id', '=', 'iqnet_products.brand_id')
            ->select('iqnet_products.id', 'iqnet_products.sku', 'iqnet_products.name', 'iqnet_products.brand_id', 'iqnet_brands.name as brand_name')
            ->get()
            ->keyBy(fn ($product) => strtolower($product->sku));
        $invoiceKeys = array_map(fn ($transaction) => strtolower($transaction['invoice_number']), $transactions);
        $existingInvoices = DB::table('iqnet_transactions')
            ->whereIn(DB::raw('LOWER(invoice_number)'), $invoiceKeys)
            ->pluck('invoice_number')->map(fn ($invoice) => strtolower($invoice))->all();
        $errors = [];

        foreach ($transactions as &$transaction) {
            if (in_array(strtolower($transaction['invoice_number']), $existingInvoices, true)) {
                $errors[] = 'Invoice '.$transaction['invoice_number'].' sudah tercatat.';
            }

            $transaction['total'] = 0;
            foreach ($transaction['items'] as &$item) {
                $product = $products->get(strtolower($item['sku']));
                if (! $product) {
                    $errors[] = 'Invoice '.$transaction['invoice_number'].': SKU '.$item['sku'].' tidak ditemukan.';
                    continue;
                }
                $item['product_id'] = $product->id;
                $item['product_name'] = $product->name;
                $item['brand_name'] = $product->brand_name;
                $item['subtotal'] = round($item['quantity'] * $item['unit_price'], 2);
                $transaction['total'] += $item['subtotal'];
            }
            unset($item);
            $transaction['total'] = round($transaction['total'], 2);

            if ($transaction['amount_received'] < $transaction['total']) {
                $errors[] = 'Invoice '.$transaction['invoice_number'].': uang diterima kurang dari total.';
            }
            if ($transaction['payment_method'] !== 'Tunai'
                && $transaction['amount_received'] !== $transaction['total']) {
                $errors[] = 'Invoice '.$transaction['invoice_number'].': pembayaran non-tunai harus sama dengan total.';
            }
            $transaction['change_amount'] = $transaction['payment_method'] === 'Tunai'
                ? round($transaction['amount_received'] - $transaction['total'], 2)
                : 0;
        }
        unset($transaction);

        if ($errors) {
            throw ValidationException::withMessages(['transactions' => $errors]);
        }

        return $transactions;
    }

    private function normalizeExcelDate(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_numeric($value) && (float) $value > 20000 && (float) $value < 80000) {
            return ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d');
        }

        return trim((string) $value);
    }

    private function headerSignature(array $transaction): string
    {
        return json_encode([
            $transaction['transaction_date'],
            $transaction['customer_name'],
            $transaction['payment_method'],
            round((float) $transaction['amount_received'], 2),
        ], JSON_THROW_ON_ERROR);
    }

    private function transactionSignature(array $transaction): string
    {
        $items = $transaction['items'];
        usort($items, fn ($left, $right) => [$left['sku'], $left['quantity'], $left['unit_price']]
            <=> [$right['sku'], $right['quantity'], $right['unit_price']]);

        return json_encode([
            $this->headerSignature($transaction),
            $items,
        ], JSON_THROW_ON_ERROR);
    }
}
