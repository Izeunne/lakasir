<?php

namespace App\Listeners;

use App\Events\SellingCreated;
use App\Services\Tenants\ReceiptPdfService;
use Illuminate\Support\Facades\Log;

class SaveReceiptPdf
{
    public function __construct(protected ReceiptPdfService $receiptPdfService)
    {
    }

    /**
     * Handle the event.
     */
    public function handle(SellingCreated $event): void
    {
        $selling = $event->selling;

        if (! empty($event->data['defer_pdf'])) {
            dispatch(function () use ($selling) {
                try {
                    app(ReceiptPdfService::class)->saveToStorage($selling);
                } catch (\Throwable $e) {
                    Log::warning('Failed to auto-save receipt PDF for Selling #'.$selling->id.': '.$e->getMessage());
                }
            })->afterResponse();

            return;
        }

        try {
            $this->receiptPdfService->saveToStorage($selling);
        } catch (\Throwable $e) {
            Log::warning('Failed to auto-save receipt PDF for Selling #'.$selling->id.': '.$e->getMessage());
        }
    }
}

