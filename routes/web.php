<?php

use App\Http\Controllers\Api\App\LaunchTrackingController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json([
    'name' => 'ZADSYNC API',
    'status' => 'ok',
]));

Route::get('/m/{code}', [LaunchTrackingController::class, 'redirect'])
    ->where('code', '[A-Za-z0-9_-]+')
    ->middleware('throttle:120,1')
    ->name('launch.redirect');

// Route::prefix('auth')->group(function (): void {
//  Route::post('/login', [AuthController::class, 'login'])
//  ->middleware('throttle:login')
// ->name('auth.login');

// });

// Sale receipts: the page a customer opens from a receipt link or QR.
Route::get('/r/{token}', [\App\Http\Controllers\Api\Receipts\PublicSaleReceiptController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:60,1');
Route::get('/c/{token}', [\App\Http\Controllers\Api\Receipts\PublicSaleReceiptController::class, 'creditNote'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:60,1');
Route::get('/r/{token}/pdf', [\App\Http\Controllers\Api\Receipts\PublicSaleReceiptController::class, 'pdf'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:20,1');

// Agency invoices of a partner (sold for a family): the link / QR the customer opens, and its 80 mm PDF.
Route::get('/a/{token}', [\App\Http\Controllers\Api\Receipts\PublicAgencyInvoiceController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:60,1');
Route::get('/a/{token}/order', [\App\Http\Controllers\Api\Receipts\PublicAgencyInvoiceController::class, 'order'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:60,1');
Route::get('/a/{token}/order/pdf', [\App\Http\Controllers\Api\Receipts\PublicAgencyInvoiceController::class, 'orderPdf'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:60,1');
Route::get('/a/{token}/pdf', [\App\Http\Controllers\Api\Receipts\PublicAgencyInvoiceController::class, 'pdf'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:30,1');

// Pager replacement and the digital loyalty card (customer-facing, token is the key).
// The customer's merged receipt (several families' invoices in one). Not a tax document.
Route::get('/mr/{token}', [\App\Http\Controllers\Api\Receipts\PublicAgencyInvoiceController::class, 'merged'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:60,1');
Route::get('/mr/{token}/pdf', [\App\Http\Controllers\Api\Receipts\PublicAgencyInvoiceController::class, 'mergedPdf'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:30,1');
// «شاشتك في جوالك»: the counter sticker opens the customer's live order, receipt and pager.
Route::get('/k/{token}', [\App\Http\Controllers\Api\Receipts\PublicMirrorController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:60,1');
Route::get('/pager/tones', [\App\Http\Controllers\Api\Receipts\PublicPagerController::class, 'tones'])
    ->middleware('throttle:60,1');
Route::get('/o/{token}', [\App\Http\Controllers\Api\Receipts\PublicPagerController::class, 'order'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:60,1');
Route::get('/o/{token}/status', [\App\Http\Controllers\Api\Receipts\PublicPagerController::class, 'orderStatus'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:order-status');
Route::get('/l/{token}', [\App\Http\Controllers\Api\Receipts\PublicPagerController::class, 'card'])
    ->where('token', '[A-Za-z0-9]{24}')->middleware('throttle:60,1');
Route::get('/j/{token}', [\App\Http\Controllers\Api\Receipts\PublicPagerController::class, 'joinForm'])
    ->where('token', '[A-Za-z0-9]{16}')->middleware('throttle:60,1');
Route::post('/j/{token}', [\App\Http\Controllers\Api\Receipts\PublicPagerController::class, 'join'])
    ->where('token', '[A-Za-z0-9]{16}')->middleware('throttle:10,1');

// Where the courier is, for the person who receives it.
Route::get('/d/{token}', fn (string $token) => response()->view('courier.track', ['t' => app(\App\Services\App\CashierCourierService::class)->track($token)])
    ->header('X-Robots-Tag', 'noindex')->header('Cache-Control', 'no-store'))->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:60,1');
// Self-service ordering at the counter: the menu page and the customer's order page.
Route::get('/s/{token}', [\App\Http\Controllers\Api\Receipts\PublicSelfOrderController::class, 'menu'])
    ->where('token', '[A-Za-z0-9]{16,40}')->middleware('throttle:self-order-read');
Route::get('/s/{token}/o/{order}', [\App\Http\Controllers\Api\Receipts\PublicSelfOrderController::class, 'show'])
    ->where(['token' => '[A-Za-z0-9]{16,40}', 'order' => '[A-Za-z0-9]{40}'])->middleware('throttle:self-order-read');


// «العروض التجارية»: a private presentation link (owner-created, expiring, revocable).
Route::get('/presentations/media/{file}', [\App\Http\Controllers\Api\Presentations\PublicPresentationController::class, 'media'])
    ->where('file', 'sig_(poster|book|night)\.(mp4|jpg)')->middleware('throttle:240,1');
Route::get('/p/{token}', [\App\Http\Controllers\Api\Presentations\PublicPresentationController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{8,64}')->middleware('throttle:60,1');
