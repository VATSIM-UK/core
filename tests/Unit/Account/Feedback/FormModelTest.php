<?php

namespace Tests\Unit\Account\Feedback;

use App\Models\Mship\Feedback\Form;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FormModelTest extends TestCase
{
    #[Test]
    public function it_returns_the_public_scope()
    {
        $notPublic = factory(Form::class)->create([
            'public' => 0,
        ]);

        $isPublic = factory(Form::class)->create([
            'public' => 1,
        ]);

        $this->assertTrue(Form::public()->get()->contains($isPublic));
        $this->assertFalse(Form::public()->get()->contains($notPublic));
    }
}
