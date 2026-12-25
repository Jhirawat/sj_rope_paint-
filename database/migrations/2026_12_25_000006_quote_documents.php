<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // All money is in satang and percentages with decimals are in hundredths.
        Schema::create('quote_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quotation_id')->constrained()->restrictOnDelete(); // the customer's request
            $table->string('number', 30);
            $table->unsignedSmallInteger('revision');
            $table->string('status', 20)->default('draft');
            $table->string('customer_name');
            $table->string('site')->nullable();
            $table->text('address')->nullable();
            $table->string('job')->nullable();
            $table->text('company_info')->nullable(); // as it was on the day it was sent
            $table->string('tax_id', 30)->nullable();
            $table->text('terms')->nullable();
            $table->string('discount_type', 10)->default('baht');
            $table->unsignedBigInteger('discount_value')->default(0);
            $table->unsignedSmallInteger('vat_rate')->default(0);
            $table->unsignedTinyInteger('deposit_percent');
            foreach (['subtotal', 'discount', 'vat', 'total', 'deposit'] as $money) {
                $table->unsignedBigInteger($money)->default(0);
            }
            $table->date('valid_until');
            $table->string('token_hash', 64)->nullable()->unique();
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('viewed_at')->nullable();
            $table->dateTime('answered_at')->nullable();
            $table->string('answer_name')->nullable();
            $table->text('answer_note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['number', 'revision']);
            $table->unique(['quotation_id', 'revision']);
        });
        Schema::create('quote_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quote_document_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('name');
            $table->string('unit', 10);
            $table->unsignedBigInteger('quantity');
            $table->unsignedBigInteger('price');
            $table->unsignedBigInteger('amount');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quote_lines');
        Schema::dropIfExists('quote_documents');
    }
};
