<?php

declare(strict_types=1);

namespace B2BSubs;

use B2BSubs\Infrastructure\SubscriptionRepository;
use B2BSubs\Integration\Pricing;
use B2BSubs\Integration\ProductFields;
use B2BSubs\Integration\Renewals;
use B2BSubs\Integration\RestController;
use B2BSubs\Integration\Subscriptions;

/** Wires the plugin once; integrations get their dependencies through constructors. */
final class Container
{
    private ?SubscriptionRepository $repo = null;
    private ?Renewals $renewals = null;

    public function repo(): SubscriptionRepository
    {
        global $wpdb;
        return $this->repo ??= new SubscriptionRepository($wpdb);
    }

    public function renewals(): Renewals
    {
        return $this->renewals ??= new Renewals($this->repo());
    }

    public function boot(): void
    {
        (new Pricing())->register();
        (new ProductFields())->register();
        (new Subscriptions($this->repo()))->register();
        $this->renewals()->register();
        (new RestController($this->repo()))->register();
    }
}
