<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class SiteSetting extends Model {
    protected $fillable=['key','value']; public $timestamps=false;
    public static function get(string $key, $default=null){ return optional(static::where('key',$key)->first())->value ?? $default; }
    /** The numbers saved in the settings, main one first. Empty when none is saved: pages then offer no call. */
    public static function phones(): array {
        $rows = json_decode((string) static::get('contact_phones', '[]'), true);
        $usable = fn ($rows) => collect($rows)->filter(fn ($p) => is_array($p) && preg_match('/\d/', (string) ($p['number'] ?? '')))
            ->map(fn ($p) => $p + ['tel' => preg_replace('/[^0-9+]/', '', $p['number'])])->values()->all();
        return $usable(is_array($rows) ? $rows : []) ?: $usable([['label' => 'เบอร์หลัก', 'label_en' => 'Main phone', 'number' => static::get('phone')]]);
    }
    public static function put(string $key, $value): void { static::updateOrCreate(['key'=>$key],['value'=>$value]); }
}
