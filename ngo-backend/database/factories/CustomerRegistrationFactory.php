<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\CustomerRegistration;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerRegistration>
 */
class CustomerRegistrationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'registration_code' => 'REG-'.fake()->unique()->bothify('########'),
            'branch_id' => Branch::factory(),
            'staff_id' => User::factory(),
            'status' => 'draft',
            'payload' => [],
        ];
    }
}
