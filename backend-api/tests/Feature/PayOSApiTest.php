<?php

namespace Tests\Feature;

use App\Exceptions\PayOSReconciliationException;
use App\Models\BoardingHouse;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\Landlord;
use App\Models\Payment;
use App\Models\PayOSPaymentRequest;
use App\Models\Room;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PayOSService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PayOS\Core\ObjectSerializer;
use PayOS\Crypto\CryptoProvider;
use PayOS\Exceptions\NotFoundException;
use PayOS\Exceptions\WebhookException;
use PayOS\Models\V2\PaymentRequests\CreatePaymentLinkResponse;
use PayOS\Models\V2\PaymentRequests\PaymentLink;
use PayOS\Models\V2\PaymentRequests\PaymentLinkStatus;
use PayOS\Models\Webhooks\WebhookData;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\OfflinePayOSService;
use Tests\TestCase;

class PayOSApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.payos.new_requests_enabled' => true]);
    }

    public function test_retired_payos_rejects_new_requests_and_merchant_transport_without_losing_cash_payments(): void
    {
        config(['services.payos.new_requests_enabled' => false, 'services.payos.merchant_api_enabled' => false]);
        [$user, $invoice] = $this->ownerAndInvoice(500_000);

        $this->withToken($user->createToken('test')->plainTextToken)
            ->postJson("/api/invoices/{$invoice->id}/payos")
            ->assertStatus(503);
        $this->assertDatabaseCount('payos_payment_requests', 0);

        $this->postJson("/api/invoices/{$invoice->id}/payments", [
            'amount' => 200_000,
            'payment_method' => 'CASH',
            'paid_at' => '2026-10-15 10:00:00',
        ])->assertCreated();
        $this->assertSame('PARTIALLY_PAID', $invoice->fresh()->status);
        $this->assertDatabaseCount('payments', 1);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('PayOS merchant API is disabled.');
        (new PayOSService)->confirmWebhook();
    }

    public function test_legacy_webhook_signature_verification_does_not_construct_merchant_client(): void
    {
        config(['services.payos.checksum_key' => 'offline-test-key', 'services.payos.merchant_api_enabled' => false]);
        $data = new WebhookData(123456, 100_000, 'Legacy', '123', 'REFERENCE', '2026-10-15T10:00:00+07:00', 'VND', 'old-link', '00', 'success');
        $serialized = ObjectSerializer::toArray($data);
        $payload = ['code' => '00', 'desc' => 'success', 'success' => true, 'data' => $serialized,
            'signature' => (new CryptoProvider)->createSignatureFromObj($serialized, 'offline-test-key')];

        $this->assertSame($data->orderCode, (new PayOSService)->verifyWebhook($payload)->orderCode);
        $payload['signature'] = str_repeat('0', 64);
        $this->expectException(WebhookException::class);
        (new PayOSService)->verifyWebhook($payload);
    }

    public function test_signed_legacy_webhook_still_records_an_existing_payment_after_new_payos_is_disabled(): void
    {
        [$user, $invoice] = $this->ownerAndInvoice(3_000_000);
        $request = $this->paymentRequest($invoice, 3_000_000);
        config(['services.payos.new_requests_enabled' => false, 'services.payos.merchant_api_enabled' => false,
            'services.payos.global_fallback_landlord_id' => $user->landlord->id,
            'services.payos.checksum_key' => 'offline-test-key']);
        $this->app->instance(PayOSService::class, new PayOSService);
        $data = ObjectSerializer::toArray($this->webhookData($request, 3_000_000));
        $payload = ['code' => '00', 'desc' => 'success', 'success' => true, 'data' => $data,
            'signature' => (new CryptoProvider)->createSignatureFromObj($data, 'offline-test-key')];

        $this->postJson('/api/webhooks/payos', $payload)->assertOk();
        $this->postJson('/api/webhooks/payos', $payload)->assertOk();
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame('PAID', $invoice->fresh()->status);
    }

    public function test_manual_partial_payment_marks_old_link_stale_without_merchant_cancellation(): void
    {
        [$user, $invoice] = $this->ownerAndInvoice(3_000_000);
        $request = $this->paymentRequest($invoice, 3_000_000);
        config(['services.payos.new_requests_enabled' => false, 'services.payos.merchant_api_enabled' => false]);
        $this->app->instance(PayOSService::class, new PayOSService);

        $this->withToken($user->createToken('test-read')->plainTextToken)
            ->getJson("/api/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('data.payos_payment_request', null);
        $this->assertDatabaseHas('payos_payment_requests', ['id' => $request->id]);

        $this->withToken($user->createToken('test')->plainTextToken)
            ->postJson("/api/invoices/{$invoice->id}/payments", [
                'amount' => 1_000_000, 'payment_method' => 'CASH', 'paid_at' => '2026-10-15 10:00:00',
            ])->assertCreated();

        $this->assertSame('STALE', $request->fresh()->status);
        $this->assertSame('PARTIALLY_PAID', $invoice->fresh()->status);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_unmocked_payos_client_cannot_contact_merchant_api_in_tests(): void
    {
        $service = app(PayOSService::class);
        $this->assertInstanceOf(OfflinePayOSService::class, $service);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('PayOS merchant API is disabled in tests');
        $service->confirmWebhook();
    }

    public function test_disabled_creation_preserves_legacy_requests_and_payments(): void
    {
        [$user, $invoice] = $this->ownerAndInvoice(5_000_000, 0);
        $request = $this->paymentRequest($invoice, 5_000_000);
        $before = $request->fresh()->getAttributes();
        config(['services.payos.new_requests_enabled' => false]);
        $this->withToken($user->createToken('test')->plainTextToken)
            ->postJson("/api/invoices/{$invoice->id}/payos")->assertStatus(503);
        $this->assertSame($before, $request->fresh()->getAttributes());
        $this->assertDatabaseCount('payos_payment_requests', 1);
        $this->assertDatabaseCount('payments', 0);
        $this->expectException(HttpException::class);
        app(PayOSService::class)->createOrReuse($invoice);
    }

    public function test_owner_can_create_a_payos_payment_request_for_the_remaining_amount(): void
    {
        [$user, $invoice] = $this->ownerAndInvoice(5_000_000, 2_000_000);
        $paymentRequest = $this->paymentRequest($invoice, 3_000_000);
        $service = Mockery::mock(PayOSService::class);
        $service->shouldReceive('createOrReuse')->once()->andReturn($paymentRequest);
        $service->shouldReceive('payload')->once()->andReturn([
            'order_code' => $paymentRequest->order_code,
            'checkout_url' => 'https://pay.example/checkout',
            'qr_code' => '000201010212',
            'amount' => 3_000_000,
            'description' => 'NGUYEN VAN AN CK',
            'status' => 'PENDING',
        ]);
        $service->shouldReceive('messageFor')->once()->andReturn('Yêu cầu thanh toán payOS đã sẵn sàng.');
        $this->app->instance(PayOSService::class, $service);

        $this->withToken($user->createToken('test')->plainTextToken)
            ->postJson("/api/invoices/{$invoice->id}/payos")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.payment_request.amount', 3_000_000)
            ->assertJsonPath('data.payment_request.description', 'NGUYEN VAN AN CK')
            ->assertJsonPath('data.payment_request.checkout_url', 'https://pay.example/checkout');
    }

    public function test_builds_payment_description_from_the_contract_tenant_name(): void
    {
        config(['services.payos.description_max_length' => 64]);
        [, $invoice] = $this->ownerAndInvoiceWithTenant('Nguyễn Văn An');

        $this->assertSame('NGUYEN VAN AN CK', app(PayOSService::class)->buildPaymentDescription($invoice));
    }

    public function test_normalizes_vietnamese_accents_in_a_payment_description(): void
    {
        config(['services.payos.description_max_length' => 64]);
        [, $invoice] = $this->ownerAndInvoiceWithTenant('Đỗ Thị Hồng Ngọc');

        $this->assertSame('DO THI HONG NGOC CK', app(PayOSService::class)->buildPaymentDescription($invoice));
    }

    #[DataProvider('tenantDescriptionLimits')]
    public function test_full_name_is_kept_when_it_fits_and_only_shortened_when_needed(string $name, int $limit, string $expected): void
    {
        config(['services.payos.description_max_length' => $limit]);
        [, $invoice] = $this->ownerAndInvoiceWithTenant($name);

        $description = app(PayOSService::class)->buildPaymentDescription($invoice);

        $this->assertSame($expected, $description);
        $this->assertLessThanOrEqual($limit, mb_strlen($description));
    }

    public static function tenantDescriptionLimits(): array
    {
        return [
            'Minh Tu full name at fifty' => ['Minh Tú', 50, 'MINH TU CK'],
            'Nguyen Van An full name at fifty' => ['Nguyễn Văn An', 50, 'NGUYEN VAN AN CK'],
            'Minh Tu fits exactly at ten' => ['Minh Tú', 10, 'MINH TU CK'],
            'Minh Tu needs abbreviation at nine' => ['Minh Tú', 9, 'MTU CK'],
            'full Vietnamese name fits exactly' => ['Nguyễn Văn An', 16, 'NGUYEN VAN AN CK'],
            'punctuation and repeated whitespace' => ["  Nguyễn\tThị   Quế-Hương!! ", 32, 'NGUYEN THI QUE HUONG CK'],
            'minimal positive limit remains nonempty' => ['Minh Tú', 1, 'C'],
        ];
    }

    public function test_linked_channel_keeps_the_full_name_with_unlimited_description_setting(): void
    {
        config(['services.payos.description_max_length' => 0]);
        [, $invoice] = $this->ownerAndInvoiceWithTenant('Minh Tú');

        $this->assertSame('MINH TU CK', app(PayOSService::class)->buildPaymentDescription($invoice));
    }

    public function test_new_request_at_fifty_snapshots_and_returns_the_full_name_sent_to_payos(): void
    {
        config(['services.payos.description_max_length' => 50]);
        [$user, $invoice] = $this->ownerAndInvoiceWithTenant('Minh Tú');
        $service = $this->reconciliationService();
        $service->shouldReceive('createPaymentLink')->once()->withArgs(
            function (Invoice $createdInvoice, PayOSPaymentRequest $request) use ($invoice): bool {
                $this->assertTrue($createdInvoice->is($invoice));
                $this->assertSame('MINH TU CK', $request->description);

                return true;
            },
        )->andReturn($this->createdLink(9_000_000_001, 1_000_000));
        $this->app->instance(PayOSService::class, $service);

        $this->withToken($user->createToken('test')->plainTextToken)
            ->postJson("/api/invoices/{$invoice->id}/payos")
            ->assertOk()
            ->assertJsonPath('data.payment_request.description', 'MINH TU CK');

        $this->assertDatabaseCount('payos_payment_requests', 1);
        $this->assertDatabaseHas('payos_payment_requests', [
            'invoice_id' => $invoice->id,
            'description' => 'MINH TU CK',
            'status' => 'PENDING',
        ]);
    }

    #[DataProvider('descriptionEnvironmentValues')]
    public function test_description_config_only_enables_unlimited_mode_for_explicit_zero(string $value, int $expected): void
    {
        $key = 'PAYOS_DESCRIPTION_MAX_LENGTH';
        $hadEnv = array_key_exists($key, $_ENV);
        $hadServer = array_key_exists($key, $_SERVER);
        $previousEnv = $_ENV[$key] ?? null;
        $previousServer = $_SERVER[$key] ?? null;
        $previousProcess = getenv($key);

        try {
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            putenv($key.'='.$value);
            $services = require config_path('services.php');

            $this->assertSame($expected, $services['payos']['description_max_length']);
        } finally {
            if ($hadEnv) {
                $_ENV[$key] = $previousEnv;
            } else {
                unset($_ENV[$key]);
            }
            if ($hadServer) {
                $_SERVER[$key] = $previousServer;
            } else {
                unset($_SERVER[$key]);
            }
            putenv($previousProcess === false ? $key : $key.'='.$previousProcess);
        }
    }

    public static function descriptionEnvironmentValues(): array
    {
        return [
            'explicit unlimited' => ['0', 0],
            'non-linked channel' => ['9', 9],
            'finite limit' => ['32', 32],
            'empty must not mean unlimited' => ['', 9],
            'invalid must not mean unlimited' => ['invalid', 9],
            'negative must not mean unlimited' => ['-1', 9],
        ];
    }

    public function test_unlimited_new_request_snapshots_a_full_description_longer_than_255_characters(): void
    {
        config(['services.payos.description_max_length' => 0]);
        $name = str_repeat('A', 255);
        $expected = $name.' CK';
        [, $invoice] = $this->ownerAndInvoiceWithTenant($name);
        $service = $this->reconciliationService();
        $service->shouldReceive('createPaymentLink')->once()->withArgs(
            function (Invoice $createdInvoice, PayOSPaymentRequest $request) use ($expected): bool {
                $this->assertSame($expected, $request->description);

                return true;
            },
        )->andReturn($this->createdLink(9_000_000_002, 1_000_000));

        $request = $service->createOrReuse($invoice);

        $this->assertSame($expected, $service->payload($request)['description']);
        $this->assertDatabaseHas('payos_payment_requests', ['id' => $request->id, 'description' => $expected]);
        $this->assertSame('text', Schema::getColumnType('payos_payment_requests', 'description'));
    }

    public function test_description_migration_refuses_a_rollback_that_would_truncate_a_snapshot(): void
    {
        [, $invoice] = $this->ownerAndInvoice();
        $description = str_repeat('A', 255).' CK';
        $request = $this->paymentRequest($invoice, 1_000_000, ['description' => $description]);
        $migration = require database_path('migrations/2026_10_12_184309_expand_payos_payment_description_to_text.php');

        try {
            $migration->down();
            $this->fail('A historical description must never be truncated by a rollback.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Cannot restore VARCHAR(255) while longer payOS descriptions exist.', $exception->getMessage());
        }

        $this->assertSame('text', Schema::getColumnType('payos_payment_requests', 'description'));
        $this->assertDatabaseHas('payos_payment_requests', ['id' => $request->id, 'description' => $description]);
    }

    public function test_unlimited_fallback_preserves_the_entire_normalized_invoice_code(): void
    {
        config(['services.payos.description_max_length' => 0]);
        [, $invoice] = $this->ownerAndInvoice();
        // Historical fixtures bypass the new immutable business-code write path.
        DB::table('invoices')->where('id', $invoice->id)->update(['invoice_code' => 'HD-P101-2026-10']);

        $this->assertSame('HDP101202610', app(PayOSService::class)->buildPaymentDescription($invoice->fresh()));
    }

    public function test_unlimited_mode_reuses_an_existing_qr_without_rewriting_the_description(): void
    {
        [, $invoice] = $this->ownerAndInvoiceWithTenant('Minh Tú');
        $existing = $this->paymentRequest($invoice, 1_000_000, ['description' => 'MTU CK']);
        config(['services.payos.description_max_length' => 0]);
        $service = $this->reconciliationService();
        $service->shouldReceive('createPaymentLink')->never();
        $service->shouldReceive('fetchPaymentLink')->never();

        $result = $service->createOrReuse($invoice);

        $this->assertSame($existing->id, $result->id);
        $this->assertSame('MTU CK', $result->description);
        $this->assertDatabaseCount('payos_payment_requests', 1);
        $this->assertDatabaseHas('payos_payment_requests', ['id' => $existing->id, 'description' => 'MTU CK']);
    }

    #[DataProvider('reusableDescriptionStatuses')]
    public function test_increasing_limit_does_not_replace_or_rewrite_a_usable_request(string $status): void
    {
        config(['services.payos.description_max_length' => 9]);
        [, $invoice] = $this->ownerAndInvoiceWithTenant('Minh Tú');
        $request = $this->paymentRequest($invoice, 1_000_000, ['description' => 'MTU CK', 'status' => $status]);
        $service = $this->reconciliationService();
        $service->shouldReceive('createPaymentLink')->never();
        $service->shouldReceive('fetchPaymentLink')->never();
        config(['services.payos.description_max_length' => 32]);

        $result = $service->createOrReuse($invoice);

        $this->assertSame($request->id, $result->id);
        $this->assertSame('MTU CK', $service->payload($result)['description']);
        $this->assertSame('reused', $result->getAttribute('_payos_action'));
        $this->assertDatabaseHas('payos_payment_requests', ['id' => $request->id, 'description' => 'MTU CK', 'status' => $status]);
        $this->assertDatabaseCount('payos_payment_requests', 1);
    }

    public static function reusableDescriptionStatuses(): array
    {
        return [
            'pending' => ['PENDING'],
            'processing' => ['PROCESSING'],
            'active' => ['ACTIVE'],
        ];
    }

    public function test_a_very_long_tenant_name_is_shortened_deterministically_within_the_configured_limit(): void
    {
        config(['services.payos.description_max_length' => 16]);
        [, $invoice] = $this->ownerAndInvoiceWithTenant('Nguyễn Văn Nguyễn Đức Thanh Long');

        $description = app(PayOSService::class)->buildPaymentDescription($invoice);

        $this->assertSame('NVNDTLONG CK', $description);
        $this->assertLessThanOrEqual(16, mb_strlen($description));
    }

    public function test_abbreviates_a_long_tenant_description_to_the_configured_limit(): void
    {
        config(['services.payos.description_max_length' => 9]);
        [, $invoice] = $this->ownerAndInvoiceWithTenant('Đỗ Thị Hồng Ngọc');

        $description = app(PayOSService::class)->buildPaymentDescription($invoice);

        $this->assertSame('DNGOC CK', $description);
        $this->assertLessThanOrEqual(9, mb_strlen($description));
    }

    public function test_payment_description_falls_back_to_the_normalized_invoice_code_without_a_contract(): void
    {
        config(['services.payos.description_max_length' => 64]);
        [, $invoice] = $this->ownerAndInvoice();
        DB::table('invoices')->where('id', $invoice->id)->update(['invoice_code' => 'HD-10-2026']);

        $this->assertSame('HD102026', app(PayOSService::class)->buildPaymentDescription($invoice->fresh()));
    }

    public function test_payment_description_falls_back_to_order_code_when_no_name_or_invoice_code_exists(): void
    {
        config(['services.payos.description_max_length' => 64]);
        [, $invoice] = $this->ownerAndInvoice();
        DB::table('invoices')->where('id', $invoice->id)->update(['invoice_code' => '']);

        $this->assertSame('PAYOS9000000123', app(PayOSService::class)->buildPaymentDescription($invoice->fresh(), 9_000_000_123));
    }

    public function test_a_new_payos_request_snapshots_the_description_before_it_is_sent_to_payos(): void
    {
        config(['services.payos.description_max_length' => 64]);
        [, $invoice] = $this->ownerAndInvoiceWithTenant('Nguyễn Văn An');
        $service = $this->reconciliationService();
        $service->shouldReceive('createPaymentLink')->once()->withArgs(
            function (Invoice $createdInvoice, PayOSPaymentRequest $request) use ($invoice): bool {
                $this->assertTrue($createdInvoice->is($invoice));
                $this->assertSame('NGUYEN VAN AN CK', $request->description);

                return true;
            },
        )->andReturn($this->createdLink(9_000_000_002, 1_000_000));

        $request = $service->createOrReuse($invoice);

        $this->assertSame('NGUYEN VAN AN CK', $request->description);
        $this->assertDatabaseHas('payos_payment_requests', [
            'id' => $request->id,
            'description' => 'NGUYEN VAN AN CK',
        ]);
        $this->assertSame('NGUYEN VAN AN CK', $service->payload($request)['description']);
    }

    public function test_a_usable_legacy_request_is_reused_without_rebuilding_its_description(): void
    {
        config(['services.payos.description_max_length' => 9]);
        [, $invoice] = $this->ownerAndInvoiceWithTenant('Nguyễn Văn An');
        $request = $this->paymentRequest($invoice, 1_000_000, ['description' => 'LEGACY DESCRIPTION']);

        $result = app(PayOSService::class)->createOrReuse($invoice);

        $this->assertSame($request->id, $result->id);
        $this->assertSame('LEGACY DESCRIPTION', $result->description);
        $this->assertDatabaseCount('payos_payment_requests', 1);
    }

    public function test_webhook_matching_uses_order_code_not_the_description_snapshot(): void
    {
        [, $invoice] = $this->ownerAndInvoice(3_000_000);
        $request = $this->paymentRequest($invoice, 3_000_000, ['description' => 'NGUYEN VAN AN CK']);
        $data = new WebhookData(
            $request->order_code,
            3_000_000,
            'UNRELATED TRANSFER TEXT',
            '123',
            'PAYOS-REFERENCE-DESCRIPTION-TEST',
            '2026-09-29T10:00:00+07:00',
            'VND',
            $request->payment_link_id,
            '00',
            'success',
        );
        $service = Mockery::mock(OfflinePayOSService::class)->makePartial();
        $service->shouldReceive('verifyWebhook')->once()->andReturn($data);
        $this->app->instance(PayOSService::class, $service);

        $this->postJson('/api/webhooks/payos', ['code' => '00'])->assertOk();

        $this->assertDatabaseHas('payments', [
            'invoice_id' => $invoice->id,
            'external_reference' => 'PAYOS-REFERENCE-DESCRIPTION-TEST',
        ]);
    }

    public function test_reconciliation_recovers_a_pending_request_without_creating_another_order(): void
    {
        [, $invoice] = $this->ownerAndInvoice(3_000_000);
        $request = PayOSPaymentRequest::create([
            'invoice_id' => $invoice->id,
            'order_code' => 9_000_000_111,
            'payment_link_id' => 'payos-link-reconcile',
            'checkout_url' => 'https://pay.example/checkout',
            'qr_code' => '000201010212',
            'amount' => 3_000_000,
            'status' => 'RECONCILIATION_REQUIRED',
        ]);
        $service = $this->reconciliationService();
        $service->shouldReceive('fetchPaymentLink')->once()->andReturn($this->remoteLink($request, PaymentLinkStatus::PENDING));
        $service->shouldReceive('createPaymentLink')->never();

        $result = $service->createOrReuse($invoice);

        $this->assertSame($request->id, $result->id);
        $this->assertSame('PENDING', $request->fresh()->status);
        $this->assertSame('reconciled', $result->getAttribute('_payos_action'));
        $this->assertDatabaseCount('payos_payment_requests', 1);
    }

    #[DataProvider('terminalRemoteStatuses')]
    public function test_terminal_remote_request_allows_a_new_order(string $status): void
    {
        [, $invoice] = $this->ownerAndInvoice(3_000_000);
        $request = PayOSPaymentRequest::create([
            'invoice_id' => $invoice->id,
            'order_code' => 9_000_000_112,
            'payment_link_id' => 'payos-link-terminal',
            'amount' => 3_000_000,
            'status' => 'RECONCILIATION_REQUIRED',
        ]);
        $service = $this->reconciliationService();
        $service->shouldReceive('fetchPaymentLink')->once()->andReturn($this->remoteLink($request, PaymentLinkStatus::from($status)));
        $service->shouldReceive('createPaymentLink')->once()->andReturn($this->createdLink(9_000_000_002, 3_000_000));

        $result = $service->createOrReuse($invoice);

        $this->assertNotSame($request->id, $result->id);
        $this->assertSame($status, $request->fresh()->status);
        $this->assertDatabaseCount('payos_payment_requests', 2);
    }

    public static function terminalRemoteStatuses(): array
    {
        return [
            'cancelled' => [PaymentLinkStatus::CANCELLED->value],
            'expired' => [PaymentLinkStatus::EXPIRED->value],
        ];
    }

    public function test_not_found_remote_request_allows_a_new_order(): void
    {
        [, $invoice] = $this->ownerAndInvoice(3_000_000);
        $request = PayOSPaymentRequest::create([
            'invoice_id' => $invoice->id,
            'order_code' => 9_000_000_113,
            'amount' => 3_000_000,
            'status' => 'CREATION_FAILED',
        ]);
        $service = $this->reconciliationService();
        $service->shouldReceive('fetchPaymentLink')->once()->andThrow(new NotFoundException(404, ['code' => '404'], 'Not found', []));
        $service->shouldReceive('createPaymentLink')->once()->andReturn($this->createdLink(9_000_000_002, 3_000_000));

        $service->createOrReuse($invoice);

        $this->assertSame('NOT_FOUND', $request->fresh()->status);
        $this->assertDatabaseCount('payos_payment_requests', 2);
    }

    public function test_timeout_during_reconciliation_does_not_create_another_order(): void
    {
        [, $invoice] = $this->ownerAndInvoice(3_000_000);
        $request = PayOSPaymentRequest::create([
            'invoice_id' => $invoice->id,
            'order_code' => 9_000_000_114,
            'amount' => 3_000_000,
            'status' => 'RECONCILIATION_REQUIRED',
        ]);
        $service = $this->reconciliationService();
        $service->shouldReceive('fetchPaymentLink')->once()->andThrow(new \RuntimeException('Timed out'));
        $service->shouldReceive('createPaymentLink')->never();

        $this->expectException(PayOSReconciliationException::class);
        $this->expectExceptionMessage('Chưa thể xác minh yêu cầu thanh toán payOS hiện tại. Vui lòng thử lại sau.');
        $service->createOrReuse($invoice);

        $this->assertSame('RECONCILIATION_REQUIRED', $request->fresh()->status);
        $this->assertDatabaseCount('payos_payment_requests', 1);
    }

    public function test_pending_remote_request_with_an_old_amount_is_cancelled_before_a_replacement_is_created(): void
    {
        [, $invoice] = $this->ownerAndInvoice(2_000_000);
        $request = PayOSPaymentRequest::create([
            'invoice_id' => $invoice->id,
            'order_code' => 9_000_000_115,
            'payment_link_id' => 'payos-link-stale',
            'amount' => 3_000_000,
            'status' => 'RECONCILIATION_REQUIRED',
        ]);
        $service = $this->reconciliationService();
        $service->shouldReceive('fetchPaymentLink')->once()->andReturn($this->remoteLink($request, PaymentLinkStatus::PENDING));
        $service->shouldReceive('cancelPaymentLink')->once()->andReturn($this->remoteLink($request, PaymentLinkStatus::CANCELLED));
        $service->shouldReceive('createPaymentLink')->once()->andReturn($this->createdLink(9_000_000_002, 2_000_000));

        $result = $service->createOrReuse($invoice);

        $this->assertNotSame($request->id, $result->id);
        $this->assertSame('CANCELLED', $request->fresh()->status);
        $this->assertSame('2000000.00', $result->amount);
    }

    public function test_another_landlord_cannot_create_a_payos_request_for_an_invoice_they_do_not_own(): void
    {
        [, $invoice] = $this->ownerAndInvoice();
        $other = $this->owner();

        $this->withToken($other->createToken('test')->plainTextToken)
            ->postJson("/api/invoices/{$invoice->id}/payos")
            ->assertNotFound();
    }

    public function test_paid_invoice_cannot_create_a_payos_request(): void
    {
        [$user, $invoice] = $this->ownerAndInvoice(100_000, 100_000, 'PAID');

        $this->withToken($user->createToken('test')->plainTextToken)
            ->postJson("/api/invoices/{$invoice->id}/payos")
            ->assertUnprocessable()
            ->assertJsonPath('success', false);
    }

    public function test_reuses_the_existing_pending_request_when_remaining_amount_is_unchanged(): void
    {
        [, $invoice] = $this->ownerAndInvoice(3_000_000);
        $request = $this->paymentRequest($invoice, 3_000_000);

        $result = app(PayOSService::class)->createOrReuse($invoice);

        $this->assertSame($request->id, $result->id);
        $this->assertDatabaseCount('payos_payment_requests', 1);
    }

    public function test_invoice_detail_returns_the_current_usable_payos_request(): void
    {
        [$user, $invoice] = $this->ownerAndInvoice(3_000_000);
        $request = $this->paymentRequest($invoice, 3_000_000, ['description' => 'NGUYEN VAN AN CK']);

        $this->withToken($user->createToken('test')->plainTextToken)
            ->getJson("/api/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('data.payos_payment_request.id', $request->id)
            ->assertJsonPath('data.payos_payment_request.order_code', $request->order_code)
            ->assertJsonPath('data.payos_payment_request.description', 'NGUYEN VAN AN CK')
            ->assertJsonPath('data.payos_payment_request.qr_code', '000201010212');
    }

    public function test_partial_cash_payment_marks_an_outdated_payos_request_as_stale(): void
    {
        [$user, $invoice] = $this->ownerAndInvoice(3_000_000);
        $request = $this->paymentRequest($invoice, 3_000_000);
        $service = $this->reconciliationService();
        $service->shouldReceive('cancelPaymentLink')->once()->andThrow(new \RuntimeException('Simulated offline cancellation'));
        $this->app->instance(PayOSService::class, $service);

        $this->withToken($user->createToken('test')->plainTextToken)
            ->postJson("/api/invoices/{$invoice->id}/payments", [
                'amount' => 1_000_000,
                'payment_method' => 'CASH',
                'paid_at' => '2026-09-29 10:00:00',
            ])->assertCreated();

        $this->assertSame('STALE', $request->fresh()->status);
    }

    public function test_verified_webhook_creates_one_payos_payment_and_recalculates_invoice(): void
    {
        [, $invoice] = $this->ownerAndInvoice(3_000_000);
        $request = $this->paymentRequest($invoice, 3_000_000);
        $data = $this->webhookData($request, 3_000_000);
        $service = Mockery::mock(OfflinePayOSService::class)->makePartial();
        $service->shouldReceive('verifyWebhook')->twice()->andReturn($data);
        $this->app->instance(PayOSService::class, $service);

        $this->postJson('/api/webhooks/payos', ['code' => '00'])->assertOk()->assertJsonPath('success', true);
        $this->postJson('/api/webhooks/payos', ['code' => '00'])->assertOk()->assertJsonPath('success', true);

        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('payments', [
            'invoice_id' => $invoice->id,
            'amount' => 3_000_000,
            'payment_method' => 'PAYOS',
            'payment_source' => 'PAYOS_WEBHOOK',
            'external_reference' => 'PAYOS-REFERENCE-1',
        ]);
        $this->assertSame('PAID', $invoice->fresh()->status);
        $this->assertSame('3000000.00', $invoice->fresh()->paid_amount);
        $this->assertSame('PAID', $request->fresh()->status);
    }

    public function test_invalid_payos_webhook_does_not_create_a_payment(): void
    {
        config(['services.payos.global_fallback_landlord_id' => 1]);
        $service = Mockery::mock(PayOSService::class);
        $service->shouldReceive('verifyWebhook')->once()->andThrow(new WebhookException('Invalid signature'));
        $this->app->instance(PayOSService::class, $service);

        $this->postJson('/api/webhooks/payos', ['code' => 'bad'])
            ->assertStatus(400)
            ->assertJsonPath('success', false);

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_unknown_order_code_is_acknowledged_without_creating_a_payment(): void
    {
        config(['services.payos.global_fallback_landlord_id' => 1]);
        $data = new WebhookData(9_999_999_999, 100_000, 'Invoice', '123', 'UNKNOWN', '2026-09-29T10:00:00+07:00', 'VND', 'link', '00', 'success');
        $service = Mockery::mock(OfflinePayOSService::class)->makePartial();
        $service->shouldReceive('verifyWebhook')->once()->andReturn($data);
        $this->app->instance(PayOSService::class, $service);

        $this->postJson('/api/webhooks/payos', ['code' => '00'])->assertOk();

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_manual_cash_payment_flow_still_works(): void
    {
        [$user, $invoice] = $this->ownerAndInvoice(500_000);

        $this->withToken($user->createToken('test')->plainTextToken)
            ->postJson("/api/invoices/{$invoice->id}/payments", [
                'amount' => 500_000,
                'payment_method' => 'CASH',
                'paid_at' => '2026-09-29 10:00:00',
            ])
            ->assertCreated()
            ->assertJsonPath('data', null);

        $this->assertDatabaseHas('payments', ['invoice_id' => $invoice->id, 'payment_method' => 'CASH', 'payment_source' => 'MANUAL']);
    }

    public function test_payos_payment_cannot_be_edited_or_deleted_manually(): void
    {
        [$user, $invoice] = $this->ownerAndInvoice(100_000, 100_000, 'PAID');
        $payment = Payment::create([
            'invoice_id' => $invoice->id,
            'amount' => 100_000,
            'payment_method' => 'PAYOS',
            'payment_source' => 'PAYOS_WEBHOOK',
            'external_reference' => 'PAYOS-LOCKED',
            'paid_at' => now(),
        ]);
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)->putJson("/api/payments/{$payment->id}", [
            'amount' => 1,
            'payment_method' => 'CASH',
            'paid_at' => '2026-09-29 10:00:00',
        ])->assertUnprocessable();
        $this->withToken($token)->deleteJson("/api/payments/{$payment->id}")->assertUnprocessable();
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'payment_method' => 'PAYOS']);
    }

    private function owner(): User
    {
        $user = User::factory()->create();
        Landlord::create(['user_id' => $user->id, 'full_name' => $user->name, 'phone' => '0900000000']);

        return $user;
    }

    private function ownerAndInvoice(int $total = 1_000_000, int $paid = 0, string $status = 'UNPAID'): array
    {
        $user = $this->owner();
        // Legacy fixtures exercise the deliberately opt-in single-landlord migration path.
        config(['services.payos.global_fallback_landlord_id' => $user->landlord->id,
            'services.payos.client_id' => 'test-client', 'services.payos.api_key' => 'test-api', 'services.payos.checksum_key' => 'test-checksum']);
        $boardingHouse = BoardingHouse::create(['landlord_id' => $user->landlord->id, 'name' => 'House', 'address' => 'Address']);
        $room = Room::create(['boarding_house_id' => $boardingHouse->id, 'room_code' => 'P'.Room::query()->count(), 'monthly_rent' => 1, 'status' => 'AVAILABLE']);
        $invoice = Invoice::create([
            'room_id' => $room->id,
            'invoice_code' => 'INV-'.Invoice::query()->count(),
            'billing_period' => '2026-09-01',
            'subtotal' => $total,
            'discount_amount' => 0,
            'total_amount' => $total,
            'paid_amount' => $paid,
            'status' => $status,
        ]);

        return [$user, $invoice];
    }

    private function ownerAndInvoiceWithTenant(string $tenantName): array
    {
        [$user, $invoice] = $this->ownerAndInvoice();
        $tenant = Tenant::create([
            'landlord_id' => $user->landlord->id,
            'full_name' => $tenantName,
        ]);
        $contract = Contract::create([
            'room_id' => $invoice->room_id,
            'tenant_id' => $tenant->id,
            'contract_code' => 'PAYOS-CONTRACT-'.(Contract::query()->count() + 1),
            'start_date' => '2026-09-01',
            'end_date' => '2027-08-31',
            'monthly_rent' => 1_000_000,
            'deposit_amount' => 0,
            'status' => 'ACTIVE',
        ]);
        $invoice->update(['contract_id' => $contract->id]);

        return [$user, $invoice->fresh()];
    }

    private function paymentRequest(Invoice $invoice, int $amount, array $attributes = []): PayOSPaymentRequest
    {
        return PayOSPaymentRequest::create([
            'invoice_id' => $invoice->id,
            'order_code' => 9_000_000_000 + PayOSPaymentRequest::query()->count() + 1,
            'payment_link_id' => 'payos-link-'.PayOSPaymentRequest::query()->count(),
            'checkout_url' => 'https://pay.example/checkout',
            'qr_code' => '000201010212',
            'amount' => $amount,
            'status' => 'PENDING',
            ...$attributes,
        ]);
    }

    private function webhookData(PayOSPaymentRequest $request, int $amount): WebhookData
    {
        return new WebhookData($request->order_code, $amount, 'Invoice', '123', 'PAYOS-REFERENCE-1', '2026-09-29T10:00:00+07:00', 'VND', $request->payment_link_id, '00', 'success');
    }

    private function reconciliationService(): PayOSService
    {
        return Mockery::mock(OfflinePayOSService::class)
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
    }

    private function remoteLink(PayOSPaymentRequest $request, PaymentLinkStatus $status, ?int $amount = null): PaymentLink
    {
        return new PaymentLink(
            $request->payment_link_id ?: 'payos-link-'.$request->id,
            $request->order_code,
            $amount ?? (int) $request->amount,
            0,
            $amount ?? (int) $request->amount,
            $status,
            '2026-09-29T10:00:00+07:00',
            [],
        );
    }

    private function createdLink(int $orderCode, int $amount): CreatePaymentLinkResponse
    {
        return new CreatePaymentLinkResponse(
            '970422',
            '123456789',
            'Test account',
            $amount,
            'Invoice',
            $orderCode,
            'VND',
            'new-pay-link',
            PaymentLinkStatus::PENDING,
            'https://pay.example/new-checkout',
            '000201010212',
        );
    }
}
