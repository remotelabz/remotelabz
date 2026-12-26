<?php

namespace App\Repository;

use App\Entity\ReferenceFile;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @method ReferenceFile|null find($id, $lockMode = null, $lockVersion = null)
 * @method ReferenceFile|null findOneBy(array $criteria, array $orderBy = null)
 * @method ReferenceFile[]    findAll()
 * @method ReferenceFile[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class ReferenceFileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ReferenceFile::class);
    }

    public function findOneByTypeAndFilename(string $type, string $filename): ?ReferenceFile
    {
        return $this->findOneBy([
            'fileType' => $type,
            'filename' => $filename,
        ]);
    }

    /**
     * Fallback lookup used by legacy ACKs that do not carry a type.
     */
    public function findOneByFilename(string $filename): ?ReferenceFile
    {
        return $this->findOneBy(['filename' => $filename]);
    }

    /**
     * @return ReferenceFile[]
     */
    public function findActive(): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.status IN (:statuses)')
            ->setParameter('statuses', ReferenceFile::ACTIVE_STATUSES)
            ->orderBy('r.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return ReferenceFile[]
     */
    public function findActiveByType(string $type): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.status IN (:statuses)')
            ->andWhere('r.fileType = :type')
            ->setParameter('statuses', ReferenceFile::ACTIVE_STATUSES)
            ->setParameter('type', $type)
            ->orderBy('r.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
