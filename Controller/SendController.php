<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use MauticPlugin\MauticInfobipBundle\Service\SendListReader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Infobip > SMS sends: the table of the messages the plugin sent for any caller (campaign action, n8n dispatch, ...), with the delivery status, and the
 * details modal of each. Read-only; routes mautic_infobip.send_index/_details/_export (Config/config.php), views in Resources/views/Send.
 */
class SendController extends CommonController
{
    private const SESSION_VAR   = 'infobip.send';
    private const DEFAULT_LIMIT = 30;
    /** Who sees the screen and its details (the menu in Config/config.php asks for the same). A send has no owner, so only "view other" opens it. */
    private const PERMISSIONS = ['infobip:sends:viewother'];

    /** The date typed in the filter fields, per language (the date picker of the Mautic pattern uses the same format). */
    private const DATE_FORMATS = ['pt_BR' => 'd/m/Y', 'en' => 'm/d/Y', 'en_GB' => 'd/m/Y'];

    public function indexAction(Request $request, SendListReader $reader, CoreParametersHelper $params, TranslatorInterface $translator, int $page = 1): Response
    {
        if (!$this->security->isGranted(self::PERMISSIONS, 'MATCH_ONE')) {
            return $this->accessDenied();
        }

        // The pagination helper's limit selector sends ?name=<sessionVar>&limit=N; this is what stores it in the session.
        $this->setListFilters(self::SESSION_VAR);

        $limit = (int) $request->getSession()->get('mautic.'.self::SESSION_VAR.'.limit', self::DEFAULT_LIMIT);
        $limit = $limit > 0 ? $limit : self::DEFAULT_LIMIT;

        $zone    = new \DateTimeZone((string) ($params->get('default_timezone') ?: 'UTC'));
        $format  = $this->dateFormat($translator->getLocale());
        $filters = $this->filtersOf($request->query->all(), $zone, $format);
        $query   = $this->queryOf($filters, $zone, $format);
        $result  = $reader->search($filters, $page, $limit);

        // A page past the end (rows gone, the filters or the limit changed) goes back to the last one.
        $last = (int) ceil($result['total'] / $limit) ?: 1;
        if ($page > $last) {
            $page   = $last;
            $result = $reader->search($filters, $page, $limit);
        }

        return $this->delegateView([
            'viewParameters' => [
                'items'       => $result['items'],
                'totalItems'  => $result['total'],
                'page'        => max(1, $page),
                'limit'       => $limit,
                'tmpl'        => $request->get('tmpl', 'index'),
                'filters'     => $query,
                'dateFormat'  => $format,
                'hasFilters'  => [] !== $query,
                'queryString' => [] === $query ? '' : '&'.http_build_query($query),
                'options'     => $reader->filterOptions(),
                'statuses'    => SendListReader::STATUSES,
            ],
            'contentTemplate' => '@MauticInfobip/Send/list.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautic_infobip.send_index',
                'mauticContent' => 'infobipsend',
                'route'         => $this->generateUrl('mautic_infobip.send_index', ['page' => max(1, $page)] + $query),
            ],
        ]);
    }

    /** Body of the details modal, opened by data-toggle="ajaxmodal" from the table's options menu. */
    public function detailsAction(SendListReader $reader, int $id): Response
    {
        if (!$this->security->isGranted(self::PERMISSIONS, 'MATCH_ONE')) {
            return $this->accessDenied();
        }

        $send = $reader->find($id);

        if (null === $send) {
            return $this->notFound();
        }

        return $this->delegateView([
            'viewParameters'  => ['send' => $send],
            'contentTemplate' => '@MauticInfobip/Send/details.html.twig',
            'passthroughVars' => ['route' => false],
        ]);
    }

    /**
     * Downloads every send that matches the filters of the screen (no paging) as CSV, with the columns of the table.
     */
    public function exportAction(Request $request, SendListReader $reader, CoreParametersHelper $params, TranslatorInterface $translator): Response
    {
        if (!$this->security->isGranted(self::PERMISSIONS, 'MATCH_ONE')) {
            return $this->accessDenied();
        }

        $zone    = new \DateTimeZone((string) ($params->get('default_timezone') ?: 'UTC'));
        $filters = $this->filtersOf($request->query->all(), $zone, $this->dateFormat($translator->getLocale()));
        $columns = ['date', 'status', 'source', 'number', 'campaign', 'template', 'contact', 'phone', 'error'];

        $response = new StreamedResponse(function () use ($reader, $filters, $columns, $translator): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_map(static fn (string $column): string => $translator->trans('mautic.infobip.send.column.'.$column), $columns), ',', '"', '');

            foreach ($reader->export($filters) as $send) {
                $send['status'] = $translator->trans('mautic.infobip.send.status.'.$send['status']);
                $send['number'] = $send['numberName'];
                $send['campaign'] = $send['campaignName'];
                $send['template'] = $send['templateName'];
                $send['contact'] = $send['contactName'];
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

    private function dateFormat(string $locale): string
    {
        return self::DATE_FORMATS[$locale] ?? self::DATE_FORMATS[explode('_', $locale)[0]] ?? self::DATE_FORMATS['pt_BR'];
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{campaign?: int, template?: int, number?: int, source?: string, status?: string, from?: \DateTimeImmutable, to?: \DateTimeImmutable, search?: string}
     */
    private function filtersOf(array $query, \DateTimeZone $zone, string $format): array
    {
        $filters = [];

        foreach (['campaign', 'template', 'number'] as $key) {
            if ((int) ($query[$key] ?? 0) > 0) {
                $filters[$key] = (int) $query[$key];
            }
        }

        if (is_string($query['source'] ?? null) && '' !== trim($query['source'])) {
            $filters['source'] = mb_substr(trim($query['source']), 0, 64);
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
            $day  = false;

            foreach ([$format, 'Y-m-d'] as $try) {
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
    private function queryOf(array $filters, \DateTimeZone $zone, string $format): array
    {
        $query = [];

        foreach ($filters as $key => $value) {
            $query[$key] = $value instanceof \DateTimeImmutable ? $value->setTimezone($zone)->format($format) : $value;
        }

        return $query;
    }
}
