<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Model;

use Mautic\CoreBundle\Helper\EncryptionHelper;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:DADOS')]
class InfobipNumberModelTest extends TestCase
{
    /**
     * Model whose parent save (database) is cut off: only the key handling of saveEntity runs.
     */
    private function model(): InfobipNumberModel
    {
        $enc = $this->createMock(EncryptionHelper::class);
        $enc->method('encrypt')->willReturnCallback(static fn (string $v) => 'enc:'.$v);

        $model = new class() extends InfobipNumberModel {
            public function __construct()
            {
            }

            public function saveEntity($entity, $unlock = true): void
            {
                try {
                    parent::saveEntity($entity, $unlock);
                } catch (\Throwable) {
                    // database/dispatcher are not wired in a unit test; the key handling ran before the parent call
                }
            }
        };
        $model->setEncryptionHelper($enc);

        return $model;
    }

    public function testSavingEncryptsTheKeyAndKeepsItOnTheEntityForApply(): void
    {
        $n = (new InfobipNumber())->setPlainApiKey('typed-key');
        $this->model()->saveEntity($n);

        $this->assertSame('enc:typed-key', $n->getApiKey());
        $this->assertSame('typed-key', $n->getPlainApiKey(), 'Apply re-renders the form from this entity: the key must not vanish');
    }

    public function testBlankKeyKeepsTheStoredOne(): void
    {
        $n = (new InfobipNumber())->setApiKey('enc:old');
        $this->model()->saveEntity($n);

        $this->assertSame('enc:old', $n->getApiKey());
    }
}
