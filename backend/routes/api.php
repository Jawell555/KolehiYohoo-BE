<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CourseController;
use App\Http\Controllers\CourseProgramRequestController;
use App\Http\Controllers\InstitutionPortalController;
use App\Http\Controllers\RequirementTypeController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SavedUniversityController;
use App\Http\Controllers\SchoolRouteController;
use App\Http\Controllers\UniversityController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:10,1')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/verify-otp', [AuthController::class, 'verifyOtp']);
    Route::post('/resend-otp', [AuthController::class, 'resendOtp'])->middleware('throttle:2,1,resend_otp'); // limit resend otp to 2 per minute per IP
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/auth/google', [AuthController::class, 'googleLogin']);
    Route::post('/student/login', [AuthController::class, 'loginStudent']);
    Route::post('/institution/login', [AuthController::class, 'loginInstitution']);
    Route::post('/admin/login', [AuthController::class, 'loginAdmin']);
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:3,1,forgot_password');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1,reset_password');
});

// Public School Directory Routes
Route::get('/universities', [UniversityController::class, 'index']);
Route::get('/universities/{id}', [UniversityController::class, 'show'])->whereNumber('id');
Route::get('/universities/{id}/routes', [SchoolRouteController::class, 'index'])->whereNumber('id');
Route::get('/universities/{id}/saved-courses', [UniversityController::class, 'savedCourses'])->whereNumber('id');
Route::get('/courses', [CourseController::class, 'index']);
Route::get('/requirement-types', [RequirementTypeController::class, 'adminIndex']);

// Reviews Routes (Read is public; writes require active authenticated student)
Route::get('/universities/{id}/reviews', [ReviewController::class, 'index'])->whereNumber('id');
Route::post('/universities/{id}/reviews', [ReviewController::class, 'store'])
    ->whereNumber('id')
    ->middleware(['auth:sanctum', 'active', 'role:student', 'throttle:6,1']);
Route::post('/reviews/{id}/helpful', [ReviewController::class, 'helpful'])
    ->whereNumber('id')
    ->middleware(['auth:sanctum', 'active', 'throttle:15,1']);

// Course Interest (Requires active authenticated student)
Route::post('/universities/{id}/courses/{courseId}/interest', [UniversityController::class, 'toggleCourseInterest'])
    ->whereNumber('id')
    ->whereNumber('courseId')
    ->middleware(['auth:sanctum', 'active', 'role:student']);

// Authenticated Routes
Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('/user', [AuthController::class, 'me']);
    Route::match(['post', 'put'], '/user/profile', [AuthController::class, 'updateProfile']);
    Route::post('/user/password', [AuthController::class, 'changePassword'])->middleware('throttle:6,1');
    Route::post('/user/send-email-verification', [AuthController::class, 'sendEmailVerification'])->middleware('throttle:3,1');
    Route::post('/user/verify-email', [AuthController::class, 'verifyEmail'])->middleware('throttle:6,1');
    Route::post('/logout', [AuthController::class, 'logout']);

    // School Routes Management (Admin or owning Institution)
    Route::post('/universities/{id}/routes', [SchoolRouteController::class, 'store'])->whereNumber('id');
    Route::put('/school-routes/{routeId}', [SchoolRouteController::class, 'update'])->whereNumber('routeId');
    Route::delete('/school-routes/{routeId}', [SchoolRouteController::class, 'destroy'])->whereNumber('routeId');

    // Saved Schools (students only)
    Route::middleware('role:student')->group(function () {
        Route::get('/saved-universities', [SavedUniversityController::class, 'index']);
        Route::post('/saved-universities/{id}', [SavedUniversityController::class, 'store'])->whereNumber('id');
        Route::delete('/saved-universities/{id}', [SavedUniversityController::class, 'destroy'])->whereNumber('id');
    });

    Route::middleware('role:admin')->prefix('admin')->group(function () {
        Route::get('/stats', [AdminController::class, 'stats']);
        Route::get('/students', [AdminController::class, 'students']);
        Route::get('/institutions', [AdminController::class, 'institutions']);
        Route::patch('/users/{id}/toggle-status', [AdminController::class, 'toggleUserStatus'])->whereNumber('id');
        Route::get('/pending-institutions', [AdminController::class, 'pendingInstitutions']);
        Route::patch('/institutions/{id}/approve', [AdminController::class, 'approveInstitution'])->whereNumber('id');
        Route::match(['patch', 'delete'], '/institutions/{id}/reject', [AdminController::class, 'rejectInstitution'])->whereNumber('id');
        Route::get('/institutions/{id}/document', [AdminController::class, 'viewDocument'])->whereNumber('id');
        Route::get('/institutions/{id}/appeal-document', [AdminController::class, 'viewAppealDocument'])->whereNumber('id');
        Route::post('/universities', [AdminController::class, 'createUniversity']);
        Route::delete('/universities/{id}', [AdminController::class, 'deleteUniversity'])->whereNumber('id');
        Route::put('/universities/{id}', [AdminController::class, 'updateUniversity'])->whereNumber('id');
        Route::post('/universities/{id}/sync-reviews', [ReviewController::class, 'syncReviews'])->whereNumber('id');
        Route::post('/sync-all-reviews', [ReviewController::class, 'syncAllReviews']);
        Route::get('/pending-universities', [AdminController::class, 'pendingUniversities']);
        Route::patch('/universities/{id}/approve', [AdminController::class, 'approvePendingUniversity'])->whereNumber('id');
        Route::match(['patch', 'delete'], '/universities/{id}/reject', [AdminController::class, 'rejectPendingUniversity'])->whereNumber('id');
        Route::get('/courses', [CourseController::class, 'adminIndex']);
        Route::get('/course-program-requests', [CourseProgramRequestController::class, 'index']);
        Route::patch('/course-program-requests/{id}/approve', [CourseProgramRequestController::class, 'approve'])->whereNumber('id');
        Route::patch('/course-program-requests/{id}/reject', [CourseProgramRequestController::class, 'reject'])->whereNumber('id');
        Route::get('/course-categories', [CourseController::class, 'categories']);
        Route::post('/courses/bulk', [CourseController::class, 'bulkStore']);
        Route::post('/courses', [CourseController::class, 'store']);
        Route::put('/courses/{id}', [CourseController::class, 'update'])->whereNumber('id');
        Route::delete('/courses/{id}', [CourseController::class, 'destroy'])->whereNumber('id');
        Route::get('/requirement-types', [RequirementTypeController::class, 'adminIndex']);
        Route::post('/requirement-types', [RequirementTypeController::class, 'store']);
        Route::put('/requirement-types/{id}', [RequirementTypeController::class, 'update'])->whereNumber('id');
        Route::delete('/requirement-types/{id}', [RequirementTypeController::class, 'destroy'])->whereNumber('id');
    });

    // Institution Portal Routes
    Route::middleware('role:institution')->prefix('institution')->group(function () {
        Route::get('/verification-status', [InstitutionPortalController::class, 'verificationStatus']);
        Route::post('/appeal', [InstitutionPortalController::class, 'submitAppeal']);
        Route::get('/my-schools', [InstitutionPortalController::class, 'mySchools']);
        Route::get('/my-schools/{id}/analytics', [InstitutionPortalController::class, 'universityAnalytics'])
            ->whereNumber('id');
        Route::delete('/my-schools/{id}', [InstitutionPortalController::class, 'deleteUniversity'])
            ->whereNumber('id');
        Route::put('/my-school', [InstitutionPortalController::class, 'updateSchool']);
        Route::post('/my-school/courses/bulk', [CourseProgramRequestController::class, 'storeForInstitution']);
        Route::post('/my-school/courses', [InstitutionPortalController::class, 'addCourse']);
        Route::delete('/my-school/courses/{courseId}', [InstitutionPortalController::class, 'removeCourse'])->whereNumber('courseId');
        Route::post('/my-school/requirements', [InstitutionPortalController::class, 'addRequirement']);
        Route::delete('/my-school/requirements/{reqTypeId}', [InstitutionPortalController::class, 'removeRequirement'])->whereNumber('reqTypeId');
        Route::post('/university', [InstitutionPortalController::class, 'requestAddUniversity']);
    });
});
