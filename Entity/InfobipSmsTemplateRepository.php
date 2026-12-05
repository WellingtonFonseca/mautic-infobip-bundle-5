<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<InfobipSmsTemplate>
 */
class InfobipSmsTemplateRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'ist';
    }

    public function getEntities(array $args = [])
    {
        // Same workaround as InfobipNumberRepository: without qb it returns entities indexed by id.
        $args['qb'] = $this->createQueryBuilder($this->getTableAlias());

        return parent::getEntities($args);
    }

    /**
     * Choices of the campaign action's template picker: published templates only, as label => id.
     *
     * @return array<string, int>
     */
    public function getPublishedChoices(): array
    {
        $rows = $this->createQueryBuilder('ist')
            ->select('ist.id, ist.name')
            ->where('ist.isPublished = :published')
            ->setParameter('published', true)
            ->orderBy('ist.name', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $choices = [];
        foreach ($rows as $row) {
            $choices[$row['name'].' (#'.$row['id'].')'] = (int) $row['id'];
        }

        return $choices;
    }
}
