<?php

namespace Tests\Feature;

use App\Models\{AuditLog, Employee, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StaffPinTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create(['name' => 'แอดมินตัวอย่าง', 'email' => 'admin@example.test', 'password' => 'not-a-real-password', 'role' => 'admin', 'is_active' => true]);
    }

    /** Adds a worker through the admin form and returns the PIN shown to the admin. */
    private function addWorker(string $username, array $extra = []): string
    {
        $this->actingAs($this->app['auth']->user() ?? $this->admin())
            ->post('/admin/staff', $extra + ['name' => "ช่าง $username", 'employee_type' => 'helper', 'daily_wage' => 400, 'username' => $username])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, preg_match('/PIN\D*(\d{6})(?!\d)/', (string) session('success'), $found), 'The admin is not shown a PIN.');

        return $found[1];
    }

    private function worker(string $pin = '482915', bool $mustChange = true): User
    {
        $user = User::create(['name' => 'ช่างตัวอย่าง', 'email' => 'worker@example.test', 'username' => 'worker', 'password' => 'not-a-real-password', 'pin_hash' => Hash::make($pin), 'must_change_pin' => $mustChange, 'role' => 'staff', 'is_active' => true]);
        Employee::create(['user_id' => $user->id, 'name' => $user->name, 'nickname' => 'ตัวอย่าง', 'daily_wage' => 400, 'is_active' => true]);

        return $user;
    }

    public function test_every_new_worker_gets_a_different_random_pin(): void
    {
        $pins = [];
        foreach (['one', 'two', 'three'] as $name) {
            $pins[$name] = $this->addWorker($name, ['pin' => '1234']);
            $user = User::where('username', $name)->sole();
            $this->assertTrue(Hash::check($pins[$name], $user->pin_hash));
            $this->assertTrue($user->must_change_pin);
            $this->assertFalse(Hash::check('password', $user->password));
        }
        $this->assertCount(3, array_unique($pins));
    }

    public function test_a_login_added_later_also_gets_a_random_pin(): void
    {
        $employee = Employee::create(['name' => 'ช่างเดิม', 'daily_wage' => 400, 'is_active' => true]);
        $this->actingAs($this->admin())->put("/admin/staff/{$employee->id}", ['name' => 'ช่างเดิม', 'employee_type' => 'helper', 'daily_wage' => 400, 'username' => 'later'])->assertSessionHasNoErrors()->assertRedirect(route('admin.staff.index'));
        $user = User::where('username', 'later')->sole();
        $this->assertTrue($user->must_change_pin);
        $this->assertMatchesRegularExpression('/PIN\D*\d{6}/', session('success'));
    }

    public function test_an_admin_can_issue_a_new_pin_but_an_ordinary_edit_keeps_it(): void
    {
        $user = $this->worker('482915', false);
        $employee = Employee::sole();
        $form = ['name' => 'ช่างตัวอย่าง', 'employee_type' => 'helper', 'daily_wage' => 400, 'username' => 'worker'];
        $this->actingAs($this->admin())->put("/admin/staff/{$employee->id}", $form);
        $this->assertTrue(Hash::check('482915', $user->fresh()->pin_hash));
        $this->assertFalse($user->fresh()->must_change_pin);

        $this->put("/admin/staff/{$employee->id}", $form + ['new_pin' => '1']);
        $this->assertFalse(Hash::check('482915', $user->fresh()->pin_hash));
        $this->assertTrue($user->fresh()->must_change_pin);
        $this->assertStringNotContainsString('pin_hash', AuditLog::all()->toJson());
    }

    public function test_the_first_sign_in_leads_to_a_new_pin_before_anything_else(): void
    {
        $user = $this->worker();
        $this->post('/login', ['login' => 'worker', 'password' => '482915']);
        $this->get('/staff')->assertRedirect(route('staff.pin.edit'));
        $this->post('/staff/advances', ['amount' => 100])->assertRedirect(route('staff.pin.edit'));
        $this->assertDatabaseCount('advance_payments', 0);
        $this->get('/staff/pin')->assertOk();

        $this->put('/staff/pin', ['current_pin' => '482915', 'pin' => '730264', 'pin_confirmation' => '730264'])->assertRedirect(route('staff.dashboard'));
        $this->get('/staff')->assertOk();
        $this->assertTrue(Hash::check('730264', $user->fresh()->pin_hash));
        $this->assertFalse($user->fresh()->must_change_pin);
    }

    public function test_a_weak_or_unchanged_pin_is_refused(): void
    {
        $user = $this->worker();
        $this->actingAs($user);
        foreach ([['482915', '482915'], ['482915', '1234'], ['482915', '7'], ['482915', ['7']], ['482915', '123456'], ['482915', '654321'], ['482915', '000000'], ['999999', '730264']] as [$current, $new]) {
            $this->put('/staff/pin', ['current_pin' => $current, 'pin' => $new, 'pin_confirmation' => $new])->assertSessionHasErrors();
        }
        $this->put('/staff/pin', ['current_pin' => '482915', 'pin' => '730264', 'pin_confirmation' => '730265'])->assertSessionHasErrors('pin');
        $this->assertTrue($user->fresh()->must_change_pin);
        $this->assertTrue(Hash::check('482915', $user->fresh()->pin_hash));
    }

    public function test_an_upgrade_asks_workers_with_an_old_pin_to_change_it(): void
    {
        $user = $this->worker('482915', false);
        (require database_path('migrations/2026_12_25_000001_ask_workers_to_change_old_pins.php'))->up();
        $this->assertTrue($user->fresh()->must_change_pin);
    }
}
