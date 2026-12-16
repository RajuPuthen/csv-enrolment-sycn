<?php

declare(strict_types=1);

namespace App\Import;

use App\Models\Enrolment;
use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
     * @param  Closure(array{line: int, action: string, reason: string, values: array<string, string|null>, validation_error: string|null}): void|null  $onResult
     * @return array{created: int, updated: int, unchanged: int, skipped: int, conflicts: int}
     */
    public function apply(iterable $rows, ?Closure $onResult = null): array
    {
        return DB::transaction(function () use ($rows, $onResult): array {
            $this->acquireImportLock();
            $sourceRowsTable = 'enrolment_import_source_'.bin2hex(random_bytes(8));

            Schema::create($sourceRowsTable, function (Blueprint $table): void {
                $table->temporary();
                $table->string('email');
                $table->string('course_code');
                $table->string('role');
                $table->primary(
                    ['email', 'course_code', 'role'],
                    'enrolment_import_source_identity_primary'
                );
            });

            $counts = [
                'created' => 0,
                'updated' => 0,
                'unchanged' => 0,
                'skipped' => 0,
                'conflicts' => 0,
            ];
            $upserts = [];
            $sourceRows = [];
            $canReconcileSource = true;

            foreach ($this->preview->previewDetailed($rows) as $result) {
                if ($onResult !== null) {
                    $onResult($result);
                }

                if ($result['validation_error'] !== null) {
                    $canReconcileSource = false;
                } else {
                    $sourceRows[] = [
                        'email' => $result['values']['email'],
                        'course_code' => $result['values']['course_code'],
                        'role' => $result['values']['role'],
                    ];

                    if (count($sourceRows) === self::BATCH_SIZE) {
                        DB::table($sourceRowsTable)->insertOrIgnore($sourceRows);
                        $sourceRows = [];
                    }
                }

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

            if ($sourceRows !== []) {
                DB::table($sourceRowsTable)->insertOrIgnore($sourceRows);
            }

            if ($upserts !== []) {
                $this->upsert($upserts);
            }

            if ($canReconcileSource) {
                $this->markMissingSourceRowsAbsent($sourceRowsTable);
            }

            Schema::dropIfExists($sourceRowsTable);

            return $counts;
        });
    }

    private function markMissingSourceRowsAbsent(string $sourceRowsTable): void
    {
        DB::table('enrolments')
            ->where('source_present', true)
            ->whereNotExists(function ($query) use ($sourceRowsTable): void {
                $query->selectRaw('1')
                    ->from($sourceRowsTable.' as source_rows')
                    ->whereColumn('source_rows.email', 'enrolments.email')
                    ->whereColumn('source_rows.course_code', 'enrolments.course_code')
                    ->whereColumn('source_rows.role', 'enrolments.role');
            })
            ->update([
                'source_present' => false,
                'updated_at' => now(),
            ]);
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
