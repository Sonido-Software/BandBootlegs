<?php

namespace Tests\Feature;

use App\Jobs\GenerateThumbnail;
use App\Jobs\TranscodeVideo;
use App\Models\Event;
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

class MediaTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_lists_only_the_users_videos(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $event = Event::factory()->for($user)->create(['name' => 'Spring show']);
        $mine = Media::factory()->for($user)->video()->create(['event_id' => $event->id, 'original_name' => 'set.mp4']);
        Media::factory()->for($user)->create(); // image: excluded
        Media::factory()->video()->create(); // someone else's video

        $this->actingAs($user)
            ->get(route('media.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Media/Index')
                ->where('kind', 'video')
                ->has('items', 1)
                ->where('items.0.id', $mine->id)
                ->where('items.0.name', 'set.mp4')
                ->where('items.0.ready', false)
                ->where('items.0.event.name', 'Spring show'));
    }

    public function test_videos_are_paginated_25_per_page(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        Media::factory()->for($user)->video()->count(30)->create();

        $this->actingAs($user)
            ->get(route('media.index', ['page' => 2]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('items', 5)
                ->where('pagination.page', 2)
                ->where('pagination.perPage', 25)
                ->where('pagination.total', 30));
    }

    public function test_videos_sort_across_every_page_with_missing_values_last(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        Media::factory()->for($user)->video()->create(['original_name' => 'b.mp4', 'duration' => 30]);
        Media::factory()->for($user)->video()->create(['original_name' => 'c.mp4', 'duration' => null]);
        Media::factory()->for($user)->video()->create(['original_name' => 'a.mp4', 'duration' => 90]);

        $this->actingAs($user)
            ->get(route('media.index', ['sort' => 'name', 'dir' => 'asc']))
            ->assertInertia(fn ($page) => $page
                ->where('sort', 'name')
                ->where('dir', 'asc')
                ->where('items.0.name', 'a.mp4')
                ->where('items.2.name', 'c.mp4'));

        $this->actingAs($user)
            ->get(route('media.index', ['sort' => 'duration', 'dir' => 'desc']))
            ->assertInertia(fn ($page) => $page
                ->where('items.0.name', 'a.mp4')
                ->where('items.1.name', 'b.mp4')
                ->where('items.2.name', 'c.mp4'));
    }

    public function test_videos_ignore_an_unknown_sort_column(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        Media::factory()->for($user)->video()->create();

        $this->actingAs($user)
            ->get(route('media.index', ['sort' => 'id; drop table media', 'dir' => 'asc']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('sort', null)->has('items', 1));
    }

    public function test_photos_lists_only_the_users_images(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $mine = Media::factory()->for($user)->create(['original_name' => 'crowd.jpg']);
        Media::factory()->for($user)->video()->create(); // video: excluded
        Media::factory()->create(); // someone else's image

        $this->actingAs($user)
            ->get(route('media.photos'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Media/Index')
                ->where('kind', 'image')
                ->has('items', 1)
                ->where('items.0.id', $mine->id)
                ->where('items.0.ready', true));
    }

    public function test_library_media_can_be_narrowed_to_items_not_in_an_event(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $event = Event::factory()->for($user)->create();
        Media::factory()->for($user)->create(['event_id' => $event->id]);
        $loose = Media::factory()->for($user)->create();

        $this->actingAs($user)
            ->get(route('media.photos', ['unfiled' => 1]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('unfiled', true)
                ->has('items', 1)
                ->where('items.0.id', $loose->id));
    }

    public function test_upload_url_returns_signed_data_scoped_to_user(): void
    {
        $user = User::factory()->create();

        $disk = Mockery::mock(AwsS3V3Adapter::class);
        $disk->shouldReceive('temporaryUploadUrl')->once()->andReturn([
            'url' => 'https://s3.example/signed',
            'headers' => ['Content-Type' => 'image/jpeg'],
        ]);
        Storage::shouldReceive('disk')->andReturn($disk);

        $response = $this->actingAs($user)
            ->postJson('/media/upload-url', [
                'filename' => 'beach.jpg',
                'size' => 2048,
                'content_type' => 'image/jpeg',
            ])
            ->assertOk()
            ->assertJsonStructure(['url', 'headers', 's3_key']);

        $this->assertStringStartsWith("media/bands/{$user->currentBand()->id}/", $response->json('s3_key'));
        $this->assertStringEndsWith('.jpg', $response->json('s3_key'));
    }

    public function test_upload_url_rejects_disallowed_content_type(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson('/media/upload-url', [
                'filename' => 'doc.pdf',
                'size' => 2048,
                'content_type' => 'application/pdf',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('content_type');
    }

    public function test_store_rejects_key_belonging_to_other_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($user)
            ->postJson('/media', [
                's3_key' => "media/bands/{$other->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg",
                'original_name' => 'x.jpg',
                'mime' => 'image/jpeg',
                'size' => 1024,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('s3_key');
    }

    public function test_store_422s_when_object_missing(): void
    {
        $user = User::factory()->create();
        Storage::fake('s3');
        Bus::fake();

        $this->actingAs($user)
            ->postJson('/media', [
                's3_key' => "media/bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg",
                'original_name' => 'x.jpg',
                'mime' => 'image/jpeg',
                'size' => 1024,
            ])
            ->assertStatus(422);

        $this->assertDatabaseCount('media', 0);
        Bus::assertNotDispatched(GenerateThumbnail::class);
    }

    public function test_store_creates_image_and_dispatches_thumbnail(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->for($user)->create();
        Storage::fake('s3');
        Bus::fake();

        $key = "media/bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg";
        Storage::disk('s3')->put($key, 'fake-bytes');

        $this->actingAs($user)
            ->post('/media', [
                's3_key' => $key,
                'original_name' => 'photo.jpg',
                'mime' => 'image/jpeg',
                'size' => 9,
                'event_id' => $event->id,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('media', [
            'user_id' => $user->id,
            'event_id' => $event->id,
            's3_key' => $key,
            'kind' => 'image',
        ]);
        Bus::assertDispatched(GenerateThumbnail::class);
    }

    public function test_store_transcodes_video_instead_of_thumbnailing(): void
    {
        $user = User::factory()->create();
        Storage::fake('s3');
        Bus::fake();

        $key = "media/bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.mp4";
        Storage::disk('s3')->put($key, 'fake-bytes');

        $this->actingAs($user)
            ->post('/media', [
                's3_key' => $key,
                'original_name' => 'clip.mp4',
                'mime' => 'video/mp4',
                'size' => 9,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('media', ['s3_key' => $key, 'kind' => 'video']);
        Bus::assertDispatched(TranscodeVideo::class);
        Bus::assertNotDispatched(GenerateThumbnail::class);
    }

    public function test_store_rejects_event_belonging_to_other_user(): void
    {
        $user = User::factory()->create();
        $othersEvent = Event::factory()->for(User::factory())->create();
        Storage::fake('s3');
        Bus::fake();

        $key = "media/bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg";
        Storage::disk('s3')->put($key, 'bytes');

        $this->actingAs($user)
            ->postJson('/media', [
                's3_key' => $key,
                'original_name' => 'photo.jpg',
                'mime' => 'image/jpeg',
                'size' => 5,
                'event_id' => $othersEvent->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('event_id');
    }

    public function test_stream_403s_for_other_users_media(): void
    {
        $user = User::factory()->create();
        $media = Media::factory()->for(User::factory())->create();

        $this->actingAs($user)->get("/media/{$media->id}/stream")->assertForbidden();
    }

    public function test_stream_redirects_to_temporary_url_on_s3(): void
    {
        $user = User::factory()->create();
        $media = Media::factory()->for($user)->create();

        $disk = Mockery::mock(AwsS3V3Adapter::class);
        $disk->shouldReceive('temporaryUrl')->once()->andReturn('https://s3.example/signed');
        Storage::shouldReceive('disk')->andReturn($disk);

        $this->actingAs($user)
            ->get("/media/{$media->id}/stream")
            ->assertRedirect('https://s3.example/signed');
    }

    public function test_download_403s_for_other_users_media(): void
    {
        $user = User::factory()->create();
        $media = Media::factory()->for(User::factory())->create();

        $this->actingAs($user)->get("/media/{$media->id}/download")->assertForbidden();
    }

    public function test_download_redirects_to_presigned_url_with_attachment_disposition(): void
    {
        $user = User::factory()->create();
        $media = Media::factory()->for($user)->create(['original_name' => 'beach day.jpg', 'mime' => 'image/jpeg']);

        $disk = Mockery::mock(AwsS3V3Adapter::class);
        $disk->shouldReceive('temporaryUrl')
            ->once()
            ->with($media->s3_key, Mockery::type(\DateTimeInterface::class), Mockery::on(function ($opts) {
                return ($opts['ResponseContentDisposition'] ?? '') === 'attachment; filename="beach day.jpg"'
                    && ($opts['ResponseContentType'] ?? '') === 'image/jpeg';
            }))
            ->andReturn('https://s3.example/signed-download');
        Storage::shouldReceive('disk')->andReturn($disk);

        $this->actingAs($user)
            ->get("/media/{$media->id}/download")
            ->assertRedirect('https://s3.example/signed-download');
    }

    public function test_thumb_404s_when_no_thumbnail(): void
    {
        $user = User::factory()->create();
        $media = Media::factory()->for($user)->create(['thumb_key' => null]);

        $this->actingAs($user)->get("/media/{$media->id}/thumb")->assertNotFound();
    }

    public function test_destroy_removes_object_thumbnail_and_row(): void
    {
        $user = User::factory()->create();
        Storage::fake('s3');

        $key = "media/bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg";
        $thumb = "media/bands/{$user->currentBand()->id}/thumbs/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg";
        Storage::disk('s3')->put($key, 'bytes');
        Storage::disk('s3')->put($thumb, 'thumb-bytes');
        $media = Media::factory()->for($user)->create(['s3_key' => $key, 'thumb_key' => $thumb]);

        $this->actingAs($user)
            ->delete("/media/{$media->id}")
            ->assertRedirect();

        $this->assertDatabaseMissing('media', ['id' => $media->id]);
        Storage::disk('s3')->assertMissing($key);
        Storage::disk('s3')->assertMissing($thumb);
    }

    public function test_destroy_403s_for_other_users_media(): void
    {
        $user = User::factory()->create();
        $media = Media::factory()->for(User::factory())->create();

        $this->actingAs($user)->delete("/media/{$media->id}")->assertForbidden();
        $this->assertDatabaseHas('media', ['id' => $media->id]);
    }

    public function test_rotate_advances_rotation_and_requeues_transcode(): void
    {
        Bus::fake();

        $user = User::factory()->create();
        $media = Media::factory()->for($user)->video()->create(['rotation' => 90]);

        $this->actingAs($user)
            ->post("/media/{$media->id}/rotate", ['direction' => 'cw'])
            ->assertRedirect();

        $this->assertSame(180, $media->fresh()->rotation);
        Bus::assertDispatched(TranscodeVideo::class);
    }

    public function test_rotate_ccw_wraps_below_zero(): void
    {
        Bus::fake();

        $user = User::factory()->create();
        $media = Media::factory()->for($user)->video()->create(['rotation' => 0]);

        $this->actingAs($user)
            ->post("/media/{$media->id}/rotate", ['direction' => 'ccw'])
            ->assertRedirect();

        $this->assertSame(270, $media->fresh()->rotation);
    }

    public function test_rotate_422s_for_images(): void
    {
        $user = User::factory()->create();
        $media = Media::factory()->for($user)->create(['kind' => 'image']);

        $this->actingAs($user)
            ->post("/media/{$media->id}/rotate", ['direction' => 'cw'])
            ->assertStatus(422);
    }

    public function test_rotate_403s_for_other_users_media(): void
    {
        $user = User::factory()->create();
        $media = Media::factory()->for(User::factory())->video()->create();

        $this->actingAs($user)
            ->post("/media/{$media->id}/rotate", ['direction' => 'cw'])
            ->assertForbidden();
    }

    public function test_cleanup_deletes_an_orphaned_object(): void
    {
        $user = User::factory()->create();
        Storage::fake('s3');

        $key = "media/bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg";
        Storage::disk('s3')->put($key, 'bytes');

        $this->actingAs($user)
            ->postJson('/media/cleanup', ['key' => $key])
            ->assertNoContent();

        Storage::disk('s3')->assertMissing($key);
    }

    public function test_cleanup_rejects_key_belonging_to_other_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        Storage::fake('s3');

        $key = "media/bands/{$other->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg";
        Storage::disk('s3')->put($key, 'bytes');

        $this->actingAs($user)
            ->postJson('/media/cleanup', ['key' => $key])
            ->assertForbidden();

        Storage::disk('s3')->assertExists($key);
    }

    public function test_share_then_unshare_toggles_token(): void
    {
        $user = User::factory()->create();
        $media = Media::factory()->for($user)->create();

        $this->actingAs($user)
            ->postJson("/media/{$media->id}/share")
            ->assertOk()
            ->assertJsonStructure(['share_url']);
        $this->assertNotNull($media->fresh()->share_token);

        $this->actingAs($user)
            ->deleteJson("/media/{$media->id}/share")
            ->assertNoContent();
        $this->assertNull($media->fresh()->share_token);
    }

    public function test_create_multipart_returns_upload_id_scoped_to_user(): void
    {
        $user = User::factory()->create();

        $client = Mockery::mock(S3Client::class);
        $client->shouldReceive('createMultipartUpload')->once()->andReturn(new Result(['UploadId' => 'UP9']));
        $disk = Mockery::mock(AwsS3V3Adapter::class);
        $disk->shouldReceive('getClient')->andReturn($client);
        Storage::shouldReceive('disk')->andReturn($disk);

        $response = $this->actingAs($user)
            ->postJson('/media/multipart', ['filename' => 'show.mp4', 'size' => 8_000_000_000, 'content_type' => 'video/mp4'])
            ->assertOk()
            ->assertJsonStructure(['key', 'uploadId']);

        $this->assertSame('UP9', $response->json('uploadId'));
        $this->assertStringStartsWith("media/bands/{$user->currentBand()->id}/", $response->json('key'));
        $this->assertStringEndsWith('.mp4', $response->json('key'));
    }

    public function test_sign_part_rejects_key_belonging_to_other_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($user)
            ->getJson('/media/multipart/sign?key=media/bands/'.$other->currentBand()->id.'/x.mp4&uploadId=UP1&partNumber=1')
            ->assertForbidden();
    }

    public function test_cleanup_refuses_a_key_a_saved_media_row_uses(): void
    {
        $user = User::factory()->create();
        Storage::fake('s3');
        $media = Media::factory()->for($user)->create();
        Storage::disk('s3')->put($media->s3_key, 'bytes');

        $this->actingAs($user)
            ->postJson('/media/cleanup', ['key' => $media->s3_key])
            ->assertStatus(409);

        Storage::disk('s3')->assertExists($media->s3_key);
    }

    public function test_cleanup_rejects_a_traversal_key_out_of_the_band(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create()->currentBand();
        Storage::fake('s3');
        $target = "media/bands/{$other->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg";
        Storage::disk('s3')->put($target, 'bytes');

        $this->actingAs($user)
            ->postJson('/media/cleanup', ['key' => "media/bands/{$user->currentBand()->id}/../{$other->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg"])
            ->assertForbidden();

        Storage::disk('s3')->assertExists($target);
    }
}
