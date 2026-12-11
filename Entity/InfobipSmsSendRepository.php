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

    public function findOneByMessageId(string $messageId, ?int $numberId = null): ?InfobipSmsSend
    {
        if ('' === $messageId) {
            return null;
        }

        return $this->findOneBy(null === $numberId ? ['messageId' => $messageId] : ['messageId' => $messageId, 'numberId' => $numberId]);
    }

    /**
     * Sends with a message id still open (pending/sent) since $since and id greater than $afterId, as scalars only (no entity is hydrated).
     *
     * @return list<array{id: int|string, numberId: int|string, messageId: string}>
     */
    public function findUnsettledRows(\DateTimeImmutable $since, int $afterId = 0): array
    {
        return $this->createQueryBuilder('s')
            ->select('s.id AS id', 's.numberId AS numberId', 's.messageId AS messageId')
            ->where('s.messageId IS NOT NULL')
            ->andWhere('s.numberId IS NOT NULL')
            ->andWhere('s.status IN (:open)')
            ->andWhere('s.dateAdded >= :since')
            ->andWhere('s.id > :afterId')
            ->setParameter('open', [InfobipSmsSend::STATUS_PENDING, InfobipSmsSend::STATUS_SENT])
            ->setParameter('since', $since)
            ->setParameter('afterId', $afterId)
            ->orderBy('s.id', 'ASC')
            ->getQuery()->getArrayResult();
    }
}
