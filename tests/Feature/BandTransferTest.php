<?php

namespace Tests\Feature;

use App\Models\Band;
use App\Models\Collection;
use App\Models\Event;
use App\Models\EventInvite;
use App\Models\Media;
use App\Models\Track;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BandTransferTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Band $from;

    private Band $to;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->user = User::factory()->create();
        $this->from = $this->user->currentBand();
        $this->to = $this->user->createBand('Second Band');
    }

    public function test_a_track_moves_and_leaves_its_event_and_collections(): void
    {
        $event = Event::factory()->for($this->user)->create();
        $track = Track::factory()->for($this->user)->create(['event_id' => $event->id, 'share_token' => 'keep-me']);
        $collection = Collection::factory()->for($this->user)->create();
        $collection->tracks()->attach($track);

        $this->actingAs($this->user)->from('/tracks')
            ->post(route('tracks.transfer', $track), ['band_id' => $this->to->id])
            ->assertRedirect('/tracks');

        $track->refresh();
        $this->assertSame($this->to->id, $track->band_id);
        $this->assertNull($track->event_id);
        $this->assertSame('keep-me', $track->share_token);
        $this->assertSame(0, $collection->tracks()->count());
        // Moving one item doesn't pull the user out of the band they're tidying.
        $this->assertSame($this->from->id, $this->user->fresh()->current_band_id);
    }

    public function test_media_moves_without_touching_its_stored_object(): void
    {
        $event = Event::factory()->for($this->user)->create();
        $media = Media::factory()->for($this->user)->create(['event_id' => $event->id]);
        $collection = Collection::factory()->for($this->user)->create();
        $collection->media()->attach($media);
        $key = $media->s3_key;

        $this->actingAs($this->user)
            ->post(route('media.transfer', $media), ['band_id' => $this->to->id])
            ->assertRedirect();

        $media->refresh();
        $this->assertSame($this->to->id, $media->band_id);
        $this->assertNull($media->event_id);
        $this->assertSame($key, $media->s3_key);
        $this->assertSame(0, $collection->media()->count());
    }

    public function test_an_event_takes_its_contents_along(): void
    {
        $event = Event::factory()->for($this->user)->shared()->create();
        $track = Track::factory()->for($this->user)->create(['event_id' => $event->id]);
        $media = Media::factory()->for($this->user)->create(['event_id' => $event->id]);
        $loose = Track::factory()->for($this->user)->create();
        $invite = EventInvite::factory()->for($event)->create();
        $collection = Collection::factory()->for($this->user)->create();
        $collection->tracks()->attach([$track->id, $loose->id]);
        $collection->media()->attach($media);

        $this->actingAs($this->user)
            ->post(route('events.transfer', $event), ['band_id' => $this->to->id])
            ->assertRedirect(route('events.show', $event));

        foreach ([$event, $track, $media] as $moved) {
            $this->assertSame($this->to->id, $moved->fresh()->band_id);
        }
        $this->assertSame($event->id, $track->fresh()->event_id);
        $this->assertSame($event->id, $media->fresh()->event_id);
        $this->assertSame($event->share_token, $event->fresh()->share_token);
        $this->assertModelExists($invite);

        $this->assertSame($this->from->id, $loose->fresh()->band_id);
        $this->assertSame([$loose->id], $collection->tracks()->pluck('tracks.id')->all());
        $this->assertSame(0, $collection->media()->count());

        $this->get(route('events.show', $event))
            ->assertInertia(fn ($page) => $page->where('auth.band.id', $this->to->id));
    }

    public function test_the_target_must_be_another_band_the_user_is_in(): void
    {
        $track = Track::factory()->for($this->user)->create();
        $foreign = User::factory()->create()->currentBand();

        foreach ([$foreign->id, $this->from->id, null] as $bandId) {
            $this->actingAs($this->user)
                ->post(route('tracks.transfer', $track), ['band_id' => $bandId])
                ->assertSessionHasErrors('band_id');
        }

        $this->assertSame($this->from->id, $track->fresh()->band_id);
    }

    public function test_cannot_take_content_from_a_band_you_are_not_in(): void
    {
        $stranger = User::factory()->create();
        $event = Event::factory()->for($stranger)->create();
        $track = Track::factory()->for($stranger)->create();
        $media = Media::factory()->for($stranger)->create();

        $this->actingAs($this->user);
        $this->post(route('events.transfer', $event), ['band_id' => $this->to->id])->assertForbidden();
        $this->post(route('tracks.transfer', $track), ['band_id' => $this->to->id])->assertForbidden();
        $this->post(route('media.transfer', $media), ['band_id' => $this->to->id])->assertForbidden();
    }

    public function test_the_old_band_cannot_reclaim_a_moved_tracks_objects(): void
    {
        Storage::fake('s3');
        $group = "bands/{$this->from->id}/01JABCDEFGHJKMNPQRSTVWXYZ0";
        $track = Track::factory()->for($this->user)->create(['s3_key' => null]);
        $track->channels()->create(['channel_index' => 0, 's3_key' => "$group/ch00.webm", 'peaks_s3_key' => "$group/ch00.peaks.json", 'size' => 1]);
        foreach (['ch00.webm', 'ch00.peaks.json', 'ch01.webm'] as $file) {
            Storage::disk('s3')->put("$group/$file", 'bytes');
        }
        $track->transferTo($this->to);

        // A fresh opus key, but the moved track's audio passed off as peaks.
        $this->actingAs($this->user)->postJson(route('tracks.store'), [
            'original_name' => 'sneaky.wav',
            'duration_seconds' => 1,
            'sample_rate' => 48000,
            'channels' => [['index' => 0, 'opus_key' => "$group/ch01.webm", 'peaks_key' => "$group/ch00.webm", 'size' => 1]],
        ])->assertStatus(409);

        $this->assertSame(0, $this->from->tracks()->count());
    }
}
