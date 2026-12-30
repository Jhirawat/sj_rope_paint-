<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{WorkOrder, WorkOrderExpense};
use App\Support\AuditTrail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\{RedirectResponse, Request};
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Validation\Rule;

/** What was paid for a job. Entries are corrected or cancelled, never deleted. */
class WorkOrderExpenseController extends Controller
{
    private const FIELDS = ['kind', 'detail', 'amount', 'spent_on'];

    public function store(Request $request, WorkOrder $workOrder)
    {
        $data = $this->data($request, $this->job($workOrder), ['request_key' => 'required|uuid']);
        // The same form with the same words is the same press. Other words are another purchase.
        $data['request_key'] = hash('sha256', json_encode([$workOrder->id, $data]));
        try {
            $expense = $workOrder->expenses()->create($data + ['created_by' => auth()->id()]);
            AuditTrail::log('create', 'work_order_expense', $expense, [], $expense->only(self::FIELDS), "เพิ่มค่าใช้จ่าย {$workOrder->work_order_no}");
        } catch (UniqueConstraintViolationException) {
            // The other press got there first.
        }

        return $this->job($workOrder)->with('expense_saved', 'บันทึกค่าใช้จ่ายแล้ว');
    }

    public function edit(WorkOrder $workOrder, WorkOrderExpense $expense)
    {
        return $expense->cancelled_at ? $this->job($workOrder) : view('admin.work-orders.expense', compact('workOrder', 'expense'));
    }

    public function update(Request $request, WorkOrder $workOrder, WorkOrderExpense $expense)
    {
        $data = $this->data($request, redirect()->route('admin.work-orders.expenses.edit', [$workOrder, $expense]));
        $saved = DB::transaction(function () use ($workOrder, $expense, $data) {
            $expense = WorkOrderExpense::lockForUpdate()->findOrFail($expense->id);
            if ($expense->cancelled_at) {
                return false;
            }
            $old = $expense->only(self::FIELDS);
            $expense->update($data);
            if ($expense->wasChanged()) {
                AuditTrail::log('update', 'work_order_expense', $expense, $old, $expense->only(self::FIELDS), "แก้ค่าใช้จ่าย {$workOrder->work_order_no}");
            }

            return true;
        });

        return $saved ? $this->job($workOrder)->with('expense_saved', 'แก้รายการแล้ว')
            : $this->job($workOrder)->withErrors(['cancelled' => 'รายการนี้ถูกยกเลิกไปแล้ว จึงไม่ได้แก้'], 'expense');
    }

    public function cancel(Request $request, WorkOrder $workOrder, WorkOrderExpense $expense)
    {
        if (! $request->boolean('confirm')) {
            return redirect()->route('admin.work-orders.expenses.edit', [$workOrder, $expense, 'cancel' => 1])->withErrors(['confirm' => 'กดยืนยันก่อน จึงจะยกเลิกรายการ'], 'expense');
        }
        DB::transaction(function () use ($workOrder, $expense) {
            $expense = WorkOrderExpense::lockForUpdate()->findOrFail($expense->id);
            if ($expense->cancelled_at) {
                return; // Whoever cancelled it first stays on record.
            }
            $expense->update(['cancelled_at' => now(), 'cancelled_by' => auth()->id(), 'cancelled_by_name' => auth()->user()->name]);
            AuditTrail::log('cancel', 'work_order_expense', $expense, $expense->only(self::FIELDS), [], "ยกเลิกค่าใช้จ่าย {$workOrder->work_order_no}");
        });

        return $this->job($workOrder)->with('expense_saved', 'ยกเลิกรายการแล้ว ไม่นับในยอด');
    }

    private function job(WorkOrder $workOrder): RedirectResponse
    {
        return redirect()->to(route('admin.work-orders.show', $workOrder).'#expenses');
    }

    /** The entry that was typed, or back to $page with the message under each field. */
    private function data(Request $request, RedirectResponse $page, array $more = []): array
    {
        $input = $request->only([...self::FIELDS, ...array_keys($more)]);
        if (is_string($input['amount'] ?? null) && preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $input['amount'])) {
            $input['amount'] = str_replace(',', '', $input['amount']);
        }
        $material = ($input['kind'] ?? null) !== 'other';
        $check = Validator::make($input, $more + [
            'kind' => ['required', Rule::in(array_keys(WorkOrderExpense::KINDS))],
            'detail' => 'required|string|max:255',
            // 0 says that a job needs no material.
            'amount' => ['bail', 'required', 'numeric', 'decimal:0,2', $material ? 'min:0' : 'min:0.01', 'max:10000000'],
            'spent_on' => 'bail|required|date_format:Y-m-d|after:2000-01-01|before_or_equal:today',
        ], [
            'request_key.*' => 'โหลดหน้านี้ใหม่แล้วลองอีกครั้ง',
            'kind.*' => 'เลือกวัสดุหรืออื่น ๆ',
            'detail.max' => 'รายละเอียดไม่เกิน 255 ตัวอักษร', 'detail.*' => 'กรอกรายละเอียด จะได้รู้ว่าเงินใช้ไปกับอะไร',
            'amount.max' => 'ใส่ได้ไม่เกิน 10,000,000 บาท', 'amount.decimal' => 'ทศนิยมไม่เกิน 2 ตำแหน่ง',
            'amount.*' => $material ? 'ใส่ตัวเลขตั้งแต่ 0 ขึ้นไป' : 'ใส่ตัวเลขมากกว่า 0',
            'spent_on.*' => 'เลือกวันที่จ่าย ไม่เกินวันนี้',
        ]);
        if ($check->fails()) {
            $page->withErrors($check, 'expense')->withInput($request->only([...self::FIELDS, 'request_key']))->throwResponse();
        }

        return $check->validated();
    }
}
