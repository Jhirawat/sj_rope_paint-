<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class Employee extends Model
{
    protected $fillable = ['user_id','name','nickname','employee_type','position_note','phone','profile_photo','default_pay_rate_id','daily_wage','is_active','employment_status','sort_order','staff_score'];
    protected $casts = ['daily_wage'=>'decimal:2','is_active'=>'boolean'];
    protected static function booted(): void
    {
        static::created(fn (Employee $e) => $e->wages()->create(['amount' => $e->getRawOriginal('daily_wage') ?? $e->getAttributes()['daily_wage'] ?? 360, 'effective_from' => '2000-01-01', 'created_by' => auth()->id()]));
    }
    public function wages(){ return $this->hasMany(EmployeeWage::class)->orderBy('effective_from'); }
    /** The wage on one day. The daily_wage column holds only the wage typed last. */
    public function wageOn($date): string
    {
        $date = \Illuminate\Support\Carbon::parse($date)->toDateString();
        return $this->wages->last(fn ($w) => $w->effective_from->toDateString() <= $date)?->amount ?? $this->attributes['daily_wage'] ?? '0';
    }
    /** Everyone who reads daily_wage gets today's wage. */
    public function getDailyWageAttribute($value) { return $this->exists ? $this->wageOn(today()) : $value; }
    public function setWage(float $amount, string $from): void
    {
        if ((float) $this->wageOn($from) === $amount) return;
        \App\Support\Payroll::assertOpen($from, null, 'wage_from');
        ($this->wages()->whereDate('effective_from', $from)->first() ?? $this->wages()->make(['effective_from' => $from]))->fill(['amount' => $amount, 'created_by' => auth()->id()])->save();
        $this->unsetRelation('wages')->update(['daily_wage' => $amount]);
    }
    /** Workers of today, plus anyone else with something in the period being shown. */
    public function scopeActiveOr($query, iterable $ids) { return $query->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', collect($ids)->unique()->values())); }
    public function user(){ return $this->belongsTo(User::class); }
    public function payRate(){ return $this->belongsTo(PayRate::class,'default_pay_rate_id'); }
    public function attendanceRecords(){ return $this->hasMany(AttendanceRecord::class); }
    public function dailyWorkSummaries(){ return $this->hasMany(DailyWorkSummary::class); }
    public function workSegments(){ return $this->hasMany(WorkSegment::class); }
    public function payrollItems(){ return $this->hasMany(PayrollItem::class); }
    public function advancePayments(){ return $this->hasMany(AdvancePayment::class); }
    public function teams(){ return $this->belongsToMany(WorkTeam::class,'employee_work_team')->withPivot('role_in_team')->withTimestamps(); }
}
