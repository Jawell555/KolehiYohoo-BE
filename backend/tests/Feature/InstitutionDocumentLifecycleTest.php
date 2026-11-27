<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\InstitutionAppeal;
use App\Models\User;
use App\Services\AuthService;
use App\Services\CloudinaryService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class InstitutionDocumentLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.cloudinary.cloud_name' => 'demo-cloud',
            'services.cloudinary.api_key' => 'demo-key',
            'services.cloudinary.api_secret' => 'demo-secret',
        ]);
    }

    public function test_cloudinary_delete_by_url_handles_image_and_raw_pdf_assets(): void
    {
        Http::fake([
            'https://api.cloudinary.com/v1_1/demo-cloud/image/destroy' => Http::response(['result' => 'ok'], 200),
            'https://api.cloudinary.com/v1_1/demo-cloud/raw/destroy' => Http::response(['result' => 'ok'], 200),
        ]);

        $cloudinary = app(CloudinaryService::class);

        $this->assertTrue($cloudinary->deleteByUrl('https://res.cloudinary.com/demo-cloud/image/upload/v1700000000/kolehiyohoo/institution_documents/proof.png'));
        $this->assertTrue($cloudinary->deleteByUrl('https://res.cloudinary.com/demo-cloud/raw/upload/v1700000001/kolehiyohoo/institution_appeals/appeal.pdf'));

        Http::assertSent(function ($request) {
            return $request->url() === 'https://api.cloudinary.com/v1_1/demo-cloud/image/destroy'
                && $request['public_id'] === 'kolehiyohoo/institution_documents/proof';
        });

        Http::assertSent(function ($request) {
            return $request->url() === 'https://api.cloudinary.com/v1_1/demo-cloud/raw/destroy'
                && $request['public_id'] === 'kolehiyohoo/institution_appeals/appeal.pdf';
        });
    }

    public function test_submit_appeal_keeps_initial_doc_and_latest_appeal_while_deleting_older_appeals(): void
    {
        Http::fake([
            'https://api.cloudinary.com/v1_1/demo-cloud/auto/upload' => Http::response([
                'secure_url' => 'https://res.cloudinary.com/demo-cloud/image/upload/v2/kolehiyohoo/institution_appeals/latest.png',
                'public_id' => 'kolehiyohoo/institution_appeals/latest',
                'resource_type' => 'image',
            ], 200),
            'https://api.cloudinary.com/v1_1/demo-cloud/image/destroy' => Http::response(['result' => 'ok'], 200),
        ]);

        $user = User::create([
            'email' => 'appeal_lifecycle_'.uniqid().'@kolehiyohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 2,
            'is_active' => true,
        ]);

        $institution = Institution::create([
            'user_id' => $user->id,
            'institution_name' => 'Lifecycle Academy',
            'first_name' => 'Ana',
            'last_name' => 'Reyes',
            'is_approved' => false,
            'status' => 'rejected',
            'document_path' => 'https://res.cloudinary.com/demo-cloud/image/upload/v1/kolehiyohoo/institution_documents/initial.png',
            'document_original_name' => 'initial.png',
            'rejected_at' => now(),
        ]);

        $oldAppeal = InstitutionAppeal::create([
            'institution_id' => $institution->institution_id,
            'appeal_reason' => 'First appeal reason',
            'document_path' => 'https://res.cloudinary.com/demo-cloud/image/upload/v1/kolehiyohoo/institution_appeals/old_appeal.png',
            'document_original_name' => 'old_appeal.png',
            'status' => 'rejected',
        ]);

        $authService = app(AuthService::class);
        $file = UploadedFile::fake()->create('latest.png', 100, 'image/png');

        $result = $authService->submitAppeal($institution, 'Updated accreditation document attached.', $file);

        $this->assertSame(
            'https://res.cloudinary.com/demo-cloud/image/upload/v1/kolehiyohoo/institution_documents/initial.png',
            $institution->fresh()->document_path
        );
        $this->assertNull($oldAppeal->fresh()->document_path);
        $this->assertSame(
            'https://res.cloudinary.com/demo-cloud/image/upload/v2/kolehiyohoo/institution_appeals/latest.png',
            $result['appeal']->document_path
        );

        Http::assertSent(function ($request) {
            return $request->url() === 'https://api.cloudinary.com/v1_1/demo-cloud/image/destroy'
                && $request['public_id'] === 'kolehiyohoo/institution_appeals/old_appeal';
        });
    }

    public function test_permanent_institution_rejection_deletes_cloudinary_documents(): void
    {
        Mail::fake();
        Http::fake([
            'https://api.cloudinary.com/v1_1/demo-cloud/image/destroy' => Http::response(['result' => 'ok'], 200),
            'https://api.cloudinary.com/v1_1/demo-cloud/raw/destroy' => Http::response(['result' => 'ok'], 200),
        ]);

        $admin = User::create([
            'email' => 'admin_doc_del_'.uniqid().'@kolehiyohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 3,
            'is_active' => true,
        ]);

        $instUser = User::create([
            'email' => 'inst_doc_del_'.uniqid().'@kolehiyohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 2,
            'is_active' => true,
        ]);

        $institution = Institution::create([
            'user_id' => $instUser->id,
            'institution_name' => 'Delete Me College',
            'first_name' => 'Leo',
            'last_name' => 'Cruz',
            'is_approved' => false,
            'status' => 'appealed',
            'document_path' => 'https://res.cloudinary.com/demo-cloud/image/upload/v1/kolehiyohoo/institution_documents/init_del.png',
        ]);

        InstitutionAppeal::create([
            'institution_id' => $institution->institution_id,
            'appeal_reason' => 'Appeal doc',
            'document_path' => 'https://res.cloudinary.com/demo-cloud/raw/upload/v1/kolehiyohoo/institution_appeals/appeal_del.pdf',
            'status' => 'pending',
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/admin/institutions/{$institution->institution_id}/reject", [
                'permanent' => true,
                'reason' => 'Duplicate or invalid institution submission.',
            ]);

        $response->assertOk();
        $this->assertDatabaseMissing('institutions', ['institution_id' => $institution->institution_id]);

        Http::assertSent(fn ($req) => $req['public_id'] === 'kolehiyohoo/institution_documents/init_del');
        Http::assertSent(fn ($req) => $req['public_id'] === 'kolehiyohoo/institution_appeals/appeal_del.pdf');
    }

    public function test_stale_rejected_documents_older_than_30_days_are_cleaned_up(): void
    {
        Http::fake([
            'https://api.cloudinary.com/v1_1/demo-cloud/image/destroy' => Http::response(['result' => 'ok'], 200),
            'https://api.cloudinary.com/v1_1/demo-cloud/raw/destroy' => Http::response(['result' => 'ok'], 200),
        ]);

        $staleUser = User::create([
            'email' => 'stale_'.uniqid().'@kolehiyohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 2,
            'is_active' => true,
        ]);
        $staleInst = Institution::create([
            'user_id' => $staleUser->id,
            'institution_name' => 'Stale Rejected School',
            'is_approved' => false,
            'status' => 'rejected',
            'rejected_at' => now()->subDays(31),
            'document_path' => 'https://res.cloudinary.com/demo-cloud/image/upload/v1/kolehiyohoo/institution_documents/stale_init.png',
        ]);
        $staleAppeal = InstitutionAppeal::create([
            'institution_id' => $staleInst->institution_id,
            'appeal_reason' => 'Old rejected appeal',
            'document_path' => 'https://res.cloudinary.com/demo-cloud/raw/upload/v1/kolehiyohoo/institution_appeals/stale_appeal.pdf',
            'status' => 'rejected',
        ]);

        $recentUser = User::create([
            'email' => 'recent_'.uniqid().'@kolehiyohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 2,
            'is_active' => true,
        ]);
        $recentInst = Institution::create([
            'user_id' => $recentUser->id,
            'institution_name' => 'Recent Rejected School',
            'is_approved' => false,
            'status' => 'rejected',
            'rejected_at' => now()->subDays(10),
            'document_path' => 'https://res.cloudinary.com/demo-cloud/image/upload/v1/kolehiyohoo/institution_documents/recent_init.png',
        ]);

        $approvedUser = User::create([
            'email' => 'approved_'.uniqid().'@kolehiyohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 2,
            'is_active' => true,
        ]);
        $approvedInst = Institution::create([
            'user_id' => $approvedUser->id,
            'institution_name' => 'Approved School',
            'is_approved' => true,
            'status' => 'approved',
            'rejected_at' => now()->subDays(45),
            'document_path' => 'https://res.cloudinary.com/demo-cloud/image/upload/v1/kolehiyohoo/institution_documents/approved_init.png',
        ]);

        $this->artisan('institutions:cleanup-stale-docs', ['--days' => 30])
            ->assertExitCode(0);

        $this->assertNull($staleInst->fresh()->document_path);
        $this->assertNull($staleAppeal->fresh()->document_path);
        $this->assertNotNull($recentInst->fresh()->document_path);
        $this->assertNotNull($approvedInst->fresh()->document_path);

        Http::assertSent(fn ($req) => $req['public_id'] === 'kolehiyohoo/institution_documents/stale_init');
        Http::assertSent(fn ($req) => $req['public_id'] === 'kolehiyohoo/institution_appeals/stale_appeal.pdf');
        Http::assertNotSent(fn ($req) => ($req['public_id'] ?? '') === 'kolehiyohoo/institution_documents/recent_init');
        Http::assertNotSent(fn ($req) => ($req['public_id'] ?? '') === 'kolehiyohoo/institution_documents/approved_init');
    }
}
