<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A correction of a locked period, paid with a later one. */
class PayrollAdjustment extends Model
{
    protected $fillable = ['payroll_period_id', 'source_period_id', 'employee_id', 'amount', 'reason', 'request_key', 'created_by'];
    protected $casts = ['amount' => 'decimal:2'];
    public function employee() { return $this->belongsTo(Employee::class); }
    public function source() { return $this->belongsTo(PayrollPeriod::class, 'source_period_id'); }
}
