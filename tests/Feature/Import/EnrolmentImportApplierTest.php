<?php

declare(strict_types=1);

namespace Tests\Feature\Import;

use App\Import\EnrolmentDiffPreview;
use App\Import\EnrolmentImportApplier;
use App\Models\Enrolment;
use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class EnrolmentImportApplierTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_once_and_does_not_change_timestamps_on_a_repeated_import(): void
    {
        $this->travelTo('2026-03-01 10:00:00');
        $rows = [$this->row(1)];
        $applier = app(EnrolmentImportApplier::class);

        $firstImport = $applier->apply($rows);
        $enrolment = Enrolment::query()->sole();
        $lastSyncedAt = $enrolment->last_synced_at->toDateTimeString();

        $this->travel('1 hour');
        $secondImport = $applier->apply($rows);

        $this->assertSame([
            'created' => 1,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 0,
            'conflicts' => 0,
        ], $firstImport);
        $this->assertSame([
            'created' => 0,
            'updated' => 0,
            'unchanged' => 1,
            'skipped' => 0,
            'conflicts' => 0,
        ], $secondImport);
        $this->assertSame($lastSyncedAt, $enrolment->fresh()->last_synced_at->toDateTimeString());
        $this->assertDatabaseCount('enrolments', 1);
    }

    public function test_it_updates_newer_rows_rejects_stale_rows_and_flags_unmentioned_records_absent(): void
    {
        Enrolment::factory()->create($this->values([
            'email' => 'update@example.test',
            'first_name' => 'Existing',
            'source_updated_at' => '2026-02-11 08:00:00',
        ]));
        Enrolment::factory()->create($this->values([
            'email' => 'stale@example.test',
            'source_updated_at' => '2026-02-12 08:00:00',
        ]));
        Enrolment::factory()->create($this->values([
            'email' => 'unmentioned@example.test',
        ]));

        $result = app(EnrolmentImportApplier::class)->apply([
            $this->row(1, [
                'email' => 'update@example.test',
                'first_name' => 'Newer',
                'source_updated_at' => '2026-02-13T08:00:00+00:00',
            ]),
            $this->row(2, [
                'email' => 'stale@example.test',
                'source_updated_at' => '2026-02-10T08:00:00+00:00',
            ]),
        ]);

        $this->assertSame([
            'created' => 0,
            'updated' => 1,
            'unchanged' => 0,
            'skipped' => 1,
            'conflicts' => 0,
        ], $result);
        $this->assertDatabaseHas('enrolments', [
            'email' => 'update@example.test',
            'first_name' => 'Newer',
        ]);
        $this->assertDatabaseHas('enrolments', [
            'email' => 'stale@example.test',
            'source_updated_at' => '2026-02-12 08:00:00',
            'source_present' => true,
        ]);
        $this->assertDatabaseHas('enrolments', [
            'email' => 'unmentioned@example.test',
            'source_present' => false,
        ]);
        $this->assertDatabaseCount('enrolments', 3);
    }

    public function test_it_does_not_flag_rows_absent_when_the_input_contains_validation_errors(): void
    {
        Enrolment::factory()->create($this->values([
            'email' => 'not-in-file@example.test',
        ]));

        $result = app(EnrolmentImportApplier::class)->apply([
            [
                'line' => 1,
                'validation_error' => 'invalid_email',
            ],
        ]);

        $this->assertSame(1, $result['skipped']);
        $this->assertDatabaseHas('enrolments', [
            'email' => 'not-in-file@example.test',
            'source_present' => true,
        ]);
        $this->assertDatabaseCount('enrolments', 1);
    }

    public function test_it_reactivates_source_absent_rows_without_deleting_them(): void
    {
        Enrolment::factory()->create($this->values([
            'email' => 'returning@example.test',
            'source_present' => false,
        ]));

        $result = app(EnrolmentImportApplier::class)->apply([
            $this->row(1, ['email' => 'returning@example.test']),
        ]);

        $this->assertSame(1, $result['updated']);
        $this->assertDatabaseHas('enrolments', [
            'email' => 'returning@example.test',
            'source_present' => true,
        ]);
        $this->assertDatabaseCount('enrolments', 1);
    }

    public function test_it_rolls_back_batched_writes_when_preview_fails_after_a_full_batch(): void
    {
        $previewRows = (static function (): Generator {
            for ($line = 1; $line <= 500; $line++) {
                yield [
                    'line' => $line,
                    'action' => 'create',
                    'reason' => 'ok',
                    'values' => [
                        'email' => "user{$line}@example.test",
                        'first_name' => 'Sam',
                        'last_name' => 'Smith',
                        'course_code' => 'CS101',
                        'role' => 'student',
                        'starts_at' => '2026-03-11T09:00:00+00:00',
                        'ends_at' => '2026-11-11T17:00:00+00:00',
                        'status' => 'active',
                        'source_updated_at' => '2026-02-11T08:00:00+00:00',
                    ],
                    'validation_error' => null,
                ];
            }

            throw new RuntimeException('Unexpected preview failure.');
        })();

        $preview = Mockery::mock(EnrolmentDiffPreview::class);
        $preview->shouldReceive('previewDetailed')
            ->once()
            ->andReturn($previewRows);

        try {
            (new EnrolmentImportApplier($preview))->apply([]);
            self::fail('The preview failure should abort the import.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unexpected preview failure.', $exception->getMessage());
        }

        $this->assertDatabaseCount('enrolments', 0);
    }

    /**
     * @param  array<string, string|bool>  $overrides
     * @return array<string, string|bool>
     */
    private function values(array $overrides = []): array
    {
        return array_replace([
            'email' => 'student@example.test',
            'first_name' => 'Sam',
            'last_name' => 'Smith',
            'course_code' => 'CS101',
            'role' => 'student',
            'starts_at' => '2026-03-11 09:00:00',
            'ends_at' => '2026-11-11 17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11 08:00:00',
            'source_present' => true,
        ], $overrides);
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array{line: int, values: array<string, string>}
     */
    private function row(int $line, array $overrides = []): array
    {
        return [
            'line' => $line,
            'values' => array_replace(
                [
                    'email' => 'student@example.test',
                    'first_name' => 'Sam',
                    'last_name' => 'Smith',
                    'course_code' => 'CS101',
                    'role' => 'student',
                    'starts_at' => '2026-03-11T09:00:00+00:00',
                    'ends_at' => '2026-11-11T17:00:00+00:00',
                    'status' => 'active',
                    'source_updated_at' => '2026-02-11T08:00:00+00:00',
                ],
                $overrides
            ),
        ];
    }
}
