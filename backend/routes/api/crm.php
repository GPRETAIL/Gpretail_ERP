<?php

use App\Http\Controllers\Api\V1\Crm\CustomerAnalyserController;
use App\Http\Controllers\Api\V1\Crm\CustomerController;
use App\Http\Controllers\Api\V1\Crm\CustomerOrderController;
use App\Http\Controllers\Api\V1\Crm\CustomerPriceController;
use App\Http\Controllers\Api\V1\Crm\LoyaltyController;
use Illuminate\Support\Facades\Route;

// Customers, loyalty and customer orders.
// Loaded inside the authenticated app-route group in routes/api.php.

Route::get('customers/dashboard-summary', [CustomerController::class, 'dashboardSummary']);
Route::post('customers/bulk', [CustomerController::class, 'bulk']);
Route::get('customers/{id}/profile', [CustomerController::class, 'profile']);
// A customer's special prices: the counter reads them, master-data roles change them.
Route::get('customers/{id}/prices', [CustomerPriceController::class, 'index'])->whereNumber('id');
Route::put('customers/{id}/prices', [CustomerPriceController::class, 'update'])->whereNumber('id');
Route::get('customers/grouped', [CustomerController::class, 'groupedSummary']);

// Loyalty (CRM)
Route::get('loyalty/balances', [LoyaltyController::class, 'balances']);
Route::get('loyalty/transactions', [LoyaltyController::class, 'transactions']);
Route::get('loyalty/settings', [LoyaltyController::class, 'settings']);
Route::put('loyalty/settings', [LoyaltyController::class, 'saveSettings']);
Route::post('loyalty/adjust', [LoyaltyController::class, 'adjust']);
Route::post('loyalty/expire', [LoyaltyController::class, 'expire']);
Route::get('loyalty/tiers', [LoyaltyController::class, 'tiers']);
Route::put('loyalty/tiers', [LoyaltyController::class, 'saveTiers']);
Route::get('loyalty/bonus-rules', [LoyaltyController::class, 'bonusRules']);
Route::post('loyalty/bonus-rules', [LoyaltyController::class, 'storeBonusRule']);
Route::put('loyalty/bonus-rules/{id}', [LoyaltyController::class, 'updateBonusRule'])->whereNumber('id');
Route::delete('loyalty/bonus-rules/{id}', [LoyaltyController::class, 'destroyBonusRule'])->whereNumber('id');
Route::get('loyalty/expiring', [LoyaltyController::class, 'expiring']);
// CRM Analyser
Route::get('crm/analyser', [CustomerAnalyserController::class, 'index']);
Route::get('crm/analyser/customers', [CustomerAnalyserController::class, 'customers']);
Route::get('crm/analyser/returning', [CustomerAnalyserController::class, 'returning']);
Route::get('crm/analyser/celebrations', [CustomerAnalyserController::class, 'celebrations']);
Route::get('crm/analyser/points', [CustomerAnalyserController::class, 'points']);
Route::put('crm/analyser/rules', [CustomerAnalyserController::class, 'saveRules']);
// Customer Orders
Route::post('customer-orders/bulk', [CustomerOrderController::class, 'bulk']);
Route::get('customer-orders/next-order-no', [CustomerOrderController::class, 'nextOrderNo']);
Route::post('customer-orders/customer-quick-create', [CustomerOrderController::class, 'customerQuickCreate']);
Route::get('customer-orders/customer-search', [CustomerOrderController::class, 'customerSearch']);
Route::get('customer-orders/stock-availability', [CustomerOrderController::class, 'stockAvailability']);
Route::get('customer-orders/stock-products', [CustomerOrderController::class, 'stockProducts']);
Route::get('customer-orders/grouped', [CustomerOrderController::class, 'groupedSummary']);
Route::apiResource('customer-orders', CustomerOrderController::class);
Route::apiResource('customers', CustomerController::class);
Route::apiResource('customer', CustomerController::class);
