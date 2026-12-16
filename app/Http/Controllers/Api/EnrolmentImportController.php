<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Import\EnrolmentCsvReader;
use App\Import\EnrolmentImportPipeline;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnexpectedValueException;

class EnrolmentImportController extends Controller
{
    private const MAX_FILE_SIZE_KILOBYTES = 65_536;

    /**
     * @var list<string>
     */
    private const REJECT_FIELDS = [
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

    public function preview(Request $request, EnrolmentImportPipeline $pipeline): JsonResponse|StreamedResponse
    {
        $path = $this->validatedFilePath($request);
        $stream = $this->temporaryStream();
        $summary = [
            'create' => 0,
            'update' => 0,
            'unchanged' => 0,
            'skip' => 0,
            'conflict' => 0,
        ];

        try {
            $this->write($stream, '{"rows":[');
            $firstRow = true;

            foreach ($pipeline->previewDetailedFile($path) as $row) {
                if (! $firstRow) {
                    $this->write($stream, ',');
                }

                $this->write($stream, json_encode([
                    'line' => $row['line'],
                    'action' => $row['action'],
                    'reason' => $row['reason'],
                    'values' => $row['values'],
                ], JSON_THROW_ON_ERROR));
                $summary[$row['action']]++;
                $firstRow = false;
            }

            $this->write($stream, '],"summary":'.json_encode($summary, JSON_THROW_ON_ERROR).'}');

            if (rewind($stream) === false) {
                throw new RuntimeException('Unable to read the generated preview.');
            }
        } catch (InvalidArgumentException|UnexpectedValueException|JsonException $exception) {
            fclose($stream);

            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->stream(function () use ($stream): void {
            try {
                if (fpassthru($stream) === false) {
                    throw new RuntimeException('Unable to stream the generated preview.');
                }
            } finally {
                fclose($stream);
            }
        }, headers: [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function apply(Request $request, EnrolmentImportPipeline $pipeline): JsonResponse
    {
        $path = $this->validatedFilePath($request);

        try {
            $result = $pipeline->applyFile($path);
        } catch (InvalidArgumentException|UnexpectedValueException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['result' => $result]);
    }

    public function downloadRejects(
        Request $request,
        EnrolmentCsvReader $reader,
        EnrolmentImportPipeline $pipeline
    ): JsonResponse|StreamedResponse {
        $path = $this->validatedFilePath($request);
        $stream = $this->temporaryStream();

        try {
            $previewRows = $pipeline->previewFile($path);
            $previewRows->rewind();
            $headerWritten = false;

            foreach ($reader->read($path) as $sourceRow) {
                if (! $previewRows->valid()) {
                    throw new UnexpectedValueException('CSV rows could not be matched to the preview.');
                }

                $preview = $previewRows->current();

                if ($preview['line'] !== $sourceRow['line']) {
                    throw new UnexpectedValueException('CSV rows could not be matched to the preview.');
                }

                $fields = array_keys($sourceRow['values']);

                if (! $headerWritten) {
                    $this->writeCsvRow($stream, ['line', ...$fields, 'action', 'reason']);
                    $headerWritten = true;
                }

                if (in_array($preview['action'], ['skip', 'conflict'], true)) {
                    $values = array_map(
                        static fn (string $field): ?string => $sourceRow['values'][$field],
                        $fields
                    );

                    $this->writeCsvRow($stream, [
                        (string) $sourceRow['line'],
                        ...$values,
                        $preview['action'],
                        $preview['reason'],
                    ]);
                }

                $previewRows->next();
            }

            if ($previewRows->valid()) {
                throw new UnexpectedValueException('CSV rows could not be matched to the preview.');
            }

            if (! $headerWritten) {
                $this->writeCsvRow($stream, ['line', ...self::REJECT_FIELDS, 'action', 'reason']);
            }

            if (rewind($stream) === false) {
                throw new RuntimeException('Unable to read the generated rejects file.');
            }
        } catch (InvalidArgumentException|UnexpectedValueException $exception) {
            fclose($stream);

            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->streamDownload(function () use ($stream): void {
            try {
                if (fpassthru($stream) === false) {
                    throw new RuntimeException('Unable to stream the generated rejects file.');
                }
            } finally {
                fclose($stream);
            }
        }, 'rejects.csv', [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function validatedFilePath(Request $request): string
    {
        $request->validate([
            'file' => [
                'required',
                'file',
                'mimes:csv,txt',
                'extensions:csv,txt',
                'max:'.self::MAX_FILE_SIZE_KILOBYTES,
            ],
        ]);

        $file = $request->file('file');

        if (! $file instanceof UploadedFile) {
            throw new InvalidArgumentException('A readable CSV file is required.');
        }

        $path = $file->getRealPath();

        if (! is_string($path) || ! is_readable($path)) {
            throw new InvalidArgumentException('The uploaded CSV file cannot be read.');
        }

        return $path;
    }

    /**
     * @return resource
     */
    private function temporaryStream(): mixed
    {
        $stream = fopen('php://temp/maxmemory:2097152', 'w+b');

        if ($stream === false) {
            throw new RuntimeException('Unable to create a temporary output stream.');
        }

        return $stream;
    }

    /**
     * @param  resource  $stream
     */
    private function write(mixed $stream, string $contents): void
    {
        $length = strlen($contents);
        $written = 0;

        while ($written < $length) {
            $bytes = fwrite($stream, substr($contents, $written));

            if ($bytes === false || $bytes === 0) {
                throw new RuntimeException('Unable to write the generated response.');
            }

            $written += $bytes;
        }
    }

    /**
     * @param  resource  $stream
     * @param  list<string|null>  $values
     */
    private function writeCsvRow(mixed $stream, array $values): void
    {
        if (fputcsv($stream, $values, ',', '"', '') === false) {
            throw new RuntimeException('Unable to write a row to the rejects file.');
        }
    }
}
