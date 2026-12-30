<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One thing paid for a job. It is cancelled, never deleted, so the money can always be traced. */
class WorkOrderExpense extends Model
{
    public const KINDS = ['material' => 'วัสดุ', 'other' => 'อื่น ๆ'];

    protected $fillable = ['work_order_id', 'kind', 'detail', 'amount', 'spent_on', 'request_key', 'created_by', 'cancelled_at', 'cancelled_by', 'cancelled_by_name'];
    protected $casts = ['amount' => 'decimal:2', 'spent_on' => 'date:Y-m-d', 'cancelled_at' => 'datetime'];
    protected $hidden = ['request_key'];
    public function workOrder() { return $this->belongsTo(WorkOrder::class); }
    public function scopeActive($query) { return $query->whereNull('cancelled_at'); }
}
