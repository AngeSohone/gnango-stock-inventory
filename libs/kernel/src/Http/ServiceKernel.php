<?php

declare(strict_types=1);

namespace Gnango\Kernel\Http;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Clock\SystemClock;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Event\InMemoryEventBus;
use Gnango\Kernel\Messaging\AsEventHandler;
use Gnango\Kernel\Messaging\DbalInbox;
use Gnango\Kernel\Messaging\HandlerRegistry;
use Gnango\Kernel\Messaging\Inbox;
use Gnango\Kernel\Messaging\InMemoryInbox;
use Gnango\Kernel\Messaging\PeriodicJob;
use Gnango\Kernel\Messaging\PeriodicJobs;
use Gnango\Kernel\Persistence\ConnectionFactory;
use Gnango\Kernel\Persistence\DbalUnitOfWork;
use Gnango\Kernel\Persistence\InMemoryUnitOfWork;
use Gnango\Kernel\Persistence\OutboxEventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\JwksKeys;
use Gnango\Kernel\Security\PemKey;
use Gnango\Kernel\Security\SigningKeys;
use Gnango\Kernel\Security\TokenVerifier;
use Gnango\Kernel\Telemetry\HttpTelemetry;
use Gnango\Kernel\Telemetry\Logger;
use Gnango\Kernel\Telemetry\Telemetry;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * One kernel per service, all configured the same way: the service only names itself, points at its own
 * `src/` and `config/services.php`. `/health` is always there.
 */
abstract class ServiceKernel extends BaseKernel
{
    use MicroKernelTrait;

    /** The service's short name: `account`, `catalog`, … */
    abstract protected function serviceName(): string;

    /** True once the service's repositories are written for PostgreSQL (tests always stay in memory). */
    protected function persistent(): bool
    {
        return false;
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
    }

    protected function configureContainer(ContainerConfigurator $container, LoaderInterface $loader, ContainerBuilder $builder): void
    {
        $container->extension('framework', [
            'secret' => '%env(APP_SECRET)%',
            'test' => $this->environment === 'test',
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'router' => ['utf8' => true],
            // settings and secrets come from the environment only: no Symfony vault, which would also be read for every
            // unset variable (and needs symfony/string, absent from the production image)
            'secrets' => ['enabled' => false],
        ]);
        $container->parameters()->set('env(LOG_LEVEL)', 'info');
        // Keycloak (realm gnango): who signs the access tokens, and for which API. JWKS_URL defaults to the issuer's certs,
        // reached from inside the network when the public issuer is not (KC_HOSTNAME_BACKCHANNEL_DYNAMIC)
        $container->parameters()->set('env(JWT_ISSUER)', 'http://localhost:8080/realms/gnango');
        $container->parameters()->set('env(JWT_AUDIENCE)', 'gnango-api');
        $container->parameters()->set('env(JWKS_URL)', '');
        $container->parameters()->set('env(JWT_PUBLIC_KEY_PEM)', '');
        $container->services()
            ->set(HealthController::class)->args([$this->serviceName()])->public()
            ->set(ApiExceptionListener::class)->autowire()->autoconfigure()
            ->set(HttpTelemetry::class)->autoconfigure()
            // replaces the framework's logger: OpenTelemetry (Loki) + one line on stderr, with the trace id
            ->set('logger', Logger::class)->args([$this->serviceName(), $this->environment === 'test' ? 'emergency' : '%env(LOG_LEVEL)%'])->public()
            ->alias(LoggerInterface::class, 'logger')->public()
            ->set(GatewayActorResolver::class)->autowire()->public()
            ->set(TokenVerifier::class)->autowire()->arg('$issuer', '%env(JWT_ISSUER)%')->arg('$audience', '%env(JWT_AUDIENCE)%')->public()
            ->set(SigningKeys::class)->factory([self::class, 'signingKeys'])
            ->args(['%env(JWT_PUBLIC_KEY_PEM)%', '%env(JWKS_URL)%', '%env(JWT_ISSUER)%', service('http_client'), service('cache.app')])
            ->set(SystemClock::class)
            ->alias(Clock::class, SystemClock::class)->public();
        $this->configurePersistence($container);
        $config = $this->getProjectDir().'/config/services.php';
        if (is_file($config)) {
            $container->import($config);
        }
    }

    /** A PEM (tests, development without Keycloak) or Keycloak's JWKS. */
    public static function signingKeys(string $pem, string $jwksUrl, string $issuer, HttpClientInterface $http, CacheItemPoolInterface $cache): SigningKeys
    {
        if (trim($pem) !== '') {
            return new PemKey(str_replace('\\n', "\n", $pem)); // a PEM in one env line keeps its line breaks as \n
        }

        return new JwksKeys($http, $cache, $jwksUrl !== '' ? $jwksUrl : rtrim($issuer, '/').'/protocol/openid-connect/certs');
    }

    /** Telemetry is set up from the environment once the kernel boots (in tests it stays off unless a test installs it). */
    public function boot(): void
    {
        parent::boot();
        if ($this->environment !== 'test') {
            Telemetry::setUpFromEnvironment($this->serviceName());
        }
    }

    private function configurePersistence(ContainerConfigurator $container): void
    {
        $container->services()->set(HandlerRegistry::class)->autowire()
            ->arg('$handlers', tagged_iterator('gnango.event_handler', 'type'))
            ->arg('$consumer', $this->serviceName())->public();
        $services = $container->services();
        $services->set(PeriodicJobs::class)->arg('$jobs', tagged_iterator('gnango.periodic_job'))->public();
        if ($this->persistent() && $this->environment !== 'test') {
            $services->set(Connection::class)->factory([ConnectionFactory::class, 'create'])->args(['%env(DATABASE_URL)%'])->lazy()->public()
                ->set(DbalInbox::class)->autowire()
                ->alias(Inbox::class, DbalInbox::class)->public()
                ->set(DbalUnitOfWork::class)->autowire()
                ->alias(UnitOfWork::class, DbalUnitOfWork::class)->public()
                ->set(OutboxEventBus::class)->autowire()->arg('$source', $this->serviceName())
                ->alias(EventBus::class, OutboxEventBus::class)->public();

            return;
        }
        $services->set(InMemoryEventBus::class)
            ->alias(EventBus::class, InMemoryEventBus::class)->public()
            ->set(InMemoryUnitOfWork::class)
            ->alias(UnitOfWork::class, InMemoryUnitOfWork::class)->public()
            ->set(InMemoryInbox::class)
            ->alias(Inbox::class, InMemoryInbox::class)->public();
    }

    protected function build(ContainerBuilder $container): void
    {
        // the router logs every request with its full URL (query strings may hold personal data): the request span says it
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                if ($container->hasDefinition('router_listener')) {
                    $container->getDefinition('router_listener')->replaceArgument(3, null);
                }
            }
        });
        $container->registerForAutoconfiguration(PeriodicJob::class)->addTag('gnango.periodic_job');
        $container->registerAttributeForAutoconfiguration(
            AsEventHandler::class,
            static function (ChildDefinition $definition, AsEventHandler $attribute): void {
                $definition->addTag('gnango.event_handler', ['type' => $attribute->type]);
            },
        );
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('health', '/health')->controller(HealthController::class)->methods(['GET']);
        $interfaces = $this->getProjectDir().'/src/Interfaces';
        if (is_dir($interfaces)) {
            $routes->import($interfaces, 'attribute');
        }
    }

    public function getCacheDir(): string
    {
        return dirname($this->getProjectDir(), 2).'/var/cache/'.$this->serviceName().'/'.$this->environment;
    }

    public function getLogDir(): string
    {
        return dirname($this->getProjectDir(), 2).'/var/log/'.$this->serviceName();
    }
}
