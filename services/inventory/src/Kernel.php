<?php

declare(strict_types=1);

namespace Gnango\Inventory;

use Gnango\Kernel\Http\ServiceKernel;

final class Kernel extends ServiceKernel
{
    protected function serviceName(): string
    {
        return 'inventory';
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
