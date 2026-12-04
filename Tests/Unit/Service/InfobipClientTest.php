<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Service;

use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use MauticPlugin\MauticInfobipBundle\Service\InfobipClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InfobipClientTest extends TestCase
{
    private function client(string $key): InfobipClient
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->method('decryptApiKey')->willReturn($key);

        return new InfobipClient($model);
    }

    public function testMissingKeyIsIncompleteWithoutCallingOut(): void
    {
        $n = (new InfobipNumber())->setBaseUrl('https://xyz.api.infobip.com');
        $this->assertSame(
            ['ok' => false, 'status' => null, 'message' => 'mautic.infobip.number.test.incomplete'],
            $this->client('')->testConnection($n)
        );
    }

    public function testMissingBaseUrlIsIncomplete(): void
    {
        $this->assertSame('mautic.infobip.number.test.incomplete', $this->client('secret')->testConnection(new InfobipNumber())['message']);
    }

    public function testUnreachableHostGivesFixedMessageAndNeverLeaksTheKey(): void
    {
        $n   = (new InfobipNumber())->setBaseUrl('https://127.0.0.1:1');
        $res = $this->client('TOP-SECRET-KEY')->testConnection($n);

        $this->assertFalse($res['ok']);
        $this->assertNull($res['status']);
        $this->assertSame('mautic.infobip.number.test.unreachable', $res['message']);
        $this->assertStringNotContainsString('TOP-SECRET-KEY', json_encode($res));
    }
}
