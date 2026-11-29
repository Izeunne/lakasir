<?php

use App\Filament\Tenant\Pages\DownloadApp;
use App\Models\Tenants\User;
use Livewire\Livewire;
use Tests\RefreshDatabaseWithTenant;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

uses(RefreshDatabaseWithTenant::class);

test('authenticated user can view download app page', function () {
    \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('tenant'));
    $user = User::first();
    $user->update(['is_owner' => true]);

    actingAs($user);

    Livewire::test(DownloadApp::class)
        ->assertSuccessful()
        ->assertSee('Lakasir Bridge')
        ->assertSee('lakasir-bridge.apk');

    $this->withSession(['admin_unlocked' => true])
        ->get('/member/download-app')
        ->assertOk()
        ->assertSee('Lakasir Bridge');
});

test('download apk route serves the apk file', function () {
    $user = User::first();

    actingAs($user);

    $response = get('/downloads/lakasir-bridge.apk');

    $response->assertOk();
    $response->assertHeader('content-type', 'application/vnd.android.package-archive');
});
