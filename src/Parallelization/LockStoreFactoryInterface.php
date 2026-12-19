<?php

declare(strict_types=1);

namespace Heptacom\HeptaConnect\Bridge\ShopwarePlatform\Parallelization;

use Symfony\Component\Lock\PersistingStoreInterface;

interface LockStoreFactoryInterface
{
    /**
     * Create the store to persist locks in, configured by the given store options.
     */
    public function factory(array $options = []): PersistingStoreInterface;
}
