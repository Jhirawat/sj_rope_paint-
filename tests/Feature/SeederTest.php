<?php

namespace Tests\Feature;

use App\Models\{Employee, User};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SeederTest extends TestCase
{
    use RefreshDatabase;

    private function seedSampleData(): void
    {
        $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->run();
    }

    public function test_a_live_site_gets_no_sample_data(): void
    {
        $this->app['env'] = 'production';
        $this->seedSampleData();
        $this->assertSame(0, User::count());
        $this->assertSame(0, Employee::count());
    }

    public function test_sample_accounts_do_not_use_a_secret_written_in_the_code(): void
    {
        $this->seedSampleData();
        $source = file_get_contents(database_path('seeders/DatabaseSeeder.php'));
        preg_match_all("/'([^'\\s]{4,40})'/", $source, $words);
        $candidates = collect($words[1])->filter(fn ($word) => $word === 'password' || ctype_digit($word))->push('password')->unique();
        $this->assertNotEmpty(User::all());
        foreach (User::all() as $user) {
            foreach ($candidates as $word) {
                $this->assertFalse(Hash::check($word, $user->password), $user->email);
                $this->assertFalse($user->pin_hash && Hash::check($word, $user->pin_hash), $user->email);
            }
        }
    }

    public function test_seeding_again_keeps_the_admin_as_it_is(): void
    {
        $this->seedSampleData();
        $admin = User::where('role', 'super_admin')->sole();
        $admin->update(['password' => 'a-new-example-password', 'is_active' => false]);
        $this->seedSampleData();
        $this->assertTrue(Hash::check('a-new-example-password', $admin->fresh()->password));
        $this->assertFalse($admin->fresh()->is_active);
    }

    public function test_the_login_page_shows_no_account(): void
    {
        $this->get('/login')->assertOk()->assertDontSee('value="password"', false)->assertDontSee('admin@sjrope.test')->assertDontSee('Demo');
    }

    public function test_the_first_admin_is_created_with_a_password_typed_by_the_owner(): void
    {
        $this->artisan('admin:create', ['email' => 'owner@example.test'])
            ->expectsQuestion('รหัสผ่าน (อย่างน้อย 12 ตัวอักษร)', 'a-long-example-password')
            ->expectsQuestion('พิมพ์รหัสผ่านอีกครั้ง', 'a-long-example-password')
            ->assertSuccessful();
        $admin = User::where('email', 'owner@example.test')->sole();
        $this->assertSame('super_admin', $admin->role);
        $this->assertTrue(Hash::check('a-long-example-password', $admin->password));

        $this->artisan('admin:create', ['email' => 'owner@example.test'])
            ->expectsQuestion('รหัสผ่าน (อย่างน้อย 12 ตัวอักษร)', 'another-example-password')
            ->expectsQuestion('พิมพ์รหัสผ่านอีกครั้ง', 'another-example-password')
            ->assertFailed();
        $this->assertTrue(Hash::check('a-long-example-password', $admin->fresh()->password));
    }

    public function test_the_first_admin_needs_a_long_password(): void
    {
        $this->artisan('admin:create', ['email' => 'owner@example.test'])
            ->expectsQuestion('รหัสผ่าน (อย่างน้อย 12 ตัวอักษร)', 'short')
            ->expectsQuestion('พิมพ์รหัสผ่านอีกครั้ง', 'short')
            ->assertFailed();
        $this->assertSame(0, User::count());
    }
}
