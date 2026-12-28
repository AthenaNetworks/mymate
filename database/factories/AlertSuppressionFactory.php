<?php

namespace Database\Factories;

use App\Models\AlertSuppression;
use App\Models\Device;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AlertSuppression> */
class AlertSuppressionFactory extends Factory
{
    protected $model = AlertSuppression::class;

    public function definition(): array
    {
        return [
            'device_id' => Device::factory(),
            'reason' => 'Bad power at the tower',
            'starts_at' => now(),
            'expires_at' => now()->addHours(4),
        ];
    }
}
