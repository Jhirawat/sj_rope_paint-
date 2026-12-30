<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        // MySQL cannot undo a new table when a later step fails, so this can be run again from any point.
        if (! Schema::hasTable('work_order_expenses')) {
            Schema::create('work_order_expenses', function (Blueprint $table) {
                $table->id();
                $table->foreignId('work_order_id')->constrained()->restrictOnDelete(); // money is never lost with its job
                $table->string('kind', 20); // material or other
                $table->string('detail');
                $table->decimal('amount', 12, 2);
                $table->date('spent_on');
                $table->string('request_key', 64)->nullable()->unique(); // one form can be saved only once
                $table->string('carried_from', 20)->nullable(); // the old total that this entry came from
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('cancelled_by_name')->nullable(); // still says who after that account is gone
                $table->timestamps();
                $table->unique(['work_order_id', 'carried_from']);
            });
        }
        // Each old total becomes one entry. The old columns stay as they are, to go back to.
        foreach (['material_cost' => 'material', 'other_cost' => 'other'] as $column => $kind) {
            DB::table('work_orders')->where($column, '<>', 0)
                ->whereNotExists(fn ($q) => $q->from('work_order_expenses')->whereColumn('work_order_id', 'work_orders.id')->where('carried_from', $column))
                ->select('id', $column, 'created_at')->orderBy('id')->get()->chunk(500)->each(fn ($orders) => DB::table('work_order_expenses')->insert($orders->map(fn ($order) => [
                    'work_order_id' => $order->id, 'kind' => $kind, 'detail' => 'ยอดเดิมก่อนแยกรายการ', 'amount' => $order->$column,
                    'spent_on' => substr($order->created_at ?? now(), 0, 10), 'carried_from' => $column, 'created_at' => now(), 'updated_at' => now(),
                ])->values()->all()));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('work_order_expenses');
    }
};
