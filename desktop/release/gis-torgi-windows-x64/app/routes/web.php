<?php

use App\Http\Controllers\LotController;
use Illuminate\Support\Facades\Route;

Route::get('/', [LotController::class, 'index'])->name('lots.index');
Route::get('/api/lots/fetch', [LotController::class, 'fetchLots'])->name('lots.fetch');
Route::get('/api/lots/{id}/detail', [LotController::class, 'showLotDetail'])->name('lots.detail');
Route::get('/api/lots/{id}/full-detail', [LotController::class, 'fetchLotDetail'])->name('lots.full-detail');
Route::post('/api/lots/not-interested', [LotController::class, 'markNotInterested'])->name('lots.not-interested');
Route::post('/api/lots/restore-interested', [LotController::class, 'restoreInterested'])->name('lots.restore-interested');
Route::post('/api/lots/viewed', [LotController::class, 'markViewed'])->name('lots.viewed');
Route::get('/api/polygon', [LotController::class, 'fetchPolygon'])->name('lots.polygon');
Route::post('/api/lots/add-to-yougile', [LotController::class, 'addToYougile'])->name('lots.add-to-yougile');
Route::post('/api/lots/remove-from-yougile', [LotController::class, 'removeFromYougile'])->name('lots.remove-from-yougile');
Route::put('/api/lots/{id}/comment', [LotController::class, 'saveComment'])->name('lots.save-comment');
Route::put('/api/lots/{id}/market-price', [LotController::class, 'saveMarketPrice'])->name('lots.save-market-price');
Route::put('/api/lots/{id}/custom-address', [LotController::class, 'saveCustomAddress'])->name('lots.save-custom-address');
Route::get('/api/download-file', [LotController::class, 'downloadFile'])->name('lots.download-file');
Route::get('/api/preview-file', [LotController::class, 'previewFile'])->name('lots.preview-file');
Route::get('/api/image/{id}', [LotController::class, 'image'])->where('id', '[A-Za-z0-9_-]+')->name('lots.image');
Route::get('/api/nspd/base-tile/{layer}/{z}/{x}/{y}', [LotController::class, 'nspdBaseTile'])
    ->where(['layer' => '[a-z0-9-]+', 'z' => '\d+', 'x' => '\d+', 'y' => '\d+'])
    ->name('lots.nspd-base-tile');
Route::get('/api/nspd/wms', [LotController::class, 'nspdWms'])->name('lots.nspd-wms');
Route::get('/settings', [LotController::class, 'settings'])->name('lots.settings');
Route::post('/settings', [LotController::class, 'saveSettings'])->name('lots.save-settings');
