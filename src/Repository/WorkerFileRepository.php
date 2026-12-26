<?php

namespace App\Repository;

use App\Entity\ConfigWorker;
use App\Entity\ReferenceFile;
use App\Entity\WorkerFile;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @method WorkerFile|null find($id, $lockMode = null, $lockVersion = null)
 * @method WorkerFile|null findOneBy(array $criteria, array $orderBy = null)
 * @method WorkerFile[]    findAll()
 * @method WorkerFile[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class WorkerFileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WorkerFile::class);
    }

    public function findOneByReferenceAndWorker(ReferenceFile $referenceFile, ConfigWorker $worker): ?WorkerFile
    {
        return $this->findOneBy([
            'referenceFile' => $referenceFile,
            'worker' => $worker,
        ]);
    }

    /**
     * @return WorkerFile[]
     */
    public function findByReference(ReferenceFile $referenceFile): array
    {
        return $this->findBy(['referenceFile' => $referenceFile], ['id' => 'ASC']);
    }

    /**
     * @return WorkerFile[]
     */
    public function findByWorker(ConfigWorker $worker): array
    {
        return $this->findBy(['worker' => $worker], ['id' => 'ASC']);
    }
}
