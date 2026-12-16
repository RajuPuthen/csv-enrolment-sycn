<?php

namespace App\Models;

use Database\Factories\EnrolmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'email',
    'first_name',
    'last_name',
    'course_code',
    'role',
    'starts_at',
    'ends_at',
    'status',
    'source_updated_at',
    'sync_rev',
    'source_present',
    'last_synced_at',
])]
class Enrolment extends Model
{
    /** @use HasFactory<EnrolmentFactory> */
    use HasFactory;

    protected $attributes = [
        'sync_rev' => '80bf0e70',
        'source_present' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'source_updated_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'source_present' => 'boolean',
        ];
    }
}
