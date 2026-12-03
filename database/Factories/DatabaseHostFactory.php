<?php

namespace Database\Factories;

use App\Models\DatabaseHost;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

#[UseModel(DatabaseHost::class)]
class DatabaseHostFactory extends Factory
{
    /**
     * Define the model's default state.
     */
    public function definition(): array
    {
        return [
            'name' => $this->faker->colorName(),
            'host' => $this->faker->unique()->ipv4(),
            'port' => 3306,
            'username' => $this->faker->colorName(),
            'password' => $this->faker->word(),
        ];
    }
}
