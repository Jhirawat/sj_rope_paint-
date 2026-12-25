@php use App\Support\Quote; @endphp
<div class="sum"><span>รวมรายการ</span><b class="num">{{ Quote::baht($quote->subtotal) }}</b></div>
@if($quote->discount)<div class="sum"><span>ส่วนลด{{ $quote->discount_type==='percent' ? ' '.Quote::plain($quote->discount_value).'%' : '' }}</span><b class="num">-{{ Quote::baht($quote->discount) }}</b></div>@endif
@if($quote->vat_rate)<div class="sum"><span>VAT {{ Quote::plain($quote->vat_rate) }}%</span><b class="num">{{ Quote::baht($quote->vat) }}</b></div>@endif
<div class="sum total"><span>รวมทั้งสิ้น</span><b class="num">{{ Quote::baht($quote->total) }}</b></div>
@if($quote->deposit)<div class="sum"><span>มัดจำ {{ $quote->deposit_percent }}%</span><b class="num">{{ Quote::baht($quote->deposit) }}</b></div>
<div class="sum"><span>ส่วนที่เหลือ</span><b class="num">{{ Quote::baht($quote->total - $quote->deposit) }}</b></div>@endif
