<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class SequenceService
{
    /**
     * Next value for a named sequence. MUST be called inside a DB transaction —
     * the row lock is what serializes concurrent number generation.
     */
    public static function next(string $key): int
    {
        // Ensure the row exists; concurrent inserts collapse via the PK.
        DB::table('sequences')->insertOrIgnore(['key' => $key, 'value' => 0]);

        $row = DB::table('sequences')->where('key', $key)->lockForUpdate()->first();
        $value = (int) $row->value + 1;
        DB::table('sequences')->where('key', $key)->update(['value' => $value]);

        return $value;
    }
}
