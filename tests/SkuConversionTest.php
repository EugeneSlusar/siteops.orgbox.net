<?php

declare(strict_types=1);

use OrgBox\SiteOps\Catalog\SkuConversionGateway;
use OrgBox\SiteOps\Config\Settings;
use OrgBox\SiteOps\Mcp\McpServer;
use OrgBox\SiteOps\Mcp\ToolRegistry;
use OrgBox\SiteOps\Tools\SkuConversionToolset;
use Tests\Support\ArrayOptionStore;
use Tests\Support\MemoryAudit;

final class FakeSkuConversionGateway implements SkuConversionGateway
{
    public array $state;
    public bool $fail = false;

    public function __construct()
    {
        $files = static fn (int $id, string $name): array => ['id' => $id, 'name' => $name, 'src' => '/upload/' . $id, 'width' => 100, 'height' => 100, 'size' => 10];
        $this->state = [
            'parent' => [
                'element' => ['id' => 1510, 'iblock_id' => 62, 'name' => 'Педикюрная тёрка SELFMADECURE', 'active' => true, 'section_id' => 7, 'detail_picture' => null, 'preview_picture' => null, 'properties' => ['MORE_PHOTO' => [$files(1, 'Foot_File_Black_01.jpg'), $files(2, 'Foot_File_Black_02.jpg'), $files(3, 'Foot_File_White_01.jpg'), $files(4, 'Foot_File_White_02.jpg')]]],
                'product' => ['type' => 1, 'quantity' => 581.0, 'prices' => [['type_id' => 1, 'price' => 5500.0, 'currency' => 'RUB']], 'stores' => [], 'offers' => []],
            ],
            'offers' => [],
            'offer_properties' => [
                ['code' => 'CML2_LINK', 'type' => 'E', 'multiple' => false],
                ['code' => 'COLOR_REF', 'type' => 'S', 'multiple' => false],
                ['code' => 'MORE_PHOTO', 'type' => 'F', 'multiple' => true],
            ],
        ];
    }

    public function inspect(int $parentIblockId, int $parentId, int $offersIblockId): array { return $this->state; }
    public function convert(array $plan): void
    {
        if ($this->fail) throw new RuntimeException('сбой тестовой записи');
        $this->state['parent']['product']['type'] = 3;
        $this->state['parent']['product']['quantity'] = 0.0;
        $this->state['parent']['element']['properties']['MORE_PHOTO'] = [];
        foreach ($plan['offers'] as $index => $offer) {
            $id = 200 + $index;
            $this->state['offers'][] = [
                'id' => $id,
                'element' => [
                    'id' => $id,
                    'name' => $offer['name'],
                    'properties' => [
                        'COLOR_REF' => $offer['color'],
                        'CML2_LINK' => 1510,
                        'MORE_PHOTO' => array_map(static fn (int $fileId): array => ['id' => $fileId], $offer['more_photo_ids']),
                    ],
                    'detail_picture' => ['id' => $offer['main_photo_id']],
                ],
                'product' => [
                    'type' => 4,
                    'quantity' => $offer['quantity'],
                    'prices' => [[
                        'type_id' => 1,
                        'price' => $offer['price'],
                        'currency' => $offer['currency'],
                    ]],
                ],
            ];
        }
    }
    public function verify(array $plan): array
    {
        $verified = $this->state['parent']['product']['type'] === 3 && $this->state['parent']['product']['quantity'] === 0.0 && count($this->state['offers']) === count($plan['offers']);
        return ['verified' => $verified, 'parent' => ['product_type' => $this->state['parent']['product']['type'], 'quantity' => $this->state['parent']['product']['quantity']], 'offers' => $this->state['offers']];
    }
}

function skuConversionServer(FakeSkuConversionGateway $gateway, array $options = []): array
{
    $settings = new Settings(new ArrayOptionStore(['mode' => 'readwrite', 'allowed_iblocks' => '62,65'] + $options));
    $audit = new MemoryAudit();
    $registry = new ToolRegistry();
    (new SkuConversionToolset($gateway, $settings, $audit))->registerAll($registry);
    return [new McpServer($registry, true, '1.0.0'), $audit];
}

test('SKU: dry_run требует явное распределение 581 и показывает фото без записи', function (): void {
    $gateway = new FakeSkuConversionGateway();
    [$server] = skuConversionServer($gateway);
    $result = callTool($server, 'product_convert_to_offers', ['parent_iblock_id' => 62, 'parent_id' => 1510, 'offers_iblock_id' => 65, 'offers' => [
        ['name' => 'Педикюрная тёрка SELFMADECURE — чёрная', 'color' => 'Чёрный', 'price' => 5500, 'currency' => 'RUB', 'quantity' => 300, 'photo_prefix' => 'Foot_File_Black_'],
        ['name' => 'Педикюрная тёрка SELFMADECURE — белая', 'color' => 'Белый', 'price' => 5500, 'currency' => 'RUB', 'quantity' => 281, 'photo_prefix' => 'Foot_File_White_'],
    ], 'dry_run' => true]);
    assertSame(false, $result['isError']);
    assertSame(true, $result['data']['dry_run']);
    assertSame(581, $result['data']['planned_quantity']);
    assertSame(1, $result['data']['offers'][0]['main_photo_id']);
    assertSame(3, $result['data']['offers'][1]['main_photo_id']);
    assertSame(0, count($gateway->state['offers']));
});

test('SKU: запись создаёт два предложения и проверяет результат', function (): void {
    $gateway = new FakeSkuConversionGateway();
    [$server] = skuConversionServer($gateway);
    $args = ['parent_iblock_id' => 62, 'parent_id' => 1510, 'offers_iblock_id' => 65, 'offers' => [
        ['name' => 'Чёрная', 'color' => 'Чёрный', 'price' => 5500, 'currency' => 'RUB', 'quantity' => 300, 'photo_prefix' => 'Foot_File_Black_'],
        ['name' => 'Белая', 'color' => 'Белый', 'price' => 5500, 'currency' => 'RUB', 'quantity' => 281, 'photo_prefix' => 'Foot_File_White_'],
    ]];
    $result = callTool($server, 'product_convert_to_offers', $args);
    assertSame(false, $result['isError']);
    assertSame(true, $result['data']['verified']);
    assertSame(3, $gateway->state['parent']['product']['type']);
    assertSame(2, count($gateway->state['offers']));
});

test('SKU: повторный запуск и неверный остаток отклоняются без дублей', function (): void {
    $gateway = new FakeSkuConversionGateway();
    [$server] = skuConversionServer($gateway);
    $base = ['parent_iblock_id' => 62, 'parent_id' => 1510, 'offers_iblock_id' => 65, 'offers' => [
        ['name' => 'Чёрная', 'color' => 'Чёрный', 'price' => 5500, 'currency' => 'RUB', 'quantity' => 300, 'photo_prefix' => 'Foot_File_Black_'],
        ['name' => 'Белая', 'color' => 'Белый', 'price' => 5500, 'currency' => 'RUB', 'quantity' => 281, 'photo_prefix' => 'Foot_File_White_'],
    ]];
    assertSame(false, callTool($server, 'product_convert_to_offers', $base)['isError']);
    $again = callTool($server, 'product_convert_to_offers', $base);
    assertSame(true, $again['isError']);
    assertSame(2, count($gateway->state['offers']));
    $bad = $base;
    $bad['offers'][1]['quantity'] = 280;
    assertSame(true, callTool($server, 'product_convert_to_offers', $bad)['isError']);
});

test('SKU: сбой записи возвращает безопасную ошибку', function (): void {
    $gateway = new FakeSkuConversionGateway();
    $gateway->fail = true;
    [$server] = skuConversionServer($gateway);
    $result = callTool($server, 'product_convert_to_offers', ['parent_iblock_id' => 62, 'parent_id' => 1510, 'offers_iblock_id' => 65, 'offers' => [
        ['name' => 'Чёрная', 'color' => 'Чёрный', 'price' => 5500, 'currency' => 'RUB', 'quantity' => 300, 'photo_prefix' => 'Foot_File_Black_'],
        ['name' => 'Белая', 'color' => 'Белый', 'price' => 5500, 'currency' => 'RUB', 'quantity' => 281, 'photo_prefix' => 'Foot_File_White_'],
    ]]);
    assertSame(true, $result['isError']);
    assertContains('откат', $result['text']);
});

test('SKU: неверное свойство связи отклоняется до записи', function (): void {
    $gateway = new FakeSkuConversionGateway();
    $gateway->state['offer_properties'][0]['type'] = 'S';
    [$server] = skuConversionServer($gateway);
    $result = callTool($server, 'product_convert_to_offers', [
        'parent_iblock_id' => 62, 'parent_id' => 1510, 'offers_iblock_id' => 65,
        'offers' => [['name' => 'Чёрная', 'color' => 'Чёрный', 'price' => 5500, 'currency' => 'RUB', 'quantity' => 581, 'photo_prefix' => 'Foot_File_Black_']],
    ]);
    assertSame(true, $result['isError']);
    assertSame([], $gateway->state['offers']);
});
