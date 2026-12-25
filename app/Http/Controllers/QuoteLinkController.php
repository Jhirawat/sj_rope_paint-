<?php

namespace App\Http\Controllers;

use App\Models\{QuoteDocument, SiteSetting};
use App\Support\Quote;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** The customer's page. The secret in the link is the only key, so nothing here may write the link to a log. */
class QuoteLinkController extends Controller
{
    public function show(string $token)
    {
        $quote = Quote::open($token);
        if (! $quote || $quote->isExpired()) return $this->closed($quote);
        if (! $quote->viewed_at && ! auth()->check()) $quote->forceFill(['viewed_at' => now()])->saveQuietly();

        return response()->view('quotes.customer', [
            'quote' => $quote, 'token' => $token,
            'inForce' => QuoteDocument::where('quotation_id', $quote->quotation_id)->where('status', 'accepted')->whereKeyNot($quote->id)->first(),
        ]);
    }

    public function print(string $token)
    {
        $quote = Quote::open($token);

        return ! $quote || $quote->isExpired() ? $this->closed($quote) : response()->view('quotes.print', Quote::sheet($quote));
    }

    public function answer(Request $request, string $token)
    {
        $check = Validator::make($request->all(), [
            'revision' => 'required|integer|min:1',
            'answer' => 'required|in:accept,revise,decline',
            'name' => 'required_if:answer,accept|nullable|string|max:255',
            'note' => 'required_if:answer,revise|nullable|string|max:1000',
        ], ['name.*' => 'กรอกชื่อผู้รับราคา ไม่เกิน 255 ตัวอักษร', 'note.*' => 'บอกสิ่งที่อยากให้แก้ ไม่เกิน 1,000 ตัวอักษร', '*' => 'โหลดหน้านี้ใหม่แล้วลองอีกครั้ง']);
        $page = redirect()->route('quote.link', $token);
        if ($check->fails()) return $page->withErrors($check)->withInput();
        $data = $check->validated();
        $result = Quote::answer($token, (int) $data['revision'], $data['answer'], $data['name'] ?? null, $data['note'] ?? null);

        return match ($result) {
            'closed' => $this->closed(Quote::open($token)),
            'changed' => $page->with('notice', 'มีฉบับใหม่กว่าที่คุณเปิดอยู่ ยังไม่ได้บันทึกคำตอบ กรุณาดูราคาด้านล่างแล้วเลือกอีกครั้ง'),
            default => $page,
        };
    }

    private function closed(?QuoteDocument $quote)
    {
        $phones = json_decode((string) SiteSetting::get('contact_phones', '[]'), true) ?: [];

        return response()->view('quotes.closed', ['expired' => (bool) $quote, 'phone' => $phones[0]['number'] ?? SiteSetting::get('phone')], $quote ? 410 : 404);
    }
}
