<?php

namespace Tests\Feature;

use App\Models\Band;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BandMemberTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /** @return array{User, Band, string} owner, band, join URL */
    private function bandWithInvite(): array
    {
        $owner = User::factory()->create();
        $band = $owner->currentBand();
        $url = $this->actingAs($owner)->postJson(route('bands.invite.store', $band))->assertOk()->json('invite_url');

        return [$owner, $band->fresh(), $url];
    }

    private function addMember(Band $band, string $role = Band::ROLE_MEMBER): User
    {
        $user = User::factory()->create();
        $band->members()->attach($user->id, ['role' => $role]);

        return $user;
    }

    public function test_only_the_owner_can_create_an_invite_link(): void
    {
        $owner = User::factory()->create();
        $band = $owner->currentBand();
        $member = $this->addMember($band);

        $this->actingAs($member)->postJson(route('bands.invite.store', $band))->assertForbidden();
        $this->actingAs($owner)->postJson(route('bands.invite.store', $band))
            ->assertOk()
            ->assertJsonPath('invite_url', fn ($url) => str_contains($url, '/join/'));
    }

    public function test_a_logged_in_user_joins_from_the_link(): void
    {
        [, $band, $url] = $this->bandWithInvite();
        $event = Event::factory()->create(['band_id' => $band->id]);
        $joiner = User::factory()->create();

        $this->actingAs($joiner)->get($url)
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Bands/Join')->where('band.name', $band->name));

        $this->actingAs($joiner)->post($url)->assertRedirect(route('events.index'));

        $joiner = $joiner->fresh();
        $this->assertTrue($joiner->belongsToBand($band));
        $this->assertFalse($joiner->ownsBand($band));
        $this->assertSame($band->id, $joiner->current_band_id);
        $this->actingAs($joiner)->get(route('events.show', $event))->assertOk();
    }

    public function test_a_guest_signs_up_and_comes_back_to_the_join_page_without_a_band_of_their_own(): void
    {
        [, $band, $url] = $this->bandWithInvite();
        auth()->logout();

        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->component('Bands/Join'));

        $this->post('/register', [
            'name' => 'New Drummer',
            'email' => 'drummer@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertRedirect($url);

        $this->get($url)->assertOk();
        $this->post($url)->assertRedirect(route('events.index'));

        $user = User::where('email', 'drummer@example.com')->firstOrFail();
        $this->assertSame([$band->id], $user->bandIds());
    }

    public function test_joining_again_keeps_the_existing_role(): void
    {
        [$owner, $band, $url] = $this->bandWithInvite();

        $this->actingAs($owner)->get($url)->assertRedirect(route('events.index'));
        $this->actingAs($owner)->post($url)->assertRedirect();

        $this->assertTrue($owner->fresh()->ownsBand($band));
    }

    public function test_a_new_link_retires_the_old_one_and_turning_it_off_kills_it(): void
    {
        [$owner, $band, $oldUrl] = $this->bandWithInvite();
        $newUrl = $this->actingAs($owner)->postJson(route('bands.invite.store', $band))->json('invite_url');
        $joiner = User::factory()->create();

        $this->assertNotSame($oldUrl, $newUrl);
        $this->actingAs($joiner)->get($oldUrl)->assertInertia(fn ($page) => $page->where('band', null));
        $this->actingAs($joiner)->post($oldUrl)->assertNotFound();

        $this->actingAs($owner)->deleteJson(route('bands.invite.destroy', $band))->assertNoContent();
        $this->actingAs($joiner)->post($newUrl)->assertNotFound();
        $this->assertFalse($joiner->fresh()->belongsToBand($band));
    }

    public function test_the_invite_url_is_only_shown_to_owners(): void
    {
        [$owner, $band] = $this->bandWithInvite();
        $member = $this->addMember($band);

        // fresh(): the in-memory owner still holds the band from before the link existed.
        $this->actingAs($owner->fresh())->get(route('bands.edit'))
            ->assertInertia(fn ($page) => $page->where('inviteUrl', fn ($url) => str_contains($url, '/join/')));
        $member->switchBand($band);
        $this->actingAs($member)->get(route('bands.edit'))
            ->assertInertia(fn ($page) => $page->where('inviteUrl', null));
    }

    public function test_the_owner_removes_a_member_and_their_uploads_stay(): void
    {
        $owner = User::factory()->create();
        $band = $owner->currentBand();
        $member = $this->addMember($band);
        $member->switchBand($band);
        $event = Event::factory()->for($member)->create(['band_id' => $band->id]);

        $this->actingAs($owner)->delete(route('bands.members.destroy', [$band, $member]))->assertRedirect();

        $member = $member->fresh();
        $this->assertFalse($member->belongsToBand($band));
        $this->assertNull($member->current_band_id);
        $this->assertModelExists($event);
        $this->actingAs($member)->get(route('events.show', $event))->assertForbidden();
    }

    public function test_a_member_cannot_remove_someone_else(): void
    {
        $owner = User::factory()->create();
        $band = $owner->currentBand();
        $member = $this->addMember($band);
        $other = $this->addMember($band);

        $this->actingAs($member)->delete(route('bands.members.destroy', [$band, $other]))->assertForbidden();
        $this->actingAs($member)->delete(route('bands.members.destroy', [$band, $owner]))->assertForbidden();
    }

    public function test_a_member_can_leave(): void
    {
        $owner = User::factory()->create();
        $band = $owner->currentBand();
        $member = $this->addMember($band);

        $this->actingAs($member)->delete(route('bands.members.destroy', [$band, $member]))
            ->assertRedirect(route('events.index'));

        $this->assertFalse($member->fresh()->belongsToBand($band));
    }

    public function test_the_last_owner_cannot_leave_or_be_demoted_until_there_is_another(): void
    {
        $owner = User::factory()->create();
        $band = $owner->currentBand();
        $member = $this->addMember($band);

        $this->actingAs($owner)->delete(route('bands.members.destroy', [$band, $owner]))->assertSessionHasErrors('members');
        $this->actingAs($owner)->patch(route('bands.members.update', [$band, $owner]), ['role' => 'member'])->assertSessionHasErrors('members');
        $this->assertTrue($owner->fresh()->ownsBand($band));

        $this->actingAs($owner)->patch(route('bands.members.update', [$band, $member]), ['role' => 'owner'])->assertSessionHasNoErrors();
        $this->assertTrue($member->fresh()->ownsBand($band));

        $this->actingAs($owner)->delete(route('bands.members.destroy', [$band, $owner]))->assertSessionHasNoErrors();
        $this->assertFalse($owner->fresh()->belongsToBand($band));
    }

    public function test_the_only_member_cannot_leave(): void
    {
        $owner = User::factory()->create();
        $band = $owner->currentBand();

        $this->actingAs($owner)->delete(route('bands.members.destroy', [$band, $owner]))->assertSessionHasErrors('members');
        $this->assertTrue($owner->fresh()->belongsToBand($band));
    }

    public function test_only_owners_change_roles(): void
    {
        $owner = User::factory()->create();
        $band = $owner->currentBand();
        $member = $this->addMember($band);

        $this->actingAs($member)->patch(route('bands.members.update', [$band, $member]), ['role' => 'owner'])->assertForbidden();
        $this->assertFalse($member->fresh()->ownsBand($band));
    }

    public function test_cannot_manage_someone_outside_the_band(): void
    {
        $owner = User::factory()->create();
        $band = $owner->currentBand();
        $stranger = User::factory()->create();

        $this->actingAs($owner)->delete(route('bands.members.destroy', [$band, $stranger]))->assertNotFound();
        $this->actingAs($owner)->patch(route('bands.members.update', [$band, $stranger]), ['role' => 'owner'])->assertNotFound();
    }
}
