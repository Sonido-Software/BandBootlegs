<?php

namespace Tests\Feature;

use App\Jobs\RenderMix;
use App\Models\Event;
use App\Models\Track;
use App\Models\User;
use App\Services\TrackStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class RenderMixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Storage::fake('local');
        config(['filesystems.tracks_disk' => 'local']);
    }

    /** Four channels of real audio, one tone each, so a render has something to mix. */
    private function trackWithAudio(array $attributes = [], int $channels = 2): Track
    {
        if (! (new ExecutableFinder)->find('ffmpeg')) {
            $this->markTestSkipped('ffmpeg is not installed.');
        }

        $track = Track::factory()->withChannels($channels)->create($attributes);
        $disk = Storage::disk('local');

        foreach ($track->channels as $c) {
            $disk->put($c->s3_key, '');
            (new Process([
                'ffmpeg', '-y', '-loglevel', 'error',
                '-f', 'lavfi', '-i', 'sine=frequency='.(300 * ($c->channel_index + 1)).':duration=2:sample_rate=48000',
                '-c:a', 'libopus', '-f', 'webm', $disk->path($c->s3_key),
            ]))->mustRun();
        }

        return $track;
    }

    private function render(Track $track): Track
    {
        (new RenderMix($track->fresh()))->handle(app(TrackStorage::class));

        return $track->fresh();
    }

    /** @return array{0: float, 1: float} left and right mean level in dB */
    private function levels(Track $track): array
    {
        $process = new Process([
            'ffmpeg', '-nostdin', '-i', Storage::disk('local')->path($track->mix_key),
            '-af', 'astats=measure_overall=none:measure_perchannel=RMS_level', '-f', 'null', '-',
        ]);
        $process->mustRun();
        preg_match_all('/RMS level dB: (\S+)/', $process->getErrorOutput(), $m);

        return array_map(fn (string $db) => $db === '-inf' ? -200.0 : (float) $db, $m[1]);
    }

    private function mix(array ...$entries): array
    {
        return array_map(fn (array $e) => ['level' => 100, 'pan' => 0, 'muted' => false, 'solo' => false, 'boost' => 0, ...$e], $entries);
    }

    public function test_a_song_without_a_saved_mix_gets_every_channel_in_both_ears(): void
    {
        $track = $this->render($this->trackWithAudio());

        $this->assertStringStartsWith(dirname($track->channels[0]->s3_key).'/mix-', $track->mix_key);
        $this->assertNotEmpty($track->mix_peaks);
        $this->assertSame(100, max($track->mix_peaks));

        [$left, $right] = $this->levels($track);
        $this->assertEqualsWithDelta($left, $right, 0.5);
        $this->assertGreaterThan(-60, $left);
        $this->assertCount(2, $track->channels->filter(fn ($c) => Storage::disk('local')->exists($c->s3_key)));
    }

    /** @return array<string, array{array<int, array<string, mixed>>, string}> */
    public static function mixes(): array
    {
        return [
            'panned left' => [[['pan' => -100], ['pan' => -100]], 'left'],
            'one muted, the other right' => [[['pan' => -100, 'muted' => true], ['pan' => 100]], 'right'],
            'solo silences the rest' => [[['pan' => -100, 'solo' => true], ['pan' => 100]], 'left'],
            'fader down' => [[['pan' => -100, 'level' => 0], ['pan' => 100]], 'right'],
            'all muted' => [[['muted' => true], ['muted' => true]], 'none'],
        ];
    }

    #[DataProvider('mixes')]
    public function test_it_follows_the_saved_mix(array $entries, string $heard): void
    {
        $track = $this->render($this->trackWithAudio(['default_mix' => $this->mix(...$entries)]));

        [$left, $right] = $this->levels($track);

        $this->assertSame(in_array($heard, ['left'], true), $left > -60, "left is {$left} dB");
        $this->assertSame(in_array($heard, ['right'], true), $right > -60, "right is {$right} dB");
    }

    public function test_trim_makes_a_quiet_channel_louder(): void
    {
        $quiet = $this->render($this->trackWithAudio(['default_mix' => $this->mix(['level' => 20])], 1));
        $trimmed = $this->render($this->trackWithAudio(['default_mix' => $this->mix(['level' => 20, 'boost' => 10])], 1));

        $this->assertEqualsWithDelta(10, $this->levels($trimmed)[0] - $this->levels($quiet)[0], 0.7);
    }

    public function test_rendering_again_replaces_the_old_file(): void
    {
        $track = $this->render($this->trackWithAudio());
        $old = $track->mix_key;

        $track = $this->render($track);

        $this->assertNotSame($old, $track->mix_key);
        Storage::disk('local')->assertMissing($old);
        Storage::disk('local')->assertExists($track->mix_key);
    }

    public function test_a_render_of_an_outdated_mix_is_thrown_away(): void
    {
        $track = $this->trackWithAudio();
        $job = new RenderMix($track->fresh());
        Track::whereKey($track->id)->update(['default_mix' => json_encode($this->mix(['level' => 50], ['level' => 50]))]);

        $job->handle(app(TrackStorage::class));

        $this->assertNull($track->fresh()->mix_key);
        $this->assertEmpty(array_filter(Storage::disk('local')->allFiles(), fn ($f) => str_contains($f, '/mix-')));
    }

    public function test_a_failed_render_leaves_the_old_version_playing(): void
    {
        $track = $this->render($this->trackWithAudio());
        Storage::disk('local')->put($track->channels[0]->s3_key, 'not audio');

        try {
            $this->render($track);
            $this->fail('The render should have failed.');
        } catch (\Symfony\Component\Process\Exception\ProcessFailedException) {
            $this->assertSame($track->mix_key, $track->fresh()->mix_key);
            Storage::disk('local')->assertExists($track->mix_key);
        }
    }

    public function test_saving_or_clearing_the_default_mix_makes_it_again(): void
    {
        $track = Track::factory()->withChannels()->create();
        $this->actingAs($track->user);

        $this->patchJson(route('tracks.update', $track), ['default_mix' => $this->mix(['level' => 50])])->assertOk();
        Queue::assertPushed(RenderMix::class, 1);

        $this->patchJson(route('tracks.update', $track), ['default_mix' => null])->assertOk();
        Queue::assertPushed(RenderMix::class, 2);

        $this->patchJson(route('tracks.update', $track), ['original_name' => 'Renamed'])->assertOk();
        Queue::assertPushed(RenderMix::class, 2);
    }

    public function test_applying_a_mix_to_the_event_makes_every_matching_song_again(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->for($user)->create();
        $tracks = Track::factory()->for($user)->withChannels()->count(2)->create(['event_id' => $event->id]);
        $otherLayout = Track::factory()->for($user)->withChannels(3)->create(['event_id' => $event->id]);

        $this->actingAs($user)
            ->postJson(route('tracks.default-mix.event', $tracks[0]), ['default_mix' => $this->mix(['level' => 50])])
            ->assertOk();

        Queue::assertPushed(RenderMix::class, 2);
        Queue::assertNotPushed(RenderMix::class, fn (RenderMix $job) => $job->track->is($otherLayout));
    }

    public function test_the_command_skips_songs_that_have_one(): void
    {
        $missing = Track::factory()->withChannels()->create();
        Track::factory()->withChannels()->create(['mix_key' => 'bands/1/x/mix-1.m4a']);
        Track::factory()->create(); // still uploading: no channels to mix

        $this->artisan('tracks:render-mixes')->assertSuccessful();

        Queue::assertPushed(RenderMix::class, 1);
        Queue::assertPushed(RenderMix::class, fn (RenderMix $job) => $job->track->is($missing));

        $this->artisan('tracks:render-mixes', ['--force' => true]);
        Queue::assertPushed(RenderMix::class, 3);
    }

    /** A song with a stereo version in a shared event of a band with a public page. */
    private function sharedSong(): Track
    {
        $user = User::factory()->create();
        $event = Event::factory()->for($user)->create(['share_token' => 'event-token']);
        $event->band->update(['share_token' => 'band-token']);
        $track = Track::factory()->for($user)->withChannels()->create(['event_id' => $event->id, 'mix_peaks' => [1, 2]]);
        $track->update(['mix_key' => dirname($track->channels[0]->s3_key).'/mix-1.m4a']);
        Storage::disk('local')->put($track->mix_key, 'audio');

        return $track;
    }

    public function test_deleting_the_song_deletes_it(): void
    {
        $track = $this->sharedSong();

        $this->actingAs($track->user)->delete(route('tracks.destroy', $track));

        Storage::disk('local')->assertMissing($track->mix_key);
    }

    public function test_it_plays_for_the_band_and_on_shared_links_until_sharing_stops(): void
    {
        $track = $this->sharedSong();
        $event = $track->event;
        $links = [
            route('events.shared.track-mix', ['event-token', $track]),
            route('profile.shared.track-mix', ['band-token', $event, $track]),
        ];

        foreach ($links as $url) {
            $this->get($url)->assertOk()->assertHeader('Content-Type', 'audio/mp4');
        }
        $this->get(route('tracks.mix', $track))->assertRedirect(route('login'));

        $event->update(['share_token' => null]);
        $event->band->update(['share_token' => null]);
        foreach ($links as $url) {
            $this->get($url)->assertNotFound();
        }

        $this->actingAs($track->user)->get(route('tracks.mix', $track))->assertOk();
        $this->actingAs(User::factory()->create())->get(route('tracks.mix', $track))->assertForbidden();
    }

    public function test_a_shared_link_only_reaches_its_own_songs(): void
    {
        $this->sharedSong();
        $elsewhere = Track::factory()->withChannels()->create(['mix_key' => 'bands/9/x/mix-1.m4a']);
        $event = Event::firstWhere('share_token', 'event-token');

        $this->get(route('events.shared.track-mix', ['event-token', $elsewhere]))->assertNotFound();
        $this->get(route('profile.shared.track-mix', ['band-token', $event, $elsewhere]))->assertNotFound();
    }

    public function test_the_event_page_says_which_songs_can_play_in_place(): void
    {
        $track = $this->sharedSong();
        $notReady = Track::factory()->for($track->user)->withChannels()->create(['event_id' => $track->event_id]);

        $this->get(route('events.shared', 'event-token'))->assertInertia(fn ($page) => $page
            ->where('event.band', $track->event->band->name)
            ->where('event.tracks.0.mix.peaks', [1, 2])
            ->where('event.tracks.0.mix.url', fn (string $url) => str_starts_with($url, route('events.shared.track-mix', ['event-token', $track])))
            ->where('event.tracks.1.mix', null));

        $this->get(route('tracks.mix', $notReady))->assertRedirect(route('login'));
        $this->actingAs($track->user)->get(route('tracks.mix', $notReady))->assertNotFound();
    }
}
