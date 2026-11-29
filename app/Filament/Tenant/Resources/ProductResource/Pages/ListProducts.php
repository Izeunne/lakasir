<?php

namespace App\Filament\Tenant\Resources\ProductResource\Pages;

use App\Features\ProductImport;
use App\Filament\Tenant\Resources\ProductResource;
use App\Services\Tenants\SmartProductImportService;
use Filament\Actions;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
            Action::make('import-product')
                ->label(__('Import Produk Pintar'))
                ->icon('heroicon-o-sparkles')
                ->color('success')
                ->modalHeading(__('Import Produk Pintar (Excel / CSV)'))
                ->modalDescription(__('Otomatis mendeteksi format export POS (termasuk baris metadata & header), kategori, SKU, satuan, varian, multi-satuan, stok, serta merapikan anomali data secara otomatis.'))
                ->modalWidth('4xl')
                ->modalSubmitActionLabel(__('Jalankan Import Sekarang'))
                ->visible(feature(ProductImport::class))
                ->form([
                    FileUpload::make('attachment')
                        ->label(__('File Excel / CSV Produk'))
                        ->disk(config('filesystems.upload_disk'))
                        ->directory('imports/products')
                        ->acceptedFileTypes([
                            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            'application/vnd.ms-excel',
                            'text/csv',
                            'text/plain',
                            'application/csv',
                        ])
                        ->helperText(__('Mendukung format .xlsx, .xls, dan .csv (termasuk laporan export produk POS langsung tanpa perlu edit header).'))
                        ->required()
                        ->live(),

                    Section::make(__('Pengaturan Import Pintar'))
                        ->collapsible()
                        ->schema([
                            Radio::make('mode')
                                ->label(__('Penanganan Produk yang Sudah Ada (Berdasarkan SKU / Nama)'))
                                ->options([
                                    SmartProductImportService::MODE_UPSERT => __('Update produk yang sudah ada & tambahkan yang baru (Direkomendasikan)'),
                                    SmartProductImportService::MODE_SKIP => __('Lewati produk yang sudah ada (hanya tambah produk baru)'),
                                    SmartProductImportService::MODE_CREATE => __('Tambahkan semua baris sebagai produk baru'),
                                ])
                                ->default(SmartProductImportService::MODE_UPSERT)
                                ->live(),

                            Grid::make(3)
                                ->schema([
                                    Toggle::make('infer_price_from_name')
                                        ->label(__('Deteksi harga dari nama'))
                                        ->helperText(__('Contoh: "PERKEDEL 4K" -> Rp 4.000 jika harga kosong'))
                                        ->default(true)
                                        ->live(),

                                    Toggle::make('normalize_units')
                                        ->label(__('Rapikan satuan otomatis'))
                                        ->helperText(__('Perbaiki satuan angka (misal "15000") & seragamkan huruf'))
                                        ->default(true)
                                        ->live(),

                                    Toggle::make('use_sku_as_barcode')
                                        ->label(__('SKU sebagai Barcode utama'))
                                        ->helperText(__('Gunakan SKU sebagai barcode jika kolom Barcode kosong'))
                                        ->default(true)
                                        ->live(),
                                ]),
                        ]),

                    Placeholder::make('smart_preview')
                        ->label(__('Analisis & Pratinjau Otomatis'))
                        ->content(function (Get $get): HtmlString {
                            $attachment = $get('attachment');
                            if (empty($attachment)) {
                                return new HtmlString(
                                    view('filament.tenant.components.smart-import-preview', [
                                        'analysis' => null,
                                        'error' => null,
                                    ])->render()
                                );
                            }

                            $resolved = $this->resolveUploadedFilePath($attachment);
                            if (! $resolved['path'] || ! is_file($resolved['path'])) {
                                return new HtmlString(
                                    view('filament.tenant.components.smart-import-preview', [
                                        'analysis' => null,
                                        'error' => null,
                                    ])->render()
                                );
                            }

                            try {
                                $service = app(SmartProductImportService::class);
                                $analysis = $service->analyze($resolved['path'], [
                                    'infer_price_from_name' => (bool) $get('infer_price_from_name'),
                                    'normalize_units' => (bool) $get('normalize_units'),
                                    'use_sku_as_barcode' => (bool) $get('use_sku_as_barcode'),
                                ]);

                                return new HtmlString(
                                    view('filament.tenant.components.smart-import-preview', [
                                        'analysis' => $analysis,
                                        'error' => null,
                                    ])->render()
                                );
                            } catch (Throwable $e) {
                                return new HtmlString(
                                    view('filament.tenant.components.smart-import-preview', [
                                        'analysis' => null,
                                        'error' => $e->getMessage(),
                                    ])->render()
                                );
                            } finally {
                                if ($resolved['is_temp'] && $resolved['path'] && is_file($resolved['path'])) {
                                    @unlink($resolved['path']);
                                }
                            }
                        }),
                ])
                ->action(function (array $data): void {
                    $resolved = $this->resolveUploadedFilePath($data['attachment'] ?? null);

                    if (! $resolved['path'] || ! is_file($resolved['path'])) {
                        Notification::make()
                            ->title(__('File import tidak ditemukan'))
                            ->danger()
                            ->send();

                        return;
                    }

                    try {
                        $service = app(SmartProductImportService::class);
                        $result = $service->import($resolved['path'], [
                            'mode' => $data['mode'] ?? SmartProductImportService::MODE_UPSERT,
                            'infer_price_from_name' => (bool) ($data['infer_price_from_name'] ?? true),
                            'normalize_units' => (bool) ($data['normalize_units'] ?? true),
                            'use_sku_as_barcode' => (bool) ($data['use_sku_as_barcode'] ?? true),
                        ]);

                        $summaryParts = [
                            $result['created'] . ' produk baru dibuat',
                            $result['updated'] . ' diperbarui',
                        ];

                        if ($result['skipped'] > 0) {
                            $summaryParts[] = $result['skipped'] . ' dilewati';
                        }
                        if ($result['categories_created'] > 0) {
                            $summaryParts[] = $result['categories_created'] . ' kategori baru';
                        }
                        if ($result['variations_synced'] > 0) {
                            $summaryParts[] = $result['variations_synced'] . ' variasi';
                        }
                        if ($result['price_units_synced'] > 0) {
                            $summaryParts[] = $result['price_units_synced'] . ' multi-satuan';
                        }
                        if ($result['auto_fixes'] > 0) {
                            $summaryParts[] = $result['auto_fixes'] . ' auto-perbaikan';
                        }

                        Notification::make()
                            ->title(__('Import Produk Pintar Berhasil'))
                            ->body(implode(' • ', $summaryParts))
                            ->success()
                            ->duration(8000)
                            ->send();
                    } catch (Throwable $e) {
                        Notification::make()
                            ->title(__('Gagal mengimport produk'))
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    } finally {
                        if ($resolved['is_temp'] && $resolved['path'] && is_file($resolved['path'])) {
                            @unlink($resolved['path']);
                        }
                    }
                }),
        ];
    }

    /**
     * Resolve either a Livewire TemporaryUploadedFile or a stored disk path to a local readable path.
     *
     * @return array{path: ?string, is_temp: bool}
     */
    protected function resolveUploadedFilePath(mixed $attachment): array
    {
        if (is_array($attachment)) {
            $attachment = reset($attachment);
        }

        if ($attachment instanceof TemporaryUploadedFile) {
            return [
                'path' => $attachment->getRealPath() ?: null,
                'is_temp' => false,
            ];
        }

        if (! is_string($attachment) || $attachment === '') {
            return ['path' => null, 'is_temp' => false];
        }

        $uploadDisk = config('filesystems.upload_disk');
        $driver = config('filesystems.disks.' . $uploadDisk . '.driver');

        if ($driver === 'local' || $driver === 'public') {
            return [
                'path' => Storage::disk($uploadDisk)->path($attachment),
                'is_temp' => false,
            ];
        }

        if (! Storage::disk($uploadDisk)->exists($attachment)) {
            return ['path' => null, 'is_temp' => false];
        }

        $ext = pathinfo($attachment, PATHINFO_EXTENSION) ?: 'xlsx';
        $tmpPath = sys_get_temp_dir() . '/lakasir_smart_import_' . uniqid() . '.' . $ext;
        file_put_contents($tmpPath, Storage::disk($uploadDisk)->get($attachment));

        return [
            'path' => $tmpPath,
            'is_temp' => true,
        ];
    }

    protected function getRedirectUrl(): string
    {
        return '/member/products';
    }
}
