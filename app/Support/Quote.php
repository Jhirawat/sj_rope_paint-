<?php

namespace App\Support;

use App\Models\{AdminNotification, Quotation, QuoteDocument, QuoteLine, SiteSetting, WorkOrder};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Quotations. A draft can change; once sent it is locked and a change is a new revision.
 * Every step first locks the customer's request, so two steps at the same moment run one after the other.
 */
class Quote
{
    public const DEFAULTS = ['quote_valid_days' => 30, 'quote_deposit_percent' => 70, 'vat_registered' => 0, 'vat_rate' => 7];
    public const TEXTS = [
        'quotation_company_info' => "บริษัท เอสเจ ทาสีโรยตัว จำกัด\nรับทาสีอาคารสูง / โรยตัวซ่อมอาคาร / กันซึม / ล้างกระจก",
        'quotation_terms' => "ราคานี้รวมค่าแรงและวัสดุตามรายการข้างต้น\nงานที่เพิ่มจากรายการนี้คิดราคาแยก โดยแจ้งก่อนทำ",
    ];
    public const DEPOSIT_REASON = 'มัดจำเป็นค่าอุปกรณ์และวัสดุที่ต้องซื้อก่อนเริ่มงาน และค่าแรงช่วงแรกของทีมช่าง';

    /** The highest total, in satang. Keeps every sum within whole numbers and the work order's income column. */
    private const MAX = 10_000_000_000;

    public static function settings(): array
    {
        $keys = [...array_keys(self::DEFAULTS), ...array_keys(self::TEXTS), 'tax_id'];

        return array_filter(SiteSetting::whereIn('key', $keys)->pluck('value', 'key')->all(), fn ($v) => $v !== null && $v !== '') + self::DEFAULTS + self::TEXTS;
    }

    public static function validation(bool $registered): array
    {
        return [
            'quote_valid_days' => 'sometimes|required|integer|between:1,365',
            'quote_deposit_percent' => 'sometimes|required|integer|between:0,100',
            'vat_registered' => 'sometimes|required|boolean',
            'vat_rate' => 'sometimes|required|numeric|decimal:0,2|between:0.01,30',
        ] + ($registered ? ['tax_id' => 'required|digits:13'] : []);
    }

    /** The VAT rate in hundredths of a percent; 0 unless the owner says the business is registered. */
    public static function vatRate(): int
    {
        $s = self::settings();

        return $s['vat_registered'] && ! empty($s['tax_id']) ? self::hundredths((string) $s['vat_rate']) : 0;
    }

    /** The first draft for a request, or the newest revision if there is one already. */
    public static function draft(Quotation $request): QuoteDocument
    {
        return self::locked($request->id, function () use ($request) {
            if ($doc = self::latest($request->id)) return $doc;
            $s = self::settings();
            $doc = QuoteDocument::create([
                'quotation_id' => $request->id, 'number' => DocumentNumber::quote(), 'revision' => 1, 'status' => 'draft',
                'customer_name' => $request->name, 'site' => $request->location, 'address' => $request->address, 'job' => $request->details_short ?: $request->service?->title_th,
                'terms' => self::terms($s['quotation_terms']), 'deposit_percent' => (int) $s['quote_deposit_percent'], 'vat_rate' => self::vatRate(),
                'valid_until' => today()->addDays((int) $s['quote_valid_days']), 'created_by' => auth()->id(),
            ]);
            AuditTrail::log('create', 'quote', $doc, [], ['number' => $doc->number, 'revision' => 1]);

            return $doc->refresh();
        });
    }

    /** Saves a draft from checked input. The totals are always worked out here, never taken from the page. */
    public static function save(QuoteDocument $doc, array $input): QuoteDocument
    {
        return self::locked($doc->quotation_id, function () use ($doc, $input) {
            $doc = $doc->fresh();
            self::allow($doc->status === 'draft', 'ส่งฉบับนี้ให้ลูกค้าแล้ว แก้ไม่ได้ ให้ออกฉบับใหม่');
            $lines = collect($input['lines'])->values()->map(function ($line, $i) {
                $quantity = $line['unit'] === 'lump' ? 100 : self::hundredths($line['quantity']);
                $price = self::hundredths($line['price']);

                return ['position' => $i + 1, 'name' => $line['name'], 'unit' => $line['unit'], 'quantity' => $quantity, 'price' => $price, 'amount' => self::share($price, $quantity, 100)];
            });
            $value = self::hundredths($input['discount_value'] ?? '0');
            $subtotal = $lines->sum('amount');
            self::allow($subtotal <= self::MAX, 'ยอดรวมสูงเกิน '.self::baht(self::MAX).' บาท', 'lines');
            $discount = $input['discount_type'] === 'percent' ? self::share($subtotal, $value, 10000) : $value;
            self::allow($discount < $subtotal, 'ส่วนลดต้องน้อยกว่ายอดรวม', 'discount_value');
            $rate = empty($input['vat']) ? 0 : self::vatRate();
            $vat = self::share($subtotal - $discount, $rate, 10000);
            $total = $subtotal - $discount + $vat;
            $doc->update([
                ...array_intersect_key($input, array_flip(['customer_name', 'site', 'address', 'job', 'terms', 'discount_type', 'valid_until'])),
                'discount_value' => $value, 'vat_rate' => $rate, 'deposit_percent' => (int) $input['deposit_percent'],
                'subtotal' => $subtotal, 'discount' => $discount, 'vat' => $vat, 'total' => $total, 'deposit' => self::share($total, (int) $input['deposit_percent'], 100),
            ]);
            $doc->lines()->delete();
            $doc->lines()->createMany($lines->all());

            return $doc->load('lines');
        });
    }

    /** Locks the draft and shows it to the customer. Returns a new link's secret, or null when the customer's link goes on working. */
    public static function send(QuoteDocument $doc): ?string
    {
        return self::locked($doc->quotation_id, function () use ($doc) {
            $doc = $doc->fresh();
            self::allow($doc->status === 'draft', 'ส่งฉบับนี้ไปแล้ว');
            self::allow($doc->total > 0 && $doc->lines()->exists(), 'เพิ่มรายการและราคาก่อนส่ง', 'lines');
            self::allow($doc->valid_until->gte(today()), 'วันหมดอายุผ่านไปแล้ว', 'valid_until');
            $s = self::settings();
            $before = QuoteDocument::where('quotation_id', $doc->quotation_id)->whereNotNull('token_hash')->first();
            $hash = $before?->token_hash;
            $before?->update(['token_hash' => null]);
            // An accepted one stays in force until the customer accepts the new one.
            QuoteDocument::where('quotation_id', $doc->quotation_id)->whereIn('status', ['sent', 'revise', 'declined'])->update(['status' => 'superseded']);
            $token = $hash ? null : Str::random(64);
            $doc->update([
                'status' => 'sent', 'sent_at' => now(), 'token_hash' => $hash ?? self::hash($token),
                'company_info' => self::text($s['quotation_company_info']), 'tax_id' => $s['tax_id'] ?? null,
            ]);
            $doc->quotation->update(['status' => 'quoted']);
            AuditTrail::log('send', 'quote', $doc, [], ['number' => $doc->number, 'revision' => $doc->revision, 'total' => $doc->total]);

            return $token;
        });
    }

    /** A new draft with the same number, copied from the newest revision. */
    public static function revise(QuoteDocument $doc): QuoteDocument
    {
        return self::locked($doc->quotation_id, function () use ($doc) {
            $last = self::latest($doc->quotation_id);
            if ($last->status === 'draft') return $last->load('lines');
            $new = $last->replicate(['token_hash', 'sent_at', 'viewed_at', 'answered_at', 'answer_name', 'answer_note', 'company_info', 'tax_id']);
            $new->fill(['revision' => $last->revision + 1, 'status' => 'draft', 'valid_until' => today()->addDays((int) self::settings()['quote_valid_days']), 'created_by' => auth()->id()])->save();
            $new->lines()->createMany($last->lines->map->only(['position', 'name', 'unit', 'quantity', 'price', 'amount'])->all());
            AuditTrail::log('revise', 'quote', $new, [], ['number' => $new->number, 'revision' => $new->revision]);

            return $new->load('lines');
        });
    }

    /** What the customer's link shows now; null for a wrong or ended link. */
    public static function open(string $token): ?QuoteDocument
    {
        return QuoteDocument::with('lines')->where('token_hash', self::hash($token))->first();
    }

    /**
     * The customer's answer to the revision on their screen.
     * Returns "done", "changed" (a newer revision is out, nothing saved) or "closed" (link ended or expired).
     * Pressing again, or two phones at once, gives "done" without saving anything twice.
     */
    public static function answer(string $token, int $revision, string $answer, ?string $name, ?string $note): string
    {
        $request = self::open($token)?->quotation_id;
        if (! $request) return 'closed';

        return self::locked($request, function () use ($token, $revision, $answer, $name, $note) {
            $doc = self::open($token);
            if (! $doc || $doc->isExpired()) return 'closed';
            if ($doc->revision !== $revision) return 'changed';
            if ($doc->status !== 'sent') return 'done';
            [$status, $title] = ['accept' => ['accepted', 'ลูกค้ารับราคาแล้ว'], 'revise' => ['revise', 'ลูกค้าขอแก้ราคา'], 'decline' => ['declined', 'ลูกค้าไม่รับราคา']][$answer];
            if ($status === 'accepted') {
                QuoteDocument::where('quotation_id', $doc->quotation_id)->where('status', 'accepted')->update(['status' => 'superseded']);
            }
            $doc->update(['status' => $status, 'answered_at' => now(), 'answer_name' => $status === 'accepted' ? $name : null, 'answer_note' => $status === 'accepted' ? null : $note]);
            $inForce = QuoteDocument::where('quotation_id', $doc->quotation_id)->where('status', 'accepted')->exists();
            if ($inForce || $status === 'declined') $doc->quotation->update(['status' => $inForce ? 'accepted' : 'rejected']);
            AdminNotification::create(['type' => 'quote_'.$status, 'title' => $title, 'message' => "{$doc->number} ฉบับที่ {$doc->revision} · {$doc->customer_name} · ".self::baht($doc->total).' บาท', 'url' => route('admin.quotes.show', $doc, false)]);
            AuditTrail::log($answer, 'quote', $doc, ['status' => 'sent'], ['status' => $status, 'number' => $doc->number, 'revision' => $doc->revision, 'total' => $doc->total]);

            return 'done';
        });
    }

    /**
     * The work order for an accepted quotation: made once, or brought up to a newer accepted revision.
     * Its income is the price without VAT, because VAT is not the company's money.
     */
    public static function workOrder(QuoteDocument $doc): WorkOrder
    {
        return self::locked($doc->quotation_id, function () use ($doc) {
            $doc = $doc->fresh();
            self::allow($doc->status === 'accepted', 'สร้างใบงานได้จากฉบับที่ลูกค้ารับราคาแล้วเท่านั้น');
            $order = WorkOrder::where('quotation_id', $doc->quotation_id)->orderBy('id')->first();
            if ($order?->quote_document_id === $doc->id) return $order;
            $net = $doc->total - $doc->vat;
            $price = ['quote_document_id' => $doc->id, 'income_amount' => intdiv($net, 100).'.'.str_pad((string) ($net % 100), 2, '0', STR_PAD_LEFT)];
            $old = $order?->only(['quote_document_id', 'income_amount']) ?? [];
            if ($order) {
                $order->update($price);
            } else {
                $r = $doc->quotation;
                $order = WorkOrder::create($price + [
                    'work_order_no' => DocumentNumber::workOrder(), 'quotation_id' => $r->id, 'customer_id' => $r->customer_id, 'service_id' => $r->service_id,
                    'customer_name' => $doc->customer_name, 'phone' => $r->phone, 'line_id' => $r->line_id, 'email' => $r->email, 'address' => $doc->address ?: ($r->address ?: $r->location),
                    'map_link' => $r->map_link, 'latitude' => $r->latitude, 'longitude' => $r->longitude, 'job_type' => $r->building_type, 'floors' => $r->floors,
                    'details' => $r->details ?: $doc->job, 'scheduled_survey_at' => $r->appointment_at, 'status' => 'waiting_start',
                ]);
            }
            $order->statusLogs()->create(['user_id' => auth()->id(), 'from_status' => $old ? $order->status : null, 'to_status' => $order->status, 'note' => ($old ? 'ปรับรายการและราคาตาม ' : 'สร้างใบงานจาก ')."{$doc->number} ฉบับที่ {$doc->revision}"]);
            AuditTrail::log($old ? 'update' : 'create', 'work_order', $order, $old, $price);

            return $order;
        });
    }

    /** What the A4 page needs. A draft shows today's company text, a sent one the text it was sent with. */
    public static function sheet(QuoteDocument $doc): array
    {
        $s = self::settings();
        $draft = $doc->status === 'draft';

        return ['quote' => $doc->load('lines'), 'company' => $draft ? self::text($s['quotation_company_info']) : $doc->company_info, 'taxId' => $draft ? ($s['tax_id'] ?? '') : $doc->tax_id];
    }

    /** Ends the old link and returns the secret of a new one. */
    public static function newLink(QuoteDocument $doc): string
    {
        return self::locked($doc->quotation_id, function () use ($doc) {
            $doc = $doc->fresh();
            $shown = QuoteDocument::where('quotation_id', $doc->quotation_id)->whereNotIn('status', ['draft', 'superseded'])->orderByDesc('revision')->first();
            self::allow($doc->is($shown), 'สร้างลิงก์ได้เฉพาะฉบับล่าสุดที่ส่งแล้ว');
            $doc->update(['token_hash' => self::hash($token = Str::random(64))]);
            AuditTrail::log('new_link', 'quote', $doc);

            return $token;
        });
    }

    public static function endLink(QuoteDocument $doc): void
    {
        self::locked($doc->quotation_id, function () use ($doc) {
            $doc->fresh()->update(['token_hash' => null]);
            AuditTrail::log('end_link', 'quote', $doc);
        });
    }

    /** "1,234.50" for 123450 satang. */
    public static function baht(int $satang): string
    {
        return number_format(intdiv($satang, 100)).'.'.str_pad((string) ($satang % 100), 2, '0', STR_PAD_LEFT);
    }

    /** "850" or "0.35" for hundredths. */
    public static function plain(int $hundredths): string
    {
        return rtrim(rtrim(intdiv($hundredths, 100).'.'.str_pad((string) ($hundredths % 100), 2, '0', STR_PAD_LEFT), '0'), '.');
    }

    /** Reads "120.5" as 12050 without going through a float. */
    private static function hundredths(string|int|null $number): int
    {
        [$whole, $part] = explode('.', trim((string) $number).'.');

        return (int) $whole * 100 + (int) str_pad(substr($part, 0, 2), 2, '0');
    }

    /** $amount × $part ÷ $whole in whole numbers, half rounded up. */
    private static function share(int $amount, int $part, int $whole): int
    {
        return intdiv($amount * $part + intdiv($whole, 2), $whole);
    }

    /** Older settings hold a written \n instead of a new line. */
    private static function text(string $text): string
    {
        return trim(str_replace('\n', "\n", $text));
    }

    /** The last day has its own field now, so an old "valid for 15 days" line is left out. */
    private static function terms(string $text): string
    {
        return implode("\n", preg_grep('/อายุ\s*\d+\s*วัน/u', explode("\n", self::text($text)), PREG_GREP_INVERT));
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function latest(int $request): ?QuoteDocument
    {
        return QuoteDocument::where('quotation_id', $request)->orderByDesc('revision')->first();
    }

    private static function allow(bool $ok, string $message, string $field = 'quote'): void
    {
        if (! $ok) throw ValidationException::withMessages([$field => $message]);
    }

    private static function locked(int $request, callable $do)
    {
        return DB::transaction(function () use ($request, $do) {
            Quotation::whereKey($request)->lockForUpdate()->firstOrFail();

            return $do();
        }, 3);
    }
}
