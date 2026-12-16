<?php

namespace Tests\Feature\Models;

use App\Models\Enrolment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EnrolmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_enrolment_factory_persists_required_import_fields(): void
    {
        $enrolment = Enrolment::factory()->create([
            'email' => 'student@example.com',
            'course_code' => 'CS101',
            'role' => 'student',
        ]);

        $this->assertModelExists($enrolment);
        $this->assertSame('80bf0e70', $enrolment->sync_rev);
        $this->assertTrue($enrolment->source_present);
        $this->assertSame('student', $enrolment->role);
    }

    public function test_marking_an_enrolment_absent_from_source_preserves_the_record(): void
    {
        $enrolment = Enrolment::factory()->create([
            'email' => 'student@example.com',
            'course_code' => 'CS101',
        ]);

        $enrolment->update([
            'source_present' => false,
            'last_synced_at' => '2026-12-16 10:30:00',
        ]);

        $this->assertModelExists($enrolment);
        $this->assertFalse($enrolment->fresh()->source_present);
        $this->assertDatabaseHas('enrolments', [
            'id' => $enrolment->id,
            'email' => 'student@example.com',
            'course_code' => 'CS101',
        ]);
    }
}
