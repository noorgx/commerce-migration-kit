<?php

declare(strict_types=1);

namespace Cmk\Migrator\Model;

final readonly class Address
{
    public function __construct(
        public string $firstName,
        public string $lastName,
        public string $street1,
        public ?string $street2,
        public string $city,
        public ?string $region,
        public ?string $regionCode,
        public string $postcode,
        public string $countryCode,
        public ?string $phone,
        public ?string $company,
    ) {
    }
}
