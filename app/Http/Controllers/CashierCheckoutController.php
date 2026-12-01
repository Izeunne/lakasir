<?php

namespace App\Http\Controllers;

use App\Models\Tenants\CartDraft;
use App\Models\Tenants\CartItem;
use App\Models\Tenants\PaymentMethod;
use App\Models\Tenants\Printer;
use App\Models\Tenants\Product;
use App\Models\Tenants\Table;
use App\Services\PrintBridgeService;
use App\Services\Tenants\SellingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CashierCheckoutController extends Controller
{
    public function pay(Request $request, SellingService $sellingService): JsonResponse
    {
        $payload = $request->all();
        $items = $payload['items'] ?? [];

        if (empty($items)) {
            return response()->json([
                'ok' => false,
                'message' => __('Silakan pilih item pesanan terlebih dahulu.'),
            ], 422);
        }

        $productIds = collect($items)->pluck('product_id')->unique()->filter()->all();
        $productsMap = Product::with(['variations', 'stocks'])->whereIn('id', $productIds)->get()->keyBy('id');

        foreach ($items as $item) {
            $product = $productsMap->get($item['product_id'] ?? null);
            if (! $product) {
                continue;
            }
            if (! $product->is_non_stock && $product->stock_calculate < (float) ($item['qty'] ?? 1)) {
                return response()->json([
                    'ok' => false,
                    'message' => __('Stock is out') . ': ' . $product->name,
                ], 422);
            }
            $selected = collect($item['selected_variations'] ?? []);
            foreach ($product->variations as $var) {
                if ($var->is_required) {
                    $count = $selected->where('variation_id', $var->id)->count();
                    if ($count < max(1, $var->min ?? 1)) {
                        return response()->json([
                            'ok' => false,
                            'message' => __('Harap lengkapi semua variasi bertanda * Wajib pada item pesanan terlebih dahulu sebelum melanjutkan pembayaran.'),
                        ], 422);
                    }
                }
            }
        }

        $orderType = $payload['order_type'] ?? null;
        if (empty($orderType)) {
            return response()->json([
                'ok' => false,
                'message' => __('Silakan pilih kategori pesanan (Dine In, Take Away, atau Ojek Online) terlebih dahulu.'),
            ], 422);
        }

        $activeDraftId = ! empty($payload['active_draft_id']) ? (int) $payload['active_draft_id'] : null;
        $activeDraft = $activeDraftId ? CartDraft::find($activeDraftId) : null;
        $skipKitchenPrint = (bool) ($activeDraft?->is_kitchen_printed ?? false);

        $paymentMethodId = $payload['payment_method_id'] ?? null;
        $pMethod = $paymentMethodId ? PaymentMethod::find($paymentMethodId) : PaymentMethod::first();
        if (! $pMethod) {
            $pMethod = PaymentMethod::create([
                'name' => 'Cash',
                'is_cash' => true,
                'is_debit' => false,
                'is_credit' => false,
                'is_wallet' => false,
                'icon' => 'assets/images/payment-methods/cash.png',
            ]);
        }

        $draftItemStatusMap = [];
        if ($activeDraft) {
            foreach ($activeDraft->items ?? [] as $dItem) {
                $draftItemStatusMap[$this->buildSignature($dItem)] = [
                    'is_kitchen_printed' => (bool) ($dItem['is_kitchen_printed'] ?? $activeDraft->is_kitchen_printed),
                    'kitchen_printed_at' => $dItem['kitchen_printed_at'] ?? $activeDraft->kitchen_printed_at,
                ];
            }
        }

        $mappedProducts = collect($items)->map(function ($item) use ($draftItemStatusMap) {
            $status = $draftItemStatusMap[$this->buildSignature($item)] ?? null;
            $kitchenPrintedAt = $status['kitchen_printed_at'] ?? null;

            return [
                'product_id' => $item['product_id'],
                'qty' => (float) ($item['qty'] ?? 1),
                'price' => (float) ($item['price'] ?? 0),
                'discount_price' => (float) ($item['discount_price'] ?? 0),
                'price_unit_id' => $item['price_unit_id'] ?? null,
                'selected_variations' => $item['selected_variations'] ?? [],
                'note' => $item['note'] ?? null,
                'is_kitchen_printed' => (bool) ($status['is_kitchen_printed'] ?? false),
                'kitchen_printed_at' => $kitchenPrintedAt ? Carbon::parse($kitchenPrintedAt) : null,
            ];
        })->values()->all();

        $totalPrice = (float) ($payload['total_price'] ?? 0);
        $totalQty = collect($mappedProducts)->sum('qty');
        $payedMoney = (float) ($payload['payed_money'] ?? 0);

        $requestData = [
            'payment_method_id' => $pMethod->id,
            'member_id' => $payload['member_id'] ?? null,
            'table_id' => $payload['table_id'] ?? null,
            'voucher' => $payload['voucher'] ?? null,
            'discount_price' => (float) ($payload['discount_price'] ?? 0),
            'note' => $payload['note'] ?? null,
            'due_date' => $payload['due_date'] ?? null,
            'payed_money' => $payedMoney,
            'money_changes' => $payedMoney - $totalPrice,
            'friend_price' => (bool) ($payload['friend_price'] ?? false),
            'total_price' => $totalPrice,
            'total_qty' => $totalQty,
            'order_type' => $orderType,
            'skip_kitchen_print' => $skipKitchenPrint,
            'defer_pdf' => true,
            'products' => $mappedProducts,
        ];

        $validator = Validator::make($requestData, [
            'fee' => ['numeric'],
            'payment_method_id' => ['required'],
            'member_id' => Rule::requiredIf(fn () => $pMethod->is_credit),
            'due_date' => Rule::requiredIf(fn () => $pMethod->is_credit),
            'payed_money' => [
                ! $pMethod->is_credit ? 'gte:total_price' : null,
                Rule::requiredIf(fn () => ! $pMethod->is_credit),
            ],
            'total_price' => ['required_if:friend_price,true', 'numeric'],
            'total_qty' => ['required_if:friend_price,true', 'numeric'],
            'friend_price' => ['required', 'boolean'],
            'products' => ['required', 'array'],
            'products.*.product_id' => ['required'],
            'products.*.price' => ['required_if:friend_price,true', 'numeric'],
            'products.*.qty' => ['required', 'numeric', 'min:1'],
        ]);

        if ($validator->fails()) {
            throw ValidationException::withMessages($validator->messages()->toArray());
        }

        $data = array_merge($requestData, $sellingService->mapProductRequest($requestData));
        $selling = $sellingService->create($data);

        CartItem::query()->cashier()->delete();

        if ($activeDraftId) {
            CartDraft::whereKey($activeDraftId)->delete();
        }

        $loadedSelling = $selling->load('sellingDetails.product.category', 'paymentMethod', 'member', 'table', 'user');

        return response()->json([
            'ok' => true,
            'selling' => $loadedSelling->toArray(),
            'skip_kitchen_print' => $skipKitchenPrint,
            'deleted_draft_id' => $activeDraftId,
        ]);
    }

    public function saveDraft(Request $request): JsonResponse
    {
        $payload = $request->input('payload', $request->all());
        $clearCartAfter = (bool) $request->input('clear_cart_after', true);
        $items = $payload['items'] ?? [];

        if (empty($items)) {
            return response()->json([
                'ok' => false,
                'message' => __('Silakan pilih item pesanan terlebih dahulu sebelum menyimpan draft.'),
            ], 422);
        }

        $orderType = $payload['order_type'] ?? null;
        if (empty($orderType) || ! in_array($orderType, ['dine_in', 'take_away', 'ojek_online'], true)) {
            return response()->json([
                'ok' => false,
                'message' => __('Silakan pilih kategori pesanan (Dine In, Take Away, atau Ojek Online) terlebih dahulu.'),
            ], 422);
        }

        $productIds = collect($items)->pluck('product_id')->unique()->filter()->all();
        $products = Product::with(['category', 'variations'])->whereIn('id', $productIds)->get()->keyBy('id');

        foreach ($items as $item) {
            $product = $products->get($item['product_id'] ?? null);
            if (! $product) {
                continue;
            }
            $selected = collect($item['selected_variations'] ?? []);
            foreach ($product->variations as $var) {
                if ($var->is_required) {
                    $count = $selected->where('variation_id', $var->id)->count();
                    if ($count < max(1, $var->min ?? 1)) {
                        return response()->json([
                            'ok' => false,
                            'message' => __('Harap lengkapi semua variasi bertanda * Wajib pada item pesanan terlebih dahulu sebelum melanjutkan pembayaran.'),
                        ], 422);
                    }
                }
            }
        }

        $draftName = trim((string) ($payload['draft_name'] ?? ''));
        $tableId = ! empty($payload['table_id']) ? (int) $payload['table_id'] : null;

        if (blank($draftName)) {
            $orderLabel = match ($orderType) {
                'dine_in' => 'Dine In',
                'take_away' => 'Take Away',
                'ojek_online' => 'Ojek Online',
                default => 'Pesanan',
            };
            $table = $tableId ? Table::find($tableId) : null;
            $tablePart = $table ? (' - Meja ' . $table->number) : '';
            $draftName = $orderLabel . $tablePart . ' #' . (CartDraft::count() + 1);
        }

        $activeDraftId = ! empty($payload['active_draft_id']) ? (int) $payload['active_draft_id'] : null;
        $existingDraft = $activeDraftId ? CartDraft::find($activeDraftId) : null;
        $existingItems = $existingDraft ? ($existingDraft->items ?? []) : [];
        $alreadyKitchenPrinted = (bool) ($existingDraft?->is_kitchen_printed ?? false);

        $existingPrintedQtyMap = [];
        $existingPrintedMetaMap = [];
        foreach ($existingItems as $exItem) {
            $sig = $this->buildSignature($exItem);
            $exPrintedQty = floatval($exItem['printed_qty'] ?? ($alreadyKitchenPrinted ? ($exItem['qty'] ?? 0) : 0));
            $existingPrintedQtyMap[$sig] = ($existingPrintedQtyMap[$sig] ?? 0) + $exPrintedQty;
            if (! empty($exItem['is_kitchen_printed'])) {
                $existingPrintedMetaMap[$sig] = $exItem['kitchen_printed_at'] ?? null;
            }
        }

        $hasAnyConfiguredPrinter = Printer::active()->exists();
        $draftPrinters = Printer::active()
            ->get()
            ->filter(fn ($p) => (bool) ($p->print_on_draft ?? ! $p->show_price));

        $itemsPayload = [];
        $itemsToPrint = [];

        foreach ($items as $item) {
            $sig = $this->buildSignature($item);
            $product = $products->get($item['product_id']);
            $categoryId = $product?->category_id ? (int) $product->category_id : null;
            $matchesKitchenPrinter = ! $hasAnyConfiguredPrinter
                ? true
                : $draftPrinters->contains(fn ($p) => $p->appliesToCategory($categoryId));

            $alreadyPrinted = $existingPrintedQtyMap[$sig] ?? 0;
            $currentQty = floatval($item['qty'] ?? 1);
            $unprintedQty = $matchesKitchenPrinter ? max(0, $currentQty - $alreadyPrinted) : 0;
            $itemIsKitchenPrinted = $matchesKitchenPrinter && ($currentQty > 0);
            $itemKitchenPrintedAt = $unprintedQty > 0
                ? now()->toIso8601String()
                : ($existingPrintedMetaMap[$sig] ?? ($itemIsKitchenPrinted ? now()->toIso8601String() : null));

            $itemsPayload[] = [
                'product_id' => $item['product_id'],
                'qty' => $currentQty,
                'price' => floatval($item['price'] ?? 0),
                'discount_price' => floatval($item['discount_price'] ?? 0),
                'price_unit_id' => $item['price_unit_id'] ?? null,
                'selected_variations' => $item['selected_variations'] ?? [],
                'note' => $item['note'] ?? null,
                'printed_qty' => $matchesKitchenPrinter ? $currentQty : 0,
                'is_kitchen_printed' => $itemIsKitchenPrinted,
                'kitchen_printed_at' => $itemKitchenPrintedAt,
            ];

            if ($unprintedQty > 0) {
                $itemsToPrint[] = [
                    'product_id' => $item['product_id'],
                    'product' => [
                        'id' => $product?->id,
                        'name' => $product?->name ?? 'Item',
                        'category_id' => $product?->category_id,
                        'category_name' => $product?->category?->name ?? null,
                    ],
                    'qty' => $unprintedQty,
                    'total_qty' => $currentQty,
                    'is_additional' => ($alreadyPrinted > 0 || ($alreadyKitchenPrinted && ! empty($existingDraft))),
                    'price' => floatval($item['price'] ?? 0),
                    'selected_variations' => $item['selected_variations'] ?? [],
                    'note' => $item['note'] ?? null,
                ];
            }
        }

        $didPrint = ! empty($itemsToPrint);

        $draftData = [
            'user_id' => pos_user_id(),
            'name' => $draftName,
            'order_type' => $orderType,
            'member_id' => ! empty($payload['member_id']) ? (int) $payload['member_id'] : null,
            'table_id' => $tableId,
            'voucher' => $payload['voucher'] ?? null,
            'discount_price' => floatval($payload['discount_price'] ?? 0),
            'note' => $payload['note'] ?? null,
            'total_price' => floatval($payload['total_price'] ?? 0),
            'items' => $itemsPayload,
            'is_kitchen_printed' => $didPrint ? true : $alreadyKitchenPrinted,
            'kitchen_printed_at' => $didPrint ? now() : $existingDraft?->kitchen_printed_at,
        ];

        if ($existingDraft) {
            $existingDraft->update($draftData);
            $savedDraft = $existingDraft->fresh(['table', 'member', 'user']);
        } else {
            $savedDraft = CartDraft::create($draftData)->load(['table', 'member', 'user']);
        }

        $draftPayload = null;
        if ($didPrint) {
            $draftPayload = [
                'id' => $savedDraft->id,
                'name' => $savedDraft->name,
                'order_type' => $savedDraft->order_type,
                'order_type_label' => $savedDraft->order_type_label,
                'table' => $savedDraft->table ? ['number' => $savedDraft->table->number] : null,
                'user' => ['name' => pos_user()?->name ?? auth()->user()?->name ?? 'Kasir'],
                'created_at' => now()->format('d/m/Y H:i'),
                'items_to_print' => $itemsToPrint,
                'has_additions' => collect($itemsToPrint)->contains('is_additional', true),
                'is_reprint' => false,
            ];

            try {
                PrintBridgeService::queueDraftPrints($savedDraft, $itemsToPrint);
            } catch (\Throwable $e) {
                // Ignore background bridge queue error if not configured
            }
        }

        if ($clearCartAfter) {
            CartItem::query()->cashier()->delete();
        }

        $formattedItems = collect($savedDraft->items ?? [])->map(function ($item) use ($products) {
            $item['product_name'] = $products->get($item['product_id'])?->name ?? 'Item';
            return $item;
        })->values()->all();

        $formattedDraft = [
            'id' => $savedDraft->id,
            'name' => $savedDraft->name,
            'order_type' => $savedDraft->order_type,
            'order_type_label' => $savedDraft->order_type_label,
            'member_id' => $savedDraft->member_id,
            'member_name' => $savedDraft->member?->name,
            'table_id' => $savedDraft->table_id,
            'table_number' => $savedDraft->table?->number,
            'voucher' => $savedDraft->voucher,
            'discount_price' => (float) $savedDraft->discount_price,
            'note' => $savedDraft->note,
            'total_price' => (float) $savedDraft->total_price,
            'is_kitchen_printed' => (bool) $savedDraft->is_kitchen_printed,
            'kitchen_printed_at' => $savedDraft->kitchen_printed_at?->format('d M Y H:i'),
            'updated_at' => $savedDraft->updated_at?->format('d M Y H:i'),
            'items' => $formattedItems,
        ];

        return response()->json([
            'ok' => true,
            'clear_cart' => $clearCartAfter,
            'active_draft_id' => $savedDraft->id,
            'draft_name' => $savedDraft->name,
            'is_kitchen_printed' => (bool) $savedDraft->is_kitchen_printed,
            'printed_to_kitchen' => $didPrint,
            'draft_payload' => $draftPayload,
            'draft' => $formattedDraft,
        ]);
    }

    private function buildSignature(array $item): string
    {
        $productId = $item['product_id'] ?? null;
        $variations = $item['selected_variations'] ?? [];
        $note = $item['note'] ?? '';
        $priceUnitId = $item['price_unit_id'] ?? '';

        if (is_array($variations)) {
            usort($variations, fn ($a, $b) => ($a['option_id'] ?? 0) <=> ($b['option_id'] ?? 0));
        }

        return $productId . '|' . $priceUnitId . '|' . md5(json_encode($variations)) . '|' . trim((string) $note);
    }
}
