<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplate;
use MauticPlugin\MauticInfobipBundle\Service\SmsTemplateUsageFinder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InfobipApiControllerReadTest extends TestCase
{
    private function controller(bool $campaignView): InfobipApiController
    {
        $security = $this->createMock(CorePermissions::class);
        $security->method('hasEntityAccess')->willReturn(true);
        $security->method('isGranted')->willReturnCallback(static fn (string $p): bool => 'campaign:campaigns:viewother' === $p ? $campaignView : true);

        $c = (new \ReflectionClass(InfobipApiController::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(CommonController::class, 'security'))->setValue($c, $security);

        return $c;
    }

    /** @param list<object> $rows */
    private function em(string $class, array $rows): EntityManagerInterface
    {
        $repo = $this->createMock(EntityRepository::class);
        $repo->method('findBy')->willReturn($rows);
        $repo->method('find')->willReturnCallback(static function (int $id) use ($rows) {
            foreach ($rows as $r) {
                if ($r->getId() === $id) {
                    return $r;
                }
            }

            return null;
        });
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->with($class)->willReturn($repo);

        return $em;
    }

    private function setId(object $o, int $id): void
    {
        (new \ReflectionProperty($o, 'id'))->setValue($o, $id);
    }

    public function testNumbersWithoutRequestReturnsEveryRowNotOnlyFirstPage(): void
    {
        $rows = [];
        for ($i = 1; $i <= 45; ++$i) {
            $n = (new InfobipNumber())->setName(sprintf('infobip-api-read · number %02d', $i));
            $this->setId($n, $i);
            $rows[] = $n;
        }
        $em = $this->em(InfobipNumber::class, $rows);
        $c  = $this->controller(true);

        $all  = json_decode((string) $c->numbersAction($em)->getContent(), true);
        $http = json_decode((string) $c->numbersAction($em, new Request())->getContent(), true);

        $this->assertCount(45, $all['numbers']);
        $this->assertSame(45, $all['total']);
        $this->assertCount(30, $http['numbers'], 'the HTTP path keeps the default page size');
        $this->assertSame(45, $http['total']);
    }

    public function testTemplatesWithoutRequestReturnsEveryRowNotOnlyFirstPage(): void
    {
        $rows = [];
        for ($i = 1; $i <= 45; ++$i) {
            $t = (new InfobipSmsTemplate())->setName(sprintf('infobip-api-read · template %02d', $i));
            $this->setId($t, $i);
            $rows[] = $t;
        }
        $em = $this->em(InfobipSmsTemplate::class, $rows);
        $c  = $this->controller(true);

        $all  = json_decode((string) $c->templatesAction($em)->getContent(), true);
        $http = json_decode((string) $c->templatesAction($em, new Request())->getContent(), true);

        $this->assertCount(45, $all['templates']);
        $this->assertCount(30, $http['templates']);
    }

    /** @return array<string, array{0: bool}> */
    public static function campaignPerm(): array
    {
        return ['without campaign view' => [false], 'with campaign view' => [true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('campaignPerm')]
    public function testTemplateCampaignUsagesIsNullWithoutCampaignViewPermission(bool $granted): void
    {
        $t = (new InfobipSmsTemplate())->setName('infobip-api-read · template usages');
        $this->setId($t, 3);
        $em = $this->em(InfobipSmsTemplate::class, [$t]);

        $usages = $this->createMock(SmsTemplateUsageFinder::class);
        $usages->expects($granted ? $this->once() : $this->never())->method('findUsages')->with(3)->willReturn([['id' => 8, 'name' => 'c']]);

        $r    = $this->controller($granted)->templateAction($em, $usages, 3);
        $json = json_decode((string) $r->getContent(), true);

        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame($granted ? [['id' => 8, 'name' => 'c']] : null, $json['template']['campaignUsages']);
    }
}
