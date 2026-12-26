<?php

declare(strict_types=1);

namespace OrgBox\SiteOps\Catalog;

use Bitrix\Catalog\Product\Sku;
use Bitrix\Main\Application;
use OrgBox\SiteOps\Mcp\ToolException;

final class BitrixSkuLinkRepairGateway implements SkuLinkRepairGateway
{
    public function __construct(private SkuDiagnosticsGateway $diagnostics) {}

    public function prepare(int $parentIblockId, int $parentId, int $offersIblockId, int $linkPropertyId, array $offerIds): array
    {
        $before = $this->diagnostics->inspect($parentIblockId, $parentId, $offersIblockId, $offerIds);
        $registration = $before['catalog_registration']['offers'];
        if (!$registration || (int) $registration['PRODUCT_IBLOCK_ID'] !== $parentIblockId) throw new ToolException('Связь с родительским каталогом отсутствует или отличается.');
        if (!in_array((int) $registration['SKU_PROPERTY_ID'], [0, $linkPropertyId], true)) throw new ToolException('Замена существующей ненулевой привязки запрещена.');
        $properties = array_values(array_filter($before['offer_properties'], static fn (array $p): bool => (int) $p['ID'] === $linkPropertyId));
        $p = $properties[0] ?? null;
        if (!$p || $p['CODE'] !== 'CML2_LINK' || $p['PROPERTY_TYPE'] !== 'E' || $p['USER_TYPE'] !== 'SKU' || $p['ACTIVE'] !== 'Y' || $p['MULTIPLE'] !== 'N' || (int) $p['LINK_IBLOCK_ID'] !== $parentIblockId) throw new ToolException('Неверные настройки свойства SKU.');
        if (!$before['parent']['product']) throw new ToolException('Нет записи родителя в торговом каталоге.');
        if ($before['parent']['product']['prices_truncated']) throw new ToolException('Слишком много цен для полного снимка.');
        foreach ($before['offers'] as $offer) {
            if (!$offer['product']) throw new ToolException('Нет записи предложения в торговом каталоге.');
            if ($offer['product']['prices_truncated']) throw new ToolException('Слишком много цен для полного снимка.');
            $values = [];
            foreach ($offer['properties'] as $property) if ($property['id'] === $linkPropertyId) $values = $property['values'];
            if (count($values) !== 1 || (int) $values[0] !== $parentId) throw new ToolException('Предложение не привязано к указанному родителю: ' . $offer['ID']);
        }
        // Parent recalculation affects its complete offer set, so require an exhaustive explicit list.
        $actualIds = [];
        $rows = \CIBlockElement::GetList([], ['IBLOCK_ID' => $offersIblockId, 'PROPERTY_' . $linkPropertyId => $parentId, 'CHECK_PERMISSIONS' => 'N'], false, ['nTopCount' => 51], ['ID']);
        while ($row = $rows->Fetch()) $actualIds[] = (int) $row['ID'];
        $expectedIds = $offerIds;
        sort($actualIds);
        sort($expectedIds);
        if ($actualIds !== $expectedIds) throw new ToolException('Список предложений отличается от всех фактических связей родителя.');
        return [
            'parent_iblock_id' => $parentIblockId, 'parent_id' => $parentId,
            'offers_iblock_id' => $offersIblockId, 'link_property_id' => $linkPropertyId, 'offer_ids' => $offerIds,
            'before' => $before,
            'registration_change' => ['before' => (int) $registration['SKU_PROPERTY_ID'], 'after' => $linkPropertyId],
            'recalculation' => 'Native Bitrix availability/type calculation; parent quantity/flags may be normalized. Offer quantities and all prices must remain unchanged.',
        ];
    }

    public function apply(array $plan): array
    {
        $connection = Application::getConnection();
        $connection->startTransaction();
        try {
            $current = $this->prepare($plan['parent_iblock_id'], $plan['parent_id'], $plan['offers_iblock_id'], $plan['link_property_id'], $plan['offer_ids']);
            if ($current['before'] !== $plan['before']) throw new ToolException('Данные изменились после подготовки операции.');
            if (!\CCatalog::Update($plan['offers_iblock_id'], ['PRODUCT_IBLOCK_ID' => $plan['parent_iblock_id'], 'SKU_PROPERTY_ID' => $plan['link_property_id']])) throw new ToolException('Штатный API отклонил изменение связи.');
            foreach ($plan['offer_ids'] as $id) {
                if (!Sku::updateAvailable($id, $plan['offers_iblock_id'])) throw new ToolException('Не удалось пересчитать предложение.');
            }
            if (!Sku::updateAvailable($plan['parent_id'], $plan['parent_iblock_id'])) throw new ToolException('Не удалось пересчитать родителя.');
            $after = $this->diagnostics->inspect($plan['parent_iblock_id'], $plan['parent_id'], $plan['offers_iblock_id'], $plan['offer_ids']);
            if ($after['findings'] !== []) throw new ToolException('Проверка типов и связей не прошла; изменения отменены.');
            if ($after['parent']['product']['prices'] !== $plan['before']['parent']['product']['prices']) throw new ToolException('Изменились цены родителя; операция отменена.');
            foreach ($after['offers'] as $index => $offer) {
                $old = $plan['before']['offers'][$index];
                foreach (['QUANTITY', 'QUANTITY_RESERVED', 'prices'] as $key) if ($offer['product'][$key] !== $old['product'][$key]) throw new ToolException('Изменились цены или остатки предложения; операция отменена.');
                if ($offer['properties'] !== $old['properties']) throw new ToolException('Изменились свойства предложения; операция отменена.');
            }
            $connection->commitTransaction();
            return ['verified' => true, 'before' => $plan['before'], 'after' => $after];
        } catch (\Throwable $e) {
            $connection->rollbackTransaction();
            \CCatalogSKU::ClearCache();
            \CCatalogProduct::ClearCache();
            \Bitrix\Catalog\CatalogIblockTable::cleanCache();
            throw $e;
        }
    }
}
