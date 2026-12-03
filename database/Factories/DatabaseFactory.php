<?php

namespace Database\Factories;

use App\Models\Database;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

#[UseModel(Database::class)]
class DatabaseFactory extends Factory
{
    /**
     * Define the model's default state.
     */
    public function definition(): array
    {
        static $password;

        return [
            'database' => Str::random(10),
            'username' => Str::random(10),
            'remote' => '%',
            'password' => $password ?: 'test123',
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ];
    }
}
