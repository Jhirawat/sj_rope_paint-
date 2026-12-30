<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class WorkOrder extends Model {
    protected $fillable=['work_order_no','quotation_id','quote_document_id','customer_id','service_id','work_team_id','customer_name','phone','line_id','email','address','map_link','latitude','longitude','job_type','floors','details','income_amount','labor_cost','team_leader','team_members','scheduled_survey_at','start_at','finish_at','accepted_at','status','admin_note','customer_signature_path','foreman_signature_path','inspector_signature_path','last_checkin_at','last_checkin_latitude','last_checkin_longitude'];
    protected $casts=['scheduled_survey_at'=>'datetime','start_at'=>'date','finish_at'=>'date','accepted_at'=>'datetime','last_checkin_at'=>'datetime'];
    public function segments(){ return $this->hasMany(WorkSegment::class); }

    /** What money or pay is traced through this job, in Thai. Empty when the job may be deleted. */
    public function moneyRecords(): array
    {
        $time = $this->segments()->exists() || $this->hasMany(AttendanceRecord::class)->exists() || $this->hasMany(DailyWorkSummary::class)->exists();

        return array_keys(array_filter(['รายการค่าใช้จ่าย' => $this->expenses()->exists(), 'เวลาทำงานของช่าง' => $time]));
    }

    /** Jobs this worker may clock in on. */
    public function scopeOpenFor($query, Employee $employee)
    {
        return $query->whereNotIn('status', ['completed', 'cancelled'])->assignedTo($employee);
    }

    /** The same rule guards both staff pages and clock submissions. A nickname is a name, not a substring or wildcard. */
    public function scopeAssignedTo($query, Employee $employee)
    {
        $teams = $employee->teams()->select('work_teams.id')->getQuery();
        $nickname = trim((string) $employee->nickname);
        if ($nickname !== '' && Employee::where('nickname', $nickname)->whereKeyNot($employee->id)->exists()) {
            $nickname = ''; // A shared name is not proof of assignment. Use the team only.
        }
        $roster = [];
        if ($nickname !== '') {
            // Match a whole name in the legacy text list; never interpret a nickname as a LIKE pattern.
            $roster = (clone $query)->whereNotNull('team_members')->pluck('team_members', 'id')
                ->filter(fn ($names) => in_array($nickname, preg_split('/[\\s,;、]+/u', $names), true))->keys();
        }

        return $query->where(function ($q) use ($teams, $nickname, $roster) {
            $q->whereIn('work_team_id', $teams);
            if ($nickname !== '') {
                $q->orWhere('team_leader', $nickname)->orWhereIn('id', $roster);
            }
        });
    }

    public function quotation(){ return $this->belongsTo(Quotation::class); }
    public function quote(){ return $this->belongsTo(QuoteDocument::class,'quote_document_id'); }
    public function customer(){ return $this->belongsTo(Customer::class); }
    public function service(){ return $this->belongsTo(Service::class); }
    public function workTeam(){ return $this->belongsTo(WorkTeam::class); }
    /** Takes the labour from Payroll::profits(), because labor_cost is only what was typed before clock times existed. */
    public function profitAmount(float $labour, float $expenses): float { return round((float)$this->income_amount - $labour - $expenses, 2); }
    public function expenses(){ return $this->hasMany(WorkOrderExpense::class)->orderBy('spent_on')->orderBy('id'); }
    public function images(){ return $this->hasMany(WorkOrderImage::class)->orderBy('sort_order'); }
    public function statusLogs(){ return $this->hasMany(WorkOrderStatusLog::class)->latest(); }
    public function checkins(){ return $this->hasMany(WorkOrderCheckin::class)->latest(); }
    public function mapUrl(): string { if($this->map_link) return $this->map_link; if($this->latitude && $this->longitude) return 'https://www.google.com/maps?q='.$this->latitude.','.$this->longitude; return '#'; }
    public function lineUrl(): ?string { if(!$this->line_id) return null; $line=ltrim(trim($this->line_id),'@'); return 'https://line.me/ti/p/~'.$line; }
    public function statusText(): string { return ['pending_survey'=>'รอสำรวจหน้างาน','surveyed'=>'สำรวจแล้ว','waiting_start'=>'รอเริ่มงาน','working'=>'กำลังดำเนินการ','inspection'=>'รอตรวจรับ','completed'=>'เสร็จสิ้น','cancelled'=>'ยกเลิก'][$this->status] ?? $this->status; }
}
