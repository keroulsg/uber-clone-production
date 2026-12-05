<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Captain documents: upload, submit, admin review, the captain hearing back, and re-submitting
 * after a rejection. This is the path the platform owner walks to approve a captain.
 */
class DriverVerificationFlowTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;

    protected User $driverUser;

    protected Driver $driver;

    private const DOCUMENT_TYPES = ['license_front', 'license_back', 'identity_front', 'identity_back', 'criminal_record'];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->adminUser = User::factory()->create(['is_active' => true]);
        $this->adminUser->roles()->attach(Role::findOrCreate('admin')->id);

        $this->driverUser = User::factory()->create(['is_active' => true]);
        $this->driverUser->roles()->attach(Role::findOrCreate('driver')->id);
        $this->driver = Driver::create([
            'user_id' => $this->driverUser->id,
            'status' => 'pending',
            'is_approved' => false,
            'is_verified' => false,
            'is_active' => true,
        ]);
    }

    private function uploadAllDocuments(): void
    {
        foreach (self::DOCUMENT_TYPES as $type) {
            $this->actingAs($this->driverUser, 'sanctum')
                ->postJson('/api/v1/driver/documents', [
                    'type' => $type,
                    'file' => UploadedFile::fake()->image($type.'.jpg', 800, 600),
                ])
                ->assertOk();
        }
    }

    public function test_captain_uploads_and_submits_documents_for_review(): void
    {
        $this->uploadAllDocuments();

        $this->driver->refresh();
        $this->assertNotNull($this->driver->license_front_image);
        $this->assertNotNull($this->driver->criminal_record);
        // Uploading alone does not put an unsubmitted captain in the review queue.
        $this->assertNull($this->driver->verification_document);

        $this->actingAs($this->driverUser, 'sanctum')
            ->postJson('/api/v1/driver/submit-verification')
            ->assertOk();

        $this->driver->refresh();
        $this->assertSame('pending_review', $this->driver->verification_document['status']);
        $this->assertNotEmpty($this->driver->verification_document['submitted_at']);
    }

    public function test_submit_requires_all_five_documents(): void
    {
        $this->actingAs($this->driverUser, 'sanctum')
            ->postJson('/api/v1/driver/documents', [
                'type' => 'license_front',
                'file' => UploadedFile::fake()->image('license.jpg'),
            ])
            ->assertOk();

        $this->actingAs($this->driverUser, 'sanctum')
            ->postJson('/api/v1/driver/submit-verification')
            ->assertStatus(422);
    }

    public function test_admin_sees_the_captains_waiting_for_review(): void
    {
        $this->uploadAllDocuments();
        $this->actingAs($this->driverUser, 'sanctum')->postJson('/api/v1/driver/submit-verification')->assertOk();

        // Someone who never submitted must not clutter the queue.
        Driver::factory()->create(['user_id' => User::factory()->create()->id, 'status' => 'pending']);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/admin/drivers?verification=pending')
            ->assertOk();

        $response->assertJsonPath('data.meta.pending_verification', 1);
        $response->assertJsonPath('data.meta.total', 1);
        $response->assertJsonPath('data.data.0.driver.id', (string) $this->driver->id);
        $response->assertJsonPath('data.data.0.driver.verificationDocument.status', 'pending_review');
    }

    public function test_admin_driver_list_filters_by_status_and_search(): void
    {
        $other = Driver::factory()->create([
            'user_id' => User::factory()->create(['name' => 'Ahmed Farouk', 'phone' => '01000000001'])->id,
            'status' => 'approved',
            'is_approved' => true,
        ]);

        $approved = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/admin/drivers?status=approved')
            ->assertOk();
        $approved->assertJsonPath('data.meta.total', 1);
        $approved->assertJsonPath('data.data.0.driver.id', (string) $other->id);

        $searched = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/admin/drivers?q=Ahmed')
            ->assertOk();
        $searched->assertJsonPath('data.meta.total', 1);
        $searched->assertJsonPath('data.data.0.driver.id', (string) $other->id);

        // status=all is what the web sends for "everyone".
        $all = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/admin/drivers?status=all')
            ->assertOk();
        $all->assertJsonPath('data.meta.total', 2);
    }

    public function test_admin_approve_records_the_decision_and_tells_the_captain(): void
    {
        $this->uploadAllDocuments();
        $this->actingAs($this->driverUser, 'sanctum')->postJson('/api/v1/driver/submit-verification')->assertOk();

        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson("/api/v1/admin/drivers/{$this->driver->id}/approve")
            ->assertOk();

        $this->driver->refresh();
        $this->assertSame('approved', $this->driver->status);
        $this->assertTrue($this->driver->is_approved);
        $this->assertSame('approved', $this->driver->verification_document['status']);
        $this->assertSame($this->adminUser->id, $this->driver->verification_document['reviewed_by']);
        $this->assertNotEmpty($this->driver->verification_document['reviewed_at']);
        $this->assertNull($this->driver->verification_document['rejection_reason']);

        $notice = Notification::where('notifiable_id', $this->driverUser->id)
            ->where('type', 'driver_verification_approved')
            ->first();
        $this->assertNotNull($notice, 'the captain is told the documents were approved');

        // An approved captain can go online.
        $this->actingAs($this->driverUser, 'sanctum')
            ->postJson('/api/v1/driver/toggle-online')
            ->assertOk();
    }

    public function test_admin_reject_sends_the_reason_to_the_captain_and_keeps_them_offline(): void
    {
        $this->uploadAllDocuments();
        $this->actingAs($this->driverUser, 'sanctum')->postJson('/api/v1/driver/submit-verification')->assertOk();

        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson("/api/v1/admin/drivers/{$this->driver->id}/reject", [
                'reason' => 'The license photo is blurred, send a clear one.',
            ])
            ->assertOk();

        $this->driver->refresh();
        $this->assertSame('rejected', $this->driver->status);
        $this->assertFalse($this->driver->is_approved);
        $this->assertSame('rejected', $this->driver->verification_document['status']);
        $this->assertSame('The license photo is blurred, send a clear one.', $this->driver->verification_document['rejection_reason']);

        $notice = Notification::where('notifiable_id', $this->driverUser->id)
            ->where('type', 'driver_verification_rejected')
            ->first();
        $this->assertNotNull($notice, 'the captain is told why');
        $this->assertStringContainsString('blurred', (string) $notice->data['message']);

        $audit = AuditLog::where('event', 'document_rejected')->where('target_id', $this->driver->id)->first();
        $this->assertNotNull($audit);
        $this->assertSame('The license photo is blurred, send a clear one.', $audit->metadata['reason']);

        // A rejected captain cannot start work.
        $this->actingAs($this->driverUser, 'sanctum')
            ->postJson('/api/v1/driver/toggle-online')
            ->assertStatus(403);
    }

    public function test_captain_sees_the_reason_on_their_profile(): void
    {
        $this->driver->update([
            'status' => 'rejected',
            'verification_document' => [
                'status' => 'rejected',
                'submitted_at' => now()->toIso8601String(),
                'reviewed_at' => now()->toIso8601String(),
                'rejection_reason' => 'Send the back of the national ID.',
            ],
        ]);

        $this->actingAs($this->driverUser, 'sanctum')
            ->getJson('/api/v1/driver/profile')
            ->assertOk()
            ->assertJsonPath('data.verificationDocument.status', 'rejected')
            ->assertJsonPath('data.verificationDocument.rejection_reason', 'Send the back of the national ID.');
    }

    public function test_a_rejected_captain_uploading_again_returns_to_the_queue(): void
    {
        $this->driver->update([
            'status' => 'rejected',
            'verification_document' => [
                'status' => 'rejected',
                'reviewed_at' => now()->toIso8601String(),
                'rejection_reason' => 'Blurred license.',
            ],
        ]);

        $this->actingAs($this->driverUser, 'sanctum')
            ->postJson('/api/v1/driver/documents', [
                'type' => 'license_front',
                'file' => UploadedFile::fake()->image('license-clear.jpg'),
            ])
            ->assertOk();

        $this->driver->refresh();
        $this->assertSame('pending_review', $this->driver->verification_document['status']);
        $this->assertNull($this->driver->verification_document['rejection_reason']);

        $queue = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/admin/drivers?verification=pending')
            ->assertOk();
        $queue->assertJsonPath('data.meta.total', 1);
    }

    public function test_a_new_document_from_an_approved_captain_is_flagged_but_does_not_take_them_offline(): void
    {
        $this->driver->update([
            'status' => 'approved',
            'is_approved' => true,
            'verification_document' => ['status' => 'approved', 'reviewed_at' => now()->toIso8601String()],
        ]);

        $this->actingAs($this->driverUser, 'sanctum')
            ->postJson('/api/v1/driver/documents', [
                'type' => 'criminal_record',
                'file' => UploadedFile::fake()->image('record.jpg'),
            ])
            ->assertOk();

        $this->driver->refresh();
        $this->assertSame('approved', $this->driver->verification_document['status']);
        $this->assertNotEmpty($this->driver->verification_document['documents_updated_at']);
        $this->assertTrue($this->driver->is_approved);
    }

    public function test_only_an_admin_can_approve_or_reject(): void
    {
        $this->actingAs($this->driverUser, 'sanctum')
            ->postJson("/api/v1/admin/drivers/{$this->driver->id}/approve")
            ->assertStatus(403);

        $this->actingAs($this->driverUser, 'sanctum')
            ->postJson("/api/v1/admin/drivers/{$this->driver->id}/reject", ['reason' => 'nope'])
            ->assertStatus(403);
    }
}
