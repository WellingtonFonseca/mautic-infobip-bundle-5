<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\CoreBundle\Entity\FormEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Mapping\ClassMetadata;

/**
 * One Infobip account ("number"): its sender, its own Base URL and its own API key (`Authorization: App <key>`).
 * Nothing of an account lives in the plugin's global config; every account is a row here.
 *
 * The key is stored encrypted (InfobipNumberModel::saveEntity() does it with mautic.helper.encryption). The form
 * only ever sees $plainApiKey, which is not a column: blank means "keep the saved key".
 *
 * The table is created by MauticInfobipBundle::onPluginUpdate() for installs that already had the plugin.
 */
class InfobipNumber extends FormEntity
{
    public const TABLE_NAME = 'infobip_numbers';

    private ?int $id = null;

    private ?string $name = null;

    private ?string $sender = null;

    private ?string $baseUrl = null;

    private ?string $apiKey = null;

    private ?string $plainApiKey = null;

    /** What the key can do, as the last "Test connection" saw it: {send, reports, logs, balance => bool}. Empty = never tested. */
    private ?string $permissions = null;

    /** Secret in the URL Infobip posts the delivery reports of this number to (the route has no login); 32 hex chars. */
    private ?string $reportToken = null;

    /** Words (comma list) that, as the whole text of a reply, unsubscribe the contact; null = the default list. */
    private ?string $optOutKeywords = null;

    public const DEFAULT_OPT_OUT_KEYWORDS = 'SAIR, PARAR, STOP, CANCELAR, DESCADASTRAR';

    /** The abilities the test checks; the senders of messages read them before calling Infobip. */
    public const PERMISSIONS = ['send', 'reports', 'logs', 'balance'];

    /**
     * FormEntity::__clone() does not reset this class's own $id (see N8nDispatch's SmsTemplate).
     */
    public function __clone()
    {
        $this->id          = null;
        $this->apiKey      = null; // the key belongs to the source's owner: the user of the copy must type their own
        $this->plainApiKey = null;
        $this->reportToken = null; // each number has its own secret webhook URL: a copy must not share it

        parent::__clone();
    }

    /**
     * @param ORM\ClassMetadata<InfobipNumber> $metadata
     */
    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable(self::TABLE_NAME)
            ->setCustomRepositoryClass(InfobipNumberRepository::class);

        $builder->addIdColumns('name', false); // id and name (+ FormEntity's columns)
        $builder->addNamedField('sender', 'string', 'sender');
        $builder->addNamedField('baseUrl', 'string', 'base_url');
        $builder->addNamedField('apiKey', 'text', 'api_key', true);
        $builder->addNamedField('permissions', 'text', 'permissions', true);
        $builder->addNamedField('reportToken', 'string', 'report_token', true);
        $builder->addNamedField('optOutKeywords', 'text', 'opt_out_keywords', true);
    }

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraint('name', new Assert\NotBlank(['message' => 'mautic.core.name.required']));
        $metadata->addPropertyConstraint('baseUrl', new Assert\NotBlank(['message' => 'mautic.infobip.number.error.base_url_required']));
        $metadata->addConstraint(new Assert\Callback('validate'));
    }

    public function validate(ExecutionContextInterface $context): void
    {
        $parts = null !== $this->baseUrl ? parse_url($this->baseUrl) : false;

        // The Infobip-host rule applies only to a new or changed Base URL: a legacy row must still be editable (and unpublishable).
        $hostRule = null === $this->id || array_key_exists('baseUrl', $this->getChanges());

        if ('' !== (string) $this->baseUrl && (!is_array($parts) || 'https' !== ($parts['scheme'] ?? '') || '' === ($parts['host'] ?? '') || isset($parts['user']) || isset($parts['pass']) || ($hostRule && !self::isInfobipHost($parts['host'] ?? '')))) {
            $context->buildViolation('mautic.infobip.number.error.base_url_invalid')->atPath('baseUrl')->addViolation();
        }

        if (null === $this->id && '' === (string) $this->plainApiKey && '' === (string) $this->apiKey) {
            $context->buildViolation('mautic.infobip.number.error.api_key_required')->atPath('plainApiKey')->addViolation();
        }

        // A published number needs its key (a Base URL change clears it: unpublish first or type the key again).
        if (null !== $this->id && $this->isPublished() && '' === (string) $this->plainApiKey && '' === (string) $this->apiKey) {
            $context->buildViolation('mautic.infobip.number.error.api_key_required_published')->atPath('plainApiKey')->addViolation();
        }
    }

    /**
     * The API key is sent to this host: only Infobip's own (api.infobip.com or a subdomain) is accepted.
     */
    public static function isInfobipHost(string $host): bool
    {
        $host = strtolower($host);

        return 'api.infobip.com' === $host || str_ends_with($host, '.api.infobip.com');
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

    public function getSender(): ?string
    {
        return $this->sender;
    }

    public function setSender(?string $sender): self
    {
        // The column is NOT NULL: no sender is saved as ''.
        $sender = (string) $sender;
        $this->isChanged('sender', $sender);
        $this->sender = $sender;

        return $this;
    }

    public function getBaseUrl(): ?string
    {
        return $this->baseUrl;
    }

    /**
     * "xyz.api.infobip.com" is taken as https://xyz.api.infobip.com, and a trailing slash is dropped.
     */
    public function setBaseUrl(?string $baseUrl): self
    {
        $baseUrl = null === $baseUrl ? null : rtrim(trim($baseUrl), '/');

        if (null !== $baseUrl && '' !== $baseUrl && !preg_match('#^[a-z][a-z0-9+.-]*://#i', $baseUrl)) {
            $baseUrl = 'https://'.$baseUrl;
        }

        $this->isChanged('baseUrl', $baseUrl);
        $this->baseUrl = $baseUrl;

        return $this;
    }

    /**
     * The encrypted key, as stored.
     */
    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function setApiKey(?string $apiKey): self
    {
        $this->apiKey = $apiKey;

        return $this;
    }

    /**
     * @return array<string, bool>
     */
    public function getPermissions(): array
    {
        $data = null !== $this->permissions ? json_decode($this->permissions, true) : null;

        return is_array($data) ? array_map('boolval', array_intersect_key($data, array_flip(self::PERMISSIONS))) : [];
    }

    /**
     * @param array<string, bool> $permissions
     */
    public function setPermissions(array $permissions): self
    {
        $this->permissions = [] === $permissions ? null : json_encode(array_intersect_key($permissions, array_flip(self::PERMISSIONS)));

        return $this;
    }

    /** true / false as the last test saw it; null = the test never saw it (never tested). */
    public function permissionFlag(string $name): ?bool
    {
        return $this->getPermissions()[$name] ?? null;
    }

    /** Only a test that saw the ability missing blocks it: a number never tested keeps working. */
    public function isAllowed(string $name): bool
    {
        return false !== $this->permissionFlag($name);
    }

    public function getReportToken(): ?string
    {
        return $this->reportToken;
    }

    /** Creates the secret of the report URL when the number has none; an existing one is kept (Infobip already has the URL of sent messages). */
    public function ensureReportToken(): self
    {
        if ('' === (string) $this->reportToken) {
            $this->reportToken = bin2hex(random_bytes(16));
        }

        return $this;
    }

    /** The saved list, or the default one when blank. */
    public function getOptOutKeywords(): string
    {
        return '' !== trim((string) $this->optOutKeywords) ? (string) $this->optOutKeywords : self::DEFAULT_OPT_OUT_KEYWORDS;
    }

    public function setOptOutKeywords(?string $optOutKeywords): self
    {
        $optOutKeywords = '' === trim((string) $optOutKeywords) ? null : trim((string) $optOutKeywords);
        $this->isChanged('optOutKeywords', $optOutKeywords);
        $this->optOutKeywords = $optOutKeywords;

        return $this;
    }

    public function getPlainApiKey(): ?string
    {
        return $this->plainApiKey;
    }

    public function setPlainApiKey(?string $plainApiKey): self
    {
        $this->plainApiKey = $plainApiKey;

        return $this;
    }
}
