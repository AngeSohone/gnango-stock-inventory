<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

use Gnango\Catalog\Domain\Provider;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

final readonly class Providers
{
    public function __construct(private ProviderRepository $providers, private EventBus $events, private UnitOfWork $unitOfWork)
    {
    }

    /** @param array<string, mixed> $details */
    public function create(Actor $actor, string $name, array $details = []): Provider
    {
        $actor->require(Permission::PROVIDERS_WRITE);
        $provider = Provider::create($actor->shop(), $name, $details);

        return $this->unitOfWork->transactional($actor->shop(), function () use ($provider): Provider {
            $this->providers->add($provider);
            $this->events->publish($provider->pullEvents());

            return $provider;
        });
    }

    /** @param array<string, mixed> $changes */
    public function update(Actor $actor, string $id, int $expectedVersion, array $changes): Provider
    {
        $actor->require(Permission::PROVIDERS_WRITE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $id, $expectedVersion, $changes): Provider {
            $provider = $this->providers->get($shop, $id) ?? throw new NotFound('provider not found');
            if ($provider->version() !== $expectedVersion) {
                throw new VersionConflict("the resource was modified (current version {$provider->version()})");
            }
            $provider->update($changes);
            $this->providers->update($provider);
            $this->events->publish($provider->pullEvents());

            return $provider;
        });
    }

    public function get(Actor $actor, string $id): Provider
    {
        $actor->require(Permission::PROVIDERS_READ);

        return $this->unitOfWork->transactional($actor->shop(), fn (): Provider => $this->providers->get($actor->shop(), $id) ?? throw new NotFound('provider not found'));
    }

    /** @return list<Provider> */
    public function list(Actor $actor, ?string $query = null, ?string $after = null, int $limit = 50): array
    {
        $actor->require(Permission::PROVIDERS_READ);

        return $this->unitOfWork->transactional($actor->shop(), fn (): array => $this->providers->search($actor->shop(), $query, $after, max(1, min($limit, Products::MAX_PAGE))));
    }
}
