<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<InfobipNumber>
 */
class InfobipNumberRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'ib';
    }

    public function getEntities(array $args = [])
    {
        // Same workaround as N8nDispatch's SmsTemplateRepository: without qb it returns entities indexed by id.
        $args['qb'] = $this->createQueryBuilder($this->getTableAlias());

        return parent::getEntities($args);
    }
}
