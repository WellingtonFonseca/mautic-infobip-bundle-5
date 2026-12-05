<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\CoreBundle\Entity\FormEntity;
use MauticPlugin\MauticInfobipBundle\Entity\Validation\TemplateVariables;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Mapping\ClassMetadata;

/**
 * A reusable SMS message of the "Enviar SMS (Infobip)" campaign action: the text with its {{1}}, {{2}}... placeholders, the source of
 * each one ('variablesJson': {"1": {"source": "field", "field": "firstname"}, "2": {"source": "static", "value": "x"}}) and the
 * Infobip number (the "Router") it is sent from. Own table, so the plugin works alone.
 *
 * The table is created by MauticInfobipBundle::onPluginUpdate() for installs that already had the plugin.
 */
class InfobipSmsTemplate extends FormEntity
{
    public const TABLE_NAME = 'infobip_sms_templates';

    private ?int $id = null;

    private ?string $name = null;

    private ?string $description = null;

    // Id of an InfobipNumber (the "Router" of the form). A plain integer: the number may be unpublished or deleted later, and the send checks it.
    private ?int $infobipNumberId = null;

    private ?string $text = null;

    private ?string $variablesJson = null;

    /**
     * FormEntity::__clone() does not reset this class's own $id: left alone, Save of a clone would not insert a new row.
     */
    public function __clone()
    {
        $this->id = null;

        parent::__clone();
    }

    /**
     * @param ORM\ClassMetadata<InfobipSmsTemplate> $metadata
     */
    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable(self::TABLE_NAME)
            ->setCustomRepositoryClass(InfobipSmsTemplateRepository::class);

        $builder->addIdColumns(); // id, name, description (+ FormEntity's columns)

        $builder->createField('infobipNumberId', 'integer')
            ->columnName('infobip_number_id')
            ->nullable()
            ->build();

        $builder->addField('text', 'text');
        $builder->addNamedField('variablesJson', 'text', 'variables_json', true);
    }

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraint('name', new Assert\NotBlank(['message' => 'mautic.core.name.required']));
        $metadata->addPropertyConstraint('infobipNumberId', new Assert\NotBlank(['message' => 'mautic.infobip.smstemplate.error.number_required']));
        $metadata->addPropertyConstraint('text', new Assert\NotBlank(['message' => 'mautic.core.value.required']));
        $metadata->addConstraint(new Assert\Callback([TemplateVariables::class, 'validate']));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): self
    {
        $this->isChanged('name', $name);
        $this->name = $name;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->isChanged('description', $description);
        $this->description = $description;

        return $this;
    }

    public function getInfobipNumberId(): ?int
    {
        return $this->infobipNumberId;
    }

    public function setInfobipNumberId(?int $infobipNumberId): self
    {
        $this->isChanged('infobipNumberId', $infobipNumberId);
        $this->infobipNumberId = $infobipNumberId;

        return $this;
    }

    public function getText(): ?string
    {
        return $this->text;
    }

    public function setText(?string $text): self
    {
        $this->isChanged('text', $text);
        $this->text = $text;

        return $this;
    }

    public function getVariablesJson(): ?string
    {
        return $this->variablesJson;
    }

    public function setVariablesJson(?string $variablesJson): self
    {
        $this->isChanged('variablesJson', $variablesJson);
        $this->variablesJson = $variablesJson;

        return $this;
    }
}
