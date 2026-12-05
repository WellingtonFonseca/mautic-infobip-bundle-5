<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Model;

use Mautic\CoreBundle\Model\FormModel;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplate;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplateRepository;
use MauticPlugin\MauticInfobipBundle\Form\Type\InfobipSmsTemplateType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

/**
 * Backs Controller/SmsTemplateController.php (looked up as 'infobip.smstemplate', see the alias in Config/services.php) and the
 * dispatch-time template lookup of the "Enviar SMS (Infobip)" campaign action.
 *
 * @extends FormModel<InfobipSmsTemplate>
 */
class InfobipSmsTemplateModel extends FormModel
{
    public function getRepository(): InfobipSmsTemplateRepository
    {
        return $this->em->getRepository(InfobipSmsTemplate::class);
    }

    public function getPermissionBase(): string
    {
        return 'infobip:smstemplates';
    }

    public function createForm($entity, $formFactory, $action = null, $options = []): FormInterface
    {
        if (!$entity instanceof InfobipSmsTemplate) {
            throw new MethodNotAllowedHttpException(['InfobipSmsTemplate']);
        }

        if (!empty($action)) {
            $options['action'] = $action;
        }

        return $formFactory->create(InfobipSmsTemplateType::class, $entity, $options);
    }

    public function getEntity($id = null): ?InfobipSmsTemplate
    {
        if (null === $id) {
            return new InfobipSmsTemplate();
        }

        return parent::getEntity($id);
    }
}
