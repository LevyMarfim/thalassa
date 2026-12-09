<?php

namespace App\Repository;

use App\Entity\Ticker;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Ticker>
 */
class TickerRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Ticker::class);
    }

    /**
     * app_transaction.ticker_id is nullable with a NO ACTION FK, so a ticker
     * still referenced by a transaction cannot be deleted. Counting first turns
     * what would be a raw database error into a message the user can act on.
     */
    public function countTransactions(Ticker $ticker): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(tx.id)')
            ->innerJoin('t.transactions', 'tx')
            ->andWhere('t = :ticker')
            ->setParameter('ticker', $ticker)
            ->getQuery()
            ->getSingleScalarResult();
    }

//    /**
//     * @return Ticker[] Returns an array of Ticker objects
//     */
//    public function findByExampleField($value): array
//    {
//        return $this->createQueryBuilder('t')
//            ->andWhere('t.exampleField = :val')
//            ->setParameter('val', $value)
//            ->orderBy('t.id', 'ASC')
//            ->setMaxResults(10)
//            ->getQuery()
//            ->getResult()
//        ;
//    }

//    public function findOneBySomeField($value): ?Ticker
//    {
//        return $this->createQueryBuilder('t')
//            ->andWhere('t.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }
}
