<?php

declare(strict_types=1);

namespace Awcodes\Vitals\Database\Factories;

use Awcodes\Vitals\Models\MonitorGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MonitorGroup> */
final class MonitorGroupFactory extends Factory
{
    protected $model = MonitorGroup::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => $this->faker->unique()->words(2, asText: true),
        ];
    }
}
