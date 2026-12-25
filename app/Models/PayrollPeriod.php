<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class PayrollPeriod extends Model
{
    protected $fillable = ['name','start_date','end_date','status','paid_at','note'];
    protected $casts = ['start_date'=>'date','end_date'=>'date','paid_at'=>'datetime'];
    /** Bootstrap colour and the words people see. */
    public const STATUSES = ['draft'=>['secondary','ร่าง'],'confirmed'=>['primary','ยืนยันแล้ว รอจ่าย'],'paid'=>['success','จ่ายแล้ว']];
    public function adjustments(){ return $this->hasMany(PayrollAdjustment::class); }
    public function items(){ return $this->hasMany(PayrollItem::class); }
}
