<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Empty for work orders made before quotations had their own documents.
        Schema::table('work_orders', fn (Blueprint $table) => $table->foreignId('quote_document_id')->nullable()->constrained()->nullOnDelete());
    }

    public function down(): void
    {
        Schema::table('work_orders', fn (Blueprint $table) => $table->dropConstrainedForeignId('quote_document_id'));
    }
};
