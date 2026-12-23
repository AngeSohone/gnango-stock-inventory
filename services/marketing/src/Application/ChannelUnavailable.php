<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

/** The platform has no working adapter for this channel (credentials missing, API refused). */
final class ChannelUnavailable extends \RuntimeException
{
}
