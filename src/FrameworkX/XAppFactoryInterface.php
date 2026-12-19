<?php

declare(strict_types=1);

namespace Heptacom\HeptaConnect\Bridge\ShopwarePlatform\FrameworkX;

use FrameworkX\App;

interface XAppFactoryInterface
{
    /**
     * Create the Framework X app that serves the HEPTAconnect API routes.
     */
    public function factory(): App;
}
