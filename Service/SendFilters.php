<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Service;

use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The filters of the SMS sends list (campaign, template, number, source, status, search, from, to) read from a query string. One parser for the
 * screen (Controller/SendController), the REST API (Controller/Api/InfobipApiController) and the MCP tools. Dates are in the system time zone;
 * the log dates are UTC.
 */
class SendFilters
{
    /** The date typed in the filter fields, per language (the date picker of the Mautic pattern uses the same format). */
    private const DATE_FORMATS = ['pt_BR' => 'd/m/Y', 'en' => 'm/d/Y', 'en_GB' => 'd/m/Y'];

    public function __construct(
        private readonly CoreParametersHelper $params,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function zone(): \DateTimeZone
    {
        return new \DateTimeZone((string) ($this->params->get('default_timezone') ?: 'UTC'));
    }

    /** The screen's date format for the current language. */
    public function dateFormat(): string
    {
        $locale = $this->translator->getLocale();

        return self::DATE_FORMATS[$locale] ?? self::DATE_FORMATS[explode('_', $locale)[0]] ?? self::DATE_FORMATS['pt_BR'];
    }

    /**
     * @param array<string, mixed> $query
     * @param string|null          $format date format typed by the user (the screen's); null = Y-m-d only (REST, MCP)
     *
     * @return array{campaign?: int, template?: int, number?: int, source?: string, origin?: string, status?: string, from?: \DateTimeImmutable, to?: \DateTimeImmutable, search?: string}
     */
    public function fromQuery(array $query, ?string $format = null): array
    {
        $filters = [];
        $zone    = $this->zone();

        foreach (['campaign', 'template', 'number'] as $key) {
            if (is_scalar($query[$key] ?? null) && (int) $query[$key] > 0) {
                $filters[$key] = (int) $query[$key];
            }
        }

        if (is_string($query['source'] ?? null) && '' !== trim($query['source'])) {
            $filters['source'] = mb_substr(trim($query['source']), 0, 64);
        }

        if (is_string($query['origin'] ?? null) && in_array($query['origin'], InfobipSmsSend::ORIGINS, true)) {
            $filters['origin'] = $query['origin'];
        }

        if (is_string($query['status'] ?? null) && in_array($query['status'], SendListReader::STATUSES, true)) {
            $filters['status'] = $query['status'];
        }

        if (is_string($query['search'] ?? null) && '' !== trim($query['search'])) {
            $filters['search'] = trim($query['search']);
        }

        // Typed in the date picker (the language's format; Y-m-d is still accepted), in the system time zone; the log dates are UTC.
        foreach (['from' => '00:00:00', 'to' => '23:59:59'] as $key => $time) {
            $text = is_string($query[$key] ?? null) ? trim($query[$key]) : '';

            foreach (array_unique([$format ?? 'Y-m-d', 'Y-m-d']) as $try) {
                $day = '' === $text ? false : \DateTimeImmutable::createFromFormat('!'.$try, $text, $zone);

                if (false !== $day && $day->format($try) === $text) {
                    $filters[$key] = $day->modify($time)->setTimezone(new \DateTimeZone('UTC'));

                    break;
                }
            }
        }

        return $filters;
    }

    /**
     * The filters as query-string parameters (the pagination links keep them).
     *
     * @param array<string, mixed> $filters
     *
     * @return array<string, int|string>
     */
    public function toQuery(array $filters, string $format): array
    {
        $zone  = $this->zone();
        $query = [];

        foreach ($filters as $key => $value) {
            $query[$key] = $value instanceof \DateTimeImmutable ? $value->setTimezone($zone)->format($format) : $value;
        }

        return $query;
    }
}
