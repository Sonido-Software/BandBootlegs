<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventInvite;
use App\Models\Track;
use App\Models\User;
use Aws\Command;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Requests no screen sends: they get a 4xx, never a 500. */
class MalformedRequestTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function badIds(): array
    {
        return ['text' => ['abc'], 'too large for a bigint' => ['99999999999999999999']];
    }

    #[DataProvider('badIds')]
    public function test_an_impossible_id_404s_without_reaching_the_database(string $id): void
    {
        $user = User::factory()->create();
        $band = $user->currentBand();
        $event = Event::factory()->for($user)->shared()->create();

        // Tests run on SQLite, which shrugs at these; Postgres errors on the query itself.
        DB::listen(fn ($query) => $this->assertNotContains($id, $query->bindings));

        $this->actingAs($user);
        foreach ([
            "/events/{$id}", "/tracks/{$id}", "/collections/{$id}", "/media/{$id}/stream",
            "/events/share/{$event->share_token}/tracks/{$id}",
            "/events/share/{$event->share_token}/media/{$id}/stream",
        ] as $url) {
            $this->getJson($url)->assertNotFound();
        }
        $this->patchJson("/bands/{$band->id}/members/{$id}", ['role' => 'owner'])->assertNotFound();
        $this->deleteJson("/bands/{$band->id}/apps/{$id}")->assertNotFound();
        $this->deleteJson("/events/{$event->id}/invites/{$id}")->assertNotFound();
        $this->deleteJson("/channel-templates/{$id}")->assertNotFound();
    }

    public function test_an_impossible_channel_number_404s(): void
    {
        $user = User::factory()->create();
        $track = Track::factory()->for($user)->withChannels()->create();

        foreach (['99999', '99999999999999999999'] as $channel) {
            $this->actingAs($user)->getJson("/tracks/{$track->id}/channels/{$channel}/stream")->assertNotFound();
        }
    }

    public function test_arrays_in_the_query_string_are_ignored(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();

        $this->actingAs($user)->get('/videos?sort[]=name')->assertOk()
            ->assertInertia(fn ($page) => $page->where('sort', null));
        $this->actingAs($user)->getJson('/collections/candidates?q[]=x')->assertOk();
    }

    public function test_signing_a_part_rejects_array_parameters(): void
    {
        $user = User::factory()->create();
        $invite = EventInvite::factory()->for(Event::factory()->for($user)->shared())->create();
        $key = "media/bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.mp4";

        $this->getJson("/contribute/{$invite->token}/multipart/sign?key[]=x")->assertForbidden();
        $this->getJson("/events/share/{$invite->event->share_token}/media/multipart/sign?key[]=x")->assertForbidden();
        $this->actingAs($user)->getJson('/media/multipart/sign?key[]=x')->assertForbidden();
        $this->actingAs($user)->getJson("/media/multipart/sign?key={$key}&uploadId[]=x&partNumber=1")->assertUnprocessable();
    }

    public function test_an_array_password_is_a_validation_error(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->deleteJson('/profile', ['password' => ['x']])->assertJsonValidationErrors('password');
        $this->actingAs($user)->putJson('/password', ['current_password' => ['x'], 'password' => 'new-password', 'password_confirmation' => 'new-password'])
            ->assertJsonValidationErrors('current_password');
        $this->assertNotNull($user->fresh());
    }

    public function test_an_empty_mix_entry_is_a_validation_error_and_keeps_the_saved_mix(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->for($user)->create();
        $mix = [['level' => 50, 'pan' => 0, 'muted' => false]];
        $track = Track::factory()->for($user)->withChannels()->create(['event_id' => $event->id, 'default_mix' => $mix]);

        $this->actingAs($user)->postJson("/tracks/{$track->id}/default-mix/event", ['default_mix' => [[]]])->assertUnprocessable();
        $this->actingAs($user)->patchJson("/tracks/{$track->id}", ['default_mix' => [[]]])->assertUnprocessable();
        $this->assertSame(50, $track->fresh()->default_mix[0]['level']);
    }

    public function test_an_unknown_multipart_upload_is_refused_or_already_aborted(): void
    {
        $this->bucketAnswers('NoSuchUpload');
        $user = User::factory()->create();
        $upload = ['key' => "media/bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.mp4", 'uploadId' => 'nope'];

        $this->actingAs($user)->postJson('/media/multipart/complete', $upload + ['parts' => [['PartNumber' => 1, 'ETag' => 'x']]])
            ->assertUnprocessable();
        $this->actingAs($user)->postJson('/media/multipart/abort', $upload)->assertNoContent();
    }

    public function test_a_bucket_failure_during_multipart_is_still_an_error(): void
    {
        $this->bucketAnswers('AccessDenied');
        $user = User::factory()->create();
        $upload = ['key' => "media/bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.mp4", 'uploadId' => 'up'];

        $this->actingAs($user)->postJson('/media/multipart/complete', $upload + ['parts' => [['PartNumber' => 1, 'ETag' => 'x']]])
            ->assertInternalServerError();
        $this->actingAs($user)->postJson('/media/multipart/abort', $upload)->assertInternalServerError();
    }

    private function bucketAnswers(string $code): void
    {
        $error = new S3Exception($code, new Command('Multipart'), ['code' => $code]);
        $client = Mockery::mock(S3Client::class);
        $client->shouldReceive('completeMultipartUpload', 'abortMultipartUpload')->andThrow($error);
        $adapter = Mockery::mock(AwsS3V3Adapter::class);
        $adapter->shouldReceive('getClient')->andReturn($client);
        Storage::shouldReceive('disk')->andReturn($adapter);
    }
}
