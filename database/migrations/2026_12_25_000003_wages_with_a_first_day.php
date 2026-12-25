<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::create('employee_wages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 10, 2);
            $table->date('effective_from');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['employee_id', 'effective_from']);
        });
        // Nobody wrote down earlier raises, so today's wage is the one known for every day so far.
        DB::table('employees')->orderBy('id')->each(fn ($e) => DB::table('employee_wages')->insert([
            'employee_id' => $e->id, 'amount' => $e->daily_wage, 'effective_from' => '2000-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_wages');
    }
};
