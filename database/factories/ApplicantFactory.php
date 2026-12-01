<?php

namespace Database\Factories;

use App\Models\Agency;
use App\Models\Position;
use App\Models\StatusCode;
use Illuminate\Database\Eloquent\Factories\Factory;

class ApplicantFactory extends Factory
{
    public function definition(): array
    {
        return [
            'agency_id'   => Agency::factory(),
            'first_name'  => fake()->firstName(),
            'last_name'   => fake()->lastName(),
            'birthdate'   => fake()->date(max: '-18 years'),
            'gender'      => fake()->randomElement(['male', 'female']),
            'has_passport' => fake()->randomElement(['with', 'without']),
            'contact'     => fake()->phoneNumber(),
            'email'       => fake()->safeEmail(),
            'agent_id'    => null,
            'status_code' => 0,
            'status'      => 'active',
            // The applicants index defaults to the SKILLED tab, which asks
            // "who holds a skilled position?" (Applicant::scopeOfType). A row
            // with no position answers no and disappears from the default
            // list, so a test that only wants a visible applicant would have
            // to know to attach one. Position::scopeSkilled() treats a null
            // category as skilled, so this is the cheapest honest default.
            'position_id' => Position::factory(),
            'full_body_photo' => null,
        ];
    }

    public function withStatus(int $code): static
    {
        return $this->state(fn(array $attrs) => ['status_code' => $code]);
    }

    public function inactive(): static
    {
        return $this->state(fn(array $attrs) => ['status' => 'inactive']);
    }
}
