<?php

use App\Exports\ReportSheets;
use App\Http\Controllers\Api\V1\AbsenceController;
use App\Http\Controllers\Api\V1\AccountingController;
use App\Http\Controllers\Api\V1\ActivityLogController;
use App\Http\Controllers\Api\V1\AddressController;
use App\Http\Controllers\Api\V1\AreaController;
use App\Http\Controllers\Api\V1\CancelReasonController;
use App\Http\Controllers\Api\V1\CaptainController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\StatsController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Middleware\NoStore;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('health', HealthController::class)->middleware(NoStore::class)->name('health');

    Route::middleware('auth:clerk')->group(function () {
        Route::get('me', MeController::class)->name('me');

        // The operations board in one request (also the fallback poll, SRS §3.5).
        Route::get('dashboard', DashboardController::class)->name('dashboard');

        // Quick search bar (SRS §5.2), limited per user: it fires as the user types.
        Route::get('search', SearchController::class)->middleware('throttle:search')->name('search');

        // Users (admin only, SRS §4.3)
        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::post('users/{user}/deactivate', [UserController::class, 'deactivate'])->name('users.deactivate');
        Route::post('users/{user}/activate', [UserController::class, 'activate'])->name('users.activate');

        Route::get('settings', [SettingsController::class, 'show'])->name('settings.show');
        Route::put('settings', [SettingsController::class, 'update'])->name('settings.update');
        Route::post('settings/logo', [SettingsController::class, 'uploadLogo'])->name('settings.logo');
        Route::get('settings/public', [SettingsController::class, 'public'])->name('settings.public');

        Route::get('areas', [AreaController::class, 'index'])->name('areas.index');
        Route::post('areas', [AreaController::class, 'store'])->name('areas.store');
        Route::put('areas/{area}', [AreaController::class, 'update'])->name('areas.update');
        Route::get('cancel-reasons', [CancelReasonController::class, 'index'])->name('cancel-reasons.index');
        Route::post('cancel-reasons', [CancelReasonController::class, 'store'])->name('cancel-reasons.store');
        Route::put('cancel-reasons/{reason}', [CancelReasonController::class, 'update'])->name('cancel-reasons.update');

        // lookup before {customer}, so "lookup" is not taken for an id.
        Route::get('customers/lookup', [CustomerController::class, 'lookup'])->name('customers.lookup');
        Route::get('customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::post('customers', [CustomerController::class, 'store'])->name('customers.store');
        Route::get('customers/{customer}', [CustomerController::class, 'show'])->whereNumber('customer')->name('customers.show');
        Route::put('customers/{customer}', [CustomerController::class, 'update'])->whereNumber('customer')->name('customers.update');

        // No delete: hiding keeps the address on old orders.
        Route::post('customers/{customer}/addresses', [AddressController::class, 'store'])->whereNumber('customer')->name('addresses.store');
        Route::put('addresses/{address}', [AddressController::class, 'update'])->name('addresses.update');
        Route::post('addresses/{address}/hide', [AddressController::class, 'hide'])->name('addresses.hide');

        // Captains: both roles read, the admin manages. No delete.
        Route::get('captains', [CaptainController::class, 'index'])->name('captains.index');
        Route::post('captains', [CaptainController::class, 'store'])->name('captains.store');
        Route::get('captains/selectable', [CaptainController::class, 'selectable'])->name('captains.selectable');
        Route::get('captains/{captain}', [CaptainController::class, 'show'])->whereNumber('captain')->name('captains.show');
        Route::put('captains/{captain}', [CaptainController::class, 'update'])->whereNumber('captain')->name('captains.update');
        Route::post('captains/{captain}/deactivate', [CaptainController::class, 'deactivate'])->name('captains.deactivate');
        Route::post('captains/{captain}/activate', [CaptainController::class, 'activate'])->name('captains.activate');
        Route::post('captains/{captain}/absent', [AbsenceController::class, 'absent'])->name('captains.absent');
        Route::post('captains/{captain}/present', [AbsenceController::class, 'present'])->name('captains.present');

        // Orders: status changes only through OrderStateMachine.
        Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
        Route::post('orders', [OrderController::class, 'store'])->name('orders.store');
        Route::get('orders/{order}', [OrderController::class, 'show'])->whereNumber('order')->name('orders.show');
        Route::patch('orders/{order}', [OrderController::class, 'update'])->name('orders.update');
        Route::patch('orders/{order}/office-share', [OrderController::class, 'updateOfficeShare'])->name('orders.office-share');
        Route::post('orders/{order}/assign', [OrderController::class, 'assign'])->name('orders.assign');
        Route::post('orders/{order}/reassign', [OrderController::class, 'reassign'])->name('orders.reassign');
        Route::post('orders/{order}/unassign', [OrderController::class, 'unassign'])->name('orders.unassign');
        Route::post('orders/{order}/deliver', [OrderController::class, 'deliver'])->name('orders.deliver');
        Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');
        Route::post('orders/{order}/reopen', [OrderController::class, 'reopen'])->name('orders.reopen');

        // The invoice: the PDF is made in the browser, only prints are kept.
        Route::get('orders/{order}/invoice', [InvoiceController::class, 'show'])->whereNumber('order')->name('orders.invoice');
        Route::post('orders/{order}/prints', [InvoiceController::class, 'store'])->whereNumber('order')->name('orders.prints.store');

        // Accounting (admin): balances are computed, never stored.
        Route::get('accounting/captains', [AccountingController::class, 'index'])->name('accounting.captains.index');
        Route::get('accounting/captains/{captain}', [AccountingController::class, 'show'])->whereNumber('captain')->name('accounting.captains.show');
        Route::post('accounting/captains/{captain}/payments', [AccountingController::class, 'storePayment'])->whereNumber('captain')->name('accounting.payments.store');
        Route::post('accounting/captains/{captain}/payments/cancel-last', [AccountingController::class, 'cancelLastPayment'])->whereNumber('captain')->name('accounting.payments.cancel-last');

        // Reports (admin): computed on every read, by work days.
        Route::get('stats', StatsController::class)->name('stats');
        Route::get('reports/orders', [ReportController::class, 'orders'])->name('reports.orders');
        Route::get('reports/cancellations', [ReportController::class, 'cancellations'])->name('reports.cancellations');
        Route::get('reports/absences', [ReportController::class, 'absences'])->name('reports.absences');
        Route::get('reports/payments', [ReportController::class, 'payments'])->name('reports.payments');
        Route::get('reports/{type}/export', [ReportController::class, 'export'])
            ->whereIn('type', ReportSheets::TYPES)->name('reports.export');

        // Read only: no endpoint changes or deletes a log line.
        Route::get('activity-logs', ActivityLogController::class)->name('activity-logs.index');
    });
});
