<?php

use App\Models\Tenants\Category;
use App\Models\Tenants\Product;
use App\Services\Tenants\SmartProductImportService;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\RefreshDatabaseWithTenant;

uses(RefreshDatabaseWithTenant::class);

test('analyzes real POS export excel file accurately', function () {
    $samplePath = base_path('laporan_produk_2026-11-25_09-55-20_f4e7c610.xlsx');
    if (! is_file($samplePath)) {
        $this->markTestSkipped('Sample export file not present.');
    }

    $service = app(SmartProductImportService::class);
    $analysis = $service->analyze($samplePath);

    expect($analysis['header_row'])->toBe(4)
        ->and($analysis['metadata']['Outlet'] ?? null)->toBe('BERIBU RASA')
        ->and($analysis['total_products'])->toBe(134)
        ->and($analysis['new_products'])->toBe(134)
        ->and($analysis['favorite_count'])->toBe(4)
        ->and($analysis['non_stock_count'])->toBe(134)
        ->and($analysis['with_description_count'])->toBe(21)
        ->and($analysis['auto_fixes'])->toHaveCount(3)
        ->and($analysis['zero_price_products'])->toHaveCount(5);
});

test('imports real POS export excel and supports idempotent upsert', function () {
    $samplePath = base_path('laporan_produk_2026-11-25_09-55-20_f4e7c610.xlsx');
    if (! is_file($samplePath)) {
        $this->markTestSkipped('Sample export file not present.');
    }

    $service = app(SmartProductImportService::class);

    // First import: creates all 134 products and 8 categories
    $first = $service->import($samplePath, [
        'mode' => SmartProductImportService::MODE_UPSERT,
        'infer_price_from_name' => true,
        'normalize_units' => true,
        'use_sku_as_barcode' => true,
    ]);

    expect($first['created'])->toBe(134)
        ->and($first['updated'])->toBe(0)
        ->and($first['categories_created'])->toBe(8)
        ->and(Product::count())->toBe(134)
        ->and(Category::count())->toBe(8);

    // Check smart fixes applied in DB
    $perkedel = Product::where('sku', 'SPL00012')->first();
    expect($perkedel)->not->toBeNull()
        ->and((float) $perkedel->selling_price)->toBe(4000.0)
        ->and($perkedel->unit)->toBe('Porsi');

    $kentang = Product::where('sku', 'SPC05')->first();
    expect($kentang)->not->toBeNull()
        ->and($kentang->unit)->toBe('Porsi');

    $tambahanDaging = Product::where('sku', 'K07')->first();
    expect($tambahanDaging)->not->toBeNull()
        ->and((bool) $tambahanDaging->is_non_stock)->toBeTrue();

    // Second import in upsert mode: 0 created, 134 updated (no duplicates!)
    $second = $service->import($samplePath, [
        'mode' => SmartProductImportService::MODE_UPSERT,
    ]);

    expect($second['created'])->toBe(0)
        ->and($second['updated'])->toBe(134)
        ->and(Product::count())->toBe(134);
});

test('imports variants and multi-units from POS export format', function () {
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->fromArray([
        ['Export Product List'],
        ['Outlet', 'Test Cafe'],
        ['Export Date', '29/11/2026 10:00'],
        [
            'Outlet/Grup Outlet', 'Product Name', 'Variant Name 1', 'Variant Option 1',
            'Category', 'Inventory Monitor (Y/N)', 'Shown in menu (Y/N)',
            'Unit #1', 'Item Purchase Price #1', 'Item Selling Price #1', 'Item SKU #1',
            'Unit #2', 'Unit Ratio #2', 'Item Selling Price #2', 'Item SKU #2',
        ],
        ['Test Cafe', 'Kopi Susu', 'Ukuran', 'Regular', 'Minuman', 'N', 'Y', 'Cup', '8000', '18000', 'KS-REG', 'Botol 1L', '4', '65000', 'KS-1L'],
        ['Test Cafe', 'Kopi Susu', 'Ukuran', 'Large', 'Minuman', 'N', 'Y', 'Cup', '10000', '22000', 'KS-LRG', '-', '-', '-', '-'],
    ]);

    $tmpFile = sys_get_temp_dir() . '/smart_import_variant_test_' . uniqid() . '.xlsx';
    (new Xlsx($spreadsheet))->save($tmpFile);

    try {
        $service = app(SmartProductImportService::class);
        $result = $service->import($tmpFile);

        expect($result['created'])->toBe(1)
            ->and($result['variations_synced'])->toBe(1)
            ->and($result['price_units_synced'])->toBe(1);

        $product = Product::where('name', 'Kopi Susu')->first();
        expect($product)->not->toBeNull()
            ->and((float) $product->selling_price)->toBe(18000.0)
            ->and($product->priceUnits)->toHaveCount(1)
            ->and($product->priceUnits->first()->unit)->toBe('Botol 1L')
            ->and((float) $product->priceUnits->first()->selling_price)->toBe(65000.0)
            ->and($product->variations)->toHaveCount(1)
            ->and($product->variations->first()->name)->toBe('Ukuran')
            ->and($product->variations->first()->options)->toHaveCount(2);

        $largeOpt = $product->variations->first()->options->firstWhere('name', 'Large');
        expect((float) $largeOpt->price)->toBe(4000.0);
    } finally {
        @unlink($tmpFile);
    }
});
