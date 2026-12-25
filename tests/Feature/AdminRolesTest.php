<?php

namespace Tests\Feature;

use App\Models\{Employee, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminRolesTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, string $name = ''): User
    {
        $name = $name ?: $role;

        return User::create(['name' => $name, 'email' => "$name@example.test", 'password' => 'not-a-real-password', 'role' => $role, 'is_active' => true]);
    }

    private function form(User $user, array $changes = []): array
    {
        return $changes + ['name' => $user->name, 'email' => $user->email, 'password' => '', 'role' => $user->role, 'is_active' => 1];
    }

    public function test_an_admin_cannot_make_anyone_a_super_admin(): void
    {
        $admin = $this->user('admin');
        $worker = $this->user('staff');
        $this->actingAs($admin);
        foreach ([$admin, $worker] as $target) {
            $this->patch("/admin/users/{$target->id}", $this->form($target, ['role' => 'super_admin']))->assertSessionHasErrors('role');
        }
        $this->post('/admin/users', ['name' => 'ใหม่', 'email' => 'new@example.test', 'password' => 'not-a-real-password', 'role' => 'super_admin', 'is_active' => 1])->assertSessionHasErrors('role');
        $this->assertSame(0, User::where('role', 'super_admin')->count());
        $this->get('/admin/users/create')->assertOk()->assertDontSee('super_admin');
    }

    public function test_an_admin_cannot_change_or_delete_a_super_admin(): void
    {
        $owner = $this->user('super_admin', 'owner');
        $this->actingAs($this->user('admin'));
        $this->get("/admin/users/{$owner->id}/edit")->assertForbidden();
        $this->patch("/admin/users/{$owner->id}", $this->form($owner, ['role' => 'admin', 'password' => 'another-example-password']))->assertForbidden();
        $this->delete("/admin/users/{$owner->id}")->assertForbidden();
        $this->assertSame('super_admin', $owner->fresh()->role);
        $this->assertTrue(Hash::check('not-a-real-password', $owner->fresh()->password));
    }

    public function test_the_staff_form_does_not_reach_an_admin_account(): void
    {
        $owner = $this->user('super_admin', 'owner');
        $employee = Employee::create(['user_id' => $owner->id, 'name' => 'เจ้าของตัวอย่าง', 'daily_wage' => 500, 'is_active' => true]);
        $form = ['name' => 'เจ้าของตัวอย่าง', 'employee_type' => 'owner', 'daily_wage' => 600];
        $this->actingAs($this->user('admin'));
        $this->put("/admin/staff/{$employee->id}", $form + ['username' => 'owner', 'login_email' => 'taken@example.test', 'password' => 'another-example-password', 'new_pin' => 1])->assertForbidden();
        $this->assertSame(['super_admin', 'owner@example.test'], [$owner->fresh()->role, $owner->fresh()->email]);
        $this->assertTrue(Hash::check('not-a-real-password', $owner->fresh()->password));

        $this->put("/admin/staff/{$employee->id}", $form)->assertRedirect(route('admin.staff.index'));
        $this->assertEquals(600, $employee->fresh()->daily_wage);
    }

    public function test_the_staff_form_keeps_the_role_of_the_account(): void
    {
        $owner = $this->user('super_admin', 'owner');
        $employee = Employee::create(['user_id' => $owner->id, 'name' => 'เจ้าของตัวอย่าง', 'daily_wage' => 500, 'is_active' => true]);
        $this->actingAs($owner)->put("/admin/staff/{$employee->id}", ['name' => 'เจ้าของตัวอย่าง', 'employee_type' => 'owner', 'daily_wage' => 600, 'username' => 'owner', 'login_email' => 'owner@example.test']);
        $this->assertSame(['super_admin', 'owner'], [$owner->fresh()->role, $owner->fresh()->username]);
    }

    public function test_a_super_admin_can_still_appoint_another(): void
    {
        $target = $this->user('admin');
        $this->actingAs($this->user('super_admin', 'owner'))->patch("/admin/users/{$target->id}", $this->form($target, ['role' => 'super_admin']))->assertSessionHasNoErrors();
        $this->assertSame('super_admin', $target->fresh()->role);
    }
}
