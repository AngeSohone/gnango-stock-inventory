<?php

declare(strict_types=1);

namespace Gnango\Marketing;

use Gnango\Kernel\Http\ServiceKernel;

final class Kernel extends ServiceKernel
{
    protected function serviceName(): string
    {
        return 'marketing';
    }

    protected function persistent(): bool
    {
        return true;
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__);
    }
}
