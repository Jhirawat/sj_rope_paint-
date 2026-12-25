<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // One value per form an admin filled in, so pressing twice cannot make two. Empty for all others.
        Schema::table('quotations', fn (Blueprint $table) => $table->char('form_key', 64)->nullable()->unique());
    }

    public function down(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            $table->dropUnique(['form_key']);
            $table->dropColumn('form_key');
        });
    }
};
