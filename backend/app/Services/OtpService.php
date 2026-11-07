<?php

declare(strict_types=1);

namespace App\Services;

use App\Mail\SendOtpMail;
use App\Models\EmailOtp;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class OtpService
{
    /**
     * Send OTP email and save record with 10-minute expiry.
     */
    public function sendOtp(string $email, string $name = 'Student', ?array $payload = null): void
    {
        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        if ($payload === null) {
            $existing = EmailOtp::where('email', $email)->latest()->first();
            $payload = $existing?->payload;
        }

        EmailOtp::where('email', $email)->delete();

        EmailOtp::create([
            'email' => $email,
            'otp' => $otp,
            'payload' => $payload,
            'expires_at' => now()->addMinutes(10),
        ]);

        Mail::to($email)->send(new SendOtpMail($otp, $name));
    }

    /**
     * Verify OTP and complete registration or verification.
     *
     * @return array{message: string, token: string, user: User, status: int}
     */
    public function verifyOtp(string $email, string $otp): array
    {
        $attemptKey = 'otp_attempts_'.md5(strtolower($email));
        $attempts = (int) Cache::get($attemptKey, 0);

        if ($attempts >= 5) {
            EmailOtp::where('email', $email)->delete();
            throw ValidationException::withMessages(['otp' => ['Too many failed verification attempts. Please request a new verification code.']]);
        }

        $record = EmailOtp::where('email', $email)
            ->where('expires_at', '>', now())
            ->latest()
            ->first();

        if (! $record || ! hash_equals((string) $record->otp, (string) $otp)) {
            $newAttempts = $attempts + 1;
            Cache::put($attemptKey, $newAttempts, now()->addMinutes(15));
            $remaining = 5 - $newAttempts;

            if ($remaining <= 0) {
                if ($record) {
                    $record->delete();
                }
                throw ValidationException::withMessages(['otp' => ['Too many failed attempts. This code has been invalidated. Please request a new code.']]);
            }

            throw ValidationException::withMessages(['otp' => ["Invalid verification code. ({$remaining} attempts remaining)"]]);
        }

        Cache::forget($attemptKey);

        // Flow 1: Pending registration in payload (Student signup flow)
        if (! empty($record->payload)) {
            $payload = $record->payload;

            if (User::where('email', $email)->exists()) {
                $record->delete();
                throw ValidationException::withMessages(['email' => ['An account with this email already exists. Please log in.']]);
            }

            return DB::transaction(function () use ($email, $payload, $record) {
                $user = User::create([
                    'email' => $email,
                    'hash_password' => $payload['hash_password'],
                    'role_id' => $payload['role_id'] ?? 1,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

                Student::create([
                    'user_id' => $user->id,
                    'first_name' => $payload['first_name'],
                    'last_name' => $payload['last_name'],
                    'address' => $payload['address'] ?? null,
                    'school_name' => $payload['school_name'] ?? null,
                ]);

                $record->delete();
                $user->load(['role', 'student']);
                $token = $user->createToken('auth_token')->plainTextToken;

                return [
                    'message' => 'Email verified and account created successfully!',
                    'token' => $token,
                    'user' => $user,
                    'status' => 201,
                ];
            });
        }

        // Flow 2: Existing User verifying their email address
        $user = User::where('email', $email)->first();
        if (! $user) {
            throw ValidationException::withMessages(['email' => ['User not found.']]);
        }

        if ($user->is_active === false) {
            throw ValidationException::withMessages(['email' => ['Your account has been deactivated. Please contact support.']]);
        }

        $user->email_verified_at = now();
        $user->save();
        $record->delete();

        $user->load(['role', 'student']);
        $token = auth('sanctum')->check()
            ? (string) request()->bearerToken()
            : $user->createToken('auth_token')->plainTextToken;

        return [
            'message' => 'Email verified successfully!',
            'token' => $token,
            'user' => $user,
            'status' => 200,
        ];
    }

    /**
     * Resend verification code.
     */
    public function resendOtp(string $email): void
    {
        $pendingOtp = EmailOtp::where('email', $email)->latest()->first();
        $user = User::where('email', $email)->first();

        if (! $pendingOtp && ! $user) {
            // Return quietly to prevent account enumeration
            return;
        }

        $firstName = $pendingOtp?->payload['first_name'] ?? $user?->student?->first_name ?? 'Student';
        $this->sendOtp($email, $firstName, $pendingOtp?->payload);
    }
}
