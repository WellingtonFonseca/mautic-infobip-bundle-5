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
use MauticPlugin\MauticInfobipBundle\Service\SendListReader;
use MauticPlugin\MauticInfobipBundle\Service\SmsTemplateText;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * REST API of the plugin, /api/infobip/* (routes 'api' in Config/config.php). Same permissions as the screens: sends = infobip:sends:viewother,
 * numbers and templates = view own/other, sending = edit access to the number (as the "Test HSM" of the Numbers screen) plus view of the contact.
 * Answers JSON; the API key of a number is never in an answer.
 */
class InfobipApiController extends CommonController
{
    private const MAX_LIMIT = 100;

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

    /** GET /api/infobip/numbers: the numbers the user may see (no API key). */
    public function numbersAction(EntityManagerInterface $em): JsonResponse
    {
        $items = [];

        foreach ($em->getRepository(InfobipNumber::class)->findBy([], ['name' => 'ASC']) as $number) {
            if ($this->security->hasEntityAccess('infobip:numbers:viewown', 'infobip:numbers:viewother', $number->getCreatedBy())) {
                $items[] = ['id' => $number->getId(), 'name' => $number->getName(), 'sender' => $number->getSender(), 'published' => $number->isPublished(), 'permissions' => $number->getPermissions()];
            }
        }

        return new JsonResponse(['total' => count($items), 'numbers' => $items]);
    }

    /** GET /api/infobip/sms-templates: the templates the user may see. */
    public function templatesAction(EntityManagerInterface $em): JsonResponse
    {
        $items = [];

        foreach ($em->getRepository(InfobipSmsTemplate::class)->findBy([], ['name' => 'ASC']) as $template) {
            if ($this->security->hasEntityAccess('infobip:smstemplates:viewown', 'infobip:smstemplates:viewother', $template->getCreatedBy())) {
                $items[] = ['id' => $template->getId(), 'name' => $template->getName(), 'description' => $template->getDescription(), 'numberId' => $template->getInfobipNumberId(), 'text' => $template->getText(), 'published' => $template->isPublished()];
            }
        }

        return new JsonResponse(['total' => count($items), 'templates' => $items]);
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
