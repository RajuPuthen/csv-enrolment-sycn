<?php

declare(strict_types=1);

namespace App\Import;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

class EnrolmentRowValidator
{
    /**
     * @var list<string>
     */
    private const REQUIRED_FIELDS = [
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
     * @param  array{line: int, values: array<string, ?string>}  $row
     * @return array{line: int, values: array<string, string|null>, validation_error: string|null}
     */
    public function validate(array $row): array
    {
        $line = $row['line'] ?? null;

        if (! is_int($line) || $line < 1) {
            throw new InvalidArgumentException('Each CSV row must have a positive integer line.');
        }

        $rawValues = $row['values'] ?? [];
        $values = [];

        foreach (self::REQUIRED_FIELDS as $field) {
            $rawValue = $rawValues[$field] ?? null;
            $values[$field] = is_string($rawValue) ? trim($rawValue) : '';
        }

        if (in_array('', $values, true)) {
            return $this->result($line, $values, 'missing_field');
        }

        $values['email'] = mb_strtolower($values['email'], 'UTF-8');

        if (filter_var($values['email'], FILTER_VALIDATE_EMAIL) === false) {
            return $this->result($line, $values, 'invalid_email');
        }

        $values['role'] = mb_strtolower($values['role'], 'UTF-8');

        if (! in_array($values['role'], ['student', 'teacher', 'assistant'], true)) {
            return $this->result($line, $values, 'invalid_role');
        }

        $values['status'] = mb_strtolower($values['status'], 'UTF-8');

        if (! in_array($values['status'], ['active', 'suspended'], true)) {
            return $this->result($line, $values, 'invalid_status');
        }

        $timestamps = [];

        foreach (['starts_at', 'ends_at', 'source_updated_at'] as $field) {
            $timestamp = $this->localAucklandTimestamp($values[$field]);

            if ($timestamp === null) {
                return $this->result($line, $values, 'bad_date');
            }

            $timestamps[$field] = $timestamp;
        }

        if ($timestamps['ends_at'] < $timestamps['starts_at']) {
            return $this->result($line, $values, 'ends_before_start');
        }

        $values['email'] = trim($values['email']);
        $values['first_name'] = $this->normalizeName($values['first_name']);
        $values['last_name'] = $this->normalizeName($values['last_name']);
        $values['course_code'] = mb_strtoupper($values['course_code'], 'UTF-8');
        $values = array_replace($values, $timestamps);

        return $this->result($line, $values, null);
    }

    private function normalizeName(string $value): string
    {
        $collapsedWhitespace = preg_replace('/\s+/u', ' ', trim($value));
        $normalized = $collapsedWhitespace ?? trim($value);

        return mb_convert_case(mb_strtolower($normalized, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
    }

    private function localAucklandTimestamp(string $value): ?string
    {
        if (! preg_match(
            '/\A(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?\z/D',
            $value,
            $matches
        )) {
            return null;
        }

        $wallClock = $matches[1];
        $microseconds = str_pad($matches[2] ?? '', 6, '0');
        $utcZone = new DateTimeZone('UTC');
        $localZone = new DateTimeZone('Pacific/Auckland');
        $wallTime = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $wallClock, $utcZone);
        $errors = DateTimeImmutable::getLastErrors();

        if (
            $wallTime === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $wallTime->format('Y-m-d\TH:i:s') !== $wallClock
        ) {
            return null;
        }

        $wallTimestamp = $wallTime->getTimestamp();
        $transitions = $localZone->getTransitions($wallTimestamp - 86_400, $wallTimestamp + 86_400);

        if ($transitions === false) {
            return null;
        }

        $candidateTimestamp = null;
        $offsets = array_unique(array_column($transitions, 'offset'));

        foreach ($offsets as $offset) {
            $candidate = (new DateTimeImmutable('@'.($wallTimestamp - $offset)))
                ->setTimezone($localZone);

            if ($candidate->format('Y-m-d\TH:i:s') !== $wallClock) {
                continue;
            }

            if ($candidateTimestamp !== null) {
                return null;
            }

            $candidateTimestamp = $candidate->getTimestamp();
        }

        if ($candidateTimestamp === null) {
            return null;
        }

        $utcTime = DateTimeImmutable::createFromFormat(
            'U.u',
            $candidateTimestamp.'.'.$microseconds,
            $utcZone
        );

        return $utcTime === false
            ? null
            : $utcTime->format('Y-m-d\TH:i:s.uP');
    }

    /**
     * @param  array<string, string|null>  $values
     * @return array{line: int, values: array<string, string|null>, validation_error: string|null}
     */
    private function result(int $line, array $values, ?string $reason): array
    {
        return [
            'line' => $line,
            'values' => $values,
            'validation_error' => $reason,
        ];
    }
}
