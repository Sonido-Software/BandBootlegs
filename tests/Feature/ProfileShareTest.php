<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Media;
use App\Models\Track;
use App\Models\User;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class ProfileShareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // These tests render full Inertia pages; stub Vite (no built manifest).
        $this->withoutVite();
    }

    public function test_share_then_unshare_toggles_token(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('bands.share', $user->currentBand()))
            ->assertOk()
            ->assertJsonStructure(['share_url']);
        $this->assertNotNull($user->currentBand()->fresh()->share_token);

        $this->actingAs($user)
            ->deleteJson(route('bands.unshare', $user->currentBand()))
            ->assertNoContent();
        $this->assertNull($user->currentBand()->fresh()->share_token);
    }

    public function test_band_settings_expose_share_url_only_when_shared(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/band')
            ->assertInertia(fn ($page) => $page->component('Bands/Edit')->where('band.share_url', null));

        $user->currentBand()->update(['share_token' => Str::random(32)]);

        $this->actingAs($user)->get('/band')
            ->assertInertia(fn ($page) => $page->where('band.share_url', route('profile.shared', $user->currentBand()->share_token)));
    }

    public function test_only_the_band_owner_can_toggle_its_public_page(): void
    {
        $owner = User::factory()->create();
        $band = $owner->currentBand();
        $member = User::factory()->create();
        $band->members()->attach($member->id, ['role' => 'member']);

        $this->actingAs($member)->postJson(route('bands.share', $band))->assertForbidden();
        $this->assertNull($band->fresh()->share_token);
    }

    public function test_public_profile_lists_all_owned_events_including_future_ones(): void
    {
        $user = $this->sharedUser(['name' => 'Ben']);
        Event::factory()->for($user)->create(['name' => 'First Show']);

        // Another user's event must never appear.
        Event::factory()->for(User::factory())->create(['name' => 'Someone Else']);

        // An event created "later" is still covered by the same link.
        Event::factory()->for($user)->create(['name' => 'Later Show']);

        $this->get("/u/{$user->currentBand()->share_token}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Profile/Shared')
                ->where('name', 'Ben')
                ->has('events', 2)
                ->where('events', fn ($events) => collect($events)->pluck('name')->doesntContain('Someone Else'))
            );
    }

    public function test_unknown_profile_token_404s(): void
    {
        $this->get('/u/'.Str::random(32))->assertNotFound();
    }

    public function test_event_page_renders_through_profile_token(): void
    {
        config(['filesystems.tracks_disk' => 'local']);

        $user = $this->sharedUser();
        $event = Event::factory()->for($user)->create();
        Track::factory()->for($user)->withChannels()->create(['event_id' => $event->id]);

        $this->get("/u/{$user->currentBand()->share_token}/events/{$event->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Events/Show')
                ->where('canEdit', false)
                ->has('event.tracks', 1)
                // The per-event token is never leaked through the profile view.
                ->where('event.share_url', null)
            );
    }

    public function test_track_page_through_profile_token_links_back_to_profile_and_event(): void
    {
        $user = $this->sharedUser(['name' => 'Sam']);
        $event = Event::factory()->for($user)->create(['name' => 'Fall Show']);
        $track = Track::factory()->for($user)->withChannels()->create(['event_id' => $event->id]);

        $this->get(route('profile.shared.track-show', [$user->currentBand()->share_token, $event->id, $track->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('breadcrumbs', 2)
                ->where('breadcrumbs.0.label', "Sam's events")
                ->where('breadcrumbs.0.href', route('profile.shared', $user->currentBand()->share_token))
                ->where('breadcrumbs.1.label', 'Fall Show')
                ->where('breadcrumbs.1.href', route('profile.shared.event', [$user->currentBand()->share_token, $event->id])));
    }

    public function test_shared_props_carry_the_public_page_url_only_when_shared(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/profile')
            ->assertInertia(fn ($page) => $page->where('auth.publicPageUrl', null));

        $user->currentBand()->update(['share_token' => Str::random(32)]);

        $this->actingAs($user)->get('/profile')
            ->assertInertia(fn ($page) => $page->where('auth.publicPageUrl', route('profile.shared', $user->currentBand()->share_token)));
    }

    public function test_event_page_404s_for_event_owned_by_another_user(): void
    {
        $user = $this->sharedUser();
        $foreign = Event::factory()->for(User::factory())->create();

        $this->get("/u/{$user->currentBand()->share_token}/events/{$foreign->id}")->assertNotFound();
    }

    public function test_channel_stream_redirects_for_owned_track_on_s3(): void
    {
        $user = $this->sharedUser();
        $event = Event::factory()->for($user)->create();
        $track = Track::factory()->for($user)->withChannels()->create(['event_id' => $event->id]);

        $disk = Mockery::mock(AwsS3V3Adapter::class);
        $disk->shouldReceive('temporaryUrl')->once()->andReturn('https://s3.example/signed');
        Storage::shouldReceive('disk')->andReturn($disk);

        $this->get("/u/{$user->currentBand()->share_token}/events/{$event->id}/tracks/{$track->id}/channels/0/stream")
            ->assertRedirect('https://s3.example/signed');
    }

    public function test_channel_stream_404s_when_track_not_in_event(): void
    {
        $user = $this->sharedUser();
        $event = Event::factory()->for($user)->create();
        $track = Track::factory()->for($user)->withChannels()->create(); // not in the event

        $this->get("/u/{$user->currentBand()->share_token}/events/{$event->id}/tracks/{$track->id}/channels/0/stream")
            ->assertNotFound();
    }

    public function test_media_stream_404s_when_event_not_owned_by_token_user(): void
    {
        $user = $this->sharedUser();
        $foreignEvent = Event::factory()->for(User::factory())->create();
        $media = Media::factory()->for($foreignEvent->user)->create(['event_id' => $foreignEvent->id]);

        $this->get("/u/{$user->currentBand()->share_token}/events/{$foreignEvent->id}/media/{$media->id}/stream")
            ->assertNotFound();
    }

    public function test_media_download_redirects_publicly_for_token_owner(): void
    {
        $user = $this->sharedUser();
        $event = Event::factory()->for($user)->create();
        $media = Media::factory()->for($user)->create(['event_id' => $event->id]);

        $disk = Mockery::mock(AwsS3V3Adapter::class);
        $disk->shouldReceive('temporaryUrl')->once()->andReturn('https://s3.example/signed-download');
        Storage::shouldReceive('disk')->andReturn($disk);

        $this->get("/u/{$user->currentBand()->share_token}/events/{$event->id}/media/{$media->id}/download")
            ->assertRedirect('https://s3.example/signed-download');
    }

    public function test_media_download_404s_when_event_not_owned_by_token_user(): void
    {
        $user = $this->sharedUser();
        $foreignEvent = Event::factory()->for(User::factory())->create();
        $media = Media::factory()->for($foreignEvent->user)->create(['event_id' => $foreignEvent->id]);

        $this->get("/u/{$user->currentBand()->share_token}/events/{$foreignEvent->id}/media/{$media->id}/download")
            ->assertNotFound();
    }

    public function test_revoking_token_kills_the_public_links(): void
    {
        $user = $this->sharedUser();
        $event = Event::factory()->for($user)->create();
        $oldToken = $user->currentBand()->share_token;

        $this->get("/u/{$oldToken}")->assertOk();

        $user->currentBand()->update(['share_token' => null]);

        $this->get("/u/{$oldToken}")->assertNotFound();
        $this->get("/u/{$oldToken}/events/{$event->id}")->assertNotFound();
    }

    public function test_profile_share_is_independent_of_event_share_tokens(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->for($user)->shared()->create();
        $eventToken = $event->share_token;

        // Minting the profile token must not touch the event's own token...
        $this->actingAs($user)->postJson(route('bands.share', $user->currentBand()))->assertOk();
        $this->assertSame($eventToken, $event->fresh()->share_token);

        // ...nor must revoking it.
        $this->actingAs($user)->deleteJson(route('bands.unshare', $user->currentBand()))->assertNoContent();
        $this->assertSame($eventToken, $event->fresh()->share_token);
    }

    /** A user whose band already has a public page. */
    private function sharedUser(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->currentBand()->update(['share_token' => Str::random(32)]);

        return $user;
    }
}
