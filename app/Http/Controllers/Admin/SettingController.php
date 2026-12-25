<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\SiteSetting;
use App\Support\{AuditTrail,Quote,WorkRules};
use Illuminate\Support\Facades\DB;

class SettingController extends Controller
{
    public function edit()
    {
        return view('admin.settings.edit', ['settings'=>SiteSetting::pluck('value','key')]);
    }

    public function update(Request $r)
    {
        $r->validate(WorkRules::validation() + Quote::validation($r->boolean('vat_registered')), ['quote_valid_days.*'=>'กรอกจำนวนวัน 1–365','quote_deposit_percent.*'=>'กรอกมัดจำ 0–100%','vat_rate.*'=>'กรอกอัตรา VAT 0.01–30%','tax_id.*'=>'เปิด VAT ต้องกรอกเลขประจำตัวผู้เสียภาษี 13 หลัก ในแท็บข้อมูลบริษัท','work_end.after'=>'เวลาเลิกงานต้องหลังเวลาเริ่มงาน','*.date_format'=>'กรอกเวลาเป็น ชม.:นาที','break_minutes.*'=>'กรอกนาทีพัก 0–240','ot_rate.*'=>'กรอกตัวเลข 1–10 เท่า','holiday_rate.*'=>'กรอกตัวเลข 1–10 เท่า','holiday_ot_rate.*'=>'กรอกตัวเลข 1–10 เท่า','*.required'=>'กรอกช่องนี้']);
        $data = $r->except(['_token','_method','logo','favicon','logo_nav_th','logo_nav_en','logo_footer_th','logo_footer_en','logo_light','logo_dark','hero_image','og_image']);
        foreach(['contact_phones','social_links'] as $jsonKey){
            if(isset($data[$jsonKey]) && is_array($data[$jsonKey])){
                $rows=[];
                foreach($data[$jsonKey] as $row){
                    $row=array_filter((array)$row, fn($v)=>$v!==null && trim((string)$v)!=='');
                    if($row){ $rows[]=$row; }
                }
                $data[$jsonKey]=json_encode($rows, JSON_UNESCAPED_UNICODE);
            }
        }
        foreach([
            'logo'=>'logo_path',
            'logo_nav_th'=>'logo_nav_th_path',
            'logo_nav_en'=>'logo_nav_en_path',
            'logo_footer_th'=>'logo_footer_th_path',
            'logo_footer_en'=>'logo_footer_en_path',
            'logo_light'=>'logo_light_path',
            'logo_dark'=>'logo_dark_path',
            'hero_image'=>'hero_image_path',
            'og_image'=>'og_image_path',
            'favicon'=>'favicon_path',
        ] as $field=>$key){
            if($r->hasFile($field)){
                $data[$key]=$r->file($field)->store('site','public');
            }
        }
        $rules = array_intersect_key($data, WorkRules::DEFAULTS);
        $old = SiteSetting::whereIn('key', array_keys($rules))->pluck('value','key')->all();
        $quote = array_intersect_key($data, Quote::DEFAULTS);
        $oldQuote = SiteSetting::whereIn('key', array_keys($quote))->pluck('value','key')->all();
        DB::transaction(function () use ($data) { foreach($data as $k=>$v){ SiteSetting::put($k, is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v); } });
        if(array_filter($rules, fn($v,$k)=>(string)$v !== (string)($old[$k] ?? WorkRules::DEFAULTS[$k]), ARRAY_FILTER_USE_BOTH)) AuditTrail::log('update','work_rules',null,$old,$rules,'แก้เวลางานและอัตราค่าแรง');
        if(array_filter($quote, fn($v,$k)=>(string)$v !== (string)($oldQuote[$k] ?? Quote::DEFAULTS[$k]), ARRAY_FILTER_USE_BOTH)) AuditTrail::log('update','quote_settings',null,$oldQuote,$quote,'แก้ค่าเริ่มต้นใบเสนอราคาและ VAT');
        return back()->with(['success'=>'บันทึกตั้งค่าเว็บไซต์แล้ว'] + array_filter(['warning'=>WorkRules::warning($rules)]));
    }
}
