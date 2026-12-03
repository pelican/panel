<?php

namespace Database\Factories;

use App\Enums\SubuserPermission;
use App\Models\Subuser;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

#[UseModel(Subuser::class)]
class SubuserFactory extends Factory
{
    /**
     * Define the model's default state.
     */
    public function definition(): array
    {
        return [
            'permissions' => [
                SubuserPermission::WebsocketConnect->value,
            ],
        ];
    }
}
