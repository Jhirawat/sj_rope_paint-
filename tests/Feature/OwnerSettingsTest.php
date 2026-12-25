<?php

namespace Tests\Feature;

use App\Models\{AuditLog, SiteSetting, User};
use App\Support\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Working hours, pay rates and VAT belong to the owner. An admin sees them and changes everything else. */
class OwnerSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const SAVED = ['work_start' => '08:00', 'work_end' => '17:00', 'break_start' => '12:30', 'break_minutes' => '45', 'ot_rate' => '1.75', 'holiday_rate' => '2.5', 'holiday_ot_rate' => '3.5', 'vat_registered' => '1', 'vat_rate' => '7', 'tax_id' => '0000000000000'];
    private const OTHER = ['work_start' => '09:00', 'work_end' => '18:00', 'break_start' => '13:00', 'break_minutes' => '30', 'ot_rate' => '1', 'holiday_rate' => '1', 'holiday_ot_rate' => '1', 'vat_registered' => '0', 'vat_rate' => '9', 'tax_id' => ''];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::SAVED as $key => $value) SiteSetting::put($key, $value);
    }

    private function as(string $role): static
    {
        return $this->actingAs(User::create(['name' => 'ผู้ใช้ตัวอย่าง', 'email' => uniqid().'@example.test', 'password' => 'not-a-real-password', 'role' => $role, 'is_active' => true]));
    }

    private function stored(): array
    {
        return array_map(fn ($key) => SiteSetting::get($key), array_combine(array_keys(self::SAVED), array_keys(self::SAVED)));
    }

    public function test_an_admin_saves_the_other_settings_and_these_stay(): void
    {
        $this->as('admin');
        $this->patch('/admin/settings', ['company_name' => 'บริษัทตัวอย่าง', 'quote_valid_days' => '20', 'contact_phones' => [['number' => '080-000-0001']]] + self::OTHER)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(self::SAVED, $this->stored());
        $this->assertSame(['บริษัทตัวอย่าง', '20', '080-000-0001'], [SiteSetting::get('company_name'), SiteSetting::get('quote_valid_days'), SiteSetting::phones()[0]['number']]);
        $this->assertSame(700, Quote::vatRate());
        $this->assertSame(0, AuditLog::where('module', 'work_rules')->count());
    }

    public function test_an_admin_cannot_get_round_it(): void
    {
        $this->as('admin');
        // A wrong value in a field an admin cannot change does not stop the rest from being saved.
        $this->patch('/admin/settings', ['company_name' => 'ก', 'ot_rate' => 'x', 'work_end' => '01:00', 'vat_registered' => '1', 'tax_id' => ''])->assertSessionHasNoErrors();
        $this->patch('/admin/settings?ot_rate=9&vat_rate=9')->assertSessionHasNoErrors();
        $this->patchJson('/admin/settings', ['ot_rate' => '9', 'vat_rate' => ['9']]);
        // MySQL reads these as the same key as ot_rate, vat_rate and tax_id.
        $this->patch('/admin/settings', ['OT_RATE' => '9', 'Vat_Rate' => '9', 'tax_íd' => '9', "ot_rate\u{200B}" => '9'])->assertSessionHasNoErrors();
        $this->assertSame(self::SAVED, $this->stored());
        $this->assertSame([], SiteSetting::pluck('key')->reject(fn ($key) => preg_match('/^[a-z_]+\z/', $key))->values()->all());
        $this->assertSame('ก', SiteSetting::get('company_name'));
    }

    public function test_an_admin_sees_them_but_the_fields_are_closed(): void
    {
        $page = $this->as('admin')->get('/admin/settings')->assertOk()->assertSee('แก้ได้เฉพาะเจ้าของ')->getContent();
        $owner = $this->as('super_admin')->get('/admin/settings')->assertOk()->assertDontSee('แก้ได้เฉพาะเจ้าของ')->getContent();
        foreach (self::SAVED as $key => $value) {
            $this->assertMatchesRegularExpression('/<(input|select)[^>]*name="'.$key.'"[^>]*\sdisabled/', $page, $key);
            $this->assertDoesNotMatchRegularExpression('/<(input|select)[^>]*name="'.$key.'"[^>]*\sdisabled/', $owner, $key);
            if ($key !== 'vat_registered') $this->assertMatchesRegularExpression('/name="'.$key.'"[^>]*value="'.$value.'"/', $page, $key);
        }
        $this->assertDoesNotMatchRegularExpression('/name="(company_name|quote_valid_days|quote_deposit_percent)"[^>]*\sdisabled/', $page);
    }

    public function test_the_owner_changes_them(): void
    {
        $this->as('super_admin')->patch('/admin/settings', self::OTHER)->assertSessionHasNoErrors();
        $this->assertSame(['tax_id' => null] + self::OTHER, ['tax_id' => SiteSetting::get('tax_id') ?: null] + $this->stored());
        $this->assertSame(1, AuditLog::where('module', 'work_rules')->count());
    }

    public function test_a_worker_cannot_open_the_settings(): void
    {
        $this->as('staff')->patch('/admin/settings', self::OTHER)->assertForbidden();
        $this->assertSame(self::SAVED, $this->stored());
    }
}
