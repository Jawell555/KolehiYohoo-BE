<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class AuthSecuritySafeguardsTest extends TestCase
{
    private User $studentUser;

    private string $password = 'CorrectPass123!';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->studentUser = User::create([
            'email' => 'student_lockout_'.uniqid().'@kolehiyoohoo.test',
            'hash_password' => Hash::make($this->password),
            'role_id' => 1,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        Student::create([
            'user_id' => $this->studentUser->id,
            'first_name' => 'Test',
            'last_name' => 'Student',
        ]);
    }

    public function test_five_consecutive_failed_logins_lock_account_for_fifteen_minutes(): void
    {
        // Attempts 1 to 4 return generic 422 error
        for ($i = 1; $i <= 4; $i++) {
            $response = $this->postJson('/api/student/login', [
                'email' => $this->studentUser->email,
                'password' => 'WrongPassword1!',
            ]);

            $response->assertStatus(422)
                ->assertJsonPath('errors.email.0', 'Invalid email or password.');
        }

        // 5th consecutive failed attempt triggers 15-minute lockout (HTTP 429)
        $fifth = $this->postJson('/api/student/login', [
            'email' => $this->studentUser->email,
            'password' => 'WrongPassword1!',
        ]);

        $fifth->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('locked', true)
            ->assertJsonFragment(['message' => 'Too many failed login attempts. This account is temporarily locked. Please try again in 15 minutes.']);

        // Even with the correct password (and uppercase email / different login route), account stays locked
        $duringLockout = $this->postJson('/api/login', [
            'email' => strtoupper($this->studentUser->email),
            'password' => $this->password,
        ]);

        $duringLockout->assertStatus(429)
            ->assertJsonPath('locked', true);

        // After 15 minutes have elapsed, valid credentials succeed
        $this->travel(15)->minutes();
        $this->travel(1)->seconds();

        $afterLockout = $this->postJson('/api/student/login', [
            'email' => $this->studentUser->email,
            'password' => $this->password,
        ]);

        $afterLockout->assertStatus(200)
            ->assertJsonStructure(['token', 'user']);
    }

    public function test_successful_login_resets_failed_attempt_counter(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/student/login', [
                'email' => $this->studentUser->email,
                'password' => 'WrongPassword1!',
            ])->assertStatus(422);
        }

        // Successful sign-in on 5th try resets counter
        $this->postJson('/api/student/login', [
            'email' => $this->studentUser->email,
            'password' => $this->password,
        ])->assertStatus(200);

        // Next 4 failed attempts should again return 422, not immediate 429
        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/student/login', [
                'email' => $this->studentUser->email,
                'password' => 'WrongPassword1!',
            ])->assertStatus(422);
        }
    }

    public function test_failed_attempts_expire_after_fifteen_minute_window(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/student/login', [
                'email' => $this->studentUser->email,
                'password' => 'WrongPassword1!',
            ])->assertStatus(422);
        }

        // Move past the 15-minute failure window
        $this->travel(16)->minutes();

        // Next failure starts a fresh window (attempt 1 of 5), not locked
        $this->postJson('/api/student/login', [
            'email' => $this->studentUser->email,
            'password' => 'WrongPassword1!',
        ])->assertStatus(422);
    }

    public function test_nonexistent_email_also_triggers_lockout_to_prevent_enumeration(): void
    {
        $unknownEmail = 'nonexistent_'.uniqid().'@kolehiyoohoo.test';

        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/login', [
                'email' => $unknownEmail,
                'password' => 'WrongPassword1!',
            ])->assertStatus(422);
        }

        $this->postJson('/api/login', [
            'email' => $unknownEmail,
            'password' => 'WrongPassword1!',
        ])->assertStatus(429)
            ->assertJsonPath('locked', true);
    }

    public function test_password_reset_clears_active_login_lockout(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/student/login', [
                'email' => $this->studentUser->email,
                'password' => 'WrongPassword1!',
            ]);
        }

        $this->postJson('/api/student/login', [
            'email' => $this->studentUser->email,
            'password' => $this->password,
        ])->assertStatus(429);

        $resetToken = Str::random(64);
        DB::table('password_reset_tokens')->insert([
            'email' => $this->studentUser->email,
            'token' => Hash::make($resetToken),
            'created_at' => now(),
        ]);

        $newPassword = 'NewSecurePassword99!';
        $this->postJson('/api/reset-password', [
            'token' => $resetToken,
            'email' => $this->studentUser->email,
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ])->assertStatus(200);

        $this->postJson('/api/student/login', [
            'email' => $this->studentUser->email,
            'password' => $newPassword,
        ])->assertStatus(200);
    }

    public function test_sanctum_token_stays_active_with_activity_and_revokes_after_thirty_minutes_inactivity(): void
    {
        $loginResponse = $this->postJson('/api/student/login', [
            'email' => $this->studentUser->email,
            'password' => $this->password,
        ])->assertStatus(200);

        $plainTextToken = (string) $loginResponse->json('token');
        $tokenId = (int) explode('|', $plainTextToken, 2)[0];

        // 20 minutes later: still within 30-minute sliding inactivity window
        $this->travel(20)->minutes();
        $this->app['auth']->forgetGuards();

        $this->withToken($plainTextToken)
            ->getJson('/api/user')
            ->assertStatus(200)
            ->assertJsonPath('user.email', $this->studentUser->email);

        // Another 20 minutes later (40 minutes since login, 20 minutes since last activity): still valid!
        $this->travel(20)->minutes();
        $this->app['auth']->forgetGuards();

        $this->withToken($plainTextToken)
            ->getJson('/api/user')
            ->assertStatus(200);

        // Now idle for 30 continuous minutes -> token must be invalidated server-side
        $this->travel(30)->minutes();
        $this->app['auth']->forgetGuards();

        $expiredResponse = $this->withToken($plainTextToken)
            ->getJson('/api/user');

        $expiredResponse->assertStatus(401)
            ->assertJsonPath('code', 'SESSION_INACTIVE_TIMEOUT')
            ->assertJsonPath('message', 'Your session has expired due to 30 minutes of inactivity. Please sign in again.');

        // Verify token was permanently deleted from personal_access_tokens
        $this->assertNull(PersonalAccessToken::find($tokenId));

        // Subsequent replay also fails with 401
        $this->app['auth']->forgetGuards();
        $this->withToken($plainTextToken)
            ->getJson('/api/user')
            ->assertStatus(401);
    }
}
