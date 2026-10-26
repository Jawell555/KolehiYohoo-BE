<?php

namespace App\Http\Controllers;

use App\Mail\ResetPasswordMail;
use App\Mail\SendOtpMail;
use App\Models\EmailOtp;
use App\Models\Institution;
use App\Models\InstitutionAppeal;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function googleLogin(Request $request)
    {
        $request->validate([
            'credential' => 'required|string',
        ]);

        // Verify Google Token - Google Tokeninfo API
        $response = Http::get("https://oauth2.googleapis.com/tokeninfo?id_token={$request->credential}");

        if ($response->failed()) {
            return response()->json(['message' => 'Invalid Google Token.'], 401);
        }
        $payload = $response->json();

        // Verify audience matches client id
        $expectedClientId = config('services.google.client_id');

        if ($expectedClientId && ($payload['aud'] ?? null) !== $expectedClientId) {
            return response()->json(['message' => 'Token audience mismatch.'], 401);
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
            return response()->json(['message' => 'Incomplete Google Account Info.'], 400);
        }

        return DB::transaction(function () use ($email, $googleId, $firstName, $lastName) {
            // Check if user exists
            $user = User::where('google_id', $googleId)
                ->orWhere('email', $email)
                ->first();

            if ($user) {
                // If registered user but without google_id
                if (! $user->google_id) {
                    $user->google_id = $googleId;
                }
                // Google accounts are verified
                if (! $user->email_verified_at) {
                    $user->email_verified_at = now();
                }
                $user->save();
            } else {
                // New User Registration - Default Student Role
                $user = User::create([
                    'google_id' => $googleId,
                    'email' => $email,
                    'hash_password' => Hash::make(Str::random(32)), // Random secure password
                    'role_id' => 1,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

                // Create Default Student Profile
                Student::create([
                    'user_id' => $user->id,
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                ]);
            }

            $user->load(['role', 'student', 'institution', 'admin']);
            $token = $user->createToken('auth_token')->plainTextToken;

            return response()->json([
                'message' => 'Google sign-in successful',
                'token' => $token,
                'user' => [
                    'id' => $user->id,
                    'email' => $user->email,
                    'email_verified' => true,
                    'phone' => $user->student?->contact_no ?? $user->institution?->contact_no,
                    'role_id' => $user->role_id,
                    'role' => $user->role_name,
                    'name' => $user->display_name,
                    'student' => $user->student,
                    'institution' => $user->institution,
                    'admin' => $user->admin,
                ],
            ]);
        });
    }

    /**
     * Register a new user (Student or Institution).
     */
    public function register(Request $request)
    {
        $roleInput = strtolower($request->input('role', 'student'));

        if ($roleInput === 'institution') {
            return $this->registerInstitution($request);
        }

        return $this->registerStudent($request);
    }

    /**
     * Register a Student.
     */
    protected function registerStudent(Request $request)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email',
            'password' => 'required|string|min:6',
            'address' => 'nullable|string|max:500',
            'school_name' => 'nullable|string|max:255',
        ]);

        // Temporary registration payload - will only be saved into users & students upon OTP verification
        $payload = [
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'hash_password' => Hash::make($validated['password']),
            'role_id' => 1,
            'address' => $validated['address'] ?? null,
            'school_name' => $validated['school_name'] ?? null,
        ];

        // Send OTP Email and record payload in email_otps
        $this->sendOtp($validated['email'], $validated['first_name'], $payload);

        return response()->json([
            'message' => 'Account details received! Please check your email for the verification code.',
            'requires_otp' => true,
            'email' => $validated['email'],
        ], 200);
    }

    public function verifyOtp(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'otp' => 'required|string|size:6',
        ]);

        $record = EmailOtp::where('email', $validated['email'])
            ->where('expires_at', '>', now())
            ->latest()
            ->first();

        if (! $record || $record->otp !== $validated['otp']) {
            return response()->json([
                'message' => 'Invalid or expired verification code.',
            ], 422);
        }

        // Flow 1: Pending registration in payload (Student signup flow)
        if (! empty($record->payload)) {
            $payload = $record->payload;

            // Check if user was registered in the meantime
            if (User::where('email', $validated['email'])->exists()) {
                $record->delete();

                return response()->json([
                    'message' => 'An account with this email already exists. Please log in.',
                ], 422);
            }

            return DB::transaction(function () use ($validated, $payload, $record) {
                // 1. Create User
                $user = User::create([
                    'email' => $validated['email'],
                    'hash_password' => $payload['hash_password'],
                    'role_id' => $payload['role_id'] ?? 1,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

                // 2. Create Student profile
                $student = Student::create([
                    'user_id' => $user->id,
                    'first_name' => $payload['first_name'],
                    'last_name' => $payload['last_name'],
                    'address' => $payload['address'] ?? null,
                    'school_name' => $payload['school_name'] ?? null,
                ]);

                // 3. Delete used OTP record
                $record->delete();

                $user->load(['role', 'student']);
                $token = $user->createToken('auth_token')->plainTextToken;

                return response()->json([
                    'message' => 'Email verified and account created successfully!',
                    'token' => $token,
                    'user' => [
                        'id' => $user->id,
                        'email' => $user->email,
                        'email_verified' => true,
                        'role_id' => $user->role_id,
                        'role' => $user->role_name,
                        'name' => $user->display_name,
                        'student' => $student,
                    ],
                ], 201);
            });
        }

        // Flow 2: Existing User verifying their email address
        $user = User::where('email', $validated['email'])->first();
        if (! $user) {
            return response()->json([
                'message' => 'User not found.',
            ], 404);
        }

        $user->email_verified_at = now();
        $user->save();
        $record->delete();

        $user->load(['role', 'student']);
        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Email verified successfully!',
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'email' => $user->email,
                'email_verified' => true,
                'role_id' => $user->role_id,
                'role' => $user->role_name,
                'name' => $user->display_name,
                'student' => $user->student,
            ],
        ]);
    }

    public function resendOtp(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
        ]);

        $pendingOtp = EmailOtp::where('email', $validated['email'])->latest()->first();
        $user = User::where('email', $validated['email'])->first();

        if (! $pendingOtp && ! $user) {
            return response()->json([
                'message' => 'No registration or user found for this email.',
            ], 404);
        }

        $firstName = $pendingOtp?->payload['first_name'] ?? $user?->student?->first_name ?? 'Student';

        $this->sendOtp($validated['email'], $firstName, $pendingOtp?->payload);

        return response()->json([
            'message' => 'A new verification code has been sent to your email.',
        ]);
    }

    /**
     * Register an Institution.
     */
    protected function registerInstitution(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|string|email|max:255|unique:users,email',
            'password' => 'required|string|min:8',
            'school_name' => 'nullable|string|max:255',
            'institution_name' => 'nullable|string|max:255',
            'rep_name' => 'nullable|string|max:255',
            'first_name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:50',
            'contact_no' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:500',
            'notes' => 'nullable|string|max:500',
            'document' => 'required_without_all:proof_document,proof_file,file|file|mimes:pdf,png,jpg,jpeg|max:10240',
            'proof_document' => 'nullable|file|mimes:pdf,png,jpg,jpeg|max:10240',
            'proof_file' => 'nullable|file|mimes:pdf,png,jpg,jpeg|max:10240',
            'file' => 'nullable|file|mimes:pdf,png,jpg,jpeg|max:10240',
        ], [
            'document.required_without_all' => 'A proof document (PDF, PNG, or JPG) is required.',
            'document.mimes' => 'The proof document must be a PDF, PNG, JPG, or JPEG file.',
            'document.max' => 'The proof document may not exceed 10MB in size.',
            'proof_document.mimes' => 'The proof document must be a PDF, PNG, JPG, or JPEG file.',
            'proof_document.max' => 'The proof document may not exceed 10MB in size.',
            'proof_file.mimes' => 'The proof document must be a PDF, PNG, JPG, or JPEG file.',
            'proof_file.max' => 'The proof document may not exceed 10MB in size.',
            'file.mimes' => 'The proof document must be a PDF, PNG, JPG, or JPEG file.',
            'file.max' => 'The proof document may not exceed 10MB in size.',
        ]);

        $file = $request->file('document')
            ?? $request->file('proof_document')
            ?? $request->file('proof_file')
            ?? $request->file('file');

        if (! $file) {
            throw ValidationException::withMessages([
                'document' => ['A PDF proof document is required.'],
            ]);
        }

        $documentOriginalName = $file->getClientOriginalName();
        $documentPath = $file->store('institution_documents', 'public');

        // Generate random secure password if not provided in verification request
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
            // Institution role is role_id = 2
            $roleId = 2;

            $user = User::create([
                'email' => $validated['email'],
                'hash_password' => Hash::make($password),
                'role_id' => $roleId,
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

            return response()->json([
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
            ], 201);
        });
    }

    /**
     * Submit an appeal request for a rejected institution (public or credentials-based).
     */
    public function submitAppeal(Request $request)
    {
        $request->validate([
            'email' => 'required_without:user_id|nullable|email',
            'password' => 'required_without:user_id|nullable|string',
            'appeal_reason' => 'required_without:reason|nullable|string|min:5|max:2000',
            'reason' => 'nullable|string|min:5|max:2000',
            'document' => 'required_without_all:appeal_document,proof_document,file|file|mimes:pdf,png,jpg,jpeg|max:10240',
            'appeal_document' => 'nullable|file|mimes:pdf,png,jpg,jpeg|max:10240',
            'proof_document' => 'nullable|file|mimes:pdf,png,jpg,jpeg|max:10240',
            'file' => 'nullable|file|mimes:pdf,png,jpg,jpeg|max:10240',
        ], [
            'document.required_without_all' => 'An updated PDF / JPG / PNG document is required for the appeal request.',
            'document.mimes' => 'The appeal document must be a PDF / JPG / PNG file.',
            'document.max' => 'The appeal document may not exceed 10MB in size.',
            'appeal_document.mimes' => 'The appeal document must be a PDF / JPG / PNG file.',
            'appeal_document.max' => 'The appeal document may not exceed 10MB in size.',
            'proof_document.mimes' => 'The appeal document must be a PDF / JPG / PNG file.',
            'proof_document.max' => 'The appeal document may not exceed 10MB in size.',
            'file.mimes' => 'The appeal document must be a PDF / JPG / PNG file.',
            'file.max' => 'The appeal document may not exceed 10MB in size.',
            'appeal_reason.required_without' => 'Please provide a reason or explanation for your appeal.',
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
            throw ValidationException::withMessages([
                'document' => ['An updated PDF document is required for your appeal.'],
            ]);
        }

        $appealReason = $request->input('appeal_reason') ?? $request->input('reason');
        $originalName = $file->getClientOriginalName();
        $path = $file->store('institution_appeals', 'public');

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

            return response()->json([
                'message' => 'Appeal request submitted successfully. Our administration team will review your newly submitted document.',
                'institution' => $institution->fresh(['appeals']),
                'appeal' => $appeal,
            ], 200);
        });
    }

    /**
     * Log in specifically as a Student.
     */
    public function loginStudent(Request $request)
    {
        $request->merge(['role' => 'student', 'role_id' => 1]);

        return $this->login($request);
    }

    /**
     * Log in specifically as an Institution.
     */
    public function loginInstitution(Request $request)
    {
        $request->merge(['role' => 'institution', 'role_id' => 2]);

        return $this->login($request);
    }

    /**
     * Log in specifically as an Admin.
     */
    public function loginAdmin(Request $request)
    {
        $request->merge(['role' => 'admin', 'role_id' => 3]);

        return $this->login($request);
    }

    /**
     * Log in user (handles Student, Institution, Admin).
     */
    public function login(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|string|email',
            'password' => 'required|string',
            'role' => 'nullable|string',
            'role_id' => 'nullable|integer',
        ]);

        $user = User::where('email', $validated['email'])->first();

        if (! $user || ! Hash::check($validated['password'], $user->hash_password)) {
            return response()->json([
                'message' => 'Invalid credentials',
            ], 401);
        }

        if ($user->is_active === false) {
            return response()->json([
                'message' => 'This account has been deactivated. Please contact support.',
            ], 403);
        }

        $user->load(['role', 'student', 'institution', 'admin']);
        $roleName = $user->role_name;

        // Check if pending institution approval
        // if ($roleName === 'institution' && $user->institution && !$user->institution->is_approved) {
        //     return response()->json([
        //         'message' => 'Your institution account is pending verification and approval by administrators.',
        //     ], 403);
        // }

        // Enforce role matching if a specific role or role_id was requested
        if (! empty($validated['role'])) {
            $expectedRole = strtolower($validated['role']);
            if (strtolower($roleName) !== $expectedRole) {
                $article = in_array(strtolower($roleName)[0], ['a', 'e', 'i', 'o', 'u']) ? 'an' : 'a';

                return response()->json([
                    'message' => "This account is registered as {$article} {$roleName}.",
                    'role_mismatch' => true,
                    'actual_role' => $roleName,
                    'expected_role' => $expectedRole,
                ], 403);
            }
        }

        if (! empty($validated['role_id'])) {
            $expectedRoleId = (int) $validated['role_id'];
            if ((int) $user->role_id !== $expectedRoleId) {
                $article = in_array(strtolower($roleName)[0], ['a', 'e', 'i', 'o', 'u']) ? 'an' : 'a';

                return response()->json([
                    'message' => "This account is registered as {$article} {$roleName}.",
                    'role_mismatch' => true,
                    'actual_role' => $roleName,
                ], 403);
            }
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Login successful',
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'email' => $user->email,
                'email_verified' => ! is_null($user->email_verified_at),
                'phone' => $user->student?->contact_no ?? $user->institution?->contact_no,
                'role_id' => $user->role_id,
                'role' => $roleName,
                'name' => $user->display_name,
                'student' => $user->student,
                'institution' => $user->institution,
                'admin' => $user->admin,
            ],
        ]);
    }

    /**
     * Get authenticated user profile.
     */
    public function me(Request $request)
    {
        $user = $request->user()->load(['role', 'student', 'institution', 'admin']);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'email' => $user->email,
                'email_verified' => ! is_null($user->email_verified_at),
                'phone' => $user->student?->contact_no ?? $user->institution?->contact_no,
                'role_id' => $user->role_id,
                'role' => $user->role_name,
                'name' => $user->display_name,
                'student' => $user->student,
                'institution' => $user->institution,
                'admin' => $user->admin,
            ],
        ]);
    }

    /**
     * Update authenticated user profile in the database.
     */
    public function updateProfile(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        // Only validate email uniqueness if email was actually submitted and changed
        $rules = [
            'first_name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'address' => 'nullable|string|max:500',
            'school_name' => 'nullable|string|max:255',
            'contact_no' => ['nullable', 'string', 'regex:/^09[0-9]{9}$/'],
            'phone' => ['nullable', 'string', 'regex:/^09[0-9]{9}$/'],
            'institution_name' => 'nullable|string|max:255',
        ];

        $messages = [
            'contact_no.regex' => 'Enter a valid phone number!',
            'phone.regex' => 'Enter a valid phone number!',
        ];

        if ($request->filled('email') && strtolower($request->email) !== strtolower($user->email)) {
            $rules['email'] = 'required|string|email|max:255|unique:users,email,'.$user->id;
        }

        $validated = $request->validate($rules, $messages);

        // Update email on users table if changed
        if (! empty($validated['email']) && strtolower($validated['email']) !== strtolower($user->email)) {
            $user->email = $validated['email'];
            $user->email_verified_at = null; // Re-verification required
            $user->save();
        }

        // Update student profile directly on students table
        $student = $user->student;
        if ($user->role_id == 1 || $student) {
            $studentData = [];
            if (isset($validated['first_name'])) {
                $studentData['first_name'] = $validated['first_name'];
            }
            if (isset($validated['last_name'])) {
                $studentData['last_name'] = $validated['last_name'];
            }
            if (isset($validated['address'])) {
                $studentData['address'] = $validated['address'];
            }
            if (isset($validated['school_name'])) {
                $studentData['school_name'] = $validated['school_name'];
            }
            if (isset($validated['contact_no'])) {
                $studentData['contact_no'] = $validated['contact_no'];
            } elseif (isset($validated['phone'])) {
                $studentData['contact_no'] = $validated['phone'];
            }

            if (! empty($studentData)) {
                if ($student) {
                    $student->update($studentData);
                } else {
                    $student = Student::create(array_merge(['user_id' => $user->id], $studentData));
                    $user->setRelation('student', $student);
                }
            }
        }

        // Update institution profile directly on institutions table if applicable
        $institution = $user->institution;
        if ($user->role_id == 2 || $institution) {
            $instData = [];
            if (isset($validated['institution_name'])) {
                $instData['institution_name'] = $validated['institution_name'];
            }
            if (isset($validated['first_name'])) {
                $instData['first_name'] = $validated['first_name'];
            }
            if (isset($validated['last_name'])) {
                $instData['last_name'] = $validated['last_name'];
            }
            if (isset($validated['address'])) {
                $instData['address'] = $validated['address'];
            }
            if (isset($validated['contact_no'])) {
                $instData['contact_no'] = $validated['contact_no'];
            } elseif (isset($validated['phone'])) {
                $instData['contact_no'] = $validated['phone'];
            }

            if (! empty($instData)) {
                if ($institution) {
                    $institution->update($instData);
                } else {
                    $institution = Institution::create(array_merge(['user_id' => $user->id], $instData));
                    $user->setRelation('institution', $institution);
                }
            }
        }

        return response()->json([
            'message' => 'Profile updated successfully',
            'user' => [
                'id' => $user->id,
                'email' => $user->email,
                'email_verified' => ! is_null($user->email_verified_at),
                'phone' => $student?->contact_no ?? $institution?->contact_no,
                'role_id' => $user->role_id,
                'role' => $user->role_name,
                'name' => $user->display_name,
                'student' => $student,
                'institution' => $institution,
                'admin' => $user->admin,
            ],
        ]);
    }

    /**
     * Change account password in users table.
     */
    public function changePassword(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $validated = $request->validate([
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:6',
        ]);

        if (! Hash::check($validated['current_password'], $user->hash_password)) {
            return response()->json([
                'message' => 'Current password does not match our records.',
            ], 422);
        }

        $user->hash_password = Hash::make($validated['new_password']);
        $user->save();

        return response()->json([
            'message' => 'Password updated successfully in database.',
        ]);
    }

    /**
     * Verify email and record timestamp in users table.
     */
    public function verifyEmail(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $user->email_verified_at = now();
        $user->save();

        return response()->json([
            'message' => 'Email verified successfully',
            'email_verified_at' => $user->email_verified_at,
        ]);
    }

    /**
     * Logout and revoke tokens.
     */
    public function logout(Request $request)
    {
        if ($request->user() && $request->user()->currentAccessToken()) {
            $request->user()->currentAccessToken()->delete();
        }

        return response()->json([
            'message' => 'Logout successful',
        ]);
    }

    protected function sendOtp(string $email, string $name = 'Student', ?array $payload = null)
    {
        // Generate 6-Digit OTP
        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        // If payload is not passed (e.g., during resend), keep the existing payload
        if ($payload === null) {
            $existing = EmailOtp::where('email', $email)->latest()->first();
            $payload = $existing?->payload;
        }

        // Clear old OTP for this email
        EmailOtp::where('email', $email)->delete();

        // Save new OTP with 10 mins expiry and payload
        EmailOtp::create([
            'email' => $email,
            'otp' => $otp,
            'payload' => $payload,
            'expires_at' => now()->addMinutes(10),
        ]);

        // Send email immediately
        Mail::to($email)->send(new SendOtpMail($otp, $name));
    }

    // Handle sending the password reset link email.
    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email|exists:users,email',
        ], ['email.exists' => 'No account found with this email address.']);

        $user = User::where('email', $validated['email'])->first();

        // Generate token
        $token = Str::random(64);

        // Save or update in password_reset_tokens table
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $validated['email']],
            [
                'token' => Hash::make($token),
                'created_at' => Carbon::now(),
            ]
        );

        // Build frontend reset url
        $frontendUrl = env('FRONTEND_URL', 'http://localhost:5173');
        $resetUrl = rtrim($frontendUrl, '/').'/#reset-password?token='.$token.'&email='.urlencode($validated['email']);

        Mail::to($user->email)->send(new ResetPasswordMail($resetUrl, $user->display_name));

        return response()->json([
            'message' => 'Password reset link sent to your email address.',
        ], 200);
    }

    // Reset password, verify token, and automatically log the user in.
    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email|exists:users,email',
            'token' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $resetRecord = DB::table('password_reset_tokens')->where('email', $validated['email'])->first();

        // Check existence and expiration 60mins
        if (! $resetRecord || ! Hash::check($validated['token'], $resetRecord->token)) {
            return response()->json(['message' => 'Invalid or expired password reset token.'], 422);
        }

        if (Carbon::parse($resetRecord->created_at)->addMinutes(60)->isPast()) {
            DB::table('password_reset_tokens')->where('email', $validated['email'])->delete();

            return response()->json(['message' => 'Password reset link has expired. Please request a new one.'], 422);
        }

        // Update user password and remove used token
        $user = User::where('email', $validated['email'])->first();
        $user->hash_password = Hash::make($validated['password']);
        $user->save();

        DB::table('password_reset_tokens')->where('email', $validated['email'])->delete();

        // Load relationships and generate sanctum token for auto-login

        $user->load(['role', 'student', 'institution', 'admin']);
        $authToken = $user->createToken('auth_token')->plainTextToken;
        $roleName = $user->role_name;

        return response()->json([
            'message' => 'Password has been reset successfully. Logging you in...',
            'token' => $authToken,
            'user' => [
                'id' => $user->id,
                'email' => $user->email,
                'email_verified' => ! is_null($user->email_verified_at),
                'phone' => $user->student?->contact_no ?? $user->institution?->contact_no,
                'role_id' => $user->role_id,
                'role' => $roleName,
                'name' => $user->display_name,
                'student' => $user->student,
                'institution' => $user->institution,
                'admin' => $user->admin,
            ],
        ], 200);
    }
}
