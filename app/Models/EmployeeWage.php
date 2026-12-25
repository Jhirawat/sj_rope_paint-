<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmployeeWage extends Model
{
    protected $fillable = ['employee_id', 'amount', 'effective_from', 'created_by'];
    protected $casts = ['amount' => 'decimal:2', 'effective_from' => 'date'];
}
