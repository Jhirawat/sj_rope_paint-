@extends('quotes.layout')
@section('content')
<section class="box"><h1>{{ $expired ? 'ใบเสนอราคานี้หมดอายุแล้ว' : 'ลิงก์นี้ใช้ไม่ได้แล้ว' }}</h1><p>{{ $expired ? 'ติดต่อทีมงาน SJ เพื่อขอราคาล่าสุด' : 'ใช้ลิงก์ล่าสุดที่ได้รับ หรือติดต่อทีมงาน SJ' }}</p>@if($phone)<a class="btn main" href="tel:{{ preg_replace('/[^0-9+]/','',$phone) }}">โทรหาทีมงาน</a>@endif</section>
@endsection
