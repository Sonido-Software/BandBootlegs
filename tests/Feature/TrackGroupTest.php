<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Track;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The Library's group actions: several ticked songs at once. */
class TrackGroupTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Queue::fake();
        $this->user = User::factory()->create();
    }

    public function test_several_songs_are_deleted_with_their_files(): void
    {
        Storage::fake(config('filesystems.tracks_disk'));
        [$one, $two, $kept] = Track::factory()->for($this->user)->count(3)->create();
        $one->update(['mix_key' => 'bands/1/x/mix-1.m4a']);
        Storage::disk(config('filesystems.tracks_disk'))->put('bands/1/x/mix-1.m4a', 'audio');

        $this->actingAs($this->user)->from('/tracks')
            ->delete(route('tracks.destroy-many'), ['track_ids' => [$one->id, $two->id]])
            ->assertRedirect('/tracks');

        $this->assertSame([$kept->id], Track::pluck('id')->all());
        Storage::disk(config('filesystems.tracks_disk'))->assertMissing('bands/1/x/mix-1.m4a');
    }

    public function test_several_songs_move_to_another_band(): void
    {
        $from = $this->user->currentBand();
        $to = $this->user->createBand('Second Band');
        $this->user->switchBand($from);
        $event = Event::factory()->for($this->user)->create();
        $tracks = Track::factory()->for($this->user)->count(2)->create(['event_id' => $event->id]);

        $this->actingAs($this->user)
            ->post(route('tracks.transfer-many'), ['track_ids' => $tracks->modelKeys(), 'band_id' => $to->id])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, $to->tracks()->whereNull('event_id')->count());
    }

    public function test_one_song_of_another_band_stops_the_whole_group(): void
    {
        $mine = Track::factory()->for($this->user)->create();
        $theirs = Track::factory()->for(User::factory()->create())->create();
        $to = $this->user->createBand('Second Band');
        $this->user->switchBand($mine->band);
        $ids = [$mine->id, $theirs->id];

        $this->actingAs($this->user)
            ->delete(route('tracks.destroy-many'), ['track_ids' => $ids])
            ->assertSessionHasErrors('track_ids.1');
        $this->actingAs($this->user)
            ->post(route('tracks.transfer-many'), ['track_ids' => $ids, 'band_id' => $to->id])
            ->assertSessionHasErrors('track_ids.1');

        $this->assertModelExists($theirs);
        $this->assertSame($mine->band_id, $mine->fresh()->band_id);
    }

    public function test_songs_only_move_to_a_band_the_user_is_in(): void
    {
        $track = Track::factory()->for($this->user)->create();
        $elsewhere = User::factory()->create()->currentBand();

        $this->actingAs($this->user)
            ->post(route('tracks.transfer-many'), ['track_ids' => [$track->id], 'band_id' => $elsewhere->id])
            ->assertSessionHasErrors('band_id');

        $this->assertSame($track->band_id, $track->fresh()->band_id);
    }

    public function test_putting_songs_in_an_event_leaves_other_bands_songs_alone(): void
    {
        $event = Event::factory()->for($this->user)->create();
        $mine = Track::factory()->for($this->user)->create();
        $theirs = Track::factory()->for(User::factory()->create())->create();

        $this->actingAs($this->user)
            ->post(route('events.tracks.attach', $event), ['track_ids' => [$mine->id, $theirs->id]]);

        $this->assertSame([$mine->id], $event->tracks()->pluck('id')->all());
        $this->assertNull($theirs->fresh()->event_id);
    }

    public function test_guests_cannot_use_group_actions(): void
    {
        $track = Track::factory()->create();

        $this->delete(route('tracks.destroy-many'), ['track_ids' => [$track->id]])->assertRedirect('/login');
        $this->assertModelExists($track);
    }

    public function test_the_library_counts_songs_not_in_an_event(): void
    {
        $event = Event::factory()->for($this->user)->create();
        Track::factory()->for($this->user)->create(['event_id' => $event->id]);
        Track::factory()->for($this->user)->count(2)->create();

        // The same count with the filter on or off.
        foreach (['/tracks', '/tracks?unfiled=1'] as $url) {
            $this->actingAs($this->user)->get($url)
                ->assertInertia(fn ($page) => $page->where('unfiledCount', 2));
        }
    }
}
