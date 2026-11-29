<?php

namespace App\Services;

use App\Models\Tenants\About;
use App\Models\Tenants\CartDraft;
use App\Models\Tenants\Category;
use App\Models\Tenants\MobilePrinter;
use App\Models\Tenants\Printer;
use App\Models\Tenants\PrintQueue;
use App\Models\Tenants\Selling;
use App\Models\Tenants\Setting;
use Illuminate\Support\Collection;

class PrintBridgeService
{
    /**
     * Sync connected printers reported by the mobile app.
     */
    public static function syncMobilePrinters(
        array $printers,
        int $outletId = 1,
        ?string $deviceModel = null,
        bool $markOthersDisconnected = true
    ): Collection {
        $activeDeviceIds = [];

        foreach ($printers as $item) {
            $deviceId = trim((string) ($item['device_id'] ?? $item['id'] ?? $item['address'] ?? ''));
            if ($deviceId === '') {
                continue;
            }

            $activeDeviceIds[] = $deviceId;
            $deviceName = trim((string) ($item['device_name'] ?? $item['name'] ?? $deviceId));
            $connectionType = strtolower((string) ($item['connection_type'] ?? $item['type'] ?? 'bluetooth'));
            $address = $item['address'] ?? $deviceId;
            $rawPaperWidth = $item['paper_width'] ?? '58mm';
            $paperWidth = in_array($rawPaperWidth, ['58mm', '80mm'], true)
                ? $rawPaperWidth
                : '58mm';
            $isConnected = isset($item['is_connected']) ? (bool) $item['is_connected'] : true;

            $mobilePrinter = MobilePrinter::updateOrCreate(
                [
                    'outlet_id' => $outletId,
                    'device_id' => $deviceId,
                ],
                [
                    'device_name' => $deviceName,
                    'connection_type' => $connectionType,
                    'address' => $address,
                    'paper_width' => $paperWidth,
                    'device_model' => $deviceModel,
                    'is_connected' => $isConnected,
                    'last_seen_at' => now(),
                ]
            );

            // Otomatis sinkronkan atau buat data ke Station Printer di database agar pengguna tidak perlu add manual
            $station = Printer::where('device_id', $deviceId)->first();
            if (! $station) {
                // Tentukan peran printer cerdas (Kasir atau Checker Dapur/Bar)
                $isKitchenOrBar = (bool) preg_match('/(dapur|kitchen|bar|minuman|drink|checker)/i', $deviceName . ' ' . $deviceId);
                $showPrice = ! $isKitchenOrBar;

                $categoryIds = [];
                $printAllCategories = true;
                if ($isKitchenOrBar) {
                    $printAllCategories = false;
                    if (preg_match('/(minuman|bar|drink)/i', $deviceName . ' ' . $deviceId)) {
                        $cat = Category::where('name', 'like', '%minuman%')->first();
                        if ($cat) {
                            $categoryIds = [(int) $cat->id];
                        }
                    } elseif (preg_match('/(dapur|kitchen|makanan|food)/i', $deviceName . ' ' . $deviceId)) {
                        $cat = Category::where('name', 'like', '%makanan%')->first();
                        if ($cat) {
                            $categoryIds = [(int) $cat->id];
                        }
                    }
                    if (empty($categoryIds)) {
                        $printAllCategories = true;
                    }
                }

                Printer::create([
                    'name' => $deviceName,
                    'driver' => $connectionType,
                    'device_id' => $deviceId,
                    'device_name' => $deviceName,
                    'connection_type' => $connectionType,
                    'paper_width' => $paperWidth,
                    'print_all_categories' => $printAllCategories,
                    'category_ids' => $categoryIds,
                    'show_price' => $showPrice,
                    'show_header' => true,
                    'print_on_draft' => $isKitchenOrBar || Printer::count() === 0,
                    'copies' => 1,
                    'is_active' => true,
                ]);
            } else {
                $station->update([
                    'device_name' => $mobilePrinter->device_name,
                    'connection_type' => $mobilePrinter->connection_type,
                    'paper_width' => $paperWidth,
                    'is_active' => true,
                ]);
            }
        }

        if ($markOthersDisconnected) {
            $boundStationDeviceIds = Printer::pluck('device_id')->filter()->all();

            // Hapus printer mobile yang tidak dikirim lagi oleh mobile app dan tidak terikat pada station printer aktif
            MobilePrinter::where('outlet_id', $outletId)
                ->when(!empty($activeDeviceIds), fn ($q) => $q->whereNotIn('device_id', $activeDeviceIds))
                ->whereNotIn('device_id', $boundStationDeviceIds)
                ->delete();

            MobilePrinter::where('outlet_id', $outletId)
                ->when(!empty($activeDeviceIds), fn ($q) => $q->whereNotIn('device_id', $activeDeviceIds))
                ->update(['is_connected' => false]);
        }

        return MobilePrinter::where('outlet_id', $outletId)
            ->where('is_connected', true)
            ->orderBy('device_name')
            ->get();
    }

    /**
     * Route a Selling transaction to all active configured printers based on category & price rules.
     *
     * @return array<int, PrintQueue>
     */
    public static function queueSellingPrints(Selling $selling, int $outletId = 1, bool $skipKitchenPrint = false): array
    {
        $selling->load(['sellingDetails.product.category', 'paymentMethod', 'member', 'user', 'table']);

        $activePrinters = Printer::active()->orderBy('id')->get();

        // Fallback if no printers configured yet
        if ($activePrinters->isEmpty()) {
            $paperWidth = Setting::get('printer_paper_width', '58mm');

            return [self::queueReceipt($selling, $outletId, $paperWidth)];
        }

        $queuedJobs = [];

        foreach ($activePrinters as $printer) {
            $filteredDetails = $selling->sellingDetails->filter(function ($detail) use ($printer, $skipKitchenPrint) {
                if (! $printer->show_price && ($skipKitchenPrint || $detail->is_kitchen_printed)) {
                    return false;
                }

                $categoryId = $detail->product?->category_id;

                return $printer->appliesToCategory($categoryId ? (int) $categoryId : null);
            })->values();

            // Skip if this order has no items matching this printer's assigned categories
            if ($filteredDetails->isEmpty()) {
                continue;
            }

            $copies = max(1, min(5, (int) ($printer->copies ?? 1)));
            $paperWidth = $printer->paper_width ?: '58mm';
            $targetPrinter = $printer->device_id;

            for ($i = 0; $i < $copies; $i++) {
                $copyNum = $i + 1;
                if ($printer->show_price) {
                    $payloadData = self::buildFilteredReceiptData($selling, $filteredDetails, $printer, $copyNum);
                    $rawBase64 = self::buildEscPosReceiptRawBase64($selling, $filteredDetails, $printer, $copyNum);

                    $queuedJobs[] = PrintQueue::create([
                        'outlet_id' => $outletId,
                        'queue_type' => 'cashier',
                        'station_id' => (string) $printer->id,
                        'target_printer' => $targetPrinter,
                        'selling_id' => $selling->id,
                        'status' => 'queued',
                        'type' => 'receipt',
                        'paper_width' => $paperWidth,
                        'raw_base64' => $rawBase64,
                        'layout' => $payloadData['layout'],
                        'transaction' => $payloadData['transaction'],
                        'payload' => [
                            'printer_id' => $printer->id,
                            'printer_name' => $printer->name,
                            'target_printer' => $targetPrinter,
                            'paper_width' => $paperWidth,
                            'show_price' => true,
                            'copy' => $copyNum,
                            'raw_base64' => $rawBase64,
                        ],
                    ]);
                } else {
                    $payloadData = self::buildFilteredCheckerData($selling, $filteredDetails, $printer);
                    $rawBase64 = self::buildEscPosCheckerRawBase64([
                        'paper_width' => $paperWidth,
                        'connection_type' => $printer->connection_type,
                        'station_name' => $printer->name,
                        'badge' => $copyNum > 1 ? 'SALINAN' : null,
                        'header' => $printer->header,
                        'footer' => $printer->footer,
                        'order_number' => (string) ($selling->code ?? ('#' . $selling->id)),
                        'order_time' => $selling->date ?: now(),
                        'cashier_name' => (string) ($selling->user->name ?? 'Kasir'),
                        'order_type' => $selling->order_type_label ?? $selling->order_type ?? 'Lainnya',
                        'table_number' => $selling->table?->number ? (string) $selling->table->number : null,
                        'items' => $filteredDetails->map(fn ($d) => [
                            'qty' => (float) $d->qty,
                            'name' => (string) ($d->product->name ?? 'Item'),
                            'is_additional' => false,
                            'variations' => is_array($d->selected_variations) ? $d->selected_variations : [],
                            'note' => $d->note ?? null,
                        ])->values()->all(),
                    ]);

                    $queuedJobs[] = PrintQueue::create([
                        'outlet_id' => $outletId,
                        'queue_type' => 'kitchen',
                        'station_id' => (string) $printer->id,
                        'target_printer' => $targetPrinter,
                        'selling_id' => $selling->id,
                        'status' => 'queued',
                        'type' => 'kitchen_ticket',
                        'paper_width' => $paperWidth,
                        'raw_base64' => $rawBase64,
                        'layout' => $payloadData['layout'],
                        'ticket' => $payloadData['ticket'],
                        'transaction' => $payloadData['transaction'],
                        'payload' => [
                            'printer_id' => $printer->id,
                            'printer_name' => $printer->name,
                            'target_printer' => $targetPrinter,
                            'paper_width' => $paperWidth,
                            'show_price' => false,
                            'copy' => $copyNum,
                            'raw_base64' => $rawBase64,
                        ],
                    ]);
                }
            }
        }

        return $queuedJobs;
    }

    /**
     * Route a CartDraft to active printers configured for draft printing (station Dapur/Bar).
     *
     * @return array<int, PrintQueue>
     */
    public static function queueDraftPrints(CartDraft $draft, array $itemsToPrint = [], int $outletId = 1): array
    {
        if (empty($itemsToPrint)) {
            return [];
        }

        $draft->loadMissing(['table', 'user', 'member']);
        $activePrinters = Printer::active()->orderBy('id')->get();
        if ($activePrinters->isEmpty()) {
            return [];
        }

        $queuedJobs = [];
        $itemsCollection = collect($itemsToPrint);

        foreach ($activePrinters as $printer) {
            $isDraftPrinter = $printer->print_on_draft ?? (! $printer->show_price);
            if (! $isDraftPrinter) {
                continue;
            }

            $filteredItems = $itemsCollection->filter(function ($item) use ($printer) {
                $categoryId = $item['product']['category_id'] ?? null;

                return $printer->appliesToCategory($categoryId ? (int) $categoryId : null);
            })->values();

            if ($filteredItems->isEmpty()) {
                continue;
            }

            $copies = max(1, min(5, (int) ($printer->copies ?? 1)));
            $paperWidth = $printer->paper_width ?: '58mm';
            $targetPrinter = $printer->device_id;

            $metaRows = [
                ['label' => 'Station', 'value' => strtoupper($printer->name)],
                ['label' => 'Draf / Order', 'value' => (string) ($draft->name ?? ('#' . $draft->id))],
                ['label' => 'Waktu', 'value' => now()->format('d/m/Y H:i')],
                ['label' => 'Kasir', 'value' => (string) ($draft->user?->name ?? 'Kasir')],
            ];

            if (! empty($draft->order_type_label) && $draft->order_type_label !== '-') {
                $metaRows[] = ['label' => 'Tipe Pesanan', 'value' => strtoupper((string) $draft->order_type_label)];
            }

            if (! empty($draft->table?->number)) {
                $metaRows[] = ['label' => 'Meja', 'value' => (string) $draft->table->number];
            }

            $layoutItems = [];
            $ticketItems = [];
            $totalQty = 0;

            foreach ($filteredItems as $item) {
                $productName = $item['product']['name'] ?? 'Item';
                $qty = (float) ($item['qty'] ?? 1);
                $totalQty += $qty;
                $isAdditional = ! empty($item['is_additional']);
                $displayName = ($isAdditional ? '[TAMBAHAN] ' : '') . $productName;

                $modifiers = [];
                if (! empty($item['selected_variations']) && is_array($item['selected_variations'])) {
                    foreach ($item['selected_variations'] as $v) {
                        $modifiers[] = ($v['variation_name'] ?? '') . ': ' . ($v['option_name'] ?? '');
                    }
                }

                $notes = [];
                if (! empty($item['note'])) {
                    $notes[] = $item['note'];
                }

                $ticketItems[] = [
                    'product_name' => $displayName,
                    'qty' => $qty,
                    'modifiers' => $modifiers,
                    'notes' => $notes,
                ];

                $layoutItems[] = [
                    'type' => 'item',
                    'qty' => $qty,
                    'name' => $displayName,
                    'modifiers' => $modifiers,
                    'note' => $item['note'] ?? null,
                ];
            }

            $hasAdditions = $filteredItems->contains(fn ($it) => ! empty($it['is_additional']));
            $rawBase64 = self::buildEscPosCheckerRawBase64([
                'paper_width' => $paperWidth,
                'connection_type' => $printer->connection_type,
                'station_name' => $printer->name,
                'badge' => $hasAdditions ? 'TAMBAHAN' : 'DRAF',
                'header' => $printer->header,
                'footer' => $printer->footer,
                'order_number' => (string) ($draft->name ?? ('#' . $draft->id)),
                'order_time' => $draft->created_at ?: now(),
                'cashier_name' => (string) ($draft->user?->name ?? 'Kasir'),
                'order_type' => $draft->order_type_label ?? $draft->order_type ?? 'Lainnya',
                'table_number' => $draft->table?->number ? (string) $draft->table->number : null,
                'items' => $filteredItems->map(fn ($it) => [
                    'qty' => (float) ($it['qty'] ?? 1),
                    'name' => (string) ($it['product']['name'] ?? 'Item'),
                    'is_additional' => ! empty($it['is_additional']),
                    'variations' => is_array($it['selected_variations'] ?? null) ? $it['selected_variations'] : [],
                    'note' => $it['note'] ?? null,
                ])->values()->all(),
            ]);

            for ($i = 0; $i < $copies; $i++) {
                $queuedJobs[] = PrintQueue::create([
                    'outlet_id' => $outletId,
                    'queue_type' => 'kitchen',
                    'station_id' => (string) $printer->id,
                    'target_printer' => $targetPrinter,
                    'selling_id' => null,
                    'status' => 'queued',
                    'type' => 'kitchen_ticket',
                    'paper_width' => $paperWidth,
                    'raw_base64' => $rawBase64,
                    'layout' => [
                        'header' => [
                            'title' => '*** ' . strtoupper($printer->name) . ' (DRAF) ***',
                            'meta' => $metaRows,
                        ],
                        'items' => $layoutItems,
                        'footer' => [
                            'total_qty' => $totalQty,
                            'status' => 'DRAF - SEGERA DISIAPKAN',
                        ],
                    ],
                    'ticket' => [
                        'station_name' => $printer->name,
                        'title' => strtoupper($printer->name),
                        'number' => (string) ($draft->name ?? ('#' . $draft->id)),
                        'cashier' => (string) ($draft->user?->name ?? 'Kasir'),
                        'order_type' => $draft->order_type_label ?? $draft->order_type ?? 'Lainnya',
                        'table' => $draft->table?->number ? (string) $draft->table->number : null,
                        'meta' => $metaRows,
                        'items' => array_map(fn (array $ti) => array_merge($ti, ['name' => $ti['product_name']]), $ticketItems),
                        'total_items' => $totalQty,
                    ],
                    'transaction' => [
                        'invoice' => (string) ($draft->name ?? ('#' . $draft->id)),
                        'date' => now()->format('Y-m-d H:i:s'),
                        'customer' => $draft->member?->name ?? null,
                        'order_type' => $draft->order_type_label ?? $draft->order_type ?? 'Lainnya',
                    ],
                    'payload' => [
                        'draft_id' => $draft->id,
                        'printer_id' => $printer->id,
                        'printer_name' => $printer->name,
                        'target_printer' => $targetPrinter,
                        'paper_width' => $paperWidth,
                        'show_price' => false,
                        'copy' => $i + 1,
                        'raw_base64' => $rawBase64,
                    ],
                ]);
            }
        }

        // Fallback: Jika tidak ada stasiun dapur/checker khusus yang mencetak draf,
        // antrekan ke printer kasir / printer default agar draf tidak hilang
        if (empty($queuedJobs)) {
            $fallbackPrinter = $activePrinters->firstWhere('show_price', true) ?: $activePrinters->first();
            if ($fallbackPrinter) {
                $copies = max(1, min(5, (int) ($fallbackPrinter->copies ?? 1)));
                $paperWidth = $fallbackPrinter->paper_width ?: '58mm';
                $targetPrinter = $fallbackPrinter->device_id;

                $metaRows = [
                    ['label' => 'Station', 'value' => strtoupper($fallbackPrinter->name)],
                    ['label' => 'Draf / Order', 'value' => (string) ($draft->name ?? ('#' . $draft->id))],
                    ['label' => 'Waktu', 'value' => now()->format('d/m/Y H:i')],
                    ['label' => 'Kasir', 'value' => (string) ($draft->user?->name ?? 'Kasir')],
                ];

                if (! empty($draft->order_type_label) && $draft->order_type_label !== '-') {
                    $metaRows[] = ['label' => 'Tipe Pesanan', 'value' => strtoupper((string) $draft->order_type_label)];
                }

                if (! empty($draft->table?->number)) {
                    $metaRows[] = ['label' => 'Meja', 'value' => (string) $draft->table->number];
                }

                $layoutItems = [];
                $ticketItems = [];
                $totalQty = 0;

                foreach ($itemsCollection as $item) {
                    $productName = $item['product']['name'] ?? 'Item';
                    $qty = (float) ($item['qty'] ?? 1);
                    $totalQty += $qty;
                    $isAdditional = ! empty($item['is_additional']);
                    $displayName = ($isAdditional ? '[TAMBAHAN] ' : '') . $productName;

                    $modifiers = [];
                    if (! empty($item['selected_variations']) && is_array($item['selected_variations'])) {
                        foreach ($item['selected_variations'] as $v) {
                            $modifiers[] = ($v['variation_name'] ?? '') . ': ' . ($v['option_name'] ?? '');
                        }
                    }

                    $notes = [];
                    if (! empty($item['note'])) {
                        $notes[] = $item['note'];
                    }

                    $ticketItems[] = [
                        'product_name' => $displayName,
                        'qty' => $qty,
                        'modifiers' => $modifiers,
                        'notes' => $notes,
                    ];

                    $layoutItems[] = [
                        'type' => 'item',
                        'qty' => $qty,
                        'name' => $displayName,
                        'modifiers' => $modifiers,
                        'note' => $item['note'] ?? null,
                    ];
                }

                $hasAdditions = $itemsCollection->contains(fn ($it) => ! empty($it['is_additional']));
                $fallbackRawBase64 = self::buildEscPosCheckerRawBase64([
                    'paper_width' => $paperWidth,
                    'connection_type' => $fallbackPrinter->connection_type,
                    'station_name' => $fallbackPrinter->name,
                    'badge' => $hasAdditions ? 'TAMBAHAN' : 'DRAF',
                    'header' => $fallbackPrinter->header,
                    'footer' => $fallbackPrinter->footer,
                    'order_number' => (string) ($draft->name ?? ('#' . $draft->id)),
                    'order_time' => $draft->created_at ?: now(),
                    'cashier_name' => (string) ($draft->user?->name ?? 'Kasir'),
                    'order_type' => $draft->order_type_label ?? $draft->order_type ?? 'Lainnya',
                    'table_number' => $draft->table?->number ? (string) $draft->table->number : null,
                    'items' => $itemsCollection->map(fn ($it) => [
                        'qty' => (float) ($it['qty'] ?? 1),
                        'name' => (string) ($it['product']['name'] ?? 'Item'),
                        'is_additional' => ! empty($it['is_additional']),
                        'variations' => is_array($it['selected_variations'] ?? null) ? $it['selected_variations'] : [],
                        'note' => $it['note'] ?? null,
                    ])->values()->all(),
                ]);

                for ($i = 0; $i < $copies; $i++) {
                    $queuedJobs[] = PrintQueue::create([
                        'outlet_id' => $outletId,
                        'queue_type' => 'kitchen',
                        'station_id' => (string) $fallbackPrinter->id,
                        'target_printer' => $targetPrinter,
                        'selling_id' => null,
                        'status' => 'queued',
                        'type' => 'kitchen_ticket',
                        'paper_width' => $paperWidth,
                        'raw_base64' => $fallbackRawBase64,
                        'layout' => [
                            'header' => [
                                'title' => '*** ' . strtoupper($fallbackPrinter->name) . ' (DRAF) ***',
                                'meta' => $metaRows,
                            ],
                            'items' => $layoutItems,
                            'footer' => [
                                'total_qty' => $totalQty,
                                'status' => 'DRAF - SEGERA DISIAPKAN',
                            ],
                        ],
                        'ticket' => [
                            'station_name' => $fallbackPrinter->name,
                            'title' => strtoupper($fallbackPrinter->name),
                            'number' => (string) ($draft->name ?? ('#' . $draft->id)),
                            'cashier' => (string) ($draft->user?->name ?? 'Kasir'),
                            'order_type' => $draft->order_type_label ?? $draft->order_type ?? 'Lainnya',
                            'table' => $draft->table?->number ? (string) $draft->table->number : null,
                            'meta' => $metaRows,
                            'items' => array_map(fn (array $ti) => array_merge($ti, ['name' => $ti['product_name']]), $ticketItems),
                            'total_items' => $totalQty,
                        ],
                        'transaction' => [
                            'invoice' => (string) ($draft->name ?? ('#' . $draft->id)),
                            'date' => now()->format('Y-m-d H:i:s'),
                            'customer' => $draft->member?->name ?? null,
                            'order_type' => $draft->order_type_label ?? $draft->order_type ?? 'Lainnya',
                        ],
                        'payload' => [
                            'draft_id' => $draft->id,
                            'printer_id' => $fallbackPrinter->id,
                            'printer_name' => $fallbackPrinter->name,
                            'target_printer' => $targetPrinter,
                            'paper_width' => $paperWidth,
                            'show_price' => false,
                            'copy' => $i + 1,
                            'raw_base64' => $fallbackRawBase64,
                        ],
                    ]);
                }
            }
        }

        return $queuedJobs;
    }

    /**
     * Push a selling transaction to the print queue for cashier receipt (legacy/default).
     */
    public static function queueReceipt(
        Selling $selling,
        int $outletId = 1,
        string $paperWidth = '58mm',
        ?string $targetPrinter = null
    ): PrintQueue {
        $selling->loadMissing(['sellingDetails.product', 'paymentMethod', 'member', 'user', 'table']);
        $payloadData = self::buildReceiptData($selling, $paperWidth);
        $defaultPrinter = new Printer([
            'name' => 'Kasir',
            'paper_width' => $paperWidth,
            'connection_type' => 'bluetooth',
            'print_all_categories' => true,
            'show_price' => true,
            'show_header' => true,
        ]);
        $rawBase64 = self::buildEscPosReceiptRawBase64($selling, $selling->sellingDetails, $defaultPrinter, 1);

        return PrintQueue::create([
            'outlet_id' => $outletId,
            'queue_type' => 'cashier',
            'target_printer' => $targetPrinter,
            'selling_id' => $selling->id,
            'status' => 'queued',
            'type' => 'receipt',
            'paper_width' => $paperWidth,
            'raw_base64' => $rawBase64,
            'layout' => $payloadData['layout'],
            'transaction' => $payloadData['transaction'],
            'payload' => [
                'target_printer' => $targetPrinter,
                'paper_width' => $paperWidth,
                'show_price' => true,
                'raw_base64' => $rawBase64,
            ],
        ]);
    }

    /**
     * Push a kitchen order ticket to the print queue.
     */
    public static function queueKitchenTicket(
        Selling $selling,
        int $outletId = 1,
        ?string $stationId = null,
        string $paperWidth = '80mm',
        ?string $targetPrinter = null
    ): PrintQueue {
        $selling->loadMissing(['sellingDetails.product', 'user', 'table']);
        $payloadData = self::buildKitchenData($selling, $stationId);
        $rawBase64 = self::buildEscPosCheckerRawBase64([
            'paper_width' => $paperWidth,
            'connection_type' => 'bluetooth',
            'station_name' => $stationId ?: 'DAPUR',
            'order_number' => (string) ($selling->code ?? ('#' . $selling->id)),
            'order_time' => $selling->date ?: now(),
            'cashier_name' => (string) ($selling->user?->name ?? 'Kasir'),
            'order_type' => $selling->order_type_label ?? $selling->order_type ?? 'Lainnya',
            'table_number' => $selling->table?->number ? (string) $selling->table->number : null,
            'items' => $selling->sellingDetails->map(fn ($d) => [
                'qty' => (float) $d->qty,
                'name' => (string) ($d->product->name ?? 'Item'),
                'is_additional' => false,
                'variations' => is_array($d->selected_variations) ? $d->selected_variations : [],
                'note' => $d->note ?? null,
            ])->values()->all(),
        ]);

        return PrintQueue::create([
            'outlet_id' => $outletId,
            'queue_type' => 'kitchen',
            'target_printer' => $targetPrinter,
            'station_id' => $stationId,
            'selling_id' => $selling->id,
            'status' => 'queued',
            'type' => 'kitchen_ticket',
            'paper_width' => $paperWidth,
            'raw_base64' => $rawBase64,
            'ticket' => $payloadData['ticket'],
            'transaction' => $payloadData['transaction'],
            'payload' => [
                'target_printer' => $targetPrinter,
                'paper_width' => $paperWidth,
                'show_price' => false,
                'raw_base64' => $rawBase64,
            ],
        ]);
    }

    /**
     * Queue a test job for a specific configured Printer station.
     */
    public static function queuePrinterTest(Printer $printer, int $outletId = 1): PrintQueue
    {
        $now = now()->format('d/m/Y H:i:s');
        $categoriesLabel = implode(', ', $printer->category_names);
        $paperWidth = $printer->paper_width ?: '58mm';
        $about = About::first();

        if ($printer->show_price) {
            $cols = $paperWidth === '80mm' ? 48 : 32;
            $divider = str_repeat('-', $cols);
            $isBt = strtolower((string) ($printer->connection_type ?? '')) === 'bluetooth';

            $cmd = "\x1b\x40\x1b\x4d\x00\x1b\x61\x01";
            if (! empty($about?->shop_name)) {
                $cmd .= "\x1d\x21\x01\x1b\x45\x01" . self::escPosClean(strtoupper($about->shop_name)) . "\x1b\x45\x00\x1d\x21\x00\n";
            } else {
                $cmd .= "\x1d\x21\x01\x1b\x45\x01" . self::escPosClean(strtoupper($printer->name)) . "\x1b\x45\x00\x1d\x21\x00\n";
            }
            if (! empty($about?->shop_location)) {
                $cmd .= self::escPosWrap($about->shop_location, $cols) . "\n";
            }
            if (! empty($printer->header)) {
                $cmd .= self::escPosWrap($printer->header, $cols) . "\n";
            }
            $cmd .= "\x1b\x61\x00" . $divider . "\n";
            $cmd .= self::escPosTableRow('Station', $printer->name, $cols) . "\n";
            $cmd .= self::escPosTableRow('Perangkat', (string) ($printer->device_name ?: ($printer->device_id ?: 'Default')), $cols) . "\n";
            $cmd .= self::escPosTableRow('Waktu', now()->format('d/m/Y H:i'), $cols) . "\n";
            $cmd .= $divider . "\n";
            $cmd .= "\x1b\x45\x01Contoh Menu Test\x1b\x45\x00\n";
            $cmd .= self::escPosTableRow('  2 x 25.000', '50.000', $cols) . "\n";
            $cmd .= $divider . "\n";
            $cmd .= "\x1b\x45\x01" . self::escPosTableRow('TOTAL', '50.000', $cols) . "\x1b\x45\x00\n";
            $cmd .= $divider . "\n";
            $cmd .= self::escPosTableRow('Tunai', '50.000', $cols) . "\n";
            $cmd .= self::escPosTableRow('Kembali', '0', $cols) . "\n";
            $cmd .= "\x1b\x61\x01" . self::escPosWrap($printer->footer ?: 'Test Print Multi-Printer Berhasil!', $cols) . "\n";
            $cmd .= $isBt ? "\n\n\n\n" : "\n\n\n\x1d\x56\x00";
            $testRawBase64 = base64_encode($cmd);

            $testHeaderRows = [];
            if (!empty($printer->header)) {
                $testHeaderRows[] = ['label' => '', 'value' => $printer->header];
            } elseif ($about && !empty($about->shop_name)) {
                $testHeaderRows[] = ['label' => '', 'value' => strtoupper($about->shop_name)];
                if (!empty($about->shop_location)) {
                    $testHeaderRows[] = ['label' => '', 'value' => $about->shop_location];
                }
                if (!empty($about->phone)) {
                    $testHeaderRows[] = ['label' => '', 'value' => 'Telp: ' . $about->phone];
                }
                if (!empty($about->email)) {
                    $testHeaderRows[] = ['label' => '', 'value' => 'Email: ' . $about->email];
                }
                if (!empty($about->website)) {
                    $testHeaderRows[] = ['label' => '', 'value' => $about->website];
                }
                if (!empty($about->npwp)) {
                    $testHeaderRows[] = ['label' => '', 'value' => 'NPWP: ' . $about->npwp];
                }
            }

            return PrintQueue::create([
                'outlet_id' => $outletId,
                'queue_type' => 'cashier',
                'station_id' => (string) $printer->id,
                'target_printer' => $printer->device_id,
                'status' => 'queued',
                'type' => 'receipt',
                'paper_width' => $paperWidth,
                'raw_base64' => $testRawBase64,
                'layout' => [
                    'header' => $printer->header ?: ($about?->shop_name ?? $printer->name),
                    'company' => [
                        'name' => $about->shop_name ?? '',
                        'address' => $about->shop_location ?? '',
                        'phone' => $about->phone ?? '',
                        'email' => $about->email ?? '',
                        'website' => $about->website ?? '',
                        'npwp' => $about->npwp ?? '',
                        'logo' => $about->photo ?? '',
                        'logo_url' => $about?->logo_url ?? '',
                    ],
                    'meta_rows' => array_merge($testHeaderRows, [
                        ['label' => 'Station', 'value' => $printer->name],
                        ['label' => 'Perangkat', 'value' => $printer->device_name ?: ($printer->device_id ?: 'Default')],
                        ['label' => 'Kategori', 'value' => $categoriesLabel],
                        ['label' => 'Tampil Harga', 'value' => 'YA (Struk Harga)'],
                        ['label' => 'Waktu', 'value' => $now],
                    ]),
                    'items' => [
                        [
                            'name' => 'Contoh Menu Test',
                            'detail_left' => '  2 x 25.000',
                            'detail_right' => '50.000',
                            'notes' => 'Test cetak dengan harga',
                        ],
                    ],
                    'totals' => [
                        ['label' => 'TOTAL', 'value' => '50.000', 'strong' => true],
                    ],
                    'payments' => [
                        ['label' => 'Tunai', 'value' => '50.000'],
                    ],
                    'footer_lines' => array_filter([
                        $printer->footer ?: 'Test Print Multi-Printer Berhasil!',
                    ]),
                ],
                'transaction' => [
                    'invoice' => 'TEST-' . time(),
                    'date' => $now,
                ],
                'payload' => [
                    'printer_id' => $printer->id,
                    'printer_name' => $printer->name,
                    'target_printer' => $printer->device_id,
                    'paper_width' => $paperWidth,
                    'show_price' => true,
                    'raw_base64' => $testRawBase64,
                ],
            ]);
        }

        $checkerTestRawBase64 = self::buildEscPosCheckerRawBase64([
            'paper_width' => $paperWidth,
            'connection_type' => $printer->connection_type,
            'station_name' => $printer->name,
            'badge' => 'TEST PRINT',
            'header' => $printer->header,
            'footer' => $printer->footer,
            'order_number' => 'TEST-' . now()->format('His'),
            'order_time' => now(),
            'cashier_name' => 'ADMIN',
            'order_type' => 'Dine In',
            'items' => [
                [
                    'qty' => 2,
                    'name' => 'Contoh Menu ' . ($printer->category_names[0] ?? 'Pesanan'),
                    'is_additional' => false,
                    'variations' => [],
                    'note' => 'Pedas / Less Ice',
                ],
            ],
        ]);

        // Checker / Kitchen / Bar Ticket Test (Without Prices)
        return PrintQueue::create([
            'outlet_id' => $outletId,
            'queue_type' => 'kitchen',
            'station_id' => (string) $printer->id,
            'target_printer' => $printer->device_id,
            'status' => 'queued',
            'type' => 'kitchen_ticket',
            'paper_width' => $paperWidth,
            'raw_base64' => $checkerTestRawBase64,
            'layout' => [
                'header' => '*** ' . strtoupper($printer->name) . ' ***',
                'meta_rows' => [
                    ['label' => 'Station', 'value' => $printer->name],
                    ['label' => 'Kategori', 'value' => $categoriesLabel],
                    ['label' => 'Mode Nota', 'value' => 'CHECKER (Tanpa Harga)'],
                    ['label' => 'Waktu', 'value' => $now],
                ],
                'items' => [
                    [
                        'name' => '2 Contoh Menu ' . ($printer->category_names[0] ?? 'Pesanan'),
                        'detail_left' => '',
                        'detail_right' => '',
                        'notes' => 'Catatan: Pedas / Less Ice',
                    ],
                ],
                'totals' => [
                    ['label' => 'Total Qty', 'value' => '2 Item', 'strong' => true],
                ],
                'payments' => [],
                'footer_lines' => array_filter([
                    $printer->footer ?: '--- Nota Pesanan ' . $printer->name . ' ---',
                ]),
            ],
            'ticket' => [
                'station_name' => $printer->name,
                'number' => 'TEST-' . time(),
                'created_at' => now()->format('H:i'),
                'items' => [
                    [
                        'name' => 'Contoh Menu ' . ($printer->category_names[0] ?? 'Pesanan'),
                        'qty' => 2,
                        'notes' => 'Catatan: Pedas / Less Ice',
                    ],
                ],
            ],
            'transaction' => [
                'invoice' => 'TEST-' . time(),
                'date' => $now,
            ],
            'payload' => [
                'printer_id' => $printer->id,
                'printer_name' => $printer->name,
                'target_printer' => $printer->device_id,
                'paper_width' => $paperWidth,
                'show_price' => false,
                'raw_base64' => $checkerTestRawBase64,
            ],
        ]);
    }

    /**
     * Push a manual test print job to verify connectivity.
     */
    public static function queueTestJob(int $outletId = 1, string $type = 'cashier', ?string $targetPrinter = null): PrintQueue
    {
        $now = now()->format('d/m/Y H:i:s');

        return PrintQueue::create([
            'outlet_id' => $outletId,
            'queue_type' => $type,
            'target_printer' => $targetPrinter,
            'status' => 'queued',
            'type' => 'receipt',
            'paper_width' => '58mm',
            'layout' => [
                'meta_rows' => [
                    ['label' => 'Test', 'value' => 'POS Mataverse'],
                    ['label' => 'Target Printer', 'value' => $targetPrinter ?: 'Default (Auto)'],
                    ['label' => 'Waktu', 'value' => $now],
                    ['label' => 'Status', 'value' => 'Koneksi Berhasil'],
                ],
                'items' => [
                    [
                        'name' => 'Multi-Printer Routing Test',
                        'detail_left' => '1x',
                        'detail_right' => 'OK',
                        'notes' => 'Target: ' . ($targetPrinter ?: 'Default Printer'),
                    ],
                ],
                'totals' => [
                    ['label' => 'Status Queue', 'value' => 'AKTIF', 'strong' => true],
                    ['label' => 'Route Target', 'value' => $targetPrinter ?: 'Default'],
                ],
                'payments' => [],
                'footer_lines' => [
                    'Multi-Printer Routing Berhasil!',
                    'Mataverse POS Web Print Bridge',
                ],
            ],
            'transaction' => [
                'invoice' => 'TEST-' . time(),
                'date' => $now,
            ],
        ]);
    }

    /**
     * Build receipt data with prices for a specific printer and filtered selling details.
     */
    public static function buildFilteredReceiptData(Selling $selling, Collection $details, Printer $printer, int $copyNumber = 1): array
    {
        $about = About::first();
        $showHeader = ($printer->show_header ?? true) && ($copyNumber === 1);

        $headerRows = [];
        if ($copyNumber > 1) {
            $headerRows[] = ['label' => '', 'value' => '*** SALINAN TOKO / UNTUK DISIMPAN ***'];
        }

        if ($showHeader) {
            if (!empty($printer->header)) {
                $headerRows[] = ['label' => '', 'value' => $printer->header];
            } elseif ($about) {
                if (!empty($about->shop_name)) {
                    $headerRows[] = ['label' => '', 'value' => strtoupper($about->shop_name)];
                }
                if (!empty($about->shop_location)) {
                    $headerRows[] = ['label' => '', 'value' => $about->shop_location];
                }
                if (!empty($about->phone)) {
                    $headerRows[] = ['label' => '', 'value' => 'Telp: ' . $about->phone];
                }
                if (!empty($about->email)) {
                    $headerRows[] = ['label' => '', 'value' => 'Email: ' . $about->email];
                }
                if (!empty($about->website)) {
                    $headerRows[] = ['label' => '', 'value' => $about->website];
                }
                if (!empty($about->npwp)) {
                    $headerRows[] = ['label' => '', 'value' => 'NPWP: ' . $about->npwp];
                }
            }
        } elseif ($copyNumber === 1 && !empty($printer->header)) {
            $headerRows[] = ['label' => '', 'value' => $printer->header];
        }

        $metaRows = array_merge($headerRows, [
            ['label' => 'No', 'value' => (string) ($selling->code ?? ('#' . $selling->id))],
            ['label' => 'Waktu', 'value' => $selling->date ? date('d/m/Y H:i', strtotime($selling->date)) : now()->format('d/m/Y H:i')],
            ['label' => 'Kasir', 'value' => (string) ($selling->user->name ?? 'Kasir')],
        ]);

        if (!empty($selling->order_type_label) && $selling->order_type_label !== '-') {
            $metaRows[] = ['label' => 'Kategori Pesanan', 'value' => (string) $selling->order_type_label];
        }

        if (!empty($selling->table?->number)) {
            $metaRows[] = ['label' => 'Meja', 'value' => (string) $selling->table->number];
        }

        if (!empty($selling->member?->name)) {
            $metaRows[] = ['label' => 'Pelanggan', 'value' => (string) $selling->member->name];
        }

        $items = [];
        $filteredSubtotal = 0;

        foreach ($details as $detail) {
            $rawName = $detail->product->name ?? 'Item';
            $productName = trim((string) preg_replace('/^\s*\d+(?:[.,]\d+)?\s*[xX]\s+/', '', $rawName));
            $qty = (float) $detail->qty;
            $lineTotal = (float) ($detail->total_price ?? $detail->price ?? 0);
            $unitPrice = $qty > 0 ? ($lineTotal / $qty) : $lineTotal;
            $filteredSubtotal += $lineTotal;

            $modifiers = [];
            if (!empty($detail->selected_variations) && is_array($detail->selected_variations)) {
                foreach ($detail->selected_variations as $v) {
                    $extra = (!empty($v['price']) && $v['price'] > 0)
                        ? ' (+' . number_format((float) $v['price'], 0, ',', '.') . ')'
                        : '';
                    $modifiers[] = ($v['variation_name'] ?? '') . ': ' . ($v['option_name'] ?? '') . $extra;
                }
            }

            $items[] = [
                'name' => $productName,
                'qty' => $qty,
                'detail_left' => number_format($qty, 0, ',', '.') . ' x ' . number_format($unitPrice, 0, ',', '.'),
                'detail_right' => number_format($lineTotal, 0, ',', '.'),
                'notes' => $detail->note ?? null,
                'modifiers' => $modifiers,
            ];
        }

        $totals = [];
        if ($printer->print_all_categories) {
            $totals[] = [
                'label' => 'Subtotal',
                'value' => number_format((float) ($selling->total_price ?? $filteredSubtotal), 0, ',', '.'),
            ];

            if (!empty($selling->discount_price) && $selling->discount_price > 0) {
                $totals[] = [
                    'label' => 'Diskon',
                    'value' => '-' . number_format((float) $selling->discount_price, 0, ',', '.'),
                ];
            }

            if (!empty($selling->tax) && $selling->tax > 0) {
                $totals[] = [
                    'label' => 'Pajak (' . $selling->tax . '%)',
                    'value' => number_format((float) ($selling->tax_price ?? 0), 0, ',', '.'),
                ];
            }

            $totals[] = [
                'label' => 'TOTAL',
                'value' => number_format((float) ($selling->grand_total_price ?? $selling->total_price ?? $filteredSubtotal), 0, ',', '.'),
                'strong' => true,
            ];
        } else {
            $totals[] = [
                'label' => 'TOTAL (' . $printer->name . ')',
                'value' => number_format($filteredSubtotal, 0, ',', '.'),
                'strong' => true,
            ];
        }

        $payments = [];
        if ($printer->print_all_categories) {
            $paymentName = $selling->paymentMethod->name ?? 'Tunai';
            $payed = (float) ($selling->payed_money ?? $selling->total_price ?? 0);
            $change = (float) ($selling->money_changes ?? 0);

            $payments[] = [
                'label' => $paymentName,
                'value' => number_format($payed, 0, ',', '.'),
            ];

            if ($change > 0) {
                $payments[] = [
                    'label' => 'Kembali',
                    'value' => number_format($change, 0, ',', '.'),
                    'strong' => true,
                ];
            }
        }

        $footerLines = array_filter([
            $printer->footer ?: Setting::get('receipt_footer', 'Terima Kasih Atas Kunjungan Anda'),
        ]);

        return [
            'layout' => [
                'header' => $printer->header ?: ($about?->shop_name ?? ''),
                'company' => $showHeader ? [
                    'name' => $about->shop_name ?? '',
                    'address' => $about->shop_location ?? '',
                    'phone' => $about->phone ?? '',
                    'email' => $about->email ?? '',
                    'website' => $about->website ?? '',
                    'npwp' => $about->npwp ?? '',
                    'logo' => $about->photo ?? '',
                    'logo_url' => $about?->logo_url ?? '',
                ] : null,
                'station_name' => $printer->name,
                'show_price' => true,
                'meta_rows' => $metaRows,
                'items' => $items,
                'totals' => $totals,
                'payments' => $payments,
                'footer_lines' => array_values($footerLines),
            ],
            'transaction' => [
                'invoice' => (string) ($selling->code ?? ('#' . $selling->id)),
                'date' => (string) $selling->date,
                'customer' => $selling->member->name ?? null,
                'order_type' => $selling->order_type_label ?? $selling->order_type ?? null,
            ],
        ];
    }

    /**
     * Build checker / kitchen / bar ticket data WITHOUT prices for a specific printer and filtered details.
     */
    public static function buildFilteredCheckerData(Selling $selling, Collection $details, Printer $printer): array
    {
        $metaRows = [
            ['label' => 'Station', 'value' => strtoupper($printer->name)],
            ['label' => 'No. Pesanan', 'value' => (string) ($selling->code ?? ('#' . $selling->id))],
            ['label' => 'Waktu', 'value' => $selling->date ? date('d/m/Y H:i', strtotime($selling->date)) : now()->format('d/m/Y H:i')],
            ['label' => 'Kasir', 'value' => (string) ($selling->user->name ?? 'Kasir')],
        ];

        if (!empty($selling->order_type_label) && $selling->order_type_label !== '-') {
            $metaRows[] = ['label' => 'Kategori Pesanan', 'value' => strtoupper((string) $selling->order_type_label)];
        }

        if (!empty($selling->table?->number)) {
            $metaRows[] = ['label' => 'Meja', 'value' => (string) $selling->table->number];
        }

        if (!empty($selling->member?->name)) {
            $metaRows[] = ['label' => 'Pelanggan', 'value' => (string) $selling->member->name];
        }

        $layoutItems = [];
        $ticketItems = [];
        $totalQty = 0;

        foreach ($details as $detail) {
            $productName = $detail->product->name ?? 'Item';
            $qty = (float) $detail->qty;
            $totalQty += $qty;

            $modifiers = [];
            if (!empty($detail->selected_variations) && is_array($detail->selected_variations)) {
                foreach ($detail->selected_variations as $v) {
                    // Notice: NO price shown on kitchen/bar checker ticket!
                    $modifiers[] = ($v['variation_name'] ?? '') . ': ' . ($v['option_name'] ?? '');
                }
            }

            $layoutItems[] = [
                'name' => number_format($qty, 0, ',', '.') . 'x  ' . $productName,
                'qty' => $qty,
                'detail_left' => '',
                'detail_right' => '',
                'notes' => $detail->note ?? null,
                'modifiers' => $modifiers,
            ];

            $ticketItems[] = [
                'name' => $productName,
                'qty' => $qty,
                'modifiers' => $modifiers,
                'notes' => $detail->note ?? null,
            ];
        }

        return [
            'layout' => [
                'header' => $printer->header ?: ('*** ' . strtoupper($printer->name) . ' ***'),
                'station_name' => $printer->name,
                'show_price' => false,
                'meta_rows' => $metaRows,
                'items' => $layoutItems,
                'totals' => [
                    [
                        'label' => 'TOTAL ITEM',
                        'value' => number_format($totalQty, 0, ',', '.') . ' Porsi/Item',
                        'strong' => true,
                    ],
                ],
                'payments' => [],
                'footer_lines' => array_values(array_filter([
                    $printer->footer ?: ('--- ' . strtoupper($printer->name) . ' CHECKER ---'),
                ])),
            ],
            'ticket' => [
                'station_name' => $printer->name,
                'number' => (string) ($selling->code ?? ('#' . $selling->id)),
                'cashier' => (string) ($selling->user->name ?? 'Kasir'),
                'order_type' => $selling->order_type_label ?? $selling->order_type ?? 'Lainnya',
                'table' => $selling->table?->number ? (string) $selling->table->number : null,
                'notes' => (string) ($selling->note ?? ''),
                'created_at' => now()->format('H:i'),
                'items' => $ticketItems,
            ],
            'transaction' => [
                'invoice' => (string) ($selling->code ?? ('#' . $selling->id)),
                'date' => (string) $selling->date,
                'order_type' => $selling->order_type_label ?? $selling->order_type ?? null,
            ],
        ];
    }

    /**
     * Format Selling model into receipt layout.
     */
    public static function buildReceiptData(Selling $selling, string $paperWidth = '58mm'): array
    {
        $selling->loadMissing(['sellingDetails.product', 'paymentMethod', 'member', 'user']);

        $defaultPrinter = new Printer([
            'name' => 'Kasir',
            'paper_width' => $paperWidth,
            'print_all_categories' => true,
            'show_price' => true,
        ]);

        return self::buildFilteredReceiptData($selling, $selling->sellingDetails, $defaultPrinter);
    }

    /**
     * Format Selling model into kitchen ticket payload.
     */
    public static function buildKitchenData(Selling $selling, ?string $stationId = null): array
    {
        $selling->loadMissing(['sellingDetails.product']);

        $defaultPrinter = new Printer([
            'name' => $stationId ?: 'Dapur',
            'paper_width' => '80mm',
            'print_all_categories' => true,
            'show_price' => false,
        ]);

        return self::buildFilteredCheckerData($selling, $selling->sellingDetails, $defaultPrinter);
    }

    /**
     * Build clean ESC/POS raw_base64 payload for Cashier receipt (no duplicate qty, no wrapped .000, full timestamp).
     */
    public static function buildEscPosReceiptRawBase64(
        Selling $selling,
        Collection $details,
        Printer $printer,
        int $copyNumber = 1
    ): string {
        $cols = ($printer->paper_width === '80mm') ? 48 : 32;
        $divider = str_repeat('-', $cols);
        $isBluetooth = strtolower((string) ($printer->connection_type ?? '')) === 'bluetooth';
        $about = About::first();
        $showHeader = ($printer->show_header ?? true) && ($copyNumber === 1);

        $cmd = "\x1b\x40\x1b\x4d\x00";

        if ($copyNumber > 1) {
            $cmd .= "\x1b\x61\x01\x1b\x45\x01*** SALINAN TOKO ***\x1b\x45\x00\n";
            $cmd .= "\x1b\x61\x00" . $divider . "\n";
        }

        if ($showHeader && $about) {
            $cmd .= "\x1b\x61\x01";
            if (! empty($about->shop_name)) {
                $cmd .= "\x1d\x21\x01\x1b\x45\x01"
                    . self::escPosWrap(strtoupper((string) $about->shop_name), $cols)
                    . "\x1b\x45\x00\x1d\x21\x00\n";
            }
            if (! empty($about->shop_location)) {
                $cmd .= self::escPosWrap((string) $about->shop_location, $cols) . "\n";
            }
            if (! empty($about->phone)) {
                $cmd .= self::escPosWrap('Telp: ' . $about->phone, $cols) . "\n";
            }
            if (! empty($about->email)) {
                $cmd .= self::escPosWrap('Email: ' . $about->email, $cols) . "\n";
            }
            if (! empty($about->website)) {
                $cmd .= self::escPosWrap((string) $about->website, $cols) . "\n";
            }
            if (! empty($about->npwp)) {
                $cmd .= self::escPosWrap('NPWP: ' . $about->npwp, $cols) . "\n";
            }
            if (! empty($printer->header)) {
                $cmd .= self::escPosWrap((string) $printer->header, $cols) . "\n";
            }
            $cmd .= "\x1b\x61\x00" . $divider . "\n";
        } elseif ($copyNumber === 1 && ! empty($printer->header)) {
            $cmd .= "\x1b\x61\x01" . self::escPosWrap((string) $printer->header, $cols) . "\n";
            $cmd .= "\x1b\x61\x00" . $divider . "\n";
        }

        $cmd .= "\x1b\x61\x00";
        $invoiceCode = (string) ($selling->code ?? ('#' . $selling->id));
        $timeStr = $selling->date
            ? date('d/m/Y H:i', strtotime((string) $selling->date))
            : now()->format('d/m/Y H:i');
        $cashierName = (string) ($selling->user?->name ?? 'Kasir');

        $cmd .= self::escPosTableRow('No Nota', $invoiceCode, $cols) . "\n";
        $cmd .= self::escPosTableRow('Waktu', $timeStr, $cols) . "\n";
        $cmd .= self::escPosTableRow('Kasir', $cashierName, $cols) . "\n";

        if (! empty($selling->order_type_label) && $selling->order_type_label !== '-') {
            $cmd .= self::escPosTableRow('Kategori', (string) $selling->order_type_label, $cols) . "\n";
        }
        if (! empty($selling->table?->number)) {
            $cmd .= self::escPosTableRow('Meja', (string) $selling->table->number, $cols) . "\n";
        }
        if (! empty($selling->member?->name)) {
            $cmd .= self::escPosTableRow('Pelanggan', (string) $selling->member->name, $cols) . "\n";
        }

        $cmd .= $divider . "\n";

        $filteredSubtotal = 0.0;

        foreach ($details as $detail) {
            $rawName = (string) ($detail->product?->name ?? 'Item');
            $cleanName = self::stripLeadingQty($rawName);
            $qty = (float) ($detail->qty ?? 1);
            $grossLine = (float) ($detail->price ?? 0);
            $itemDiscount = (float) ($detail->discount_price ?? 0);
            $netLine = $grossLine - $itemDiscount;
            $unitPrice = $qty > 0 ? ($grossLine / $qty) : $grossLine;
            $filteredSubtotal += $netLine;

            $qtyStr = (floor($qty) == $qty)
                ? (string) ((int) $qty)
                : rtrim(rtrim(number_format($qty, 2, ',', '.'), '0'), ',');

            $cmd .= "\x1b\x45\x01" . self::escPosWrap($cleanName, $cols) . "\x1b\x45\x00\n";

            if (! empty($detail->selected_variations) && is_array($detail->selected_variations)) {
                foreach ($detail->selected_variations as $v) {
                    $extra = (! empty($v['price']) && (float) $v['price'] > 0)
                        ? ' (+' . number_format((float) $v['price'], 0, ',', '.') . ')'
                        : '';
                    $varLine = '  - ' . ($v['variation_name'] ?? '') . ': ' . ($v['option_name'] ?? '') . $extra;
                    $cmd .= self::escPosWrap($varLine, $cols) . "\n";
                }
            }

            if (! empty($detail->note)) {
                $cmd .= self::escPosWrap('  * ' . $detail->note, $cols) . "\n";
            }

            $leftQtyPrice = '  ' . $qtyStr . ' x ' . number_format($unitPrice, 0, ',', '.');
            $rightLineTotal = number_format($netLine, 0, ',', '.');
            $cmd .= self::escPosTableRow($leftQtyPrice, $rightLineTotal, $cols) . "\n";

            if ($itemDiscount > 0) {
                $cmd .= "\x1b\x61\x02(Diskon: -" . number_format($itemDiscount, 0, ',', '.') . ")\n\x1b\x61\x00";
            }
        }

        $cmd .= $divider . "\n";

        if ($printer->print_all_categories) {
            $subtotal = (float) ($selling->total_price ?? $filteredSubtotal);
            $totalDiscount = (float) (($selling->total_discount_per_item ?? 0) + ($selling->discount_price ?? 0));
            $taxRate = (float) ($selling->tax ?? 0);
            $taxPrice = (float) ($selling->tax_price ?? 0);
            $grandTotal = (float) ($selling->grand_total_price ?? $selling->total_price ?? $filteredSubtotal);

            $cmd .= self::escPosTableRow('Subtotal', number_format($subtotal, 0, ',', '.'), $cols) . "\n";

            if ($totalDiscount > 0) {
                $cmd .= self::escPosTableRow('Diskon', '-' . number_format($totalDiscount, 0, ',', '.'), $cols) . "\n";
            }
            if ($taxRate > 0) {
                $cmd .= self::escPosTableRow('Pajak (' . $taxRate . '%)', number_format($taxPrice, 0, ',', '.'), $cols) . "\n";
            }

            $cmd .= "\x1b\x45\x01" . self::escPosTableRow('TOTAL', number_format($grandTotal, 0, ',', '.'), $cols) . "\x1b\x45\x00\n";
            $cmd .= $divider . "\n";

            $paymentName = (string) ($selling->paymentMethod?->name ?? 'Tunai');
            $payed = (float) ($selling->payed_money ?? $grandTotal);
            $change = (float) ($selling->money_changes ?? max(0, $payed - $grandTotal));

            $cmd .= self::escPosTableRow($paymentName, number_format($payed, 0, ',', '.'), $cols) . "\n";
            $cmd .= self::escPosTableRow('Kembali', number_format($change, 0, ',', '.'), $cols) . "\n";
        } else {
            $cmd .= "\x1b\x45\x01"
                . self::escPosTableRow('TOTAL (' . $printer->name . ')', number_format($filteredSubtotal, 0, ',', '.'), $cols)
                . "\x1b\x45\x00\n";
        }

        $footerText = trim((string) ($printer->footer ?: Setting::get('receipt_footer', 'Terima Kasih Atas Kunjungan Anda')));
        if ($footerText !== '') {
            $cmd .= $divider . "\n";
            $cmd .= "\x1b\x61\x01" . self::escPosWrap($footerText, $cols) . "\n\x1b\x61\x00";
        }

        $cmd .= $isBluetooth ? "\n\n\n\n" : "\n\n\n\x1d\x56\x00";

        return base64_encode($cmd);
    }

    /**
     * Build spacious, tall-font, long-paper ESC/POS raw_base64 payload for Station Checker (DAPUR / BAR / DRAF).
     */
    public static function buildEscPosCheckerRawBase64(array $opts): string
    {
        $paperWidth = (string) ($opts['paper_width'] ?? '58mm');
        $cols = ($paperWidth === '80mm') ? 48 : 32;
        $divider = str_repeat('-', $cols);
        $isBluetooth = strtolower((string) ($opts['connection_type'] ?? '')) === 'bluetooth';

        $cleanTitle = strtoupper(trim((string) ($opts['station_name'] ?? 'DAPUR')));
        $cleanTitle = trim((string) preg_replace('/^VIRTUAL\s+PRINTER\s+/i', '', $cleanTitle));
        $cleanTitle = trim((string) preg_replace('/^VIRTUAL\s+/i', '', $cleanTitle));
        $cleanTitle = trim((string) preg_replace('/\s*\/\s*CHECKER$/i', '', $cleanTitle));
        if ($cleanTitle === '') {
            $cleanTitle = 'DAPUR';
        }

        $cmd = "\x1b\x40\x1b\x4d\x00";
        // Top margin so ticket does not sit too close to tear bar / clip
        $cmd .= "\n\n\x1b\x61\x01\x1d\x21\x01\x1b\x45\x01" . self::escPosClean($cleanTitle) . "\x1b\x45\x00\n";

        if (! empty($opts['badge'])) {
            $cmd .= '(' . self::escPosClean(strtoupper((string) $opts['badge'])) . ")\n";
        }

        if (! empty($opts['header'])) {
            $cmd .= "\x1d\x21\x00" . self::escPosWrap((string) $opts['header'], $cols) . "\n\x1d\x21\x01";
        }

        $cmd .= "\n\x1b\x61\x00";

        $cashierUpper = strtoupper(trim((string) ($opts['cashier_name'] ?? 'KASIR')));
        if ($cashierUpper === '') {
            $cashierUpper = 'KASIR';
        }
        $orderType = (! empty($opts['order_type']) && $opts['order_type'] !== '-')
            ? (string) $opts['order_type']
            : 'Lainnya';

        $formatMeta = static fn (string $label, string $val): string => str_pad($label, 12, ' ') . ': ' . self::escPosClean($val);

        $cmd .= $formatMeta('No Nota', (string) ($opts['order_number'] ?? '-')) . "\n\n";
        $cmd .= $formatMeta('Waktu', self::formatCheckerDateTime($opts['order_time'] ?? null)) . "\n\n";
        $cmd .= $formatMeta('Order', $cashierUpper) . "\n\n";
        $cmd .= $formatMeta('Jenis Order', $orderType) . "\n\n";

        if (! empty($opts['table_number'])) {
            $cmd .= $formatMeta('Meja', (string) $opts['table_number']) . "\n\n";
        }

        // Double divider characteristic of kitchen checker
        $cmd .= "\x1d\x21\x00\x1b\x45\x00\x1b\x61\x00" . $divider . "\n";
        $cmd .= "\x1b\x61\x01------\n\n\x1b\x61\x00";

        $items = is_array($opts['items'] ?? null) ? $opts['items'] : [];
        foreach ($items as $item) {
            $qty = (float) ($item['qty'] ?? 1);
            $qtyStr = (floor($qty) == $qty)
                ? (string) ((int) $qty)
                : rtrim(rtrim(number_format($qty, 2, ',', '.'), '0'), ',');
            $prefix = ! empty($item['is_additional']) ? '[TAMBAHAN] ' : '';
            $itemName = strtoupper(self::stripLeadingQty((string) ($item['name'] ?? 'ITEM')));

            $cmd .= "\x1d\x21\x01\x1b\x45\x01"
                . self::escPosWrap($prefix . $qtyStr . ' ' . $itemName, $cols)
                . "\x1b\x45\x00\n";

            if (! empty($item['variations']) && is_array($item['variations'])) {
                foreach ($item['variations'] as $v) {
                    $vLabel = is_array($v)
                        ? (($v['variation_name'] ?? '') . ': ' . ($v['option_name'] ?? ''))
                        : (string) $v;
                    $cmd .= self::escPosWrap('  - ' . $vLabel, $cols) . "\n";
                }
            }

            if (! empty($item['note'])) {
                $cmd .= self::escPosWrap('  * ' . $item['note'], $cols) . "\n";
            }

            $cmd .= "\n";
        }

        $cmd .= "\x1d\x21\x00\x1b\x45\x00\x1b\x61\x00" . $divider . "\n";
        $cmd .= "\x1b\x61\x01------\n\n";
        $cmd .= self::formatCheckerDateTime(now()) . "\n";
        $cmd .= 'dicetak: ' . self::escPosClean($cashierUpper) . "\n";

        $footer = trim((string) ($opts['footer'] ?? ''));
        if ($footer !== '' && ! preg_match('/^[-=\s]*.*checker.*[-=\s]*$/i', $footer)) {
            $cmd .= self::escPosWrap($footer, $cols) . "\n";
        }

        $cmd .= "\x1b\x61\x00";
        $cmd .= $isBluetooth ? "\n\n\n\n\n\n" : "\n\n\n\n\n\x1d\x56\x00";

        return base64_encode($cmd);
    }

    private static function stripLeadingQty(string $name): string
    {
        return trim((string) preg_replace('/^\s*(?:\[TAMBAHAN\]\s*)?\d+(?:[.,]\d+)?\s*[xX]\s+/i', '', $name));
    }

    private static function escPosClean(string $text): string
    {
        $normalized = preg_replace('/[\r\n\t]+/', ' ', $text) ?? $text;
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $normalized);

        return rtrim($ascii !== false ? $ascii : preg_replace('/[^\x20-\x7E]/', '', $normalized));
    }

    private static function escPosWrap(string $text, int $cols): string
    {
        $clean = self::escPosClean($text);
        if ($clean === '' || strlen($clean) <= $cols) {
            return $clean;
        }

        return wordwrap($clean, $cols, "\n", true);
    }

    private static function escPosTableRow(string $left, string $right, int $cols): string
    {
        $l = self::escPosClean($left);
        $r = self::escPosClean($right);
        $totalLen = strlen($l) + strlen($r);

        if ($totalLen < $cols) {
            return $l . str_repeat(' ', $cols - $totalLen) . $r;
        }

        // If combined length hits/exceeds width, trim left label gracefully so right value never wraps mid-number!
        $maxLeft = max(4, $cols - strlen($r) - 1);
        if (strlen($l) > $maxLeft) {
            $l = substr($l, 0, $maxLeft);
        }
        $spaces = max(1, $cols - strlen($l) - strlen($r));

        return $l . str_repeat(' ', $spaces) . $r;
    }

    private static function formatCheckerDateTime(mixed $time = null): string
    {
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

        try {
            if ($time instanceof \DateTimeInterface) {
                $dt = \Carbon\Carbon::instance($time);
            } elseif (is_string($time) && preg_match('/^(\d{2})\/(\d{2})\/(\d{4})\s+(\d{2}):(\d{2})/', trim($time), $m)) {
                $dt = \Carbon\Carbon::create((int) $m[3], (int) $m[2], (int) $m[1], (int) $m[4], (int) $m[5]);
            } elseif (! empty($time)) {
                $dt = \Carbon\Carbon::parse((string) $time);
            } else {
                $dt = now();
            }
        } catch (\Throwable) {
            $dt = now();
        }

        $dd = str_pad((string) $dt->day, 2, '0', STR_PAD_LEFT);
        $mmm = $months[max(0, min(11, $dt->month - 1))];
        $yy = substr((string) $dt->year, -2);
        $hh = str_pad((string) $dt->hour, 2, '0', STR_PAD_LEFT);
        $min = str_pad((string) $dt->minute, 2, '0', STR_PAD_LEFT);

        return "{$dd} {$mmm} {$yy} {$hh}:{$min}";
    }
}
