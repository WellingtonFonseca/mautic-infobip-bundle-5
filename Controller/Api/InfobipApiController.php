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
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use MauticPlugin\MauticInfobipBundle\Model\InfobipSmsTemplateModel;
use MauticPlugin\MauticInfobipBundle\Service\InfobipClient;
use MauticPlugin\MauticInfobipBundle\Service\InfobipSmsSender;
use MauticPlugin\MauticInfobipBundle\Service\SendCsvExporter;
use MauticPlugin\MauticInfobipBundle\Service\SendFilters;
use MauticPlugin\MauticInfobipBundle\Service\SendListReader;
use MauticPlugin\MauticInfobipBundle\Service\SmsRecoverService;
use MauticPlugin\MauticInfobipBundle\Service\SmsTemplateText;
use MauticPlugin\MauticInfobipBundle\Service\SmsTemplateUsageFinder;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipEventLogEntry;
use MauticPlugin\MauticInfobipBundle\Service\Log\EventLog;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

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
    public function sendSmsAction(Request $request, EntityManagerInterface $em, LeadModel $leads, InfobipSmsSender $sender, DncModel $dncModel, EventLog $eventLog): JsonResponse
    {
        $json = json_decode($request->getContent() ?: '[]', true);
        $data = array_replace($request->request->all(), is_array($json) ? $json : []);

        foreach (['number', 'contactId', 'templateId'] as $key) {
            if (isset($data[$key]) && (!is_scalar($data[$key]) || is_bool($data[$key]) || !ctype_digit((string) $data[$key]))) {
                return $this->fail($key.': must be a positive integer', 422);
            }
        }

        // Who calls the plugin says what the send is (campaign or segment), so the sends can be told apart later.
        if (!in_array($data['origin'] ?? null, [InfobipSmsSend::ORIGIN_CAMPAIGN, InfobipSmsSend::ORIGIN_SEGMENT], true)) {
            return $this->fail('origin: required, "campaign" or "segment"', 422);
        }

        foreach (['text', 'phone'] as $key) {
            if (isset($data[$key]) && !is_string($data[$key]) && !is_int($data[$key])) {
                return $this->fail($key.': must be a string', 422);
            }
        }

        if (isset($data['dryRun']) && !is_bool($data['dryRun']) && !is_scalar($data['dryRun'])) {
            return $this->fail('dryRun: must be a boolean', 422);
        }
        $source = 'api';

        if (isset($data['source'])) {
            if (!is_string($data['source']) || !in_array($data['source'], ['api', 'n8n'], true)) {
                return $this->fail('source: must be "api" or "n8n" (optional, default "api")', 422);
            }
            $source = $data['source'];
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

        $preview = ['dryRun' => $dry, 'origin' => (string) $data['origin'], 'number' => $number->getId(), 'contactId' => $contact->getId(), 'templateId' => $templateId, 'phone' => ltrim($phone, '+'), 'text' => $text];

        if (DoNotContact::IS_CONTACTABLE !== $dncModel->isContactable($contact, 'sms')) {
            if (!$dry) {
                EventLog::note($eventLog, InfobipEventLogEntry::SOURCE_API, 'refused', $contact->getId(), null, sprintf('contact is do-not-contact (sms), source %s', $source));
            }

            return $this->fail('contactId: the contact is not contactable by SMS (do not contact)', 422);
        }

        if ($dry) {
            return new JsonResponse($preview + ['sent' => false]);
        }

        $answer = $sender->send($number, $contact->getId(), ltrim($phone, '+'), $text, ['source' => $source, 'origin' => (string) $data['origin'], 'templateId' => $templateId]);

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

    private const NUMBER_FIELDS = ['name', 'sender', 'baseUrl', 'optOutKeywords', 'isPublished'];

    /**
     * POST /api/infobip/numbers  {name, baseUrl, sender?, optOutKeywords?, isPublished?, dryRun?}. Needs infobip:numbers:create. Answers 201 {number, dryRun}.
     * The API key is UI-only: an apiKey field is refused (422), the number is created without a key (hasApiKey false) and the key is typed on the Numbers screen.
     */
    public function createNumberAction(Request $request, EntityManagerInterface $em, InfobipNumberModel $model, ValidatorInterface $validator, TranslatorInterface $translator): JsonResponse
    {
        if (!$this->security->isGranted('infobip:numbers:create')) {
            return $this->fail('Access denied', 403);
        }

        $data = $this->body($request);
        $dry  = $this->flag($data['dryRun'] ?? false);
        $new  = new InfobipNumber();

        if (null !== ($error = $this->applyNumberData($new, $data, true)) || null !== ($error = $this->numberViolations($validator, $translator, $new))) {
            return $error;
        }

        if (!$dry) {
            $model->saveEntity($new);
        }

        return new JsonResponse(['dryRun' => $dry, 'number' => $this->numberWriteRow($new)], $dry ? 200 : 201);
    }

    /**
     * PATCH /api/infobip/numbers/{id}  any of {name, sender, baseUrl, optOutKeywords, isPublished, dryRun?}; partial. isPublished alone = publish/unpublish.
     * Needs edit own/other. A new baseUrl (Infobip hosts only) clears the tested permissions AND the API key (hasApiKey false, number unpublished; the key is typed again on the screen). Answers {number, changes: {field: {from, to}}, dryRun}.
     */
    public function updateNumberAction(Request $request, EntityManagerInterface $em, InfobipNumberModel $model, ValidatorInterface $validator, TranslatorInterface $translator, int $id): JsonResponse
    {
        $number = $em->getRepository(InfobipNumber::class)->find($id);

        if (!$number instanceof InfobipNumber || !$this->canViewNumber($number)) {
            return $this->fail('Infobip number not found', 404);
        }

        if (!$this->security->hasEntityAccess('infobip:numbers:editown', 'infobip:numbers:editother', $number->getCreatedBy())) {
            return $this->fail('Access denied', 403);
        }

        $data   = $this->body($request);
        $dry    = $this->flag($data['dryRun'] ?? false);
        $before            = $this->numberValues($number);
        $beforePermissions = $number->getPermissions();
        $beforeKey         = '' !== (string) $number->getApiKey();

        $error = $this->applyNumberData($number, $data, false) ?? $this->numberViolations($validator, $translator, $number);

        if (null !== $error) {
            $em->refresh($number); // never leave the managed number mutated

            return $error;
        }

        $changes = [];

        foreach ($this->numberValues($number) as $field => $value) {
            if ($value !== $before[$field]) {
                $changes[$field] = ['from' => $before[$field], 'to' => $value];
            }
        }

        if ($dry) {
            if (isset($changes['baseUrl'])) {
                // saveEntity clears the tested permissions, the stored key and the published flag when the Base URL changes: show it in the preview
                if ([] !== $number->getPermissions()) {
                    $changes['permissions'] = ['from' => $number->getPermissions(), 'to' => []];
                }

                if ('' !== (string) $number->getApiKey()) {
                    $changes['hasApiKey'] = ['from' => true, 'to' => false];

                    if ($before['isPublished']) {
                        $changes['isPublished'] = ['from' => true, 'to' => false];
                    } else {
                        unset($changes['isPublished']); // cleared by the save: stays unpublished
                    }
                }
            }

            $row = $this->numberWriteRow($number);

            if (isset($changes['baseUrl']) && !isset($changes['isPublished'])) {
                $row['published'] = $before['isPublished']; // the requested flag is dropped when the Base URL change clears the key
            }

            foreach ($changes as $field => $change) {
                if (in_array($field, ['permissions', 'hasApiKey', 'isPublished'], true)) {
                    $row['isPublished' === $field ? 'published' : $field] = $change['to'];
                }
            }

            $em->refresh($number);

            return new JsonResponse(['dryRun' => true, 'changes' => $changes, 'number' => $row]);
        }

        if ([] !== $changes) {
            $model->saveEntity($number);

            // saveEntity may have cleared permissions, key and published flag: answer what was really saved
            $after   = $this->numberValues($number);
            $changes = []; // rebuilt from what was really saved: the pre-save diff may claim a flag the save cleared

            foreach ($after as $field => $value) {
                if ($value !== $before[$field]) {
                    $changes[$field] = ['from' => $before[$field], 'to' => $value];
                }
            }

            $afterKey = '' !== (string) $number->getApiKey();

            if ($beforeKey !== $afterKey) {
                $changes['hasApiKey'] = ['from' => $beforeKey, 'to' => $afterKey];
            }

            if ($beforePermissions !== $number->getPermissions()) {
                $changes['permissions'] = ['from' => $beforePermissions, 'to' => $number->getPermissions()];
            }
        }

        $row = $this->numberWriteRow($number);

        return new JsonResponse(['dryRun' => $dry, 'changes' => $changes, 'number' => $row]);
    }

    /**
     * POST /api/infobip/numbers/{id}/clone  {dryRun?}: an unpublished copy of a number the user can view; needs create. Answers 201 {number}.
     * The copy keeps Base URL and sender but NOT the API key (hasApiKey false): the user must set their own.
     * The copy gets its own webhook token and empty tested permissions.
     */
    public function cloneNumberAction(Request $request, EntityManagerInterface $em, InfobipNumberModel $model, int $id): JsonResponse
    {
        $number = $em->getRepository(InfobipNumber::class)->find($id);

        if (!$number instanceof InfobipNumber || !$this->canViewNumber($number)) {
            return $this->fail('Infobip number not found', 404);
        }

        if (!$this->security->isGranted('infobip:numbers:create')) {
            return $this->fail('Access denied', 403);
        }

        $dry   = $this->flag($this->body($request)['dryRun'] ?? false);
        $clone = clone $number;
        $clone->setIsPublished(false);
        $clone->setPermissions([]);

        if (!$dry) {
            $model->saveEntity($clone);
        }

        return new JsonResponse(['dryRun' => $dry, 'number' => $this->numberWriteRow($clone)], $dry ? 200 : 201);
    }

    /**
     * POST /api/infobip/numbers/{id}/test: "Test connection", as NumberController::testAction. Needs view access; the tested flags are saved only
     * with edit access. Answers {ok, message, passed[], failed[], badges, saved}; the API key is never in it.
     */
    public function testNumberAction(EntityManagerInterface $em, InfobipNumberModel $model, InfobipClient $client, TranslatorInterface $translator, int $id): JsonResponse
    {
        $number = $em->getRepository(InfobipNumber::class)->find($id);

        if (!$number instanceof InfobipNumber || !$this->canViewNumber($number)) {
            return $this->fail('Infobip number not found', 404);
        }

        $result = $client->checkPermissions($number);
        $flags  = $result['flags'] + $number->getPermissions();
        $saved  = false;

        if (null === $result['error'] && $this->security->hasEntityAccess('infobip:numbers:editown', 'infobip:numbers:editother', $number->getCreatedBy())) {
            $number->setPermissions($flags);
            $model->getRepository()->saveEntity($number);
            $saved = true;
        }

        $trans  = static fn (string $key): string => $translator->trans($key);
        $badges = [];

        foreach (InfobipNumber::PERMISSIONS as $name) {
            $badges[$name] = match ($flags[$name] ?? null) {
                true    => 'green',
                false   => 'red',
                default => 'gray',
            };
        }

        return new JsonResponse([
            'ok'      => null === $result['error'] && [] === $result['failed'],
            'message' => null !== $result['error'] ? $trans($result['error']) : null,
            'passed'  => array_map($trans, $result['passed']),
            'failed'  => array_map($trans, $result['failed']),
            'badges'  => null === $result['error'] ? $badges : null,
            'saved'   => $saved,
        ]);
    }

    /**
     * POST /api/infobip/numbers/{id}/send-test {phone}: "Test HSM", as NumberController::sendTestAction. Needs edit access and a published number;
     * 422 on an inactive number, a phone that is not a string (array/bool/float) or an invalid phone. Sent through InfobipSmsSender::send (source 'test'). Answers {ok, message, messageId}.
     */
    public function sendTestNumberAction(Request $request, EntityManagerInterface $em, InfobipSmsSender $sender, TranslatorInterface $translator, int $id): JsonResponse
    {
        $number = $em->getRepository(InfobipNumber::class)->find($id);

        if (!$number instanceof InfobipNumber || !$this->canViewNumber($number)) {
            return $this->fail('Infobip number not found', 404);
        }

        if (!$this->security->hasEntityAccess('infobip:numbers:editown', 'infobip:numbers:editother', $number->getCreatedBy())) {
            return $this->fail('Access denied', 403);
        }

        if (!$number->isPublished()) {
            return $this->fail($translator->trans('mautic.infobip.number.sendtest.inactive'), 422);
        }

        $rawPhone = $this->body($request)['phone'] ?? '';

        if (!is_string($rawPhone) && !is_int($rawPhone)) {
            return $this->fail('phone: must be a string', 422);
        }

        $phone = preg_replace('/[\s().-]+/', '', (string) $rawPhone);

        if (!is_string($phone) || 1 !== preg_match('/^\+?\d{8,15}$/', $phone)) {
            return $this->fail($translator->trans('mautic.infobip.number.sendtest.phone_invalid'), 422);
        }

        $answer = $sender->send($number, null, ltrim($phone, '+'), $translator->trans('mautic.infobip.number.sendtest.message'), ['source' => 'test']);
        $message = $answer['accepted']
            ? $translator->trans('mautic.infobip.number.sendtest.sent', ['%id%' => (string) $answer['messageId']])
            : $translator->trans('mautic.infobip.number.sendtest.failed', ['%error%' => (string) ($answer['code'] ?? $answer['error'])]);

        return new JsonResponse(['ok' => $answer['accepted'], 'message' => $message, 'messageId' => $answer['messageId'] ?? null]);
    }

    /**
     * DELETE /api/infobip/numbers/{id}?dryRun=true: needs delete own/other. 409 {templates, templateCount, sendCount} when templates reference the number
     * (templates = those the user may view); with no template the number is deleted (its sends stay in the log) and the answer has the counts.
     */
    public function deleteNumberAction(Request $request, EntityManagerInterface $em, InfobipNumberModel $model, int $id): JsonResponse
    {
        $number = $em->getRepository(InfobipNumber::class)->find($id);

        if (!$number instanceof InfobipNumber || !$this->canViewNumber($number)) {
            return $this->fail('Infobip number not found', 404);
        }

        if (!$this->security->hasEntityAccess('infobip:numbers:deleteown', 'infobip:numbers:deleteother', $number->getCreatedBy())) {
            return $this->fail('Access denied', 403);
        }

        $dry       = $this->flag($request->query->get('dryRun', $this->body($request)['dryRun'] ?? false));
        $templates = $em->getRepository(InfobipSmsTemplate::class)->findBy(['infobipNumberId' => $id], ['name' => 'ASC']);
        $sendCount = (int) $em->getRepository(InfobipSmsSend::class)->count(['numberId' => $id]);
        $counts    = ['templateCount' => count($templates), 'sendCount' => $sendCount];
        $visible   = array_values(array_map(fn (InfobipSmsTemplate $t): array => $this->templateRow($t), array_filter($templates, fn (InfobipSmsTemplate $t): bool => $this->canViewTemplate($t))));
        $row       = $this->numberRow($number);

        if ([] !== $templates) {
            return new JsonResponse(['errors' => [['code' => 409, 'message' => 'Infobip number is used by SMS templates']], 'dryRun' => $dry, 'wouldDelete' => false, 'templates' => $visible] + $counts, 409);
        }

        if ($dry) {
            return new JsonResponse(['dryRun' => true, 'wouldDelete' => true, 'templates' => [], 'number' => $row] + $counts);
        }

        $model->deleteEntity($number);

        return new JsonResponse(['dryRun' => false, 'deleted' => true, 'templates' => [], 'number' => $row] + $counts);
    }

    /** @return array<string, mixed> */
    private function numberValues(InfobipNumber $number): array
    {
        return ['name' => $number->getName(), 'sender' => $number->getSender(), 'baseUrl' => $number->getBaseUrl(), 'optOutKeywords' => $number->getOptOutKeywords(), 'isPublished' => $number->isPublished()];
    }

    /** The number as the writes answer it: numberRow + baseUrl, optOutKeywords, hasApiKey. Never the key nor the webhook token. */
    private function numberWriteRow(InfobipNumber $number): array
    {
        return $this->numberRow($number) + ['baseUrl' => $number->getBaseUrl(), 'optOutKeywords' => $number->getOptOutKeywords(), 'hasApiKey' => '' !== (string) $number->getApiKey()];
    }

    /** Copies the sent fields onto the number; an apiKey (or plainApiKey) is refused, it is set only on the screen. */
    private function applyNumberData(InfobipNumber $number, array $data, bool $creating): ?JsonResponse
    {
        if (array_key_exists('apiKey', $data) || array_key_exists('plainApiKey', $data)) {
            return $this->fail('apiKey: not accepted by the API; type the key on the Numbers screen', 422);
        }

        if (!$creating && [] === array_intersect(self::NUMBER_FIELDS, array_keys($data))) {
            return $this->fail('Nothing to update: send at least one of '.implode(', ', self::NUMBER_FIELDS), 422);
        }

        foreach (['name', 'sender', 'baseUrl', 'optOutKeywords'] as $key) {
            if (array_key_exists($key, $data) && null !== $data[$key] && !is_string($data[$key])) {
                return $this->fail($key.': must be a string', 422);
            }
        }

        if (array_key_exists('name', $data)) {
            $number->setName(null === $data['name'] ? null : trim($data['name']));
        }

        if (array_key_exists('sender', $data)) {
            $number->setSender($data['sender']);
        } elseif ($creating) {
            $number->setSender(''); // NOT NULL column
        }

        if (array_key_exists('baseUrl', $data)) {
            $number->setBaseUrl($data['baseUrl']);
        }

        if (array_key_exists('optOutKeywords', $data)) {
            $number->setOptOutKeywords($data['optOutKeywords']);
        }

        if (array_key_exists('isPublished', $data)) {
            if (!is_bool($data['isPublished']) && !in_array($data['isPublished'], [0, 1, '0', '1', 'true', 'false'], true)) {
                return $this->fail('isPublished: must be a boolean', 422);
            }

            $number->setIsPublished($this->flag($data['isPublished']));

            if ($number->isPublished() && '' === (string) $number->getApiKey()) {
                return $this->fail('isPublished: a number without an API key cannot be published; type the key on the Numbers screen first', 422);
            }
        } elseif ($creating) {
            $number->setIsPublished(false); // no key through the API: sends would fail 401
        }

        return null;
    }

    /** The form's rules as a 422 answer; the missing key is not an error here (the key is UI-only, a number without key has hasApiKey false). */
    private function numberViolations(ValidatorInterface $validator, TranslatorInterface $translator, InfobipNumber $number): ?JsonResponse
    {
        $errors = [];

        foreach ($validator->validate($number) as $violation) {
            if ('plainApiKey' === $violation->getPropertyPath()) {
                continue;
            }

            $message  = (string) $violation->getMessage();
            $key      = (string) $violation->getMessageTemplate();
            $errors[] = ['code' => 422, 'field' => $violation->getPropertyPath(), 'message' => $message === $key ? $translator->trans($key, $violation->getParameters()) : $message];
        }

        return [] === $errors ? null : new JsonResponse(['errors' => $errors], 422);
    }

    private const TEMPLATE_FIELDS = ['name', 'description', 'infobipNumberId', 'text', 'variablesJson', 'isPublished'];

    /**
     * POST /api/infobip/sms-templates  {name, infobipNumberId, text, description?, variablesJson? (JSON string or object), isPublished?, dryRun?: true|false}
     * Needs infobip:smstemplates:create and view access to the number. Answers 201 {template: templateRow, dryRun}; dryRun writes nothing and answers the would-be row.
     */
    public function createTemplateAction(Request $request, EntityManagerInterface $em, InfobipSmsTemplateModel $model, ValidatorInterface $validator, TranslatorInterface $translator): JsonResponse
    {
        if (!$this->security->isGranted('infobip:smstemplates:create')) {
            return $this->fail('Access denied', 403);
        }

        $data = $this->body($request);
        $dry  = $this->flag($data['dryRun'] ?? false);
        $new  = new InfobipSmsTemplate();

        if (null !== ($error = $this->applyTemplateData($new, $data, $em, true))) {
            return $error;
        }

        if (null !== ($error = $this->violations($validator, $translator, $new))) {
            return $error;
        }

        if (!$dry) {
            $model->saveEntity($new);
        }

        return new JsonResponse(['dryRun' => $dry, 'template' => $this->templateRow($new)], $dry ? 200 : 201);
    }

    /**
     * PATCH /api/infobip/sms-templates/{id}  any of {name, description, infobipNumberId, text, variablesJson, isPublished, dryRun?}; partial. isPublished alone = publish/unpublish.
     * Needs edit own/other. Answers {template, changes: {field: {from, to}}, dryRun}.
     */
    public function updateTemplateAction(Request $request, EntityManagerInterface $em, InfobipSmsTemplateModel $model, ValidatorInterface $validator, TranslatorInterface $translator, int $id): JsonResponse
    {
        $template = $em->getRepository(InfobipSmsTemplate::class)->find($id);

        if (!$template instanceof InfobipSmsTemplate || !$this->canViewTemplate($template)) {
            return $this->fail('SMS template not found', 404);
        }

        if (!$this->security->hasEntityAccess('infobip:smstemplates:editown', 'infobip:smstemplates:editother', $template->getCreatedBy())) {
            return $this->fail('Access denied', 403);
        }

        $data   = $this->body($request);
        $dry    = $this->flag($data['dryRun'] ?? false);
        $before = $this->templateValues($template);

        $error = $this->applyTemplateData($template, $data, $em, false) ?? $this->violations($validator, $translator, $template);

        if (null !== $error) {
            $em->refresh($template); // never leave the managed template mutated

            return $error;
        }

        $changes = [];

        foreach ($this->templateValues($template) as $field => $value) {
            if ($value !== $before[$field]) {
                $changes[$field] = ['from' => $before[$field], 'to' => $value];
            }
        }

        if (!$dry && [] !== $changes) {
            $model->saveEntity($template);
        }

        $row = $this->templateRow($template);

        if ($dry) {
            $em->refresh($template); // dryRun writes nothing: drop the in-memory changes
        }

        return new JsonResponse(['dryRun' => $dry, 'changes' => $changes, 'template' => $row]);
    }

    /**
     * POST /api/infobip/sms-templates/{id}/clone  {dryRun?}: a copy (unpublished) of a template the user can view; needs create. Answers 201 {template}.
     */
    public function cloneTemplateAction(Request $request, EntityManagerInterface $em, InfobipSmsTemplateModel $model, int $id): JsonResponse
    {
        $template = $em->getRepository(InfobipSmsTemplate::class)->find($id);

        if (!$template instanceof InfobipSmsTemplate || !$this->canViewTemplate($template)) {
            return $this->fail('SMS template not found', 404);
        }

        if (!$this->security->isGranted('infobip:smstemplates:create')) {
            return $this->fail('Access denied', 403);
        }

        $dry   = $this->flag($this->body($request)['dryRun'] ?? false);
        $clone = clone $template;
        $clone->setIsPublished(false);

        $number = null === $clone->getInfobipNumberId() ? null : $em->getRepository(InfobipNumber::class)->find($clone->getInfobipNumberId());

        if (!$number instanceof InfobipNumber || !$this->canViewNumber($number)) {
            return $this->fail('infobipNumberId: Infobip number not found', 404);
        }

        if (!$number->isPublished()) {
            return $this->fail('infobipNumberId: Infobip number is not published', 422);
        }

        if (!$dry) {
            $model->saveEntity($clone);
        }

        return new JsonResponse(['dryRun' => $dry, 'template' => $this->templateRow($clone)], $dry ? 200 : 201);
    }

    /**
     * DELETE /api/infobip/sms-templates/{id}?dryRun=true: needs delete own/other. 409 {usages} when a campaign uses it (same as the screen); dryRun answers {usages, wouldDelete}.
     */
    public function deleteTemplateAction(Request $request, EntityManagerInterface $em, InfobipSmsTemplateModel $model, SmsTemplateUsageFinder $usages, int $id): JsonResponse
    {
        $template = $em->getRepository(InfobipSmsTemplate::class)->find($id);

        if (!$template instanceof InfobipSmsTemplate || !$this->canViewTemplate($template)) {
            return $this->fail('SMS template not found', 404);
        }

        if (!$this->security->hasEntityAccess('infobip:smstemplates:deleteown', 'infobip:smstemplates:deleteother', $template->getCreatedBy())) {
            return $this->fail('Access denied', 403);
        }

        $dry   = $this->flag($request->query->get('dryRun', $this->body($request)['dryRun'] ?? false));
        $inUse = $usages->isInUse($id);
        $found = $this->security->isGranted('campaign:campaigns:viewother') ? $usages->findUsages($id) : null;

        if ($inUse) {
            return new JsonResponse(['errors' => [['code' => 409, 'message' => 'SMS template is in use by a campaign']], 'dryRun' => $dry, 'wouldDelete' => false, 'usages' => $found], 409);
        }

        if ($dry) {
            return new JsonResponse(['dryRun' => true, 'wouldDelete' => true, 'usages' => $found, 'template' => $this->templateRow($template)]);
        }

        $row = $this->templateRow($template);
        $model->deleteEntity($template);

        return new JsonResponse(['dryRun' => false, 'deleted' => true, 'template' => $row]);
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $json = json_decode($request->getContent() ?: '[]', true);

        return array_replace($request->request->all(), is_array($json) ? $json : []);
    }

    private function flag(mixed $value): bool
    {
        return is_bool($value) ? $value : in_array(strtolower(trim((string) (is_scalar($value) ? $value : ''))), ['1', 'true', 'yes'], true);
    }

    /** @return array<string, mixed> */
    private function templateValues(InfobipSmsTemplate $template): array
    {
        return ['name' => $template->getName(), 'description' => $template->getDescription(), 'infobipNumberId' => $template->getInfobipNumberId(), 'text' => $template->getText(), 'variablesJson' => $template->getVariablesJson(), 'isPublished' => $template->isPublished()];
    }

    /** Copies the sent fields onto the template; returns an error answer on a wrong type, an unknown/unviewable number or a bad variablesJson. */
    private function applyTemplateData(InfobipSmsTemplate $template, array $data, EntityManagerInterface $em, bool $creating): ?JsonResponse
    {
        if (!$creating && [] === array_intersect(self::TEMPLATE_FIELDS, array_keys($data))) {
            return $this->fail('Nothing to update: send at least one of '.implode(', ', self::TEMPLATE_FIELDS), 422);
        }

        foreach (['name', 'description', 'text'] as $key) {
            if (array_key_exists($key, $data) && null !== $data[$key] && !is_string($data[$key])) {
                return $this->fail($key.': must be a string', 422);
            }
        }

        if (array_key_exists('name', $data)) {
            $template->setName(null === $data['name'] ? null : trim($data['name']));
        }

        if (array_key_exists('description', $data)) {
            $template->setDescription($data['description']);
        }

        if (array_key_exists('text', $data)) {
            $template->setText($data['text']);
        }

        if (array_key_exists('infobipNumberId', $data)) {
            if (!is_scalar($data['infobipNumberId']) || is_bool($data['infobipNumberId']) || !ctype_digit((string) $data['infobipNumberId'])) {
                return $this->fail('infobipNumberId: must be a positive integer', 422);
            }

            $number = $em->getRepository(InfobipNumber::class)->find((int) $data['infobipNumberId']);

            if (!$number instanceof InfobipNumber || !$this->canViewNumber($number)) {
                return $this->fail('infobipNumberId: Infobip number not found', 404);
            }

            // As the form: only published numbers, plus the one already saved.
            if (!$number->isPublished() && $template->getInfobipNumberId() !== $number->getId()) {
                return $this->fail('infobipNumberId: Infobip number is not published', 422);
            }

            $template->setInfobipNumberId($number->getId());
        }

        if (array_key_exists('variablesJson', $data)) {
            $vars = $data['variablesJson'];
            $vars = is_array($vars) ? json_encode($vars) : $vars;

            if (null !== $vars && '' !== $vars) {
                $decoded = is_string($vars) ? json_decode($vars, true) : null;

                if (!is_array($decoded) || count($decoded) !== count(SmsTemplateText::variables($vars))) {
                    return $this->fail('variablesJson: must be a JSON object of variable name => {source, value|field}', 422);
                }
            }

            $template->setVariablesJson('' === $vars ? null : $vars);
        }

        if (array_key_exists('isPublished', $data)) {
            if (!is_bool($data['isPublished']) && !in_array($data['isPublished'], [0, 1, '0', '1', 'true', 'false'], true)) {
                return $this->fail('isPublished: must be a boolean', 422);
            }

            $template->setIsPublished($this->flag($data['isPublished']));
        }

        return null;
    }

    /** The form's validation rules (name, number, text, placeholder rules) as a 422 answer. */
    private function violations(ValidatorInterface $validator, TranslatorInterface $translator, InfobipSmsTemplate $template): ?JsonResponse
    {
        $errors = [];

        foreach ($validator->validate($template) as $violation) {
            // Plugin keys live in the messages domain; the validator only translates the validators domain.
            $message  = (string) $violation->getMessage();
            $key      = (string) $violation->getMessageTemplate();
            $errors[] = ['code' => 422, 'field' => $violation->getPropertyPath(), 'message' => $message === $key ? $translator->trans($key, $violation->getParameters()) : $message];
        }

        return [] === $errors ? null : new JsonResponse(['errors' => $errors], 422);
    }

    /**
     * POST /api/infobip/sms-sends/recover  {maxAgeHours?: 1..48 (default 48), dryRun?: true, afterId?: int (cursor: the nextAfterId of a truncated answer)}
     * Asks Infobip for the status of the sends whose delivery report did not arrive (same as infobip:sms:recover). dryRun (default true):
     * only counts the candidates, Infobip is not called. Needs infobip:sendsrecover:recover. Answers counts only; at most REST_MAX_CALLS Infobip calls per request (truncated/remaining tell to call again with afterId = nextAfterId; skippedSends = sends of numbers whose key cannot read logs, not in remaining).
     */
    public function recoverSendsAction(Request $request, SmsRecoverService $recover): JsonResponse
    {
        if (!$recover->isAllowed()) {
            return $this->fail('Access denied', 403);
        }

        $json = json_decode($request->getContent() ?: '[]', true);
        $data = array_replace($request->request->all(), is_array($json) ? $json : []);
        $raw  = $data['maxAgeHours'] ?? SmsRecoverService::MAX_AGE_HOURS;
        $hours = (is_int($raw) || (is_string($raw) && ctype_digit($raw))) ? (int) $raw : 0;

        if ($hours < 1 || $hours > SmsRecoverService::MAX_AGE_HOURS) {
            return $this->fail('maxAgeHours: must be a whole number from 1 to 48', 422);
        }

        $rawDry = $data['dryRun'] ?? true;

        if (!is_bool($rawDry) && !in_array(strtolower(trim((string) (is_scalar($rawDry) ? $rawDry : 'x'))), ['0', '1', 'true', 'false'], true)) {
            return $this->fail('dryRun: must be a boolean', 422);
        }

        $dry = !in_array(is_bool($rawDry) ? ($rawDry ? '1' : '0') : strtolower(trim((string) $rawDry)), ['0', 'false'], true);

        $rawAfter = $data['afterId'] ?? 0;

        if (!(is_int($rawAfter) && $rawAfter >= 0) && !(is_string($rawAfter) && ctype_digit($rawAfter))) {
            return $this->fail('afterId: must be a whole number, 0 or more', 422);
        }

        return new JsonResponse($recover->recover($hours, $dry, SmsRecoverService::REST_MAX_CALLS, (int) $rawAfter));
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
