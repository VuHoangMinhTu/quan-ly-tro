<?php

namespace App\Services;

use App\Models\Contract;
use App\Models\Room;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DepositSettlement
{
    public function settle(Contract $contract, array $data, int $actor): array
    {
        return DB::transaction(function () use ($contract, $data, $actor): array {
            Room::query()->lockForUpdate()->findOrFail($contract->room_id);
            $contract = Contract::query()->lockForUpdate()->findOrFail($contract->id);
            $termination = DB::table('contract_terminations')->where('contract_id', $contract->id)->first();
            $this->assert($termination !== null && in_array($contract->status, ['EXPIRED', 'TERMINATED'], true)
                && $contract->room->room_type === 'PRIVATE_ROOM', 'contract', 'Hợp đồng chưa hoàn tất trả phòng.');
            $case = DB::table('contract_settlements')->where('contract_id', $contract->id)->lockForUpdate()->first();
            $this->assert($case !== null, 'settlement', 'Chưa có hồ sơ quyết toán để cập nhật trạng thái cọc.');
            $refund = (int) $data['refund_amount'];
            $retained = (int) $data['retained_amount'];
            $reason = trim($data['decision_reason'] ?? '');
            $this->assert($refund + $retained > 0, 'amount', 'Cần chọn số tiền xử lý.');
            $this->assert($refund === 0 || ($data['refund_paid_confirmed'] ?? false), 'refund_paid_confirmed', 'Chỉ ghi hoàn cọc sau khi đã thực sự hoàn tiền.');
            $this->assert($retained === 0 || mb_strlen($reason) >= 10, 'decision_reason', 'Cần căn cứ giữ cọc ít nhất 10 ký tự.');
            $abandoned = $termination->reason === 'TENANT_ABANDONMENT';
            $this->assert(! $abandoned || $refund === 0, 'refund_amount', 'Khách bỏ ngang không hoàn cọc.');

            $key = $data['request_key'];
            $prefix = 'SETTLE:'.$key.':';
            $existing = DB::table('contract_deposit_entries')->where('contract_id', $contract->id)->where('request_key', 'like', $prefix.'%')->orderBy('id')->get();
            $events = array_filter(['REFUNDED' => $refund, ($abandoned ? 'FORFEITED' : 'RETAINED') => $retained]);
            if ($existing->isNotEmpty()) {
                $this->assert($existing->count() === count($events), 'request_key', 'Khóa yêu cầu đã được dùng cho quyết định khác.');
                foreach ($existing as $entry) {
                    $this->assert(isset($events[$entry->event]) && (int) $entry->amount === $events[$entry->event]
                        && ($entry->event === 'REFUNDED' || $entry->decision_reason === $reason), 'request_key', 'Khóa yêu cầu đã được dùng cho quyết định khác.');
                }

                return ['entry_ids' => $existing->pluck('id')->all(), 'held_amount' => app(BillingV2Evidence::class)->heldDeposit($contract), 'replayed' => true];
            }

            $balance = (int) app(BillingV2Evidence::class)->heldDeposit($contract);
            $this->assert($refund + $retained <= $balance, 'amount', 'Số tiền vượt số dư cọc thực nhận.');
            $this->assert(! $abandoned || $retained === $balance, 'retained_amount', 'Khách bỏ ngang phải giữ toàn bộ số dư cọc thực tế.');
            $ids = [];
            foreach ($events as $event => $amount) {
                $ids[] = DB::table('contract_deposit_entries')->insertGetId([
                    'contract_id' => $contract->id, 'event' => $event, 'amount' => $amount,
                    'occurred_at' => now(), 'request_key' => $prefix.$event,
                    'decision_reason' => $event === 'REFUNDED' ? null : $reason,
                    'recorded_by' => $actor, 'created_at' => now(),
                ]);
            }
            DB::table('contract_settlements')->where('id', $case->id)->update([
                'deposit_status' => $refund + $retained === $balance ? 'SETTLED_BY_OWNER' : 'PENDING_MANUAL_REVIEW', 'updated_at' => now(),
            ]);

            return ['entry_ids' => $ids, 'held_amount' => $balance - $refund - $retained, 'replayed' => false];
        }, 3);
    }

    private function assert(bool $condition, string $field, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
