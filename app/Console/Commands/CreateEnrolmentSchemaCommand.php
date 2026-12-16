<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('create-schema')]
#[Description('Run pending database migrations')]
class CreateEnrolmentSchemaCommand extends Command
{
    public function handle(): int
    {
        return $this->call('migrate', ['--force' => true]);
    }
}
