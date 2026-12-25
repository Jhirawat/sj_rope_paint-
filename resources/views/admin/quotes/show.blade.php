@extends('layouts.admin')
@php
use App\Models\{QuoteDocument, QuoteLine};
use App\Support\Quote;
$isDraft = $quote->status === 'draft';
[$colour, $words] = $quote->state();
$lines = old('lines', $quote->lines->map(fn ($l) => ['name'=>$l->name,'unit'=>$l->unit,'quantity'=>Quote::plain($l->quantity),'price'=>Quote::plain($l->price)])->all());
if (! $lines) $lines = [['name'=>'','unit'=>'sqm','quantity'=>'','price'=>'']];
$rate = $isDraft ? $vatRate : $quote->vat_rate;
@endphp
@section('content')
<style>
.q-cols{display:grid;grid-template-columns:minmax(0,1fr) 320px;gap:20px;align-items:start}.q-side{position:sticky;top:16px}
.q-page .form-control,.q-page .form-select,.q-page .btn{min-height:44px}.q-page .form-control,.q-page .form-select{border-color:#8894A3}.q-page h2{font-size:1.15rem;font-weight:700}
.q-page label,.q-label{font-size:.9rem;margin-bottom:4px}
.q-line{display:grid;grid-template-columns:minmax(0,1fr) 84px 80px 100px 104px 44px;gap:8px;align-items:start;padding:12px 0;border-top:1px solid var(--admin-border)}.q-line label{display:none}
.q-head{border:0;padding:0 0 6px;font-size:.875rem}.num{text-align:right;font-variant-numeric:tabular-nums}
.q-amount{min-height:44px;display:flex;align-items:center;justify-content:flex-end;font-weight:700}.q-line .btn{padding:0;width:44px}
.q-sum{display:flex;justify-content:space-between;gap:16px;padding:6px 0}.q-total{border-top:2px solid currentColor;margin-top:6px;padding-top:12px;font-size:1.25rem;font-weight:700}
.q-bar{display:none}
@media(max-width:991px){.q-cols{display:block}.q-side{position:static}.q-head{display:none}.q-page{padding-bottom:90px}
.q-line{grid-template-columns:1fr 1fr 1fr}.q-line label{display:block}.q-name{grid-column:1/3}.q-remove{grid-column:3;grid-row:1;justify-self:end;padding-top:25px}.q-amount{grid-column:1/-1;justify-content:space-between;min-height:0}.q-amount::before{content:'รวมรายการนี้';font-weight:400}
.q-bar{display:flex;position:fixed;left:0;right:0;bottom:0;background:var(--admin-card);border-top:1px solid var(--admin-border);padding:10px 16px;gap:12px;align-items:center;justify-content:space-between;z-index:1020}.q-wide{display:none!important}}
</style>
<div class="q-page">
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3"><div><h1 class="h3 mb-1">ใบเสนอราคา {{ $quote->number }}</h1><span class="badge fs-6 text-bg-{{ $colour }}">{{ $words }}</span> <span class="text-muted">ฉบับที่ {{ $quote->revision }} · จากคำขอ <a href="{{ route('admin.quotations.show',$quote->quotation_id) }}">{{ $quote->quotation->quotation_no }}</a></span></div><a class="btn btn-outline-primary" target="_blank" href="{{ route('admin.quotes.print',$quote) }}"><i class="fa-solid fa-print"></i> พิมพ์ / PDF</a></div>
@if($quote->quotation->quotes->count()>1)<p class="d-flex flex-wrap gap-2 align-items-center">ฉบับอื่น: @foreach($quote->quotation->quotes->reject(fn($q)=>$q->is($quote)) as $other)<a class="btn btn-sm btn-outline-primary" href="{{ route('admin.quotes.show',$other) }}">ฉบับที่ {{ $other->revision }} · {{ $other->state()[1] }}</a>@endforeach</p>@endif
@includeWhen(! $isDraft, 'admin.quotes._sent')
<form method="post" action="{{ route('admin.quotes.update',$quote) }}" id="quoteForm" novalidate>@csrf @method('put')
<fieldset @disabled(! $isDraft)><div class="q-cols"><div>
<section class="card p-3 p-md-4 mb-3"><h2>ลูกค้าและงาน</h2><div class="row g-3">
@foreach(['customer_name'=>['ชื่อลูกค้า','col-md-6'],'site'=>['สถานที่','col-md-6'],'job'=>['งาน','col-md-6'],'address'=>['ที่อยู่','col-md-6']] as $key=>[$label,$col])<div class="{{ $col }}"><label for="{{ $key }}">{{ $label }}</label><input id="{{ $key }}" name="{{ $key }}" class="form-control" value="{{ old($key,$quote->$key) }}">@error($key)<div class="text-danger small">{{ $message }}</div>@enderror</div>@endforeach
</div></section>
<section class="card p-3 p-md-4 mb-3"><h2>รายการ</h2>
<div class="q-line q-head text-muted" aria-hidden="true"><span>รายการ</span><span>หน่วย</span><span class="num">จำนวน</span><span class="num">ราคาต่อหน่วย</span><span class="num">รวม (บาท)</span><span></span></div>
<div id="lines">@foreach($lines as $i=>$line)@include('admin.quotes._line',['i'=>$i,'line'=>$line])@endforeach</div>
@error('lines')<div class="text-danger small">{{ $message }}</div>@enderror
@if($isDraft)<div><button type="button" class="btn btn-outline-primary mt-3" id="addLine">เพิ่มรายการ</button></div>@endif
</section>
<section class="card p-3 p-md-4 mb-3"><h2>เงื่อนไข</h2><label for="terms">ข้อความท้ายใบเสนอราคา</label><textarea id="terms" name="terms" class="form-control" rows="5">{{ old('terms',$quote->terms) }}</textarea>@error('terms')<div class="text-danger small">{{ $message }}</div>@enderror</section>
</div>
<aside class="q-side"><section class="card p-3 p-md-4 mb-3"><h2>สรุปยอด</h2>
<label for="discount_value">ส่วนลด</label><div class="d-flex gap-2"><input id="discount_value" name="discount_value" type="number" min="0" step="any" inputmode="decimal" class="form-control num" value="{{ old('discount_value',Quote::plain($quote->discount_value)) }}"><select name="discount_type" id="discount_type" class="form-select" style="width:104px" aria-label="หน่วยส่วนลด"><option value="baht">บาท</option><option value="percent" @selected(old('discount_type',$quote->discount_type)==='percent')>%</option></select></div>@error('discount_value')<div class="text-danger small">{{ $message }}</div>@enderror
<div class="row g-2 mt-1"><div class="col-5"><label for="deposit_percent">มัดจำ (%)</label><input id="deposit_percent" name="deposit_percent" type="number" min="0" max="100" inputmode="numeric" class="form-control num" value="{{ old('deposit_percent',$quote->deposit_percent) }}"></div><div class="col-7"><label for="valid_until">ใช้ได้ถึง</label><input id="valid_until" name="valid_until" type="date" class="form-control" value="{{ old('valid_until',$quote->valid_until->format('Y-m-d')) }}"></div></div>
@error('deposit_percent')<div class="text-danger small">{{ $message }}</div>@enderror @error('valid_until')<div class="text-danger small">{{ $message }}</div>@enderror
@if($rate)<label class="d-flex align-items-center gap-2 mt-2" style="min-height:44px"><input type="hidden" name="vat" value="0"><input type="checkbox" name="vat" id="vat" value="1" data-rate="{{ $rate }}" style="width:22px;height:22px" @checked(old('vat',$quote->vat_rate ? 1 : 0))> คิด VAT {{ Quote::plain($rate) }}%</label>@endif
<div class="mt-2" aria-live="polite">
<div class="q-sum"><span>รวมรายการ</span><b class="num" data-sum="subtotal">{{ Quote::baht($quote->subtotal) }}</b></div>
<div class="q-sum"><span>ส่วนลด</span><b class="num" data-sum="discount">{{ Quote::baht($quote->discount) }}</b></div>
@if($rate)<div class="q-sum"><span>VAT</span><b class="num" data-sum="vat">{{ Quote::baht($quote->vat) }}</b></div>@endif
<div class="q-sum q-total"><span>รวมทั้งสิ้น</span><b class="num" data-sum="total">{{ Quote::baht($quote->total) }}</b></div>
<div class="q-sum"><span>มัดจำ</span><b class="num" data-sum="deposit">{{ Quote::baht($quote->deposit) }}</b></div>
<div class="q-sum"><span>ส่วนที่เหลือ</span><b class="num" data-sum="rest">{{ Quote::baht($quote->total - $quote->deposit) }}</b></div></div>
<p class="small text-muted mt-2 mb-0">ลูกค้าจะเห็นเหตุผล: {{ Quote::DEPOSIT_REASON }}</p>
@if($isDraft)<div class="d-grid gap-2 mt-3"><button class="btn btn-sj q-wide" name="action" value="send">ส่งให้ลูกค้า</button><button class="btn btn-outline-primary" name="action" value="save">บันทึกร่าง</button></div>@endif
</section></aside></div></fieldset>
@if($isDraft)<div class="q-bar"><div><div class="small text-muted">รวมทั้งสิ้น</div><strong><span data-sum="total">{{ Quote::baht($quote->total) }}</span> บาท</strong></div><button class="btn btn-sj" name="action" value="send">ส่งให้ลูกค้า</button></div>@endif
</form>
@if($isDraft)<template id="lineTemplate">@include('admin.quotes._line',['i'=>'__I__','line'=>['name'=>'','unit'=>'sqm','quantity'=>'','price'=>'']])</template>@endif
</div>
@endsection
@section('scripts')<script>
const copy=document.getElementById('copyLink');
if(copy) copy.onclick=async()=>{const i=document.getElementById('quoteLink');i.select();try{await navigator.clipboard.writeText(i.value)}catch{document.execCommand('copy')}copy.textContent='คัดลอกแล้ว'};
@if($isDraft)
// The page only previews the sums. The server works them out again when it saves.
const form=document.getElementById('quoteForm'), box=document.getElementById('lines');
const cents=v=>Math.round((parseFloat(v)||0)*100), share=(a,p,w)=>Math.floor((a*p+w/2)/w);
const baht=s=>(s/100).toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});
function sums(){
  let subtotal=0;
  box.querySelectorAll('.q-line').forEach(row=>{
    const lump=row.querySelector('[data-k=unit]').value==='lump', q=row.querySelector('[data-k=quantity]');
    q.readOnly=lump; if(lump) q.value=1;
    const amount=share(cents(row.querySelector('[data-k=price]').value),cents(q.value),100);
    row.querySelector('[data-k=amount]').textContent=baht(amount); subtotal+=amount;
  });
  const value=cents(form.discount_value.value), discount=form.discount_type.value==='percent'?share(subtotal,value,10000):value;
  const vatBox=document.getElementById('vat'), vat=vatBox?.checked?share(subtotal-discount,+vatBox.dataset.rate,10000):0, total=subtotal-discount+vat;
  const deposit=share(total,parseInt(form.deposit_percent.value)||0,100);
  for(const [k,v] of Object.entries({subtotal,discount,vat,total,deposit,rest:total-deposit})) document.querySelectorAll(`[data-sum=${k}]`).forEach(e=>e.textContent=baht(v));
}
let next={{ (int) max(array_map('intval', array_keys($lines))) + 1 }};
document.getElementById('addLine').onclick=()=>{box.insertAdjacentHTML('beforeend',document.getElementById('lineTemplate').innerHTML.replaceAll('__I__',next++));box.lastElementChild.querySelector('input').focus();sums()};
box.addEventListener('click',e=>{if(e.target.closest('[data-remove]')){e.target.closest('.q-line').remove();sums()}});
form.addEventListener('input',sums); form.addEventListener('change',sums);
// Enter in a field must not press "send".
form.addEventListener('keydown',e=>{if(e.key==='Enter'&&e.target.tagName==='INPUT') e.preventDefault()});
let busy=false;
form.addEventListener('submit',e=>{
  if(busy||(e.submitter?.value==='send'&&!confirm('ส่งใบเสนอราคานี้? ส่งแล้วแก้ฉบับนี้ไม่ได้ ถ้าต้องแก้ให้ออกฉบับใหม่'))) return e.preventDefault();
  busy=true; setTimeout(()=>form.querySelectorAll('button[name=action]').forEach(b=>b.disabled=true));
});
addEventListener('pageshow',e=>{if(e.persisted) location.reload()});
sums();
@endif
</script>@endsection
