<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{Quotation, QuoteDocument, QuoteLine};
use App\Support\Quote;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class QuoteController extends Controller
{
    public function store(Quotation $quotation)
    {
        return redirect()->route('admin.quotes.show', Quote::draft($quotation));
    }

    public function show(QuoteDocument $quote)
    {
        return view('admin.quotes.show', [
            'quote' => $quote->load('lines', 'quotation.quotes', 'quotation.workOrder'),
            'newest' => $quote->quotation->quotes->first(),
            'vatRate' => Quote::vatRate(),
        ]);
    }

    public function update(Request $request, QuoteDocument $quote)
    {
        $percent = $request->input('discount_type') === 'percent';
        $data = $request->validate([
            'action' => 'required|in:save,send',
            'customer_name' => 'required|string|max:255',
            'site' => 'nullable|string|max:255',
            'address' => 'nullable|string|max:1000',
            'job' => 'nullable|string|max:255',
            'terms' => 'nullable|string|max:5000',
            'discount_type' => 'required|in:baht,percent',
            'discount_value' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:'.($percent ? 100 : 100000000)],
            'deposit_percent' => 'required|integer|between:0,100',
            'valid_until' => 'required|date_format:Y-m-d|after_or_equal:today|before:+2 years',
            'vat' => 'nullable|boolean',
            'lines' => 'required|array|max:100',
            'lines.*.name' => 'required|string|max:255',
            'lines.*.unit' => ['required', Rule::in(array_keys(QuoteLine::UNITS))],
            'lines.*.quantity' => 'exclude_if:lines.*.unit,lump|required|numeric|decimal:0,2|between:0.01,100000',
            'lines.*.price' => 'required|numeric|decimal:0,2|between:0.01,10000000',
        ], [
            'customer_name.*' => 'กรอกชื่อลูกค้า ไม่เกิน 255 ตัวอักษร', 'lines.required' => 'เพิ่มอย่างน้อย 1 รายการ', 'lines.max' => 'ใส่ได้ไม่เกิน 100 รายการ',
            'lines.*.name.*' => 'กรอกชื่อรายการ', 'lines.*.unit.*' => 'เลือกหน่วย', 'lines.*.quantity.*' => 'กรอกจำนวนมากกว่า 0 ทศนิยมไม่เกิน 2 ตำแหน่ง', 'lines.*.price.*' => 'กรอกราคามากกว่า 0 ทศนิยมไม่เกิน 2 ตำแหน่ง',
            'discount_value.*' => $percent ? 'กรอกส่วนลด 0–100%' : 'กรอกส่วนลดตั้งแต่ 0 ทศนิยมไม่เกิน 2 ตำแหน่ง', 'deposit_percent.*' => 'กรอกมัดจำ 0–100%', 'valid_until.*' => 'เลือกวันตั้งแต่วันนี้ ไม่เกิน 2 ปี',
        ]);
        Quote::save($quote, $data);
        if ($data['action'] === 'save') return back()->with('success', 'บันทึกร่างแล้ว');
        $token = Quote::send($quote);

        return redirect()->route('admin.quotes.show', $quote)->with($token
            ? ['success' => 'ส่งแล้ว คัดลอกลิงก์ด้านล่างให้ลูกค้า', 'quote_token' => $token]
            : ['success' => 'ส่งแล้ว ลูกค้าเปิดลิงก์เดิมจะเห็นฉบับนี้']);
    }

    public function print(QuoteDocument $quote)
    {
        return view('quotes.print', Quote::sheet($quote));
    }

    public function revise(QuoteDocument $quote)
    {
        return redirect()->route('admin.quotes.show', Quote::revise($quote));
    }

    public function newLink(QuoteDocument $quote)
    {
        return redirect()->route('admin.quotes.show', $quote)->with(['success' => 'สร้างลิงก์ใหม่แล้ว ลิงก์เดิมใช้ไม่ได้', 'quote_token' => Quote::newLink($quote)]);
    }

    public function endLink(QuoteDocument $quote)
    {
        Quote::endLink($quote);

        return redirect()->route('admin.quotes.show', $quote)->with('success', 'ยกเลิกลิงก์แล้ว ลูกค้าเปิดไม่ได้');
    }
}
