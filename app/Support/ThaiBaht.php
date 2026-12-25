<?php

namespace App\Support;

class ThaiBaht
{
    private const DIGITS = ['', 'หนึ่ง', 'สอง', 'สาม', 'สี่', 'ห้า', 'หก', 'เจ็ด', 'แปด', 'เก้า'];
    private const PLACES = ['', 'สิบ', 'ร้อย', 'พัน', 'หมื่น', 'แสน'];

    /** "หนึ่งร้อยบาทถ้วน" for 10000 satang. */
    public static function words(int $satang): string
    {
        $part = $satang % 100;

        return (self::number(intdiv($satang, 100)) ?: 'ศูนย์').'บาท'.($part ? self::number($part).'สตางค์' : 'ถ้วน');
    }

    private static function number(int $n): string
    {
        if ($n >= 1000000) return self::number(intdiv($n, 1000000)).'ล้าน'.self::number($n % 1000000);
        $digits = str_split((string) $n);
        $words = '';
        foreach ($digits as $i => $d) {
            $place = count($digits) - 1 - $i;
            $words .= match (true) {
                $d === '0' => '',
                $place === 1 && $d === '1' => 'สิบ',
                $place === 1 && $d === '2' => 'ยี่สิบ',
                $place === 0 && $d === '1' && $n > 1 => 'เอ็ด',
                default => self::DIGITS[(int) $d].self::PLACES[$place],
            };
        }

        return $words;
    }
}
