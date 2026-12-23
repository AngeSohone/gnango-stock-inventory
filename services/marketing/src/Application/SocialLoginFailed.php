<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

/** The network refused the code (expired, already used) or answered with an error. */
final class SocialLoginFailed extends \RuntimeException
{
}
