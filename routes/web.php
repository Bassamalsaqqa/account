<?php

use App\Http\Controllers\AssistantMemoryController;
use App\Http\Controllers\AssistantWorkspaceController;
use App\Http\Controllers\CompanyDataExportController;
use App\Http\Controllers\Diagnostics\BugReportController;
use App\Http\Controllers\ExpenseAttachmentController;
use App\Http\Controllers\PdfDocumentController;
use App\Http\Controllers\PlatformBugReportController;
use App\Http\Controllers\PlatformController;
use App\Http\Controllers\PlatformSubscriptionController;
use App\Http\Controllers\PlatformSupportController;
use App\Http\Controllers\PublicCatalogController;
use App\Http\Controllers\PublicShareController;
use App\Http\Controllers\PurchasingDocumentController;
use App\Http\Controllers\ReportCsvController;
use App\Http\Middleware\PrivateDocumentResponse;
use App\Http\Middleware\RequirePlatformBillingPassword;
use App\Livewire\Pages\Accounting\OpeningTradeBalanceEntry;
use App\Livewire\Pages\Catalog\BrandIndex;
use App\Livewire\Pages\Catalog\CategoryIndex;
use App\Livewire\Pages\Catalog\UnitIndex;
use App\Livewire\Pages\Catalog\WarehouseIndex;
use App\Livewire\Pages\Catalogs\CatalogComposer;
use App\Livewire\Pages\Customers\CustomerDetail;
use App\Livewire\Pages\Customers\CustomerForm;
use App\Livewire\Pages\Customers\CustomerIndex;
use App\Livewire\Pages\Expenses\ExpenseCategoryIndex;
use App\Livewire\Pages\Expenses\ExpenseDetail;
use App\Livewire\Pages\Expenses\ExpenseForm;
use App\Livewire\Pages\Expenses\ExpenseIndex;
use App\Livewire\Pages\Inventory\ExpiryCenter;
use App\Livewire\Pages\Inventory\InventoryOverview;
use App\Livewire\Pages\Inventory\OpeningStockForm;
use App\Livewire\Pages\Inventory\StockAdjustmentForm;
use App\Livewire\Pages\Inventory\StockMovementIndex;
use App\Livewire\Pages\Inventory\StockTransferForm;
use App\Livewire\Pages\Money\AccountDetail;
use App\Livewire\Pages\Money\CheckDetail;
use App\Livewire\Pages\Money\CheckForm;
use App\Livewire\Pages\Money\CheckIndex;
use App\Livewire\Pages\Money\Overview;
use App\Livewire\Pages\Money\TransferDetail;
use App\Livewire\Pages\Money\TransferForm;
use App\Livewire\Pages\Money\TransferIndex;
use App\Livewire\Pages\Payroll\EmployeeAdvanceForm;
use App\Livewire\Pages\Payroll\EmployeeDetail;
use App\Livewire\Pages\Payroll\EmployeeForm;
use App\Livewire\Pages\Payroll\EmployeeIndex;
use App\Livewire\Pages\Payroll\SalaryEntryForm;
use App\Livewire\Pages\Payroll\SalaryPaymentForm;
use App\Livewire\Pages\Products\BarcodeLabels;
use App\Livewire\Pages\Products\ProductDetail;
use App\Livewire\Pages\Products\ProductForm;
use App\Livewire\Pages\Products\ProductIndex;
use App\Livewire\Pages\Purchasing\PaymentDetail as VendorPaymentDetail;
use App\Livewire\Pages\Purchasing\PaymentForm as VendorPaymentForm;
use App\Livewire\Pages\Purchasing\PaymentIndex as VendorPaymentIndex;
use App\Livewire\Pages\Purchasing\PurchaseDetail;
use App\Livewire\Pages\Purchasing\PurchaseForm;
use App\Livewire\Pages\Purchasing\PurchaseIndex;
use App\Livewire\Pages\Purchasing\PurchaseReturnDetail;
use App\Livewire\Pages\Purchasing\PurchaseReturnForm;
use App\Livewire\Pages\Purchasing\PurchaseReturnIndex;
use App\Livewire\Pages\Purchasing\Settings\PurchaseSettingsForm;
use App\Livewire\Pages\Purchasing\VendorDetail;
use App\Livewire\Pages\Purchasing\VendorForm;
use App\Livewire\Pages\Purchasing\VendorIndex;
use App\Livewire\Pages\Reporting\Dashboard;
use App\Livewire\Pages\Reporting\ReportHub;
use App\Livewire\Pages\Reporting\ReportView;
use App\Livewire\Pages\Sales\CustomerStatementView;
use App\Livewire\Pages\Sales\InvoiceDetail;
use App\Livewire\Pages\Sales\InvoiceForm;
use App\Livewire\Pages\Sales\InvoiceIndex;
use App\Livewire\Pages\Sales\PaymentDetail;
use App\Livewire\Pages\Sales\PaymentForm;
use App\Livewire\Pages\Sales\PaymentIndex;
use App\Livewire\Pages\Sales\QuotationDetail;
use App\Livewire\Pages\Sales\QuotationForm;
use App\Livewire\Pages\Sales\QuotationIndex;
use App\Livewire\Pages\Sales\ReturnDetail;
use App\Livewire\Pages\Sales\ReturnForm;
use App\Livewire\Pages\Sales\ReturnIndex;
use App\Livewire\Pages\Sales\Settings\DocumentSequenceSettings;
use App\Livewire\Pages\Sales\Settings\MoneyAccountSettings;
use App\Livewire\Pages\Sales\Settings\TaxRateSettings;
use App\Livewire\Pages\SettingsIndex;
use App\Models\Company;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

Route::get('/', function () {
    return redirect()->route('dashboard');
});

// Separate control plane: company Owner roles do not confer platform authority.
Route::prefix('platform')->name('platform.')->middleware(['auth', 'throttle:platform'])->group(function () {
    require __DIR__.'/assistant-platform.php';
    Route::get('/', [PlatformController::class, 'index'])->middleware('platform:company.read')->name('index');
    Route::get('/companies/create', [PlatformController::class, 'create'])->middleware('platform:company.provision')->name('companies.create');
    Route::post('/companies', [PlatformController::class, 'store'])->middleware(['platform:company.provision', 'password.confirm', 'throttle:platform-provision'])->name('companies.store');
    Route::get('/companies/{publicId}', [PlatformController::class, 'show'])->middleware('platform:company.read')->name('companies.show');
    Route::get('/companies/{publicId}/subscription', [PlatformSubscriptionController::class, 'show'])->middleware('platform:subscription.manage')->name('companies.subscription.show');
    Route::post('/companies/{publicId}/subscription/{operation}', [PlatformSubscriptionController::class, 'update'])->middleware([RequirePlatformBillingPassword::class, 'platform:subscription.manage'])->whereIn('operation', ['configure', 'renew', 'payment'])->name('companies.subscription.update');
    Route::get('/audit', [PlatformController::class, 'audit'])->middleware('platform:audit.read')->name('audit');
    Route::post('/companies/{publicId}/support', [PlatformSupportController::class, 'start'])->middleware('platform:company.impersonate')->name('support.start');
    Route::post('/support/end', [PlatformSupportController::class, 'end'])->name('support.end');
    Route::post('/support/locale', [PlatformSupportController::class, 'locale'])->name('support.locale');
    Route::get('/bug-reports', [PlatformBugReportController::class, 'index'])->middleware('platform:support.bug_reports.view')->name('bug-reports.index');
    Route::get('/bug-reports/{publicRef}', [PlatformBugReportController::class, 'show'])->middleware('platform:support.bug_reports.view')->name('bug-reports.show');
    Route::get('/bug-reports/{publicRef}/brief', [PlatformBugReportController::class, 'brief'])->middleware('platform:support.bug_reports.view')->name('bug-reports.brief');
    Route::post('/bug-reports/{publicRef}/triage', [PlatformBugReportController::class, 'triage'])->middleware('platform:support.bug_reports.manage')->name('bug-reports.triage');
});

Route::post('locale', function (Request $request, CompanyContext $context) {
    $validated = $request->validate([
        'locale' => ['required', 'string', 'in:ar,en'],
    ]);

    $locale = $validated['locale'];

    if ($context->hasCompany()) {
        $company = $context->company();
        if ($locale === 'en' && ! $company->isLanguageEnabled('en')) {
            throw ValidationException::withMessages([
                'locale' => __('settings.error_language_disabled_for_company'),
            ]);
        }
    }

    session(['locale' => $locale]);

    if (auth()->check()) {
        auth()->user()->update(['locale' => $locale]);
    }

    return redirect()->back();
})->name('locale.switch');

Route::middleware(['auth'])->group(function () {
    Route::post('diagnostics/bug-reports', [BugReportController::class, 'store'])
        ->name('diagnostics.bug-reports.store');
    Route::post('assistant/memory/discard', AssistantMemoryController::class)
        ->middleware('throttle:30,1')->name('assistant.memory.discard');
    // Tenancy setup and selection routes (accessible without company context)
    Route::view('companies/setup', 'tenancy.setup')
        ->name('companies.setup');

    Route::view('companies/select', 'tenancy.select')
        ->name('companies.select');

    // Explicit CSRF-protected company switch route
    Route::post('company/switch', function (Request $request, CompanyContext $context) {
        $validated = $request->validate([
            'public_id' => ['required', 'string', 'max:32'],
        ]);

        /** @var Company $company */
        $company = Company::where('public_id', $validated['public_id'])->firstOrFail();

        $context->switchCompany($request->user(), $company);

        return redirect()->intended(route('dashboard'));
    })->name('company.switch');

    Route::view('profile', 'profile')
        ->name('profile');

    // Company-protected routes
    Route::middleware(['company.ensure'])->group(function () {
        Route::get('assistant', AssistantWorkspaceController::class)->name('assistant.workspace');
        // Canonical Settings Redirect Shims (Phase 10/Round 6 retirement)
        Route::get('settings/ai', function () {
            return redirect()->route('settings.index', array_merge(['section' => 'ai'], request()->query()), 301);
        })->name('settings.ai');
        Route::get('dashboard', Dashboard::class)->name('dashboard');
        Route::get('reports', ReportHub::class)->name('reports.index');
        Route::get('reports/{reportKey}/csv', ReportCsvController::class)->where('reportKey', '[a-z][a-z0-9.\-]*')->name('reports.export');
        Route::get('reports/{reportKey}', ReportView::class)->where('reportKey', '[a-z][a-z0-9.\-]*')->name('reports.show');

        Route::get('settings', SettingsIndex::class)
            ->name('settings.index');
        Route::post('settings/company-data/download', CompanyDataExportController::class)
            ->middleware(['password.confirm', 'throttle:5,60'])
            ->name('settings.company-data.download');

        // Phase 3 Catalog & Products
        Route::get('products', ProductIndex::class)->name('products.index');
        Route::get('products/create', ProductForm::class)->name('products.create');
        Route::get('products/{publicId}/edit', ProductForm::class)->name('products.edit');
        Route::get('products/{publicId}', ProductDetail::class)->name('products.show');

        Route::get('categories', CategoryIndex::class)->name('categories.index');
        Route::get('brands', BrandIndex::class)->name('brands.index');
        Route::get('units', UnitIndex::class)->name('units.index');
        Route::get('warehouses', WarehouseIndex::class)->name('warehouses.index');

        // Phase 3 Inventory & Movements
        Route::get('inventory', InventoryOverview::class)->name('inventory.overview');
        Route::get('inventory/movements', StockMovementIndex::class)->name('inventory.movements');
        Route::get('inventory/opening-stock/create', OpeningStockForm::class)->name('inventory.opening-stock.create');
        Route::get('accounting/opening-balances/trade', OpeningTradeBalanceEntry::class)->name('accounting.opening-balances.trade');
        Route::get('inventory/adjustments/create', StockAdjustmentForm::class)->name('inventory.adjustments.create');
        Route::get('inventory/transfers/create', StockTransferForm::class)->name('inventory.transfers.create');
        Route::get('inventory/expiry', ExpiryCenter::class)->name('inventory.expiry');

        // Phase 4 Customers
        Route::get('customers', CustomerIndex::class)->name('customers.index');
        Route::get('customers/create', CustomerForm::class)->name('customers.create');
        Route::get('customers/{publicId}/edit', CustomerForm::class)->name('customers.edit');
        Route::get('customers/{publicId}/statement', CustomerStatementView::class)->name('customers.statement');
        Route::get('customers/{publicId}', CustomerDetail::class)->name('customers.show');

        // Phase 4 Quotations
        Route::get('quotations', QuotationIndex::class)->name('quotations.index');
        Route::get('quotations/create', QuotationForm::class)->name('quotations.create');
        Route::get('quotations/{publicId}/edit', QuotationForm::class)->name('quotations.edit');
        Route::get('quotations/{publicId}', QuotationDetail::class)->name('quotations.show');

        // Phase 4 Sales Invoices
        Route::get('invoices', InvoiceIndex::class)->name('invoices.index');
        Route::get('invoices/create', InvoiceForm::class)->name('invoices.create');
        Route::get('invoices/{publicId}/edit', InvoiceForm::class)->name('invoices.edit');
        Route::get('invoices/{publicId}', InvoiceDetail::class)->name('invoices.show');

        // Phase 4 Sales Returns
        Route::get('returns', ReturnIndex::class)->name('returns.index');
        Route::get('returns/create', ReturnForm::class)->name('returns.create');
        Route::get('returns/{publicId}/edit', ReturnForm::class)->name('returns.edit');
        Route::get('returns/{publicId}', ReturnDetail::class)->name('returns.show');

        // Phase 4 Customer Payments (Receipts)
        Route::get('payments', PaymentIndex::class)->name('payments.index');
        Route::get('payments/create', PaymentForm::class)->name('payments.create');
        Route::get('payments/{publicId}', PaymentDetail::class)->name('payments.show');

        // Phase 4 Sales Settings
        Route::get('settings/sequences', DocumentSequenceSettings::class)->name('settings.sequences');
        Route::get('settings/taxes', TaxRateSettings::class)->name('settings.taxes');
        Route::get('settings/money-accounts', MoneyAccountSettings::class)->name('settings.money-accounts');

        // Phase 5A Purchasing Settings
        Route::get('settings/purchases', PurchaseSettingsForm::class)->name('settings.purchases');
        Route::get('settings/documents', function () {
            $user = auth()->user();
            if (! $user || ! $user->hasPermissionTo('settings.company.view') || ! $user->hasPermissionTo('settings.documents.manage')) {
                abort(403);
            }

            return redirect()->route('settings.index', array_merge(['section' => 'documents'], request()->query()), 301);
        })->name('settings.documents');

        // Phase 5A Vendors
        Route::get('barcode-labels', BarcodeLabels::class)->name('labels.index');
        Route::get('catalogs', CatalogComposer::class)->name('catalogs.index');
        Route::get('catalogs/create', CatalogComposer::class)->name('catalogs.create');
        Route::get('catalogs/{publicId}', CatalogComposer::class)->name('catalogs.edit');
        Route::get('purchases', PurchaseIndex::class)->name('purchases.index');
        Route::get('purchases/create', PurchaseForm::class)->name('purchases.create');
        Route::get('purchases/{publicId}/edit', PurchaseForm::class)->name('purchases.edit');
        Route::get('purchases/{publicId}', PurchaseDetail::class)->name('purchases.show');

        // Phase 5D Purchase Returns
        Route::get('purchases/{publicId}/returns/create', PurchaseReturnForm::class)->name('purchase-returns.create');
        Route::get('purchase-returns', PurchaseReturnIndex::class)->name('purchase-returns.index');
        Route::get('purchase-returns/{publicId}', PurchaseReturnDetail::class)->name('purchase-returns.show');
        Route::get('purchase-returns/{publicId}/edit', PurchaseReturnForm::class)->name('purchase-returns.edit');

        Route::get('vendors', VendorIndex::class)->name('vendors.index');
        Route::get('vendors/create', VendorForm::class)->name('vendors.create');
        Route::get('vendors/{publicId}/edit', VendorForm::class)->name('vendors.edit');
        Route::get('vendors/{publicId}', VendorDetail::class)->name('vendors.show');

        // Phase 5E Vendor Payments
        Route::get('vendor-payments', VendorPaymentIndex::class)->name('vendor-payments.index');
        Route::get('vendor-payments/create', VendorPaymentForm::class)->name('vendor-payments.create');
        Route::get('vendor-payments/{publicId}', VendorPaymentDetail::class)->name('vendor-payments.show');

        // Phase 6 operational Money
        Route::get('money', Overview::class)->name('money.overview');
        Route::get('money/cash', Overview::class)->defaults('type', 'cash')->name('money.cash');
        Route::get('money/bank', Overview::class)->defaults('type', 'bank')->name('money.bank');
        Route::get('money/accounts/{publicId}', AccountDetail::class)->name('money.accounts.show');
        Route::get('money/transfers', TransferIndex::class)->name('money.transfers.index');
        Route::get('money/transfers/create', TransferForm::class)->name('money.transfers.create');
        Route::get('money/transfers/{publicId}', TransferDetail::class)->name('money.transfers.show');
        Route::get('money/checks', CheckIndex::class)->name('money.checks.index');
        Route::get('money/checks/create/{direction}', CheckForm::class)->whereIn('direction', ['incoming', 'outgoing'])->name('money.checks.create');
        Route::get('money/checks/{publicId}', CheckDetail::class)->name('money.checks.show');

        // Phase 7 Expenses
        Route::get('expenses', ExpenseIndex::class)->name('expenses.index');
        Route::get('expenses/create', ExpenseForm::class)->name('expenses.create');
        Route::get('expenses/{publicId}', ExpenseDetail::class)->name('expenses.show');
        Route::get('settings/expense-categories', ExpenseCategoryIndex::class)->name('expenses.categories');
        Route::get('attachments/expenses/{publicId}', [ExpenseAttachmentController::class, 'download'])->name('attachments.expenses.download');

        // Phase 7 Employees & Payroll
        Route::get('employees', EmployeeIndex::class)->name('employees.index');
        Route::get('employees/create', EmployeeForm::class)->name('employees.create');
        Route::get('employees/{publicId}/edit', EmployeeForm::class)->name('employees.edit');
        Route::get('employees/{publicId}', EmployeeDetail::class)->name('employees.show');
        Route::get('payroll/advances/create', EmployeeAdvanceForm::class)->name('payroll.advances.create');
        Route::get('payroll/salary-entries/create', SalaryEntryForm::class)->name('payroll.salary-entries.create');
        Route::get('payroll/salary-payments/create', SalaryPaymentForm::class)->name('payroll.salary-payments.create');

        // Phase 4 PDFs
        Route::get('pdf/purchase/{publicId}', [PurchasingDocumentController::class, 'purchase'])->name('pdf.purchase');
        Route::get('pdf/purchase-return/{publicId}', [PurchasingDocumentController::class, 'return'])->name('pdf.purchase-return');
        Route::get('pdf/vendor-payment/{publicId}', [PurchasingDocumentController::class, 'payment'])->name('pdf.vendor-payment');
        Route::get('pdf/vendor-statement/{publicId}', [PurchasingDocumentController::class, 'statement'])->name('pdf.vendor-statement');
        Route::get('pdf/quotation/{publicId}', [PdfDocumentController::class, 'quotation'])->middleware(PrivateDocumentResponse::class.':sales.quote.view')->name('pdf.quotation');
        Route::get('pdf/invoice/{publicId}', [PdfDocumentController::class, 'invoice'])->middleware(PrivateDocumentResponse::class.':sales.invoice.view')->name('pdf.invoice');
        Route::get('pdf/return/{publicId}', [PdfDocumentController::class, 'return'])->middleware(PrivateDocumentResponse::class.':sales.return.view')->name('pdf.return');
        Route::get('pdf/payment/{publicId}', [PdfDocumentController::class, 'payment'])->middleware(PrivateDocumentResponse::class.':money.receipt.view')->name('pdf.payment');
        Route::get('pdf/statement/{publicId}', [PdfDocumentController::class, 'statement'])->middleware(PrivateDocumentResponse::class.':sales.statement.view')->name('pdf.statement');
    });
});

// Phase 4 Public Share Routes (No Auth Required)
Route::get('share/{token}', [PublicShareController::class, 'show'])->name('public.share');
Route::post('share/{token}', [PublicShareController::class, 'show'])->name('public.share.verify');

if (app()->environment('local', 'testing')) {
    Route::get('dev/ui', function () {
        return view('dev.ui');
    })->name('dev.ui');
}

require __DIR__.'/auth.php';

Route::match(['GET', 'POST'], 'catalog/{token}', [PublicCatalogController::class, 'show'])->name('public.catalog');
