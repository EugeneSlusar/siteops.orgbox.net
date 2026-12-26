<?php

declare(strict_types=1);

use OrgBox\SiteOps\Catalog\SkuDiagnosticsGateway;
use OrgBox\SiteOps\Config\Settings;
use OrgBox\SiteOps\Mcp\McpServer;
use OrgBox\SiteOps\Mcp\ToolRegistry;
use OrgBox\SiteOps\Tools\SkuDiagnosticsToolset;
use Tests\Support\ArrayOptionStore;

function skuDiagnosticsServer(array $options = []): array
{
    $gateway = new class implements SkuDiagnosticsGateway {
        public array $calls = [];
        public function inspect(int $parentIblockId, int $parentId, int $offersIblockId, array $offerIds): array
        {
            $this->calls[] = func_get_args();
            return ['read_only' => true, 'parent' => ['TYPE' => 1], 'offers' => [['TYPE' => 5]]];
        }
    };
    $registry = new ToolRegistry();
    (new SkuDiagnosticsToolset($gateway, new Settings(new ArrayOptionStore($options + ['mode' => 'readonly', 'allowed_iblocks' => '62,65', 'read_all_iblocks' => 'N']))))->registerAll($registry);
    return [new McpServer($registry, false, 'test'), $gateway, $registry];
}

function skuDiagnosticsArgs(): array
{
    return ['parent_iblock_id' => 62, 'parent_id' => 1510, 'offers_iblock_id' => 65, 'offer_ids' => [1530, 1531, 1534]];
}

test('SKU diagnostics: available in read-only mode and preserves numeric types', function (): void {
    [$server, $gateway] = skuDiagnosticsServer();
    $result = callTool($server, 'product_sku_diagnostics', skuDiagnosticsArgs());
    assertSame(false, $result['isError']);
    assertSame(5, $result['data']['offers'][0]['TYPE']);
    assertSame([[62, 1510, 65, [1530, 1531, 1534]]], $gateway->calls);
});

test('SKU diagnostics: denies either iblock before gateway access', function (): void {
    foreach (['62', '65', ''] as $allowed) {
        [$server, $gateway] = skuDiagnosticsServer(['allowed_iblocks' => $allowed]);
        $result = callTool($server, 'product_sku_diagnostics', skuDiagnosticsArgs());
        assertSame(true, $result['isError']);
        assertSame([], $gateway->calls);
    }
});

test('SKU diagnostics: respects explicit read-all setting', function (): void {
    [$server] = skuDiagnosticsServer(['allowed_iblocks' => '', 'read_all_iblocks' => 'Y']);
    assertSame(false, callTool($server, 'product_sku_diagnostics', skuDiagnosticsArgs())['isError']);
});

test('SKU diagnostics: rejects invalid IDs, excessive batches and execution parameters', function (): void {
    foreach ([
        ['parent_id' => '1510'], ['parent_id' => 0], ['offer_ids' => []],
        ['offer_ids' => [1530, 1530]], ['offer_ids' => ['1530']],
        ['offer_ids' => range(1, 51)], ['offer_ids' => ['id' => 1530]],
        ['sql' => 'SELECT 1'], ['recalculate' => true],
    ] as $invalid) {
        [$server, $gateway] = skuDiagnosticsServer();
        assertSame(true, callTool($server, 'product_sku_diagnostics', array_replace(skuDiagnosticsArgs(), $invalid))['isError']);
        assertSame([], $gateway->calls);
    }
});

test('SKU diagnostics: Bitrix adapter detects broken and valid links without mutation APIs', function (): void {
    $output = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/sku-diagnostics.php') . ' 2>&1', $output, $status);
    assertSame(0, $status, implode("\n", $output));
    assertContains('OK', implode("\n", $output));
});
