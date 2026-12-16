<?php

declare(strict_types=1);

namespace App\Import;

use Closure;
use Generator;

class EnrolmentImportPipeline
{
    public function __construct(
        private EnrolmentCsvReader $reader,
        private EnrolmentRowValidator $validator,
        private EnrolmentDiffPreview $preview,
        private EnrolmentImportApplier $applier
    ) {}

    /**
     * @return Generator<int, array{line: int, action: string, reason: string}>
     */
    public function previewFile(string $path): Generator
    {
        return $this->preview->preview($this->validatedRows($path));
    }

    /**
     * @return Generator<int, array{line: int, action: string, reason: string, values: array<string, string|null>, validation_error: string|null}>
     */
    public function previewDetailedFile(string $path): Generator
    {
        return $this->preview->previewDetailed($this->validatedRows($path));
    }

    /**
     * @return array{created: int, updated: int, unchanged: int, skipped: int, conflicts: int}
     */
    public function applyFile(string $path, ?Closure $onResult = null): array
    {
        return $this->applier->apply($this->validatedRows($path), $onResult);
    }

    /**
     * @return Generator<int, array{line: int, values: array<string, string|null>, validation_error: string|null}>
     */
    private function validatedRows(string $path): Generator
    {
        foreach ($this->reader->read($path) as $line => $row) {
            yield $line => $this->validator->validate($row);
        }
    }
}
