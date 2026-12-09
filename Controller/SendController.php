<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use MauticPlugin\MauticInfobipBundle\Service\SendCsvExporter;
use MauticPlugin\MauticInfobipBundle\Service\SendFilters;
use MauticPlugin\MauticInfobipBundle\Service\SendListReader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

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

    public function indexAction(Request $request, SendListReader $reader, SendFilters $sendFilters, int $page = 1): Response
    {
        if (!$this->security->isGranted(self::PERMISSIONS, 'MATCH_ONE')) {
            return $this->accessDenied();
        }

        // The pagination helper's limit selector sends ?name=<sessionVar>&limit=N; this is what stores it in the session.
        $this->setListFilters(self::SESSION_VAR);

        $limit = (int) $request->getSession()->get('mautic.'.self::SESSION_VAR.'.limit', self::DEFAULT_LIMIT);
        $limit = $limit > 0 ? $limit : self::DEFAULT_LIMIT;

        $format  = $sendFilters->dateFormat();
        $filters = $sendFilters->fromQuery($request->query->all(), $format);
        $query   = $sendFilters->toQuery($filters, $format);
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
    public function exportAction(Request $request, SendFilters $sendFilters, SendCsvExporter $exporter): Response
    {
        if (!$this->security->isGranted(self::PERMISSIONS, 'MATCH_ONE')) {
            return $this->accessDenied();
        }

        return $exporter->response($sendFilters->fromQuery($request->query->all(), $sendFilters->dateFormat()));
    }
}
