<?php

declare(strict_types=1);

namespace OrgBox\SiteOps\Catalog;

use Bitrix\Main\Loader;
use OrgBox\SiteOps\Iblock\BitrixIblockGateway;
use RuntimeException;

/** Конвертация простого товара в SKU через штатные CIBlock/Catalog API. */
final class BitrixSkuConversionGateway implements SkuConversionGateway
{
    public function __construct(private BitrixIblockGateway $iblocks)
    {
    }

    public function inspect(int $parentIblockId, int $parentId, int $offersIblockId): array
    {
        $this->catalog();
        $parent = $this->iblocks->getElement($parentId);
        if ($parent === null || (int) $parent['iblock_id'] !== $parentIblockId) {
            throw new RuntimeException('Родительский товар не найден в указанном инфоблоке.');
        }
        $product = $this->iblocks->getProduct($parentId);
        if ($product === null) {
            throw new RuntimeException('Родительский элемент не является товаром каталога.');
        }
        $offerProperties = $this->properties($offersIblockId);
        $link = $this->property($offerProperties, 'CML2_LINK');
        $color = $this->property($offerProperties, 'COLOR_REF');
        if ($link === null || $link['type'] !== 'E' || $link['multiple']) {
            throw new RuntimeException('В инфоблоке SKU свойство CML2_LINK не является одиночным привязанным свойством.');
        }
        if ($color === null || !in_array($color['type'], ['S', 'L'], true) || $color['multiple']) {
            throw new RuntimeException('В инфоблоке SKU нужно одиночное свойство COLOR_REF типа строка или список.');
        }
        $offers = [];
        if (class_exists('\\CCatalogSKU')) {
            $rows = \CCatalogSKU::getOffersList([$parentId], 0, [], ['ID', 'IBLOCK_ID', 'NAME', 'ACTIVE', 'IBLOCK_SECTION_ID']);
            foreach (($rows[$parentId] ?? []) as $row) {
                $element = $this->iblocks->getElement((int) $row['ID']);
                $offerProduct = $this->iblocks->getProduct((int) $row['ID']);
                $offers[] = ['id' => (int) $row['ID'], 'element' => $element, 'product' => $offerProduct];
            }
        }

        return [
            'parent' => ['element' => $parent, 'product' => $product],
            'offers_iblock_id' => $offersIblockId,
            'offer_properties' => $offerProperties,
            'offers' => $offers,
        ];
    }

    public function convert(array $plan): void
    {
        $this->catalog();
        $connection = \Bitrix\Main\Application::getConnection();
        $connection->startTransaction();
        try {
            $parentId = (int) $plan['parent_id'];
            $parentIblockId = (int) $plan['parent_iblock_id'];
            $offersIblockId = (int) $plan['offers_iblock_id'];
            $link = $this->property($this->properties($offersIblockId), 'CML2_LINK');
            if ($link === null) {
                throw new RuntimeException('Не найдено свойство CML2_LINK.');
            }
            $this->ensureCatalogLink($parentIblockId, $offersIblockId, (int) $link['id']);
            $parent = $plan['snapshot']['parent']['element'];
            $parentProduct = $plan['snapshot']['parent']['product'];
            $created = [];
            foreach ($plan['offers'] as $offer) {
                $fields = [
                    'IBLOCK_ID' => $offersIblockId,
                    'NAME' => $offer['name'],
                    'ACTIVE' => $parent['active'] ? 'Y' : 'N',
                    'IBLOCK_SECTION_ID' => (int) $parent['section_id'] > 0 ? (int) $parent['section_id'] : false,
                ];
                $element = new \CIBlockElement();
                $id = (int) $element->Add($fields);
                if ($id <= 0) {
                    throw new RuntimeException('Не удалось создать SKU: ' . $element->LAST_ERROR);
                }
                $created[] = $id;
                $fileArray = \CFile::GetFileArray((int) $offer['main_photo_id']);
                $path = \CFile::GetPath((int) $offer['main_photo_id']);
                $serverPath = $_SERVER['DOCUMENT_ROOT'] . $path;
                $updateArray = [
                    'tmp_name' => $serverPath,
                    'name' => $fileArray['name'] ?? 'photo.jpg',
                    'type' => $fileArray['type'] ?? 'image/jpeg',
                    'size' => $fileArray['size'] ?? 0,
                ];
                $update = new \CIBlockElement();
                if (!$update->Update($id, [
                    'DETAIL_PICTURE' => $updateArray,
                    'PREVIEW_PICTURE' => $updateArray,
                ])) {
                    throw new RuntimeException('Не удалось сохранить картинки SKU: ' . $update->LAST_ERROR);
                }
                $properties = ['CML2_LINK' => $parentId, 'COLOR_REF' => $offer['color']];
                if ($offer['more_photo_ids'] !== []) {
                    $properties['MORE_PHOTO'] = $offer['more_photo_ids'];
                }
                \CIBlockElement::SetPropertyValuesEx($id, $offersIblockId, $properties);
                if (!\CCatalogProduct::Add(['ID' => $id, 'TYPE' => 4, 'QUANTITY' => $offer['quantity']])) {
                    throw new RuntimeException('Не удалось создать запись catalog для SKU ' . $id . '.');
                }
                $this->setBasePrice($id, (float) $offer['price'], (string) $offer['currency']);
            }
            $parentElement = new \CIBlockElement();
            if (!$parentElement->Update($parentId, ['DETAIL_PICTURE' => ['del' => 'Y'], 'PREVIEW_PICTURE' => ['del' => 'Y']])) {
                throw new RuntimeException('Не удалось очистить фото родительского товара: ' . $parentElement->LAST_ERROR);
            }
            $morePhoto = $this->property($this->properties($parentIblockId), 'MORE_PHOTO');
            if ($morePhoto !== null) {
                $parentElement = $this->iblocks->getElement($parentId);
                $ids = [];
                foreach (($parentElement['properties']['MORE_PHOTO'] ?? []) as $file) {
                    if (is_array($file) && isset($file['id'])) {
                        $ids[] = (int) $file['id'];
                    }
                }
                if ($ids !== []) {
                    \CIBlockElement::SetPropertyValuesEx($parentId, $parentIblockId, ['MORE_PHOTO' => ['del' => $ids]]);
                }
            }
            $totalQuantity = array_sum(array_column($plan['offers'], 'quantity'));
            $parentUpdate = ['TYPE' => 3, 'QUANTITY' => $totalQuantity];
            if (!\CCatalogProduct::Update($parentId, $parentUpdate)) {
                throw new RuntimeException('Не удалось изменить тип родительского товара: ' . $this->catalogError());
            }
            foreach (($parentProduct['stores'] ?? []) as $storeId => $store) {
                $row = \CCatalogStoreProduct::GetList([], ['PRODUCT_ID' => $parentId, 'STORE_ID' => (int) $storeId], false, false, ['ID'])->Fetch();
                if ($row && !\CCatalogStoreProduct::Update((int) $row['ID'], ['AMOUNT' => 0])) {
                    throw new RuntimeException('Не удалось обнулить остаток родительского товара на складе.');
                }
            }
            $connection->commitTransaction();
        } catch (\Throwable $exception) {
            $connection->rollbackTransaction();
            throw $exception;
        }
    }

    public function verify(array $plan): array
    {
        $snapshot = $this->inspect((int) $plan['parent_iblock_id'], (int) $plan['parent_id'], (int) $plan['offers_iblock_id']);
        $parentProduct = $snapshot['parent']['product'];
        $parentElement = $snapshot['parent']['element'];
        $parentPhotosCleared = ($parentElement['preview_picture'] ?? null) === null
            && ($parentElement['detail_picture'] ?? null) === null
            && ($parentElement['properties']['MORE_PHOTO'] ?? []) === [];
        $verified = (int) $parentProduct['type'] === 3
            && abs((float) $parentProduct['quantity']) < 0.000001
            && $parentPhotosCleared
            && count($snapshot['offers']) === count($plan['offers']);
        $actualOffers = [];
        foreach ($snapshot['offers'] as $existing) {
            $element = $existing['element'];
            $product = $existing['product'];
            $actualOffers[] = ['id' => $existing['id'], 'name' => $element['name'] ?? '', 'color' => $element['properties']['COLOR_REF'] ?? null, 'link' => $element['properties']['CML2_LINK'] ?? null, 'quantity' => $product['quantity'] ?? null, 'prices' => $product['prices'] ?? [], 'main_photo_id' => $element['detail_picture']['id'] ?? null, 'more_photo_ids' => array_values(array_filter(array_map(static fn ($f): ?int => is_array($f) ? (int) ($f['id'] ?? 0) : null, $element['properties']['MORE_PHOTO'] ?? [])))];
        }
        foreach ($plan['offers'] as $expected) {
            $found = null;
            foreach ($actualOffers as $actual) {
                if ($actual['name'] === $expected['name'] && $actual['color'] === $expected['color']) {
                    $found = $actual;
                    break;
                }
            }
            $basePrice = null;
            foreach ($found['prices'] ?? [] as $price) {
                if ((int) ($price['type_id'] ?? 0) > 0 && ($price['quantity_from'] ?? null) === null && ($price['quantity_to'] ?? null) === null) {
                    $basePrice = $price;
                    break;
                }
            }
            if ($found === null
                || (int) ($found['link'] ?? 0) !== (int) $plan['parent_id']
                || (float) $found['quantity'] !== (float) $expected['quantity']
                || (int) $found['main_photo_id'] !== (int) $expected['main_photo_id']
                || $found['more_photo_ids'] !== $expected['more_photo_ids']
                || $basePrice === null
                || abs((float) $basePrice['price'] - (float) $expected['price']) > 0.000001
                || (string) $basePrice['currency'] !== (string) $expected['currency']) {
                $verified = false;
            }
        }
        return ['verified' => $verified, 'parent' => ['product_type' => $parentProduct['type'], 'quantity' => $parentProduct['quantity'], 'photos' => ['preview' => $snapshot['parent']['element']['preview_picture'], 'detail' => $snapshot['parent']['element']['detail_picture'], 'more' => $snapshot['parent']['element']['properties']['MORE_PHOTO'] ?? []]], 'offers' => $actualOffers];
    }

    /** @return list<array<string,mixed>> */
    private function properties(int $iblockId): array
    {
        return $this->iblocks->getProperties($iblockId);
    }

    /** @param list<array<string,mixed>> $properties */
    private function property(array $properties, string $code): ?array
    {
        foreach ($properties as $property) if ($property['code'] === $code) return $property;
        return null;
    }

    private function setBasePrice(int $id, float $price, string $currency): void
    {
        foreach ($this->iblocks->listPriceTypes() as $type) {
            if ($type['base'] && !\CPrice::SetBasePrice($id, $price, $currency !== '' ? $currency : 'RUB')) {
                throw new RuntimeException('Не удалось записать базовую цену SKU: ' . $this->catalogError());
            }
        }
    }

    private function ensureCatalogLink(int $parentIblockId, int $offersIblockId, int $linkPropertyId): void
    {
        // Связь инфоблоков товаров и SKU хранится в ORM-таблице CatalogIblockTable со стороны инфоблока SKU.
        // Прямой SQL к b_catalog_iblock не используем: работаем через стандартный D7 API.
        $existing = \Bitrix\Catalog\CatalogIblockTable::getById($offersIblockId)->fetch();
        $fields = [
            'IBLOCK_ID' => $offersIblockId,
            'PRODUCT_IBLOCK_ID' => $parentIblockId,
            'SKU_PROPERTY_ID' => $linkPropertyId,
        ];
        if ($existing) {
            $result = \Bitrix\Catalog\CatalogIblockTable::update($offersIblockId, $fields);
        } else {
            $result = \Bitrix\Catalog\CatalogIblockTable::add($fields);
        }
        if (!$result->isSuccess()) {
            throw new \RuntimeException('Не удалось настроить связь инфоблоков товара и SKU: ' . implode('; ', $result->getErrorMessages()));
        }
    }

    private function catalog(): void
    {
        if (!Loader::includeModule('catalog')) throw new RuntimeException('Модуль торгового каталога недоступен.');
        if (!Loader::includeModule('iblock')) throw new RuntimeException('Модуль инфоблоков недоступен.');
    }

    private function catalogError(): string
    {
        $exception = $GLOBALS['APPLICATION']->GetException();
        return is_object($exception) ? (string) $exception->GetString() : 'причина не указана';
    }
}
