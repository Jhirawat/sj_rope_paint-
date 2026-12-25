<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::table('users')->whereNotNull('pin_hash')->update(['must_change_pin' => true]);
    }

    public function down(): void
    {
        // Which PINs were already changed is not recorded, so there is nothing to put back.
    }
};
