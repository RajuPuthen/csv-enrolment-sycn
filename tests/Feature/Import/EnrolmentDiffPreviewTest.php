<?php

declare(strict_types=1);

namespace Tests\Feature\Import;

use App\Import\EnrolmentDiffPreview;
use App\Models\Enrolment;
use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EnrolmentDiffPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_classifies_database_rows_as_create_update_unchanged_or_stale_without_writing(): void
    {
        Enrolment::factory()->create($this->values([
            'email' => 'same@example.test',
            'first_name' => 'Sam',
            'course_code' => 'CS101',
            'source_updated_at' => '2026-02-11 08:00:00',
        ]));
        Enrolment::factory()->create($this->values([
            'email' => 'update@example.test',
            'course_code' => 'CS102',
            'source_updated_at' => '2026-02-11 08:00:00',
        ]));
        Enrolment::factory()->create($this->values([
            'email' => 'stale@example.test',
            'course_code' => 'CS103',
            'source_updated_at' => '2026-02-11 08:00:00',
        ]));

        $rows = [
            $this->row(1, ['email' => 'new@example.test']),
            $this->row(2, [
                'email' => 'same@example.test',
                'course_code' => 'CS101',
            ]),
            $this->row(3, [
                'email' => 'update@example.test',
                'course_code' => 'CS102',
                'first_name' => 'Updated',
                'source_updated_at' => '2026-02-12T08:00:00+00:00',
            ]),
            $this->row(4, [
                'email' => 'stale@example.test',
                'course_code' => 'CS103',
                'source_updated_at' => '2026-02-10T08:00:00+00:00',
            ]),
        ];

        $preview = iterator_to_array((new EnrolmentDiffPreview)->preview($rows));

        $this->assertSame([
            ['line' => 1, 'action' => 'create', 'reason' => 'ok'],
            ['line' => 2, 'action' => 'unchanged', 'reason' => 'ok'],
            ['line' => 3, 'action' => 'update', 'reason' => 'ok'],
            ['line' => 4, 'action' => 'skip', 'reason' => 'stale_source'],
        ], array_values($preview));
        $this->assertDatabaseCount('enrolments', 3);
        $this->assertDatabaseHas('enrolments', [
            'email' => 'update@example.test',
            'first_name' => 'Sam',
        ]);
    }

    public function test_it_skips_later_duplicates_and_reports_older_duplicate_source_as_stale(): void
    {
        $rows = [
            $this->row(1, [
                'email' => 'older-copy@example.test',
                'source_updated_at' => '2026-02-12T08:00:00+00:00',
            ]),
            $this->row(2, [
                'email' => 'older-copy@example.test',
                'source_updated_at' => '2026-02-11T08:00:00+00:00',
            ]),
            $this->row(3, [
                'email' => 'newer-copy@example.test',
                'course_code' => 'CS102',
                'source_updated_at' => '2026-02-11T08:00:00+00:00',
            ]),
            $this->row(4, [
                'email' => 'newer-copy@example.test',
                'course_code' => 'CS102',
                'source_updated_at' => '2026-02-12T08:00:00+00:00',
            ]),
        ];

        $preview = iterator_to_array((new EnrolmentDiffPreview)->preview($rows));

        $this->assertSame([
            ['line' => 1, 'action' => 'create', 'reason' => 'ok'],
            ['line' => 2, 'action' => 'skip', 'reason' => 'stale_source'],
            ['line' => 3, 'action' => 'create', 'reason' => 'ok'],
            ['line' => 4, 'action' => 'skip', 'reason' => 'duplicate_in_file'],
        ], array_values($preview));
    }

    public function test_it_marks_every_valid_role_conflict_without_using_invalid_rows(): void
    {
        $rows = [
            $this->row(1, [
                'email' => 'conflict@example.test',
                'course_code' => 'CS101',
                'role' => 'student',
            ]),
            $this->row(2, [
                'email' => 'conflict@example.test',
                'course_code' => 'CS101',
                'role' => 'teacher',
            ]),
            [
                'line' => 3,
                'validation_error' => 'invalid_email',
            ],
            $this->row(4, [
                'email' => 'valid@example.test',
                'course_code' => 'CS102',
                'role' => 'teacher',
            ]),
            [
                'line' => 5,
                'validation_error' => 'invalid_email',
                'values' => [
                    'email' => 'valid@example.test',
                    'course_code' => 'CS102',
                    'role' => 'student',
                ],
            ],
        ];

        $preview = iterator_to_array((new EnrolmentDiffPreview)->preview($rows));

        $this->assertSame([
            ['line' => 1, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'],
            ['line' => 2, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'],
            ['line' => 3, 'action' => 'skip', 'reason' => 'invalid_email'],
            ['line' => 4, 'action' => 'create', 'reason' => 'ok'],
            ['line' => 5, 'action' => 'skip', 'reason' => 'invalid_email'],
        ], array_values($preview));
    }

    public function test_it_marks_an_absent_enrolment_for_reactivation_without_mutating_it(): void
    {
        Enrolment::factory()->create($this->values([
            'email' => 'returning@example.test',
            'source_present' => false,
        ]));

        $preview = iterator_to_array((new EnrolmentDiffPreview)->preview([
            $this->row(1, ['email' => 'returning@example.test']),
        ]));

        $this->assertSame([
            1 => ['line' => 1, 'action' => 'update', 'reason' => 'ok'],
        ], $preview);
        $this->assertDatabaseHas('enrolments', [
            'email' => 'returning@example.test',
            'source_present' => false,
        ]);
    }

    public function test_it_previews_two_hundred_thousand_rows_with_bounded_php_memory(): void
    {
        $rows = (static function (): Generator {
            for ($line = 1; $line <= 200_000; $line++) {
                yield [
                    'line' => $line,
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
                ];
            }
        })();

        $startMemory = memory_get_usage();
        memory_reset_peak_usage();
        $rowCount = 0;
        $firstResult = null;
        $lastResult = null;

        foreach ((new EnrolmentDiffPreview)->preview($rows) as $result) {
            $firstResult ??= $result;
            $lastResult = $result;
            $rowCount++;
        }

        $peakMemoryIncrease = memory_get_peak_usage() - $startMemory;

        $this->assertSame(200_000, $rowCount);
        $this->assertSame(['line' => 1, 'action' => 'create', 'reason' => 'ok'], $firstResult);
        $this->assertSame(['line' => 200_000, 'action' => 'create', 'reason' => 'ok'], $lastResult);
        $this->assertLessThan(32 * 1024 * 1024, $peakMemoryIncrease);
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
