<?php

namespace Tests\Support;

use App\Models\Invoice;
use App\Models\LandlordPayOSConfig;
use App\Models\PayOSPaymentRequest;
use App\Services\PayOSService;
use LogicException;
use PayOS\Models\V2\PaymentRequests\CreatePaymentLinkResponse;
use PayOS\Models\V2\PaymentRequests\PaymentLink;
use PayOS\Models\Webhooks\ConfirmWebhookResponse;
use PayOS\Models\Webhooks\WebhookData;

class OfflinePayOSService extends PayOSService
{
    protected function createPaymentLink(Invoice $invoice, PayOSPaymentRequest $request): CreatePaymentLinkResponse
    {
        throw new LogicException('PayOS merchant API is disabled in tests; mock createPaymentLink explicitly.');
    }

    protected function fetchPaymentLink(PayOSPaymentRequest $request): PaymentLink
    {
        throw new LogicException('PayOS merchant API is disabled in tests; mock fetchPaymentLink explicitly.');
    }

    protected function cancelPaymentLink(PayOSPaymentRequest $request): PaymentLink
    {
        throw new LogicException('PayOS merchant API is disabled in tests; mock cancelPaymentLink explicitly.');
    }

    public function verifyWebhook(array $payload, ?LandlordPayOSConfig $config = null): WebhookData
    {
        throw new LogicException('PayOS webhook verification must be mocked in tests.');
    }

    public function confirmWebhook(?LandlordPayOSConfig $config = null): ConfirmWebhookResponse|array
    {
        throw new LogicException('PayOS merchant API is disabled in tests; mock confirmWebhook explicitly.');
    }
}
