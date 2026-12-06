<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle;

final class InfobipEvents
{
    /**
     * Dispatched by Controller/ReportController once per delivery report Infobip posts to the notifyUrl of a message.
     * The plugin itself applies it to its send log (EventListener/SmsReportSubscriber, Service/SmsReportProcessor); other listeners may
     * also read it.
     *
     * @var string
     */
    public const SMS_REPORT = 'mautic.infobip.sms_report';

    /**
     * Dispatched (with the SmsReportEvent of the failed message) when a delivery failure is about the account, not the contact:
     * credit, limit, blocked sender, spam. Once per number and error in 6 hours. The plugin also logs it (error level);
     * a listener forwards it where the admin looks (e.g. the n8n alert).
     *
     * @var string
     */
    public const SMS_ACCOUNT_ERROR = 'mautic.infobip.sms_account_error';

    /**
     * Batch event of the "Enviar SMS (Infobip)" campaign action (EventListener/CampaignSubscriber registers it).
     *
     * @var string
     */
    public const ON_CAMPAIGN_TRIGGER_SMS_SEND = 'mautic.infobip.on_campaign_trigger_sms_send';

    private function __construct()
    {
    }
}
