<?php

declare(strict_types=1);

namespace OrgBox\SiteOps\Catalog;

interface SkuLinkRepairGateway
{
    public function prepare(int $parentIblockId, int $parentId, int $offersIblockId, int $linkPropertyId, array $offerIds): array;
    public function apply(array $plan): array;
}
