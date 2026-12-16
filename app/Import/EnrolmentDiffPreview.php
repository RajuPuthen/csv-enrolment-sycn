<?php

declare(strict_types=1);

namespace App\Import;

use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class EnrolmentDiffPreview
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

    /**
     * @var list<string>
     */
    private const VALIDATION_REASONS = [
        'invalid_email',
        'invalid_role',
        'invalid_status',
        'missing_field',
        'bad_date',
        'ends_before_start',
    ];

    /**
     * @param  iterable<array{line: int, values?: array<string, mixed>, validation_error?: string|null}>  $rows
     * @return Generator<int, array{line: int, action: string, reason: string}>
     */
    public function preview(iterable $rows): Generator
    {
        foreach ($this->previewDetailed($rows) as $line => $result) {
            yield $line => [
                'line' => $result['line'],
                'action' => $result['action'],
                'reason' => $result['reason'],
            ];
        }
    }

    /**
     * @param  iterable<array{line: int, values?: array<string, mixed>, validation_error?: string|null}>  $rows
     * @return Generator<int, array{line: int, action: string, reason: string, values: array<string, string|null>, validation_error: string|null}>
     */
    public function previewDetailed(iterable $rows): Generator
    {
        $table = 'enrolment_preview_'.bin2hex(random_bytes(8));
        $firstRowsTable = $table.'_first';
        $roleGroupsTable = $table.'_roles';

        Schema::create($table, function (Blueprint $blueprint) use ($table): void {
            $blueprint->temporary();
            $blueprint->bigInteger('line')->primary();

            foreach (self::FIELDS as $field) {
                $blueprint->text($field)->nullable();
            }

            $blueprint->string('validation_error')->nullable();
            $blueprint->index(
                ['email', 'course_code', 'role', 'line'],
                $table.'_identity_line_idx'
            );
        });

        try {
            $this->stageRows($table, $rows);
            $this->stageGroups($table, $firstRowsTable, $roleGroupsTable);

            $query = $this->comparisonQuery($table, $firstRowsTable, $roleGroupsTable);
            $lastLine = 0;

            while (true) {
                $batch = (clone $query)
                    ->where('preview.line', '>', $lastLine)
                    ->orderBy('preview.line')
                    ->limit(self::BATCH_SIZE)
                    ->get();

                if ($batch->isEmpty()) {
                    break;
                }

                foreach ($batch as $row) {
                    $lastLine = (int) $row->line;

                    yield $lastLine => $this->classify($row);
                }
            }
        } finally {
            Schema::dropIfExists($roleGroupsTable);
            Schema::dropIfExists($firstRowsTable);
            Schema::dropIfExists($table);
        }
    }

    /**
     * @param  iterable<array{line: int, values?: array<string, mixed>, validation_error?: string|null}>  $rows
     */
    private function stageRows(string $table, iterable $rows): void
    {
        $batch = [];

        foreach ($rows as $row) {
            $line = $row['line'] ?? null;

            if (! is_int($line) || $line < 1) {
                throw new InvalidArgumentException('Each preview row must have a positive integer line.');
            }

            $validationError = $row['validation_error'] ?? null;

            if (
                $validationError !== null
                && ! in_array($validationError, self::VALIDATION_REASONS, true)
            ) {
                throw new InvalidArgumentException("Unsupported validation reason: {$validationError}");
            }

            $values = $row['values'] ?? [];

            if (! is_array($values)) {
                throw new InvalidArgumentException("Preview row {$line} values must be an array.");
            }

            $record = [
                'line' => $line,
                'validation_error' => $validationError,
            ];

            foreach (self::FIELDS as $field) {
                $value = $values[$field] ?? null;

                if ($validationError === null && (! is_string($value) || $value === '')) {
                    throw new InvalidArgumentException(
                        "Valid preview row {$line} is missing the {$field} field."
                    );
                }

                $record[$field] = is_string($value) ? $value : null;
            }

            $batch[] = $record;

            if (count($batch) === self::BATCH_SIZE) {
                DB::table($table)->insert($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            DB::table($table)->insert($batch);
        }
    }

    private function stageGroups(string $table, string $firstRowsTable, string $roleGroupsTable): void
    {
        $firstRows = DB::table($table)
            ->select('email', 'course_code', 'role')
            ->selectRaw('MIN(line) as first_line')
            ->whereNull('validation_error')
            ->groupBy('email', 'course_code', 'role');

        $roleGroups = DB::table($table)
            ->select('email', 'course_code')
            ->selectRaw('COUNT(DISTINCT role) as role_count')
            ->whereNull('validation_error')
            ->groupBy('email', 'course_code');

        Schema::create($firstRowsTable, function (Blueprint $blueprint): void {
            $blueprint->temporary();
            $blueprint->text('email');
            $blueprint->text('course_code');
            $blueprint->text('role');
            $blueprint->bigInteger('first_line');
            $blueprint->primary(['email', 'course_code', 'role']);
        });

        Schema::create($roleGroupsTable, function (Blueprint $blueprint): void {
            $blueprint->temporary();
            $blueprint->text('email');
            $blueprint->text('course_code');
            $blueprint->bigInteger('role_count');
            $blueprint->primary(['email', 'course_code']);
        });

        DB::table($firstRowsTable)->insertUsing(
            ['email', 'course_code', 'role', 'first_line'],
            $firstRows
        );
        DB::table($roleGroupsTable)->insertUsing(
            ['email', 'course_code', 'role_count'],
            $roleGroups
        );
    }

    private function comparisonQuery(
        string $table,
        string $firstRowsTable,
        string $roleGroupsTable
    ): Builder {
        return DB::table($table.' as preview')
            ->leftJoin($firstRowsTable.' as first_rows', function ($join): void {
                $join->on('preview.email', '=', 'first_rows.email')
                    ->on('preview.course_code', '=', 'first_rows.course_code')
                    ->on('preview.role', '=', 'first_rows.role');
            })
            ->leftJoin($table.' as first_row', 'first_row.line', '=', 'first_rows.first_line')
            ->leftJoin($roleGroupsTable.' as role_groups', function ($join): void {
                $join->on('preview.email', '=', 'role_groups.email')
                    ->on('preview.course_code', '=', 'role_groups.course_code');
            })
            ->leftJoin('enrolments as existing', function ($join): void {
                $join->on('preview.email', '=', 'existing.email')
                    ->on('preview.course_code', '=', 'existing.course_code')
                    ->on('preview.role', '=', 'existing.role');
            })
            ->select([
                'preview.line',
                'preview.validation_error',
                'preview.email',
                'preview.first_name',
                'preview.last_name',
                'preview.course_code',
                'preview.role',
                'preview.starts_at',
                'preview.ends_at',
                'preview.status',
                'preview.source_updated_at',
                'first_row.line as first_line',
                'first_row.source_updated_at as first_source_updated_at',
                'role_groups.role_count',
                'existing.id as existing_id',
                'existing.first_name as existing_first_name',
                'existing.last_name as existing_last_name',
                'existing.starts_at as existing_starts_at',
                'existing.ends_at as existing_ends_at',
                'existing.status as existing_status',
                'existing.source_updated_at as existing_source_updated_at',
                'existing.source_present as existing_source_present',
            ]);
    }

    /**
     * @return array{line: int, action: string, reason: string, validation_error: string|null}
     */
    private function classify(object $row): array
    {
        $line = (int) $row->line;

        if ($row->validation_error !== null) {
            return $this->result($row, 'skip', $row->validation_error);
        }

        if ((int) $row->role_count > 1) {
            return $this->result($row, 'conflict', 'role_conflict_in_file');
        }

        if ($line !== (int) $row->first_line) {
            $reason = $this->instant($row->source_updated_at)
                < $this->instant($row->first_source_updated_at)
                ? 'stale_source'
                : 'duplicate_in_file';

            return $this->result($row, 'skip', $reason);
        }

        if ($row->existing_id === null) {
            return $this->result($row, 'create', 'ok');
        }

        if (
            $this->instant($row->source_updated_at)
            < $this->instant($row->existing_source_updated_at)
        ) {
            return $this->result($row, 'skip', 'stale_source');
        }

        return $this->result(
            $row,
            $this->matchesExisting($row) ? 'unchanged' : 'update',
            'ok'
        );
    }

    private function matchesExisting(object $row): bool
    {
        return $row->first_name === $row->existing_first_name
            && $row->last_name === $row->existing_last_name
            && $this->instant($row->starts_at) === $this->instant($row->existing_starts_at)
            && $this->instant($row->ends_at) === $this->instant($row->existing_ends_at)
            && $row->status === $row->existing_status
            && $this->instant($row->source_updated_at) === $this->instant($row->existing_source_updated_at)
            && (bool) $row->existing_source_present;
    }

    private function instant(string $value): int
    {
        $timestamp = CarbonImmutable::parse($value, 'UTC');

        return ($timestamp->getTimestamp() * 1_000_000) + (int) $timestamp->format('u');
    }

    /**
     * @return array{line: int, action: string, reason: string, values: array<string, string|null>, validation_error: string|null}
     */
    private function result(object $row, string $action, string $reason): array
    {
        $values = [];

        foreach (self::FIELDS as $field) {
            $values[$field] = $row->{$field};
        }

        return [
            'line' => (int) $row->line,
            'action' => $action,
            'reason' => $reason,
            'values' => $values,
            'validation_error' => $row->validation_error,
        ];
    }
}
