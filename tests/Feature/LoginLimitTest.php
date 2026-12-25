<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LoginLimitTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return ['super admin' => ['super_admin'], 'admin' => ['admin'], 'worker' => ['staff']];
    }

    private function account(string $role): User
    {
        return User::create(['name' => 'ตัวอย่าง', 'email' => 'someone@example.test', 'username' => 'someone', 'password' => 'not-a-real-password', 'pin_hash' => $role === 'staff' ? Hash::make('482915') : null, 'role' => $role, 'is_active' => true]);
    }

    private function signIn(string $password, string $login = 'someone@example.test')
    {
        return $this->post('/login', ['login' => $login, 'password' => $password]);
    }

    #[DataProvider('roles')]
    public function test_five_wrong_tries_close_the_account_for_fifteen_minutes(string $role): void
    {
        $this->account($role);
        foreach (['someone@example.test', 'someone', 'SOMEONE', 'someone', 'someone'] as $login) {
            $this->signIn('wrong-password', $login)->assertSessionHasErrors('login');
        }
        $this->signIn('not-a-real-password')->assertSessionHasErrors('login');
        $this->assertGuest();

        $this->travel(16)->minutes();
        $this->signIn('not-a-real-password')->assertSessionHasNoErrors();
        $this->assertAuthenticated();
    }

    #[DataProvider('roles')]
    public function test_four_wrong_tries_and_a_right_one_start_the_count_again(string $role): void
    {
        $user = $this->account($role);
        foreach (range(1, 4) as $try) {
            $this->signIn('wrong-password');
        }
        $this->signIn('not-a-real-password')->assertSessionHasNoErrors();
        $this->assertAuthenticated();
        $this->assertSame(0, (int) $user->fresh()->pin_failed_attempts);
    }

    public function test_a_long_attack_never_breaks_the_login_page(): void
    {
        $user = $this->account('admin');
        $user->forceFill(['pin_failed_attempts' => 255, 'pin_locked_until' => now()->subMinute()])->save();
        $this->signIn('wrong-password')->assertSessionHasErrors('login');
        $this->assertLessThanOrEqual(255, (int) $user->fresh()->pin_failed_attempts);
        $this->signIn('not-a-real-password')->assertSessionHasNoErrors();
        $this->assertAuthenticated();
    }
}
