<?php

declare(strict_types=1);

use MauticPlugin\MauticInfobipBundle\Integration\MauticInfobipIntegration;

return [
    'name'         => 'Infobip',
    'description'  => 'Infobip for Mautic: SMS through the Infobip API.',
    'version'      => '0.40.0',
    'author'       => 'Wellington Fonseca',
    'routes'       => [
        'main' => [
            'mautic_infobip.number_index' => [
                'path'       => '/infobip/numbers/{page}',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\NumberController::indexAction',
            ],
            'mautic_infobip.number_action' => [
                'path'       => '/infobip/numbers/{objectAction}/{objectId}',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\NumberController::executeAction',
            ],
            'mautic_infobip.smstemplate_index' => [
                'path'       => '/infobip/sms-templates/{page}',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\SmsTemplateController::indexAction',
            ],
            'mautic_infobip.smstemplate_action' => [
                'path'       => '/infobip/sms-templates/{objectAction}/{objectId}',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\SmsTemplateController::executeAction',
            ],
            'mautic_infobip.send_index' => [
                'path'         => '/infobip/sms-sends/{page}',
                'controller'   => 'MauticPlugin\\MauticInfobipBundle\\Controller\\SendController::indexAction',
                'defaults'     => ['page' => 1],
                'requirements' => ['page' => '\\d+'],
            ],
            'mautic_infobip.send_export' => [
                'path'       => '/infobip/sms-sends/export',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\SendController::exportAction',
            ],
            'mautic_infobip.send_details' => [
                'path'         => '/infobip/sms-sends/details/{id}',
                'controller'   => 'MauticPlugin\\MauticInfobipBundle\\Controller\\SendController::detailsAction',
                'requirements' => ['id' => '\\d+'],
            ],
            // The Log tab of the plugin settings: CSV / Excel of the step-by-step log (Controller/EventLogController).
            'mautic_infobip_eventlog_download' => [
                'path'       => '/infobip/log/download',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\EventLogController::downloadAction',
            ],
        ],
        // REST API (/api/infobip/*): Controller/Api/InfobipApiController, same permissions as the screens.
        'api' => [
            'mautic_infobip.api_sends' => [
                'path'       => '/infobip/sms-sends',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::sendsAction',
                'methods'    => ['GET'],
            ],
            'mautic_infobip.api_send_filter_options' => [
                'path'       => '/infobip/sms-sends/filter-options',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::sendFilterOptionsAction',
                'methods'    => ['GET'],
            ],
            'mautic_infobip.api_sends_export' => [
                'path'       => '/infobip/sms-sends/export',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::sendsExportAction',
                'methods'    => ['GET'],
            ],
            'mautic_infobip.api_sends_recover' => [
                'path'       => '/infobip/sms-sends/recover',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::recoverSendsAction',
                'methods'    => ['POST'],
            ],
            'mautic_infobip.api_send' => [
                'path'       => '/infobip/sms-sends/{id}',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::sendAction',
                'methods'    => ['GET'],
            ],
            'mautic_infobip.api_contact_sends' => [
                'path'       => '/infobip/contacts/{contactId}/sms-sends',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::contactSendsAction',
                'methods'    => ['GET'],
                'requirements' => ['contactId' => '\\d+'],
            ],
            'mautic_infobip.api_send_sms' => [
                'path'       => '/infobip/sms-sends',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::sendSmsAction',
                'methods'    => ['POST'],
            ],
            'mautic_infobip.api_numbers' => [
                'path'       => '/infobip/numbers',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::numbersAction',
                'methods'    => ['GET'],
            ],
            'mautic_infobip.api_number' => [
                'path'       => '/infobip/numbers/{id}',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::numberAction',
                'methods'    => ['GET'],
                'requirements' => ['id' => '\\d+'],
            ],
            'mautic_infobip.api_template' => [
                'path'       => '/infobip/sms-templates/{id}',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::templateAction',
                'methods'    => ['GET'],
                'requirements' => ['id' => '\\d+'],
            ],
            'mautic_infobip.api_template_create' => [
                'path'       => '/infobip/sms-templates',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::createTemplateAction',
                'methods'    => ['POST'],
            ],
            'mautic_infobip.api_template_update' => [
                'path'         => '/infobip/sms-templates/{id}',
                'controller'   => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::updateTemplateAction',
                'methods'      => ['PATCH'],
                'requirements' => ['id' => '\\d+'],
            ],
            'mautic_infobip.api_template_clone' => [
                'path'         => '/infobip/sms-templates/{id}/clone',
                'controller'   => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::cloneTemplateAction',
                'methods'      => ['POST'],
                'requirements' => ['id' => '\\d+'],
            ],
            'mautic_infobip.api_template_delete' => [
                'path'         => '/infobip/sms-templates/{id}',
                'controller'   => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::deleteTemplateAction',
                'methods'      => ['DELETE'],
                'requirements' => ['id' => '\\d+'],
            ],
            'mautic_infobip.api_number_create' => [
                'path'         => '/infobip/numbers',
                'controller'   => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::createNumberAction',
                'methods'      => ['POST'],
            ],
            'mautic_infobip.api_number_update' => [
                'path'         => '/infobip/numbers/{id}',
                'controller'   => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::updateNumberAction',
                'methods'      => ['PATCH'],
                'requirements' => ['id' => '\\d+'],
            ],
            'mautic_infobip.api_number_clone' => [
                'path'         => '/infobip/numbers/{id}/clone',
                'controller'   => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::cloneNumberAction',
                'methods'      => ['POST'],
                'requirements' => ['id' => '\\d+'],
            ],
            'mautic_infobip.api_number_test' => [
                'path'         => '/infobip/numbers/{id}/test',
                'controller'   => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::testNumberAction',
                'methods'      => ['POST'],
                'requirements' => ['id' => '\\d+'],
            ],
            'mautic_infobip.api_number_send_test' => [
                'path'         => '/infobip/numbers/{id}/send-test',
                'controller'   => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::sendTestNumberAction',
                'methods'      => ['POST'],
                'requirements' => ['id' => '\\d+'],
            ],
            'mautic_infobip.api_number_delete' => [
                'path'         => '/infobip/numbers/{id}',
                'controller'   => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::deleteNumberAction',
                'methods'      => ['DELETE'],
                'requirements' => ['id' => '\\d+'],
            ],
            'mautic_infobip.api_templates' => [
                'path'       => '/infobip/sms-templates',
                'controller' => 'MauticPlugin\\MauticInfobipBundle\\Controller\\Api\\InfobipApiController::templatesAction',
                'methods'    => ['GET'],
            ],
        ],
        // Infobip posts the delivery report of each message here; the secret token of the number is the login.
        'public' => [
            'mautic_infobip.sms_report' => [
                'path'         => '/infobip/report/{numberId}/{token}',
                'controller'   => 'MauticPlugin\\MauticInfobipBundle\\Controller\\ReportController::reportAction',
                'methods'      => ['POST'],
                'requirements' => ['numberId' => '\\d+'],
            ],
            // Infobip forwards the SMS replies of the contacts here; same token, answers 403 on a wrong one.
            'mautic_infobip.sms_inbound' => [
                'path'         => '/infobip/inbound/{numberId}/{token}',
                'controller'   => 'MauticPlugin\\MauticInfobipBundle\\Controller\\InboundController::inboundAction',
                'methods'      => ['POST'],
                'requirements' => ['numberId' => '\\d+'],
            ],
        ],
    ],
    'menu'         => [
        'main' => [
            'mautic.infobip.menu.root' => [
                'id'        => 'mautic_infobip_root',
                'iconClass' => 'infobip-logo-icon',
                // The submenu's permission: core drops a submenu whose parent is hidden and shows it at the top of the menu
                'access'    => ['infobip:numbers:viewown', 'infobip:numbers:viewother', 'infobip:smstemplates:viewown', 'infobip:smstemplates:viewother', 'infobip:sends:viewother'],
                'priority'  => 34,
            ],
            'mautic.infobip.number.menu.index' => [
                'route'    => 'mautic_infobip.number_index',
                'access'   => ['infobip:numbers:viewown', 'infobip:numbers:viewother'],
                'parent'   => 'mautic.infobip.menu.root',
                'priority' => 10,
            ],
            'mautic.infobip.smstemplate.menu.index' => [
                'route'    => 'mautic_infobip.smstemplate_index',
                'access'   => ['infobip:smstemplates:viewown', 'infobip:smstemplates:viewother'],
                'parent'   => 'mautic.infobip.menu.root',
                'priority' => 5,
            ],
            'mautic.infobip.send.menu.index' => [
                'route'    => 'mautic_infobip.send_index',
                'access'   => ['infobip:sends:viewother'],
                'parent'   => 'mautic.infobip.menu.root',
                'priority' => 1,
            ],
        ],
    ],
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
