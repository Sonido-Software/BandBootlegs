<?php

namespace Tests\Feature;

use App\Models\Band;
use App\Models\ConnectedApp;
use App\Models\Event;
use App\Models\EventInvite;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConnectedAppTest extends TestCase
{
    use RefreshDatabase;

    private const VERIFIER = 'a-secret-verifier-only-the-app-knows';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // Whatever this machine's .env allows.
        config(['services.connect.gigwithme.hosts' => ['gigwithme.app']]);
    }

    /** @return array<string, string> */
    private function trip(array $with = []): array
    {
        return [
            'app' => 'gigwithme',
            'return' => 'https://gigwithme.app/bootlegs/connected',
            'state' => 'state-1234567890abcdef',
            'challenge' => hash('sha256', self::VERIFIER),
            'external_id' => '7',
            'external_name' => 'The Elephants',
            ...$with,
        ];
    }

    private function approve(User $owner, Band $band): string
    {
        $url = $this->actingAs($owner)->post(route('connect.approve'), [...$this->trip(), 'band_id' => $band->id])
            ->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://gigwithme.app/bootlegs/connected?code=', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('state-1234567890abcdef', $query['state']);
        auth()->logout();

        return $query['code'];
    }

    private function connect(User $owner): string
    {
        return $this->postJson('/api/connect/token', [
            'code' => $this->approve($owner, $owner->currentBand()),
            'verifier' => self::VERIFIER,
        ])->assertOk()->json('token');
    }

    /** @return array<string, mixed> */
    private function gig(array $with = []): array
    {
        return ['ref' => '42', 'name' => 'Vans Dive Bar', 'type' => 'live_show', 'date' => '2026-12-20', 'location' => 'Vans', ...$with];
    }

    public function test_guests_log_in_and_come_back(): void
    {
        $this->get(route('connect.show', $this->trip()))->assertRedirect(route('login'));
        $this->assertStringContainsString('/connect?', session('url.intended'));
    }

    public function test_the_page_lists_only_bands_the_person_owns(): void
    {
        $user = User::factory()->create();
        $own = $user->currentBand();
        $other = User::factory()->create()->currentBand();
        $other->members()->attach($user->id, ['role' => Band::ROLE_MEMBER]);

        $this->actingAs($user)->get(route('connect.show', $this->trip()))->assertInertia(fn ($page) => $page
            ->component('Connect/Show')
            ->where('trip.external_name', 'The Elephants')
            ->has('bands', 1)
            ->where('bands.0.id', $own->id));

        $this->post(route('connect.approve'), [...$this->trip(), 'band_id' => $other->id])->assertForbidden();
        $this->assertDatabaseCount('connected_apps', 0);
    }

    public function test_it_only_sends_people_back_to_the_apps_own_callback(): void
    {
        $user = User::factory()->create();
        $band = $user->currentBand();

        foreach ([
            ['return' => 'https://evil.example/bootlegs/connected'],
            ['return' => 'http://gigwithme.app/bootlegs/connected'],
            ['return' => 'https://gigwithme.app.evil.example/bootlegs/connected'],
            ['return' => 'https://user@gigwithme.app/bootlegs/connected'],
            ['return' => 'https://gigwithme.app:8443/bootlegs/connected'],
            // The right host, but not the callback itself.
            ['return' => 'https://gigwithme.app/dashboard'],
            ['return' => 'https://gigwithme.app'],
            ['return' => 'https://gigwithme.app/bootlegs/connected?next=x'],
            ['app' => 'other'],
            ['state' => 'short'],
            ['challenge' => 'nope'],
        ] as $bad) {
            $this->actingAs($user)->get(route('connect.show', $this->trip($bad)))
                ->assertInertia(fn ($page) => $page->where('trip', null)->where('cancelUrl', null));
            $this->post(route('connect.approve'), [...$this->trip($bad), 'band_id' => $band->id])->assertStatus(422);
        }
    }

    public function test_a_code_needs_its_verifier_works_once_and_expires(): void
    {
        $owner = User::factory()->create();
        $code = $this->approve($owner, $owner->currentBand());

        $this->postJson('/api/connect/token', ['code' => $code, 'verifier' => 'wrong'])->assertStatus(422);
        $this->postJson('/api/connect/token', ['code' => $code, 'verifier' => self::VERIFIER])
            ->assertOk()->assertJsonPath('band.id', $owner->currentBand()->id);
        $this->postJson('/api/connect/token', ['code' => $code, 'verifier' => self::VERIFIER])->assertStatus(422);

        $late = $this->approve($owner, $owner->currentBand());
        $this->travel(11)->minutes();
        $this->postJson('/api/connect/token', ['code' => $late, 'verifier' => self::VERIFIER])->assertStatus(422);
    }

    public function test_connecting_again_replaces_the_old_connection(): void
    {
        $owner = User::factory()->create();
        $old = $this->connect($owner);
        $new = $this->connect($owner);

        $this->withToken($old)->postJson('/api/events', $this->gig())->assertUnauthorized();
        $this->withToken($new)->postJson('/api/events', $this->gig())->assertOk();
        $this->assertSame(1, ConnectedApp::count());
    }

    public function test_it_creates_an_event_once_in_its_own_band(): void
    {
        $owner = User::factory()->create();
        $token = $this->connect($owner);
        $stranger = Event::factory()->create(['event_date' => '2026-12-20', 'type' => 'live_show', 'external_ref' => 'gigwithme:42']);

        $first = $this->withToken($token)->postJson('/api/events', $this->gig())->assertOk()->assertJsonPath('upload', null);
        $second = $this->withToken($token)->postJson('/api/events', $this->gig(['name' => 'Renamed']))->assertOk();

        $this->assertSame($first->json('event.id'), $second->json('event.id'));
        $this->assertNotSame($stranger->id, $first->json('event.id'));
        $event = Event::find($first->json('event.id'));
        $this->assertSame($owner->currentBand()->id, $event->band_id);
        $this->assertSame('Vans Dive Bar', $event->name);
        $this->assertSame('2026-12-20', $event->event_date->toDateString());
    }

    public function test_it_uses_the_one_event_made_by_hand_that_day(): void
    {
        $owner = User::factory()->create();
        $token = $this->connect($owner);
        $band = $owner->currentBand();
        $mine = Event::factory()->create(['band_id' => $band->id, 'name' => 'Mine', 'type' => 'live_show', 'event_date' => '2026-12-20']);
        Event::factory()->create(['band_id' => $band->id, 'type' => 'rehearsal', 'event_date' => '2026-12-20']);

        $this->withToken($token)->postJson('/api/events', $this->gig())->assertJsonPath('event.id', $mine->id)->assertJsonPath('event.name', 'Mine');
        // A second gig that day is another event.
        $this->withToken($token)->postJson('/api/events', $this->gig(['ref' => '43']))->assertJsonPath('event.name', 'Vans Dive Bar');
    }

    public function test_the_event_links_back_to_the_apps_page_for_the_band_only(): void
    {
        $owner = User::factory()->create();
        $token = $this->connect($owner);
        $mine = Event::factory()->create(['band_id' => $owner->currentBand()->id, 'name' => 'Mine', 'type' => 'live_show', 'event_date' => '2026-12-20', 'share_token' => 'shared-token']);
        $ask = fn (?string $url) => $this->withToken($token)->postJson('/api/events', $this->gig(['url' => $url]))->assertOk()->assertJsonPath('event.id', $mine->id);

        $ask('https://gigwithme.app/gigs/1/open');
        $ask('https://gigwithme.app/gigs/42/open');
        $ask(null);
        $this->actingAs($owner)->get(route('events.show', $mine))->assertInertia(fn ($page) => $page
            ->where('event.app_link', ['name' => 'GigWithMe', 'url' => 'https://gigwithme.app/gigs/42/open'])
            ->where('event.name', 'Mine'));
        $this->get(route('events.shared', 'shared-token'))->assertInertia(fn ($page) => $page->where('event.app_link', null));

        $to = Band::factory()->create();
        $mine->refresh()->transferTo($to);
        $this->assertNull($mine->fresh()->external_url);
    }

    public function test_a_new_event_keeps_the_link_to_the_apps_page(): void
    {
        $owner = User::factory()->create();
        $token = $this->connect($owner);

        $id = $this->withToken($token)->postJson('/api/events', $this->gig(['ref' => '7', 'url' => 'https://gigwithme.app/gigs/7/open']))->assertOk()->json('event.id');

        $this->actingAs($owner)->get(route('events.show', $id))->assertInertia(fn ($page) => $page
            ->where('event.app_link', ['name' => 'GigWithMe', 'url' => 'https://gigwithme.app/gigs/7/open']));
    }

    public function test_a_link_off_the_apps_site_is_ignored(): void
    {
        $token = $this->connect(User::factory()->create());

        foreach (['https://evil.example/gigs/42', 'javascript:alert(1)', 'http://gigwithme.app/gigs/42', 'https://gigwithme.app@evil.example/'] as $i => $url) {
            $id = $this->withToken($token)->postJson('/api/events', $this->gig(['ref' => "r{$i}", 'date' => "2026-12-1{$i}", 'url' => $url]))->assertOk()->json('event.id');
            $this->assertNull(Event::find($id)->external_url);
        }
    }

    public function test_two_events_that_day_are_left_alone(): void
    {
        $owner = User::factory()->create();
        $token = $this->connect($owner);
        Event::factory()->count(2)->create(['band_id' => $owner->currentBand()->id, 'type' => 'live_show', 'event_date' => '2026-12-20']);

        $this->withToken($token)->postJson('/api/events', $this->gig())->assertOk();
        $this->assertSame(3, $owner->currentBand()->events()->count());
    }

    public function test_the_upload_link_is_kept_extended_and_replaced_once_turned_off(): void
    {
        $token = $this->connect(User::factory()->create());
        $ask = fn () => $this->withToken($token)->postJson('/api/events', $this->gig(['upload_link_days' => 90]))->assertOk()->json('upload.url');

        $url = $ask();
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('invite.active', true));
        $this->travel(80)->days();
        $this->assertSame($url, $ask());
        $this->travel(20)->days();
        $this->get($url)->assertInertia(fn ($page) => $page->where('invite.active', true));

        EventInvite::sole()->update(['revoked_at' => now()]);
        $this->assertNotSame($url, $ask());
    }

    public function test_disconnecting_stops_the_app_but_keeps_upload_links(): void
    {
        $owner = User::factory()->create();
        $token = $this->connect($owner);
        $url = $this->withToken($token)->postJson('/api/events', $this->gig(['upload_link_days' => 90]))->json('upload.url');
        $band = $owner->currentBand();
        $app = ConnectedApp::sole();

        $member = User::factory()->create();
        $band->members()->attach($member->id, ['role' => Band::ROLE_MEMBER]);
        $this->actingAs($member)->delete(route('bands.apps.destroy', [$band, $app]))->assertForbidden();
        $this->get(route('bands.edit'))->assertOk();

        $this->actingAs($owner)->get(route('bands.edit'))->assertInertia(fn ($page) => $page->where('apps.0.external_name', 'The Elephants'));
        $this->delete(route('bands.apps.destroy', [$band, $app]))->assertRedirect();

        $this->withToken($token)->postJson('/api/events', $this->gig())->assertUnauthorized();
        $this->get($url)->assertInertia(fn ($page) => $page->where('invite.active', true));
    }

    public function test_an_owner_cannot_disconnect_another_bands_app(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $this->connect($other);
        $theirs = ConnectedApp::sole();

        $this->actingAs($owner)->delete(route('bands.apps.destroy', [$owner->currentBand(), $theirs]))->assertNotFound();
        $this->assertTrue(ConnectedApp::whereKey($theirs->id)->exists());
    }

    public function test_an_event_moved_to_another_band_is_no_longer_the_apps(): void
    {
        $owner = User::factory()->create();
        $token = $this->connect($owner);
        $band = $owner->currentBand();
        $to = Band::factory()->create();
        $to->members()->attach($owner->id, ['role' => Band::ROLE_OWNER]);
        $moved = Event::find($this->withToken($token)->postJson('/api/events', $this->gig())->json('event.id'));

        $moved->transferTo($to);
        $this->assertNull($moved->fresh()->external_ref);

        // Asking again makes a new one in the band the app is connected to.
        $again = $this->withToken($token)->postJson('/api/events', $this->gig())->assertOk()->json('event.id');
        $this->assertNotSame($moved->id, $again);
        $this->assertSame($band->id, Event::find($again)->band_id);
    }

    public function test_the_api_answers_in_json_without_being_asked_to(): void
    {
        $token = $this->connect(User::factory()->create());

        $this->withToken($token)->post('/api/events', $this->gig(['type' => 'nope']))
            ->assertUnprocessable()->assertJsonValidationErrors('type');
    }

    public function test_the_app_can_disconnect_itself(): void
    {
        $token = $this->connect(User::factory()->create());

        $this->withToken($token)->deleteJson('/api/connection')->assertNoContent();
        $this->withToken($token)->deleteJson('/api/connection')->assertUnauthorized();
        $this->postJson('/api/events', $this->gig())->assertUnauthorized();
    }
}
