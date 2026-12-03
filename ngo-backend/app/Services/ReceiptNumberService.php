<?php

namespace App\Services;

use Carbon\Carbon;

class ReceiptNumberService
{
    public static function generate(?Carbon $date = null): string
    {
        $targetDate = $date ?? Carbon::now('Asia/Dhaka');
        $datePrefix = $targetDate->format('Ymd');
        $prefix = "COL-{$datePrefix}-";

        // Per-day sequence; race-safe via row lock in SequenceService
        $nextSequence = SequenceService::next("receipt-{$datePrefix}");

        return $prefix . str_pad((string) $nextSequence, 5, '0', STR_PAD_LEFT);
    }
}
