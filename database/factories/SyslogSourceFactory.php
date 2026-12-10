<?php

namespace Database\Factories;

use App\Models\SyslogSource;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SyslogSource> */
class SyslogSourceFactory extends Factory
{
    protected $model = SyslogSource::class;

    public function definition(): array
    {
        return [
            'source_ip' => $this->faker->unique()->ipv4(),
            'device_id' => null,
            'last_hostname' => null,
            'message_count' => 0,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ];
    }
}
