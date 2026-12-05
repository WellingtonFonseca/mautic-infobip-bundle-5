<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Service;

use MauticPlugin\MauticInfobipBundle\Service\SmsTemplateText;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:DADOS')]
class SmsTemplateTextTest extends TestCase
{
    public function testFillReplacesEveryOccurrenceAndKeepsUnknownPlaceholders(): void
    {
        $this->assertSame('Oi Ana, Ana! {{3}}', SmsTemplateText::fill('Oi {{1}}, {{ 1 }}! {{3}}', ['1' => 'Ana']));
    }

    public function testNonNumericPlaceholdersAreReported(): void
    {
        $this->assertSame(['name'], SmsTemplateText::nonNumeric('Oi {{1}} {{name}}'));
    }

    public function testUnreadableVariablesJsonIsAnEmptyMap(): void
    {
        $this->assertSame([], SmsTemplateText::variables('not json'));
        $this->assertSame([], SmsTemplateText::variables(null));
    }

    public function testUnmappedDetection(): void
    {
        $vars = [
            '1' => ['source' => 'static', 'value' => 'x'],
            '2' => ['source' => 'field', 'field' => ''],
            '3' => ['source' => 'field', 'field' => 'firstname'],
            '4' => ['source' => 'static', 'value' => '  '],
        ];
        $this->assertFalse(SmsTemplateText::isUnmapped('1', $vars));
        $this->assertTrue(SmsTemplateText::isUnmapped('2', $vars));
        $this->assertFalse(SmsTemplateText::isUnmapped('3', $vars));
        $this->assertTrue(SmsTemplateText::isUnmapped('4', $vars));
        $this->assertTrue(SmsTemplateText::isUnmapped('9', $vars));
    }
}
