<?php

declare(strict_types=1);

namespace Tests\Feature\Import;

use App\Import\EnrolmentImportPipeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EnrolmentImportPipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_previews_and_applies_normalized_csv_rows_through_the_shared_pipeline(): void
    {
        $path = $this->createCsvFile(
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n".
            " USER1@EXAMPLE.COM ,  lINH   NAKAMURA ,o'neil,cs101, STUDENT ,2026-03-11T09:00:00,2026-11-11T17:00:00, ACTIVE ,2026-02-11T08:00:00\n".
            "user2@example.test,Jane,Doe,BIO150,observer,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
        );

        try {
            $pipeline = app(EnrolmentImportPipeline::class);
            $preview = iterator_to_array($pipeline->previewFile($path));

            $this->assertSame([
                ['line' => 1, 'action' => 'create', 'reason' => 'ok'],
                ['line' => 2, 'action' => 'skip', 'reason' => 'invalid_role'],
            ], array_values($preview));
            $this->assertDatabaseCount('enrolments', 0);

            $result = $pipeline->applyFile($path);
        } finally {
            unlink($path);
        }

        $this->assertSame([
            'created' => 1,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 1,
            'conflicts' => 0,
        ], $result);
        $this->assertDatabaseHas('enrolments', [
            'email' => 'user1@example.com',
            'first_name' => 'Linh Nakamura',
            'last_name' => "O'neil",
            'course_code' => 'CS101',
            'starts_at' => '2026-03-10T20:00:00.000000+00:00',
        ]);
        $this->assertDatabaseCount('enrolments', 1);
    }

    private function createCsvFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'enrolment-pipeline-');

        if ($path === false || file_put_contents($path, $contents) === false) {
            self::fail('Unable to create temporary CSV fixture.');
        }

        return $path;
    }
}
