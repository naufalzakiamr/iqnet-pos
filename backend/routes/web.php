<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\PosController;

Route::get('/', function () {
    $application = public_path('app/index.html');

    if (is_file($application)) {
        return response()->file($application);
    }

    return view('welcome');
});

Route::prefix('api')->group(function () {
    Route::get('/csrf-token', fn () => response()->json(['token' => csrf_token()]));
    Route::post('/login', [PosController::class, 'login']);
    Route::middleware('auth')->group(function () {
        Route::post('/logout', [PosController::class, 'logout']);
        Route::get('/bootstrap', [PosController::class, 'bootstrap']);
        Route::get('/products/import/template', [PosController::class, 'downloadProductImportTemplate']);
        Route::post('/products/import', [PosController::class, 'importProducts']);
        Route::get('/products/imports/{import}/file/{format}', [PosController::class, 'productImportFile']);
        Route::get('/products', [PosController::class, 'products']);
        Route::get('/products/{product}/image', [PosController::class, 'productImage']);
        Route::get('/transactions/import/template/excel', [PosController::class, 'downloadTransactionImportExcelTemplate']);
        Route::get('/transactions/import/template/pdf', [PosController::class, 'downloadTransactionImportPdfTemplate']);
        Route::post('/transactions/import/preview', [PosController::class, 'previewTransactionImport']);
        Route::post('/transactions/import', [PosController::class, 'importTransactions']);
        Route::get('/transactions/imports/{import}/file/{format}', [PosController::class, 'transactionImportFile']);
        Route::get('/transactions/history', [PosController::class, 'transactionHistory']);
        Route::get('/payments/import/template/excel', [PosController::class, 'downloadPaymentImportExcelTemplate']);
        Route::get('/payments/import/template/pdf', [PosController::class, 'downloadPaymentImportPdfTemplate']);
        Route::post('/payments/import/preview', [PosController::class, 'previewPaymentImport']);
        Route::post('/payments/import', [PosController::class, 'importPayments']);
        Route::get('/payments/imports/{import}/file/{format}', [PosController::class, 'paymentImportFile']);
        Route::post('/products', [PosController::class, 'saveProduct']);
        Route::delete('/products/{product}', [PosController::class, 'deleteProduct']);
        Route::post('/brands', [PosController::class, 'saveBrand']);
        Route::delete('/brands/{brand}', [PosController::class, 'deleteBrand']);
        Route::post('/transactions', [PosController::class, 'createTransaction']);
        Route::post('/transactions/{transaction}/payments', [PosController::class, 'addPayment']);
        Route::post('/transactions/{transaction}/cancel', [PosController::class, 'cancelTransaction']);
        Route::post('/stock-adjustments', [PosController::class, 'adjustStock']);
        Route::post('/users', [PosController::class, 'createUser']);
        Route::delete('/users/{user}', [PosController::class, 'deleteUser']);
    });
});
