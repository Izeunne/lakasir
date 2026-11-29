<?php

namespace App\Services\Tenants;

use App\Models\Tenants\Barcode;
use App\Models\Tenants\Category;
use App\Models\Tenants\PriceUnit;
use App\Models\Tenants\Product;
use App\Models\Tenants\ProductVariation;
use App\Models\Tenants\ProductVariationOption;
use App\Observers\ProductObserver;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

class SmartProductImportService
{
    public const MODE_UPSERT = 'upsert';
    public const MODE_SKIP = 'skip';
    public const MODE_CREATE = 'create';

    /**
     * Column alias map: canonical field => normalized header aliases.
     *
     * @var array<string, array<int, string>>
     */
    protected array $columnAliases = [
        'outlet' => ['outlet/grup outlet', 'outlet', 'grup outlet', 'cabang', 'branch'],
        'name' => ['product name', 'nama produk', 'name', 'nama', 'product', 'item name', 'nama menu', 'menu'],
        'variant_name_1' => ['variant name 1', 'nama varian 1', 'varian 1', 'variation 1'],
        'variant_option_1' => ['variant option 1', 'opsi varian 1', 'pilihan varian 1', 'option 1'],
        'variant_name_2' => ['variant name 2', 'nama varian 2', 'varian 2', 'variation 2'],
        'variant_option_2' => ['variant option 2', 'opsi varian 2', 'pilihan varian 2', 'option 2'],
        'category' => ['category', 'kategori', 'category name', 'nama kategori'],
        'department' => ['department', 'departemen', 'divisi'],
        'description' => ['product description', 'description', 'deskripsi', 'deskripsi produk', 'keterangan', 'catatan'],
        'is_favorite' => ['favorite product (y/n)', 'favorite product', 'favorite', 'favorit', 'produk favorit'],
        'show' => ['shown in menu (y/n)', 'shown in menu', 'show', 'tampil', 'tampilkan di menu', 'aktif', 'active'],
        'inventory_monitor' => ['inventory monitor (y/n)', 'inventory monitor', 'monitor stok', 'pantau stok', 'track stock'],
        'is_non_stock' => ['is_non_stock', 'non stock', 'non stok', 'tanpa stok'],
        'min_stock' => ['minimum stock', 'min stock', 'stok minimum', 'stok minimal'],
        'stock' => ['stock', 'stok', 'qty', 'jumlah stok', 'initial stock', 'stok awal'],
        'unit_1' => ['unit #1', 'unit 1', 'unit', 'satuan', 'satuan #1', 'satuan dasar'],
        'default_unit' => ['default unit', 'satuan default'],
        'basic_price_1' => ['basic price #1', 'basic price 1', 'harga dasar #1', 'harga dasar'],
        'purchase_price_1' => [
            'item purchase price #1',
            'item purchase price 1',
            'purchase price #1',
            'purchase price',
            'initial_price',
            'initial price',
            'harga beli #1',
            'harga beli',
            'harga modal',
            'hpp',
            'cost price',
            'modal',
        ],
        'selling_price_1' => [
            'item selling price #1',
            'item selling price 1',
            'selling price #1',
            'selling_price',
            'selling price',
            'harga jual #1',
            'harga jual',
            'harga',
            'price',
        ],
        'sku_1' => ['item sku #1', 'item sku 1', 'sku #1', 'sku', 'kode produk', 'kode', 'product code', 'item code'],
        'barcode' => ['barcode', 'kode barcode', 'ean', 'upc'],
        'type' => ['type', 'tipe', 'tipe produk'],
        'allow_change_price' => ['allow cashier to change price (y/n)', 'allow cashier to change price', 'ubah harga'],
        'allow_mark_unsellable' => [
            'allow cashier to mark product unsellable (y/n)',
            'allow cashier to mark product unsellable',
            'tandai habis',
        ],
        'other_price' => ['other_price', 'other price', 'harga satuan lain'],
    ];

    /**
     * Unit normalization dictionary (lowercase key => clean display label).
     *
     * @var array<string, string>
     */
    protected array $unitNormalizations = [
        'porsi' => 'Porsi',
        'pcs' => 'Pcs',
        'pc' => 'Pcs',
        'pieces' => 'Pcs',
        'piece' => 'Pcs',
        'botol' => 'Botol',
        'btl' => 'Botol',
        'cup' => 'Cup',
        'gelas' => 'Gelas',
        'gls' => 'Gelas',
        'satuan' => 'Satuan',
        'pack' => 'Pack',
        'pak' => 'Pack',
        'bungkus' => 'Bungkus',
        'bks' => 'Bungkus',
        'box' => 'Box',
        'dus' => 'Dus',
        'kotak' => 'Kotak',
        'kg' => 'Kg',
        'gr' => 'Gram',
        'gram' => 'Gram',
        'liter' => 'Liter',
        'ltr' => 'Liter',
        'ml' => 'ml',
        'slice' => 'Slice',
        'paket' => 'Paket',
        'mangkok' => 'Mangkok',
        'piring' => 'Piring',
    ];

    /**
     * Analyze a spreadsheet file without writing to the database.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function analyze(string $filePath, array $options = []): array
    {
        $parsed = $this->parseSpreadsheet($filePath, $options);
        $products = $parsed['products'];

        $existingBySku = Product::withTrashed()
            ->whereNotNull('sku')
            ->where('sku', '!=', '')
            ->get(['id', 'sku', 'name', 'category_id'])
            ->keyBy(fn (Product $p) => strtolower(trim((string) $p->sku)));

        $existingByName = Product::withTrashed()
            ->get(['id', 'sku', 'name', 'category_id'])
            ->keyBy(fn (Product $p) => strtolower(trim($p->name)));

        $existingCategories = Category::query()
            ->pluck('name')
            ->map(fn (string $n) => strtolower(trim($n)))
            ->flip()
            ->all();

        $newCount = 0;
        $updateCount = 0;
        $favoriteCount = 0;
        $hiddenCount = 0;
        $monitoredStockCount = 0;
        $nonStockCount = 0;
        $withDescriptionCount = 0;
        $withVariantsCount = 0;
        $withMultiUnitsCount = 0;
        $zeroPriceProducts = [];
        $categoriesSummary = [];

        foreach ($products as $item) {
            $skuKey = $item['sku'] !== null ? strtolower($item['sku']) : null;
            $nameKey = strtolower($item['name']);

            $isExisting = ($skuKey !== null && $existingBySku->has($skuKey)) || $existingByName->has($nameKey);
            if ($isExisting) {
                $updateCount++;
            } else {
                $newCount++;
            }

            if ($item['is_favorite']) {
                $favoriteCount++;
            }
            if (! $item['show']) {
                $hiddenCount++;
            }
            if ($item['is_non_stock']) {
                $nonStockCount++;
            } else {
                $monitoredStockCount++;
            }
            if (! empty($item['description'])) {
                $withDescriptionCount++;
            }
            if (! empty($item['variations'])) {
                $withVariantsCount++;
            }
            if (! empty($item['price_units'])) {
                $withMultiUnitsCount++;
            }
            if ((float) $item['selling_price'] <= 0) {
                $zeroPriceProducts[] = [
                    'row' => $item['row'],
                    'name' => $item['name'],
                    'sku' => $item['sku'],
                    'category' => $item['category'],
                ];
            }

            $cat = $item['category'];
            if (! isset($categoriesSummary[$cat])) {
                $categoriesSummary[$cat] = [
                    'name' => $cat,
                    'count' => 0,
                    'is_new' => ! isset($existingCategories[strtolower(trim($cat))]),
                ];
            }
            $categoriesSummary[$cat]['count']++;
        }

        return [
            'format' => $parsed['format'],
            'header_row' => $parsed['header_row'],
            'metadata' => $parsed['metadata'],
            'detected_columns' => $parsed['detected_columns'],
            'total_rows' => $parsed['total_raw_rows'],
            'total_products' => count($products),
            'new_products' => $newCount,
            'existing_products' => $updateCount,
            'categories' => array_values($categoriesSummary),
            'new_categories_count' => count(array_filter($categoriesSummary, fn (array $c) => $c['is_new'])),
            'favorite_count' => $favoriteCount,
            'hidden_count' => $hiddenCount,
            'monitored_stock_count' => $monitoredStockCount,
            'non_stock_count' => $nonStockCount,
            'with_description_count' => $withDescriptionCount,
            'with_variants_count' => $withVariantsCount,
            'with_multi_units_count' => $withMultiUnitsCount,
            'zero_price_products' => $zeroPriceProducts,
            'auto_fixes' => $parsed['auto_fixes'],
            'warnings' => $parsed['warnings'],
            'preview' => array_slice($products, 0, 12),
        ];
    }

    /**
     * Execute the smart import into the tenant database.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function import(string $filePath, array $options = []): array
    {
        $mode = $options['mode'] ?? self::MODE_UPSERT;
        $useSkuAsBarcode = (bool) ($options['use_sku_as_barcode'] ?? true);

        $parsed = $this->parseSpreadsheet($filePath, $options);
        $products = $parsed['products'];

        $hasDescription = Schema::hasColumn('products', 'description');
        $hasFavorite = Schema::hasColumn('products', 'is_favorite');
        $hasMinStock = Schema::hasColumn('products', 'min_stock');
        $hasAllowChangePrice = Schema::hasColumn('products', 'allow_change_price');
        $hasAllowMarkUnsellable = Schema::hasColumn('products', 'allow_mark_unsellable');

        $stats = [
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'categories_created' => 0,
            'price_units_synced' => 0,
            'variations_synced' => 0,
            'auto_fixes' => count($parsed['auto_fixes']),
            'warnings' => $parsed['warnings'],
            'errors' => [],
        ];

        // Preload categories (case-insensitive map)
        $categoryCache = [];
        foreach (Category::query()->get() as $cat) {
            $categoryCache[strtolower(trim($cat->name))] = $cat;
        }

        try {
            DB::beginTransaction();

            foreach ($products as $item) {
                // 1. Resolve or create Category (case-insensitive)
                $catName = $item['category'];
                $catKey = strtolower(trim($catName));
                if (! isset($categoryCache[$catKey])) {
                    $category = Category::create(['name' => $catName]);
                    $categoryCache[$catKey] = $category;
                    $stats['categories_created']++;
                } else {
                    $category = $categoryCache[$catKey];
                }

                // 2. Locate existing product (by SKU first, then Name + Category, then Name)
                $existing = $this->findExistingProduct($item['sku'], $item['name'], $category->id);

                if ($existing && $mode === self::MODE_SKIP) {
                    $stats['skipped']++;

                    continue;
                }

                // 3. Build product payload
                $payload = [
                    'category_id' => $category->id,
                    'name' => $item['name'],
                    'unit' => $item['unit'],
                    'sku' => $item['sku'],
                    'stock' => $item['stock'],
                    'is_non_stock' => $item['is_non_stock'],
                    'initial_price' => $item['initial_price'],
                    'selling_price' => $item['selling_price'],
                    'type' => $item['type'],
                    'show' => $item['show'],
                ];

                if ($hasDescription) {
                    $payload['description'] = $item['description'];
                }
                if ($hasFavorite) {
                    $payload['is_favorite'] = $item['is_favorite'];
                }
                if ($hasMinStock) {
                    $payload['min_stock'] = $item['min_stock'];
                }
                if ($hasAllowChangePrice) {
                    $payload['allow_change_price'] = $item['allow_change_price'];
                }
                if ($hasAllowMarkUnsellable) {
                    $payload['allow_mark_unsellable'] = $item['allow_mark_unsellable'];
                }

                // Determine primary barcode code
                $primaryBarcodeCode = $item['barcode'];
                if (empty($primaryBarcodeCode) && $useSkuAsBarcode && ! empty($item['sku'])) {
                    $primaryBarcodeCode = $item['sku'];
                }

                if ($existing && $mode === self::MODE_UPSERT) {
                    if ($existing->trashed()) {
                        $existing->restore();
                    }

                    // Keep existing stock if the import does not track stock or stock is 0 while existing has stock
                    if ($item['stock'] <= 0 && (float) $existing->stock > 0 && ! $item['is_non_stock']) {
                        unset($payload['stock']);
                    }

                    $existing->update($payload);
                    $product = $existing;
                    $stats['updated']++;
                } else {
                    // Prevent ProductObserver from creating a random barcode if we have a valid unique one
                    $canAssignPrimaryBarcode = ! empty($primaryBarcodeCode)
                        && ! Barcode::codeExists($primaryBarcodeCode);

                    if ($canAssignPrimaryBarcode) {
                        ProductObserver::setTempBarcodesData([
                            ['code' => $primaryBarcodeCode, 'type' => 'primary', 'is_active' => true],
                        ]);
                    }

                    /** @var Product $product */
                    $product = Product::create($payload);

                    if ($canAssignPrimaryBarcode) {
                        $product->barcodes()->create([
                            'code' => $primaryBarcodeCode,
                            'type' => 'primary',
                            'description' => 'Imported via Smart Import',
                            'is_active' => true,
                        ]);
                    }

                    $stats['created']++;
                }

                // 4. Sync primary barcode on update if missing and unique
                if ($existing && $mode === self::MODE_UPSERT && ! empty($primaryBarcodeCode)) {
                    $hasPrimary = $product->barcodes()->where('code', $primaryBarcodeCode)->exists();
                    if (! $hasPrimary && ! Barcode::codeExists($primaryBarcodeCode)) {
                        $product->barcodes()->create([
                            'code' => $primaryBarcodeCode,
                            'type' => $product->barcodes()->where('type', 'primary')->exists() ? 'secondary' : 'primary',
                            'description' => 'Imported via Smart Import',
                            'is_active' => true,
                        ]);
                    }
                }

                // 5. Sync Multi-Units (PriceUnit) & secondary unit barcodes
                if (! empty($item['price_units'])) {
                    foreach ($item['price_units'] as $pu) {
                        PriceUnit::updateOrCreate(
                            [
                                'product_id' => $product->id,
                                'unit' => $pu['unit'],
                            ],
                            [
                                'selling_price' => $pu['selling_price'],
                                'stock' => $pu['ratio'],
                            ]
                        );
                        $stats['price_units_synced']++;

                        if (! empty($pu['sku']) && ! Barcode::codeExists($pu['sku'])) {
                            $product->barcodes()->create([
                                'code' => $pu['sku'],
                                'type' => 'secondary',
                                'description' => 'Unit: ' . $pu['unit'],
                                'is_active' => true,
                            ]);
                        }
                    }
                }

                // 6. Sync Variations (ProductVariation + ProductVariationOption)
                if (! empty($item['variations'])) {
                    $sortVar = 0;
                    foreach ($item['variations'] as $variationName => $optionsList) {
                        $variation = ProductVariation::updateOrCreate(
                            [
                                'product_id' => $product->id,
                                'name' => $variationName,
                            ],
                            [
                                'type' => 'single',
                                'is_required' => true,
                                'min' => 1,
                                'max' => 1,
                                'sort_order' => $sortVar++,
                            ]
                        );

                        $sortOpt = 0;
                        foreach ($optionsList as $optName => $optData) {
                            ProductVariationOption::updateOrCreate(
                                [
                                    'product_variation_id' => $variation->id,
                                    'name' => $optName,
                                ],
                                [
                                    'price' => max(0, (float) ($optData['price_delta'] ?? 0)),
                                    'is_default' => $sortOpt === 0,
                                    'sort_order' => $sortOpt++,
                                ]
                            );
                        }

                        $stats['variations_synced']++;
                    }
                }
            }

            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return $stats;
    }

    /**
     * Parse the Excel/CSV file into normalized product structures.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    protected function parseSpreadsheet(string $filePath, array $options = []): array
    {
        $inferPriceFromName = (bool) ($options['infer_price_from_name'] ?? true);
        $normalizeUnits = (bool) ($options['normalize_units'] ?? true);

        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getActiveSheet();
        $rows = $sheet->toArray(null, true, true, false);

        if (empty($rows)) {
            throw new Exception('File Excel/CSV kosong dan tidak memiliki data.');
        }

        // 1. Detect header row automatically (scan first 25 rows)
        $headerIndex = $this->detectHeaderRowIndex($rows);
        if ($headerIndex === null) {
            throw new Exception(
                'Header kolom tidak ditemukan. Pastikan file memiliki kolom "Product Name" / "Nama Produk" / "Name".'
            );
        }

        // 2. Extract metadata from rows above the header (e.g. Outlet, Export Date)
        $metadata = $this->extractMetadata(array_slice($rows, 0, $headerIndex));

        // 3. Build column index map from header row
        $rawHeaders = $rows[$headerIndex];
        $colMap = $this->mapHeaderColumns($rawHeaders);
        $multiUnitCols = $this->mapMultiUnitColumns($rawHeaders);

        $isPosExportFormat = isset($colMap['outlet']) || ! empty($multiUnitCols) || $headerIndex > 0;
        $formatLabel = $isPosExportFormat
            ? 'Format Export Produk POS (Header di Baris #' . ($headerIndex + 1) . ')'
            : 'Format Tabel Standar (Header di Baris #' . ($headerIndex + 1) . ')';

        $autoFixes = [];
        $warnings = [];
        $groupedProducts = [];
        $totalRawRows = 0;

        for ($i = $headerIndex + 1; $i < count($rows); $i++) {
            $row = $rows[$i];
            $excelRowNumber = $i + 1;

            $name = $this->cleanString($this->getCell($row, $colMap, 'name'));
            if ($name === null) {
                continue; // Skip blank / trailing rows
            }

            $totalRawRows++;

            // Category (fallback to Department, then Uncategorized)
            $category = $this->cleanString($this->getCell($row, $colMap, 'category'))
                ?? $this->cleanString($this->getCell($row, $colMap, 'department'))
                ?? 'Uncategorized';

            $description = $this->cleanString($this->getCell($row, $colMap, 'description'));
            $sku = $this->cleanString($this->getCell($row, $colMap, 'sku_1'));
            $barcode = $this->cleanString($this->getCell($row, $colMap, 'barcode'));

            // Flags (Y/N or boolean)
            $isFavorite = $this->parseYesNo($this->getCell($row, $colMap, 'is_favorite'), false);
            $show = $this->parseYesNo($this->getCell($row, $colMap, 'show'), true);
            $allowChangePrice = $this->parseYesNo($this->getCell($row, $colMap, 'allow_change_price'), false);
            $allowMarkUnsellable = $this->parseYesNo($this->getCell($row, $colMap, 'allow_mark_unsellable'), false);

            // Inventory Monitor (Y/N) -> inverse of is_non_stock
            $rawInvMonitor = $this->getCell($row, $colMap, 'inventory_monitor');
            $rawNonStock = $this->getCell($row, $colMap, 'is_non_stock');
            if ($this->cleanString($rawInvMonitor) !== null) {
                $isNonStock = ! $this->parseYesNo($rawInvMonitor, true);
            } elseif ($this->cleanString($rawNonStock) !== null) {
                $isNonStock = $this->parseYesNo($rawNonStock, false);
            } else {
                $isNonStock = false;
            }

            // Stock & Minimum Stock
            $minStock = $this->parseNumber($this->getCell($row, $colMap, 'min_stock'));
            $stock = $this->parseNumber($this->getCell($row, $colMap, 'stock')) ?? 0.0;

            // Unit #1 (fallback to Default Unit, then Pcs) + Smart Normalization
            $rawUnit = $this->cleanString($this->getCell($row, $colMap, 'unit_1'))
                ?? $this->cleanString($this->getCell($row, $colMap, 'default_unit'))
                ?? 'Pcs';

            $unit = $this->normalizeUnit($rawUnit, $category, $normalizeUnits, $excelRowNumber, $name, $autoFixes);

            // Prices
            $basicPrice = $this->parseNumber($this->getCell($row, $colMap, 'basic_price_1'));
            $purchasePrice = $this->parseNumber($this->getCell($row, $colMap, 'purchase_price_1'));
            $sellingPrice = $this->parseNumber($this->getCell($row, $colMap, 'selling_price_1'));

            $initialPrice = $purchasePrice ?? $basicPrice ?? 0.0;

            if ($sellingPrice === null) {
                if ($basicPrice !== null && $basicPrice > 0) {
                    $sellingPrice = $basicPrice;
                } elseif ($inferPriceFromName) {
                    $inferred = $this->inferPriceFromProductName($name);
                    if ($inferred !== null) {
                        $sellingPrice = $inferred;
                        $autoFixes[] = "Baris #{$excelRowNumber} ({$name}): Harga jual kosong ('-'), otomatis terdeteksi Rp "
                            . number_format($inferred, 0, ',', '.') . ' dari nama produk.';
                    } else {
                        $sellingPrice = 0.0;
                    }
                } else {
                    $sellingPrice = 0.0;
                }
            }

            // Ensure initial_price does not exceed selling_price if selling_price > 0
            if ($sellingPrice > 0 && $initialPrice > $sellingPrice) {
                $warnings[] = "Baris #{$excelRowNumber} ({$name}): Harga beli (" . number_format($initialPrice, 0, ',', '.')
                    . ') lebih besar dari harga jual (' . number_format($sellingPrice, 0, ',', '.') . ').';
            }

            $type = $this->cleanString($this->getCell($row, $colMap, 'type')) ?? 'product';
            if (! in_array(strtolower($type), ['product', 'service'], true)) {
                $type = 'product';
            }

            // Multi-Units (#2..#5 + legacy other_price)
            $priceUnits = $this->extractMultiUnits($row, $multiUnitCols, $normalizeUnits, $category);
            $otherPriceRaw = $this->cleanString($this->getCell($row, $colMap, 'other_price'));
            if ($otherPriceRaw !== null) {
                $parts = array_map('trim', explode(',', $otherPriceRaw));
                if (count($parts) >= 2 && is_numeric($parts[0])) {
                    $priceUnits[] = [
                        'unit' => $parts[1],
                        'ratio' => isset($parts[2]) && is_numeric($parts[2]) ? (float) $parts[2] : 1.0,
                        'selling_price' => (float) $parts[0],
                        'sku' => null,
                    ];
                }
            }

            // Variants (Variant Name 1 / Option 1, Variant Name 2 / Option 2)
            $vName1 = $this->cleanString($this->getCell($row, $colMap, 'variant_name_1'));
            $vOpt1 = $this->cleanString($this->getCell($row, $colMap, 'variant_option_1'));
            $vName2 = $this->cleanString($this->getCell($row, $colMap, 'variant_name_2'));
            $vOpt2 = $this->cleanString($this->getCell($row, $colMap, 'variant_option_2'));
            $hasVariant = ($vName1 !== null && $vOpt1 !== null) || ($vName2 !== null && $vOpt2 !== null);

            // Group key: if product has variants, group rows by lowercase(name + category); otherwise unique per row
            $groupKey = $hasVariant
                ? 'var::' . strtolower($name . '|' . $category)
                : 'row::' . $excelRowNumber;

            if (! isset($groupedProducts[$groupKey])) {
                $groupedProducts[$groupKey] = [
                    'row' => $excelRowNumber,
                    'name' => $name,
                    'category' => $category,
                    'description' => $description,
                    'sku' => $sku,
                    'barcode' => $barcode,
                    'unit' => $unit,
                    'stock' => $stock,
                    'min_stock' => $minStock,
                    'is_non_stock' => $isNonStock,
                    'initial_price' => $initialPrice,
                    'selling_price' => $sellingPrice,
                    'type' => strtolower($type),
                    'show' => $show,
                    'is_favorite' => $isFavorite,
                    'allow_change_price' => $allowChangePrice,
                    'allow_mark_unsellable' => $allowMarkUnsellable,
                    'price_units' => $priceUnits,
                    'variations' => [],
                    '_variant_prices' => [],
                ];
            } else {
                // Keep minimum selling price as base price for variant parent product
                if ($sellingPrice > 0 && ($groupedProducts[$groupKey]['selling_price'] <= 0 || $sellingPrice < $groupedProducts[$groupKey]['selling_price'])) {
                    $groupedProducts[$groupKey]['selling_price'] = $sellingPrice;
                }
            }

            if ($vName1 !== null && $vOpt1 !== null) {
                $groupedProducts[$groupKey]['_variant_prices'][$vName1][$vOpt1] = $sellingPrice;
            }
            if ($vName2 !== null && $vOpt2 !== null) {
                $groupedProducts[$groupKey]['_variant_prices'][$vName2][$vOpt2] = $sellingPrice;
            }
        }

        // Compute variation option price deltas relative to base product selling_price
        foreach ($groupedProducts as &$productItem) {
            if (! empty($productItem['_variant_prices'])) {
                $basePrice = (float) $productItem['selling_price'];
                foreach ($productItem['_variant_prices'] as $varName => $opts) {
                    foreach ($opts as $optName => $optPrice) {
                        $productItem['variations'][$varName][$optName] = [
                            'price_delta' => max(0, (float) $optPrice - $basePrice),
                        ];
                    }
                }
            }
            unset($productItem['_variant_prices']);
        }
        unset($productItem);

        return [
            'format' => $formatLabel,
            'header_row' => $headerIndex + 1,
            'metadata' => $metadata,
            'detected_columns' => array_keys($colMap),
            'total_raw_rows' => $totalRawRows,
            'products' => array_values($groupedProducts),
            'auto_fixes' => $autoFixes,
            'warnings' => $warnings,
        ];
    }

    /**
     * Scan the first 25 rows to locate the actual column header row.
     *
     * @param  array<int, array<int, mixed>>  $rows
     */
    protected function detectHeaderRowIndex(array $rows): ?int
    {
        $maxScan = min(25, count($rows));
        $bestIndex = null;
        $bestScore = 0;

        for ($i = 0; $i < $maxScan; $i++) {
            $mapped = $this->mapHeaderColumns($rows[$i]);
            $score = count($mapped);

            if (isset($mapped['name']) && $score > $bestScore) {
                $bestScore = $score;
                $bestIndex = $i;
            }
        }

        return $bestScore >= 2 ? $bestIndex : null;
    }

    /**
     * Extract key-value metadata from rows above the header row.
     *
     * @param  array<int, array<int, mixed>>  $metaRows
     * @return array<string, string>
     */
    protected function extractMetadata(array $metaRows): array
    {
        $meta = [];
        foreach ($metaRows as $row) {
            $nonEmpty = array_values(array_filter(
                array_map(fn ($v) => trim((string) ($v ?? '')), $row),
                fn (string $v) => $v !== ''
            ));

            if (count($nonEmpty) >= 2) {
                $meta[$nonEmpty[0]] = $nonEmpty[1];
            } elseif (count($nonEmpty) === 1 && ! isset($meta['Judul'])) {
                $meta['Judul'] = $nonEmpty[0];
            }
        }

        return $meta;
    }

    /**
     * Map canonical field names to 0-based column indices.
     *
     * @param  array<int, mixed>  $headerRow
     * @return array<string, int>
     */
    protected function mapHeaderColumns(array $headerRow): array
    {
        $map = [];
        foreach ($headerRow as $colIndex => $rawHeader) {
            $normalized = $this->normalizeHeader($rawHeader);
            if ($normalized === '') {
                continue;
            }

            foreach ($this->columnAliases as $canonical => $aliases) {
                if (isset($map[$canonical])) {
                    continue;
                }
                if (in_array($normalized, $aliases, true)) {
                    $map[$canonical] = (int) $colIndex;
                    break;
                }
            }
        }

        return $map;
    }

    /**
     * Map multi-unit columns (#2 through #5).
     *
     * @param  array<int, mixed>  $headerRow
     * @return array<int, array<string, int>>
     */
    protected function mapMultiUnitColumns(array $headerRow): array
    {
        $units = [];
        foreach ($headerRow as $colIndex => $rawHeader) {
            $normalized = $this->normalizeHeader($rawHeader);
            if (preg_match('/^(unit|unit ratio|basic price|item purchase price|item selling price|item sku)\s*#?([2-5])$/', $normalized, $matches)) {
                $field = str_replace(' ', '_', $matches[1]);
                $slot = (int) $matches[2];
                $units[$slot][$field] = (int) $colIndex;
            }
        }

        ksort($units);

        return $units;
    }

    /**
     * Extract Unit #2..#5 rows as PriceUnit arrays.
     *
     * @param  array<int, mixed>  $row
     * @param  array<int, array<string, int>>  $multiUnitCols
     * @return array<int, array<string, mixed>>
     */
    protected function extractMultiUnits(
        array $row,
        array $multiUnitCols,
        bool $normalizeUnits,
        string $category
    ): array {
        $result = [];
        $dummyFixes = [];

        foreach ($multiUnitCols as $slot => $cols) {
            if (! isset($cols['unit'])) {
                continue;
            }

            $rawUnit = $this->cleanString($row[$cols['unit']] ?? null);
            if ($rawUnit === null) {
                continue;
            }

            $ratio = isset($cols['unit_ratio']) ? ($this->parseNumber($row[$cols['unit_ratio']] ?? null) ?? 1.0) : 1.0;
            $sellingPrice = isset($cols['item_selling_price'])
                ? ($this->parseNumber($row[$cols['item_selling_price']] ?? null) ?? 0.0)
                : 0.0;
            $sku = isset($cols['item_sku']) ? $this->cleanString($row[$cols['item_sku']] ?? null) : null;

            $result[] = [
                'unit' => $this->normalizeUnit($rawUnit, $category, $normalizeUnits, 0, '', $dummyFixes),
                'ratio' => max(0.01, $ratio),
                'selling_price' => max(0.0, $sellingPrice),
                'sku' => $sku,
            ];
        }

        return $result;
    }

    protected function normalizeHeader(mixed $value): string
    {
        $str = strtolower(trim((string) ($value ?? '')));

        return preg_replace('/\s+/', ' ', $str) ?? '';
    }

    protected function getCell(array $row, array $colMap, string $field): mixed
    {
        if (! isset($colMap[$field])) {
            return null;
        }

        return $row[$colMap[$field]] ?? null;
    }

    protected function cleanString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $str = trim((string) $value);
        if ($str === '' || $str === '-' || strtolower($str) === 'n/a' || strtolower($str) === 'null') {
            return null;
        }

        return $str;
    }

    protected function parseYesNo(mixed $value, bool $default = false): bool
    {
        $clean = $this->cleanString($value);
        if ($clean === null) {
            return $default;
        }

        $lower = strtolower($clean);
        if (in_array($lower, ['y', 'yes', 'ya', '1', 'true', 'aktif', 'active'], true)) {
            return true;
        }
        if (in_array($lower, ['n', 'no', 'tidak', '0', 'false', 'nonaktif', 'inactive'], true)) {
            return false;
        }

        return $default;
    }

    protected function parseNumber(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        $clean = $this->cleanString($value);
        if ($clean === null) {
            return null;
        }

        // Remove currency symbols and spaces
        $stripped = preg_replace('/[^0-9.,\-]/', '', $clean) ?? '';
        if ($stripped === '' || $stripped === '-') {
            return null;
        }

        // Handle Indonesian thousand separators like "15.000" or "15.000,50"
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $stripped)) {
            $stripped = str_replace('.', '', $stripped);
            $stripped = str_replace(',', '.', $stripped);
        } elseif (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $stripped)) {
            $stripped = str_replace(',', '', $stripped);
        } else {
            $stripped = str_replace(',', '.', $stripped);
        }

        return is_numeric($stripped) ? (float) $stripped : null;
    }

    /**
     * Infer price from product names such as "PERKEDEL KENTANG 4K" -> 4000.
     */
    protected function inferPriceFromProductName(string $name): ?float
    {
        if (preg_match('/\b(\d+(?:[.,]\d+)?)\s*k\b/i', $name, $matches)) {
            $num = (float) str_replace(',', '.', $matches[1]);
            if ($num > 0 && $num <= 9999) {
                return $num * 1000.0;
            }
        }

        return null;
    }

    /**
     * Normalize unit casing and repair accidental numeric units (e.g., "15000", "1").
     *
     * @param  array<int, string>  $autoFixes
     */
    protected function normalizeUnit(
        string $rawUnit,
        string $category,
        bool $enabled,
        int $rowNumber,
        string $productName,
        array &$autoFixes
    ): string {
        $trimmed = trim($rawUnit);

        if (! $enabled) {
            return $trimmed !== '' ? $trimmed : 'Pcs';
        }

        // Repair purely numeric units (e.g. "15000" or "1")
        if (is_numeric(str_replace(['.', ','], '', $trimmed))) {
            $isDrink = (bool) preg_match('/(minuman|jus|drink|beverage|kopi|teh|bukosu)/i', $category);
            $isFood = (bool) preg_match('/(menu|lauk|makanan|paket|snack|food)/i', $category);
            $replacement = $isDrink ? 'Gelas' : ($isFood ? 'Porsi' : 'Pcs');

            if ($rowNumber > 0) {
                $autoFixes[] = "Baris #{$rowNumber} ({$productName}): Satuan tidak valid ('{$trimmed}'), otomatis diperbaiki menjadi '{$replacement}'.";
            }

            return $replacement;
        }

        $lower = strtolower($trimmed);
        if (isset($this->unitNormalizations[$lower])) {
            return $this->unitNormalizations[$lower];
        }

        return Str::title($lower);
    }

    protected function findExistingProduct(?string $sku, string $name, int $categoryId): ?Product
    {
        if ($sku !== null && $sku !== '') {
            $bySku = Product::withTrashed()
                ->whereRaw('LOWER(sku) = ?', [strtolower($sku)])
                ->first();
            if ($bySku) {
                return $bySku;
            }
        }

        $byNameAndCategory = Product::withTrashed()
            ->where('category_id', $categoryId)
            ->whereRaw('LOWER(name) = ?', [strtolower($name)])
            ->first();

        if ($byNameAndCategory) {
            return $byNameAndCategory;
        }

        return Product::withTrashed()
            ->whereRaw('LOWER(name) = ?', [strtolower($name)])
            ->first();
    }
}
