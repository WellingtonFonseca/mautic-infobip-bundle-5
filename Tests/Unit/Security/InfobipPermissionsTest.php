<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Security;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use MauticPlugin\MauticInfobipBundle\Security\Permissions\InfobipPermissions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:CRITICO')]
class InfobipPermissionsTest extends TestCase
{
    public function testNumbersPermissionsAreRegisteredUnderInfobip(): void
    {
        $helper = $this->createMock(CoreParametersHelper::class);
        $helper->method('all')->willReturn([]);
        $perm = new InfobipPermissions($helper);

        $this->assertSame('infobip', $perm->getName());
        $all = $perm->getPermissions();
        $this->assertArrayHasKey('numbers', $all);
        foreach (['viewown', 'viewother', 'create', 'editown', 'editother', 'deleteown', 'deleteother', 'full'] as $level) {
            $this->assertArrayHasKey($level, $all['numbers'], "numbers:$level");
        }
    }
}
