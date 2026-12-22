<?php

declare(strict_types=1);

namespace Gnango\Kernel\Event;

/** Something that happened, named in the past tense and versioned (`account.shop.created.v1`). */
interface DomainEvent
{
    /** CloudEvents `type`. */
    public function type(): string;

    /** CloudEvents `subject`: the id of the thing the event is about. */
    public function subject(): string;

    /** The shop the event belongs to (`shopid` extension), null for platform-level events. */
    public function shopId(): ?string;

    /** @return array<string, mixed> */
    public function data(): array;
}
