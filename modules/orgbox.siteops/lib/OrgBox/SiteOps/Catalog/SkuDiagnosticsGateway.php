<?php

declare(strict_types=1);

namespace OrgBox\SiteOps\Catalog;

interface SkuDiagnosticsGateway
{
    /** Read only. Elements must be scoped to the supplied iblocks before returning data. */
    public function inspect(int $parentIblockId, int $parentId, int $offersIblockId, array $offerIds): array;
}
