<?php

namespace App\Support;

use App\Models\SiteSetting;

/** Working hours and pay rates. The owner changes them in the settings. */
class WorkRules
{
    public const DEFAULTS = [
        'work_start' => '07:30', 'work_end' => '16:30', 'break_start' => '12:00', 'break_minutes' => 60,
        'ot_rate' => 1.5, 'holiday_rate' => 2, 'holiday_ot_rate' => 3,
    ];

    /** The lowest multipliers that need no warning. */
    public const MINIMUM_RATES = ['ot_rate' => 1.5, 'holiday_rate' => 2, 'holiday_ot_rate' => 3];

    public readonly int $start;
    public readonly int $end;
    public readonly int $breakStart;
    public readonly int $breakEnd;
    /** Multipliers in hundredths, so that money is counted in whole numbers. */
    public readonly array $rates;

    public function __construct()
    {
        $v = SiteSetting::whereIn('key', array_keys(self::DEFAULTS))->pluck('value', 'key')->all() + self::DEFAULTS;
        $this->start = self::minutes($v['work_start']);
        $this->end = self::minutes($v['work_end']);
        $this->breakStart = self::minutes($v['break_start']);
        $this->breakEnd = $this->breakStart + (int) $v['break_minutes'];
        $this->rates = ['regular' => 100, 'overtime' => self::hundredths($v['ot_rate']), 'holiday' => self::hundredths($v['holiday_rate']), 'holiday_overtime' => self::hundredths($v['holiday_ot_rate'])];
    }

    public static function minutes(string $time): int
    {
        [$h, $m] = explode(':', $time);

        return (int) $h * 60 + (int) $m;
    }

    private static function hundredths($rate): int
    {
        return (int) round((float) $rate * 100);
    }

    public static function validation(): array
    {
        return [
            'work_start' => 'sometimes|required|date_format:H:i',
            'work_end' => 'sometimes|required|date_format:H:i|after:work_start',
            'break_start' => 'sometimes|required|date_format:H:i',
            'break_minutes' => 'sometimes|required|integer|min:0|max:240',
            'ot_rate' => 'sometimes|required|numeric|min:1|max:10',
            'holiday_rate' => 'sometimes|required|numeric|min:1|max:10',
            'holiday_ot_rate' => 'sometimes|required|numeric|min:1|max:10',
        ];
    }

    public static function warning(array $values): ?string
    {
        $names = ['ot_rate' => 'OT', 'holiday_rate' => 'วันหยุด', 'holiday_ot_rate' => 'OT วันหยุด'];
        $low = collect(self::MINIMUM_RATES)->filter(fn ($min, $key) => isset($values[$key]) && (float) $values[$key] < $min)
            ->map(fn ($min, $key) => "{$names[$key]} ต่ำกว่า $min เท่า");

        return $low->isEmpty() ? null : 'บันทึกแล้ว แต่อัตราต่ำกว่าค่าขั้นต่ำที่แนะนำ: '.$low->implode(' · ').' กรุณาตรวจกับกฎหมายแรงงานก่อนใช้จ่ายจริง';
    }
}
