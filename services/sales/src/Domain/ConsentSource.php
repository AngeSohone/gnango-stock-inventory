<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

enum ConsentSource: string
{
    case SHOP = 'shop'; // the owner or a seller recorded that the customer agreed (in person, by phone)
    case CHECKOUT = 'checkout'; // ticked on the payment page
    case REPLY = 'reply'; // answered the opt-in message on WhatsApp
}
