<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use App\Import\EnrolmentCsvReader;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UnexpectedValueException;

class EnrolmentCsvReaderTest extends TestCase
{
    public function test_it_streams_data_rows_with_normalized_headers_and_preserved_values(): void
    {
        $path = $this->createCsvFile(
            "\xEF\xBB\xBFEmail,First_Name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes\n".
            "user@example.com,Sam,O'Neil,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00,\"Transfer, campus B\"\n".
            "next@example.com,Lee,Smith,CS102,teacher,2026-03-12T09:00:00,2026-11-12T17:00:00,active,2026-02-12T08:00:00,\n"
        );

        try {
            $rows = iterator_to_array((new EnrolmentCsvReader)->read($path));
        } finally {
            unlink($path);
        }

        $this->assertSame([1, 2], array_keys($rows));
        $this->assertSame('Transfer, campus B', $rows[1]['values']['notes']);
        $this->assertSame('Sam', $rows[1]['values']['first_name']);
        $this->assertSame('next@example.com', $rows[2]['values']['email']);
    }

    public function test_it_rejects_a_header_missing_required_columns(): void
    {
        $path = $this->createCsvFile("email,first_name\nuser@example.com,Sam\n");

        try {
            $this->expectException(UnexpectedValueException::class);
            iterator_to_array((new EnrolmentCsvReader)->read($path));
        } finally {
            unlink($path);
        }
    }

    public function test_it_rejects_rows_with_more_fields_than_the_header(): void
    {
        $path = $this->createCsvFile(
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n".
            "user@example.com,Sam,Smith,CS101,student,2026-03-11,2026-11-11,active,2026-02-11,unexpected\n"
        );

        try {
            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessage('data row 1');
            iterator_to_array((new EnrolmentCsvReader)->read($path));
        } finally {
            unlink($path);
        }
    }

    public function test_it_reports_a_missing_file(): void
    {
        $path = sys_get_temp_dir().'/missing-enrolments-'.bin2hex(random_bytes(8)).'.csv';

        $this->expectException(RuntimeException::class);
        iterator_to_array((new EnrolmentCsvReader)->read($path));
    }

    public function test_it_reads_two_hundred_thousand_rows_without_retaining_them_in_memory(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'enrolment-csv-');
        $stream = fopen($path, 'wb');

        if ($stream === false) {
            self::fail('Unable to create temporary CSV fixture.');
        }

        fwrite(
            $stream,
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
        );

        for ($row = 0; $row < 200_000; $row++) {
            fwrite(
                $stream,
                "user{$row}@example.test,First,Last,CS101,student,2026-03-11T09:00:00,".
                "2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
            );
        }

        fclose($stream);

        try {
            $startMemory = memory_get_usage();
            memory_reset_peak_usage();
            $rowCount = 0;

            foreach ((new EnrolmentCsvReader)->read($path) as $_row) {
                $rowCount++;
            }

            $peakMemoryIncrease = memory_get_peak_usage() - $startMemory;
        } finally {
            unlink($path);
        }

        $this->assertSame(200_000, $rowCount);
        $this->assertLessThan(32 * 1024 * 1024, $peakMemoryIncrease);
    }

    private function createCsvFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'enrolment-csv-');

        if ($path === false || file_put_contents($path, $contents) === false) {
            self::fail('Unable to create temporary CSV fixture.');
        }

        return $path;
    }
}
