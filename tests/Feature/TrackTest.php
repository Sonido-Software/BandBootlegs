<?php

namespace Tests\Feature;

use App\Jobs\RenderMix;
use App\Models\Event;
use App\Models\Track;
use App\Models\TrackChannel;
use App\Models\User;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class TrackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Saving a mix or a track queues its stereo version (see RenderMixTest).
        Queue::fake();
    }

    public function test_index_redirects_guests_to_login(): void
    {
        $this->get('/tracks')->assertRedirect('/login');
    }

    public function test_index_only_returns_current_users_tracks(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $mine = Track::factory()->for($user)->create(['original_name' => 'mine.wav']);
        Track::factory()->for($other)->create(['original_name' => 'theirs.wav']);

        $this->actingAs($user)
            ->get('/tracks')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Tracks/Index')
                ->has('tracks', 1)
                ->where('tracks.0.id', $mine->id)
                ->where('tracks.0.name', 'mine.wav')
            );
    }

    public function test_index_can_be_narrowed_to_tracks_not_in_an_event(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->for($user)->create();
        Track::factory()->for($user)->create(['event_id' => $event->id]);
        $loose = Track::factory()->for($user)->create();

        $this->actingAs($user)
            ->get('/tracks?unfiled=1')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('unfiled', true)
                ->has('tracks', 1)
                ->where('tracks.0.id', $loose->id)
            );
    }

    public function test_show_breadcrumbs_lead_to_the_tracks_event(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->for($user)->create(['name' => 'Fall show']);
        $inEvent = Track::factory()->for($user)->create(['event_id' => $event->id]);
        $loose = Track::factory()->for($user)->create();

        $this->actingAs($user)
            ->get(route('tracks.show', $inEvent))
            ->assertInertia(fn ($page) => $page
                ->has('breadcrumbs', 2)
                ->where('breadcrumbs.1.label', 'Fall show')
                ->where('breadcrumbs.1.href', route('events.show', $event->id))
            );

        $this->actingAs($user)
            ->get(route('tracks.show', $loose))
            ->assertInertia(fn ($page) => $page
                ->has('breadcrumbs', 1)
                ->where('breadcrumbs.0.href', route('tracks.index'))
            );
    }

    public function test_index_marks_a_track_with_channels_as_ready(): void
    {
        $user = User::factory()->create();
        $withChannels = Track::factory()->for($user)->withChannels()->create();
        $pending = Track::factory()->for($user)->create(); // no channel rows yet

        $this->actingAs($user)
            ->get('/tracks')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('tracks', 2)
                // latest() orders newest first: $pending was created last.
                ->where('tracks.0.id', $pending->id)
                ->where('tracks.0.ready', false)
                ->where('tracks.1.id', $withChannels->id)
                ->where('tracks.1.ready', true)
            );
    }

    public function test_show_403s_for_other_users_track(): void
    {
        $user = User::factory()->create();
        $track = Track::factory()->for(User::factory())->create();

        $this->actingAs($user)
            ->get("/tracks/{$track->id}")
            ->assertForbidden();
    }

    public function test_show_renders_a_transcoded_track_with_per_channel_stream_urls(): void
    {
        $user = User::factory()->create();
        $track = Track::factory()->for($user)->withChannels()->create(['original_name' => 'mix.wav']);

        // Owner pages presign each channel's Opus + peaks URL directly so the
        // player consumes them off-origin (CORS-clean). 1 channel × (opus +
        // peaks) → 2 presigns.
        $disk = Mockery::mock(AwsS3V3Adapter::class);
        $disk->shouldReceive('temporaryUrl')
            ->twice()
            ->andReturn('https://s3.example/ch0-opus', 'https://s3.example/ch0-peaks');
        Storage::shouldReceive('disk')->andReturn($disk);

        $this->actingAs($user)
            ->get("/tracks/{$track->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Tracks/Show')
                ->where('track.id', $track->id)
                ->where('track.name', 'mix.wav')
                ->where('track.ready', true)
                ->where('track.channels_count', 1)
                ->has('track.channels', 1)
                ->where('track.channels.0.index', 0)
                ->where('track.stream_cross_origin', 'anonymous') // s3 disk in tests
            );
    }

    public function test_update_403s_for_other_users_track(): void
    {
        $user = User::factory()->create();
        $track = Track::factory()->for(User::factory())->withChannels()->create();

        $this->actingAs($user)
            ->patchJson("/tracks/{$track->id}", ['channel_labels' => ['Kick']])
            ->assertForbidden();
    }

    public function test_update_persists_and_normalises_channel_labels(): void
    {
        $user = User::factory()->create();
        $track = Track::factory()->for($user)->create([
            'channels_count' => 2,
            'sample_rate' => 44100,
            'duration_seconds' => 10.0,
        ]);

        $this->actingAs($user)
            ->patchJson("/tracks/{$track->id}", ['channel_labels' => ['  Kick  ', '']])
            ->assertOk()
            ->assertExactJson(['channel_labels' => ['Kick', null], 'name' => $track->original_name, 'default_mix' => null]);

        $this->assertSame(['Kick', null], $track->fresh()->channel_labels);
    }

    public function test_update_renames_track_without_clearing_labels(): void
    {
        $user = User::factory()->create();
        $track = Track::factory()->for($user)->create([
            'original_name' => 'old.wav',
            'channel_labels' => ['Kick', 'Snare'],
            'channels_count' => 2,
            'sample_rate' => 44100,
            'duration_seconds' => 10.0,
        ]);

        $this->actingAs($user)
            ->patchJson("/tracks/{$track->id}", ['original_name' => '  My Mix  '])
            ->assertOk()
            ->assertExactJson(['channel_labels' => ['Kick', 'Snare'], 'name' => 'My Mix', 'default_mix' => null]);

        $fresh = $track->fresh();
        $this->assertSame('My Mix', $fresh->original_name);
        $this->assertSame(['Kick', 'Snare'], $fresh->channel_labels);
    }

    public function test_update_rejects_blank_rename(): void
    {
        $user = User::factory()->create();
        $track = Track::factory()->for($user)->withChannels()->create();

        $this->actingAs($user)
            ->patchJson("/tracks/{$track->id}", ['original_name' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('original_name');
    }

    public function test_update_rejects_more_labels_than_channels(): void
    {
        $user = User::factory()->create();
        $track = Track::factory()->for($user)->withChannels()->create(); // 1 channel

        $this->actingAs($user)
            ->patchJson("/tracks/{$track->id}", ['channel_labels' => ['a', 'b']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('channel_labels');
    }

    public function test_channel_stream_403s_for_other_users_track(): void
    {
        $user = User::factory()->create();
        $track = Track::factory()->for(User::factory())->withChannels()->create();

        $this->actingAs($user)
            ->get("/tracks/{$track->id}/channels/0/stream")
            ->assertForbidden();
    }

    public function test_channel_stream_redirects_to_temporary_url_on_s3(): void
    {
        $user = User::factory()->create();
        $track = Track::factory()->for($user)->withChannels()->create();

        $disk = Mockery::mock(AwsS3V3Adapter::class);
        $disk->shouldReceive('temporaryUrl')->once()->andReturn('https://s3.example/signed-stream');
        Storage::shouldReceive('disk')->andReturn($disk);

        $this->actingAs($user)
            ->get("/tracks/{$track->id}/channels/0/stream")
            ->assertRedirect('https://s3.example/signed-stream');
    }

    public function test_channel_stream_serves_file_on_local_disk(): void
    {
        config(['filesystems.tracks_disk' => 'local']);
        Storage::fake('local');

        $user = User::factory()->create();
        $track = Track::factory()->for($user)->withChannels()->create();
        $channel = $track->channels()->first();
        Storage::disk('local')->put($channel->s3_key, 'fake-opus');

        $response = $this->actingAs($user)->get("/tracks/{$track->id}/channels/0/stream");

        $response->assertOk();
        $this->assertSame('audio/webm', $response->headers->get('Content-Type'));
    }

    public function test_channel_stream_404s_for_unknown_channel_index(): void
    {
        $user = User::factory()->create();
        $track = Track::factory()->for($user)->withChannels()->create(); // 1 channel

        $this->actingAs($user)
            ->get("/tracks/{$track->id}/channels/99/stream")
            ->assertNotFound();
    }

    public function test_init_channels_returns_presigned_targets_scoped_to_user(): void
    {
        $user = User::factory()->create();

        $disk = Mockery::mock(AwsS3V3Adapter::class);
        // 2 channels × (opus + peaks) = 4 presigns.
        $disk->shouldReceive('temporaryUploadUrl')
            ->times(4)
            ->andReturn(['url' => 'https://s3.example/put', 'headers' => []]);
        Storage::shouldReceive('disk')->andReturn($disk);

        $response = $this->actingAs($user)
            ->postJson('/tracks/channels/init', ['channels' => 2])
            ->assertOk()
            ->assertJsonStructure([
                'group',
                'targets' => [['index', 'opus_key', 'opus' => ['url', 'headers'], 'peaks_key', 'peaks' => ['url', 'headers']]],
            ]);

        $this->assertCount(2, $response->json('targets'));
        foreach ($response->json('targets') as $target) {
            $this->assertStringStartsWith("bands/{$user->currentBand()->id}/", $target['opus_key']);
            $this->assertStringStartsWith("bands/{$user->currentBand()->id}/", $target['peaks_key']);
            $this->assertStringEndsWith('.webm', $target['opus_key']);
            $this->assertStringEndsWith('.peaks.json', $target['peaks_key']);
        }
    }

    public function test_init_channels_rejects_a_zero_channel_count(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson('/tracks/channels/init', ['channels' => 0])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('channels');
    }

    public function test_store_rejects_channel_keys_belonging_to_other_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($user)
            ->postJson('/tracks', [
                'original_name' => 'song',
                'duration_seconds' => 12.3,
                'sample_rate' => 48000,
                'channels' => [
                    ['index' => 0, 'opus_key' => "bands/{$other->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0/ch00.webm", 'peaks_key' => "bands/{$other->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0/ch00.peaks.json", 'size' => 100],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['channels.0.opus_key', 'channels.0.peaks_key']);
    }

    public function test_store_422s_when_a_channel_object_is_missing(): void
    {
        $user = User::factory()->create();
        Storage::fake('s3');

        $this->actingAs($user)
            ->postJson('/tracks', [
                'original_name' => 'song',
                'duration_seconds' => 12.3,
                'sample_rate' => 48000,
                'channels' => [
                    ['index' => 0, 'opus_key' => "bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0/ch00.webm", 'peaks_key' => "bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0/ch00.peaks.json", 'size' => 100],
                ],
            ])
            ->assertStatus(422);

        $this->assertDatabaseCount('tracks', 0);
    }

    public function test_store_creates_a_track_and_its_channels_from_uploaded_objects(): void
    {
        $user = User::factory()->create();
        Storage::fake('s3');

        $group = '01JABCDEFGHJKMNPQRSTVWXYZ0';
        for ($i = 0; $i < 2; $i++) {
            Storage::disk('s3')->put("bands/{$user->currentBand()->id}/{$group}/ch0{$i}.webm", 'opus');
            Storage::disk('s3')->put("bands/{$user->currentBand()->id}/{$group}/ch0{$i}.peaks.json", '{"peaks":[]}');
        }

        $this->actingAs($user)
            ->post('/tracks', [
                'original_name' => 'My Song',
                'duration_seconds' => 200.5,
                'sample_rate' => 48000,
                'channels' => [
                    ['index' => 0, 'label' => 'Kick', 'opus_key' => "bands/{$user->currentBand()->id}/{$group}/ch00.webm", 'peaks_key' => "bands/{$user->currentBand()->id}/{$group}/ch00.peaks.json", 'size' => 10],
                    ['index' => 1, 'label' => 'Snare', 'opus_key' => "bands/{$user->currentBand()->id}/{$group}/ch01.webm", 'peaks_key' => "bands/{$user->currentBand()->id}/{$group}/ch01.peaks.json", 'size' => 20],
                ],
            ])
            ->assertRedirect();

        $track = Track::firstWhere('original_name', 'My Song');
        $this->assertNotNull($track);
        $this->assertNull($track->s3_key);
        $this->assertSame(2, $track->channels_count);
        $this->assertSame(48000, $track->sample_rate);
        $this->assertSame(30, $track->size);
        $this->assertSame(['Kick', 'Snare'], $track->channels()->pluck('label')->all());
        Queue::assertPushed(RenderMix::class, fn (RenderMix $job) => $job->track->is($track));
    }

    public function test_store_assigns_the_track_to_an_owned_event(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->for($user)->create();
        Storage::fake('s3');

        Storage::disk('s3')->put("bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0/ch00.webm", 'opus');
        Storage::disk('s3')->put("bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0/ch00.peaks.json", '{}');

        $this->actingAs($user)
            ->post('/tracks', [
                'original_name' => 'in-event',
                'duration_seconds' => 5,
                'sample_rate' => 48000,
                'event_id' => $event->id,
                'channels' => [
                    ['index' => 0, 'opus_key' => "bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0/ch00.webm", 'peaks_key' => "bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0/ch00.peaks.json", 'size' => 14],
                ],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('tracks', ['original_name' => 'in-event', 'event_id' => $event->id]);
    }

    public function test_store_rejects_event_belonging_to_another_user(): void
    {
        $user = User::factory()->create();
        $othersEvent = Event::factory()->for(User::factory())->create();

        $this->actingAs($user)
            ->postJson('/tracks', [
                'original_name' => 'x',
                'duration_seconds' => 5,
                'sample_rate' => 48000,
                'event_id' => $othersEvent->id,
                'channels' => [
                    ['index' => 0, 'opus_key' => "bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0/ch00.webm", 'peaks_key' => "bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0/ch00.peaks.json", 'size' => 14],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('event_id');
    }

    public function test_destroy_403s_for_other_users_track(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $track = Track::factory()->for($other)->create();

        $this->actingAs($user)
            ->delete("/tracks/{$track->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('tracks', ['id' => $track->id]);
    }

    public function test_destroy_removes_object_and_row(): void
    {
        $user = User::factory()->create();
        Storage::fake('s3');

        $key = "bands/{$user->currentBand()->id}/del.wav";
        Storage::disk('s3')->put($key, 'bytes');
        $track = Track::factory()->for($user)->create(['s3_key' => $key]);

        $this->actingAs($user)
            ->delete("/tracks/{$track->id}")
            ->assertRedirect();

        $this->assertDatabaseMissing('tracks', ['id' => $track->id]);
        Storage::disk('s3')->assertMissing($key);
    }

    public function test_cleanup_deletes_an_orphaned_object(): void
    {
        $user = User::factory()->create();
        Storage::fake('s3');

        $key = "bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0/ch00.webm";
        Storage::disk('s3')->put($key, 'bytes');

        $this->actingAs($user)
            ->postJson('/tracks/cleanup', ['key' => $key])
            ->assertNoContent();

        Storage::disk('s3')->assertMissing($key);
    }

    public function test_cleanup_rejects_key_belonging_to_other_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        Storage::fake('s3');

        $key = "bands/{$other->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0/ch00.webm";
        Storage::disk('s3')->put($key, 'bytes');

        $this->actingAs($user)
            ->postJson('/tracks/cleanup', ['key' => $key])
            ->assertForbidden();

        Storage::disk('s3')->assertExists($key);
    }

    public function test_apply_labels_to_event_copies_names_to_matching_tracks_in_the_event(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->for($user)->create();
        $track = Track::factory()->for($user)->withChannels(2)->create(['event_id' => $event->id]);
        $sibling = Track::factory()->for($user)->withChannels(2)->create([
            'event_id' => $event->id,
            'channel_labels' => ['Old', 'Names'],
        ]);
        $otherLayout = Track::factory()->for($user)->withChannels(3)->create(['event_id' => $event->id]);
        $outsideEvent = Track::factory()->for($user)->withChannels(2)->create();

        $this->actingAs($user)
            ->postJson(route('tracks.channel-labels.event', $track), ['channel_labels' => [' Kick ', '']])
            ->assertOk()
            ->assertJsonPath('updated', 2)
            ->assertJsonPath('channel_labels', ['Kick', null]);

        $this->assertSame(['Kick', null], $track->fresh()->channel_labels);
        $this->assertSame(['Kick', null], $sibling->fresh()->channel_labels);
        $this->assertNull($otherLayout->fresh()->channel_labels);
        $this->assertNull($outsideEvent->fresh()->channel_labels);
    }

    public function test_apply_labels_to_event_requires_an_event(): void
    {
        $user = User::factory()->create();
        $track = Track::factory()->for($user)->withChannels()->create();

        $this->actingAs($user)
            ->postJson(route('tracks.channel-labels.event', $track), ['channel_labels' => ['Vox']])
            ->assertUnprocessable();
    }

    public function test_apply_labels_to_event_is_owner_only(): void
    {
        $owner = User::factory()->create();
        $event = Event::factory()->for($owner)->create();
        $track = Track::factory()->for($owner)->withChannels()->create(['event_id' => $event->id]);

        $this->actingAs(User::factory()->create())
            ->postJson(route('tracks.channel-labels.event', $track), ['channel_labels' => ['Vox']])
            ->assertForbidden();

        $this->assertNull($track->fresh()->channel_labels);
    }

    public function test_apply_labels_to_event_rejects_more_labels_than_channels(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->for($user)->create();
        $track = Track::factory()->for($user)->withChannels(1)->create(['event_id' => $event->id]);

        $this->actingAs($user)
            ->postJson(route('tracks.channel-labels.event', $track), ['channel_labels' => ['A', 'B']])
            ->assertUnprocessable();
    }

    public function test_cleanup_refuses_a_key_a_saved_channel_uses(): void
    {
        $user = User::factory()->create();
        Storage::fake('s3');
        $key = "bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0/ch00.webm";
        Storage::disk('s3')->put($key, 'opus');
        TrackChannel::factory()->for(Track::factory()->for($user))->create(['s3_key' => $key]);

        $this->actingAs($user)
            ->postJson('/tracks/cleanup', ['key' => $key])
            ->assertStatus(409);

        Storage::disk('s3')->assertExists($key);
    }

    public function test_cleanup_rejects_a_traversal_key_out_of_the_band(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create()->currentBand();
        Storage::fake('s3');
        $target = "bands/{$other->id}/01JABCDEFGHJKMNPQRSTVWXYZ0/ch00.webm";
        Storage::disk('s3')->put($target, 'opus');

        $this->actingAs($user)
            ->postJson('/tracks/cleanup', ['key' => "bands/{$user->currentBand()->id}/../{$other->id}/01JABCDEFGHJKMNPQRSTVWXYZ0/ch00.webm"])
            ->assertForbidden();

        Storage::disk('s3')->assertExists($target);
    }
}
