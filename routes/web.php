<?php

use App\Http\Controllers\ActionController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\ServerHealthController;
use App\Support\EmailNotifications;
use App\Support\MediaStorage;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// AniBayan's pages are static files in public/anibayan/; they read and change their data through these routes.
// They run in the web group, so sign-in uses Laravel's session cookie and every POST needs the XSRF-TOKEN cookie
// sent back as the X-XSRF-TOKEN header (the pages do this in shared.ts).
Route::redirect('/', '/anibayan/index.html');

Route::prefix('api')->group(function () {
    // The signed-in person's data (see App\Support\AppState).
    Route::get('/state', [AuthController::class, 'state']);
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    Route::post('/email/verify', [AuthController::class, 'verifyEmail'])->middleware('throttle:10,1');
    Route::post('/email/resend-code', [AuthController::class, 'resendEmailCode'])->middleware('throttle:3,1');
    Route::post('/password/forgot', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
    Route::post('/password/reset', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');
    Route::post('/logout', [AuthController::class, 'logout']);
    // A file attached to an organization's application (administrators only).
    Route::get('/documents/{id}', [AuthController::class, 'document'])->whereNumber('id')->middleware('throttle:60,1');
    Route::get('/verification-documents/{id}', [AuthController::class, 'verificationDocument'])->whereNumber('id')->middleware('throttle:60,1');
    // A photo or video attached to a refund request (the buyer, the organization and administrators).
    Route::get('/refund-media/{id}', [ReceiptController::class, 'media'])->whereNumber('id')->middleware('throttle:60,1');
    // Every change: cart, checkout, orders, listings, members, reviews, reports, warnings, accounts, photos.
    Route::post('/actions/{action}', ActionController::class)->where('action', '[a-z.-]+')->middleware('throttle:120,1');
    // AniBayan's in-app PayMongo Payment Intent flow (keys in .env).
    Route::post('/payments', [PaymentController::class, 'create'])->middleware('throttle:10,1');
    Route::post('/payments/check', [PaymentController::class, 'check'])->middleware('throttle:30,1');
    // For the admin's site-health check: how long a database read takes.
    Route::get('/health/database', function () {
        $viewer = Auth::user();
        abort_unless($viewer && $viewer->status === 'Active' && $viewer->isAdmin(), 404);

        $start = microtime(true);
        $driver = DB::connection()->getDriverName();
        if (config('app.env') === 'production' && $driver !== 'pgsql') {
            return response()->json(['ok' => false, 'error' => 'Production is expected to use PostgreSQL; the configured database driver is '.$driver.'.'], 503)
                ->header('Cache-Control', 'no-store');
        }
        $accounts = DB::table('users')->count();

        return response()->json([
            'ok' => true,
            'driver' => $driver,
            'accounts' => $accounts,
            'ms' => round((microtime(true) - $start) * 1000, 1),
        ])->header('Cache-Control', 'no-store');
    })->middleware('throttle:30,1');
    Route::get('/health/storage', function () {
        $viewer = Auth::user();
        abort_unless($viewer && $viewer->status === 'Active' && $viewer->isAdmin(), 404);

        return response()->json(MediaStorage::healthCheck())->header('Cache-Control', 'no-store');
    })->middleware('throttle:30,1');
    Route::get('/health/email', function () {
        $viewer = Auth::user();
        abort_unless($viewer && $viewer->status === 'Active' && $viewer->isAdmin(), 404);
        $configured = EmailNotifications::isConfigured();

        return response()->json([
            'ok' => $configured,
            'error' => $configured ? null : EmailNotifications::setupMessage(),
        ], $configured ? 200 : 503)->header('Cache-Control', 'no-store');
    })->middleware('throttle:30,1');
});

// Electronic receipts, printable (the pages open it after checkout and from each order). It sits outside /anibayan/
// because PHP's built-in server (php artisan serve) answers paths inside that folder itself.
Route::get('/receipt', [ReceiptController::class, 'show']);

// CPU, memory and storage readings for the Site health page.
Route::get('/server-health', ServerHealthController::class)->middleware('throttle:30,1');
