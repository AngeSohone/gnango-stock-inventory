<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure\Connect;

use Gnango\Account\Application\AccountProvisioner;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class ProvisionerFactory
{
    public static function create(HttpClientInterface $http, string $url, string $realm, string $clientId, string $clientSecret): AccountProvisioner
    {
        if ($url === '' || $clientSecret === '') {
            return new NoProvisioner();
        }

        return new KeycloakProvisioner($http, $url, $realm, $clientId, $clientSecret);
    }
}
