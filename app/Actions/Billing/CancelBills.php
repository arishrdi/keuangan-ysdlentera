<?php

namespace App\Actions\Billing;

use App\Enums\BillStatus;
use App\Models\ActivityLog;
use App\Models\Bill;
use Illuminate\Support\Facades\DB;

/**
 * Cancel many bills at once. Bills that already have payments or are already cancelled are skipped.
 */
class CancelBills
{
    /**
     * @param  array<int, int>  $billIds
     * @return int The number of bills cancelled.
     */
    public function handle(array $billIds, string $reason): int
    {
        return DB::transaction(function () use ($billIds, $reason): int {
            // Lock first, then look for payments, so a payment submitted at the same moment is not missed.
            Bill::query()->whereKey($billIds)->orderBy('id')->lockForUpdate()->pluck('id');

            $cancellableIds = Bill::query()->whereKey($billIds)->withoutPayments()->orderBy('id')->pluck('id')->all();

            if ($cancellableIds === []) {
                return 0;
            }

            Bill::query()->whereKey($cancellableIds)->update([
                'status' => BillStatus::Cancelled,
                'cancellation_reason' => $reason,
                'cancelled_at' => now(),
            ]);

            ActivityLog::record('bill.bulk_cancelled', 'Membatalkan '.count($cancellableIds).' tagihan sekaligus', null, [
                'reason' => $reason,
                'bill_ids' => $cancellableIds,
            ]);

            return count($cancellableIds);
        });
    }
}
