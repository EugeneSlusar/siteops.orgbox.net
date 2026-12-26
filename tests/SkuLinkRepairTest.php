<?php

declare(strict_types=1);

use OrgBox\SiteOps\Catalog\SkuLinkRepairGateway;
use OrgBox\SiteOps\Config\Settings;
use OrgBox\SiteOps\Mcp\McpServer;
use OrgBox\SiteOps\Mcp\ToolRegistry;
use OrgBox\SiteOps\Tools\SkuLinkRepairToolset;
use Tests\Support\ArrayOptionStore;
use Tests\Support\MemoryAudit;

function skuLinkRepairServer(array $options = []): array
{
    $gateway = new class implements SkuLinkRepairGateway {
        public int $reads = 0;
        public int $writes = 0;
        public function prepare(int $p, int $id, int $o, int $link, array $ids): array { $this->reads++; return ['before' => ['SKU_PROPERTY_ID' => 0]]; }
        public function apply(array $plan): array { $this->writes++; return ['verified' => true]; }
    };
    $settings = new Settings(new ArrayOptionStore($options + ['mode' => 'readwrite', 'allowed_iblocks' => '62,65']));
    $registry = new ToolRegistry();
    $audit = new MemoryAudit();
    (new SkuLinkRepairToolset($gateway, $settings, $audit))->registerAll($registry);
    return [new McpServer($registry, $settings->writesEnabled(), 'test'), $gateway, $audit];
}

function skuLinkRepairArgs(): array
{
    return ['parent_iblock_id' => 62, 'parent_id' => 1510, 'offers_iblock_id' => 65, 'link_property_id' => 1229, 'offer_ids' => [1530, 1531]];
}

test('SKU repair: defaults to preview and only explicit false writes', function (): void {
    [$server, $gateway] = skuLinkRepairServer();
    assertSame(true, callTool($server, 'product_sku_link_repair', skuLinkRepairArgs())['data']['dry_run']);
    assertSame(0, $gateway->writes);
    assertSame(true, callTool($server, 'product_sku_link_repair', skuLinkRepairArgs() + ['dry_run' => false])['data']['verified']);
    assertSame(1, $gateway->writes);
});

test('SKU repair: requires write mode and both allowlisted iblocks', function (): void {
    foreach ([['mode' => 'readonly'], ['allowed_iblocks' => '62'], ['allowed_iblocks' => '65'], ['allowed_iblocks' => '', 'read_all_iblocks' => 'Y']] as $options) {
        [$server, $gateway] = skuLinkRepairServer($options);
        assertSame(true, callTool($server, 'product_sku_link_repair', skuLinkRepairArgs() + ['dry_run' => false])['isError']);
        assertSame(0, $gateway->reads);
        assertSame(0, $gateway->writes);
    }
});

test('SKU repair: rejects invalid or unbounded inputs before reading', function (): void {
    foreach ([['link_property_id' => 0], ['offer_ids' => []], ['offer_ids' => [1, 1]], ['offer_ids' => range(1, 51)], ['offer_ids' => ['1530']], ['dry_run' => 'false'], ['sql' => 'anything']] as $invalid) {
        [$server, $gateway] = skuLinkRepairServer();
        assertSame(true, callTool($server, 'product_sku_link_repair', array_replace(skuLinkRepairArgs(), $invalid))['isError']);
        assertSame(0, $gateway->reads);
    }
});

test('SKU repair: transactional adapter verification and rollback', function (): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/sku-link-repair.php') . ' 2>&1', $output, $status);
    assertSame(0, $status, implode("\n", $output));
    assertContains('OK', implode("\n", $output));
});

test('product_get: free offers, empty SKU and service types are distinct', function (): void {
    [$server, $gateway] = toolsetServer();
    foreach ([5 => 'free_offer', 6 => 'empty_with_offers', 7 => 'service'] as $type => $name) {
        $gateway->products[10]['type'] = $type;
        assertSame($name, callTool($server, 'product_get', ['id' => 10])['data']['product_type']);
    }
});
