<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Service;

use MauticPlugin\MauticInfobipBundle\Service\BadgeColor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class BadgeColorTest extends TestCase
{
    #[DataProvider('meanings')]
    public function testMeaningMapsToColorClass(string $meaning, string $color): void
    {
        $this->assertSame($color, BadgeColor::of($meaning));
        $this->assertSame('badge-'.$color, BadgeColor::cssClass($meaning));
    }

    /** @return iterable<string, array{string, string}> */
    public static function meanings(): iterable
    {
        yield 'production is green' => ['production', 'green'];
        yield 'failed is red' => ['failed', 'red'];
        yield 'paused is orange' => ['paused', 'orange'];
        yield 'test is purple' => ['test', 'purple'];
        yield 'draft is cool-gray' => ['draft', 'cool-gray'];
        yield 'unknown falls back to gray' => ['no-such-meaning', 'gray'];
    }

    public function testPhpAndJsTwinsHaveTheSameMap(): void
    {
        $js = (string) file_get_contents(__DIR__.'/../../../Assets/js/badge-color.js');
        $this->assertSame(1, preg_match('/var MAP = \{(.*?)\};/s', $js, $m));
        preg_match_all("/'?([a-z-]+)'?: \[([^\]]*)\]/", $m[1], $rows, PREG_SET_ORDER);
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            preg_match_all("/'([a-z]+)'/", $row[2], $words);
            foreach ($words[1] as $meaning) {
                $this->assertSame($row[1], BadgeColor::of($meaning), "JS maps '$meaning' to {$row[1]}");
            }
        }
    }
}
