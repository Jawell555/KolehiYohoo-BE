<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GoogleAuthService
{
    /**
     * Verify Google ID token and provision or log in the user.
     *
     * @return array{token: string, user: User}
     */
    public function verifyAndLogin(string $credential): array
    {
        $response = Http::get("https://oauth2.googleapis.com/tokeninfo?id_token={$credential}");

        if ($response->failed()) {
            throw ValidationException::withMessages(['credential' => ['Invalid Google Token.']]);
        }

        $payload = $response->json();
        $expectedClientId = config('services.google.client_id');

        if (! $expectedClientId) {
            throw ValidationException::withMessages(['credential' => ['Google authentication is not properly configured on server.']]);
        }

        if (($payload['aud'] ?? null) !== $expectedClientId) {
            throw ValidationException::withMessages(['credential' => ['Token audience mismatch.']]);
        }

        $isEmailVerified = ($payload['email_verified'] ?? false) === true || ($payload['email_verified'] ?? '') === 'true';
        if (! $isEmailVerified) {
            throw ValidationException::withMessages(['credential' => ['Google account email must be verified.']]);
        }

        $email = $payload['email'] ?? null;
        $googleId = $payload['sub'] ?? null;
        $fullName = trim($payload['name'] ?? 'Google User');
        $givenName = trim($payload['given_name'] ?? '');
        $familyName = trim($payload['family_name'] ?? '');

        if (! empty($givenName) && ! empty($familyName)) {
            $firstName = $givenName;
            $lastName = $familyName;
        } else {
            $parts = explode(' ', $fullName, 2);
            $firstName = $parts[0] ?: 'Google';
            $lastName = ! empty($parts[1]) ? trim($parts[1]) : 'User';
        }

        if (! $email || ! $googleId) {
            throw ValidationException::withMessages(['credential' => ['Incomplete Google Account Info.']]);
        }

        return DB::transaction(function () use ($email, $googleId, $firstName, $lastName) {
            $user = User::where('google_id', $googleId)
                ->orWhere('email', $email)
                ->first();

            if ($user) {
                if ($user->is_active === false) {
                    throw ValidationException::withMessages(['credential' => ['Your account has been deactivated. Please contact support.']]);
                }
                if ($user->google_id && $user->google_id !== $googleId) {
                    throw ValidationException::withMessages(['credential' => ['Email is already linked to a different Google account.']]);
                }
                if (! $user->google_id) {
                    $user->google_id = $googleId;
                }
                if (! $user->email_verified_at) {
                    $user->email_verified_at = now();
                }
                $user->save();
            } else {
                $user = User::create([
                    'google_id' => $googleId,
                    'email' => $email,
                    'hash_password' => Hash::make(Str::random(32)),
                    'role_id' => 1,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

                Student::create([
                    'user_id' => $user->id,
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                ]);
            }

            $user->load(['role', 'student', 'institution', 'admin']);
            $token = $user->createToken('auth_token')->plainTextToken;

            return [
                'token' => $token,
                'user' => $user,
            ];
        });
    }
}
