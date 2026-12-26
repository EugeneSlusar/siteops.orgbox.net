<?php

declare(strict_types=1);

namespace Bitrix\Main {
    class Application { public static function getConnection() { return $GLOBALS['connection']; } }
    class Loader { public static function includeModule($name) { return true; } }
}
namespace Bitrix\Catalog {
    class CatalogIblockTable { public static function cleanCache() {} }
}
namespace Bitrix\Catalog\Product {
    class Sku {
        public static function updateAvailable($id, $iblock) {
            $GLOBALS['recalculations'][] = $id;
            if ($GLOBALS['fail']) return false;
            $GLOBALS['types'][$id] = $id === 1510 ? 3 : 4;
            return true;
        }
    }
}
namespace {
    require __DIR__ . '/../bootstrap.php';
    class CCatalog {
        public static function Update($id, $fields) { $GLOBALS['link'] = $fields['SKU_PROPERTY_ID']; return true; }
    }
    class CCatalogSKU { public static function ClearCache() {} }
    class CCatalogProduct { public static function ClearCache() {} }
    class CIBlockElement {
        public static function GetList(...$args) {
            return new class {
                private array $rows = [['ID' => 1530], ['ID' => 1531]];
                public function Fetch() { return array_shift($this->rows) ?? false; }
            };
        }
    }
    class CIBlockProperty {
        public static function GetList(...$args) {
            return new class {
                private bool $done = false;
                public function Fetch() {
                    if ($this->done) return false;
                    $this->done = true;
                    return ['ID' => 1229, 'CODE' => 'CML2_LINK', 'NAME' => 'Parent', 'PROPERTY_TYPE' => 'E', 'MULTIPLE' => 'N', 'IS_REQUIRED' => 'N'];
                }
            };
        }
    }
    $GLOBALS['connection'] = new class {
        public int $commits = 0;
        public int $rollbacks = 0;
        private array $saved;
        public function startTransaction() { $this->saved = [$GLOBALS['link'], $GLOBALS['types']]; }
        public function commitTransaction() { $this->commits++; }
        public function rollbackTransaction() { [$GLOBALS['link'], $GLOBALS['types']] = $this->saved; $this->rollbacks++; }
    };
    $diagnostics = new class implements \OrgBox\SiteOps\Catalog\SkuDiagnosticsGateway {
        public bool $changePrices = false;
        public function inspect(int $parentIblockId, int $parentId, int $offersIblockId, array $ids): array {
            $product = static fn ($id) => ['TYPE' => $GLOBALS['types'][$id], 'QUANTITY' => '10', 'QUANTITY_RESERVED' => '0', 'prices' => [['PRICE' => '5500']], 'prices_truncated' => false];
            $offers = [];
            foreach ($ids as $id) $offers[] = ['ID' => $id, 'product' => $product($id), 'properties' => [['id' => 1229, 'values' => ['1510']]]];
            if ($this->changePrices && $GLOBALS['link'] === 1229) $offers[0]['product']['prices'] = [];
            return [
                'catalog_registration' => ['offers' => ['IBLOCK_ID' => 65, 'PRODUCT_IBLOCK_ID' => 62, 'SKU_PROPERTY_ID' => $GLOBALS['link']]],
                'offer_properties' => [['ID' => 1229, 'CODE' => 'CML2_LINK', 'PROPERTY_TYPE' => 'E', 'USER_TYPE' => 'SKU', 'ACTIVE' => 'Y', 'MULTIPLE' => 'N', 'LINK_IBLOCK_ID' => 62]],
                'parent' => ['product' => $product(1510)], 'offers' => $offers,
                'findings' => $GLOBALS['link'] === 1229 && $GLOBALS['types'] === [1510 => 3, 1530 => 4, 1531 => 4] ? [] : ['broken'],
            ];
        }
    };
    $reset = static function () {
        $GLOBALS['link'] = 0;
        $GLOBALS['types'] = [1510 => 1, 1530 => 5, 1531 => 5];
        $GLOBALS['recalculations'] = [];
        $GLOBALS['fail'] = false;
    };
    $reset();
    // Regression: getProperties must carry the ID actually consumed by conversion.
    $iblocks = new \OrgBox\SiteOps\Iblock\BitrixIblockGateway();
    assertSame(1229, $iblocks->getProperties(65)[0]['id']);
    $conversion = new \OrgBox\SiteOps\Catalog\BitrixSkuConversionGateway($iblocks);
    $method = new \ReflectionMethod($conversion, 'ensureCatalogLink');
    assertThrows(\RuntimeException::class, fn () => $method->invoke($conversion, 62, 65, 0));
    assertSame(0, $GLOBALS['link']);

    $gateway = new \OrgBox\SiteOps\Catalog\BitrixSkuLinkRepairGateway($diagnostics);
    $plan = $gateway->prepare(62, 1510, 65, 1229, [1530, 1531]);
    assertSame(0, $GLOBALS['link']);
    assertSame(true, $gateway->apply($plan)['verified']);
    assertSame([1530, 1531, 1510], $GLOBALS['recalculations']);
    assertSame(1, $GLOBALS['connection']->commits);
    assertThrows(\OrgBox\SiteOps\Mcp\ToolException::class, fn () => $gateway->prepare(62, 1510, 65, 1229, [1530]));
    $GLOBALS['link'] = 999;
    assertThrows(\OrgBox\SiteOps\Mcp\ToolException::class, fn () => $gateway->prepare(62, 1510, 65, 1229, [1530, 1531]));
    $reset();
    $plan = $gateway->prepare(62, 1510, 65, 1229, [1530, 1531]);
    $GLOBALS['fail'] = true;
    assertThrows(\OrgBox\SiteOps\Mcp\ToolException::class, fn () => $gateway->apply($plan));
    assertSame(0, $GLOBALS['link']);
    assertSame([1510 => 1, 1530 => 5, 1531 => 5], $GLOBALS['types']);
    $reset();
    $plan = $gateway->prepare(62, 1510, 65, 1229, [1530, 1531]);
    $diagnostics->changePrices = true;
    assertThrows(\OrgBox\SiteOps\Mcp\ToolException::class, fn () => $gateway->apply($plan));
    assertSame(0, $GLOBALS['link']);
    assertSame(2, $GLOBALS['connection']->rollbacks);
    echo "OK\n";
}
