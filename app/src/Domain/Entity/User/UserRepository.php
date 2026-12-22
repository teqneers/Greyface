<?php

namespace App\Domain\Entity\User;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;


/**
 * @template-extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository
{

    public function __construct(ManagerRegistry $managerRegistry)
    {
        parent::__construct($managerRegistry, User::class);
    }

    public function findById(string $id, bool $allowDeleted = false): ?User
    {
        $user = $this->find($id);
        if ($user && ($allowDeleted || !$user->isDeleted())) {
            return $user;
        }
        return null;
    }

    /**
     * A deleted account keeps its username, so the same name can belong to one
     * live row and any number of deleted ones. The live row wins: findOneBy()
     * used to pick whichever came first and then report a live user as missing.
     */
    public function findByUsername(string $username, bool $allowDeleted = false): ?User
    {
        return $this->createDefaultQueryBuilder($allowDeleted)
            ->andWhere('u.username = :username')
            ->setParameter('username', $username)
            // NULL sorts first in MariaDB, so a live account precedes deleted ones.
            ->orderBy('u.deletedAt', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }


    public function findFiltered(bool $allowDeleted = false, ?string $query = null, ?string $start = null, string|int $max = 20, ?string $sortBy = null, bool $desc = false): iterable|Paginator
    {
        $qb = $this->createDefaultQueryBuilder($allowDeleted);

        if ($query) {
            $qb = $qb->andWhere('u.email LIKE :query OR u.username LIKE :query')
                ->setParameter('query', '%'.$query.'%');
        }

        if ($sortBy !== null) {
            $mapping = [
                'username' => 'u.username',
                'email' => 'u.email',
                'role' => 'u.role'
            ];
            $qb = $qb->orderBy($mapping[$sortBy], $desc ? 'DESC' : 'ASC');
        } else {
            $qb = $qb->orderBy('u.username', 'ASC');
        }

        if ($start !== null) {
            $qb = $qb->setMaxResults($max)
                ->setFirstResult(intval($start) === 0 ? $start : (($start) * $max));
            return new Paginator($qb, false);
        }
        return $qb->getQuery()
            ->getResult();
    }


    private function createDefaultQueryBuilder(bool $allowDeleted): QueryBuilder
    {
        $qb = $this->createQueryBuilder('u');
        if (!$allowDeleted) {
            $qb->where('u.deletedAt IS NULL');
        }
        return $qb;
    }

    public function countAdministrators(): int
    {
        return $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->where('u.role = :admin')
            ->andWhere('u.deletedAt IS NULL')
            ->setParameter('admin', User::ROLE_ADMIN)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function save(User $user): User
    {
        $this->getEntityManager()->persist($user);
        return $user;
    }

    public function delete(User $user): void
    {
        $this->getEntityManager()->remove($user);
    }

}
