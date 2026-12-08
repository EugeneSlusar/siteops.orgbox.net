<?php

declare(strict_types=1);

namespace OrgBox\SiteOps\Catalog;

interface SkuConversionGateway
{
    /** @return array<string,mixed> */
    public function inspect(int $parentIblockId, int $parentId, int $offersIblockId): array;

    /** @param array<string,mixed> $plan */
    public function convert(array $plan): void;

    /** @param array<string,mixed> $plan @return array<string,mixed> */
    public function verify(array $plan): array;
}
