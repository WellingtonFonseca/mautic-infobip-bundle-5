<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Entity\Validation;

use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplate;
use MauticPlugin\MauticInfobipBundle\Service\SmsTemplateText;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The placeholder rules of an SMS template's text: numbers only, no {{0}}, no gap, at most 50, every one with a source.
 */
final class TemplateVariables
{
    public static function validate(InfobipSmsTemplate $template, ExecutionContextInterface $context): void
    {
        $text = (string) $template->getText();

        if ([] !== SmsTemplateText::nonNumeric($text)) {
            $context->buildViolation('mautic.infobip.smstemplate.error.numeric_variables')->atPath('text')->addViolation();

            return;
        }

        $numbers = array_map('intval', SmsTemplateText::placeholders($text));

        if ([] === $numbers) {
            return;
        }

        if (in_array(0, $numbers, true)) {
            $context->buildViolation('mautic.infobip.smstemplate.error.variables_zero')->atPath('text')->addViolation();

            return;
        }

        if (max($numbers) > SmsTemplateText::MAX_VARIABLES) {
            $context->buildViolation('mautic.infobip.smstemplate.error.variables_limit')
                ->setParameter('%max%', (string) SmsTemplateText::MAX_VARIABLES)
                ->atPath('text')
                ->addViolation();

            return;
        }

        $distinct = array_unique($numbers);
        sort($distinct);

        foreach ($distinct as $position => $number) {
            if ($number !== $position + 1) {
                $context->buildViolation('mautic.infobip.smstemplate.error.variables_gap')
                    ->setParameter('%missing%', (string) ($position + 1))
                    ->setParameter('%highest%', (string) max($distinct))
                    ->atPath('text')
                    ->addViolation();

                return;
            }
        }

        $variables = SmsTemplateText::variables($template->getVariablesJson());

        foreach ($distinct as $number) {
            if (SmsTemplateText::isUnmapped((string) $number, $variables)) {
                $context->buildViolation('mautic.infobip.smstemplate.error.unmapped_variables')->atPath('text')->addViolation();

                return;
            }
        }
    }
}
