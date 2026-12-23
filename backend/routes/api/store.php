<?php

use App\Http\Controllers\Api\V1\Store\PurchaseOrderController;
use App\Http\Controllers\Api\V1\Store\StockAuditController;
use App\Http\Controllers\Api\V1\Store\StockOutwardController;
use Illuminate\Support\Facades\Route;

// Purchase orders, stock audits and store-to-store transfers.
// Loaded inside the authenticated app-route group in routes/api.php.

// Stock Outwards (Inter-store Transfers)
Route::get('purchase-orders/suggestions', [PurchaseOrderController::class, 'suggestions']);
Route::post('purchase-orders/generate', [PurchaseOrderController::class, 'generate']);
Route::post('purchase-orders/{id}/approve', [PurchaseOrderController::class, 'approve']);
Route::post('purchase-orders/{id}/cancel', [PurchaseOrderController::class, 'cancel']);
Route::post('purchase-orders/{id}/close', [PurchaseOrderController::class, 'close']);
Route::apiResource('purchase-orders', PurchaseOrderController::class);
Route::get('stock-outwards/destinations', [StockOutwardController::class, 'destinations']);
Route::post('stock-outwards/{id}/receive', [StockOutwardController::class, 'receive']);
Route::post('stock-outwards/{id}/cancel', [StockOutwardController::class, 'cancel']);
Route::apiResource('stock-outwards', StockOutwardController::class);

// Physical stock audits: count, review, approve
Route::get('stock-audits/options', [StockAuditController::class, 'options']);
Route::put('stock-audits/settings', [StockAuditController::class, 'saveSettings']);
Route::get('stock-audits', [StockAuditController::class, 'index']);
Route::post('stock-audits', [StockAuditController::class, 'store']);
Route::get('stock-audits/{id}', [StockAuditController::class, 'show']);
Route::get('stock-audits/{id}/lines', [StockAuditController::class, 'lines']);
Route::post('stock-audits/{id}/count', [StockAuditController::class, 'count']);
Route::post('stock-audits/{id}/counts/{countId}/undo', [StockAuditController::class, 'undo']);
Route::post('stock-audits/{id}/submit', [StockAuditController::class, 'submit']);
Route::post('stock-audits/{id}/recount', [StockAuditController::class, 'recount']);
Route::post('stock-audits/{id}/decide', [StockAuditController::class, 'decide']);
Route::post('stock-audits/{id}/approve', [StockAuditController::class, 'approve']);
Route::post('stock-audits/{id}/reverse', [StockAuditController::class, 'reverse']);
Route::post('stock-audits/{id}/cancel', [StockAuditController::class, 'cancel']);
