<?php

namespace Database\Factories;

use App\Models\Enrolment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Enrolment>
 */
class EnrolmentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'email' => fake()->unique()->safeEmail(),
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'course_code' => fake()->unique()->bothify('???###'),
            'role' => fake()->randomElement(['student', 'teacher', 'assistant']),
            'starts_at' => '2026-03-11 09:00:00',
            'ends_at' => '2026-11-11 17:00:00',
            'status' => fake()->randomElement(['active', 'suspended']),
            'source_updated_at' => '2026-02-11 08:00:00',
            'sync_rev' => '80bf0e70',
            'source_present' => true,
            'last_synced_at' => null,
        ];
    }
}
