<?php

namespace Database\Factories;

use App\Models\Band;
use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Band>
 */
class BandFactory extends Factory
{
    protected $model = Band::class;

    public function definition(): array
    {
        return [
            'name' => fake()->words(2, true),
            'share_token' => null,
        ];
    }

    /**
     * The band a factory-made item lands in when no band_id is given: its
     * event's band, else its creator's current band. Lets tests keep writing
     * `->for($user)` and get content that user's band owns.
     */
    public static function resolveFor(array $attributes): int
    {
        if (! empty($attributes['event_id'])) {
            return Event::findOrFail($attributes['event_id'])->band_id;
        }

        if (! empty($attributes['user_id'])) {
            return User::findOrFail($attributes['user_id'])->currentBand()->id;
        }

        return Band::factory()->create()->id;
    }
}
