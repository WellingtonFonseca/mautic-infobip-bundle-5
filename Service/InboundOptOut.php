<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Service;

use Doctrine\DBAL\Connection;
use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Model\DoNotContact;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipEventLogEntry;
use MauticPlugin\MauticInfobipBundle\Service\Log\EventLog;

/**
 * An SMS reply forwarded by Infobip: when the whole text is one of the opt-out words of the number, the contacts with
 * that mobile get Do Not Contact on the sms channel (LGPD). Any other text does nothing.
 */
class InboundOptOut
{
    public function __construct(
        private readonly Connection $connection,
        private readonly DoNotContact $doNotContact,
        private readonly ?EventLog $eventLog = null,
    ) {
    }

    /** Uppercase, accents removed, trimmed, inner spaces squeezed: "  Sáir " -> "SAIR". */
    public static function normalize(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        $ascii = \Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC')?->transliterate($text);

        return mb_strtoupper(false === $ascii || null === $ascii ? $text : $ascii);
    }

    /** Returns the matched word (normalized) when the reply is exactly one of the number's opt-out words, else null. */
    public function matchWord(InfobipNumber $number, string $text): ?string
    {
        $text = self::normalize($text);

        if ('' === $text) {
            return null;
        }

        foreach (preg_split('/[,;\n]+/', $number->getOptOutKeywords()) ?: [] as $word) {
            if ($text === self::normalize($word)) {
                return $text;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $result one item of the webhook's `results`
     *
     * @return int how many contacts were marked
     */
    public function handle(InfobipNumber $number, array $result): int
    {
        $text = (string) ($result['text'] ?? $result['cleanText'] ?? '');
        $word = $this->matchWord($number, $text);

        // The reply text is stored (Wellington 2026-12-18: to map the opt-out words); EventLog masks phones, e-mails and URLs inside it.
        EventLog::note($this->eventLog, InfobipEventLogEntry::SOURCE_INBOUND, null === $word ? 'reply received, not an opt-out word' : 'reply received, opt-out word', null, isset($result['messageId']) ? (string) $result['messageId'] : null, sprintf('number #%d, reply: %s', (int) $number->getId(), mb_substr($text, 0, 500)));

        if (null === $word) {
            return 0;
        }

        $marked = 0;

        foreach ($this->contactIds((string) ($result['from'] ?? '')) as $id) {
            if (false !== $this->doNotContact->addDncForContact($id, 'sms', DNC::UNSUBSCRIBED, 'SMS reply: '.$word)) {
                ++$marked;
                EventLog::note($this->eventLog, InfobipEventLogEntry::SOURCE_INBOUND, 'contact marked do-not-contact', $id, null, sprintf("opt-out word '%s': contact #%d marked do-not-contact (sms)", $word, $id));
            }
        }

        return $marked;
    }

    /**
     * Infobip sends 55DDDNNNNNNNNN without "+"; the contact may hold +55, spaces, dashes or no country code.
     *
     * @return int[]
     */
    private function contactIds(string $from): array
    {
        $digits = preg_replace('/\D+/', '', $from) ?? '';

        if (strlen($digits) < 8) {
            return [];
        }

        $candidates = [$digits];

        if (str_starts_with($digits, '55') && strlen($digits) > 10) {
            $candidates[] = substr($digits, 2);
        }

        $column = 'mobile';

        foreach (['+', ' ', '-', '(', ')', '.'] as $char) {
            $column = "REPLACE($column, '$char', '')";
        }

        $ids = $this->connection->fetchFirstColumn(
            'SELECT id FROM '.MAUTIC_TABLE_PREFIX.'leads WHERE '.$column.' IN (?)',
            [$candidates],
            [Connection::PARAM_STR_ARRAY],
        );

        return array_map('intval', $ids);
    }
}
