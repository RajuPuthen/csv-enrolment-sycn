<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class EnrolmentImportControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_returns_row_classifications_without_mutating_enrolments(): void
    {
        $response = $this->post('/api/imports/preview', [
            'file' => $this->csvFile(
                "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n".
                "new@example.test,Jane,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n".
                "bad,Sam,Smith,CS102,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
            ),
        ]);

        $response->assertOk()
            ->assertJsonPath('rows.0.line', 1)
            ->assertJsonPath('rows.0.action', 'create')
            ->assertJsonPath('rows.0.values.email', 'new@example.test')
            ->assertJsonPath('rows.1.action', 'skip')
            ->assertJsonPath('rows.1.reason', 'invalid_email')
            ->assertJsonPath('summary.create', 1)
            ->assertJsonPath('summary.skip', 1);
        $this->assertDatabaseCount('enrolments', 0);
    }

    public function test_apply_imports_a_valid_csv_file_and_returns_counts(): void
    {
        $response = $this->post('/api/imports/apply', [
            'file' => $this->csvFile(
                "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n".
                "new@example.test,Jane,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
            ),
        ]);

        $response->assertOk()
            ->assertJsonPath('result.created', 1)
            ->assertJsonPath('result.updated', 0)
            ->assertJsonPath('result.skipped', 0);
        $this->assertDatabaseHas('enrolments', [
            'email' => 'new@example.test',
            'source_present' => true,
        ]);
    }

    public function test_rejects_download_contains_the_original_invalid_row_and_reason(): void
    {
        $response = $this->post('/api/imports/rejects', [
            'file' => $this->csvFile(
                "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n".
                "bad,Sam,Smith,CS102,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
            ),
        ]);

        $response->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=utf-8')
            ->assertHeader('content-disposition', 'attachment; filename=rejects.csv');
        $this->assertSame(
            "line,email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,action,reason\n".
            "1,bad,Sam,Smith,CS102,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00,skip,invalid_email\n",
            $response->streamedContent()
        );
    }

    public function test_preview_rejects_non_csv_uploads(): void
    {
        $response = $this->post('/api/imports/preview', [
            'file' => UploadedFile::fake()->createWithContent('payload.exe', 'not a CSV file'),
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('enrolments', 0);
    }

    private function csvFile(string $contents): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('enrolments.csv', $contents);
    }
}
