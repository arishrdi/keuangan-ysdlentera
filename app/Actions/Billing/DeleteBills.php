<?php

namespace App\Actions\Billing;

use App\Models\ActivityLog;
use App\Models\Bill;
use Illuminate\Support\Facades\DB;

/**
 * Permanently delete one or more bills. Bills with any payment history, even a rejected payment, are skipped.
 */
class DeleteBills
{
    /**
     * @param  array<int, int>  $billIds
     * @return int The number of bills deleted.
     */
    public function handle(array $billIds): int
    {
        return DB::transaction(function () use ($billIds): int {
            // Lock first, then look for payments, so a payment submitted at the same moment is not missed.
            Bill::query()->whereKey($billIds)->orderBy('id')->lockForUpdate()->pluck('id');

            $bills = Bill::query()->with('student')->whereKey($billIds)->neverPaid()->orderBy('id')->get();

            if ($bills->isEmpty()) {
                return 0;
            }

            Bill::query()->whereKey($bills->modelKeys())->delete();

            $description = $bills->count() === 1
                ? 'Menghapus permanen tagihan '.$bills->first()->description.' ('.$bills->first()->student->name.')'
                : 'Menghapus permanen '.$bills->count().' tagihan';

            ActivityLog::record('bill.deleted', $description, null, [
                'bills' => $bills->map(fn (Bill $bill): array => [
                    'id' => $bill->id,
                    'student' => $bill->student->name,
                    'description' => $bill->description,
                    'amount' => $bill->amount,
                    'status' => $bill->status->value,
                ])->all(),
            ]);

            return $bills->count();
        });
    }
}
