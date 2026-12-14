<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Service;

use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The SMS sends that match the filters as a CSV download (no paging), with the columns of the table. Shared by the screen and the REST API.
 */
class SendCsvExporter
{
    private const COLUMNS = ['date', 'status', 'source', 'origin', 'number', 'campaign', 'template', 'contact', 'phone', 'error'];

    public function __construct(
        private readonly SendListReader $reader,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @param array<string, mixed> $filters from SendFilters::fromQuery()
     */
    public function response(array $filters): StreamedResponse
    {
        $reader     = $this->reader;
        $translator = $this->translator;
        $columns    = self::COLUMNS;

        $response = new StreamedResponse(static function () use ($reader, $filters, $columns, $translator): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_map(static fn (string $column): string => $translator->trans('mautic.infobip.send.column.'.$column), $columns), ',', '"', '');

            foreach ($reader->export($filters) as $send) {
                $send['status']   = $translator->trans('mautic.infobip.send.status.'.$send['status']);
                $send['origin']   = $send['originLabel'];
                $send['number']   = $send['numberName'];
                $send['campaign'] = $send['campaignName'];
                $send['template'] = $send['templateName'];
                $send['contact']  = $send['contactName'];
                fputcsv($out, array_map(static fn (string $column): string => self::csvCell((string) $send[$column]), $columns), ',', '"', '');
            }

            fclose($out);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="infobip-sends-'.gmdate('Ymd-His').'.csv"');

        return $response;
    }

    /** A cell that starts like a formula would run in a spreadsheet; the apostrophe keeps it text. */
    private static function csvCell(string $value): string
    {
        return '' !== $value && str_contains("=+-@\t\r", $value[0]) ? "'".$value : $value;
    }
}
