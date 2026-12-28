<?php

namespace Database\Factories;

use App\Models\Promotion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Promotion>
 */
class PromotionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->bothify('CUPON-####??'),
            'type' => Promotion::TYPE_PERCENTAGE,
            'value' => '10.00',
            'starts_at' => null,
            'ends_at' => null,
            'max_uses' => null,
            'is_active' => true,
        ];
    }
}
