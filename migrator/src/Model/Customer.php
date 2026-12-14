<?php

declare(strict_types=1);

namespace Cmk\Migrator\Model;

final readonly class Customer
{
    public function __construct(
        public string $sourceId,
        public string $email,
        public string $firstName,
        public string $lastName,
        public ?string $phone,
        public bool $acceptsMarketing,
        public ?Address $defaultAddress,
        public string $group,
    ) {
    }
}
