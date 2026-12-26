<?php

declare(strict_types=1);

namespace OrgBox\SiteOps\Tools;

use OrgBox\SiteOps\Audit\AuditLogger;
use OrgBox\SiteOps\Catalog\SkuLinkRepairGateway;
use OrgBox\SiteOps\Config\Settings;
use OrgBox\SiteOps\Mcp\Tool;
use OrgBox\SiteOps\Mcp\ToolException;
use OrgBox\SiteOps\Mcp\ToolRegistry;

final class SkuLinkRepairToolset
{
    public function __construct(private SkuLinkRepairGateway $gateway, private Settings $settings, private AuditLogger $audit) {}

    public function registerAll(ToolRegistry $registry): void
    {
        $id = ['type' => 'integer', 'minimum' => 1];
        $registry->register(new Tool('product_sku_link_repair',
            'Восстановить нулевой SKU_PROPERTY_ID существующей связи каталогов и адресно пересчитать состояние указанных связанных предложений и родителя штатным API. Сначала dry_run (по умолчанию true). Не создаёт SKU, не меняет цены, фото, цвет или остатки предложений; служебный остаток родителя может стать 0 по правилам Bitrix. Требуется согласование изменения настройки всего инфоблока.',
            ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                'parent_iblock_id' => $id, 'parent_id' => $id, 'offers_iblock_id' => $id, 'link_property_id' => $id,
                'offer_ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'uniqueItems' => true, 'items' => $id],
                'dry_run' => ['type' => 'boolean', 'default' => true],
            ], 'required' => ['parent_iblock_id', 'parent_id', 'offers_iblock_id', 'link_property_id', 'offer_ids']],
            true, fn (array $a): array => $this->repair($a)));
    }

    private function repair(array $args): array
    {
        if (!$this->settings->writesEnabled()) throw new ToolException('Режим только чтение.');
        if (array_diff(array_keys($args), ['parent_iblock_id', 'parent_id', 'offers_iblock_id', 'link_property_id', 'offer_ids', 'dry_run'])) throw new ToolException('Неизвестный параметр.');
        foreach (['parent_iblock_id', 'parent_id', 'offers_iblock_id', 'link_property_id'] as $key) {
            if (!is_int($args[$key] ?? null) || $args[$key] < 1) throw new ToolException('Ожидается положительный целый ' . $key . '.');
        }
        foreach (['parent_iblock_id', 'offers_iblock_id'] as $key) {
            if (!in_array($args[$key], $this->settings->allowedIblocks(), true)) throw new ToolException('Инфоблок не разрешён для записи.');
        }
        $ids = $args['offer_ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || count($ids) < 1 || count($ids) > 50) throw new ToolException('Ожидается от 1 до 50 ID предложений.');
        foreach ($ids as $id) if (!is_int($id) || $id < 1) throw new ToolException('Неверный ID предложения.');
        if (count(array_unique($ids)) !== count($ids)) throw new ToolException('ID предложений повторяются.');
        if (isset($args['dry_run']) && !is_bool($args['dry_run'])) throw new ToolException('dry_run должен быть boolean.');
        $plan = $this->gateway->prepare($args['parent_iblock_id'], $args['parent_id'], $args['offers_iblock_id'], $args['link_property_id'], $ids);
        if (($args['dry_run'] ?? true) === true) return ['dry_run' => true, 'plan' => $plan];
        $this->audit->log('sku.link.repair.before', $plan);
        $result = $this->gateway->apply($plan);
        $this->audit->log('sku.link.repair.after', ['parent_id' => $args['parent_id'], 'verified' => $result['verified']]);
        return $result;
    }
}
