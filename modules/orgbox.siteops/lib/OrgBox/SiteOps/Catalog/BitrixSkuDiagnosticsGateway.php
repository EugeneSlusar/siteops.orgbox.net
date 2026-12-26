<?php

declare(strict_types=1);

namespace OrgBox\SiteOps\Catalog;

use Bitrix\Catalog\CatalogIblockTable;
use Bitrix\Catalog\PriceTable;
use Bitrix\Catalog\ProductTable;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use OrgBox\SiteOps\Mcp\ToolException;

/** No mutation APIs, arbitrary PHP/SQL, customer data or module configuration. */
final class BitrixSkuDiagnosticsGateway implements SkuDiagnosticsGateway
{
    public function inspect(int $parentIblockId, int $parentId, int $offersIblockId, array $offerIds): array
    {
        if (!Loader::includeModule('iblock') || !Loader::includeModule('catalog')) throw new ToolException('Не доступны модули iblock/catalog.');
        $parent = $this->element($parentIblockId, $parentId);
        $offers = [];
        // Validate every element's scope before reading product or property data.
        foreach ($offerIds as $id) $offers[$id] = $this->element($offersIblockId, $id);
        $registration = $this->registration($offersIblockId);
        $linkId = (int) ($registration['SKU_PROPERTY_ID'] ?? 0);
        $properties = [];
        $iterator = \CIBlockProperty::GetList(['ID' => 'ASC'], ['IBLOCK_ID' => $offersIblockId]);
        while ($property = $iterator->Fetch()) {
            if ((int) $property['ID'] !== $linkId && !in_array($property['CODE'], ['CML2_LINK', 'COLOR_REF'], true)) continue;
            $item = array_intersect_key($property, array_flip(['ID', 'IBLOCK_ID', 'CODE', 'NAME', 'ACTIVE', 'PROPERTY_TYPE', 'USER_TYPE', 'MULTIPLE', 'LINK_IBLOCK_ID']));
            // Directory settings only; never return arbitrary user-type configuration.
            $settings = $property['USER_TYPE_SETTINGS'] ?? [];
            if (is_string($settings) && $settings !== '') $settings = @unserialize($settings, ['allowed_classes' => false]);
            $item['directory_table'] = is_array($settings) ? ($settings['TABLE_NAME'] ?? null) : null;
            $properties[] = $item;
        }
        $findings = [];
        if (!$registration || (int) $registration['PRODUCT_IBLOCK_ID'] !== $parentIblockId) $findings[] = 'offers_catalog_parent_mismatch';
        $registeredProperty = array_values(array_filter($properties, static fn (array $p): bool => (int) $p['ID'] === $linkId));
        if (!$registeredProperty) {
            $findings[] = 'registered_link_property_missing';
        } else {
            $p = $registeredProperty[0];
            if ($p['PROPERTY_TYPE'] !== 'E' || $p['MULTIPLE'] !== 'N' || $p['ACTIVE'] !== 'Y' || (int) $p['LINK_IBLOCK_ID'] !== $parentIblockId) {
                $findings[] = 'registered_link_property_settings_mismatch';
            }
        }
        foreach ($offers as $id => &$offer) {
            $offer['product'] = $this->product($id);
            $offer['properties'] = [];
            foreach ($properties as $p) {
                $values = [];
                $iterator = \CIBlockElement::GetProperty($offersIblockId, $id, ['id' => 'asc'], ['ID' => (int) $p['ID']]);
                while ($row = $iterator->Fetch()) $values[] = $row['VALUE'];
                $offer['properties'][] = ['id' => (int) $p['ID'], 'code' => $p['CODE'], 'values' => $values];
            }
            $offer['resolved_parent'] = \CCatalogSKU::GetProductInfo($id, $offersIblockId) ?: null;
            if ((int) ($offer['resolved_parent']['ID'] ?? 0) !== $parentId || (int) ($offer['resolved_parent']['IBLOCK_ID'] ?? 0) !== $parentIblockId) {
                $findings[] = 'offer_' . $id . '_parent_not_resolved';
            }
            if (($offer['product']['TYPE'] ?? null) !== ProductTable::TYPE_OFFER) $findings[] = 'offer_' . $id . '_type_not_offer';
        }
        unset($offer);
        $parent['product'] = $this->product($parentId);
        if (($parent['product']['TYPE'] ?? null) !== ProductTable::TYPE_SKU) $findings[] = 'parent_type_not_sku';
        return [
            'read_only' => true,
            'versions' => ['main' => ModuleManager::getVersion('main'), 'catalog' => ModuleManager::getVersion('catalog'), 'aspro.max' => ModuleManager::getVersion('aspro.max'), 'orgbox.siteops' => ModuleManager::getVersion('orgbox.siteops')],
            'type_constants' => ['TYPE_PRODUCT' => ProductTable::TYPE_PRODUCT, 'TYPE_SET' => ProductTable::TYPE_SET, 'TYPE_SKU' => ProductTable::TYPE_SKU, 'TYPE_OFFER' => ProductTable::TYPE_OFFER, 'TYPE_FREE_OFFER' => ProductTable::TYPE_FREE_OFFER, 'TYPE_EMPTY_SKU' => ProductTable::TYPE_EMPTY_SKU, 'TYPE_SERVICE' => ProductTable::TYPE_SERVICE],
            'catalog_registration' => ['parent' => $this->registration($parentIblockId), 'offers' => $registration],
            'sku_api' => ['by_parent_iblock' => \CCatalogSKU::GetInfoByProductIBlock($parentIblockId) ?: null, 'by_offers_iblock' => \CCatalogSKU::GetInfoByOfferIBlock($offersIblockId) ?: null],
            'offer_properties' => $properties,
            'parent' => $parent,
            'offers' => array_values($offers),
            'findings' => $findings,
            'limitations' => ['Only explicitly requested offers inspected.', 'No save/recalculation performed; event handlers and order usage not inspected.'],
        ];
    }

    private function element(int $iblockId, int $id): array
    {
        $row = \CIBlockElement::GetList([], ['IBLOCK_ID' => $iblockId, 'ID' => $id, 'CHECK_PERMISSIONS' => 'N'], false, ['nTopCount' => 1], ['ID', 'IBLOCK_ID', 'NAME', 'ACTIVE', 'ACTIVE_FROM', 'ACTIVE_TO'])->Fetch();
        if (!$row) throw new ToolException('Элемент не найден в указанном инфоблоке: ' . $id . '.');
        return array_intersect_key($row, array_flip(['ID', 'IBLOCK_ID', 'NAME', 'ACTIVE', 'ACTIVE_FROM', 'ACTIVE_TO']));
    }

    private function registration(int $iblockId): ?array
    {
        return CatalogIblockTable::getList(['filter' => ['=IBLOCK_ID' => $iblockId], 'select' => ['IBLOCK_ID', 'PRODUCT_IBLOCK_ID', 'SKU_PROPERTY_ID']])->fetch() ?: null;
    }

    private function product(int $id): ?array
    {
        $row = ProductTable::getList(['filter' => ['=ID' => $id], 'select' => ['ID', 'TYPE', 'QUANTITY', 'QUANTITY_RESERVED', 'AVAILABLE', 'QUANTITY_TRACE', 'CAN_BUY_ZERO']])->fetch();
        if (!$row) return null;
        $row['TYPE'] = (int) $row['TYPE'];
        $row['prices'] = PriceTable::getList(['filter' => ['=PRODUCT_ID' => $id], 'select' => ['ID', 'CATALOG_GROUP_ID', 'PRICE', 'CURRENCY', 'QUANTITY_FROM', 'QUANTITY_TO'], 'order' => ['ID' => 'ASC'], 'limit' => 101])->fetchAll();
        $row['prices_truncated'] = count($row['prices']) > 100;
        $row['prices'] = array_slice($row['prices'], 0, 100);
        return $row;
    }
}
