<?php

declare(strict_types=1);

namespace OrgBox\SiteOps\Tools;

use OrgBox\SiteOps\Audit\AuditLogger;
use OrgBox\SiteOps\Catalog\SkuConversionGateway;
use OrgBox\SiteOps\Config\Settings;
use OrgBox\SiteOps\Mcp\Tool;
use OrgBox\SiteOps\Mcp\ToolException;
use OrgBox\SiteOps\Mcp\ToolRegistry;

/** Безопасное одноразовое преобразование простого товара в связанные SKU. */
final class SkuConversionToolset
{
    public function __construct(private SkuConversionGateway $gateway, private Settings $settings, private AuditLogger $audit)
    {
    }

    public function registerAll(ToolRegistry $registry): void
    {
        $id = ['type' => 'integer', 'minimum' => 1];
        $offer = [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'color' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'price' => ['type' => 'number', 'minimum' => 0],
                'currency' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$'],
                'quantity' => ['type' => 'number', 'minimum' => 0],
                'photo_prefix' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
            ],
            'required' => ['name', 'color', 'price', 'currency', 'quantity', 'photo_prefix'],
        ];
        $registry->register(new Tool(
            'product_convert_to_offers',
            'Преобразовать простой товар Bitrix в товар с торговыми предложениями и создать связанные SKU. Требуются явные цена и остаток каждого SKU; сумма остатков должна совпадать с текущим остатком родителя. Фото распределяются по photo_prefix без повторной загрузки. Сначала используйте dry_run.',
            [
                'type' => 'object',
                'properties' => [
                    'parent_iblock_id' => $id,
                    'parent_id' => $id,
                    'offers_iblock_id' => $id,
                    'offers' => ['type' => 'array', 'minItems' => 1, 'items' => $offer],
                    'dry_run' => ['type' => 'boolean'],
                ],
                'required' => ['parent_iblock_id', 'parent_id', 'offers_iblock_id', 'offers'],
            ],
            true,
            fn (array $args): array => $this->convert($args),
        ));
    }

    private function convert(array $args): array
    {
        if (!$this->settings->writesEnabled()) {
            throw new ToolException('Запись отключена: включите режим «чтение и запись».');
        }
        $parentIblockId = $this->id($args['parent_iblock_id'] ?? null, 'parent_iblock_id');
        $parentId = $this->id($args['parent_id'] ?? null, 'parent_id');
        $offersIblockId = $this->id($args['offers_iblock_id'] ?? null, 'offers_iblock_id');
        if (!in_array($parentIblockId, $this->settings->allowedIblocks(), true) || !in_array($offersIblockId, $this->settings->allowedIblocks(), true)) {
            throw new ToolException('Оба инфоблока должны быть в allow-list разрешённых для записи.');
        }
        if (!is_array($args['offers'] ?? null) || $args['offers'] === []) {
            throw new ToolException('Нужен непустой список offers.');
        }
        $snapshot = $this->gateway->inspect($parentIblockId, $parentId, $offersIblockId);
        $linkProperty = $this->property($snapshot['offer_properties'] ?? [], 'CML2_LINK');
        $colorProperty = $this->property($snapshot['offer_properties'] ?? [], 'COLOR_REF');
        $photoProperty = $this->property($snapshot['offer_properties'] ?? [], 'MORE_PHOTO');
        if ($linkProperty === null || $linkProperty['type'] !== 'E' || $linkProperty['multiple']) {
            throw new ToolException('Инфоблок SKU должен содержать одиночное свойство CML2_LINK типа привязка к элементу.');
        }
        if ($colorProperty === null || !in_array($colorProperty['type'], ['S', 'L'], true) || $colorProperty['multiple']) {
            throw new ToolException('Инфоблок SKU должен содержать одиночное свойство COLOR_REF типа строка или список.');
        }
        if ($photoProperty === null || $photoProperty['type'] !== 'F' || !$photoProperty['multiple']) {
            throw new ToolException('Инфоблок SKU должен содержать множественное файловое свойство MORE_PHOTO.');
        }
        $planOffers = [];
        $names = [];
        $colors = [];
        $sum = 0.0;
        foreach ($args['offers'] as $raw) {
            if (!is_array($raw)) throw new ToolException('Каждый SKU должен быть объектом.');
            foreach (['name', 'color', 'currency', 'photo_prefix'] as $key) if (!is_string($raw[$key] ?? null) || trim($raw[$key]) === '') throw new ToolException('В каждом SKU обязателен ' . $key . '.');
            if (!is_numeric($raw['price'] ?? null) || (float) $raw['price'] < 0 || !is_numeric($raw['quantity'] ?? null) || (float) $raw['quantity'] < 0) throw new ToolException('Цена и остаток SKU должны быть неотрицательными числами.');
            $name = trim($raw['name']);
            $color = trim($raw['color']);
            if (isset($names[$name]) || isset($colors[$color])) throw new ToolException('Названия и цвета SKU должны быть уникальными.');
            $names[$name] = true;
            $colors[$color] = true;
            $files = $this->filesForPrefix($snapshot['parent']['element'], trim($raw['photo_prefix']));
            if ($files['main'] === null) throw new ToolException('Для SKU «' . $name . '» не найдено главное фото с суффиксом _01.');
            if ($files['all'] === []) throw new ToolException('Для SKU «' . $name . '» не найдены фото.');
            $quantity = (float) $raw['quantity'];
            $sum += $quantity;
            $planOffers[] = ['name' => $name, 'color' => $color, 'price' => (float) $raw['price'], 'currency' => strtoupper(trim($raw['currency'])), 'quantity' => $quantity, 'main_photo_id' => $files['main']['id'], 'more_photo_ids' => array_values(array_filter(array_map(static fn (array $file): int => (int) $file['id'], $files['all']), static fn (int $id): bool => $id !== (int) $files['main']['id']))];
        }
        $parentQuantity = (float) $snapshot['parent']['product']['quantity'];
        if (abs($sum - $parentQuantity) > 0.000001) throw new ToolException('Сумма остатков SKU (' . $sum . ') должна в точности распределить остаток родителя (' . $parentQuantity . ').');
        if ((int) $snapshot['parent']['product']['type'] === 3 && count($snapshot['offers']) > 0) {
            throw new ToolException('Товар уже имеет торговые предложения; повторное создание дублей запрещено.');
        }
        $plan = ['parent_iblock_id' => $parentIblockId, 'parent_id' => $parentId, 'offers_iblock_id' => $offersIblockId, 'offers' => $planOffers, 'snapshot' => $snapshot];
        if (!empty($args['dry_run'])) {
            $this->audit->log('product.convert_to_offers', ['parent_id' => $parentId, 'offers' => count($planOffers), 'result' => 'dry_run']);
            return ['dry_run' => true, 'parent_id' => $parentId, 'current_quantity' => $parentQuantity, 'planned_quantity' => $sum, 'offers' => $planOffers, 'parent_photos_after' => ['preview' => null, 'detail' => null, 'more' => []]];
        }
        try {
            $this->gateway->convert($plan);
            $verification = $this->gateway->verify($plan);
            $this->audit->log('product.convert_to_offers', ['parent_id' => $parentId, 'offers' => count($planOffers), 'verified' => $verification['verified'], 'result' => $verification['verified'] ? 'success' : 'failed']);
            return $verification + ['parent_id' => $parentId];
        } catch (\Throwable $exception) {
            $this->audit->log('product.convert_to_offers', ['parent_id' => $parentId, 'offers' => count($planOffers), 'result' => 'failed']);
            throw new ToolException('Преобразование отменено и откат выполнен: ' . $exception->getMessage());
        }
    }

    /** @return array{main:?array<string,mixed>,all:list<array<string,mixed>>} */
    private function filesForPrefix(array $element, string $prefix): array
    {
        $files = [];
        foreach ([$element['detail_picture'] ?? null, $element['preview_picture'] ?? null] as $file) {
            if (is_array($file) && $this->matches($file, $prefix)) $files[(int) $file['id']] = $file;
        }
        foreach (($element['properties']['MORE_PHOTO'] ?? []) as $file) {
            if (is_array($file) && $this->matches($file, $prefix)) $files[(int) $file['id']] = $file;
        }
        $files = array_values($files);
        usort($files, static fn (array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));
        $main = null;
        foreach ($files as $file) if (preg_match('/_01(?:\.[^.]+)?$/i', (string) pathinfo((string) $file['name'], PATHINFO_FILENAME))) { $main = $file; break; }
        if ($main === null && $files !== []) { $main = $files[0]; }
        return ['main' => $main, 'all' => $files];
    }

    private function matches(array $file, string $prefix): bool
    {
        $name = strtolower((string) ($file['name'] ?? ''));
        $src = strtolower((string) ($file['src'] ?? ''));
        return str_starts_with($name, strtolower($prefix)) || str_contains($src, strtolower($prefix));
    }

    /** @param list<array<string,mixed>> $properties */
    private function property(array $properties, string $code): ?array
    {
        foreach ($properties as $property) if (($property['code'] ?? '') === $code) return $property;
        return null;
    }

    private function id(mixed $value, string $name): int
    {
        if (is_string($value) && ctype_digit($value)) $value = (int) $value;
        if (!is_int($value) || $value < 1) throw new ToolException($name . ' должен быть положительным целым числом.');
        return $value;
    }
}
