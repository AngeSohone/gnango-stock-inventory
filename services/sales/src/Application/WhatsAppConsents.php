<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Domain\ConsentSource;
use Gnango\Sales\Domain\Customer;
use Gnango\Sales\Domain\Phone;
use Gnango\Sales\Domain\SalesError;

/**
 * The customer's WhatsApp consent: the shop records it, asks for it with a Meta-approved message, and the customer's answer (or STOP)
 * on WhatsApp settles it. Marketing messages go only to a customer whose consent is `granted`; a refusal or a STOP is kept so nobody
 * asks or messages them again. Consent is per shop (each shop has its own customer record).
 */
final readonly class WhatsAppConsents
{
    public const ENGLISH = ['GH', 'NG', 'GB', 'US', 'KE']; // the templates exist in French and English

    public function __construct(
        private CustomerRepository $customers,
        private ShopRepository $shops,
        private WhatsAppMessenger $messenger,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /** The shop records what the customer told them (in person, by phone), or that they stopped. */
    public function set(Actor $actor, string $customerId, bool $granted): Customer
    {
        $actor->require(Permission::CUSTOMERS_WRITE);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $customerId, $granted): Customer {
            $customer = $this->customers->get($shopId, $customerId, lock: true) ?? throw new NotFound('customer not found');
            $now = $this->clock->now();
            $changed = $granted ? $customer->agreeWhatsApp(ConsentSource::SHOP, $now) : $customer->refuseWhatsApp($now, stop: true);
            if ($changed) {
                $this->customers->save($customer);
                $this->events->publish($customer->pullEvents());
            }

            return $customer;
        });
    }

    /** Sends the opt-in message (a template approved by Meta): the customer answers Yes or No on WhatsApp. */
    public function request(Actor $actor, string $customerId): Customer
    {
        $actor->require(Permission::CUSTOMERS_WRITE);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $customerId): Customer {
            $customer = $this->customers->get($shopId, $customerId, lock: true);
            $shop = $this->shops->get($shopId);
            if ($customer === null || $shop === null) {
                throw new NotFound('customer not found');
            }
            if (!$customer->canBeAskedForWhatsApp()) {
                throw new SalesError('this customer already answered', 'CONSENT_NOT_ASKABLE', ['state' => $customer->consent->value]);
            }
            // first: a message that was not sent is not recorded as asked
            $this->messenger->sendOptIn($customer->phone, $shop->name, $customer->id, in_array($shop->country, self::ENGLISH, true) ? 'en' : 'fr');
            $customer->requestWhatsAppConsent($this->clock->now());
            $this->customers->save($customer);
            $this->events->publish($customer->pullEvents());

            return $customer;
        });
    }

    /**
     * The webhook: yes / no to the opt-in message (bound to one customer by the button payload), or STOP (any customer record of that
     * phone number, in every shop).
     *
     * @param list<array{phone: string, answer: string, customer_id: ?string}> $replies
     */
    public function handleReplies(array $replies): int
    {
        $applied = 0;
        foreach ($replies as $reply) {
            try {
                $phone = Phone::normalise($reply['phone'], null);
            } catch (SalesError) {
                continue;
            }
            $applied += $this->apply($reply, $phone);
        }

        return $applied;
    }

    /** @param array{phone: string, answer: string, customer_id: ?string} $reply */
    private function apply(array $reply, string $phone): int
    {
        $targets = $this->unitOfWork->system(function () use ($reply, $phone): array {
            if ($reply['answer'] === 'stop') {
                return array_map(static fn (Customer $c): array => [$c->shopId, $c->id], $this->customers->samePerson($phone));
            }
            $id = (string) $reply['customer_id'];
            $found = Ids::isValid($id) ? $this->customers->anyById($id) : null;

            return $found !== null && $found->phone === $phone ? [[$found->shopId, $found->id]] : [];
        });
        $count = 0;
        foreach ($targets as [$shopId, $customerId]) {
            $count += $this->unitOfWork->transactional($shopId, function () use ($shopId, $customerId, $reply): int {
                $customer = $this->customers->get($shopId, $customerId, lock: true);
                if ($customer === null) {
                    return 0;
                }
                $now = $this->clock->now();
                // only an answer to a request we sent: an unsolicited "yes" is not consent
                $asked = $customer->consent->value === 'requested';
                $changed = match ($reply['answer']) {
                    'yes' => $asked && $customer->agreeWhatsApp(ConsentSource::REPLY, $now),
                    'no' => $asked && $customer->refuseWhatsApp($now),
                    default => $customer->refuseWhatsApp($now, stop: true),
                };
                if (!$changed) {
                    return 0;
                }
                $this->customers->save($customer);
                $this->events->publish($customer->pullEvents());

                return 1;
            });
        }

        return $count;
    }
}
