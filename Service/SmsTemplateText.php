<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Service;

/**
 * The {{1}}, {{2}}... placeholders of an SMS template: what the text holds, what is wrong with it, and the text filled in.
 * Positional numbers only, with no gap, from 1 to MAX_VARIABLES.
 */
final class SmsTemplateText
{
    public const MAX_VARIABLES = 50;

    private const PLACEHOLDER_PATTERN = '/\{\{\s*([^{}]*?)\s*\}\}/';

    /**
     * @return list<string> the content of every {{...}} of the text, once each
     */
    public static function placeholders(string $text): array
    {
        preg_match_all(self::PLACEHOLDER_PATTERN, $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @return list<string> the placeholders that are not a plain number
     */
    public static function nonNumeric(string $text): array
    {
        return array_values(array_filter(self::placeholders($text), static fn (string $name): bool => 1 !== preg_match('/^\d+$/', $name)));
    }

    /**
     * @param array<string, string> $values
     */
    public static function fill(string $text, array $values): string
    {
        return (string) preg_replace_callback(
            self::PLACEHOLDER_PATTERN,
            static fn (array $matches): string => $values[$matches[1]] ?? $matches[0],
            $text
        );
    }

    /**
     * The sources the template saved, as {"1": {source, field|value}}; anything unreadable is an empty map.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function variables(?string $json): array
    {
        $data = json_decode((string) $json, true);

        return is_array($data) ? array_filter($data, 'is_array') : [];
    }

    /**
     * Whether a placeholder has no filled-in source ("static" with no value, or "field" with no field).
     *
     * @param array<string, array<string, mixed>> $variables
     */
    public static function isUnmapped(string $name, array $variables): bool
    {
        $entry = $variables[$name] ?? null;

        if (!is_array($entry)) {
            return true;
        }

        return 'field' === ($entry['source'] ?? 'static')
            ? '' === trim((string) ($entry['field'] ?? ''))
            : '' === trim((string) ($entry['value'] ?? ''));
    }
}
