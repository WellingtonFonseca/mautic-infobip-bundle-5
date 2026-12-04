<?php

declare(strict_types=1);

use MauticPlugin\MauticInfobipBundle\Integration\MauticInfobipIntegration;

return [
    'name'         => 'Infobip',
    'description'  => 'Infobip for Mautic: SMS through the Infobip API.',
    'version'      => '0.2.1',
    'author'       => 'Wellington Fonseca',
    'services'     => [
        'integrations' => [
            'mautic.integration.mauticinfobip' => [
                'class'     => MauticInfobipIntegration::class,
                'arguments' => [
                    'event_dispatcher',
                    'mautic.helper.cache_storage',
                    'doctrine.orm.entity_manager',
                    'session',
                    'request_stack',
                    'router',
                    'translator',
                    'monolog.logger.mautic',
                    'mautic.helper.encryption',
                    'mautic.lead.model.lead',
                    'mautic.lead.model.company',
                    'mautic.helper.paths',
                    'mautic.core.model.notification',
                    'mautic.lead.model.field',
                    'mautic.plugin.model.integration_entity',
                    'mautic.lead.model.dnc',
                ],
            ],
        ],
    ],
];
