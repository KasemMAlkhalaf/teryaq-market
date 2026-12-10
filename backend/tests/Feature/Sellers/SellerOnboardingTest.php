<?php

namespace Tests\Feature\Sellers;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Modules\Sellers\Models\Seller;
use App\Modules\Sellers\Models\SellerDocument;
use App\Shared\Audit\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SellerOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private const APPLICATION = [
        'type' => 'company',
        'legal_name' => 'شركة الاختبار',
        'commercial_register_no' => 'CR-12345',
        'contact_phone' => '0933 123 456',
        'city' => 'دمشق',
        'address' => 'المزة',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        Storage::fake('media');
    }

    public function test_an_unconfirmed_phone_cannot_apply(): void
    {
        $user = User::factory()->unverified()->create();
        $user->assignRole(RoleName::Customer);

        $this->putJson('/api/v1/seller/application', self::APPLICATION, $this->asUser($user))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'phone_not_verified');
    }

    public function test_application_validation_needs_a_register_number_for_companies(): void
    {
        $user = $this->userWithRole(RoleName::Customer);

        $this->putJson('/api/v1/seller/application', [...self::APPLICATION, 'commercial_register_no' => ''], $this->asUser($user))
            ->assertStatus(422)
            ->assertJsonPath('error.details.commercial_register_no.0', 'رقم السجل التجاري مطلوب للشركات.');

        $this->putJson('/api/v1/seller/application', [...self::APPLICATION, 'type' => 'individual', 'commercial_register_no' => ''], $this->asUser($user))
            ->assertCreated();
    }

    public function test_the_full_onboarding_flow_from_application_to_first_store(): void
    {
        $applicant = $this->userWithRole(RoleName::Customer);
        $admin = $this->userWithRole(RoleName::Admin);

        // 1. Apply: pending, still only a customer, no seller dashboard.
        $this->getJson('/api/v1/seller/application', $this->asUser($applicant))->assertOk()->assertJsonPath('data', null);
        $this->putJson('/api/v1/seller/application', [...self::APPLICATION, 'legal_name' => '<b>شركة الاختبار</b>'], $this->asUser($applicant))
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.legal_name', 'شركة الاختبار') // tags stripped
            ->assertJsonPath('data.contact_phone', '+963933123456')
            ->assertJsonPath('data.commission_rate_bp', 800);
        $seller = Seller::firstOrFail();
        $this->getJson('/api/v1/seller/stores', $this->asUser($applicant))->assertForbidden();

        // 2. Approval needs at least one document.
        $this->postJson("/api/v1/admin/sellers/{$seller->id}/approve", [], $this->asUser($admin))
            ->assertStatus(422)->assertJsonPath('error.code', 'documents_required');

        // 3. Upload a document: private disk, random name, no path in the response.
        $upload = $this->post('/api/v1/seller/application/documents', [
            'type' => 'commercial_register',
            'file' => UploadedFile::fake()->createWithContent('../../سجلي.pdf', "%PDF-1.4\n%fake test pdf\n"),
        ], [...$this->asUser($applicant), 'Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.original_name', 'سجلي.pdf')
            ->assertJsonMissingPath('data.path')
            ->assertJsonMissingPath('data.disk');
        $document = SellerDocument::findOrFail($upload->json('data.id'));
        $this->assertMatchesRegularExpression("#^sellers/{$seller->id}/[0-9a-f-]{36}\\.pdf$#", $document->path);
        Storage::disk('private')->assertExists($document->path);
        Storage::disk('media')->assertMissing($document->path);

        // 4. Rejected with a reason, the applicant fixes and resubmits.
        $this->postJson("/api/v1/admin/sellers/{$seller->id}/reject", ['reason' => 'السجل غير واضح'], $this->asUser($admin))
            ->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.rejection_reason', 'السجل غير واضح');
        $this->putJson('/api/v1/seller/application', [...self::APPLICATION, 'address' => 'المزة، بناء 5'], $this->asUser($applicant))
            ->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.rejection_reason', null);

        // 5. Approved with a custom commission: the owner becomes a seller.
        $this->postJson("/api/v1/admin/sellers/{$seller->id}/approve", ['commission_rate_bp' => 650], $this->asUser($admin))
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.commission_rate_bp', 650)
            ->assertJsonPath('data.documents.0.status', 'accepted');
        $this->assertTrue($applicant->fresh()->hasRole(RoleName::Seller));

        // 6. Closed for editing, and the approved seller opens a store.
        $this->putJson('/api/v1/seller/application', self::APPLICATION, $this->asUser($applicant))
            ->assertStatus(409)->assertJsonPath('error.code', 'application_closed');
        $this->postJson('/api/v1/seller/stores', ['name' => 'متجر الاختبار', 'city' => 'دمشق'], $this->asUser($applicant))
            ->assertCreated()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.my_role', 'owner');

        $this->assertSame(
            ['seller.applied', 'seller.document_uploaded', 'seller.rejected', 'seller.resubmitted', 'seller.approved', 'store.created'],
            AuditLog::orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_uploads_are_checked_by_content_not_by_name(): void
    {
        $applicant = $this->userWithRole(RoleName::Customer);
        $headers = [...$this->asUser($applicant), 'Accept' => 'application/json'];
        $this->putJson('/api/v1/seller/application', self::APPLICATION, $headers)->assertCreated();

        // A script renamed to .pdf.
        $this->post('/api/v1/seller/application/documents', [
            'type' => 'id_card',
            'file' => UploadedFile::fake()->createWithContent('id.pdf', '<?php echo "hi"; ?>'),
        ], $headers)->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['file']]]);

        $this->post('/api/v1/seller/application/documents', [
            'type' => 'passport', // unknown type
            'file' => UploadedFile::fake()->image('id.jpg'),
        ], $headers)->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['type']]]);

        $this->post('/api/v1/seller/application/documents', [
            'type' => 'id_card',
            'file' => UploadedFile::fake()->image('id.png')->size(11 * 1024),
        ], $headers)->assertStatus(422);

        $this->post('/api/v1/seller/application/documents', [
            'type' => 'id_card',
            'file' => UploadedFile::fake()->image('id.png'),
        ], $headers)->assertCreated()->assertJsonPath('data.mime_type', 'image/png');
    }

    public function test_private_documents_are_only_streamed_to_reviewers_and_every_view_is_logged(): void
    {
        $applicant = $this->userWithRole(RoleName::Customer);
        $this->putJson('/api/v1/seller/application', self::APPLICATION, $this->asUser($applicant))->assertCreated();
        $id = $this->post('/api/v1/seller/application/documents', [
            'type' => 'commercial_register',
            'file' => UploadedFile::fake()->createWithContent('cr.pdf', "%PDF-1.4\nsecret content\n"),
        ], [...$this->asUser($applicant), 'Accept' => 'application/json'])->json('data.id');
        $seller = Seller::firstOrFail();
        $url = "/api/v1/admin/sellers/{$seller->id}/documents/{$id}/file";

        // The applicant, other sellers and support staff can't download it.
        $this->get($url, [...$this->asUser($applicant), 'Accept' => 'application/json'])->assertForbidden();
        $this->get($url, [...$this->asUser($this->userWithRole(RoleName::Support)), 'Accept' => 'application/json'])->assertForbidden();

        $admin = $this->userWithRole(RoleName::Admin);
        $response = $this->get($url, $this->asUser($admin))->assertOk();
        $this->assertSame("%PDF-1.4\nsecret content\n", $response->streamedContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));

        $view = AuditLog::where('action', 'seller.document_viewed')->firstOrFail();
        $this->assertSame($admin->id, $view->actor_id);

        // A document id under the wrong seller is not found.
        [, $otherSeller] = $this->approvedSeller(withStore: false);
        $this->get("/api/v1/admin/sellers/{$otherSeller->id}/documents/{$id}/file", [...$this->asUser($admin), 'Accept' => 'application/json'])->assertNotFound();
    }

    public function test_applicants_manage_only_their_own_documents_while_editable(): void
    {
        $applicant = $this->userWithRole(RoleName::Customer);
        $other = $this->userWithRole(RoleName::Customer);
        $this->putJson('/api/v1/seller/application', self::APPLICATION, $this->asUser($applicant))->assertCreated();
        $this->putJson('/api/v1/seller/application', [...self::APPLICATION, 'legal_name' => 'آخر'], $this->asUser($other))->assertCreated();
        $id = $this->post('/api/v1/seller/application/documents', [
            'type' => 'id_card',
            'file' => UploadedFile::fake()->image('id.jpg'),
        ], [...$this->asUser($applicant), 'Accept' => 'application/json'])->json('data.id');
        $path = SellerDocument::findOrFail($id)->path;

        $this->deleteJson("/api/v1/seller/application/documents/{$id}", [], $this->asUser($other))->assertNotFound();
        $this->deleteJson("/api/v1/seller/application/documents/{$id}", [], $this->asUser($applicant))->assertNoContent();
        Storage::disk('private')->assertMissing($path);
    }

    public function test_review_transitions_are_enforced(): void
    {
        [, $seller] = $this->approvedSeller(withStore: false);
        $admin = $this->userWithRole(RoleName::Admin);

        $this->postJson("/api/v1/admin/sellers/{$seller->id}/approve", [], $this->asUser($admin))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'invalid_transition')
            ->assertJsonPath('error.details.from', 'approved');
        $this->postJson("/api/v1/admin/sellers/{$seller->id}/reject", ['reason' => 'لا'], $this->asUser($admin))->assertStatus(422); // too short
        $this->postJson("/api/v1/admin/sellers/{$seller->id}/reinstate", [], $this->asUser($admin))->assertStatus(409);

        $this->postJson("/api/v1/admin/sellers/{$seller->id}/suspend", ['reason' => 'شكاوى متكررة'], $this->asUser($admin))
            ->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->postJson("/api/v1/admin/sellers/{$seller->id}/reinstate", [], $this->asUser($admin))
            ->assertOk()->assertJsonPath('data.status', 'approved');

        $this->patchJson("/api/v1/admin/sellers/{$seller->id}/commission", ['commission_rate_bp' => 10001], $this->asUser($admin))->assertStatus(422);
        $this->patchJson("/api/v1/admin/sellers/{$seller->id}/commission", ['commission_rate_bp' => 500], $this->asUser($admin))
            ->assertOk()->assertJsonPath('data.commission_rate_bp', 500);
        $this->patchJson("/api/v1/admin/sellers/{$seller->id}/commission", ['commission_rate_bp' => null], $this->asUser($admin))
            ->assertOk()->assertJsonPath('data.commission_rate_bp', 800);
    }

    public function test_the_review_queue_is_for_reviewers_only(): void
    {
        $applicant = $this->userWithRole(RoleName::Customer);
        $this->putJson('/api/v1/seller/application', self::APPLICATION, $this->asUser($applicant))->assertCreated();
        $this->approvedSeller(withStore: false);

        foreach ([RoleName::Customer, RoleName::Seller, RoleName::Support] as $role) {
            $this->getJson('/api/v1/admin/sellers', $this->asUser($this->userWithRole($role)))->assertForbidden();
        }

        $this->getJson('/api/v1/admin/sellers?status=pending', $this->asUser($this->userWithRole(RoleName::Admin)))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.legal_name', 'شركة الاختبار')
            ->assertJsonPath('data.0.owner.id', $applicant->id);
    }
}
