<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\Enrolment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ImportEnrolmentsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_json_dry_run_emits_the_exact_preview_without_modifying_enrolments(): void
    {
        Enrolment::factory()->create([
            'email' => 'existing@example.test',
        ]);
        $path = $this->createCsvFile(
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n".
            "new@example.test,Jane,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n".
            "invalid@example.test,Sam,Smith,CS101,student,not-a-date,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
        );

        try {
            $exitCode = Artisan::call('import', [
                '--file' => $path,
                '--dry-run' => true,
                '--format' => 'json',
            ]);
            $output = Artisan::output();
        } finally {
            unlink($path);
        }

        $this->assertSame(0, $exitCode);
        $this->assertSame(
            '{"rows":[{"line":1,"action":"create","reason":"ok"},{"line":2,"action":"skip","reason":"bad_date"}]}'.
            PHP_EOL,
            $output
        );
        $this->assertDatabaseCount('enrolments', 1);
        $this->assertDatabaseHas('enrolments', [
            'email' => 'existing@example.test',
            'source_present' => true,
        ]);
    }

    public function test_json_import_emits_classifications_and_applies_the_file(): void
    {
        $path = $this->createCsvFile(
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n".
            "new@example.test,Jane,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
        );

        try {
            $exitCode = Artisan::call('import', [
                '--file' => $path,
                '--format' => 'json',
            ]);
            $output = Artisan::output();
        } finally {
            unlink($path);
        }

        $this->assertSame(0, $exitCode);
        $this->assertSame(
            '{"rows":[{"line":1,"action":"create","reason":"ok"}]}'.PHP_EOL,
            $output
        );
        $this->assertDatabaseHas('enrolments', [
            'email' => 'new@example.test',
            'source_present' => true,
        ]);
    }

    public function test_import_rejects_an_unsupported_output_format(): void
    {
        $exitCode = Artisan::call('import', [
            '--file' => 'unused.csv',
            '--format' => 'xml',
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertSame("The --format option must be either json or text.\n", Artisan::output());
        $this->assertDatabaseCount('enrolments', 0);
    }

    public function test_import_reports_a_missing_file_with_a_failure_exit_code(): void
    {
        $exitCode = Artisan::call('import', [
            '--file' => sys_get_temp_dir().'/missing-enrolment-import.csv',
            '--format' => 'json',
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('CSV file is missing or unreadable', Artisan::output());
        $this->assertDatabaseCount('enrolments', 0);
    }

    private function createCsvFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'enrolment-cli-');

        if ($path === false || file_put_contents($path, $contents) === false) {
            self::fail('Unable to create temporary CSV fixture.');
        }

        return $path;
    }
}
