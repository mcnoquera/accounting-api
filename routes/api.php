<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AuditController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BooksController;
use App\Http\Controllers\Api\V1\CompanyController;
use App\Http\Controllers\Api\V1\ContactController;
use App\Http\Controllers\Api\V1\ExportController;
use App\Http\Controllers\Api\V1\FiscalYearController;
use App\Http\Controllers\Api\V1\ImportController;
use App\Http\Controllers\Api\V1\JournalEntryController;
use App\Http\Controllers\Api\V1\OpeningBalanceController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PeriodController;
use App\Http\Controllers\Api\V1\PurchaseBillController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\SalesInvoiceController;
use App\Http\Controllers\Api\V1\TaxCodeController;
use App\Http\Controllers\Api\V1\TransferController;
use App\Http\Controllers\Api\V1\UserController;
use App\Services\BooksOfAccountsService;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('auth/me', [AuthController::class, 'me']);

        Route::get('dashboard', [ReportController::class, 'dashboard']);

        Route::get('company', [CompanyController::class, 'show']);
        Route::put('company', [CompanyController::class, 'update']);

        Route::apiResource('users', UserController::class)->except(['destroy']);
        Route::post('users/{user}/unlock', [UserController::class, 'unlock']);

        Route::post('accounts/load-defaults', [AccountController::class, 'loadDefaults']);
        Route::apiResource('accounts', AccountController::class);
        Route::get('accounts/{account}/ledger', [AccountController::class, 'ledger']);
        Route::get('accounts/{account}/ledger/export', [ExportController::class, 'ledger']);

        Route::apiResource('contacts', ContactController::class);
        Route::get('contacts/{contact}/ledger', [ContactController::class, 'ledger']);

        Route::apiResource('sales-invoices', SalesInvoiceController::class)->parameters(['sales-invoices' => 'salesInvoice']);
        Route::post('sales-invoices/{salesInvoice}/issue', [SalesInvoiceController::class, 'issue']);
        Route::post('sales-invoices/{salesInvoice}/void', [SalesInvoiceController::class, 'void']);
        Route::get('sales-invoices/{salesInvoice}/pdf', [SalesInvoiceController::class, 'pdf']);

        Route::apiResource('purchase-bills', PurchaseBillController::class)->parameters(['purchase-bills' => 'purchaseBill']);
        Route::post('purchase-bills/{purchaseBill}/record', [PurchaseBillController::class, 'record']);
        Route::post('purchase-bills/{purchaseBill}/void', [PurchaseBillController::class, 'void']);

        Route::post('transfers', [TransferController::class, 'store']);
        Route::apiResource('payments', PaymentController::class)->only(['index', 'show', 'store']);
        Route::post('payments/{payment}/allocate', [PaymentController::class, 'allocate']);
        Route::post('payments/{payment}/void', [PaymentController::class, 'void']);

        Route::apiResource('tax-codes', TaxCodeController::class)->only(['index', 'store', 'update'])
            ->parameters(['tax-codes' => 'taxCode']);

        Route::apiResource('journal-entries', JournalEntryController::class)
            ->parameters(['journal-entries' => 'journalEntry']);
        Route::post('journal-entries/{journalEntry}/post', [JournalEntryController::class, 'post']);
        Route::post('journal-entries/{journalEntry}/void', [JournalEntryController::class, 'void']);
        Route::post('journal-entries/{journalEntry}/reverse', [JournalEntryController::class, 'reverse']);

        Route::get('imports/{kind}/template', [ImportController::class, 'template'])->whereIn('kind', ['accounts', 'contacts']);
        Route::post('imports/{kind}/preview', [ImportController::class, 'preview'])->whereIn('kind', ['accounts', 'contacts']);
        Route::post('imports/{kind}/commit', [ImportController::class, 'commit'])->whereIn('kind', ['accounts', 'contacts']);
        Route::get('opening-balances', [OpeningBalanceController::class, 'show']);
        Route::put('opening-balances', [OpeningBalanceController::class, 'save']);

        Route::get('fiscal-years', [FiscalYearController::class, 'index']);
        Route::post('fiscal-years/{year}/close', [FiscalYearController::class, 'close'])->whereNumber('year');

        Route::get('periods', [PeriodController::class, 'index']);
        Route::post('periods/{period}/close', [PeriodController::class, 'close'])->where('period', '\d{4}-(0[1-9]|1[0-2])');
        Route::post('periods/{period}/reopen', [PeriodController::class, 'reopen'])->where('period', '\d{4}-(0[1-9]|1[0-2])');

        Route::prefix('reports')->group(function () {
            Route::get('trial-balance', [ReportController::class, 'trialBalance']);
            Route::get('balance-sheet', [ReportController::class, 'balanceSheet']);
            Route::get('income-statement', [ReportController::class, 'incomeStatement']);
            Route::get('vat-summary', [ReportController::class, 'vatSummary']);
            Route::get('aging', [ContactController::class, 'aging']);
            Route::get('withholding', [ReportController::class, 'withholding']);
            Route::get('percentage-tax', [ReportController::class, 'percentageTax']);
            Route::get('{report}/export', [ExportController::class, 'report'])
                ->whereIn('report', ['trial-balance', 'balance-sheet', 'income-statement', 'vat-summary', 'aging', 'withholding', 'withholding-payees', 'percentage-tax']);
        });

        Route::get('books/{book}', [BooksController::class, 'show'])->whereIn('book', array_keys(BooksOfAccountsService::BOOKS));
        Route::get('books/{book}/export', [BooksController::class, 'export'])->whereIn('book', array_keys(BooksOfAccountsService::BOOKS));

        Route::prefix('audit')->group(function () {
            Route::get('logs', [AuditController::class, 'logs']);
            Route::get('logs/export', [ExportController::class, 'auditLogs']);
            Route::get('exceptions', [AuditController::class, 'exceptions']);
            Route::get('findings', [AuditController::class, 'findings']);
            Route::post('findings', [AuditController::class, 'raise']);
            Route::post('findings/{finding}/resolve', [AuditController::class, 'resolve']);
        });
    });
});
