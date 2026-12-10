<?php

namespace App\Http\Controllers\API;

use Illuminate\Support\Facades\Route;

// Client portal API (Vue): /api/v1/client/*, route names client.v1.*; owners, partners and employees of one client.
// A breaking change gets a v2 group below with only the endpoints that changed; v1 keeps working.
// Users get tokens only after verifying their email, so a user access token already proves a verified email.
// Every sign-in is tied to one client (bound_client_id): workplace:setup = none yet or one's own, workplace = anyone working there, workplace:owner = the owner, workplace:partner = the owner or a partner,
// workplace:<area>,<level> = that access in the URL's business (Department::AREAS × LEVELS).
Route::prefix('v1/client')->name('v1.')->middleware(['auth:sanctum', 'abilities:user'])->group(function (): void {
    // Onboarding: works before any workplace is chosen; the first business ties the sign-in to the new account.
    Route::middleware('workplace:setup')->group(function (): void {
        Route::get('onboarding', [V1\Client\BusinessController::class, 'onboardingStatus'])->name('onboarding');
        Route::get('plans', [V1\Client\PlanController::class, 'index'])->name('plans');
        Route::get('businesses', [V1\Client\BusinessController::class, 'index'])->name('businesses.index');
        Route::post('businesses', [V1\Client\BusinessController::class, 'store'])->name('businesses.store');
    });

    // Fixed choices of the business form (types, states, countries), from code and the cache: onboarding and the business profile page.
    Route::get('businesses/options', [V1\Client\BusinessController::class, 'formOptions'])->name('businesses.options');

    // Invites to the signed-in email: before or after choosing a workplace.
    Route::get('invites', [V1\Client\EmployeeController::class, 'invites'])->name('invites.index');
    Route::post('invites/{employee}/accept', [V1\Client\EmployeeController::class, 'accept'])->whereNumber('employee')->name('invites.accept');

    // Anyone working in the client: what they may open there, and their own profile.
    Route::middleware('workplace')->group(function (): void {
        Route::get('my-access', [V1\Client\EmployeeController::class, 'myAccess'])->name('my-access');
        Route::get('settings', [V1\Client\SettingController::class, 'show'])->name('settings.show');
        Route::put('settings/profile', [V1\Client\SettingController::class, 'updateProfile'])->name('settings.profile');
    });

    // Business profile: the "settings" area of that business (view to read, edit to change).
    Route::get('businesses/{business}', [V1\Client\BusinessController::class, 'show'])->whereNumber('business')->middleware('workplace:settings,view')->name('businesses.show');
    Route::put('businesses/{business}', [V1\Client\BusinessController::class, 'update'])->whereNumber('business')->middleware('workplace:settings,edit')->name('businesses.update');
    Route::put('businesses/{business}/address', [V1\Client\BusinessController::class, 'updateAddress'])->whereNumber('business')->middleware('workplace:settings,edit')->name('businesses.address');
    Route::post('businesses/{business}/logo', [V1\Client\BusinessController::class, 'uploadLogo'])->whereNumber('business')->middleware('workplace:settings,edit')->name('businesses.logo');

    // Product categories: the "products" area of that business.
    Route::get('businesses/{business}/categories', [V1\Client\CategoryController::class, 'index'])->whereNumber('business')->middleware('workplace:products,view')->name('categories.index');
    Route::post('businesses/{business}/categories', [V1\Client\CategoryController::class, 'store'])->whereNumber('business')->middleware('workplace:products,edit')->name('categories.store');
    Route::patch('businesses/{business}/categories/{category}', [V1\Client\CategoryController::class, 'update'])->whereNumber(['business', 'category'])->middleware('workplace:products,edit')->name('categories.update');
    Route::delete('businesses/{business}/categories/{category}', [V1\Client\CategoryController::class, 'destroy'])->whereNumber(['business', 'category'])->middleware('workplace:products,edit')->name('categories.destroy');

    // Products: the "products" area; deleting needs Approve. Cost, margin and stock value only with money access.
    Route::get('businesses/{business}/products', [V1\Client\ProductController::class, 'index'])->whereNumber('business')->middleware('workplace:products,view')->name('products.index');
    Route::get('businesses/{business}/products/lookup', [V1\Client\ProductController::class, 'lookup'])->whereNumber('business')->middleware('workplace:products,view')->name('products.lookup');
    Route::get('businesses/{business}/products/{product}', [V1\Client\ProductController::class, 'show'])->whereNumber(['business', 'product'])->middleware('workplace:products,view')->name('products.show');
    Route::post('businesses/{business}/products', [V1\Client\ProductController::class, 'store'])->whereNumber('business')->middleware('workplace:products,edit')->name('products.store');
    Route::put('businesses/{business}/products/{product}', [V1\Client\ProductController::class, 'update'])->whereNumber(['business', 'product'])->middleware('workplace:products,edit')->name('products.update');
    Route::post('businesses/{business}/products/{product}/barcode', [V1\Client\ProductController::class, 'generateBarcode'])->whereNumber(['business', 'product'])->middleware('workplace:products,edit')->name('products.barcode');
    Route::delete('businesses/{business}/products/{product}', [V1\Client\ProductController::class, 'destroy'])->whereNumber(['business', 'product'])->middleware('workplace:products,approve')->name('products.destroy');

    // Stock: the "stock" area; adjustments need Approve (no approval queue yet).
    Route::get('businesses/{business}/stock', [V1\Client\StockController::class, 'index'])->whereNumber('business')->middleware('workplace:stock,view')->name('stock.index');
    Route::get('businesses/{business}/stock/movements', [V1\Client\StockController::class, 'movements'])->whereNumber('business')->middleware('workplace:stock,view')->name('stock.movements');
    Route::post('businesses/{business}/stock/opening', [V1\Client\StockController::class, 'opening'])->whereNumber('business')->middleware('workplace:stock,edit')->name('stock.opening');
    Route::patch('businesses/{business}/stock/{stock}', [V1\Client\StockController::class, 'setLowStockLevel'])->whereNumber(['business', 'stock'])->middleware('workplace:stock,edit')->name('stock.low-level');
    Route::post('businesses/{business}/stock/adjustments', [V1\Client\StockController::class, 'adjust'])->whereNumber('business')->middleware('workplace:stock,approve')->name('stock.adjust');

    // Staff: the "staff" area; departments are client-wide, so only the owner changes them; partners and removing people stay with the owner.
    Route::get('departments', [V1\Client\DepartmentController::class, 'index'])->middleware('workplace:staff,view')->name('departments.index');
    Route::get('businesses/{business}/employees', [V1\Client\EmployeeController::class, 'index'])->whereNumber('business')->middleware('workplace:staff,view')->name('employees.index');
    Route::post('businesses/{business}/employees', [V1\Client\EmployeeController::class, 'store'])->whereNumber('business')->middleware('workplace:staff,edit')->name('employees.store');
    Route::put('businesses/{business}/employees/{employee}', [V1\Client\EmployeeController::class, 'update'])->whereNumber(['business', 'employee'])->middleware('workplace:staff,edit')->name('employees.update');
    Route::patch('businesses/{business}/employees/{employee}/status', [V1\Client\EmployeeController::class, 'setStatus'])->whereNumber(['business', 'employee'])->middleware('workplace:staff,edit')->name('employees.status');
    Route::post('businesses/{business}/employees/{employee}/resend', [V1\Client\EmployeeController::class, 'resend'])->whereNumber(['business', 'employee'])->middleware('workplace:staff,edit')->name('employees.resend');
    Route::post('businesses/{business}/employees/{employee}/restore', [V1\Client\EmployeeController::class, 'restore'])->whereNumber(['business', 'employee'])->middleware('workplace:staff,edit')->name('employees.restore');

    // Customers (with referrers) and vendors: one parties table; each route fixes its role and area. Deleting needs Approve.
    Route::get('businesses/{business}/customers', [V1\Client\PartyController::class, 'index'])->whereNumber('business')->defaults('role', 'customers')->middleware('workplace:customers,view')->name('customers.index');
    Route::post('businesses/{business}/customers', [V1\Client\PartyController::class, 'store'])->whereNumber('business')->defaults('role', 'customers')->middleware('workplace:customers,edit')->name('customers.store');
    Route::get('businesses/{business}/customers/{party}', [V1\Client\PartyController::class, 'show'])->whereNumber(['business', 'party'])->defaults('role', 'customers')->middleware('workplace:customers,view')->name('customers.show');
    Route::put('businesses/{business}/customers/{party}', [V1\Client\PartyController::class, 'update'])->whereNumber(['business', 'party'])->defaults('role', 'customers')->middleware('workplace:customers,edit')->name('customers.update');
    Route::delete('businesses/{business}/customers/{party}', [V1\Client\PartyController::class, 'destroy'])->whereNumber(['business', 'party'])->defaults('role', 'customers')->middleware('workplace:customers,approve')->name('customers.destroy');
    Route::post('businesses/{business}/customers/{party}/addresses', [V1\Client\PartyController::class, 'storeAddress'])->whereNumber(['business', 'party'])->defaults('role', 'customers')->middleware('workplace:customers,edit')->name('customers.addresses.store');
    Route::put('businesses/{business}/customers/{party}/addresses/{address}', [V1\Client\PartyController::class, 'updateAddress'])->whereNumber(['business', 'party', 'address'])->defaults('role', 'customers')->middleware('workplace:customers,edit')->name('customers.addresses.update');
    Route::delete('businesses/{business}/customers/{party}/addresses/{address}', [V1\Client\PartyController::class, 'destroyAddress'])->whereNumber(['business', 'party', 'address'])->defaults('role', 'customers')->middleware('workplace:customers,edit')->name('customers.addresses.destroy');

    Route::get('businesses/{business}/vendors', [V1\Client\PartyController::class, 'index'])->whereNumber('business')->defaults('role', 'vendors')->middleware('workplace:vendors,view')->name('vendors.index');
    Route::post('businesses/{business}/vendors', [V1\Client\PartyController::class, 'store'])->whereNumber('business')->defaults('role', 'vendors')->middleware('workplace:vendors,edit')->name('vendors.store');
    Route::get('businesses/{business}/vendors/{party}', [V1\Client\PartyController::class, 'show'])->whereNumber(['business', 'party'])->defaults('role', 'vendors')->middleware('workplace:vendors,view')->name('vendors.show');
    Route::put('businesses/{business}/vendors/{party}', [V1\Client\PartyController::class, 'update'])->whereNumber(['business', 'party'])->defaults('role', 'vendors')->middleware('workplace:vendors,edit')->name('vendors.update');
    Route::delete('businesses/{business}/vendors/{party}', [V1\Client\PartyController::class, 'destroy'])->whereNumber(['business', 'party'])->defaults('role', 'vendors')->middleware('workplace:vendors,approve')->name('vendors.destroy');
    Route::post('businesses/{business}/vendors/{party}/addresses', [V1\Client\PartyController::class, 'storeAddress'])->whereNumber(['business', 'party'])->defaults('role', 'vendors')->middleware('workplace:vendors,edit')->name('vendors.addresses.store');
    Route::put('businesses/{business}/vendors/{party}/addresses/{address}', [V1\Client\PartyController::class, 'updateAddress'])->whereNumber(['business', 'party', 'address'])->defaults('role', 'vendors')->middleware('workplace:vendors,edit')->name('vendors.addresses.update');
    Route::delete('businesses/{business}/vendors/{party}/addresses/{address}', [V1\Client\PartyController::class, 'destroyAddress'])->whereNumber(['business', 'party', 'address'])->defaults('role', 'vendors')->middleware('workplace:vendors,edit')->name('vendors.addresses.destroy');
    // Purchases: the "purchases" area; receiving also needs money access (the rates make the cost), another date needs Approve.
    Route::get('businesses/{business}/purchases', [V1\Client\PurchaseController::class, 'index'])->whereNumber('business')->middleware('workplace:purchases,view')->name('purchases.index');
    Route::get('businesses/{business}/purchases/options', [V1\Client\PurchaseController::class, 'formOptions'])->whereNumber('business')->middleware('workplace:purchases,view')->name('purchases.options');
    Route::get('businesses/{business}/purchases/{purchase}', [V1\Client\PurchaseController::class, 'show'])->whereNumber(['business', 'purchase'])->middleware('workplace:purchases,view')->name('purchases.show');
    Route::post('businesses/{business}/purchases', [V1\Client\PurchaseController::class, 'store'])->whereNumber('business')->middleware('workplace:purchases,edit')->name('purchases.store');
    Route::put('businesses/{business}/purchases/{purchase}', [V1\Client\PurchaseController::class, 'update'])->whereNumber(['business', 'purchase'])->middleware('workplace:purchases,edit')->name('purchases.update');
    Route::post('businesses/{business}/purchases/{purchase}/receive', [V1\Client\PurchaseController::class, 'receive'])->whereNumber(['business', 'purchase'])->middleware('workplace:purchases,edit')->name('purchases.receive');
    Route::post('businesses/{business}/purchases/{purchase}/cancel', [V1\Client\PurchaseController::class, 'cancel'])->whereNumber(['business', 'purchase'])->middleware('workplace:purchases,edit')->name('purchases.cancel');

    // Sales: holding and confirming bills is the "sales" area; the order list and pages are "orders"; discarding / cancelling needs Approve (checked in the service).
    Route::get('businesses/{business}/orders', [V1\Client\OrderController::class, 'index'])->whereNumber('business')->middleware('workplace:orders,view')->name('orders.index');
    Route::get('businesses/{business}/orders/options', [V1\Client\OrderController::class, 'formOptions'])->whereNumber('business')->middleware('workplace:sales,view')->name('orders.options');
    Route::get('businesses/{business}/orders/{order}', [V1\Client\OrderController::class, 'show'])->whereNumber(['business', 'order'])->middleware('workplace:orders,view')->name('orders.show');
    Route::post('businesses/{business}/orders', [V1\Client\OrderController::class, 'store'])->whereNumber('business')->middleware('workplace:sales,edit')->name('orders.store');
    Route::put('businesses/{business}/orders/{order}', [V1\Client\OrderController::class, 'update'])->whereNumber(['business', 'order'])->middleware('workplace:sales,edit')->name('orders.update');
    Route::post('businesses/{business}/orders/{order}/cancel', [V1\Client\OrderController::class, 'cancel'])->whereNumber(['business', 'order'])->middleware('workplace:orders,view')->name('orders.cancel');

    // Returns ("orders" area): anyone with Edit requests, receives and refunds; approving / rejecting needs Approve. Credit notes: seen with Orders = View, given by hand with Approve.
    Route::get('businesses/{business}/returns', [V1\Client\ReturnController::class, 'index'])->whereNumber('business')->middleware('workplace:orders,view')->name('returns.index');
    Route::get('businesses/{business}/returns/{return}', [V1\Client\ReturnController::class, 'show'])->whereNumber(['business', 'return'])->middleware('workplace:orders,view')->name('returns.show');
    Route::post('businesses/{business}/orders/{order}/returns', [V1\Client\ReturnController::class, 'store'])->whereNumber(['business', 'order'])->middleware('workplace:orders,edit')->name('returns.store');
    Route::post('businesses/{business}/returns/{return}/approve', [V1\Client\ReturnController::class, 'approve'])->whereNumber(['business', 'return'])->middleware('workplace:orders,approve')->name('returns.approve');
    Route::post('businesses/{business}/returns/{return}/reject', [V1\Client\ReturnController::class, 'reject'])->whereNumber(['business', 'return'])->middleware('workplace:orders,approve')->name('returns.reject');
    Route::post('businesses/{business}/returns/{return}/receive', [V1\Client\ReturnController::class, 'receive'])->whereNumber(['business', 'return'])->middleware('workplace:orders,edit')->name('returns.receive');
    Route::post('businesses/{business}/returns/{return}/refund', [V1\Client\ReturnController::class, 'refund'])->whereNumber(['business', 'return'])->middleware('workplace:orders,edit')->name('returns.refund');
    Route::get('businesses/{business}/credit-notes', [V1\Client\CreditNoteController::class, 'index'])->whereNumber('business')->middleware('workplace:orders,view')->name('credit-notes.index');
    Route::post('businesses/{business}/credit-notes', [V1\Client\CreditNoteController::class, 'store'])->whereNumber('business')->middleware('workplace:orders,approve')->name('credit-notes.store');

    // Printed documents, rendered from the snapshot through the client's template.
    Route::get('businesses/{business}/invoices/{invoice}/document', [V1\Client\DocumentController::class, 'invoice'])->whereNumber(['business', 'invoice'])->middleware('workplace:orders,view')->name('invoices.document');
    Route::get('businesses/{business}/credit-notes/{creditNote}/document', [V1\Client\DocumentController::class, 'creditNote'])->whereNumber(['business', 'creditNote'])->middleware('workplace:orders,view')->name('credit-notes.document');

    // Commissions (money data): set / removed on an order by the owner or a partner; listed and paid out by money viewers (checked in the controller).
    Route::get('businesses/{business}/commissions', [V1\Client\CommissionController::class, 'index'])->whereNumber('business')->middleware('workplace')->name('commissions.index');
    Route::post('businesses/{business}/commissions/pay', [V1\Client\CommissionController::class, 'pay'])->whereNumber('business')->middleware('workplace:payments,edit')->name('commissions.pay');
    Route::put('businesses/{business}/orders/{order}/commission', [V1\Client\CommissionController::class, 'update'])->whereNumber(['business', 'order'])->middleware('workplace:partner')->name('commissions.update');
    Route::delete('businesses/{business}/orders/{order}/commission', [V1\Client\CommissionController::class, 'destroy'])->whereNumber(['business', 'order'])->middleware('workplace:partner')->name('commissions.destroy');

    // Expenses (money data): Expenses access plus money (checked in the controller); the bill streams from the private disk.
    Route::get('businesses/{business}/expenses', [V1\Client\ExpenseController::class, 'index'])->whereNumber('business')->middleware('workplace:expenses,view')->name('expenses.index');
    Route::get('businesses/{business}/expenses/options', [V1\Client\ExpenseController::class, 'options'])->whereNumber('business')->middleware('workplace:expenses,edit')->name('expenses.options');
    Route::post('businesses/{business}/expenses', [V1\Client\ExpenseController::class, 'store'])->whereNumber('business')->middleware('workplace:expenses,edit')->name('expenses.store');
    Route::post('businesses/{business}/expenses/{expense}', [V1\Client\ExpenseController::class, 'update'])->whereNumber(['business', 'expense'])->middleware('workplace:expenses,edit')->name('expenses.update');
    Route::delete('businesses/{business}/expenses/{expense}', [V1\Client\ExpenseController::class, 'destroy'])->whereNumber(['business', 'expense'])->middleware('workplace:expenses,approve')->name('expenses.destroy');
    Route::get('businesses/{business}/expenses/{expense}/bill', [V1\Client\ExpenseController::class, 'bill'])->whereNumber(['business', 'expense'])->middleware('workplace:expenses,view')->name('expenses.bill');
    Route::get('businesses/{business}/expenses/{expense}/history', [V1\Client\HistoryController::class, 'expense'])->whereNumber(['business', 'expense'])->middleware('workplace:partner')->name('expenses.history');

    // Dashboard (one business or all with Reports = View) and one report tab per call; money tabs answer 403 without money (service).
    Route::get('dashboard', [V1\Client\ReportController::class, 'dashboard'])->middleware('workplace:reports,view')->name('dashboard');
    Route::get('businesses/{business}/reports/{report}', [V1\Client\ReportController::class, 'show'])->whereNumber('business')->whereIn('report', ['sales', 'products', 'pnl', 'gst', 'stock-valuation', 'dues', 'referrals'])->middleware('workplace:reports,view')->name('reports.show');

    // Payment links on the client's own gateway: anyone with Payments = Edit sends / cancels one.
    Route::get('businesses/{business}/payment-links', [V1\Client\PaymentLinkController::class, 'index'])->whereNumber('business')->middleware('workplace:payments,view')->name('payment-links.index');
    Route::post('businesses/{business}/payment-links', [V1\Client\PaymentLinkController::class, 'store'])->whereNumber('business')->middleware('workplace:payments,edit')->name('payment-links.store');
    Route::post('businesses/{business}/payment-links/{link}/cancel', [V1\Client\PaymentLinkController::class, 'cancel'])->whereNumber(['business', 'link'])->middleware('workplace:payments,edit')->name('payment-links.cancel');

    // Payments: the "payments" area; money out also needs money access; another date and reversals need Approve.
    Route::get('businesses/{business}/payments', [V1\Client\PaymentController::class, 'index'])->whereNumber('business')->middleware('workplace:payments,view')->name('payments.index');
    Route::get('businesses/{business}/payments/summary', [V1\Client\PaymentController::class, 'summary'])->whereNumber('business')->middleware('workplace:payments,view')->name('payments.summary');
    Route::post('businesses/{business}/payments', [V1\Client\PaymentController::class, 'store'])->whereNumber('business')->middleware('workplace:payments,edit')->name('payments.store');
    Route::post('businesses/{business}/payments/{payment}/reverse', [V1\Client\PaymentController::class, 'reverse'])->whereNumber(['business', 'payment'])->middleware('workplace:payments,approve')->name('payments.reverse');

    // History tab of each module: the owner, or a partner of that business (any business for the account-wide ones).
    Route::get('businesses/{business}/history', [V1\Client\HistoryController::class, 'business'])->whereNumber('business')->middleware('workplace:partner')->name('businesses.history');
    Route::get('businesses/{business}/employees/history', [V1\Client\HistoryController::class, 'staff'])->whereNumber('business')->middleware('workplace:partner')->name('employees.history');
    Route::get('businesses/{business}/products/{product}/history', [V1\Client\HistoryController::class, 'product'])->whereNumber(['business', 'product'])->middleware('workplace:partner')->name('products.history');
    Route::get('businesses/{business}/customers/{party}/history', [V1\Client\HistoryController::class, 'party'])->whereNumber(['business', 'party'])->middleware('workplace:partner')->name('customers.history');
    Route::get('businesses/{business}/vendors/{party}/history', [V1\Client\HistoryController::class, 'party'])->whereNumber(['business', 'party'])->middleware('workplace:partner')->name('vendors.history');
    Route::get('businesses/{business}/purchases/{purchase}/history', [V1\Client\HistoryController::class, 'purchase'])->whereNumber(['business', 'purchase'])->middleware('workplace:partner')->name('purchases.history');
    Route::get('businesses/{business}/orders/{order}/history', [V1\Client\HistoryController::class, 'order'])->whereNumber(['business', 'order'])->middleware('workplace:partner')->name('orders.history');
    Route::get('departments/history', [V1\Client\HistoryController::class, 'departments'])->middleware('workplace:partner')->name('departments.history');
    Route::get('settings/company/history', [V1\Client\HistoryController::class, 'company'])->middleware('workplace:partner')->name('settings.company-history');

    // Owner only: billing, client-wide settings, departments, removing people.
    Route::middleware('workplace:owner')->group(function (): void {
        Route::post('businesses/{business}/trial', [V1\Client\BusinessController::class, 'startTrial'])->whereNumber('business')->name('businesses.trial');

        Route::post('departments', [V1\Client\DepartmentController::class, 'store'])->name('departments.store');
        Route::put('departments/{department}', [V1\Client\DepartmentController::class, 'update'])->whereNumber('department')->name('departments.update');
        Route::delete('departments/{department}', [V1\Client\DepartmentController::class, 'destroy'])->whereNumber('department')->name('departments.destroy');
        Route::post('departments/{department}/restore', [V1\Client\DepartmentController::class, 'restore'])->whereNumber('department')->name('departments.restore');

        Route::delete('businesses/{business}/employees/{employee}', [V1\Client\EmployeeController::class, 'destroy'])->whereNumber(['business', 'employee'])->name('employees.destroy');

        Route::put('settings/company', [V1\Client\SettingController::class, 'updateCompany'])->name('settings.company');

        Route::get('settings/integrations', [V1\Client\IntegrationController::class, 'index'])->name('integrations.index');
        Route::put('settings/integrations/{channel}/{provider}', [V1\Client\IntegrationController::class, 'update'])->whereIn('channel', ['payment'])->whereIn('provider', ['razorpay'])->name('integrations.update');
    });
});
