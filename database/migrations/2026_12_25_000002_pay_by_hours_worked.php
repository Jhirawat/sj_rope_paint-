<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('work_segments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('work_order_id')->nullable()->constrained()->nullOnDelete();
            $table->date('work_date');
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->string('start_photo')->nullable();
            $table->string('end_photo')->nullable();
            $table->timestamps();
            $table->index(['work_date', 'employee_id']);
        });
        // Days and pay lines kept the old way have a work_unit and no minutes. They stay as they are.
        Schema::table('daily_work_summaries', function (Blueprint $table) {
            $table->decimal('work_unit', 4, 2)->nullable()->default(null)->change();
            $table->unsignedSmallInteger('overtime_minutes')->default(0);
        });
        Schema::table('payroll_items', function (Blueprint $table) {
            $table->unsignedInteger('regular_minutes')->nullable();
            $table->unsignedInteger('overtime_minutes')->nullable();
            $table->unsignedInteger('holiday_minutes')->nullable();
            $table->unsignedInteger('holiday_overtime_minutes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payroll_items', fn (Blueprint $table) => $table->dropColumn(['regular_minutes', 'overtime_minutes', 'holiday_minutes', 'holiday_overtime_minutes']));
        Schema::table('daily_work_summaries', fn (Blueprint $table) => $table->dropColumn('overtime_minutes'));
        Schema::dropIfExists('work_segments');
    }
};
