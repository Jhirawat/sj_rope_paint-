@extends('quotes.layout')
@php
use App\Support\{Quote, ThaiDate};
$open = $quote->status === 'sent';
$answers = [
    'accepted' => ['ok', 'รับราคาแล้ว', 'ขอบคุณครับ เราได้รับคำตอบแล้ว', 'ทีมงานจะติดต่อเรื่องมัดจำและวันเริ่มงาน เปิดลิงก์นี้ดูรายละเอียดได้อีก'],
    'revise' => ['wait', 'ส่งคำขอแก้แล้ว', 'ทีมงานได้รับคำขอแก้แล้ว', 'เมื่อแก้เสร็จ เปิดลิงก์นี้อีกครั้งจะเห็นฉบับใหม่ ฉบับนี้ยังรับไม่ได้ระหว่างรอ'],
    'declined' => ['off', 'ไม่รับราคา', 'เราได้รับคำตอบแล้ว', 'ถ้าเปลี่ยนใจ ติดต่อทีมงานเพื่อขอราคาใหม่ได้'],
];
@endphp
@section('title','ใบเสนอราคา '.$quote->number)
@section('content')
@if(session('notice'))<section class="box" role="alert"><b>{{ session('notice') }}</b></section>@endif
@isset($answers[$quote->status])@php([$class,$tag,$title,$text] = $answers[$quote->status])<section class="box" role="status"><span class="tag {{ $class }}">{{ $tag }}</span><h2>{{ $title }}</h2><p>{{ $text }}</p><p class="muted">{{ $quote->answer_name ? $quote->answer_name.' · ' : '' }}{{ ThaiDate::short($quote->answered_at) }} เวลา {{ $quote->answered_at->format('H:i') }} น.</p>@if($quote->answer_note)<p class="pre">“{{ $quote->answer_note }}”</p>@endif</section>@endisset
@if($inForce)<section class="box">ฉบับที่ {{ $inForce->revision }} ที่รับไว้ยังมีผล ({{ Quote::baht($inForce->total) }} บาท) จนกว่าคุณจะรับฉบับที่ {{ $quote->revision }} นี้</section>@endif
<section class="box"><h1>ใบเสนอราคา {{ $quote->number }}</h1><p class="muted">ฉบับที่ {{ $quote->revision }} · สำหรับ {{ $quote->customer_name }} · ออกวันที่ {{ ThaiDate::short($quote->sent_at) }}</p>
<div class="muted">รวมทั้งสิ้น</div><div class="big">{{ Quote::baht($quote->total) }} บาท</div>
@if($quote->deposit)<p style="margin-top:8px">มัดจำก่อนเริ่มงาน {{ $quote->deposit_percent }}% <b>{{ Quote::baht($quote->deposit) }} บาท</b><br><span class="muted">{{ Quote::DEPOSIT_REASON }}</span></p>@endif
<p>ราคานี้ใช้ได้ถึง <b>{{ ThaiDate::short($quote->valid_until) }}</b></p></section>
<section class="box"><h2>{{ $quote->job ?: 'รายการงาน' }}</h2>@if($quote->site)<p class="muted">{{ $quote->site }}</p>@endif
@foreach($quote->lines as $line)<div class="item"><div><b>{{ $line->name }}</b><div class="muted">{{ $line->unit==='lump' ? 'ราคาเหมา' : Quote::plain($line->quantity).' '.$line->unitName().' × '.Quote::baht($line->price).' บาท' }}</div></div><b class="num">{{ Quote::baht($line->amount) }}</b></div>@endforeach</section>
<section class="box"><h2>ที่มาของยอด (บาท)</h2>@include('quotes._sums')</section>
@if($quote->terms)<section class="box"><h2>เงื่อนไข</h2><div class="pre">{{ $quote->terms }}</div></section>@endif
<a class="btn" href="{{ route('quote.print',$token) }}">เปิดหน้าพิมพ์หรือบันทึก PDF</a>
@endsection
@section('after')
@if($open)
<div class="act"><div><button class="btn" data-open="revise">ขอแก้ราคา</button><button class="btn main" data-open="accept">รับราคานี้</button><button class="btn quiet" data-open="decline">ไม่รับ</button></div></div>
@foreach([
 'accept'=>['รับราคา '.Quote::baht($quote->total).' บาท','เมื่อรับแล้ว ราคาและรายการในฉบับนี้จะไม่เปลี่ยน ทีมงานจะติดต่อเรื่องมัดจำและวันเริ่มงาน','ยืนยันรับราคา'],
 'revise'=>['อยากให้แก้อะไร','ทีมงานจะแก้แล้วส่งฉบับใหม่ให้ดูอีกครั้ง','ส่งคำขอแก้'],
 'decline'=>['ไม่รับราคานี้?','ตอบแล้วเปลี่ยนเองไม่ได้ ถ้าเปลี่ยนใจต้องติดต่อทีมงาน','ยืนยันไม่รับ'],
] as $key=>[$title,$text,$button])
<dialog id="{{ $key }}" aria-labelledby="{{ $key }}Title"><form method="post" action="{{ route('quote.answer',$token) }}">@csrf<input type="hidden" name="answer" value="{{ $key }}"><input type="hidden" name="revision" value="{{ $quote->revision }}">
<h2 id="{{ $key }}Title">{{ $title }}</h2><p>{{ $text }}</p>
@if($key==='accept')<label for="name">ชื่อผู้รับราคา</label><input id="name" name="name" value="{{ old('name') }}" maxlength="255" autocomplete="name" required>@error('name')<div class="err">{{ $message }}</div>@enderror
@else<label for="{{ $key }}Note">{{ $key==='revise' ? 'เช่น ลดบางรายการ หรือเปลี่ยนช่วงเวลาทำงาน' : 'เหตุผล (ไม่บังคับ)' }}</label><textarea id="{{ $key }}Note" name="note" rows="4" maxlength="1000" @required($key==='revise')>{{ old('answer')===$key ? old('note') : '' }}</textarea>@if($key==='revise')@error('note')<div class="err">{{ $message }}</div>@enderror @endif
@endif
<button class="btn main">{{ $button }}</button><button type="button" class="btn" data-close>กลับ</button></form></dialog>
@endforeach
<script>
document.querySelectorAll('[data-open]').forEach(b=>b.onclick=()=>document.getElementById(b.dataset.open).showModal());
document.querySelectorAll('[data-close]').forEach(b=>b.onclick=()=>b.closest('dialog').close());
document.querySelectorAll('dialog form').forEach(f=>f.addEventListener('submit',()=>setTimeout(()=>f.querySelectorAll('button').forEach(b=>b.disabled=true))));
// "Back" must show what is true now, not the page as it was.
addEventListener('pageshow',e=>{if(e.persisted) location.reload()});
@if($errors->any() && in_array(old('answer'),['accept','revise'],true))document.getElementById(@json(old('answer'))).showModal();@endif
</script>
@endif
@if(! $quote->viewed_at && auth()->guest())
<script>
// Tells SJ the quotation was really opened. If this fails, nothing on the page changes.
(()=>{let sent=false;const seen=()=>{if(sent||navigator.webdriver||document.visibilityState!=='visible')return;sent=true;
fetch('{{ route('quote.seen',$token,false) }}',{method:'POST',keepalive:true,credentials:'same-origin',headers:{'X-CSRF-TOKEN':@json(csrf_token())},body:new URLSearchParams({revision:{{ $quote->revision }}})}).catch(()=>{})};
addEventListener('load',()=>setTimeout(seen,1000));document.addEventListener('visibilitychange',seen);})();
</script>
@endif
@endsection
