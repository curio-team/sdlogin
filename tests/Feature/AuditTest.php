<?php

namespace Tests\Feature;

use App\Auditing\SecretRedactor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use OwenIt\Auditing\Models\Audit;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Auditing is suppressed when runningInConsole() (which PHPUnit triggers).
        // Enable it so factory-created models produce real Audit records.
        config(['audit.console' => true]);
    }

    // -------------------------------------------------------------------------
    // Admin access
    // -------------------------------------------------------------------------

    #[Test]
    public function admin_can_access_audit_index(): void
    {
        $admin = $this->getTestAdmin();

        $this->actingAs($admin)
            ->get(route('audits.index'))
            ->assertStatus(200);
    }

    #[Test]
    public function admin_can_access_audit_show(): void
    {
        $admin = $this->getTestAdmin();
        $audit = $this->latestAudit();

        $this->actingAs($admin)
            ->get(route('audits.show', $audit->id))
            ->assertStatus(200);
    }

    // -------------------------------------------------------------------------
    // Teacher access
    // -------------------------------------------------------------------------

    #[Test]
    public function teacher_cannot_access_audit_index(): void
    {
        $teacher = $this->getTestTeacher();

        $this->actingAs($teacher)
            ->get(route('audits.index'))
            ->assertStatus(403);
    }

    #[Test]
    public function teacher_cannot_access_audit_show(): void
    {
        $this->getTestStudent();
        $audit = $this->latestAudit();

        $teacher = $this->getTestTeacher();

        $this->actingAs($teacher)
            ->get(route('audits.show', $audit->id))
            ->assertStatus(403);
    }

    // -------------------------------------------------------------------------
    // Student access
    // -------------------------------------------------------------------------

    #[Test]
    public function student_cannot_access_audit_index(): void
    {
        $student = $this->getTestStudent();

        $this->actingAs($student)
            ->get(route('audits.index'))
            ->assertStatus(403);
    }

    #[Test]
    public function student_cannot_access_audit_show(): void
    {
        $this->getTestStudent('000001');
        $audit = $this->latestAudit();

        $student = $this->getTestStudent('000002');

        $this->actingAs($student)
            ->get(route('audits.show', $audit->id))
            ->assertStatus(403);
    }

    // -------------------------------------------------------------------------
    // Password hashes
    // -------------------------------------------------------------------------

    #[Test]
    public function creating_a_user_does_not_store_the_password_hash_in_the_audit(): void
    {
        $student = $this->getTestStudent();
        $audit = $this->latestAuditFor($student);

        $this->assertSame('created', $audit->event);
        $this->assertSame(SecretRedactor::REDACTED, $audit->new_values['password']);
        $this->assertAuditDoesNotContain($audit, $student->getAuthPassword());
    }

    #[Test]
    public function changing_a_password_is_audited_without_the_hashes(): void
    {
        $student = $this->getTestStudent();
        $oldHash = $student->getAuthPassword();

        $student->password = 'a-new-password';
        $student->save();
        $newHash = $student->getAuthPassword();

        $audit = $this->latestAuditFor($student);

        $this->assertSame('updated', $audit->event);
        $this->assertSame(['password' => SecretRedactor::REDACTED], $audit->old_values);
        $this->assertSame(['password' => SecretRedactor::REDACTED], $audit->new_values);
        $this->assertAuditDoesNotContain($audit, $oldHash);
        $this->assertAuditDoesNotContain($audit, $newHash);
    }

    #[Test]
    public function audit_page_does_not_show_the_password_hash(): void
    {
        $student = $this->getTestStudent();
        $student->password = 'a-new-password';
        $student->save();

        $audit = $this->latestAuditFor($student);
        $admin = $this->getTestAdmin();

        $this->actingAs($admin)
            ->get(route('audits.show', $audit->id))
            ->assertStatus(200)
            ->assertSee(SecretRedactor::REDACTED)
            ->assertDontSee($student->getAuthPassword());
    }

    #[Test]
    public function migration_redacts_password_hashes_in_existing_audits(): void
    {
        $student = $this->getTestStudent();
        $oldHash = bcrypt('old-password');
        $newHash = bcrypt('new-password');

        // An audit as it was stored before redaction was in place.
        $legacyId = DB::table('audits')->insertGetId([
            'event' => 'updated',
            'auditable_type' => $student->getMorphClass(),
            'auditable_id' => $student->getKey(),
            'old_values' => json_encode(['password' => $oldHash, 'name' => 'Old name']),
            'new_values' => json_encode(['password' => $newHash, 'name' => 'New name']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Audits of other models are left alone, even if they have a 'password' key.
        $otherId = DB::table('audits')->insertGetId([
            'event' => 'updated',
            'auditable_type' => 'App\\Models\\Group',
            'auditable_id' => '1',
            'old_values' => json_encode(['password' => 'untouched']),
            'new_values' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_12_10_000000_redact_password_hashes_in_audits.php');
        $migration->up();

        $legacy = Audit::findOrFail($legacyId);
        $this->assertSame(['password' => SecretRedactor::REDACTED, 'name' => 'Old name'], $legacy->old_values);
        $this->assertSame(['password' => SecretRedactor::REDACTED, 'name' => 'New name'], $legacy->new_values);

        $other = Audit::findOrFail($otherId);
        $this->assertSame(['password' => 'untouched'], $other->old_values);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function latestAuditFor(User $user): Audit
    {
        return Audit::where('auditable_type', $user->getMorphClass())
            ->where('auditable_id', $user->getKey())
            ->latest('id')
            ->firstOrFail();
    }

    private function assertAuditDoesNotContain(Audit $audit, string $secret): void
    {
        $raw = DB::table('audits')->where('id', $audit->id)->first();

        $this->assertStringNotContainsString($secret, (string) $raw->old_values);
        $this->assertStringNotContainsString($secret, (string) $raw->new_values);
        $this->assertStringNotContainsString(json_encode($secret), (string) $raw->old_values);
        $this->assertStringNotContainsString(json_encode($secret), (string) $raw->new_values);
    }

    private function latestAudit(): Audit
    {
        return Audit::latest()->firstOrFail();
    }
}
