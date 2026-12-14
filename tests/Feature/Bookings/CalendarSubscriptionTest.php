<?php

declare(strict_types=1);

namespace Tests\Feature\Bookings;

use App\Livewire\Bookings\CalendarSubscription;
use App\Models\Mship\Account;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CalendarSubscriptionTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function it_generates_a_token_and_shows_the_feed_url_and_calendar_links_to_the_signed_in_member(): void
    {
        $account = Account::factory()->createQuietly();

        $this->assertNull($account->calendar_feed_token);

        $component = Livewire::actingAs($account)->test(CalendarSubscription::class);

        $token = $account->fresh()->calendar_feed_token;
        $this->assertNotNull($token);

        $feedUrl = route('api.bookings.calendar.feed', ['token' => $token]);

        $component
            ->assertSeeHtml('id="calendar-subscription"')
            ->assertSee('Calendar subscription')
            ->assertSee($feedUrl);

        $html = $component->html();

        // Google Calendar uses the webcal scheme.
        $this->assertStringContainsString(
            'https://calendar.google.com/calendar/render?cid=webcal%3A%2F%2F',
            $html
        );
        $this->assertStringContainsString(rawurlencode($feedUrl), $html);
        $this->assertStringNotContainsString('cid=https', $html);

        // Outlook uses the add-subscription deeplink.
        $this->assertStringContainsString(
            'https://outlook.live.com/owa/?path=%2Fcalendar%2Faction%2Fcompose',
            $html
        );
        $this->assertStringContainsString('rru=addsubscription', $html);
        $this->assertStringNotContainsString('addfromweb', $html);
    }

    #[Test]
    public function resetting_the_token_invalidates_the_previous_url(): void
    {
        $account = Account::factory()->createQuietly();
        $oldToken = $account->ensureCalendarFeedToken();

        Livewire::actingAs($account)
            ->test(CalendarSubscription::class)
            ->call('regenerate')
            ->assertSee(route('api.bookings.calendar.feed', [
                'token' => $account->fresh()->calendar_feed_token,
            ]));

        $this->assertNotSame($oldToken, $account->fresh()->calendar_feed_token);

        $this->get(route('api.bookings.calendar.feed', ['token' => $oldToken]))
            ->assertNotFound();
    }

    #[Test]
    public function guests_are_not_given_a_feed_url(): void
    {
        Livewire::test(CalendarSubscription::class)
            ->assertSee('Sign in to subscribe to your bookings.')
            ->assertDontSee('Copy link');
    }
}
