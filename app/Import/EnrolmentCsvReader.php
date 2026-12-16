<?php

declare(strict_types=1);

namespace App\Import;

use Generator;
use RuntimeException;
use UnexpectedValueException;

class EnrolmentCsvReader
{
    /**
     * @var list<string>
     */
    private const REQUIRED_COLUMNS = [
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
     * @return Generator<int, array{line: int, values: array<string, ?string>}>
     */
    public function read(string $path): Generator
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("CSV file is missing or unreadable: {$path}");
        }

        $stream = @fopen($path, 'rb');

        if ($stream === false) {
            throw new RuntimeException("Unable to open CSV file: {$path}");
        }

        try {
            $headers = $this->readHeaders($stream);
            $line = 0;

            while (($record = fgetcsv($stream, null, ',', '"', '')) !== false) {
                $line++;

                if (count($record) > count($headers)) {
                    throw new UnexpectedValueException(
                        "CSV data row {$line} contains more fields than the header."
                    );
                }

                $values = [];

                foreach ($headers as $index => $header) {
                    $value = $record[$index] ?? null;
                    $values[$header] = is_string($value) ? $value : null;
                }

                yield $line => [
                    'line' => $line,
                    'values' => $values,
                ];
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  resource  $stream
     * @return list<string>
     */
    private function readHeaders($stream): array
    {
        $headerRecord = fgetcsv($stream, null, ',', '"', '');

        if ($headerRecord === false || $headerRecord === [null]) {
            throw new UnexpectedValueException('CSV file is empty or has no header.');
        }

        $headers = [];

        foreach ($headerRecord as $index => $header) {
            $header = is_string($header) ? $header : '';

            if ($index === 0) {
                $header = preg_replace('/^\xEF\xBB\xBF/', '', $header) ?? $header;
            }

            $headers[] = strtolower(trim($header));
        }

        if (in_array('', $headers, true) || count($headers) !== count(array_unique($headers))) {
            throw new UnexpectedValueException('CSV header contains an empty or duplicate column.');
        }

        $missingColumns = array_diff(self::REQUIRED_COLUMNS, $headers);

        if ($missingColumns !== []) {
            throw new UnexpectedValueException(
                'CSV header is missing required columns: '.implode(', ', $missingColumns)
            );
        }

        return $headers;
    }
}
