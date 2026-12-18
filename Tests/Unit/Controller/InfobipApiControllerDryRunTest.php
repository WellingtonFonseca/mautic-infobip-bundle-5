<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Service\InfobipSmsSender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InfobipApiControllerDryRunTest extends TestCase
{
    /** @return array<string, array{0: mixed, 1: bool}> value sent as dryRun (null = absent) => must really send */
    public static function cases(): array
    {
        return [
            'absent'        => [null, false],
            'empty string'  => ['', false],
            'true'          => [true, false],
            'string true'   => ['true', false],
            'string 1'      => ['1', false],
            'false'         => [false, true],
            'string false'  => ['false', true],
            'string FALSE'  => ['FALSE', true],
            'string 0'      => ['0', true],
            'int 0'         => [0, true],
        ];
    }

    #[DataProvider('cases')]
    public function testSmsIsSentOnlyWhenDryRunIsExplicitlyFalse(mixed $dryRun, bool $mustSend): void
    {
        $number = (new InfobipNumber())->setName('infobip-api-dryrun · number');
        $number->setIsPublished(true);
        (new \ReflectionProperty($number, 'id'))->setValue($number, 5);

        $repo = $this->createMock(EntityRepository::class);
        $repo->method('find')->willReturn($number);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);

        $lead = new Lead();
        (new \ReflectionProperty($lead, 'id'))->setValue($lead, 9);
        $leads = $this->createMock(LeadModel::class);
        $leads->method('getEntity')->willReturn($lead);

        $dnc = $this->createMock(DncModel::class);
        $dnc->method('isContactable')->willReturn(DoNotContact::IS_CONTACTABLE);

        $sender = $this->createMock(InfobipSmsSender::class);
        $sender->expects($mustSend ? $this->once() : $this->never())->method('send')
            ->willReturn(['accepted' => true, 'sendId' => 77, 'messageId' => 'mid-1', 'error' => null, 'code' => null]);

        $security = $this->createMock(CorePermissions::class);
        $security->method('hasEntityAccess')->willReturn(true);

        $c = (new \ReflectionClass(InfobipApiController::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(CommonController::class, 'security'))->setValue($c, $security);

        $body = ['number' => 5, 'contactId' => 9, 'origin' => 'segment', 'text' => 'hello', 'phone' => '+5511988887777'];
        if (null !== $dryRun) {
            $body['dryRun'] = $dryRun;
        }
        $request = new Request([], [], [], [], [], ['REQUEST_METHOD' => 'POST'], json_encode($body));

        $r    = $c->sendSmsAction($request, $em, $leads, $sender, $dnc, $this->createMock(\MauticPlugin\MauticInfobipBundle\Service\Log\EventLog::class));
        $json = json_decode((string) $r->getContent(), true);

        $this->assertSame($mustSend ? 201 : 200, $r->getStatusCode());
        $this->assertSame($mustSend, $json['sent']);
        $this->assertSame(!$mustSend, $json['dryRun']);
    }
}
