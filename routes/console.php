<?php

use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('admin:create {email} {--name=ผู้ดูแลระบบ}', function () {
    $check = Validator::make([
        'email' => $this->argument('email'),
        'password' => $this->secret('รหัสผ่าน (อย่างน้อย 12 ตัวอักษร)'),
        'password_confirmation' => $this->secret('พิมพ์รหัสผ่านอีกครั้ง'),
    ], ['email' => 'required|email|max:255|unique:users', 'password' => 'required|string|min:12|max:255|confirmed']);
    if ($check->fails()) {
        $this->error($check->errors()->first());

        return 1;
    }
    User::create($check->safe()->only(['email', 'password']) + ['name' => $this->option('name'), 'role' => 'super_admin', 'is_active' => true]);
    $this->info('สร้างแอดมินสูงสุดแล้ว');
})->purpose('Create a super admin with a password typed by the owner');

Artisan::command('photos:make-private', function () {
    $this->info('ย้ายรูปไปที่เก็บส่วนตัวแล้ว '.\App\Support\PrivatePhotos::moveFromPublic().' ไฟล์');
})->purpose('Move worker and customer photos saved by earlier versions out of the public folder');

Artisan::command('orders:expire', function () {
    $count = \App\Models\Order::where('status', 'pending_payment')
        ->where('payment_status', 'pending')
        ->whereNotNull('expires_at')
        ->where('expires_at', '<', now())
        ->update(['status' => 'cancelled']);

    $this->info("Expired {$count} pending orders.");
})->purpose('Cancel pending payment orders after expiration time');
