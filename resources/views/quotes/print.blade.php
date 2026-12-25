@php
use App\Models\QuoteDocument;
use App\Support\{Quote, ThaiBaht, ThaiDate};
$draft = $quote->status === 'draft';
@endphp
<!doctype html><html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive"><meta name="referrer" content="no-referrer"><title>{{ $quote->number }} ฉบับที่ {{ $quote->revision }}</title>
<style>
@page{size:A4;margin:14mm}
*{box-sizing:border-box;-webkit-print-color-adjust:exact;print-color-adjust:exact}body{margin:0;background:#F8FAFC;color:#162233;font:14px/1.5 Tahoma,Arial,sans-serif}
.tool{max-width:794px;margin:16px auto;padding:0 16px;display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between;font-size:16px}.btn{min-height:44px;border:0;border-radius:10px;background:#F4B400;color:#162233;font:inherit;font-weight:700;padding:8px 18px;cursor:pointer}
.sheet{width:794px;min-height:1123px;margin:0 auto 24px;background:#fff;border:1px solid #D5DDE7;padding:53px}.muted{color:#566270}.num{text-align:right;font-variant-numeric:tabular-nums}.pre{white-space:pre-line;overflow-wrap:anywhere}
.top{display:flex;justify-content:space-between;gap:24px;border-bottom:3px solid #082B5B;padding-bottom:14px}.top img{height:52px;display:block;margin-bottom:6px}h1{font-size:24px;margin:0;color:#082B5B}h2{font-size:15px;margin:14px 0 4px;color:#082B5B}.right{text-align:right;white-space:nowrap}
.draft{border:2px solid #B42318;color:#B42318;font-weight:700;text-align:center;padding:6px;margin-bottom:14px}
.meta{display:grid;grid-template-columns:1.5fr 1fr;gap:24px;margin:18px 0;align-items:start}dl{display:grid;grid-template-columns:auto 1fr;gap:2px 12px;margin:0}dt{color:#566270}dd{margin:0;overflow-wrap:anywhere}
table{width:100%;border-collapse:collapse}thead{display:table-header-group}th{background:#082B5B;color:#fff;padding:7px 8px;text-align:left}th.num{text-align:right}td{padding:7px 8px;border-bottom:1px solid #D5DDE7;vertical-align:top}tr{break-inside:avoid}th,td{white-space:nowrap}th:nth-child(2),td:nth-child(2){width:100%;white-space:normal;overflow-wrap:anywhere}
.end{display:grid;grid-template-columns:1fr 290px;gap:28px;margin-top:16px}.keep{break-inside:avoid}.sum{display:flex;justify-content:space-between;gap:12px;padding:3px 0}.total{border-top:2px solid #082B5B;font-size:17px;font-weight:700;color:#082B5B;padding-top:8px;margin-top:4px}
.sign{display:grid;grid-template-columns:1fr 1fr;gap:48px;margin-top:56px;text-align:center}.sign div{border-top:1px solid #8894A3;padding-top:8px}
@media print{body{background:#fff}.tool{display:none}.sheet{width:auto;min-height:0;margin:0;border:0;padding:0;zoom:1!important}}
</style></head><body>
<div class="tool"><span class="muted">เลือก “บันทึกเป็น PDF” ในหน้าต่างพิมพ์ได้</span><button class="btn" onclick="print()">พิมพ์หรือบันทึก PDF</button></div>
<article class="sheet" id="sheet">
@if($draft)<div class="draft">ร่าง ยังไม่ใช่ใบเสนอราคา</div>@elseif($quote->status==='superseded')<div class="draft">มีฉบับใหม่แทนแล้ว</div>@endif
<header class="top"><div><img src="{{ asset('images/sj-v9/sj-navbar-logo.png') }}" alt="บริษัท เอสเจ ทาสีโรยตัว จำกัด"><div class="muted pre">{{ $company }}</div>@if($quote->vat_rate)<div class="muted">เลขประจำตัวผู้เสียภาษี {{ $taxId }}</div>@endif</div><div class="right"><h1>ใบเสนอราคา</h1><b>{{ $quote->number }}</b><div class="muted">ฉบับที่ {{ $quote->revision }}</div></div></header>
<section class="meta"><dl>@foreach(['ลูกค้า'=>$quote->customer_name,'สถานที่'=>$quote->site,'ที่อยู่'=>$quote->address,'งาน'=>$quote->job] as $label=>$value)@if($value)<dt>{{ $label }}</dt><dd>{{ $value }}</dd>@endif @endforeach</dl><dl><dt>วันที่</dt><dd>{{ ThaiDate::short($quote->sent_at ?? now()) }}</dd><dt>ใช้ได้ถึง</dt><dd>{{ ThaiDate::short($quote->valid_until) }}</dd></dl></section>
<table><thead><tr><th>ที่</th><th>รายการ</th><th class="num">จำนวน</th><th>หน่วย</th><th class="num">ราคาต่อหน่วย</th><th class="num">รวม (บาท)</th></tr></thead><tbody>
@foreach($quote->lines as $line)<tr><td>{{ $loop->iteration }}</td><td>{{ $line->name }}</td><td class="num">{{ Quote::plain($line->quantity) }}</td><td>{{ $line->unitName() }}</td><td class="num">{{ Quote::baht($line->price) }}</td><td class="num">{{ Quote::baht($line->amount) }}</td></tr>@endforeach
</tbody></table>
<section class="end"><div><b>({{ ThaiBaht::words($quote->total) }})</b>@if($quote->deposit)<h2>มัดจำ</h2><div>{{ Quote::DEPOSIT_REASON }}</div>@endif @if($quote->terms)<h2>เงื่อนไข</h2><div class="pre">{{ $quote->terms }}</div>@endif</div><div class="keep">@include('quotes._sums')</div></section>
<section class="sign keep"><div>ผู้เสนอราคา<br><span class="muted">วันที่ ........................</span></div><div>ผู้รับราคา<br>@if($quote->answered_at && $quote->answer_name)<b>{{ $quote->answer_name }}</b><br><span class="muted">รับผ่านลิงก์ {{ ThaiDate::short($quote->answered_at) }} เวลา {{ $quote->answered_at->format('H:i') }} น.</span>@else<span class="muted">วันที่ ........................</span>@endif</div></section>
</article>
<script>const fit=()=>{document.getElementById('sheet').style.zoom=Math.min(1,(document.documentElement.clientWidth-24)/794)};addEventListener('resize',fit);fit();</script>
</body></html>
