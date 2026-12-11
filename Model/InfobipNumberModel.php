<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Model;

use Mautic\CoreBundle\Helper\EncryptionHelper;
use Mautic\CoreBundle\Model\FormModel;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumberRepository;
use MauticPlugin\MauticInfobipBundle\Form\Type\InfobipNumberType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Backs Controller/NumberController.php (looked up as 'infobip.number', see the alias in Config/services.php).
 *
 * @extends FormModel<InfobipNumber>
 */
class InfobipNumberModel extends FormModel
{
    private EncryptionHelper $encryptionHelper;

    #[Required]
    public function setEncryptionHelper(EncryptionHelper $encryptionHelper): void
    {
        $this->encryptionHelper = $encryptionHelper;
    }

    public function getRepository(): InfobipNumberRepository
    {
        return $this->em->getRepository(InfobipNumber::class);
    }

    public function getPermissionBase(): string
    {
        return 'infobip:numbers';
    }

    /**
     * Encrypts the key typed on the form; a blank one keeps the key already saved.
     *
     * @param InfobipNumber $entity
     * @param bool          $unlock
     */
    public function saveEntity($entity, $unlock = true): void
    {
        $plain      = (string) $entity->getPlainApiKey();
        $newKey     = false;
        $baseChange = null !== $entity->getId() && array_key_exists('baseUrl', $entity->getChanges());

        if ('' !== $plain) {
            // The form shows the saved key, so saving without touching it posts the same key: only another key is another account.
            $newKey = !hash_equals($this->decryptApiKey($entity), $plain);
            if ($newKey) {
                $entity->setPermissions([]);
            }

            // plainApiKey stays set (not a column): "Apply" re-renders the form from this entity and must still show the key.
            $entity->setApiKey($this->encryptionHelper->encrypt($plain));
        }

        // A new key or Base URL is another account: its permissions are unknown until "Test connection" runs again.
        if ($baseChange) {
            $entity->setPermissions([]);

            // The stored key must never follow a new Base URL to another host: the user has to type the key again.
            if (!$newKey) {
                $entity->setApiKey(null);
                $entity->setPlainApiKey(null);
                // No key, no sending: the number goes back to unpublished until the key is typed again.
                $entity->setIsPublished(false);
            }
        }

        $entity->ensureReportToken();

        parent::saveEntity($entity, $unlock);
    }

    /**
     * The key in clear, for a call to Infobip. Never log it.
     */
    public function decryptApiKey(InfobipNumber $number): string
    {
        $stored = (string) $number->getApiKey();
        if ('' === $stored) {
            return '';
        }

        $decrypted = $this->encryptionHelper->decrypt($stored);

        return is_string($decrypted) ? $decrypted : '';
    }

    public function createForm($entity, $formFactory, $action = null, $options = []): FormInterface
    {
        if (!$entity instanceof InfobipNumber) {
            throw new MethodNotAllowedHttpException(['InfobipNumber']);
        }

        if (!empty($action)) {
            $options['action'] = $action;
        }

        return $formFactory->create(InfobipNumberType::class, $entity, $options);
    }

    public function getEntity($id = null): ?InfobipNumber
    {
        if (null === $id) {
            return new InfobipNumber();
        }

        $number = parent::getEntity($id);

        // The edit form shows the saved key (with an eye to reveal it): it goes in as the form's plain key.
        $number?->setPlainApiKey($this->decryptApiKey($number));

        return $number;
    }
}
