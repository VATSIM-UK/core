<?php

namespace Tests\Unit\Account\Feedback;

use App\Models\Mship\Feedback\Feedback;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FeedbackModelTest extends TestCase
{
    private $feedback;

    protected function setUp(): void
    {
        parent::setUp();
        $this->feedback = factory(Feedback::class)->create();
    }

    #[Test]
    public function it_marks_the_feedback_as_actioned_and_un_actioned()
    {
        $this->assertNull($this->feedback->actioned_at);
        $this->assertNull($this->feedback->actioned_comment);
        $this->assertNull($this->feedback->actioned_by_id);
        $this->assertFalse($this->feedback->actioned);

        $this->feedback->markActioned($this->privacc, 'Test');

        $this->assertNotNull($this->feedback->actioned_at);
        $this->assertNotNull($this->feedback->actioned_comment);
        $this->assertEquals($this->privacc->id, $this->feedback->actioned_by_id);
        $this->assertTrue($this->feedback->fresh()->actioned);

        $this->feedback->markUnActioned();

        $this->assertNull($this->feedback->actioned_at);
        $this->assertNull($this->feedback->actioned_comment);
        $this->assertNull($this->feedback->actioned_by_id);
    }

    #[Test]
    public function it_marks_the_feedback_as_sent()
    {
        $comment = 'Test';

        $this->assertNull($this->feedback->sent_at);
        $this->assertNull($this->feedback->sent_comment);
        $this->assertNull($this->feedback->sent_by_id);
        $this->assertNull($this->feedback->actioned_at);
        $this->assertNull($this->feedback->actioned_comment);
        $this->assertNull($this->feedback->actioned_by_id);

        $this->feedback->markSent($this->privacc, $comment);

        $this->assertNotNull($this->feedback->sent_at);
        $this->assertEquals($comment, $this->feedback->sent_comment);
        $this->assertEquals($this->privacc->id, $this->feedback->sent_by_id);

        /* Sending feedback also actions it */
        $this->assertNotNull($this->feedback->actioned_at);
        $this->assertNotNull($this->feedback->actioned_comment);
        $this->assertEquals($this->privacc->id, $this->feedback->actioned_by_id);
    }

    #[Test]
    public function it_correctly_returns_sent_scope()
    {
        $this->feedback->markSent($this->privacc);

        $unsentFeedback = factory(Feedback::class)->create();

        $this->assertTrue(Feedback::sent()->get()->contains($this->feedback));
        $this->assertFalse(Feedback::sent()->get()->contains($unsentFeedback));
    }
}
