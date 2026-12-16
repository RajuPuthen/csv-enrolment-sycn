<?php

declare(strict_types=1);

namespace App\Import;

use App\Models\Enrolment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class EnrolmentImportApplier
{
    private const BATCH_SIZE = 500;

    /**
     * @var list<string>
     */
    private const FIELDS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    public function __construct(private EnrolmentDiffPreview $preview) {}

    /**
     * @param  iterable<array{line: int, values?: array<string, mixed>, validation_error?: string|null}>  $rows
     * @return array{created: int, updated: int, unchanged: int, skipped: int, conflicts: int}
     */
    public function apply(iterable $rows): array
    {
        return DB::transaction(function () use ($rows): array {
            $this->acquireImportLock();

            $counts = [
                'created' => 0,
                'updated' => 0,
                'unchanged' => 0,
                'skipped' => 0,
                'conflicts' => 0,
            ];
            $upserts = [];

            foreach ($this->preview->previewDetailed($rows) as $result) {
                if ($result['action'] === 'create' || $result['action'] === 'update') {
                    $values = $this->validatedValues($result['values'], $result['line']);
                    $values['source_present'] = true;
                    $values['last_synced_at'] = now();
                    $upserts[] = $values;
                    $counts[$result['action'] === 'create' ? 'created' : 'updated']++;

                    if (count($upserts) === self::BATCH_SIZE) {
                        $this->upsert($upserts);
                        $upserts = [];
                    }

                    continue;
                }

                if ($result['action'] === 'unchanged') {
                    $counts['unchanged']++;
                } elseif ($result['action'] === 'conflict') {
                    $counts['conflicts']++;
                } else {
                    $counts['skipped']++;
                }
            }

            if ($upserts !== []) {
                $this->upsert($upserts);
            }

            return $counts;
        });
    }

    /**
     * @param  array<string, string|null>  $values
     * @return array<string, string>
     */
    private function validatedValues(array $values, int $line): array
    {
        $validated = [];

        foreach (self::FIELDS as $field) {
            if (! isset($values[$field]) || ! is_string($values[$field])) {
                throw new InvalidArgumentException(
                    "Preview row {$line} is missing the validated {$field} field."
                );
            }

            $validated[$field] = $values[$field];
        }

        return $validated;
    }

    /**
     * @param  list<array<string, string|bool|Carbon>>  $records
     */
    private function upsert(array $records): void
    {
        Enrolment::query()->upsert(
            $records,
            ['email', 'course_code', 'role'],
            [
                'first_name',
                'last_name',
                'starts_at',
                'ends_at',
                'status',
                'source_updated_at',
                'source_present',
                'last_synced_at',
            ]
        );
    }

    private function acquireImportLock(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select(
                'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                ['csv-enrolment-sync-import']
            );
        }
    }
}
