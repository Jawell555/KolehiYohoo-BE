<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ChangePasswordRequest;
use App\Http\Requests\ForgotPasswordRequest;
use App\Http\Requests\GoogleLoginRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterInstitutionRequest;
use App\Http\Requests\RegisterStudentRequest;
use App\Http\Requests\ResetPasswordRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Requests\VerifyOtpRequest;
use App\Models\User;
use App\Services\AuthService;
use App\Services\GoogleAuthService;
use App\Services\OtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(
        protected AuthService $authService,
        protected OtpService $otpService,
        protected GoogleAuthService $googleAuthService
    ) {}

    /**
     * Sign in or register via Google Token.
     */
    public function googleLogin(GoogleLoginRequest $request): JsonResponse
    {
        $result = $this->googleAuthService->verifyAndLogin($request->validated('credential'));

        return response()->json([
            'message' => 'Google sign-in successful',
            'token' => $result['token'],
            'user' => $this->authService->formatUserData($result['user']),
        ]);
    }

    /**
     * Route registration requests to student or institution workflows.
     */
    public function register(Request $request): JsonResponse
    {
        $role = strtolower($request->input('role', 'student'));

        if ($role === 'institution') {
            $formRequest = app(RegisterInstitutionRequest::class);
            $file = $formRequest->file('document')
                ?? $formRequest->file('proof_document')
                ?? $formRequest->file('proof_file')
                ?? $formRequest->file('file');

            if (! $file) {
                throw ValidationException::withMessages(['document' => ['A PDF proof document is required.']]);
            }

            $res = $this->authService->registerInstitution($formRequest->validated(), $file);

            return response()->json($res, 201);
        }

        $formRequest = app(RegisterStudentRequest::class);
        $res = $this->authService->registerStudent($formRequest->validated());

        return response()->json($res, 200);
    }

    /**
     * Verify email OTP code for signup or verification.
     */
    public function verifyOtp(VerifyOtpRequest $request): JsonResponse
    {
        $res = $this->otpService->verifyOtp(
            $request->validated('email'),
            $request->validated('otp')
        );

        return response()->json([
            'message' => $res['message'],
            'token' => $res['token'],
            'user' => $this->authService->formatUserData($res['user']),
        ], $res['status']);
    }

    /**
     * Resend verification OTP email.
     */
    public function resendOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|string|email|max:255',
        ]);

        $this->otpService->resendOtp($validated['email']);

        return response()->json([
            'message' => 'A new verification code has been sent to your email.',
        ]);
    }

    /**
     * Authenticate student.
     */
    public function loginStudent(LoginRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $validated['role'] = 'student';
        $validated['role_id'] = 1;

        return response()->json($this->authService->login($validated));
    }

    /**
     * Authenticate institution.
     */
    public function loginInstitution(LoginRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $validated['role'] = 'institution';
        $validated['role_id'] = 2;

        return response()->json($this->authService->login($validated));
    }

    /**
     * Authenticate admin.
     */
    public function loginAdmin(LoginRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $validated['role'] = 'admin';
        $validated['role_id'] = 3;

        return response()->json($this->authService->login($validated));
    }

    /**
     * General login endpoint.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        return response()->json($this->authService->login($request->validated()));
    }

    /**
     * Authenticated user profile.
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load(['role', 'student', 'institution', 'admin']);

        return response()->json([
            'user' => $this->authService->formatUserData($user),
        ]);
    }

    /**
     * Update user profile.
     */
    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $res = $this->authService->updateProfile($user, $request->validated());

        return response()->json($res);
    }

    /**
     * Change user password.
     */
    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        if (! Hash::check($request->validated('current_password'), $user->hash_password)) {
            return response()->json(['message' => 'Current password does not match our records.'], 422);
        }

        $user->hash_password = Hash::make($request->validated('new_password'));
        $user->save();

        // Revoke all other active sessions so older/stolen tokens cannot survive password change
        $currentToken = $request->user()->currentAccessToken();
        if ($currentToken) {
            $user->tokens()->where('id', '!=', $currentToken->id)->delete();
        } else {
            $user->tokens()->delete();
        }

        return response()->json(['message' => 'Password updated successfully in database.']);
    }

    /**
     * Send email verification code to authenticated user.
     */
    public function sendEmailVerification(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        if ($user->email_verified_at) {
            return response()->json(['message' => 'Email is already verified.'], 400);
        }

        $name = $user->student?->first_name ?? $user->institution?->first_name ?? 'User';
        $this->otpService->sendOtp($user->email, $name);

        return response()->json([
            'message' => 'Verification code sent to your email address.',
        ]);
    }

    /**
     * Verify user email using expiring OTP challenge.
     */
    public function verifyEmail(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $request->validate([
            'otp' => ['required', 'string', 'size:6'],
        ]);

        $this->otpService->verifyOtp($user->email, (string) $request->input('otp'));

        return response()->json([
            'message' => 'Email verified successfully',
            'email_verified_at' => $user->fresh()->email_verified_at,
        ]);
    }

    /**
     * Log out current user by revoking active Sanctum token.
     */
    public function logout(Request $request): JsonResponse
    {
        if ($request->user() && $request->user()->currentAccessToken()) {
            $request->user()->currentAccessToken()->delete();
        }

        return response()->json(['message' => 'Logout successful']);
    }

    /**
     * Request forgot password email link.
     */
    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $this->authService->sendForgotPassword($request->validated('email'));

        return response()->json([
            'message' => 'If an account exists with that email address, a password reset link has been sent.',
        ], 200);
    }

    /**
     * Reset user password using token.
     */
    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $res = $this->authService->resetPassword(
            $request->validated('token'),
            $request->validated('email'),
            $request->validated('password')
        );

        return response()->json([
            'message' => 'Password has been reset successfully. Logging you in...',
            'token' => $res['token'],
            'user' => $res['user'],
        ], 200);
    }

    /**
     * Submit an appeal request for a rejected institution.
     */
    public function submitAppeal(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required_without:user_id|nullable|string|email|max:255',
            'password' => 'required_without:user_id|nullable|string|max:64',
            'appeal_reason' => 'required_without:reason|nullable|string|min:5|max:2000',
            'reason' => 'nullable|string|min:5|max:2000',
            'document' => 'required_without_all:appeal_document,proof_document,file|file|mimes:pdf,png,jpg,jpeg|max:10240',
        ]);

        $user = $request->user();
        if (! $user && $request->filled('email')) {
            $user = User::where('email', $request->email)->first();
            if (! $user || ! Hash::check($request->password, $user->hash_password)) {
                return response()->json(['message' => 'Invalid email or password.'], 401);
            }
        }

        if (! $user) {
            return response()->json(['message' => 'Authentication required or invalid credentials.'], 401);
        }

        $institution = $user->institution;
        if (! $institution) {
            return response()->json(['message' => 'No institution record found for this account.'], 404);
        }

        if ($institution->is_approved) {
            return response()->json(['message' => 'This institution account is already approved.'], 400);
        }

        if ($institution->status !== 'rejected') {
            return response()->json([
                'message' => 'Only rejected applications are eligible to submit an appeal.',
                'current_status' => $institution->status,
            ], 400);
        }

        $file = $request->file('document')
            ?? $request->file('appeal_document')
            ?? $request->file('proof_document')
            ?? $request->file('file');

        if (! $file) {
            throw ValidationException::withMessages(['document' => ['An updated PDF document is required for your appeal.']]);
        }

        $appealReason = $request->input('appeal_reason') ?? $request->input('reason');
        $res = $this->authService->submitAppeal($institution, $appealReason, $file);

        return response()->json($res, 200);
    }
}
