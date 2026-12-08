<?php

use App\Models\Room;
use App\Services\BillingV2Evidence;
use App\Services\MonthlyDraftRecalculation;
use App\Services\MonthlyInvoiceBilling;
use App\Services\UtilityPeriodBilling;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/BillingV2MysqlBootstrap.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.default') !== 'mysql' || config('database.connections.mysql.database') !== 'beehouse_billing_v2_test'
    || config('database.connections.mysql.host') !== '127.0.0.1' || ! in_array((string) config('database.connections.mysql.port'), ['13368', '13369'], true)) {
    throw new RuntimeException('Effective database is not isolated.');
}
$directory = realpath($argv[2] ?? '');
$prefix = str_replace('\\', '/', dirname(__DIR__, 3).'/tmp/billing-v2-mysql/');
if (! $directory || ! str_starts_with(str_replace('\\', '/', $directory).'/', $prefix)) {
    throw new RuntimeException('Invalid barrier path.');
}
$worker = $argv[3];
file_put_contents($directory.'/ready-'.$worker, 'ready');
$deadline = microtime(true) + 15;
while (! is_file($directory.'/go')) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Timed out waiting for concurrency barrier.');
    }
    usleep(10000);
}
file_put_contents($directory.'/attempting-'.$worker, 'attempting');
$room = Room::findOrFail((int) $argv[1]);
if (($argv[4] ?? '') === 'deposit-v2') {
    $input = json_decode(base64_decode($argv[6], true), true, flags: JSON_THROW_ON_ERROR);
    $request = Request::create('/api/billing-v2/contracts/'.$input['contract_id'].'/deposit-settlement', 'POST', [], [], [], [
        'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$argv[7],
    ], json_encode($input['payload'], JSON_THROW_ON_ERROR));
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    $data = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    echo json_encode(['connection_id' => DB::selectOne('SELECT CONNECTION_ID() AS id')->id,
        'status' => $response->getStatusCode(), 'replayed' => $data['data']['replayed'] ?? null,
        'settled_amount' => $input['payload']['refund_amount'] + $input['payload']['retained_amount'],
        'errors' => $data['errors'] ?? null], JSON_THROW_ON_ERROR);
    exit(0);
} elseif (in_array($argv[4] ?? '', ['refund', 'refund-retry'], true)) {
    $contract = $room->contracts()->firstOrFail();
    try {
        $id = $app->make(BillingV2Evidence::class)->deposit($contract, [
            'event' => 'REFUNDED', 'amount' => 800, 'refund_paid_confirmed' => true,
            'occurred_at' => '2026-10-02 08:00:00',
            'request_key' => $argv[4] === 'refund-retry' ? 'shared-refund' : 'refund-'.$worker,
        ], $room->boardingHouse->landlord->user_id);
        $refund = ['id' => $id, 'blocked' => false];
    } catch (ValidationException $error) {
        $refund = ['id' => null, 'blocked' => true];
    }
    echo json_encode($refund + ['connection_id' => DB::selectOne('SELECT CONNECTION_ID() AS id')->id]);
    exit(0);
} elseif (($argv[4] ?? '') === 'recalculate') {
    $confirmed = $app->make(MonthlyDraftRecalculation::class)->confirm($room, $argv[5], 'Synthetic concurrent correction', $room->boardingHouse->landlord->user_id);
    $result = ['invoices' => $room->invoices()->get()->all()];
} elseif (($argv[4] ?? '') === 'monthly') {
    $result = $app->make(MonthlyInvoiceBilling::class)->generate($room->boardingHouse, '2026-10-01', '2026-10-01 00:00:00', '2026-11-01 00:00:00', [], $room->boardingHouse->landlord->user_id)[0];
    if (! in_array($result['status'], ['CREATED', 'EXISTING'], true)) {
        throw new RuntimeException(json_encode($result, JSON_THROW_ON_ERROR));
    }
} else {
    $result = $app->make(UtilityPeriodBilling::class)->generate($room, '2026-10-01', '2026-10-01 00:00:00', '2026-11-01 00:00:00', $room->boardingHouse->landlord->user_id);
}
echo json_encode(['connection_id' => DB::selectOne('SELECT CONNECTION_ID() AS id')->id,
    'invoice_ids' => array_map(fn ($invoice) => $invoice->id, $result['invoices']), 'replayed' => $confirmed['replayed'] ?? null], JSON_THROW_ON_ERROR);
