<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Quantity is in hundredths, price and amount are in satang. */
class QuoteLine extends Model
{
    public const UNITS = ['sqm' => 'ตร.ม.', 'm' => 'เมตร', 'point' => 'จุด', 'lump' => 'เหมา'];
    public $timestamps = false;
    protected $fillable = ['position', 'name', 'unit', 'quantity', 'price', 'amount'];
    protected $casts = ['quantity' => 'integer', 'price' => 'integer', 'amount' => 'integer'];
    public function unitName(): string { return self::UNITS[$this->unit] ?? $this->unit; }
}
