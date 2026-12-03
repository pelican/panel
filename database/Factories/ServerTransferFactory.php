<?php

namespace Database\Factories;

use App\Models\ServerTransfer;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

#[UseModel(ServerTransfer::class)]
class ServerTransferFactory extends Factory
{
    /**
     * Define the model's default state.
     */
    public function definition(): array
    {
        return [
            'old_additional_allocations' => [],
            'new_additional_allocations' => [],
            'successful' => null,
            'archived' => false,
        ];
    }
}
