<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Entity;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<InfobipSmsSend>
 */
class InfobipSmsSendRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, InfobipSmsSend::class);
    }

    public function findOneByMessageId(string $messageId): ?InfobipSmsSend
    {
        return '' === $messageId ? null : $this->findOneBy(['messageId' => $messageId]);
    }

    /**
     * The sends of the window that Infobip may still report on: accepted (a message id) and not in a final state.
     *
     * @return list<InfobipSmsSend>
     */
    public function findUnsettled(\DateTimeImmutable $since): array
    {
        return $this->createQueryBuilder('s')
            ->where('s.messageId IS NOT NULL')
            ->andWhere('s.status IN (:open)')
            ->andWhere('s.dateAdded >= :since')
            ->setParameter('open', [InfobipSmsSend::STATUS_PENDING, InfobipSmsSend::STATUS_SENT])
            ->setParameter('since', $since)
            ->orderBy('s.id', 'ASC')
            ->getQuery()->getResult();
    }
}
