<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Security\Permissions;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Security\Permissions\AbstractPermissions;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * The plugin's permission set (Settings > Roles > Infobip): view/create/edit/delete/full on the numbers, the SMS templates and the SMS sends screen (only view is used there), own and other, like core's.
 */
class InfobipPermissions extends AbstractPermissions
{
    public function __construct(CoreParametersHelper $coreParametersHelper)
    {
        parent::__construct($coreParametersHelper->all());

        $this->addExtendedPermissions('numbers');
        $this->addExtendedPermissions('smstemplates');
        $this->addExtendedPermissions('sends');
    }

    public function getName(): string
    {
        return 'infobip';
    }

    public function buildForm(FormBuilderInterface &$builder, array $options, array $data): void
    {
        $this->addExtendedFormFields('infobip', 'numbers', $builder, $data);
        $this->addExtendedFormFields('infobip', 'smstemplates', $builder, $data);
        $this->addExtendedFormFields('infobip', 'sends', $builder, $data);
    }
}
