<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{Customer, Quotation, QuoteDocument, QuoteLine};
use App\Support\{DocumentNumber, Quote};
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class QuoteController extends Controller
{
    public function store(Quotation $quotation)
    {
        return redirect()->route('admin.quotes.show', Quote::draft($quotation));
    }

    /** For a customer who rang: an ordinary request from four fields, then straight to its draft. */
    public function storeByPhone(Request $request)
    {
        $data = $request->validateWithBag('phoneQuote', [
            'form_key' => 'required|uuid',
            'name' => 'required|string|max:255',
            'phone' => ['required', 'string', 'max:30', 'regex:/^[0-9+\- ]{8,20}$/'],
            'location' => 'required|string|max:255',
            'details_short' => 'required|string|max:255',
        ], [
            'form_key.*' => 'โหลดหน้านี้ใหม่แล้วลองอีกครั้ง', 'name.*' => 'กรอกชื่อลูกค้า ไม่เกิน 255 ตัวอักษร', 'phone.*' => 'กรอกเบอร์โทร 8–20 ตัว ใช้ตัวเลข เว้นวรรค + หรือ -',
            'location.*' => 'กรอกสถานที่ ไม่เกิน 255 ตัวอักษร', 'details_short.*' => 'กรอกงาน ไม่เกิน 255 ตัวอักษร',
        ]);
        // The same form with the same words is the same press. Other words are another quotation.
        $key = hash('sha256', json_encode($data));
        try {
            $quotation = Quotation::firstWhere('form_key', $key) ?? DB::transaction(function () use ($data, $key) {
                $new = Quotation::create([...$data, 'form_key' => $key, 'quotation_no' => DocumentNumber::request(), 'status' => 'contacted']);
                // A number already known keeps its customer exactly as saved.
                $new->update(['customer_id' => Customer::firstOrCreate(['phone' => $data['phone']], ['name' => $data['name'], 'address' => $data['location']])->id]);

                return $new;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // The other press got there first. Read it outside the transaction, where MySQL shows it.
            $quotation = Quotation::where('form_key', $key)->firstOrFail();
        }
        $known = $quotation->customer;

        return redirect()->route('admin.quotes.show', Quote::draft($quotation))->with('success', 'สร้างร่างใบเสนอราคาแล้ว'
            .($known && $known->name !== $quotation->name ? ' · เบอร์นี้มีอยู่แล้วในชื่อ '.$known->name.' ข้อมูลลูกค้าเดิมไม่เปลี่ยน' : ''));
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
