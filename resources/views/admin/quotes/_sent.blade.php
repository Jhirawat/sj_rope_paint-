@php($latestSent = $quote->quotation->quotes->whereNotIn('status',['draft','superseded'])->first()?->is($quote))
<section class="card p-3 p-md-4 mb-3">
@if($quote->answered_at)
<h2>{{ $words }}</h2><p class="mb-1">{{ $quote->answer_name ? 'โดย '.$quote->answer_name.' · ' : '' }}{{ $quote->answered_at->format('d/m/Y H:i') }} น.</p>
@if($quote->answer_note)<blockquote class="mb-2" style="white-space:pre-line">“{{ $quote->answer_note }}”</blockquote>@endif
@endif
@if(session('quote_token'))
<h2>ลิงก์สำหรับลูกค้า</h2><label for="quoteLink">คัดลอกตอนนี้ ลิงก์เต็มแสดงครั้งเดียว ถ้าหายให้สร้างลิงก์ใหม่</label><div class="d-flex flex-wrap gap-2 mb-2"><input id="quoteLink" class="form-control" style="flex:1 1 240px" readonly value="{{ route('quote.link',session('quote_token')) }}"><button type="button" class="btn btn-sj" id="copyLink">คัดลอกลิงก์</button></div>
@elseif($latestSent)
<p class="mb-2">{{ $quote->token_hash ? 'ลิงก์ลูกค้าใช้งานอยู่ · ' : 'ไม่มีลิงก์ที่ใช้ได้ · ' }}{{ $quote->viewed_at ? 'ลูกค้าเปิดดูครั้งแรก '.$quote->viewed_at->format('d/m/Y H:i').' น.' : 'ลูกค้ายังไม่ได้เปิด' }}</p>
@endif
<div class="d-flex flex-wrap gap-2">
@php($order = $quote->quotation->workOrder)
@if($order && ($order->quote_document_id===$quote->id || $quote->status!=='accepted'))<a class="btn btn-outline-primary" href="{{ route('admin.work-orders.show',$order) }}">เปิดใบงาน {{ $order->work_order_no }}</a>
@elseif($quote->status==='accepted')<form method="post" action="{{ route('admin.quotes.work-order',$quote) }}" onsubmit="this.querySelector('button').disabled=true">@csrf<button class="btn btn-sj">{{ $order ? 'อัปเดตใบงาน '.$order->work_order_no.' ตามฉบับนี้' : 'สร้างใบงาน' }}</button></form>@endif
<form method="post" action="{{ route('admin.quotes.revise',$quote) }}">@csrf<button class="btn {{ in_array($quote->status,['revise','declined']) || $quote->isExpired() ? 'btn-sj' : 'btn-outline-primary' }}">{{ $newest->status==='draft' ? 'เปิดร่างฉบับที่ '.$newest->revision : 'ออกฉบับที่ '.($newest->revision+1) }}</button></form>
@if($latestSent)<form method="post" action="{{ route('admin.quotes.link.store',$quote) }}" onsubmit="return confirm('สร้างลิงก์ใหม่? ลิงก์เดิมจะใช้ไม่ได้ทันที')">@csrf<button class="btn btn-outline-primary">สร้างลิงก์ใหม่</button></form>@endif
@if($quote->token_hash)<form method="post" action="{{ route('admin.quotes.link.destroy',$quote) }}" onsubmit="return confirm('ยกเลิกลิงก์? ลูกค้าจะเปิดไม่ได้ทันที')">@csrf @method('delete')<button class="btn btn-outline-danger">ยกเลิกลิงก์</button></form>@endif
</div></section>
