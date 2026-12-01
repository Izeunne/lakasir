<?php

use App\Livewire\Forms\Auth\RegisterTenantForm;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

Volt::route('/', 'pages/welcome');

Route::view('/offline', 'offline');

Route::get('/serviceworker.js', function () {
    return response()->file(public_path('serviceworker.js'))
        ->header('Content-Type', 'application/javascript');
});

Route::get('/auth/register', RegisterTenantForm::class)
    ->name('auth.register');

Route::get('/print-client.html', function (Request $request) {
    $baseUrl = $request->getSchemeAndHttpHost();
    $token = config('services.print_bridge.token', env('PRINT_BRIDGE_TOKEN', 'lakasir-print-token-2026'));
    $outletId = (int) $request->query('outlet_id', 1);
    $type = (string) $request->query('type', 'cashier');
    $autoStart = (int) $request->query('autostart', 1);

    $fullClientUrl = "{$baseUrl}/print-client.html?base_url={$baseUrl}&token={$token}&outlet_id={$outletId}&type={$type}&autostart={$autoStart}";

    return view('print-bridge-client', compact('baseUrl', 'token', 'outletId', 'type', 'autoStart', 'fullClientUrl'));
});

Route::get('/downloads/lakasir-bridge.apk', function () {
    $filePath = public_path('downloads/lakasir-bridge.apk');
    if (! file_exists($filePath)) {
        abort(404, 'File APK tidak ditemukan.');
    }

    return response()->download($filePath, 'lakasir-bridge.apk', [
        'Content-Type' => 'application/vnd.android.package-archive',
        'Cache-Control' => 'no-cache, must-revalidate',
    ]);
})->name('web.download.apk');

if (app()->environment('local')) {
    Route::middleware(['web'])->get('/dev-login', function () {
        $user = \App\Models\Tenants\User::first();
        auth('web')->login($user);
        request()->session()->regenerate();
        return redirect('/member/cashier');
    });
}

Route::middleware([
    'web',
    'auth',
])->group(function () {
    Route::post('/member/printer/lan-relay', [\App\Http\Controllers\PrinterController::class, 'lanRelay'])
        ->name('web.printer.lan-relay');
    Route::post('/member/cashier/pay', [\App\Http\Controllers\CashierCheckoutController::class, 'pay'])
        ->name('web.cashier.pay');
    Route::post('/member/cashier/draft', [\App\Http\Controllers\CashierCheckoutController::class, 'saveDraft'])
        ->name('web.cashier.draft');
});

Route::middleware([
    'web',
])
    ->prefix('admin')
    ->group(function () {
        //
    });
