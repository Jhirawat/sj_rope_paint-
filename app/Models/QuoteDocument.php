<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One revision of a quotation. Only a draft may change; see App\Support\Quote. Money is in satang. */
class QuoteDocument extends Model
{
    /** Bootstrap colour and the words people see. */
    public const STATUSES = [
        'draft' => ['secondary', 'ร่าง'], 'sent' => ['primary', 'ส่งแล้ว รอลูกค้าตอบ'], 'revise' => ['warning', 'ลูกค้าขอแก้'],
        'declined' => ['danger', 'ลูกค้าไม่รับ'], 'accepted' => ['success', 'ลูกค้ารับราคาแล้ว'], 'superseded' => ['secondary', 'มีฉบับใหม่แทนแล้ว'],
    ];
    protected $guarded = ['id'];
    protected $hidden = ['token_hash'];
    protected $casts = [
        'revision' => 'integer', 'discount_value' => 'integer', 'vat_rate' => 'integer', 'deposit_percent' => 'integer',
        'subtotal' => 'integer', 'discount' => 'integer', 'vat' => 'integer', 'total' => 'integer', 'deposit' => 'integer',
        'valid_until' => 'date', 'sent_at' => 'datetime', 'viewed_at' => 'datetime', 'answered_at' => 'datetime',
    ];
    public function quotation() { return $this->belongsTo(Quotation::class); }
    public function lines() { return $this->hasMany(QuoteLine::class)->orderBy('position'); }
    public function isExpired(): bool { return $this->status === 'sent' && $this->valid_until->lt(today()); }
    /** Bootstrap colour and words, with "expired" for a sent one whose last day has passed. */
    public function state(): array { return $this->isExpired() ? ['danger', 'หมดอายุ'] : self::STATUSES[$this->status]; }
}
