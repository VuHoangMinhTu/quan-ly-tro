<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SecurityEventLog
{
    public static function manualPayment(string $action, int $userId, int $invoiceId): void
    {
        rescue(fn () => Log::info('security.manual_payment_'.$action, [
            'user_id' => $userId,
            'invoice_id' => $invoiceId,
        ]), report: false);
    }

    public static function sampled(string $event): void
    {
        rescue(function () use ($event): void {
            if (Cache::add('security-event:'.$event, true, 60)) {
                Log::warning('security.'.$event);
            }
        }, report: false);
    }
}
