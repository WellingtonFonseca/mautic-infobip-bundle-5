<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\EventListener;

use Mautic\CampaignBundle\CampaignEvents;
use Mautic\CampaignBundle\Event\CampaignBuilderEvent;
use MauticPlugin\MauticInfobipBundle\Form\Type\SmsSendActionType;
use MauticPlugin\MauticInfobipBundle\InfobipEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Registers the "Enviar SMS (Infobip)" action in the campaign builder; the send itself is SmsSendSubscriber.
 */
class CampaignSubscriber implements EventSubscriberInterface
{
    public const EVENT_TYPE = 'infobip.sms.send';

    public static function getSubscribedEvents(): array
    {
        return [
            CampaignEvents::CAMPAIGN_ON_BUILD => ['onCampaignBuild', 0],
        ];
    }

    public function onCampaignBuild(CampaignBuilderEvent $event): void
    {
        $event->addAction(
            self::EVENT_TYPE,
            [
                'label'          => 'mautic.infobip.campaign.sms.send',
                'description'    => 'mautic.infobip.campaign.sms.send_descr',
                'batchEventName' => InfobipEvents::ON_CAMPAIGN_TRIGGER_SMS_SEND,
                'formType'       => SmsSendActionType::class,
            ]
        );
    }
}
