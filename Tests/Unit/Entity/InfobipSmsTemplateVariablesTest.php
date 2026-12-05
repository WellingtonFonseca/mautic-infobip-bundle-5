<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Entity;

use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplate;
use MauticPlugin\MauticInfobipBundle\Entity\Validation\TemplateVariables;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Violation\ConstraintViolationBuilderInterface;

#[Group('area:plugin-settings')]
#[Group('risk:DADOS')]
class InfobipSmsTemplateVariablesTest extends TestCase
{
    /**
     * @return list<string> the translation keys of the violations raised
     */
    private function violations(string $text, ?array $vars = null): array
    {
        $template = (new InfobipSmsTemplate())->setText($text);
        if (null !== $vars) {
            $template->setVariablesJson((string) json_encode($vars));
        }

        $keys    = [];
        $builder = $this->createMock(ConstraintViolationBuilderInterface::class);
        $builder->method('setParameter')->willReturnSelf();
        $builder->method('atPath')->willReturnSelf();
        $context = $this->createMock(ExecutionContextInterface::class);
        $context->method('buildViolation')->willReturnCallback(function (string $key) use (&$keys, $builder) {
            $keys[] = $key;

            return $builder;
        });

        TemplateVariables::validate($template, $context);

        return $keys;
    }

    public static function invalid(): array
    {
        return [
            'non numeric'  => ['Oi {{name}}', null, 'numeric_variables'],
            'zero'         => ['Oi {{0}}', null, 'variables_zero'],
            'over limit'   => ['Oi {{51}}', null, 'variables_limit'],
            'gap'          => ['Oi {{1}} {{3}}', ['1' => ['source' => 'static', 'value' => 'a'], '3' => ['source' => 'static', 'value' => 'b']], 'variables_gap'],
            'unmapped'     => ['Oi {{1}} {{2}}', ['1' => ['source' => 'static', 'value' => 'a']], 'unmapped_variables'],
        ];
    }

    #[DataProvider('invalid')]
    public function testInvalidTextIsRejected(string $text, ?array $vars, string $error): void
    {
        $this->assertSame(['mautic.infobip.smstemplate.error.'.$error], $this->violations($text, $vars));
    }

    public function testValidTextPasses(): void
    {
        $this->assertSame([], $this->violations('Oi {{1}}, {{2}}', ['1' => ['source' => 'field', 'field' => 'firstname'], '2' => ['source' => 'static', 'value' => 'x']]));
        $this->assertSame([], $this->violations('sem variaveis'));
    }
}
