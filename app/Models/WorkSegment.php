<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One spell of work. A day has several when rain or the site stops the job. */
class WorkSegment extends Model
{
    protected $fillable = ['employee_id', 'work_order_id', 'work_date', 'started_at', 'ended_at', 'start_photo', 'end_photo'];
    public function workOrder(){ return $this->belongsTo(WorkOrder::class); }

    protected $casts = ['work_date' => 'date', 'started_at' => 'datetime', 'ended_at' => 'datetime'];
}
