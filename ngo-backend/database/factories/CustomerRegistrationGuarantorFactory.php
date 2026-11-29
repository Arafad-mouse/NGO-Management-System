<?php

namespace Database\Factories;

use App\Models\CustomerRegistration;
use App\Models\CustomerRegistrationGuarantor;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerRegistrationGuarantor>
 */
class CustomerRegistrationGuarantorFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_registration_id' => CustomerRegistration::factory(),
            'status' => 'pending_verification',
            'payload' => [
                'fullName' => fake()->name(),
                'phone' => '+252'.fake()->numerify('#########'),
            ],
        ];
    }
}
