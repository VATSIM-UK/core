<?php

declare(strict_types=1);

namespace Tests\Unit\Training;

use App\Filament\Training\Concerns\InteractsWithCtsRichEditorNotes;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CtsRichEditorNotesTest extends TestCase
{
    use InteractsWithCtsRichEditorNotes;

    #[Test]
    public function it_sanitizes_rich_text_notes_when_saving(): void
    {
        // Preserves allowed rich text formatting.
        $saved = $this->ctsRichContentNotesForCts('<p><strong>Bold</strong> and <em>italic</em> with <u>underline</u></p>');

        $this->assertStringContainsString('<strong>Bold</strong>', $saved);
        $this->assertStringContainsString('<em>italic</em>', $saved);
        $this->assertStringContainsString('<u>underline</u>', $saved);

        // Preserves heading tags.
        $saved = $this->ctsRichContentNotesForCts('<h2>Section title</h2><p>Body text</p>');

        $this->assertStringContainsString('<h2>Section title</h2>', $saved);
        $this->assertStringContainsString('<p>Body text</p>', $saved);

        // Preserves paragraphs and line breaks.
        $saved = $this->ctsRichContentNotesForCts('<p>First line</p><p>Second line</p><p>Third with<br>break</p>');

        $this->assertStringContainsString('<p>First line</p>', $saved);
        $this->assertStringContainsString('<p>Second line</p>', $saved);
        $this->assertStringContainsString('<br>', $saved);

        // Normalizes empty paragraphs.
        $saved = $this->ctsRichContentNotesForCts('<p>Before</p><p></p><p>After</p>');

        $this->assertStringContainsString('<p><br></p>', $saved);

        // Strips disallowed tags and attributes.
        $saved = $this->ctsRichContentNotesForCts('<p onclick="alert(1)">Hello<script>alert(1)</script> <a href="https://evil.test">link</a></p>');

        $this->assertSame('<p>Hello <a href="https://evil.test">link</a></p>', $saved);

        // Strips unquoted event handlers and malformed tags.
        $saved = $this->ctsRichContentNotesForCts('<p>Hello <span onmouseover=alert(1)>there</span></p><p/onclick=alert(2)>Click</p>');

        $this->assertStringNotContainsString('onmouseover', $saved);
        $this->assertStringNotContainsString('onclick', $saved);
        $this->assertStringContainsString('Hello <span>there</span>', $saved);
        $this->assertStringContainsString('<p>Click</p>', $saved);

        // Preserves editor text colours and alignment.
        $saved = $this->ctsRichContentNotesForCts('<p style="text-align: center;">'
            .'<span data-color="improvement" class="color" style="--color: #16a34a; --dark-color: #4ade80">Improved</span>'
            .'</p>');

        $this->assertStringContainsString('text-align: center', $saved);
        $this->assertStringContainsString('data-color="improvement"', $saved);
        $this->assertStringContainsString('--color: #16a34a', $saved);
    }

    #[Test]
    public function it_renders_notes_for_hydration_and_display(): void
    {
        $this->assertSame(
            '<p>Line one</p><p><br></p><p>Line three</p>',
            $this->ctsRichEditorHtmlForHydration("Line one\n\nLine three"),
        );

        // Plain text whitespace is preserved for display.
        $display = $this->ctsPlainNotesForHtmlDisplay("Line one\n\nLine  with  spaces");

        $this->assertStringContainsString('white-space:pre-wrap', $display);
        $this->assertStringContainsString("Line one\n\nLine  with  spaces", $display);

        // Sanitized HTML notes are rendered for display.
        $display = $this->ctsPlainNotesForHtmlDisplay('<p><strong>Legacy</strong></p><p></p><p>content</p>');

        $this->assertStringContainsString('<strong>Legacy</strong>', $display);
        $this->assertStringContainsString('<p><br></p>', $display);
        $this->assertStringContainsString('white-space:pre-wrap', $display);

        // Heading tags are rendered for display.
        $display = $this->ctsPlainNotesForHtmlDisplay('<h3>Criteria</h3><p>Details</p>');

        $this->assertStringContainsString('<h3>Criteria</h3>', $display);
        $this->assertStringContainsString('<p>Details</p>', $display);
    }
}
