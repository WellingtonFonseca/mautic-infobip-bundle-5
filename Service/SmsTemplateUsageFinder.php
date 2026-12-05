<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticInfobipBundle\EventListener\CampaignSubscriber;

/**
 * Finds the campaigns whose "Enviar SMS (Infobip)" steps point at an InfobipSmsTemplate: listed on the template's edit page and
 * used to refuse deleting a template that is still in use.
 *
 * The template id lives inside the event's serialized 'properties' column, which can't be matched in SQL, so every non-deleted
 * step of the type is loaded and matched in PHP (a handful of rows in practice).
 */
class SmsTemplateUsageFinder
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @return list<array{campaignId: int, campaignName: string, campaignPublished: bool, eventId: int, eventName: string, status: string}>
     */
    public function findUsages(int $templateId): array
    {
        $rows = $this->em->getConnection()->createQueryBuilder()
            ->select('e.id AS event_id, e.name AS event_name, e.properties, c.id AS campaign_id, c.name AS campaign_name, c.is_published AS campaign_published')
            ->from(MAUTIC_TABLE_PREFIX.'campaign_events', 'e')
            ->innerJoin('e', MAUTIC_TABLE_PREFIX.'campaigns', 'c', 'c.id = e.campaign_id')
            ->where('e.type = :type')
            ->andWhere('e.deleted IS NULL')
            ->andWhere('c.deleted IS NULL')
            ->orderBy('c.name')
            ->addOrderBy('e.id')
            ->setParameter('type', CampaignSubscriber::EVENT_TYPE)
            ->executeQuery()
            ->fetchAllAssociative();

        $usages = [];

        foreach ($rows as $row) {
            $properties = @unserialize((string) $row['properties'], ['allowed_classes' => false]);

            // Mautic keeps the form's fields under properties['properties'] for some events and at the top for others: read both.
            $config = is_array($properties) ? (is_array($properties['properties'] ?? null) ? $properties['properties'] : $properties) : [];

            if ((int) ($config['smsTemplate'] ?? 0) !== $templateId) {
                continue;
            }

            $usages[] = [
                'campaignId'        => (int) $row['campaign_id'],
                'campaignName'      => (string) $row['campaign_name'],
                'campaignPublished' => (bool) $row['campaign_published'],
                'eventId'           => (int) $row['event_id'],
                'eventName'         => (string) $row['event_name'],
                'status'            => (string) ($config['status'] ?? 'test'),
            ];
        }

        return $usages;
    }

    public function isInUse(int $templateId): bool
    {
        return [] !== $this->findUsages($templateId);
    }
}
