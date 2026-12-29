<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventInvite;
use App\Models\Media;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Behaviour every way of adding photos and videos shares. */
class MediaSavingTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_same_upload_is_saved_once_on_every_route(): void
    {
        Bus::fake();
        Storage::fake('s3');
        $user = User::factory()->create();
        $event = Event::factory()->for($user)->shared()->create();
        $invite = EventInvite::factory()->for($event)->create();
        $contrib = "media/events/{$event->id}/contrib";

        foreach ([
            '/media' => "media/bands/{$user->currentBand()->id}/01JABCDEFGHJKMNPQRSTVWXYZ0.jpg",
            "/contribute/{$invite->token}" => "{$contrib}/01JABCDEFGHJKMNPQRSTVWXYZ1.jpg",
            "/events/share/{$event->share_token}/media" => "{$contrib}/01JABCDEFGHJKMNPQRSTVWXYZ2.jpg",
        ] as $url => $key) {
            Storage::disk('s3')->put($key, 'bytes');
            $body = ['s3_key' => $key, 'original_name' => 'a.jpg', 'mime' => 'image/jpeg', 'size' => 5];

            $this->actingAs($user)->postJson($url, $body)->assertRedirect();
            $this->actingAs($user)->postJson($url, $body)->assertStatus(409);
            $this->assertSame(1, Media::where('s3_key', $key)->count());
        }

        $this->assertSame(1, $invite->fresh()->uploads_count);
    }

    public function test_download_all_numbers_repeated_names(): void
    {
        Storage::fake('s3');
        $user = User::factory()->create();
        $event = Event::factory()->for($user)->create();

        $names = ['IMG_1.jpg', 'IMG_1.jpg', 'img_1.JPG', 'IMG_1 (2).jpg', 'notes', 'notes'];
        foreach ($names as $i => $name) {
            Storage::disk('s3')->put("photo-{$i}", "bytes {$i}");
            Media::factory()->for($user)->create(['event_id' => $event->id, 's3_key' => "photo-{$i}", 'original_name' => $name]);
        }

        $zipped = $this->actingAs($user)->get("/events/{$event->id}/media/download-all")->assertOk()->streamedContent();
        $path = tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($path, $zipped);
        $zip = new \ZipArchive;
        $zip->open($path);
        $found = $contents = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $found[] = $zip->getNameIndex($i);
            $contents[] = $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);

        $this->assertCount(count($names), array_unique(array_map('strtolower', $found)));
        $this->assertContains('IMG_1.jpg', $found);
        $this->assertContains('notes (2)', $found);
        $this->assertCount(count($names), array_unique($contents));
    }
}
