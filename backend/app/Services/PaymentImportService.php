<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Exception as SpreadsheetReaderException;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Smalot\PdfParser\Parser as PdfParser;

class PaymentImportService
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

        $payments = $this->combineSources($sources);
        if (! $payments) {
            throw ValidationException::withMessages(['files' => 'Tidak ada pembayaran yang dapat dibaca dari file.']);
        }

        return $this->resolveInvoices($payments);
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
            throw ValidationException::withMessages(['excel' => 'File Excel harus memiliki judul kolom dan minimal satu baris pembayaran.']);
        }
        if (count($rows) > 5001) {
            throw ValidationException::withMessages(['excel' => 'File Excel maksimal berisi 5.000 baris pembayaran.']);
        }

        $aliases = [
            'brand' => ['brand', 'merek'],
            'invoice_number' => ['noinvoice', 'no_invoice', 'nomor_invoice', 'invoice_number', 'invoice'],
            'payment_date' => ['tanggal_bayar', 'tanggal_pembayaran', 'payment_date'],
            'amount' => ['jumlah', 'amount'],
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

        $missing = array_diff(array_keys($aliases), array_keys($columns));
        if ($missing) {
            throw ValidationException::withMessages([
                'excel' => 'Kolom wajib tidak ditemukan: '.implode(', ', $missing).'. Unduh template pembayaran untuk format yang benar.',
            ]);
        }

        $records = [];
        foreach (array_slice($rows, 1, null, true) as $index => $cells) {
            if (! array_filter($cells, fn ($value) => $value !== null && trim((string) $value) !== '')) {
                continue;
            }

            $record = [];
            foreach ($aliases as $field => $_) {
                $record[$field] = $cells[$columns[$field]] ?? null;
            }
            $record['payment_date'] = $this->normalizeExcelDate($record['payment_date']);
            $record['row_number'] = $index + 1;
            $records[] = $record;
        }

        return $this->validateRows($records, 'excel');
    }

    private function readPdf(UploadedFile $file): array
    {
        try {
            $text = (new PdfParser())->parseFile($file->getRealPath())->getText();
        } catch (\Exception) {
            throw ValidationException::withMessages(['pdf' => 'PDF tidak dapat dibaca. Gunakan PDF teks, bukan hasil scan, dan ikuti template pembayaran.']);
        }

        preg_match_all('/BEGIN_PAYMENT(.*?)END_PAYMENT/is', $text, $blocks);
        if (count($blocks[1]) > 1000) {
            throw ValidationException::withMessages(['pdf' => 'PDF maksimal berisi 1.000 pembayaran.']);
        }
        if (! $blocks[1]) {
            throw ValidationException::withMessages(['pdf' => 'Blok pembayaran tidak ditemukan. Pastikan PDF mengikuti template pembayaran.']);
        }

        $records = [];
        foreach ($blocks[1] as $index => $block) {
            $record = ['row_number' => $index + 1];
            foreach ([
                'brand' => 'Brand',
                'invoice_number' => 'No\\.\\s*Invoice',
                'payment_date' => 'Tanggal\\s*Bayar',
                'amount' => 'Jumlah',
            ] as $field => $label) {
                if (preg_match('/^'.$label.'\\s*:\\s*(.*?)\\s*$/im', $block, $match)) {
                    $record[$field] = trim($match[1]);
                }
            }
            $records[] = $record;
        }

        return $this->validateRows($records, 'pdf');
    }

    private function validateRows(array $records, string $source): array
    {
        $rules = [
            'brand' => ['required', 'string', 'max:120'],
            'invoice_number' => ['required', 'string', 'max:100'],
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'gt:0'],
        ];
        $payments = [];
        $errors = [];

        foreach ($records as $record) {
            $rowNumber = $record['row_number'];
            unset($record['row_number']);
            foreach (['brand', 'invoice_number', 'payment_date'] as $field) {
                $record[$field] = trim((string) ($record[$field] ?? ''));
            }

            $validator = Validator::make($record, $rules);
            if ($validator->fails()) {
                $errors[] = strtoupper($source).' baris/blok '.$rowNumber.': '.implode(' ', $validator->errors()->all());
                continue;
            }

            $payments[] = [
                'brand' => $record['brand'],
                'invoice_number' => $record['invoice_number'],
                'payment_date' => $record['payment_date'],
                'amount' => round((float) $record['amount'], 2),
            ];
        }

        if ($errors) {
            throw ValidationException::withMessages([$source => $errors]);
        }

        return $payments;
    }

    private function combineSources(array $sources): array
    {
        if (! isset($sources['excel']) || ! isset($sources['pdf'])) {
            return $sources['excel'] ?? $sources['pdf'];
        }

        $pdfPayments = $sources['pdf'];
        $matchedPdf = [];
        $payments = $sources['excel'];
        $errors = [];

        foreach ($sources['excel'] as $excelPayment) {
            foreach ($pdfPayments as $index => $pdfPayment) {
                if (isset($matchedPdf[$index]) || $this->paymentKey($excelPayment) !== $this->paymentKey($pdfPayment)) {
                    continue;
                }
                if (strtolower($excelPayment['brand']) !== strtolower($pdfPayment['brand'])) {
                    $errors[] = 'Brand untuk invoice '.$excelPayment['invoice_number'].' berbeda antara Excel dan PDF.';
                }
                $matchedPdf[$index] = true;
                break;
            }
        }

        foreach ($pdfPayments as $index => $pdfPayment) {
            if (! isset($matchedPdf[$index])) {
                $payments[] = $pdfPayment;
            }
        }

        if ($errors) {
            throw ValidationException::withMessages(['files' => $errors]);
        }

        return $payments;
    }

    private function resolveInvoices(array $payments): array
    {
        $invoiceKeys = array_values(array_unique(array_map(
            fn ($payment) => strtolower($payment['invoice_number']),
            $payments
        )));
        $invoices = DB::table('iqnet_transactions')
            ->where('type', 'purchase')
            ->where('cancelled', false)
            ->whereIn(DB::raw('LOWER(invoice_number)'), $invoiceKeys)
            ->get()
            ->keyBy(fn ($invoice) => strtolower($invoice->invoice_number));
        $pendingByInvoice = [];
        $errors = [];
        $resolved = [];

        foreach ($payments as $payment) {
            $key = strtolower($payment['invoice_number']);
            $invoice = $invoices->get($key);
            if (! $invoice) {
                $errors[] = 'Invoice pembelian '.$payment['invoice_number'].' tidak ditemukan atau sudah dibatalkan.';
                continue;
            }

            $pendingByInvoice[$key] = ($pendingByInvoice[$key] ?? 0) + $payment['amount'];
            $remaining = round((float) $invoice->total - (float) $invoice->amount_paid, 2);
            $remainingAfter = round($remaining - $pendingByInvoice[$key], 2);
            if ($remainingAfter < 0) {
                $errors[] = 'Pembayaran invoice '.$invoice->invoice_number.' melebihi sisa tagihan.';
                continue;
            }

            $resolved[] = [
                ...$payment,
                'transaction_id' => $invoice->id,
                'payment_method' => $invoice->payment_method,
                'remaining_before' => round($remaining - ($pendingByInvoice[$key] - $payment['amount']), 2),
                'remaining_after' => $remainingAfter,
            ];
        }

        if ($errors) {
            throw ValidationException::withMessages(['payments' => $errors]);
        }

        return $resolved;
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

    private function paymentKey(array $payment): string
    {
        return json_encode([
            strtolower($payment['invoice_number']),
            $payment['payment_date'],
            round((float) $payment['amount'], 2),
        ], JSON_THROW_ON_ERROR);
    }
}