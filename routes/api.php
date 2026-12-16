<?php

declare(strict_types=1);

use App\Http\Controllers\Api\EnrolmentImportController;
use Illuminate\Support\Facades\Route;

Route::prefix('imports')->middleware('throttle:10,1')->group(function (): void {
    Route::post('/preview', [EnrolmentImportController::class, 'preview'])
        ->name('imports.preview');
    Route::post('/apply', [EnrolmentImportController::class, 'apply'])
        ->name('imports.apply');
    Route::post('/rejects', [EnrolmentImportController::class, 'downloadRejects'])
        ->name('imports.rejects');
});
