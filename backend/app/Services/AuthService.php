<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\Resources\UserResource;
use App\Mail\ResetPasswordMail;
use App\Models\Institution;
use App\Models\InstitutionAppeal;
use App\Models\Student;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthService
{
    public const DEFAULT_MAX_LOGIN_ATTEMPTS = 5;

    public const DEFAULT_LOGIN_LOCKOUT_MINUTES = 15;

    public function __construct(
        protected OtpService $otpService,
        protected CloudinaryService $cloudinary
    ) {}

    /**
     * Register a new student and dispatch OTP.
     *
     * @return array{message: string, requires_otp: bool, email: string}
     */
    public function registerStudent(array $validated): array
    {
        $payload = [
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'hash_password' => Hash::make($validated['password']),
            'role_id' => 1,
            'address' => $validated['address'] ?? null,
            'school_name' => $validated['school_name'] ?? null,
        ];

        $this->otpService->sendOtp($validated['email'], $validated['first_name'], $payload);

        return [
            'message' => 'Account details received! Please check your email for the verification code.',
            'requires_otp' => true,
            'email' => $validated['email'],
        ];
    }

    /**
     * Register an institution with verification document.
     *
     * @return array{message: string, token: null, user: array<string, mixed>}
     */
    public function registerInstitution(array $validated, UploadedFile $file): array
    {
        $documentOriginalName = $file->getClientOriginalName();
        $documentPath = $this->cloudinary->storePrivateDocument(
            $file,
            'institution_documents',
            'kolehiyohoo/institution_documents'
        );

        $password = $validated['password'] ?? Str::random(32);
        $institutionName = $validated['institution_name'] ?? $validated['school_name'] ?? 'Partner Institution';
        $contactNo = $validated['contact_no'] ?? $validated['phone'] ?? null;
        $address = $validated['address'] ?? $validated['notes'] ?? null;

        $firstName = $validated['first_name'] ?? null;
        $lastName = $validated['last_name'] ?? null;

        if (! $firstName && ! empty($validated['rep_name'])) {
            $parts = explode(' ', trim($validated['rep_name']), 2);
            $firstName = $parts[0];
            $lastName = $parts[1] ?? '';
        }

        return DB::transaction(function () use ($validated, $password, $institutionName, $contactNo, $address, $firstName, $lastName, $documentPath, $documentOriginalName) {
            $user = User::create([
                'email' => $validated['email'],
                'hash_password' => Hash::make($password),
                'role_id' => 2,
                'is_active' => true,
            ]);

            $institution = Institution::create([
                'user_id' => $user->id,
                'institution_name' => $institutionName,
                'contact_no' => $contactNo,
                'address' => $address,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'is_approved' => false,
                'status' => 'pending',
                'document_path' => $documentPath,
                'document_original_name' => $documentOriginalName,
            ]);

            return [
                'message' => 'Institution registered successfully. Your application and proof document are under review.',
                'token' => null,
                'user' => [
                    'id' => $user->id,
                    'email' => $user->email,
                    'role_id' => $user->role_id,
                    'role' => 'institution',
                    'name' => $institution->institution_name,
                    'institution' => $institution,
                ],
            ];
        });
    }

    /**
     * Authenticate a user and handle role verification.
     *
     * @return array{message: string, token: string, user: array<string, mixed>}
     */
    public function login(array $validated): array
    {
        $normalizedEmail = $this->normalizeEmail((string) ($validated['email'] ?? ''));
        $this->ensureNotLockedOut($normalizedEmail);

        $user = User::where('email', $validated['email'])->first();

        if (! $user || ! Hash::check($validated['password'], $user->hash_password)) {
            $this->recordFailedLoginAttempt($normalizedEmail);

            throw ValidationException::withMessages([
                'email' => ['Invalid email or password.'],
            ]);
        }

        $this->clearLoginAttempts($normalizedEmail);

        if ($user->is_active === false) {
            throw ValidationException::withMessages([
                'email' => ['This account has been deactivated. Please contact support.'],
            ]);
        }

        $user->load(['role', 'student', 'institution', 'admin']);
        $roleName = $user->role_name;

        // Enforce role matching if requested
        if (! empty($validated['role'])) {
            $expectedRole = strtolower($validated['role']);
            if (strtolower($roleName) !== $expectedRole) {
                $article = in_array(strtolower($roleName)[0], ['a', 'e', 'i', 'o', 'u'], true) ? 'an' : 'a';
                $e = ValidationException::withMessages([
                    'role' => ["This account is registered as {$article} {$roleName}."],
                ]);
                $e->status = 403;
                throw $e;
            }
        }

        if (! empty($validated['role_id'])) {
            $expectedRoleId = (int) $validated['role_id'];
            if ((int) $user->role_id !== $expectedRoleId) {
                $article = in_array(strtolower($roleName)[0], ['a', 'e', 'i', 'o', 'u'], true) ? 'an' : 'a';
                $e = ValidationException::withMessages([
                    'role_id' => ["This account is registered as {$article} {$roleName}."],
                ]);
                $e->status = 403;
                throw $e;
            }
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return [
            'message' => 'Login successful',
            'token' => $token,
            'user' => $this->formatUserData($user),
        ];
    }

    /**
     * Submit an appeal for a rejected institution.
     *
     * @return array{message: string, institution: Institution, appeal: InstitutionAppeal}
     */
    public function submitAppeal(Institution $institution, string $appealReason, UploadedFile $file): array
    {
        $originalName = $file->getClientOriginalName();
        $path = $this->cloudinary->storePrivateDocument(
            $file,
            'institution_appeals',
            'kolehiyohoo/institution_appeals'
        );

        return DB::transaction(function () use ($institution, $appealReason, $path, $originalName) {
            $institution->update([
                'status' => 'appealed',
                'is_approved' => false,
            ]);

            $appeal = InstitutionAppeal::create([
                'institution_id' => $institution->institution_id,
                'appeal_reason' => $appealReason,
                'document_path' => $path,
                'document_original_name' => $originalName,
                'status' => 'pending',
            ]);

            return [
                'message' => 'Appeal request submitted successfully. Our administration team will review your newly submitted document.',
                'institution' => $institution->fresh(['appeals']),
                'appeal' => $appeal,
            ];
        });
    }

    /**
     * Update user profile in database.
     *
     * @return array{user: array<string, mixed>}
     */
    public function updateProfile(User $user, array $validated): array
    {
        if (isset($validated['email']) && $validated['email'] !== $user->email) {
            // Require current password for standard email/password accounts
            $isGoogleUser = ! empty($user->google_id);

            if (! $isGoogleUser && ! empty($user->hash_password)) {
                $currentPassword = $validated['current_password'] ?? null;
                if (! $currentPassword || ! Hash::check((string) $currentPassword, (string) $user->hash_password)) {
                    throw ValidationException::withMessages(['current_password' => ['Current password is required to change email address.']]);
                }
            }

            if (User::where('email', $validated['email'])->where('id', '!=', $user->id)->exists()) {
                throw ValidationException::withMessages(['email' => ['This email address is already in use by another account.']]);
            }
            $user->email = $validated['email'];
            $user->email_verified_at = null;
        }

        if ($user->student) {
            $student = $user->student;
            if (isset($validated['first_name'])) {
                $student->first_name = $validated['first_name'];
            }
            if (isset($validated['last_name'])) {
                $student->last_name = $validated['last_name'];
            }
            if (isset($validated['address'])) {
                $student->address = $validated['address'];
            }
            if (isset($validated['school_name'])) {
                $student->school_name = $validated['school_name'];
            }
            $contact = $validated['contact_no'] ?? $validated['phone'] ?? null;
            if ($contact !== null) {
                $student->contact_no = $contact;
            }
            $student->save();
        }

        if ($user->institution) {
            $institution = $user->institution;
            if (isset($validated['institution_name'])) {
                $institution->institution_name = $validated['institution_name'];
            }
            if (isset($validated['first_name'])) {
                $institution->first_name = $validated['first_name'];
            }
            if (isset($validated['last_name'])) {
                $institution->last_name = $validated['last_name'];
            }
            if (isset($validated['address'])) {
                $institution->address = $validated['address'];
            }
            $contact = $validated['contact_no'] ?? $validated['phone'] ?? null;
            if ($contact !== null) {
                $institution->contact_no = $contact;
            }
            $institution->save();
        }

        $user->save();
        $user->load(['role', 'student', 'institution', 'admin']);

        return ['user' => $this->formatUserData($user)];
    }

    /**
     * Send forgot password email link.
     */
    public function sendForgotPassword(string $email): void
    {
        $user = User::where('email', $email)->first();
        if (! $user) {
            // Return quietly to prevent account enumeration
            return;
        }

        $token = Str::random(64);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            [
                'token' => Hash::make($token),
                'created_at' => Carbon::now(),
            ]
        );

        $frontendUrl = (string) config('app.frontend_url', 'http://localhost:5173');
        $resetUrl = rtrim($frontendUrl, '/') . '/#reset-password?token=' . $token . '&email=' . urlencode($email);

        Mail::to($user->email)->send(new ResetPasswordMail($resetUrl, $user->display_name));
    }

    /**
     * Verify reset token and reset password.
     *
     * @return array{token: string, user: array<string, mixed>}
     */
    public function resetPassword(string $token, string $email, string $password): array
    {
        $resetRecord = DB::table('password_reset_tokens')->where('email', $email)->first();

        if (! $resetRecord || ! Hash::check($token, $resetRecord->token)) {
            throw ValidationException::withMessages(['token' => ['Invalid or expired password reset token.']]);
        }

        if (Carbon::parse($resetRecord->created_at)->addMinutes((int) config('auth.passwords.users.expire', 60))->isPast()) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();
            throw ValidationException::withMessages(['token' => ['Password reset link has expired. Please request a new one.']]);
        }

        $user = User::where('email', $email)->first();
        if (! $user) {
            throw ValidationException::withMessages(['email' => ['User account not found.']]);
        }

        if ($user->is_active === false) {
            throw ValidationException::withMessages(['token' => ['Your account has been deactivated. Please contact support.']]);
        }

        $user->hash_password = Hash::make($password);
        $user->save();

        // Revoke all existing sessions and clear any active login lockout on password reset
        $user->tokens()->delete();
        $this->clearLoginAttempts($this->normalizeEmail($email));

        DB::table('password_reset_tokens')->where('email', $email)->delete();

        $user->load(['role', 'student', 'institution', 'admin']);
        $authToken = $user->createToken('auth_token')->plainTextToken;

        return [
            'token' => $authToken,
            'user' => $this->formatUserData($user),
        ];
    }

    /**
     * Format consistent user payload shape for API responses.
     *
     * @return array<string, mixed>
     */
    public function formatUserData(User $user): array
    {
        return (new UserResource($user))->resolve();
    }

    /**
     * Normalize email for consistent, case-insensitive lockout tracking.
     */
    protected function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    /**
     * Cache keys for tracking consecutive failed logins and active lockouts.
     *
     * @return array{attempts: string, lockout: string}
     */
    protected function loginLockoutKeys(string $normalizedEmail): array
    {
        $hash = hash('sha256', $normalizedEmail);

        return [
            'attempts' => "auth_login_attempts:{$hash}",
            'lockout' => "auth_login_lockout:{$hash}",
        ];
    }

    /**
     * Block login when an account is currently within its 15-minute lockout window.
     */
    protected function ensureNotLockedOut(string $normalizedEmail): void
    {
        $keys = $this->loginLockoutKeys($normalizedEmail);
        $lockedUntil = Cache::get($keys['lockout']);
        $nowTs = now()->getTimestamp();

        if ($lockedUntil !== null && (int) $lockedUntil > $nowTs) {
            $remainingSeconds = (int) $lockedUntil - $nowTs;
            $this->throwLockoutResponse($remainingSeconds);
        }

        if ($lockedUntil !== null) {
            Cache::forget($keys['lockout']);
        }
    }

    /**
     * Record a failed login attempt and trigger a 15-minute lockout on the 5th consecutive failure.
     */
    protected function recordFailedLoginAttempt(string $normalizedEmail): void
    {
        $maxAttempts = max(1, (int) config('auth.login_lockout.max_attempts', self::DEFAULT_MAX_LOGIN_ATTEMPTS));
        $lockoutSeconds = max(60, (int) config('auth.login_lockout.decay_minutes', self::DEFAULT_LOGIN_LOCKOUT_MINUTES) * 60);
        $keys = $this->loginLockoutKeys($normalizedEmail);
        $nowTs = now()->getTimestamp();

        $record = Cache::get($keys['attempts']);
        if (is_array($record) && isset($record['count'], $record['expires_at']) && (int) $record['expires_at'] > $nowTs) {
            $attempts = ((int) $record['count']) + 1;
            $windowExpiresAt = (int) $record['expires_at'];
        } else {
            $attempts = 1;
            $windowExpiresAt = $nowTs + $lockoutSeconds;
        }

        if ($attempts >= $maxAttempts) {
            $lockedUntil = $nowTs + $lockoutSeconds;
            Cache::put($keys['lockout'], $lockedUntil, $lockoutSeconds);
            Cache::forget($keys['attempts']);
            $this->throwLockoutResponse($lockoutSeconds);
        }

        Cache::put($keys['attempts'], [
            'count' => $attempts,
            'expires_at' => $windowExpiresAt,
        ], max(1, $windowExpiresAt - $nowTs));
    }

    /**
     * Clear failed login attempts and any active lockout for an account.
     */
    public function clearLoginAttempts(string $normalizedEmail): void
    {
        $keys = $this->loginLockoutKeys($normalizedEmail);
        Cache::forget($keys['attempts']);
        Cache::forget($keys['lockout']);
    }

    /**
     * Throw a standardized HTTP 429 response for locked accounts.
     */
    protected function throwLockoutResponse(int $remainingSeconds): never
    {
        $remainingMinutes = max(1, (int) ceil($remainingSeconds / 60));
        $unit = $remainingMinutes === 1 ? 'minute' : 'minutes';
        $message = "Too many failed login attempts. This account is temporarily locked. Please try again in {$remainingMinutes} {$unit}.";

        throw new HttpResponseException(response()->json([
            'message' => $message,
            'locked' => true,
            'retry_after' => $remainingSeconds,
            'errors' => [
                'email' => [$message],
            ],
        ], 429)->header('Retry-After', (string) $remainingSeconds));
    }
}
