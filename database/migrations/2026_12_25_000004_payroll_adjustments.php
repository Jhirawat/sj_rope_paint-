<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('payroll_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_period_id')->constrained()->cascadeOnDelete(); // paid with this period
            $table->foreignId('source_period_id')->constrained('payroll_periods')->cascadeOnDelete(); // corrects this one
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 10, 2);
            $table->string('reason');
            $table->uuid('request_key')->unique(); // one form can be saved only once
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::table('payroll_items', fn (Blueprint $table) => $table->decimal('adjustment_amount', 10, 2)->default(0));
    }

    public function down(): void
    {
        Schema::table('payroll_items', fn (Blueprint $table) => $table->dropColumn('adjustment_amount'));
        Schema::dropIfExists('payroll_adjustments');
    }
};
