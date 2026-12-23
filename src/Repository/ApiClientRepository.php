<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ApiClient;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ApiClient>
 */
class ApiClientRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApiClient::class);
    }

    public function findEnabledByToken(string $token): ?ApiClient
    {
        if ($token === '') {
            return null;
        }
        $client = $this->findOneBy(['tokenHash' => ApiClient::hashToken($token)]);

        return $client !== null && $client->isEnabled() ? $client : null;
    }

    public function findByPairingCode(string $code): ?ApiClient
    {
        if (ApiClient::normalizePairingCode($code) === '') {
            return null;
        }

        return $this->findOneBy(['pairingHash' => ApiClient::hashPairingCode($code)]);
    }

    public function save(ApiClient $client): void
    {
        $this->getEntityManager()->persist($client);
        $this->getEntityManager()->flush();
    }

    /** @return ApiClient[] */
    public function findAllOrdered(): array
    {
        return $this->findBy([], ['slug' => 'ASC']);
    }

    public function findBySlug(string $slug): ?ApiClient
    {
        return $this->findOneBy(['slug' => strtolower(trim($slug))]);
    }
}
