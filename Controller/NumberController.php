<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Controller;

use Mautic\CoreBundle\Controller\AbstractStandardFormController;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Service\InfobipClient;
use MauticPlugin\MauticInfobipBundle\Service\InfobipSmsSender;
use Symfony\Component\Form\Form;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Infobip > Numbers: Mautic's standard CRUD (same shape as N8nDispatch's template screens) plus the "Test connection"
 * action. Routes mautic_infobip.number_index/_action (Config/config.php), views in Resources/views/Number.
 */
class NumberController extends AbstractStandardFormController
{
    private InfobipClient $client;

    #[Required]
    public function setClient(InfobipClient $client): void
    {
        $this->client = $client;
    }

    private InfobipSmsSender $sender;

    #[Required]
    public function setSender(InfobipSmsSender $sender): void
    {
        $this->sender = $sender;
    }

    protected function getModelName(): string
    {
        return 'infobip.number';
    }

    protected function getTemplateBase(): string
    {
        return '@MauticInfobip/Number';
    }

    protected function getPermissionBase(): string
    {
        return 'infobip:numbers';
    }

    protected function getDefaultOrderColumn(): string
    {
        return 'name';
    }

    public function indexAction(Request $request, $page = 1): Response
    {
        return parent::indexStandard($request, $page);
    }

    /**
     * @return JsonResponse|Response
     */
    public function newAction(Request $request)
    {
        return parent::newStandard($request);
    }

    /**
     * @return JsonResponse|Response
     */
    public function editAction(Request $request, $objectId, $ignorePost = false)
    {
        return parent::editStandard($request, $objectId, $ignorePost);
    }

    /**
     * @return JsonResponse|RedirectResponse|Response
     */
    public function cloneAction(Request $request, $objectId)
    {
        return parent::cloneStandard($request, $objectId);
    }

    /**
     * @return JsonResponse|RedirectResponse
     */
    public function deleteAction(Request $request, $objectId)
    {
        return parent::deleteStandard($request, $objectId);
    }

    /**
     * @return JsonResponse|RedirectResponse
     */
    public function batchDeleteAction(Request $request)
    {
        return parent::batchDeleteStandard($request);
    }

    /**
     * Read-only view of the number, the body of the modal opened (data-toggle="ajaxmodal") from its name on the list.
     * The key is never shown, only that it is saved.
     */
    public function detailsAction(Request $request, $objectId): Response
    {
        $number = $this->getModel($this->getModelName())->getEntity($objectId);

        if (null === $number || null === $number->getId()) {
            return $this->notFound();
        }

        if (!$this->security->hasEntityAccess('infobip:numbers:viewown', 'infobip:numbers:viewother', $number->getCreatedBy())) {
            return $this->accessDenied();
        }

        return $this->delegateView([
            'viewParameters'  => [
                'entity'  => $number,
                'canEdit' => $this->security->hasEntityAccess('infobip:numbers:editown', 'infobip:numbers:editother', $number->getCreatedBy()),
            ],
            'contentTemplate' => $this->getTemplateBase().'/details.html.twig',
            'passthroughVars' => ['route' => false],
        ]);
    }

    /**
     * "Test connection": one read-only call to Infobip with this number's Base URL and key. Answers JSON
     * {ok, message, passed[], failed[]} already translated (message = a single error that stops the check); the key is never in it.
     */
    public function testAction(Request $request, $objectId): JsonResponse
    {
        $number = $this->getModel($this->getModelName())->getEntity($objectId);

        if (null === $number || null === $number->getId()) {
            return new JsonResponse(['ok' => false, 'status' => null, 'message' => $this->translator->trans('mautic.infobip.number.test.not_found_number')], Response::HTTP_NOT_FOUND);
        }

        if (!$this->security->hasEntityAccess('infobip:numbers:viewown', 'infobip:numbers:viewother', $number->getCreatedBy())) {
            return new JsonResponse(['ok' => false, 'status' => null, 'message' => $this->translator->trans('mautic.core.accessdenied')], Response::HTTP_FORBIDDEN);
        }

        $result = $this->client->checkPermissions($number);
        // The test is what enables or blocks the abilities of the number (InfobipNumber::isAllowed()): what it saw is saved.
        // A probe that could not verify keeps the saved value; a key refused or an unreachable Infobip changes nothing.
        // Saving changes the number: it needs edit access; with view access only the result is returned unsaved.
        $flags = $result['flags'] + $number->getPermissions();

        if (null === $result['error'] && $this->security->hasEntityAccess('infobip:numbers:editown', 'infobip:numbers:editother', $number->getCreatedBy())) {
            $number->setPermissions($flags);
            $this->getModel($this->getModelName())->getRepository()->saveEntity($number);
        }

        $trans  = fn (string $id): string => $this->translator->trans($id);
        $badges = [];

        foreach (InfobipNumber::PERMISSIONS as $name) {
            $badges[$name] = match ($flags[$name] ?? null) {
                true    => 'green',
                false   => 'red',
                default => 'gray',
            };
        }

        return new JsonResponse([
            'ok'      => null === $result['error'] && [] === $result['failed'],
            'message' => null !== $result['error'] ? $trans($result['error']) : null,
            'passed'  => array_map($trans, $result['passed']),
            'failed'  => array_map($trans, $result['failed']),
            'badges'  => null === $result['error'] ? $badges : null,
        ]);
    }

    /**
     * "Test HSM": sends the fixed test message to one phone through this number (modal of the edit page) and answers JSON
     * {ok, message}. Goes through InfobipSmsSender::send(), so the test is in the SMS sends log like any other send (source 'test').
     */
    public function sendTestAction(Request $request, $objectId): JsonResponse
    {
        $number = $this->getModel($this->getModelName())->getEntity($objectId);

        if (null === $number || null === $number->getId()) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->trans('mautic.infobip.number.test.not_found_number')], Response::HTTP_NOT_FOUND);
        }

        if (!$request->isMethod('POST') || !$this->security->hasEntityAccess('infobip:numbers:editown', 'infobip:numbers:editother', $number->getCreatedBy())) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->trans('mautic.core.accessdenied')], Response::HTTP_FORBIDDEN);
        }

        if (!$number->isPublished()) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->trans('mautic.infobip.number.sendtest.inactive')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $phone = preg_replace('/[\s().-]+/', '', (string) $request->request->get('phone', ''));

        if (!is_string($phone) || 1 !== preg_match('/^\+?\d{8,15}$/', $phone)) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->trans('mautic.infobip.number.sendtest.phone_invalid')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $answer = $this->sender->send($number, null, ltrim($phone, '+'), $this->translator->trans('mautic.infobip.number.sendtest.message'), ['source' => 'test']);

        $message = $answer['accepted']
            ? $this->translator->trans('mautic.infobip.number.sendtest.sent', ['%id%' => (string) $answer['messageId']])
            : $this->translator->trans('mautic.infobip.number.sendtest.failed', ['%error%' => (string) ($answer['code'] ?? $answer['error'])]);

        return new JsonResponse(['ok' => $answer['accepted'], 'message' => $message]);
    }

    private bool $hadKey = false;

    protected function beforeEntitySave($entity, Form $form, $action, $objectId = null, $isClone = false): bool
    {
        $this->hadKey = $entity instanceof InfobipNumber && 'edit' === $action && '' !== (string) $entity->getApiKey();

        return parent::beforeEntitySave($entity, $form, $action, $objectId, $isClone);
    }

    protected function afterEntitySave($entity, Form $form, $action, $pass = null): void
    {
        parent::afterEntitySave($entity, $form, $action, $pass);

        if ($this->hadKey && $entity instanceof InfobipNumber && '' === (string) $entity->getApiKey()) {
            $this->addFlashMessage('mautic.infobip.number.notice.key_cleared', [], 'notice', 'messages');
        }
    }

    protected function getViewArguments(array $args, $action): array
    {
        if ('edit' === $action) {
            // Same 'permissions' shape as indexStandard(): the Clone/Delete options dropdown of the edit page needs it.
            $args['viewParameters']['permissions'] = $this->security->isGranted(
                [
                    $this->getPermissionBase().':create',
                    $this->getPermissionBase().':deleteown',
                    $this->getPermissionBase().':deleteother',
                ],
                'RETURN_ARRAY'
            );
        }

        return $args;
    }
}
