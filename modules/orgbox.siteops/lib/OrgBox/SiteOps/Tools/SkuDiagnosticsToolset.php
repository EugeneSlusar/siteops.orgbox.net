<?php

declare(strict_types=1);

namespace OrgBox\SiteOps\Tools;

use OrgBox\SiteOps\Catalog\SkuDiagnosticsGateway;
use OrgBox\SiteOps\Config\Settings;
use OrgBox\SiteOps\Mcp\Tool;
use OrgBox\SiteOps\Mcp\ToolException;
use OrgBox\SiteOps\Mcp\ToolRegistry;

final class SkuDiagnosticsToolset
{
    public function __construct(private SkuDiagnosticsGateway $gateway, private Settings $settings)
    {
    }

    public function registerAll(ToolRegistry $registry): void
    {
        $id = ['type' => 'integer', 'minimum' => 1];
        $registry->register(new Tool(
            'product_sku_diagnostics',
            'Диагностика SKU только для чтения: числовые типы, регистрация каталогов, свойства привязки и цвета, родитель по CCatalogSKU, цены и остатки. Передайте ID уже известных предложений, даже если Bitrix не видит связь. Без сохранения, пересчёта и очистки кеша.',
            ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                'parent_iblock_id' => $id,
                'parent_id' => $id,
                'offers_iblock_id' => $id,
                'offer_ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'uniqueItems' => true, 'items' => $id],
            ], 'required' => ['parent_iblock_id', 'parent_id', 'offers_iblock_id', 'offer_ids']],
            false,
            fn (array $args): array => $this->inspect($args),
        ));
    }

    private function inspect(array $args): array
    {
        if (array_diff(array_keys($args), ['parent_iblock_id', 'parent_id', 'offers_iblock_id', 'offer_ids'])) {
            throw new ToolException('Неизвестный параметр диагностики.');
        }
        foreach (['parent_iblock_id', 'parent_id', 'offers_iblock_id'] as $key) {
            if (!is_int($args[$key] ?? null) || $args[$key] < 1) throw new ToolException('Ожидается положительный целый ' . $key . '.');
        }
        $ids = $args['offer_ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || count($ids) < 1 || count($ids) > 50) throw new ToolException('Передайте от 1 до 50 ID предложений.');
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) throw new ToolException('ID предложения должен быть положительным целым.');
        }
        if (count(array_unique($ids)) !== count($ids)) throw new ToolException('ID предложений не должны повторяться.');
        foreach (['parent_iblock_id', 'offers_iblock_id'] as $key) {
            if (!$this->settings->canReadIblock($args[$key])) throw new ToolException('Чтение инфоблока запрещено настройками.');
        }
        return $this->gateway->inspect($args['parent_iblock_id'], $args['parent_id'], $args['offers_iblock_id'], $ids);
    }
}
