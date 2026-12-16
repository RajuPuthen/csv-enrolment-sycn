<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use App\Import\EnrolmentRowValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EnrolmentRowValidatorTest extends TestCase
{
    public function test_it_normalizes_email_names_and_local_times_to_utc(): void
    {
        $result = (new EnrolmentRowValidator)->validate([
            'line' => 1,
            'values' => [
                'email' => ' USER1@EXAMPLE.COM ',
                'first_name' => '  lINH   NAKAMURA ',
                'last_name' => " o'neil ",
                'course_code' => ' cs101 ',
                'role' => ' STUDENT ',
                'starts_at' => '2026-03-11T09:00:00',
                'ends_at' => '2026-11-11T17:00:00',
                'status' => ' ACTIVE ',
                'source_updated_at' => '2026-02-11T08:00:00',
            ],
        ]);

        $this->assertSame(null, $result['validation_error']);
        $this->assertSame('user1@example.com', $result['values']['email']);
        $this->assertSame('Linh Nakamura', $result['values']['first_name']);
        $this->assertSame("O'neil", $result['values']['last_name']);
        $this->assertSame('CS101', $result['values']['course_code']);
        $this->assertSame('student', $result['values']['role']);
        $this->assertSame('active', $result['values']['status']);
        $this->assertSame('2026-03-10T20:00:00.000000+00:00', $result['values']['starts_at']);
        $this->assertSame('2026-11-11T04:00:00.000000+00:00', $result['values']['ends_at']);
        $this->assertSame('2026-02-10T19:00:00.000000+00:00', $result['values']['source_updated_at']);
    }

    #[DataProvider('invalidRowReasons')]
    public function test_it_returns_the_specific_reason_for_invalid_rows(
        array $values,
        string $reason
    ): void {
        $result = (new EnrolmentRowValidator)->validate([
            'line' => 1,
            'values' => $values,
        ]);

        $this->assertSame($reason, $result['validation_error']);
    }

    public static function invalidRowReasons(): array
    {
        $validValues = [
            'email' => 'user@example.test',
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'course_code' => 'CS101',
            'role' => 'student',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ];

        return [
            'missing field' => [
                array_replace($validValues, ['last_name' => '  ']),
                'missing_field',
            ],
            'invalid email' => [
                array_replace($validValues, ['email' => 'not-an-email']),
                'invalid_email',
            ],
            'invalid role' => [
                array_replace($validValues, ['role' => 'observer']),
                'invalid_role',
            ],
            'invalid status' => [
                array_replace($validValues, ['status' => 'archived']),
                'invalid_status',
            ],
            'bad calendar date' => [
                array_replace($validValues, ['starts_at' => '2026-02-30T09:00:00']),
                'bad_date',
            ],
            'timestamp with offset' => [
                array_replace($validValues, ['starts_at' => '2026-03-11T09:00:00+13:00']),
                'bad_date',
            ],
            'nonexistent daylight saving time' => [
                array_replace($validValues, ['starts_at' => '2026-09-27T02:30:00']),
                'bad_date',
            ],
            'ambiguous daylight saving time' => [
                array_replace($validValues, ['starts_at' => '2026-04-05T02:30:00']),
                'bad_date',
            ],
            'end before start' => [
                array_replace($validValues, [
                    'starts_at' => '2026-11-11T17:00:00',
                    'ends_at' => '2026-03-11T09:00:00',
                ]),
                'ends_before_start',
            ],
        ];
    }
}
