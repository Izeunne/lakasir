<?php

namespace App\Filament\Tenant\Pages;

use App\Traits\HasTranslatableResource;
use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\MaxWidth;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DownloadApp extends Page implements HasActions
{
    use HasTranslatableResource;

    public static ?string $label = 'Download APK';

    protected static ?string $navigationIcon = 'heroicon-o-arrow-down-tray';

    protected static string $view = 'filament.tenant.pages.download-app';

    public static function canAccess(): bool
    {
        return auth()->check();
    }

    public function getTitle(): string
    {
        return __('Download Lakasir Bridge (Android)');
    }

    public function getMaxContentWidth(): MaxWidth | string | null
    {
        return MaxWidth::Full;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('download')
                ->label(__('Unduh APK Sekarang'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('primary')
                ->action(fn () => $this->download()),

            Action::make('setup_bridge')
                ->label(__('Setup Print Bridge'))
                ->icon('heroicon-o-qr-code')
                ->color('gray')
                ->url('/print-client.html')
                ->openUrlInNewTab(),
        ];
    }

    /**
     * @return array{exists: bool, fileName: string, size: string, lastModified: string, downloadUrl: string, setupUrl: string}
     */
    public function getApkInfo(): array
    {
        $path = public_path('downloads/lakasir-bridge.apk');
        $exists = file_exists($path);

        $size = '0 MB';
        $lastModified = '-';

        if ($exists) {
            $bytes = filesize($path);
            $size = number_format($bytes / 1048576, 2).' MB';
            $lastModified = date('d M Y, H:i', filemtime($path)).' WIB';
        }

        return [
            'exists' => $exists,
            'fileName' => 'lakasir-bridge.apk',
            'size' => $size,
            'lastModified' => $lastModified,
            'downloadUrl' => url('/downloads/lakasir-bridge.apk'),
            'setupUrl' => url('/print-client.html'),
        ];
    }

    public function download(): ?BinaryFileResponse
    {
        $path = public_path('downloads/lakasir-bridge.apk');

        if (! file_exists($path)) {
            Notification::make()
                ->title(__('File APK tidak ditemukan di server.'))
                ->danger()
                ->send();

            return null;
        }

        return response()->download($path, 'lakasir-bridge.apk', [
            'Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'no-cache, must-revalidate',
        ]);
    }
}
