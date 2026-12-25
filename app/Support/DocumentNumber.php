<?php

namespace App\Support;

use App\Models\{Quotation, WorkOrder};
use Illuminate\Support\Facades\DB;

/** Document numbers that are never given twice, not even after a deletion. */
class DocumentNumber
{
    public static function request(): string
    {
        return 'SJQ-'.now()->format('Ymd').'-'.self::next('SJQ', fn () => Quotation::pluck('quotation_no'));
    }

    public static function workOrder(): string
    {
        return 'SJW-'.now()->format('Ymd').'-'.self::next('SJW', fn () => WorkOrder::pluck('work_order_no'));
    }

    public static function quote(): string
    {
        $series = 'QT-'.now()->format('ym');

        return $series.'-'.self::next($series);
    }

    /** One statement adds to the counter, so two people at the same moment get two numbers. */
    private static function next(string $series, ?callable $existing = null): string
    {
        return DB::transaction(function () use ($series, $existing) {
            $counter = DB::table('document_counters')->where('name', $series);
            // Documents made before the counters: go on after the highest of them.
            $before = $existing && ! $counter->exists() ? $existing()->map(fn ($no) => (int) substr(strrchr($no, '-') ?: '', 1))->max() : 0;
            DB::table('document_counters')->upsert([['name' => $series, 'last_number' => (int) $before + 1]], ['name'], ['last_number' => DB::raw('last_number + 1')]);

            return str_pad((string) $counter->value('last_number'), 4, '0', STR_PAD_LEFT);
        });
    }
}
