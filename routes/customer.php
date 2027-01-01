<?php

declare(strict_types=1);

use App\Http\Controllers\CustomerPageController;
use Illuminate\Support\Facades\Route;

// What a customer opens from a link we sent (ADR 0086). Outside the `web` group on purpose: no session, no cookie.
// The company is found from the article (BindTenantOfCustomerLink); bootstrap/app.php puts the group around this file.
Route::get('/s/{reference}', [CustomerPageController::class, 'shortLink'])
    ->where('reference', '[A-Za-z0-9._-]{1,80}')->name('customer.short_link'); // Doc 14 SEC-05
Route::get('/kb/cite/{articleId}/{versionId}', [CustomerPageController::class, 'citation'])
    ->name('customer.citation'); // Doc 10 FR-16 / T-06
Route::get('/kb/media/{articleId}/{file}', [CustomerPageController::class, 'media'])
    ->name('customer.media'); // Doc 10 FR-05 / SEC-02
