<?php

namespace App\Repository;

use App\Entity\GroupUser;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<GroupUser>
 */
class GroupUserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GroupUser::class);
    }

    /**
     * @method GroupUser|null find($id, $lockMode = null, $lockVersion = null)
     * @method GroupUser|null findOneBy(array $criteria, array $orderBy = null)
     * @method GroupUser[]    findAll()
     * @method GroupUser[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
     */
}
