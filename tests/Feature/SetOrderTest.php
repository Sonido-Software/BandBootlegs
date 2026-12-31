<?php

namespace Tests\Feature;

use App\Models\Band;
use App\Models\Event;
use App\Models\Track;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SetOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        $this->user = User::factory()->create();
        $this->event = Event::factory()->for($this->user)->create();
    }

    private function song(string $name, bool $inEvent = true): Track
    {
        return Track::factory()->for($this->user)->withChannels()->create([
            'original_name' => $name,
            'event_id' => $inEvent ? $this->event->id : null,
        ]);
    }

    /** @return list<string> */
    private function set(): array
    {
        return $this->event->tracks()->pluck('original_name')->all();
    }

    private function reorder(array $ids, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->user)
            ->patchJson(route('events.tracks.order', $this->event), ['track_ids' => $ids]);
    }

    public function test_an_upload_into_the_event_lands_last(): void
    {
        Storage::fake('local');
        config(['filesystems.tracks_disk' => 'local']);
        $this->song('First');
        $this->song('Second');

        $init = $this->actingAs($this->user)->postJson(route('tracks.channels.init'), ['channels' => 1])->json('targets.0');
        Storage::disk('local')->put($init['opus_key'], 'x');
        Storage::disk('local')->put($init['peaks_key'], '{}');

        $this->post(route('tracks.store'), [
            'original_name' => 'New',
            'event_id' => $this->event->id,
            'duration_seconds' => 10,
            'sample_rate' => 48000,
            'channels' => [['index' => 0, 'opus_key' => $init['opus_key'], 'peaks_key' => $init['peaks_key'], 'size' => 1]],
        ])->assertRedirect();

        $this->assertSame(['First', 'Second', 'New'], $this->set());
    }

    public function test_songs_added_later_go_to_the_end_in_the_order_given(): void
    {
        $this->song('First');
        $a = $this->song('A', inEvent: false);
        $b = $this->song('B', inEvent: false);

        $this->actingAs($this->user)
            ->post(route('events.tracks.attach', $this->event), ['track_ids' => [$b->id, $a->id]])
            ->assertRedirect();

        $this->assertSame(['First', 'B', 'A'], $this->set());
    }

    public function test_adding_a_song_that_is_already_in_the_set_leaves_it_where_it_is(): void
    {
        $first = $this->song('First');
        $this->song('Second');

        $this->actingAs($this->user)->post(route('events.tracks.attach', $this->event), ['track_ids' => [$first->id]]);

        $this->assertSame(['First', 'Second'], $this->set());
    }

    public function test_filing_a_song_from_the_library_puts_it_last(): void
    {
        $loose = $this->song('Loose', inEvent: false);
        $this->song('First');

        $this->actingAs($this->user)
            ->patchJson(route('tracks.update', $loose), ['event_id' => $this->event->id])
            ->assertOk();

        $this->assertSame(['First', 'Loose'], $this->set());
    }

    public function test_a_song_taken_out_and_put_back_goes_to_the_end(): void
    {
        $first = $this->song('First');
        $this->song('Second');

        $this->actingAs($this->user)->delete(route('events.tracks.detach', [$this->event, $first]));
        $this->assertSame(['Second'], $this->set());
        $this->assertNull($first->fresh()->position);

        $this->post(route('events.tracks.attach', $this->event), ['track_ids' => [$first->id]]);
        $this->assertSame(['Second', 'First'], $this->set());
    }

    public function test_the_band_can_reorder_and_every_page_shows_the_same_order(): void
    {
        $a = $this->song('A');
        $b = $this->song('B');
        $c = $this->song('C');
        $this->event->update(['share_token' => 'event-token']);
        $this->event->band->update(['share_token' => 'band-token']);

        $this->reorder([$c->id, $a->id, $b->id])->assertNoContent();

        $pages = [
            route('events.show', $this->event),
            route('events.shared', 'event-token'),
            route('profile.shared.event', ['band-token', $this->event]),
        ];
        foreach ($pages as $url) {
            $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
                ->where('event.tracks.0.name', 'C')
                ->where('event.tracks.1.name', 'A')
                ->where('event.tracks.2.name', 'B'));
        }
    }

    public function test_a_song_the_sender_did_not_know_about_stays_at_the_end(): void
    {
        $a = $this->song('A');
        $b = $this->song('B');
        $this->song('Just uploaded');

        $this->reorder([$b->id, $a->id])->assertNoContent();

        $this->assertSame(['B', 'A', 'Just uploaded'], $this->set());
    }

    public function test_another_band_cannot_reorder(): void
    {
        $a = $this->song('A');
        $b = $this->song('B');

        $this->reorder([$b->id, $a->id], User::factory()->create())->assertForbidden();

        $this->assertSame(['A', 'B'], $this->set());
    }

    public function test_only_songs_in_the_event_can_be_ordered(): void
    {
        $a = $this->song('A');
        $loose = $this->song('Loose', inEvent: false);

        $this->reorder([$loose->id, $a->id])->assertUnprocessable();
        $this->reorder([$a->id, $a->id])->assertUnprocessable();
        $this->reorder([[$a->id]])->assertUnprocessable();

        $this->assertNull($loose->fresh()->position);
    }

    public function test_guests_cannot_reorder(): void
    {
        $a = $this->song('A');

        $this->patchJson(route('events.tracks.order', $this->event), ['track_ids' => [$a->id]])->assertUnauthorized();
    }

    public function test_the_set_keeps_its_order_when_the_event_moves_to_another_band(): void
    {
        $a = $this->song('A');
        $b = $this->song('B');
        $this->reorder([$b->id, $a->id]);

        $this->event->fresh()->transferTo(Band::factory()->create());

        $this->assertSame(['B', 'A'], $this->set());
    }

    public function test_a_song_page_links_to_its_neighbours_in_the_set(): void
    {
        $a = $this->song('A');
        $b = $this->song('B');
        $c = $this->song('C');
        $this->event->update(['share_token' => 'event-token']);

        $this->get(route('events.shared.track-show', ['event-token', $b]))
            ->assertInertia(fn ($page) => $page
                ->where('track.event_id', $this->event->id) // playback reports name the show by number
                ->where('set.event', $this->event->name)
                ->where('set.band', $this->event->band->name)
                ->where('set.number', 2)
                ->where('set.total', 3)
                ->where('set.previous.url', route('events.shared.track-show', ['event-token', $a]))
                ->where('set.next.url', route('events.shared.track-show', ['event-token', $c])));

        $this->get(route('events.shared.track-show', ['event-token', $a]))
            ->assertInertia(fn ($page) => $page->where('set.previous', null)->where('set.next.name', 'B'));
    }

    public function test_the_migration_starts_existing_songs_in_upload_order(): void
    {
        $second = $this->song('Second');
        $first = $this->song('First');
        Track::whereKey($first->id)->update(['created_at' => now()->subDay()]);

        $migration = require database_path('migrations/2026_12_30_000001_add_position_to_tracks.php');
        $migration->down();
        $migration->up();

        $this->assertSame(1, $first->fresh()->position);
        $this->assertSame(2, $second->fresh()->position);
    }
}
