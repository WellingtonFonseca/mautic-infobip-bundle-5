<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\EventListener;

use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipEventLogEntry;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplate;
use MauticPlugin\MauticInfobipBundle\InfobipEvents;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use MauticPlugin\MauticInfobipBundle\Model\InfobipSmsTemplateModel;
use MauticPlugin\MauticInfobipBundle\Service\InfobipSmsSender;
use MauticPlugin\MauticInfobipBundle\Service\Log\EventLog;
use MauticPlugin\MauticInfobipBundle\Service\SmsTemplateText;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Runs the "Enviar SMS (Infobip)" campaign action for a batch of contacts.
 *
 * Status of the step: 'test' and 'paused' send nothing, they leave on each log what would have gone out (and pass the step);
 * 'production' sends through InfobipSmsSender (the plugin's send log) from the number of the template. A contact on Do Not Contact (sms) passes
 * with the reason, as core does (a failed step would be retried); a contact with no phone, a refused message or a template or
 * number that is gone fails that contact only.
 *
 * The template is read on every run, so an edit reaches every campaign that uses it. The send log row holds the campaign log id; the
 * delivery report (ReportController) updates the row and is written back on the log (SmsReportProcessor).
 */
class SmsSendSubscriber implements EventSubscriberInterface
{
    /** callbackData of the messages sent before the send log existed (ibsms:<campaign log id>): their reports are still read. */
    public const CALLBACK_PREFIX = 'ibsms:';

    public function __construct(
        private readonly InfobipSmsTemplateModel $templateModel,
        private readonly InfobipNumberModel $numberModel,
        private readonly InfobipSmsSender $sender,
        private readonly DncModel $dncModel,
        private readonly TranslatorInterface $translator,
        private readonly ?EventLog $eventLog = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            InfobipEvents::ON_CAMPAIGN_TRIGGER_SMS_SEND => ['onSmsSend', 0],
        ];
    }

    public function onSmsSend(PendingEvent $event): void
    {
        if (!$event->checkContext(CampaignSubscriber::EVENT_TYPE)) {
            return;
        }

        $config   = $event->getEvent()->getProperties();
        $status   = (string) ($config['status'] ?? 'test');
        $template = $this->templateModel->getEntity((int) ($config['smsTemplate'] ?? 0));

        // Checked before the status branch on purpose: a deleted template is a configuration error worth surfacing in 'test' too.
        if (!$template instanceof InfobipSmsTemplate || null === $template->getId()) {
            $event->failAll($this->translator->trans('mautic.infobip.campaign.sms.error.template_not_found', ['%id%' => (int) ($config['smsTemplate'] ?? 0)]));
            EventLog::note($this->eventLog, InfobipEventLogEntry::SOURCE_CAMPAIGN, 'step failed', null, null, sprintf('SMS template #%d not found', (int) ($config['smsTemplate'] ?? 0)), true);

            return;
        }

        $variables = SmsTemplateText::variables($template->getVariablesJson());
        $number    = null !== $template->getInfobipNumberId() ? $this->numberModel->getEntity($template->getInfobipNumberId()) : null;

        /** @var Lead $contact */
        foreach ($event->getContacts() as $logId => $contact) {
            $log     = $event->getPending()->get($logId);
            $phone   = (string) preg_replace('/\D+/', '', (string) $contact->getPhone());
            $text    = SmsTemplateText::fill((string) $template->getText(), $this->resolve($variables, $contact));
            $summary = ['status' => $status, 'template' => $template->getId(), 'number' => $template->getInfobipNumberId(), 'to' => $phone, 'text' => $text];

            $context = ['source' => InfobipSmsSend::SOURCE_INFOBIP, 'origin' => InfobipSmsSend::ORIGIN_CAMPAIGN, 'campaignLogId' => $log->getId(), 'templateId' => $template->getId()];

            if ('test' === $status || 'paused' === $status) {
                $notSent = $this->sender->recordNotSent($number, $contact->getId(), $phone, $text, $context);
                EventLog::note($this->eventLog, InfobipEventLogEntry::SOURCE_CAMPAIGN, 'not sent', $contact->getId(), null, 'step in '.$status, false, null, $notSent->getId());
                $log->appendToMetadata(['infobip' => $summary + ['sent' => false]]);
                $event->pass($log);

                continue;
            }

            if (DoNotContact::IS_CONTACTABLE !== $this->dncModel->isContactable($contact, 'sms')) {
                $event->passWithError($log, $this->translator->trans('mautic.infobip.campaign.sms.error.dnc'));
                EventLog::note($this->eventLog, InfobipEventLogEntry::SOURCE_CAMPAIGN, 'skipped', $contact->getId(), null, 'contact is do-not-contact (sms)');

                continue;
            }

            if ('' === $phone) {
                $event->fail($log, $this->translator->trans('mautic.infobip.campaign.sms.error.no_phone'));
                EventLog::note($this->eventLog, InfobipEventLogEntry::SOURCE_CAMPAIGN, 'step failed', $contact->getId(), null, 'contact has no phone', true);

                continue;
            }

            if (null === $number || null === $number->getId() || !$number->isPublished()) {
                $event->fail($log, $this->translator->trans('mautic.infobip.campaign.sms.error.number_unavailable'));
                EventLog::note($this->eventLog, InfobipEventLogEntry::SOURCE_CAMPAIGN, 'step failed', $contact->getId(), null, 'number unavailable (missing, unpublished or deleted)', true);

                continue;
            }

            if ('' === trim($text)) {
                $event->fail($log, $this->translator->trans('mautic.infobip.campaign.sms.error.empty_text'));
                EventLog::note($this->eventLog, InfobipEventLogEntry::SOURCE_CAMPAIGN, 'step failed', $contact->getId(), null, 'SMS text is empty', true);

                continue;
            }

            $answer = $this->sender->send($number, $contact->getId(), $phone, $text, $context);
            $log->appendToMetadata(['infobip' => $summary + ['sent' => $answer['accepted'], 'messageId' => $answer['messageId'], 'error' => $answer['error']]]);

            if ($answer['accepted']) {
                $event->pass($log);
            } else {
                $event->fail($log, (string) $answer['error']);
            }

            EventLog::note($this->eventLog, InfobipEventLogEntry::SOURCE_CAMPAIGN, $answer['accepted'] ? 'step passed' : 'step failed', $contact->getId(), $answer['messageId'], $answer['accepted'] ? null : (string) $answer['error'], !$answer['accepted'], null, $answer['sendId'] ?? null);
        }
    }

    /**
     * The value of every variable for one contact: a typed text ("static") or the value of a contact field ("field").
     *
     * @param array<string, array<string, mixed>> $variables
     *
     * @return array<string, string>
     */
    private function resolve(array $variables, Lead $contact): array
    {
        $values = [];

        foreach ($variables as $name => $entry) {
            $values[(string) $name] = 'field' === ($entry['source'] ?? 'static')
                ? (string) $contact->getFieldValue((string) ($entry['field'] ?? ''))
                : (string) ($entry['value'] ?? '');
        }

        return $values;
    }
}
