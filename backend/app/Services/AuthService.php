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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthService
{
    public function __construct(
        protected OtpService $otpService,
        protected CloudinaryService $cloudinary,
        protected InstitutionDocumentService $documentService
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
     * Upload a verification or appeal document to Cloudinary and return its URL.
     */
    private function uploadVerificationDocument(UploadedFile $file, string $folder, string $failureMessage): string
    {
        $uploaded = $this->cloudinary->uploadDocument($file, $folder);
        if (! $uploaded || empty($uploaded['url'])) {
            throw ValidationException::withMessages([
                'document' => [$failureMessage],
            ]);
        }

        return (string) $uploaded['url'];
    }

    /**
     * Register an institution with verification document.
     *
     * @return array{message: string, token: null, user: array<string, mixed>}
     */
    public function registerInstitution(array $validated, UploadedFile $file): array
    {
        $documentPath = $this->uploadVerificationDocument(
            $file,
            'kolehiyohoo/institution_documents',
            'Failed to upload proof document. Please try again.'
        );
        $documentOriginalName = $file->getClientOriginalName();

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

        try {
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
        } catch (\Throwable $e) {
            $this->documentService->deletePath($documentPath);

            throw $e;
        }
    }

    /**
     * Authenticate a user and handle role verification.
     *
     * @return array{message: string, token: string, user: array<string, mixed>}
     */
    public function login(array $validated): array
    {
        $user = User::where('email', $validated['email'])->first();

        if (! $user || ! Hash::check($validated['password'], $user->hash_password)) {
            throw ValidationException::withMessages([
                'email' => ['Invalid credentials'],
            ]);
        }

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
        $previousAppeals = $institution->appeals()
            ->whereNotNull('document_path')
            ->get(['id', 'document_path']);

        $originalName = $file->getClientOriginalName();
        $path = $this->uploadVerificationDocument(
            $file,
            'kolehiyohoo/institution_appeals',
            'Failed to upload appeal document. Please try again.'
        );

        try {
            $result = DB::transaction(function () use ($institution, $appealReason, $path, $originalName) {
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
        } catch (\Throwable $e) {
            $this->documentService->deletePath($path);

            throw $e;
        }

        foreach ($previousAppeals as $oldAppeal) {
            if ($this->documentService->deletePath($oldAppeal->document_path)) {
                $oldAppeal->forceFill(['document_path' => null])->save();
            }
        }

        $result['institution'] = $institution->fresh(['appeals']);

        return $result;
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

        $frontendUrl = env('FRONTEND_URL', 'http://localhost:5173');
        $resetUrl = rtrim($frontendUrl, '/').'/#reset-password?token='.$token.'&email='.urlencode($email);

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

        // Revoke all existing sessions on password reset
        $user->tokens()->delete();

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
}
