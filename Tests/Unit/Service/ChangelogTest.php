<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Service;

use MauticPlugin\MauticInfobipBundle\Service\Changelog;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class ChangelogTest extends TestCase
{
    public function testParsesDaysInFileOrderWithTheirItems(): void
    {
        $md = "# Changelog\n\nintro - not an item\n\n## 2026-12-04\n<!-- v1 -->\n- first\n- second  \n\n## 2026-12-03\n- older\n";

        $this->assertSame([
            ['date' => '2026-12-04', 'items' => ['first', 'second']],
            ['date' => '2026-12-03', 'items' => ['older']],
        ], Changelog::parse($md));
    }

    public function testChangesOutsideADatedDayAreIgnored(): void
    {
        $md = "- before any day\n## 2026-12-04\n- kept\n## Unreleased\n- not the previous day's\n### sub\n- also not\n";

        $this->assertSame([['date' => '2026-12-04', 'items' => ['kept']]], Changelog::parse($md));
    }

    public function testMalformedDateHeadingIsNotADay(): void
    {
        $this->assertSame([], Changelog::parse("## 2026-1-4\n- x\n## not a date\n- y\n"));
    }

    public function testWindowsLineEndingsAreAccepted(): void
    {
        $this->assertSame([['date' => '2026-12-04', 'items' => ['a']]], Changelog::parse("## 2026-12-04\r\n- a\r\n"));
    }

    public function testMissingFileGivesNoDaysInsteadOfFailing(): void
    {
        $this->assertSame([], Changelog::days('/nonexistent/ChangelogTest·missing.md'));
    }

    public function testRealChangelogFileHasAtLeastOneDay(): void
    {
        $days = Changelog::days();

        $this->assertNotEmpty($days);
        $this->assertNotEmpty($days[0]['items']);
    }
}
