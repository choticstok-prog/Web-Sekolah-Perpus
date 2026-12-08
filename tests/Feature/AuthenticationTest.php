<?php

namespace Tests\Feature;

use App\Mail\EmailVerificationCodeMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
        $response->assertSee('Masuk ke Akun');
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = User::factory()->create([
            'email' => 'peminjam@example.com',
            'password' => bcrypt('password123'),
            'role' => 'peminjam',
        ]);

        $response = $this->post('/login', [
            'email' => 'peminjam@example.com',
            'password' => 'password123',
        ]);

        $this->assertAuthenticatedAs($user);
        $response->assertRedirect(route('catalog.index'));
    }

    public function test_admin_is_redirected_to_admin_dashboard_after_login(): void
    {
        $admin = User::factory()->create([
            'email' => 'admin@example.com',
            'password' => bcrypt('password123'),
            'role' => 'admin',
        ]);

        $response = $this->post('/login', [
            'email' => 'admin@example.com',
            'password' => 'password123',
        ]);

        $this->assertAuthenticatedAs($admin);
        $response->assertRedirect(route('admin.dashboard'));
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create([
            'email' => 'peminjam@example.com',
            'password' => bcrypt('password123'),
        ]);

        $this->post('/login', [
            'email' => 'peminjam@example.com',
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
        $response->assertSee('Daftar Anggota Perpustakaan');
    }

    public function test_verification_code_is_sent_from_choticstok_gmail(): void
    {
        Mail::fake();

        $response = $this->postJson(route('register.sendCode'), [
            'email' => 'budi@example.com',
            'name' => 'Budi Santoso',
        ]);

        $response->assertOk()
            ->assertJsonFragment([
                'retry_after' => 60,
            ]);

        Mail::assertSent(EmailVerificationCodeMail::class, function (EmailVerificationCodeMail $mail): bool {
            return $mail->hasTo('budi@example.com')
                && $mail->hasFrom('choticstok@gmail.com')
                && strlen($mail->code) === 6;
        });
    }

    public function test_verification_code_respects_cooldown(): void
    {
        Mail::fake();

        $this->postJson(route('register.sendCode'), [
            'email' => 'budi@example.com',
        ])->assertOk();

        $second = $this->postJson(route('register.sendCode'), [
            'email' => 'budi@example.com',
        ]);

        $second->assertStatus(429);
    }

    public function test_new_users_can_register_with_valid_verification_code(): void
    {
        Mail::fake();

        $capturedCode = null;
        $this->postJson(route('register.sendCode'), [
            'email' => 'budi@example.com',
            'name' => 'Budi Santoso',
        ])->assertOk();

        Mail::assertSent(EmailVerificationCodeMail::class, function (EmailVerificationCodeMail $mail) use (&$capturedCode): bool {
            $capturedCode = $mail->code;

            return true;
        });

        $response = $this->post('/register', [
            'name' => 'Budi Santoso',
            'email' => 'budi@example.com',
            'verification_code' => $capturedCode,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'phone' => '08123456789',
            'address' => 'Jakarta Barat',
        ]);

        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', [
            'email' => 'budi@example.com',
            'name' => 'Budi Santoso',
            'role' => 'peminjam',
        ]);
        $user = User::where('email', 'budi@example.com')->firstOrFail();
        $this->assertNotNull($user->email_verified_at);
        $response->assertRedirect(route('catalog.index'));
    }

    public function test_registration_fails_with_invalid_verification_code(): void
    {
        $response = $this->withSession([
            'email_verification_otp' => [
                'email' => 'budi@example.com',
                'code_hash' => Hash::make('123456'),
                'expires_at' => now()->addMinutes(10)->timestamp,
                'sent_at' => now()->timestamp,
            ],
        ])->post('/register', [
            'name' => 'Budi Santoso',
            'email' => 'budi@example.com',
            'verification_code' => '999999',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $response->assertSessionHasErrors('verification_code');
        $this->assertGuest();
    }

    public function test_registration_fails_with_expired_verification_code(): void
    {
        $response = $this->withSession([
            'email_verification_otp' => [
                'email' => 'budi@example.com',
                'code_hash' => Hash::make('123456'),
                'expires_at' => now()->subMinute()->timestamp,
                'sent_at' => now()->subMinutes(11)->timestamp,
            ],
        ])->post('/register', [
            'name' => 'Budi Santoso',
            'email' => 'budi@example.com',
            'verification_code' => '123456',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $response->assertSessionHasErrors('verification_code');
        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect(route('login'));
    }

    public function test_registration_fails_when_email_already_exists(): void
    {
        User::factory()->create([
            'email' => 'terdaftar@example.com',
        ]);

        $response = $this->post('/register', [
            'name' => 'User Lain',
            'email' => 'terdaftar@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertGuest();
    }
}
