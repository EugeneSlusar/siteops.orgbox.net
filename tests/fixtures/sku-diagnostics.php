<?php

declare(strict_types=1);

// Isolated Bitrix read API contract doubles. No write APIs exist in this fixture.
namespace Bitrix\Main {
    class Loader { public static function includeModule($name) { return true; } }
    class ModuleManager { public static function getVersion($name) { return 'test'; } }
}
namespace Bitrix\Catalog {
    class CatalogIblockTable {
        public static function getList($args) {
            $id = $args['filter']['=IBLOCK_ID'];
            return new \Rows([['IBLOCK_ID' => $id, 'PRODUCT_IBLOCK_ID' => $id === 65 ? 62 : 0, 'SKU_PROPERTY_ID' => $id === 65 ? 777 : 0]]);
        }
    }
    class ProductTable {
        public const TYPE_PRODUCT = 1, TYPE_SET = 2, TYPE_SKU = 3, TYPE_OFFER = 4, TYPE_FREE_OFFER = 5, TYPE_EMPTY_SKU = 6, TYPE_SERVICE = 7;
        public static function getList($args) {
            $id = $args['filter']['=ID'];
            $GLOBALS['product_reads']++;
            return new \Rows([['ID' => $id, 'TYPE' => $id === 1510 ? ($GLOBALS['valid'] ? '3' : '1') : ($GLOBALS['valid'] ? '4' : '5')]]);
        }
    }
    class PriceTable {
        public static function getList($args) {
            return new \Rows([['ID' => 1, 'CATALOG_GROUP_ID' => 1, 'PRICE' => '5500', 'CURRENCY' => 'RUB']]);
        }
    }
}
namespace {
    require __DIR__ . '/../bootstrap.php';
    class Rows {
        public function __construct(private array $rows) {}
        public function fetch() { return array_shift($this->rows) ?? false; }
        public function fetchAll() { return $this->rows; }
    }
    class CIBlockElement {
        public static function GetList($order, $filter, $group, $nav, $select) {
            $id = $filter['ID'];
            $iblock = $id === 1510 ? 62 : 65;
            return new Rows($iblock === $filter['IBLOCK_ID'] ? [['ID' => $id, 'IBLOCK_ID' => $iblock, 'NAME' => 'test', 'ACTIVE' => 'Y']] : []);
        }
        public static function GetProperty($iblock, $id, $order, $filter) {
            return new Rows([['VALUE' => $filter['ID'] === 778 ? 'OHWG7F6r' : '1510']]);
        }
    }
    class CIBlockProperty {
        public static function GetList($order, $filter) {
            return new Rows([
                ['ID' => $GLOBALS['valid'] ? 777 : 999, 'IBLOCK_ID' => 65, 'CODE' => 'CML2_LINK', 'NAME' => 'Parent', 'ACTIVE' => 'Y', 'PROPERTY_TYPE' => 'E', 'USER_TYPE' => 'SKU', 'MULTIPLE' => 'N', 'LINK_IBLOCK_ID' => 62],
                ['ID' => 778, 'IBLOCK_ID' => 65, 'CODE' => 'COLOR_REF', 'NAME' => 'Color', 'ACTIVE' => 'Y', 'PROPERTY_TYPE' => 'S', 'USER_TYPE' => 'directory', 'MULTIPLE' => 'N', 'LINK_IBLOCK_ID' => 0, 'USER_TYPE_SETTINGS' => serialize(['TABLE_NAME' => 'max_color_reference', 'SECRET' => 'do not expose'])],
            ]);
        }
    }
    class CCatalogSKU {
        public static function GetProductInfo($id, $iblock) { return $GLOBALS['valid'] ? ['ID' => 1510, 'IBLOCK_ID' => 62] : false; }
        public static function GetInfoByProductIBlock($id) { return ['IBLOCK_ID' => 65, 'PRODUCT_IBLOCK_ID' => 62, 'SKU_PROPERTY_ID' => 777]; }
        public static function GetInfoByOfferIBlock($id) { return self::GetInfoByProductIBlock(62); }
    }
    $gateway = new \OrgBox\SiteOps\Catalog\BitrixSkuDiagnosticsGateway();
    $GLOBALS['product_reads'] = 0;
    $GLOBALS['valid'] = false;
    $broken = $gateway->inspect(62, 1510, 65, [1530, 1531]);
    assertSame(5, $broken['offers'][0]['product']['TYPE']);
    assertTrue(in_array('registered_link_property_missing', $broken['findings'], true));
    assertTrue(in_array('offer_1530_parent_not_resolved', $broken['findings'], true));
    assertSame('directory', $broken['offer_properties'][1]['USER_TYPE']);
    assertSame('max_color_reference', $broken['offer_properties'][1]['directory_table']);
    assertSame(false, str_contains(json_encode($broken), 'do not expose'));
    $GLOBALS['valid'] = true;
    assertSame([], $gateway->inspect(62, 1510, 65, [1530])['findings']);
    $GLOBALS['product_reads'] = 0;
    assertThrows(\OrgBox\SiteOps\Mcp\ToolException::class, fn () => $gateway->inspect(62, 1510, 65, [1510]));
    assertSame(0, $GLOBALS['product_reads']);
    echo "OK\n";
}
