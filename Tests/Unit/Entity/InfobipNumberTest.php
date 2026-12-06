<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Entity;

use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Violation\ConstraintViolationBuilderInterface;

#[Group('area:plugin-settings')]
#[Group('risk:DADOS')]
class InfobipNumberTest extends TestCase
{
    #[DataProvider('baseUrls')]
    public function testBaseUrlIsNormalised(string $typed, string $stored): void
    {
        $this->assertSame($stored, (new InfobipNumber())->setBaseUrl($typed)->getBaseUrl());
    }

    /** @return iterable<string, array{string, string}> */
    public static function baseUrls(): iterable
    {
        yield 'bare host gets https' => ['xyz.api.infobip.com', 'https://xyz.api.infobip.com'];
        yield 'trailing slash dropped' => ['https://xyz.api.infobip.com/', 'https://xyz.api.infobip.com'];
        yield 'spaces trimmed' => ['  https://a.b  ', 'https://a.b'];
        yield 'http kept (rejected later by validation)' => ['http://a.b', 'http://a.b'];
    }

    /** @return list<string> the violation messages */
    private function violations(InfobipNumber $number): array
    {
        $messages = [];
        $context  = $this->createMock(ExecutionContextInterface::class);
        $context->method('buildViolation')->willReturnCallback(function (string $msg) use (&$messages) {
            $messages[] = $msg;
            $builder    = $this->createMock(ConstraintViolationBuilderInterface::class);
            $builder->method('atPath')->willReturnSelf();

            return $builder;
        });
        $number->validate($context);

        return $messages;
    }

    public function testValidNewNumberWithKeyHasNoViolation(): void
    {
        $n = (new InfobipNumber())->setBaseUrl('https://xyz.api.infobip.com')->setPlainApiKey('k');
        $this->assertSame([], $this->violations($n));
    }

    #[DataProvider('badUrls')]
    public function testBaseUrlMustBeHttpsHostWithoutCredentials(string $url): void
    {
        $n = (new InfobipNumber())->setBaseUrl($url)->setPlainApiKey('k');
        $this->assertContains('mautic.infobip.number.error.base_url_invalid', $this->violations($n));
    }

    /** @return iterable<string, array{string}> */
    public static function badUrls(): iterable
    {
        yield 'http' => ['http://xyz.api.infobip.com'];
        yield 'ftp' => ['ftp://xyz.api.infobip.com'];
        yield 'user:pass in url' => ['https://user:pw@xyz.api.infobip.com'];
    }

    public function testNewNumberWithoutAnyKeyIsRejected(): void
    {
        $n = (new InfobipNumber())->setBaseUrl('https://xyz.api.infobip.com');
        $this->assertContains('mautic.infobip.number.error.api_key_required', $this->violations($n));
    }

    public function testNewNumberWithStoredKeyIsAccepted(): void
    {
        $n = (new InfobipNumber())->setBaseUrl('https://xyz.api.infobip.com')->setApiKey('enc');
        $this->assertSame([], $this->violations($n));
    }

    public function testSenderIsOptionalAndNullIsStoredAsEmptyString(): void
    {
        $n = (new InfobipNumber())->setBaseUrl('https://xyz.api.infobip.com')->setApiKey('enc')->setSender(null);

        $this->assertSame('', $n->getSender());
        $this->assertSame([], $this->violations($n));
    }
}
