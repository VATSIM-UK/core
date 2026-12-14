<?php

namespace Tests\Unit\Events;

use App\Enums\EventChecklistItem;
use App\Models\Events\Event;
use App\Models\Mship\Account;
use Tests\TestCase;

class EventTest extends TestCase
{
    public function test_reports_draft_and_published_state(): void
    {
        $event = Event::factory()->create(['published_at' => null]);

        $this->assertTrue($event->isDraft());
        $this->assertFalse($event->isPublished());

        $event = Event::factory()->create(['published_at' => now()]);

        $this->assertFalse($event->isDraft());
        $this->assertTrue($event->isPublished());
    }

    public function test_checklist_reports_ticked_and_outstanding_items(): void
    {
        $this->assertCount(count(EventChecklistItem::cases()), Event::factory()->create()->unpublishedChecklist());

        $event = Event::factory()
            ->withChecklistItem(EventChecklistItem::EoiPublished)
            ->withChecklistItem(EventChecklistItem::BriefingPublished)
            ->withChecklistItem(EventChecklistItem::BriefingCreated)
            ->withChecklistItem(EventChecklistItem::EcfmpSetUp)
            ->create();

        $this->assertEquals(
            ['Roster published', 'Banner created', 'My.vatsim.net published'],
            $event->unpublishedChecklist()
        );

        $event = Event::factory()
            ->withChecklistItem(EventChecklistItem::BannerCreated)
            ->create();

        $this->assertEquals(['banner_created'], $event->completedChecklistItems());
        $this->assertTrue($event->hasCompleted(EventChecklistItem::BannerCreated));
        $this->assertFalse($event->hasCompleted(EventChecklistItem::EoiPublished));
    }

    public function test_organiser_labels_abbreviate_managers_and_include_cid(): void
    {
        $this->assertSame([], Event::factory()->create()->organiserLabels());

        $manager = Account::factory()->create(['id' => 1234567, 'name_first' => 'Alex', 'name_last' => 'Smith']);
        $event = Event::factory()->withManagers($manager)->create();

        $this->assertSame(['Alex S. (1234567)'], $event->organiserLabels());
    }
}
