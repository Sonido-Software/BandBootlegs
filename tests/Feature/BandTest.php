<?php

namespace Tests\Feature;

use App\Models\Band;
use App\Models\Event;
use App\Models\Track;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_a_new_user_gets_a_band_they_own(): void
    {
        $user = User::factory()->create(['name' => 'Sam']);

        $band = $user->currentBand();

        $this->assertSame('Sam', $band->name);
        $this->assertTrue($user->ownsBand($band));
        $this->assertSame($band->id, $user->fresh()->current_band_id);
    }

    public function test_creating_a_band_switches_to_it_and_starts_empty(): void
    {
        $user = User::factory()->create();
        $first = $user->currentBand();
        Event::factory()->for($user)->create(['name' => 'Old Band Show']);

        $this->actingAs($user)
            ->post('/bands', ['name' => 'Second Band'])
            ->assertRedirect(route('events.index'));

        $second = Band::where('name', 'Second Band')->firstOrFail();
        $this->assertSame($second->id, $user->fresh()->current_band_id);
        $this->assertTrue($user->fresh()->ownsBand($second));
        $this->assertNotSame($first->id, $second->id);

        $this->actingAs($user->fresh())->get('/events')
            ->assertInertia(fn ($page) => $page
                ->has('events', 0)
                ->where('auth.band.name', 'Second Band')
                ->has('auth.bands', 2));
    }

    public function test_new_content_goes_into_the_current_band(): void
    {
        $user = User::factory()->create();
        $user->createBand('Second Band');
        $second = Band::where('name', 'Second Band')->firstOrFail();
        $user->switchBand($second);

        $this->actingAs($user)->post('/events', ['name' => 'Gig', 'type' => 'live_show'])->assertRedirect();

        $event = Event::where('name', 'Gig')->firstOrFail();
        $this->assertSame($second->id, $event->band_id);
        $this->assertSame($user->id, $event->user_id);
    }

    public function test_switching_changes_what_the_library_shows(): void
    {
        $user = User::factory()->create();
        $first = $user->currentBand();
        Track::factory()->for($user)->create(['original_name' => 'first.wav']);
        $second = $user->createBand('Second Band');

        $this->actingAs($user)->post(route('bands.switch', $second))->assertRedirect(route('events.index'));
        $this->actingAs($user->fresh())->get('/tracks')
            ->assertInertia(fn ($page) => $page->has('tracks', 0));

        $this->actingAs($user->fresh())->post(route('bands.switch', $first));
        $this->actingAs($user->fresh())->get('/tracks')
            ->assertInertia(fn ($page) => $page->has('tracks', 1));
    }

    public function test_cannot_switch_to_a_band_you_are_not_in(): void
    {
        $user = User::factory()->create();
        $foreign = User::factory()->create()->currentBand();

        $this->actingAs($user)->post(route('bands.switch', $foreign))->assertForbidden();
    }

    public function test_opening_another_bands_event_switches_to_that_band(): void
    {
        $user = User::factory()->create();
        $first = $user->currentBand();
        $event = Event::factory()->for($user)->create();
        $user->switchBand($user->createBand('Second Band'));

        $this->actingAs($user)->get(route('events.show', $event))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('auth.band.id', $first->id));
        $this->assertSame($first->id, $user->fresh()->current_band_id);
    }

    public function test_members_share_the_bands_content(): void
    {
        $owner = User::factory()->create();
        $band = $owner->currentBand();
        $event = Event::factory()->for($owner)->create();
        $member = User::factory()->create();
        $band->members()->attach($member->id, ['role' => Band::ROLE_MEMBER]);
        $member->switchBand($band);

        $this->actingAs($member)->get(route('events.show', $event))->assertOk();
        $this->actingAs($member)->get('/events')
            ->assertInertia(fn ($page) => $page->has('events', 1));
    }

    public function test_only_the_owner_can_rename_a_band(): void
    {
        $owner = User::factory()->create();
        $band = $owner->currentBand();
        $member = User::factory()->create();
        $band->members()->attach($member->id, ['role' => Band::ROLE_MEMBER]);

        $this->actingAs($member)->patch(route('bands.update', $band), ['name' => 'Nope'])->assertForbidden();
        $this->actingAs($owner)->patch(route('bands.update', $band), ['name' => 'The Renamed'])->assertRedirect();

        $this->assertSame('The Renamed', $band->fresh()->name);
    }

    public function test_deleting_the_only_member_deletes_the_band_and_its_content(): void
    {
        $user = User::factory()->create();
        $band = $user->currentBand();
        $event = Event::factory()->for($user)->create();

        $user->delete();

        $this->assertModelMissing($band);
        $this->assertModelMissing($event);
    }

    public function test_an_owner_leaving_hands_the_band_to_a_remaining_member(): void
    {
        $owner = User::factory()->create();
        $band = $owner->currentBand();
        $event = Event::factory()->for($owner)->create();
        $member = User::factory()->create();
        $band->members()->attach($member->id, ['role' => Band::ROLE_MEMBER]);

        $owner->delete();

        $this->assertModelExists($band);
        $this->assertNull($event->fresh()->user_id);
        $this->assertTrue($member->fresh()->ownsBand($band));
    }
}
