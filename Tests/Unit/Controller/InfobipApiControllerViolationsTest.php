<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Controller;

use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplate;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InfobipApiControllerViolationsTest extends TestCase
{
    private function run422(ConstraintViolationList $list, TranslatorInterface $translator): ?array
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->method('validate')->willReturn($list);

        $c = (new \ReflectionClass(InfobipApiController::class))->newInstanceWithoutConstructor();
        $m = new \ReflectionMethod($c, 'violations');
        $r = $m->invoke($c, $validator, $translator, new InfobipSmsTemplate());

        return null === $r ? null : ['status' => $r->getStatusCode(), 'body' => json_decode((string) $r->getContent(), true)];
    }

    public function testPluginKeyIsTranslatedWithParameters(): void
    {
        $key  = 'mautic.infobip.smstemplate.error.too_long';
        $list = new ConstraintViolationList([new ConstraintViolation($key, $key, ['%max%' => '160', '%missing%' => '2'], null, 'text', null)]);

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->expects($this->once())->method('trans')
            ->with($key, ['%max%' => '160', '%missing%' => '2'])
            ->willReturn('Max 160, missing 2');

        $out = $this->run422($list, $translator);

        $this->assertSame(422, $out['status']);
        $this->assertSame([['code' => 422, 'field' => 'text', 'message' => 'Max 160, missing 2']], $out['body']['errors']);
    }

    public function testAlreadyTranslatedMessageIsKeptAndNoViolationReturnsNull(): void
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->expects($this->never())->method('trans');

        $list = new ConstraintViolationList([new ConstraintViolation('Name is required', 'This value should not be blank.', [], null, 'name', null)]);
        $out  = $this->run422($list, $translator);
        $this->assertSame('Name is required', $out['body']['errors'][0]['message']);

        $this->assertNull($this->run422(new ConstraintViolationList(), $translator));
    }
}
