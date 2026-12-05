<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Controller;

use Mautic\CoreBundle\Controller\AbstractStandardFormController;
use MauticPlugin\MauticInfobipBundle\Service\SmsTemplateText;
use MauticPlugin\MauticInfobipBundle\Service\SmsTemplateUsageFinder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Infobip > Templates SMS: Mautic's standard CRUD (same shape as N8nDispatch's SMS template screens) plus two additions backed by
 * the usage finder: the edit page lists the campaigns whose steps use the template, and a template still used by a step can't be
 * deleted (one at a time, or in a batch where the ones in use are dropped with an error each). Routes mautic_infobip.smstemplate_index
 * /_action (Config/config.php), views in Resources/views/SmsTemplate.
 */
class SmsTemplateController extends AbstractStandardFormController
{
    private SmsTemplateUsageFinder $usageFinder;

    #[Required]
    public function setUsageFinder(SmsTemplateUsageFinder $usageFinder): void
    {
        $this->usageFinder = $usageFinder;
    }

    protected function getModelName(): string
    {
        return 'infobip.smstemplate';
    }

    protected function getTemplateBase(): string
    {
        return '@MauticInfobip/SmsTemplate';
    }

    protected function getPermissionBase(): string
    {
        return 'infobip:smstemplates';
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
     * Read-only view of the template, the body of the modal opened (data-toggle="ajaxmodal") from its name on the list.
     */
    public function detailsAction(Request $request, $objectId): Response
    {
        $template = $this->getModel($this->getModelName())->getEntity($objectId);

        if (null === $template || null === $template->getId()) {
            return $this->notFound();
        }

        if (!$this->security->hasEntityAccess('infobip:smstemplates:viewown', 'infobip:smstemplates:viewother', $template->getCreatedBy())) {
            return $this->accessDenied();
        }

        $number = null !== $template->getInfobipNumberId() ? $this->getModel('infobip.number')->getEntity($template->getInfobipNumberId()) : null;

        return $this->delegateView([
            'viewParameters'  => [
                'entity'         => $template,
                'numberName'     => null !== $number && null !== $number->getId() ? $number->getName() : null,
                'variables'      => SmsTemplateText::variables($template->getVariablesJson()),
                'campaignUsages' => $this->usageFinder->findUsages((int) $template->getId()),
                'canEdit'        => $this->security->hasEntityAccess('infobip:smstemplates:editown', 'infobip:smstemplates:editother', $template->getCreatedBy()),
            ],
            'contentTemplate' => $this->getTemplateBase().'/details.html.twig',
            'passthroughVars' => ['route' => false],
        ]);
    }

    /**
     * @return JsonResponse|RedirectResponse
     */
    public function deleteAction(Request $request, $objectId)
    {
        $template = $this->getModel($this->getModelName())->getEntity($objectId);

        if ('POST' === $request->getMethod() && null !== $template && null !== $template->getId() && $this->usageFinder->isInUse((int) $template->getId())) {
            $page = $request->getSession()->get('mautic.'.$this->getSessionBase().'.page', 1);

            return $this->postActionRedirect([
                'returnUrl'       => $this->generateUrl($this->getIndexRoute(), ['page' => $page]),
                'viewParameters'  => ['page' => $page],
                'contentTemplate' => static::class.'::indexAction',
                'passthroughVars' => ['mauticContent' => $this->getJsLoadMethodPrefix()],
                'flashes'         => [['type' => 'error', 'msg' => 'mautic.infobip.smstemplate.error.in_use']],
            ]);
        }

        return parent::deleteStandard($request, $objectId);
    }

    /**
     * @return JsonResponse|RedirectResponse
     */
    public function batchDeleteAction(Request $request)
    {
        if ('POST' === $request->getMethod()) {
            $deletable = [];

            // Templates still in use are dropped from the batch (with an error each); the rest go through the standard batch delete.
            foreach ((array) json_decode((string) $request->query->get('ids', ''), true) as $objectId) {
                if (!$this->usageFinder->isInUse((int) $objectId)) {
                    $deletable[] = $objectId;

                    continue;
                }

                $this->addFlashMessage('mautic.infobip.smstemplate.error.in_use', [], 'error');
            }

            $request->query->set('ids', json_encode($deletable));
        }

        return parent::batchDeleteStandard($request);
    }

    protected function getViewArguments(array $args, $action): array
    {
        if ('index' === $action) {
            // The Router column: id => name of every number.
            $names = [];
            foreach ($this->getModel('infobip.number')->getRepository()->findAll() as $number) {
                $names[(int) $number->getId()] = (string) $number->getName();
            }
            $args['viewParameters']['numberNames'] = $names;
        }

        if ('edit' === $action || 'new' === $action) {
            // Contact fields the variable rows can read: alias => label.
            $args['viewParameters']['contactFields'] = $this->getModel('lead.field')->getFieldList(false);
        }

        if ('edit' === $action) {
            $template = $args['viewParameters']['entity'] ?? null;

            $args['viewParameters']['campaignUsages'] = null !== $template && null !== $template->getId()
                ? $this->usageFinder->findUsages((int) $template->getId())
                : [];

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
