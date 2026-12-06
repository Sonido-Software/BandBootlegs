<?php

namespace Tests\Feature;

use App\Jobs\GenerateThumbnail;
use App\Models\Event;
use App\Models\EventInvite;
use App\Models\Media;
use App\Models\User;
use Aws\Result;
use Aws\S3\S3Client;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class ContributionTest extends TestCase
{
    use RefreshDatabase;

    /** A usable invite on a fresh owner's event. */
    private function invite(array $state = []): EventInvite
    {
        $owner = User::factory()->create();
        $event = Event::factory()->for($owner)->create();

        return EventInvite::factory()->for($event)->create(['created_by' => $owner->id] + $state);
    }

    public function test_show_renders_the_contribution_page(): void
    {
        $this->withoutVite(); // new Inertia page; not in the stale prod manifest
        $invite = $this->invite(['label' => 'Band']);

        $this->get(route('contribute.show', $invite->token))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Contribute/Show')
                ->where('invite.active', true)
                ->where('invite.label', 'Band')
                ->where('event.name', $invite->event->name)
            );
    }

    public function test_show_marks_a_revoked_link_inactive_without_erroring(): void
    {
        $this->withoutVite();
        $invite = $this->invite(['revoked_at' => now()]);

        $this->get(route('contribute.show', $invite->token))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('invite.active', false));
    }

    public function test_show_404s_for_an_unknown_token(): void
    {
        $this->get('/contribute/does-not-exist')->assertNotFound();
    }

    public function test_upload_url_returns_a_target_scoped_to_the_event(): void
    {
        $invite = $this->invite();

        $disk = Mockery::mock(AwsS3V3Adapter::class);
        $disk->shouldReceive('temporaryUploadUrl')->once()->andReturn([
            'url' => 'https://s3.example/signed',
            'headers' => [],
        ]);
        Storage::shouldReceive('disk')->andReturn($disk);

        $response = $this->postJson(route('contribute.upload-url', $invite->token), [
            'filename' => 'beach.jpg',
            'size' => 2048,
            'content_type' => 'image/jpeg',
        ])->assertOk()->assertJsonStructure(['url', 'headers', 's3_key']);

        $this->assertStringStartsWith("media/events/{$invite->event_id}/contrib/", $response->json('s3_key'));
        $this->assertStringEndsWith('.jpg', $response->json('s3_key'));
    }

    public function test_upload_url_410s_for_an_expired_link(): void
    {
        $invite = $this->invite(['expires_at' => now()->subDay()]);

        $this->postJson(route('contribute.upload-url', $invite->token), [
            'filename' => 'x.jpg',
            'size' => 100,
            'content_type' => 'image/jpeg',
        ])->assertStatus(410);
    }

    public function test_store_creates_owner_owned_media_with_attribution_and_no_auth(): void
    {
        Storage::fake('s3');
        Bus::fake();
        $invite = $this->invite();

        $key = "media/events/{$invite->event_id}/contrib/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg";
        Storage::disk('s3')->put($key, 'bytes');

        // No actingAs: this is the whole point — an anonymous contributor.
        $this->post(route('contribute.store', $invite->token), [
            's3_key' => $key,
            'original_name' => 'photo.jpg',
            'mime' => 'image/jpeg',
            'size' => 5,
            'contributor_name' => 'Jane',
        ])->assertRedirect();

        $this->assertDatabaseHas('media', [
            's3_key' => $key,
            'band_id' => $invite->event->band_id, // belongs to the event's band
            'user_id' => null, // no account uploaded it
            'event_id' => $invite->event_id,
            'event_invite_id' => $invite->id,
            'contributor_name' => 'Jane',
            'kind' => 'image',
        ]);
        $this->assertSame(1, $invite->fresh()->uploads_count);
        Bus::assertDispatched(GenerateThumbnail::class);
    }

    public function test_store_410s_for_a_revoked_link(): void
    {
        Storage::fake('s3');
        Bus::fake();
        $invite = $this->invite(['revoked_at' => now()]);

        $key = "media/events/{$invite->event_id}/contrib/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg";
        Storage::disk('s3')->put($key, 'bytes');

        $this->postJson(route('contribute.store', $invite->token), [
            's3_key' => $key,
            'original_name' => 'x.jpg',
            'mime' => 'image/jpeg',
            'size' => 5,
        ])->assertStatus(410);

        $this->assertDatabaseCount('media', 0);
    }

    public function test_store_rejects_a_key_for_another_event(): void
    {
        Storage::fake('s3');
        Bus::fake();
        $invite = $this->invite();

        $this->postJson(route('contribute.store', $invite->token), [
            's3_key' => 'media/events/999999/contrib/x.jpg',
            'original_name' => 'x.jpg',
            'mime' => 'image/jpeg',
            'size' => 5,
        ])->assertUnprocessable()->assertJsonValidationErrors('s3_key');
    }

    public function test_sign_part_rejects_a_key_for_another_event(): void
    {
        $invite = $this->invite();
        $otherEvent = "media/events/{$invite->event_id}999/contrib/x.mp4";

        $this->getJson(route('contribute.multipart.sign', $invite->token)
            .'?key='.urlencode($otherEvent).'&uploadId=UP1&partNumber=1')
            ->assertForbidden();
    }

    public function test_create_multipart_returns_an_upload_id_scoped_to_the_event(): void
    {
        $invite = $this->invite();

        $client = Mockery::mock(S3Client::class);
        $client->shouldReceive('createMultipartUpload')->once()->andReturn(new Result(['UploadId' => 'UP9']));
        $disk = Mockery::mock(AwsS3V3Adapter::class);
        $disk->shouldReceive('getClient')->andReturn($client);
        Storage::shouldReceive('disk')->andReturn($disk);

        $response = $this->postJson(route('contribute.multipart.create', $invite->token), [
            'filename' => 'show.mp4',
            'size' => 8_000_000_000,
            'content_type' => 'video/mp4',
        ])->assertOk()->assertJsonStructure(['key', 'uploadId']);

        $this->assertSame('UP9', $response->json('uploadId'));
        $this->assertStringStartsWith("media/events/{$invite->event_id}/contrib/", $response->json('key'));
    }

    // --- Owner-side invite management -----------------------------------------

    public function test_owner_can_mint_an_invite(): void
    {
        $owner = User::factory()->create();
        $event = Event::factory()->for($owner)->create();

        $this->actingAs($owner)
            ->post(route('events.invites.store', $event->id), ['label' => 'Band'])
            ->assertRedirect();

        $this->assertDatabaseHas('event_invites', [
            'event_id' => $event->id,
            'label' => 'Band',
            'created_by' => $owner->id,
        ]);
    }

    public function test_non_owner_cannot_mint_an_invite(): void
    {
        $event = Event::factory()->for(User::factory())->create();

        $this->actingAs(User::factory()->create())
            ->post(route('events.invites.store', $event->id), ['label' => 'X'])
            ->assertForbidden();

        $this->assertDatabaseCount('event_invites', 0);
    }

    public function test_owner_can_revoke_an_invite(): void
    {
        $owner = User::factory()->create();
        $event = Event::factory()->for($owner)->create();
        $invite = EventInvite::factory()->for($event)->create();

        $this->actingAs($owner)
            ->delete(route('events.invites.destroy', [$event->id, $invite->id]))
            ->assertRedirect();

        $this->assertNotNull($invite->fresh()->revoked_at);
    }

    public function test_revoke_403s_for_a_non_owner(): void
    {
        $event = Event::factory()->for(User::factory())->create();
        $invite = EventInvite::factory()->for($event)->create();

        $this->actingAs(User::factory()->create())
            ->delete(route('events.invites.destroy', [$event->id, $invite->id]))
            ->assertForbidden();

        $this->assertNull($invite->fresh()->revoked_at);
    }

    public function test_cleanup_rejects_a_traversal_key_into_another_bands_media(): void
    {
        Storage::fake('s3');
        $invite = $this->invite();
        $victim = User::factory()->create()->currentBand();
        $target = "media/bands/{$victim->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg";
        Storage::disk('s3')->put($target, 'bytes');

        // Starts with the event's prefix, but Flysystem resolves the `..`s.
        $this->postJson(route('contribute.cleanup', $invite->token), [
            'key' => "media/events/{$invite->event_id}/contrib/../../../bands/{$victim->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg",
        ])->assertForbidden();

        Storage::disk('s3')->assertExists($target);
    }

    public function test_share_link_cleanup_rejects_a_traversal_key_into_track_audio(): void
    {
        Storage::fake('s3');
        $event = Event::factory()->shared()->create();
        $victim = User::factory()->create()->currentBand();
        $target = "bands/{$victim->id}/01JABCDEFGHJKMNPQRSTVWXYZ0/ch00.webm";
        Storage::disk('s3')->put($target, 'opus');

        $this->postJson("/events/share/{$event->share_token}/media/cleanup", [
            'key' => "media/events/{$event->id}/contrib/../../../../bands/{$victim->id}/01JABCDEFGHJKMNPQRSTVWXYZ0/ch00.webm",
        ])->assertForbidden();

        Storage::disk('s3')->assertExists($target);
    }

    public function test_cleanup_refuses_a_key_a_saved_contribution_uses(): void
    {
        Storage::fake('s3');
        $invite = $this->invite();
        $key = "media/events/{$invite->event_id}/contrib/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg";
        Storage::disk('s3')->put($key, 'bytes');
        Media::factory()->create(['band_id' => $invite->event->band_id, 'event_id' => $invite->event_id, 's3_key' => $key]);

        $this->postJson(route('contribute.cleanup', $invite->token), ['key' => $key])
            ->assertStatus(409);

        Storage::disk('s3')->assertExists($key);
    }

    public function test_store_rejects_a_traversal_key(): void
    {
        Storage::fake('s3');
        $invite = $this->invite();
        $victim = User::factory()->create()->currentBand();
        Storage::disk('s3')->put("media/bands/{$victim->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg", 'bytes');

        $this->postJson(route('contribute.store', $invite->token), [
            's3_key' => "media/events/{$invite->event_id}/contrib/../../../bands/{$victim->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg",
            'original_name' => 'x.jpg',
            'mime' => 'image/jpeg',
            'size' => 5,
        ])->assertJsonValidationErrors('s3_key');

        $this->assertDatabaseCount('media', 0);
    }

    public function test_share_link_multipart_endpoints_resolve_the_event(): void
    {
        $event = Event::factory()->shared()->create();

        $client = Mockery::mock(S3Client::class);
        $client->shouldReceive('createMultipartUpload')->once()->andReturn(new Result(['UploadId' => 'up-1']));
        $adapter = Mockery::mock(AwsS3V3Adapter::class);
        $adapter->shouldReceive('getClient')->andReturn($client);
        Storage::shouldReceive('disk')->andReturn($adapter);

        // Large videos go multipart; this used to 404 because the action has
        // no Event parameter for implicit binding to fill.
        $this->postJson("/events/share/{$event->share_token}/media/multipart", [
            'filename' => 'clip.mp4', 'size' => 500_000_000, 'content_type' => 'video/mp4',
        ])->assertOk()->assertJsonPath('uploadId', 'up-1');
    }
}
