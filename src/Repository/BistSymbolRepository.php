<?php

namespace App\Repository;

use App\Entity\BistSymbol;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BistSymbol>
 */
class BistSymbolRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BistSymbol::class);
    }

    /**
     * @return array<string, BistSymbol>
     */
    public function findAllIndexedBySymbol(): array
    {
        $indexed = [];
        foreach ($this->findAll() as $row) {
            $indexed[$row->getSymbol()] = $row;
        }

        return $indexed;
    }
}