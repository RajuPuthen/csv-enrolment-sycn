<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Import\EnrolmentImportPipeline;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

#[Signature('import {--file=} {--dry-run} {--format=text}')]
#[Description('Preview or apply an enrolment CSV import')]
class ImportEnrolmentsCommand extends Command
{
    public function handle(EnrolmentImportPipeline $pipeline): int
    {
        $path = $this->option('file');
        $format = $this->option('format');

        if (! is_string($path) || trim($path) === '') {
            $this->error('The --file option is required.');

            return self::FAILURE;
        }

        if (! is_string($format) || ! in_array($format, ['json', 'text'], true)) {
            $this->error('The --format option must be either json or text.');

            return self::FAILURE;
        }

        try {
            if ($format === 'json') {
                return $this->writeJsonRows($pipeline, $path, (bool) $this->option('dry-run'));
            }

            return $this->writeTextResult($pipeline, $path, (bool) $this->option('dry-run'));
        } catch (InvalidArgumentException|RuntimeException|JsonException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    private function writeTextResult(EnrolmentImportPipeline $pipeline, string $path, bool $dryRun): int
    {
        if ($dryRun) {
            foreach ($pipeline->previewFile($path) as $row) {
                $this->line("Row {$row['line']}: {$row['action']} ({$row['reason']})");
            }

            return self::SUCCESS;
        }

        $counts = $pipeline->applyFile($path);

        foreach ($counts as $action => $count) {
            $this->line(ucfirst($action).": {$count}");
        }

        return self::SUCCESS;
    }

    private function writeJsonRows(EnrolmentImportPipeline $pipeline, string $path, bool $dryRun): int
    {
        $stream = tmpfile();

        if ($stream === false) {
            throw new RuntimeException('Unable to create a temporary output stream.');
        }

        try {
            $this->writeToStream($stream, '{"rows":[');
            $firstRow = true;
            $appendRow = function (array $row) use ($stream, &$firstRow): void {
                if (! $firstRow) {
                    $this->writeToStream($stream, ',');
                }

                $this->writeToStream($stream, json_encode([
                    'line' => $row['line'],
                    'action' => $row['action'],
                    'reason' => $row['reason'],
                ], JSON_THROW_ON_ERROR));
                $firstRow = false;
            };

            if ($dryRun) {
                foreach ($pipeline->previewFile($path) as $row) {
                    $appendRow($row);
                }
            } else {
                $pipeline->applyFile($path, $appendRow);
            }

            $this->writeToStream($stream, ']}'.PHP_EOL);

            if (rewind($stream) === false) {
                throw new RuntimeException('Unable to read the generated JSON output.');
            }

            while (! feof($stream)) {
                $chunk = fread($stream, 8192);

                if ($chunk === false) {
                    throw new RuntimeException('Unable to read the generated JSON output.');
                }

                $this->output->write($chunk);
            }
        } finally {
            fclose($stream);
        }

        return self::SUCCESS;
    }

    /**
     * @param  resource  $stream
     */
    private function writeToStream($stream, string $contents): void
    {
        if (fwrite($stream, $contents) !== strlen($contents)) {
            throw new RuntimeException('Unable to write the generated JSON output.');
        }
    }
}
