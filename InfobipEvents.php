<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle;

final class InfobipEvents
{
    /**
     * Dispatched by Controller/ReportController once per delivery report Infobip posts to the notifyUrl of a message.
     * The listener is the one who knows what the message was for (the Infobip plugin does not).
     *
     * @var string
     */
    public const SMS_REPORT = 'mautic.infobip.sms_report';

    private function __construct()
    {
    }
}
