@extends('layouts.staff')
@section('content')
<div class="big-card bg-white p-4 mx-auto" style="max-width:480px">
<h1 class="h3 fw-bold mb-2">ตั้ง PIN ใหม่</h1>
@if(auth()->user()->must_change_pin)<p class="text-muted">PIN ที่ได้รับใช้ได้ครั้งแรกเท่านั้น ตั้งเลขของตัวเองก่อนเริ่มใช้งาน</p>@endif
<form method="post" action="{{ route('staff.pin.update') }}">@csrf @method('PUT')
<label class="form-label" for="current_pin">PIN ปัจจุบัน</label><input class="form-control mb-3" id="current_pin" name="current_pin" type="password" inputmode="numeric" autocomplete="current-password" required>
<label class="form-label" for="pin">PIN ใหม่</label><input class="form-control" id="pin" name="pin" type="password" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="new-password" aria-describedby="pin-help" required>
<div class="form-text mb-3" id="pin-help">ตัวเลข 6 หลัก ห้ามใช้เลขซ้ำหรือเลขเรียงกัน</div>
<label class="form-label" for="pin_confirmation">พิมพ์ PIN ใหม่อีกครั้ง</label><input class="form-control mb-4" id="pin_confirmation" name="pin_confirmation" type="password" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="new-password" required>
<button class="btn btn-sj btn-big w-100">บันทึก PIN ใหม่</button>
</form></div>
@endsection
