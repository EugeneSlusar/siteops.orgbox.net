<?php

declare(strict_types=1);

namespace OrgBox\SiteOps\Aspro;

interface AsproSettingsGateway
{
    /** @param list<string>|null $keys @return list<array<string,mixed>> */
    public function list(string $siteId, ?string $query, ?array $keys): array;

    /** @param array<string,string> $changes */
    public function update(string $siteId, array $changes): void;

    /** @param list<string> $keys @return array<string,string> */
    public function values(string $siteId, array $keys): array;

    public function clearCache(): void;
}
