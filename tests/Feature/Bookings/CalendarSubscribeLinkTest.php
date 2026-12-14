<?php

declare(strict_types=1);

namespace Tests\Feature\Bookings;

use App\Livewire\Bookings\Calendar;
use App\Models\Mship\Account;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CalendarSubscribeLinkTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function it_redirects_to_the_subscription_card_on_the_dashboard(): void
    {
        $this->get(route('site.bookings.calendar.subscribe'))
            ->assertRedirect(route('mship.manage.dashboard').'#calendar-subscription');
    }

    #[Test]
    public function the_calendar_links_only_signed_in_members_to_the_subscription(): void
    {
        Livewire::test(Calendar::class)
            ->assertDontSeeHtml(route('site.bookings.calendar.subscribe'));

        Livewire::actingAs(Account::factory()->createQuietly())
            ->test(Calendar::class)
            ->assertSeeHtml(route('site.bookings.calendar.subscribe'));
    }
}
