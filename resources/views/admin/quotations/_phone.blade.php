@php($bad = $errors->getBag('phoneQuote'))
@php($typed = fn ($field) => $bad->any() ? old($field) : '')
<div class="modal fade" id="phoneQuote" tabindex="-1" aria-labelledby="phoneQuoteTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
<form method="post" action="{{ route('admin.quotations.store') }}" class="modal-content" onsubmit="this.querySelector('[type=submit]').disabled=true">@csrf
    <input type="hidden" name="form_key" value="{{ Str::uuid() }}">
    <div class="modal-header"><h2 class="modal-title fs-5" id="phoneQuoteTitle">สร้างใบเสนอราคา</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="ปิด"></button></div>
    <div class="modal-body">
        @error('form_key','phoneQuote')<div class="alert alert-danger">{{ $message }}</div>@enderror
        @foreach([['name','ชื่อลูกค้า','text',255],['phone','เบอร์โทร','tel',20],['location','สถานที่','text',255],['details_short','งาน','text',255]] as [$field,$label,$type,$max])
        <div class="mb-3"><label class="form-label" for="pq-{{ $field }}">{{ $label }}</label><input id="pq-{{ $field }}" name="{{ $field }}" type="{{ $type }}" maxlength="{{ $max }}" value="{{ $typed($field) }}" class="form-control @if($bad->has($field)) is-invalid @endif" @if($bad->has($field)) aria-describedby="pq-{{ $field }}-error" aria-invalid="true" @endif autocomplete="off" required>@if($bad->has($field))<div class="invalid-feedback" id="pq-{{ $field }}-error">{{ $bad->first($field) }}</div>@endif</div>
        @endforeach
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">ยกเลิก</button><button type="submit" class="btn btn-sj">ไปหน้าร่าง</button></div>
</form></div></div>
<script>
document.addEventListener('DOMContentLoaded',()=>{const box=document.getElementById('phoneQuote');
box.addEventListener('shown.bs.modal',()=>(box.querySelector('.is-invalid')||document.getElementById('pq-name')).focus());
@if($bad->any())bootstrap.Modal.getOrCreateInstance(box).show();@endif
});
// Coming back with the browser's back button: the button must work again.
addEventListener('pageshow',()=>{document.querySelector('#phoneQuote [type=submit]').disabled=false});
</script>
