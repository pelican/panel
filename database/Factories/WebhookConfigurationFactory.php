<?php

namespace Database\Factories;

use App\Models\WebhookConfiguration;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

#[UseModel(WebhookConfiguration::class)]
class WebhookConfigurationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->words(2, true),
            'endpoint' => fake()->url(),
            'description' => fake()->sentence(),
            'events' => [],
        ];
    }
}
