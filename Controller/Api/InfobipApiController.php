<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Controller\CommonController;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplate;
use MauticPlugin\MauticInfobipBundle\Service\InfobipSmsSender;
use MauticPlugin\MauticInfobipBundle\Service\SendCsvExporter;
use MauticPlugin\MauticInfobipBundle\Service\SendFilters;
use MauticPlugin\MauticInfobipBundle\Service\SendListReader;
use MauticPlugin\MauticInfobipBundle\Service\SmsTemplateText;
use MauticPlugin\MauticInfobipBundle\Service\SmsTemplateUsageFinder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * REST API of the plugin, /api/infobip/* (routes 'api' in Config/config.php). Same permissions as the screens: sends = infobip:sends:viewother,
 * numbers and templates = view own/other, sending = edit access to the number (as the "Test HSM" of the Numbers screen) plus view of the contact.
 * Answers JSON (the CSV export aside); the API key of a number is never in an answer.
 */
class InfobipApiController extends CommonController
{
    private const MAX_LIMIT = 100;
    /** Stands for the secret token of the report/inbound URLs of a number in the answers. */
    private const MASK = '********';

    /** GET /api/infobip/sms-sends/{id}: by the plugin's send id (digits) or by the provider message id. */
    public function sendAction(SendListReader $reader, string $id): JsonResponse
    {
        if (!$this->security->isGranted('infobip:sends:viewother')) {
            return $this->fail('Access denied', 403);
        }

        $send = $reader->findByMessageId($id);
        $send ??= ctype_digit($id) ? $reader->find((int) $id) : null;

        return null === $send ? $this->fail('SMS send not found', 404) : new JsonResponse(['send' => $send]);
    }

    /** GET /api/infobip/contacts/{contactId}/sms-sends?start=0&limit=30 */
    public function contactSendsAction(Request $request, SendListReader $reader, LeadModel $leads, int $contactId): JsonResponse
    {
        if (!$this->security->isGranted('infobip:sends:viewother')) {
            return $this->fail('Access denied', 403);
        }

        $contact = $this->contact($leads, $contactId);

        if (!$contact instanceof Lead) {
            return $contact;
        }

        $limit  = min(self::MAX_LIMIT, max(1, $request->query->getInt('limit', 30)));
        $start  = max(0, $request->query->getInt('start', 0));
        $result = $reader->search(['contact' => $contactId], 1, $limit, $start);

        return new JsonResponse(['total' => $result['total'], 'start' => $start, 'limit' => $limit, 'sends' => $result['items']]);
    }

    /**
     * POST /api/infobip/sms-sends  {number: <number id>, contactId, templateId | text, phone?: override, dryRun?: true}
     * dryRun (default true): answers what would go out and sends nothing, records nothing. Only dryRun=false sends.
     */
    public function sendSmsAction(Request $request, EntityManagerInterface $em, LeadModel $leads, InfobipSmsSender $sender, DncModel $dncModel): JsonResponse
    {
        $json = json_decode($request->getContent() ?: '[]', true);
        $data = array_replace($request->request->all(), is_array($json) ? $json : []);

        foreach (['number', 'contactId', 'templateId'] as $key) {
            if (isset($data[$key]) && (!is_scalar($data[$key]) || is_bool($data[$key]) || !ctype_digit((string) $data[$key]))) {
                return $this->fail($key.': must be a positive integer', 422);
            }
        }

        foreach (['text', 'phone'] as $key) {
            if (isset($data[$key]) && !is_string($data[$key]) && !is_int($data[$key])) {
                return $this->fail($key.': must be a string', 422);
            }
        }

        if (isset($data['dryRun']) && !is_bool($data['dryRun']) && !is_scalar($data['dryRun'])) {
            return $this->fail('dryRun: must be a boolean', 422);
        }
        $dry  = !in_array(strtolower(trim((string) (is_bool($data['dryRun'] ?? null) ? ($data['dryRun'] ? '1' : '0') : ($data['dryRun'] ?? '')))), ['0', 'false'], true);

        $number = $em->getRepository(InfobipNumber::class)->find((int) ($data['number'] ?? 0));

        if (!$number instanceof InfobipNumber) {
            return $this->fail('number: Infobip number not found', 404);
        }

        if (!$this->security->hasEntityAccess('infobip:numbers:editown', 'infobip:numbers:editother', $number->getCreatedBy())) {
            return $this->fail('Access denied', 403);
        }

        if (!$number->isPublished()) {
            return $this->fail('number: Infobip number is not published', 422);
        }

        $contact = $this->contact($leads, (int) ($data['contactId'] ?? 0));

        if (!$contact instanceof Lead) {
            return $contact;
        }

        $templateId = isset($data['templateId']) ? (int) $data['templateId'] : null;
        $text       = trim((string) ($data['text'] ?? ''));

        if (null !== $templateId) {
            $template = $em->getRepository(InfobipSmsTemplate::class)->find($templateId);

            if (!$template instanceof InfobipSmsTemplate) {
                return $this->fail('templateId: SMS template not found', 404);
            }

            if (!$this->security->hasEntityAccess('infobip:smstemplates:viewown', 'infobip:smstemplates:viewother', $template->getCreatedBy())) {
                return $this->fail('Access denied', 403);
            }

            if (!$template->isPublished()) {
                return $this->fail('templateId: SMS template is not published', 422);
            }

            if ($template->getInfobipNumberId() !== $number->getId()) {
                return $this->fail('templateId: the template belongs to another number', 422);
            }

            $text = $this->fill($template, $contact);
        }

        if ('' === $text) {
            return $this->fail('templateId or text is required', 422);
        }

        $phone = preg_replace('/[\s().-]+/', '', (string) ($data['phone'] ?? ($contact->getFieldValue('mobile') ?: $contact->getFieldValue('phone') ?: '')));

        if (!is_string($phone) || 1 !== preg_match('/^\+?\d{8,15}$/', $phone)) {
            return $this->fail('phone: the contact has no valid phone (8-15 digits)', 422);
        }

        $preview = ['dryRun' => $dry, 'number' => $number->getId(), 'contactId' => $contact->getId(), 'templateId' => $templateId, 'phone' => ltrim($phone, '+'), 'text' => $text];

        if (DoNotContact::IS_CONTACTABLE !== $dncModel->isContactable($contact, 'sms')) {
            return $this->fail('contactId: the contact is not contactable by SMS (do not contact)', 422);
        }

        if ($dry) {
            return new JsonResponse($preview + ['sent' => false]);
        }

        $answer = $sender->send($number, $contact->getId(), ltrim($phone, '+'), $text, ['source' => 'api', 'templateId' => $templateId]);

        return new JsonResponse($preview + [
            'sent'      => $answer['accepted'],
            'sendId'    => $answer['sendId'],
            'messageId' => $answer['messageId'],
            'error'     => $answer['accepted'] ? null : ($answer['code'] ?? $answer['error']),
        ], $answer['accepted'] ? 201 : 502);
    }

    /** GET /api/infobip/numbers/{id}: one number; the API key and the webhook token never come out (hasApiKey, masked URLs). */
    public function numberAction(EntityManagerInterface $em, RouterInterface $router, int $id): JsonResponse
    {
        $number = $em->getRepository(InfobipNumber::class)->find($id);

        if (!$number instanceof InfobipNumber || !$this->canViewNumber($number)) {
            return $this->fail('Infobip number not found', 404);
        }

        $token = '' !== (string) $number->getReportToken();
        $mask  = static fn (string $route): ?string => $token ? str_replace(rawurlencode(self::MASK), self::MASK, $router->generate($route, ['numberId' => $number->getId(), 'token' => self::MASK], UrlGeneratorInterface::ABSOLUTE_URL)) : null;

        return new JsonResponse(['number' => $this->numberRow($number) + [
            'baseUrl'          => $number->getBaseUrl(),
            'hasApiKey'        => '' !== (string) $number->getApiKey(),
            'optOutKeywords'   => $number->getOptOutKeywords(),
            'reportUrl'        => $mask('mautic_infobip.sms_report'),
            'inboundUrl'       => $mask('mautic_infobip.sms_inbound'),
            'canEdit'          => $this->security->hasEntityAccess('infobip:numbers:editown', 'infobip:numbers:editother', $number->getCreatedBy()),
            'canDelete'        => $this->security->hasEntityAccess('infobip:numbers:deleteown', 'infobip:numbers:deleteother', $number->getCreatedBy()),
            'canView'          => true,
        ]]);
    }

    /** GET /api/infobip/numbers?search=&published=0|1&orderBy=name|id|sender|published&orderByDir=asc|desc&page=1&limit=30 (max 100): the numbers the user may see (no API key). */
    public function numbersAction(EntityManagerInterface $em, ?Request $request = null): JsonResponse
    {
        $all     = null === $request;
        $request ??= new Request();
        $rows    = [];

        foreach ($em->getRepository(InfobipNumber::class)->findBy([], ['name' => 'ASC']) as $number) {
            if ($this->canViewNumber($number)) {
                $rows[] = $this->numberRow($number);
            }
        }

        $rows = $this->narrow($request, $rows, ['name', 'sender'], ['id', 'name', 'sender', 'published'], $all);

        return new JsonResponse(['total' => $rows['total'], 'page' => $rows['page'], 'limit' => $rows['limit'], 'numbers' => $rows['items']]);
    }

    /** GET /api/infobip/sms-templates/{id}: one template with its variables, the number's name and the campaigns that use it (campaignUsages is null, not [], when the user lacks campaign view permission). */
    public function templateAction(EntityManagerInterface $em, SmsTemplateUsageFinder $usages, int $id): JsonResponse
    {
        $template = $em->getRepository(InfobipSmsTemplate::class)->find($id);

        if (!$template instanceof InfobipSmsTemplate || !$this->canViewTemplate($template)) {
            return $this->fail('SMS template not found', 404);
        }

        $number = null !== $template->getInfobipNumberId() ? $em->getRepository(InfobipNumber::class)->find($template->getInfobipNumberId()) : null;

        return new JsonResponse(['template' => $this->templateRow($template) + [
            'numberName'     => $number instanceof InfobipNumber && $this->canViewNumber($number) ? $number->getName() : null,
            'variables'      => SmsTemplateText::variables($template->getVariablesJson()),
            'placeholders'   => SmsTemplateText::placeholders((string) $template->getText()),
            'campaignUsages' => $this->security->isGranted('campaign:campaigns:viewother') ? $usages->findUsages($id) : null,
            'canEdit'        => $this->security->hasEntityAccess('infobip:smstemplates:editown', 'infobip:smstemplates:editother', $template->getCreatedBy()),
            'canDelete'      => $this->security->hasEntityAccess('infobip:smstemplates:deleteown', 'infobip:smstemplates:deleteother', $template->getCreatedBy()),
        ]]);
    }

    /** GET /api/infobip/sms-templates?search=&numberId=&published=0|1&orderBy=name|id|numberId|published&orderByDir=asc|desc&page=1&limit=30 (max 100). */
    public function templatesAction(EntityManagerInterface $em, ?Request $request = null): JsonResponse
    {
        $all      = null === $request;
        $request ??= new Request();
        $numberId = $request->query->getInt('numberId', 0);
        $rows     = [];

        foreach ($em->getRepository(InfobipSmsTemplate::class)->findBy([], ['name' => 'ASC']) as $template) {
            if ($this->canViewTemplate($template) && ($numberId <= 0 || $template->getInfobipNumberId() === $numberId)) {
                $rows[] = $this->templateRow($template);
            }
        }

        $rows = $this->narrow($request, $rows, ['name', 'description', 'text'], ['id', 'name', 'numberId', 'published'], $all);

        return new JsonResponse(['total' => $rows['total'], 'page' => $rows['page'], 'limit' => $rows['limit'], 'templates' => $rows['items']]);
    }

    /** GET /api/infobip/sms-sends?campaign=&template=&number=&source=&status=&search=&from=Y-m-d&to=Y-m-d&page=1&limit=30 (max 100). */
    public function sendsAction(Request $request, SendListReader $reader, SendFilters $sendFilters): JsonResponse
    {
        if (!$this->security->isGranted('infobip:sends:viewother')) {
            return $this->fail('Access denied', 403);
        }

        $limit  = min(self::MAX_LIMIT, max(1, $request->query->getInt('limit', 30)));
        $page   = max(1, $request->query->getInt('page', 1));
        $result = $reader->search($sendFilters->fromQuery($request->query->all()), $page, $limit);

        return new JsonResponse(['total' => $result['total'], 'page' => $page, 'limit' => $limit, 'sends' => $result['items']]);
    }

    /** GET /api/infobip/sms-sends/filter-options: what the filters of the list accept (numbers and templates the user may see). */
    public function sendFilterOptionsAction(SendListReader $reader, EntityManagerInterface $em): JsonResponse
    {
        if (!$this->security->isGranted('infobip:sends:viewother')) {
            return $this->fail('Access denied', 403);
        }

        $options   = $reader->filterOptions();
        $listOf    = static fn (array $names): array => array_map(static fn (int|string $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($names), array_values($names));
        $numbers   = [];
        $templates = [];

        foreach ($em->getRepository(InfobipNumber::class)->findAll() as $number) {
            if ($this->canViewNumber($number)) {
                $numbers[(int) $number->getId()] = (string) $number->getName();
            }
        }

        foreach ($em->getRepository(InfobipSmsTemplate::class)->findAll() as $template) {
            if ($this->canViewTemplate($template)) {
                $templates[(int) $template->getId()] = (string) $template->getName();
            }
        }

        asort($numbers, SORT_NATURAL | SORT_FLAG_CASE);
        asort($templates, SORT_NATURAL | SORT_FLAG_CASE);

        return new JsonResponse([
            'campaigns' => $listOf($options['campaigns']),
            'templates' => $listOf($templates),
            'numbers'   => $listOf($numbers),
            'sources'   => array_map(static fn (int|string $id, string $name): array => ['id' => (string) $id, 'name' => $name], array_keys($options['sources']), array_values($options['sources'])),
            'statuses'  => SendListReader::STATUSES,
        ]);
    }

    /** GET /api/infobip/sms-sends/export: CSV of every send that matches the same filters as the list (no paging). */
    public function sendsExportAction(Request $request, SendFilters $sendFilters, SendCsvExporter $exporter): Response
    {
        if (!$this->security->isGranted('infobip:sends:viewother')) {
            return $this->fail('Access denied', 403);
        }

        return $exporter->response($sendFilters->fromQuery($request->query->all()));
    }

    private function canViewNumber(InfobipNumber $number): bool
    {
        return $this->security->hasEntityAccess('infobip:numbers:viewown', 'infobip:numbers:viewother', $number->getCreatedBy());
    }

    private function canViewTemplate(InfobipSmsTemplate $template): bool
    {
        return $this->security->hasEntityAccess('infobip:smstemplates:viewown', 'infobip:smstemplates:viewother', $template->getCreatedBy());
    }

    /** @return array<string, mixed> */
    private function numberRow(InfobipNumber $number): array
    {
        return ['id' => $number->getId(), 'name' => $number->getName(), 'sender' => $number->getSender(), 'published' => $number->isPublished(), 'permissions' => $number->getPermissions()];
    }

    /** @return array<string, mixed> */
    private function templateRow(InfobipSmsTemplate $template): array
    {
        return ['id' => $template->getId(), 'name' => $template->getName(), 'description' => $template->getDescription(), 'numberId' => $template->getInfobipNumberId(), 'text' => $template->getText(), 'published' => $template->isPublished()];
    }

    /**
     * Search (case-insensitive, in $searchIn), published=0|1, orderBy (whitelist $orderIn) + orderByDir, then the page.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string>               $searchIn
     * @param list<string>               $orderIn
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, limit: int}
     */
    private function narrow(Request $request, array $rows, array $searchIn, array $orderIn, bool $all = false): array
    {
        $search = mb_strtolower(trim((string) $request->query->get('search', '')));
        $flag   = $request->query->get('published');

        if ('' !== $search) {
            $rows = array_filter($rows, static function (array $row) use ($search, $searchIn): bool {
                foreach ($searchIn as $key) {
                    if (str_contains(mb_strtolower((string) ($row[$key] ?? '')), $search)) {
                        return true;
                    }
                }

                return false;
            });
        }

        if (in_array($flag, ['0', '1', 0, 1], true)) {
            $rows = array_filter($rows, static fn (array $row): bool => (bool) $row['published'] === (1 === (int) $flag));
        }

        $order = (string) $request->query->get('orderBy', 'name');
        $order = in_array($order, $orderIn, true) ? $order : 'name';
        $sign  = 'desc' === strtolower((string) $request->query->get('orderByDir', 'asc')) ? -1 : 1;
        $rows  = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => $sign * (is_string($a[$order]) || is_string($b[$order]) ? strnatcasecmp((string) $a[$order], (string) $b[$order]) : ($a[$order] <=> $b[$order])));

        if ($all) {
            // No HTTP request (MCP tool call): every visible row, one page.
            return ['items' => $rows, 'total' => count($rows), 'page' => 1, 'limit' => max(1, count($rows))];
        }

        $limit = min(self::MAX_LIMIT, max(1, $request->query->getInt('limit', 30)));
        $page  = max(1, $request->query->getInt('page', 1));

        return ['items' => array_slice($rows, ($page - 1) * $limit, $limit), 'total' => count($rows), 'page' => $page, 'limit' => $limit];
    }

    /** The contact when it exists and the user may view it; else the error answer. */
    private function contact(LeadModel $leads, int $id): Lead|JsonResponse
    {
        $lead = $id > 0 ? $leads->getEntity($id) : null;

        if (!$lead instanceof Lead || null === $lead->getId()) {
            return $this->fail('contactId: contact not found', 404);
        }

        return $this->security->hasEntityAccess('lead:leads:viewown', 'lead:leads:viewother', $lead->getPermissionUser()) ? $lead : $this->fail('Access denied', 403);
    }

    private function fill(InfobipSmsTemplate $template, Lead $contact): string
    {
        $text      = (string) $template->getText();
        $variables = SmsTemplateText::variables($template->getVariablesJson());
        $values    = [];

        foreach (SmsTemplateText::placeholders($text) as $name) {
            $entry = $variables[$name] ?? null;

            if (is_array($entry)) {
                $values[$name] = (string) ('field' === ($entry['source'] ?? '') ? $contact->getFieldValue((string) ($entry['field'] ?? '')) : ($entry['value'] ?? ''));
            }
        }

        return SmsTemplateText::fill($text, $values);
    }

    private function fail(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['errors' => [['code' => $status, 'message' => $message]]], $status);
    }
}
