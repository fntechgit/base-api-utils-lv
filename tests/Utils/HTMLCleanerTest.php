<?php namespace Tests\Utils;

use libs\utils\HTMLCleaner;
use Tests\TestCase;

final class HTMLCleanerTest extends TestCase
{
    public function testRemovesScriptsAndEventHandlers(): void
    {
        $clean = HTMLCleaner::cleanData(
            ['bio' => '<p onclick="steal()">Hi<script>alert(1)</script></p>'],
            ['bio']
        );

        $this->assertSame('<p>Hi</p>', $clean['bio']);
    }

    public function testKeepsTextAlignAndDropsEveryOtherStyle(): void
    {
        $clean = HTMLCleaner::cleanData(
            ['bio' => '<p style="text-align:center;color:red;position:fixed;">Hi</p>'],
            ['bio']
        );

        $this->assertSame('<p style="text-align:center;">Hi</p>', $clean['bio']);
    }

    public function testLinksOpenInANewTabWithoutTheOpener(): void
    {
        $clean = HTMLCleaner::cleanData(
            ['bio' => '<a href="https://example.com">site</a>'],
            ['bio']
        );

        $this->assertSame(
            '<a href="https://example.com" target="_blank" rel="noreferrer noopener">site</a>',
            $clean['bio']
        );
    }

    public function testDropsJavascriptLinks(): void
    {
        $clean = HTMLCleaner::cleanData(
            ['bio' => '<a href="javascript:alert(1)">x</a>'],
            ['bio']
        );

        $this->assertStringNotContainsString('javascript', $clean['bio']);
    }

    public function testCleansOnlyTheListedFieldsThatArePresent(): void
    {
        $data = [
            'bio'   => '<b>bold</b><script>x</script>',
            'title' => '<script>kept as is</script>',
        ];

        $clean = HTMLCleaner::cleanData($data, ['bio', 'statement_of_interest']);

        $this->assertSame('<b>bold</b>', $clean['bio']);
        $this->assertSame($data['title'], $clean['title']);
        $this->assertArrayNotHasKey('statement_of_interest', $clean);
    }
}
