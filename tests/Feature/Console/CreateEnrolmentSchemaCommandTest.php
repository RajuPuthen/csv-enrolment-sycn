<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreateEnrolmentSchemaCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_schema_runs_migrations_successfully(): void
    {
        $this->artisan('create-schema')
            ->assertSuccessful();

        $this->assertDatabaseCount('enrolments', 0);
    }
}
