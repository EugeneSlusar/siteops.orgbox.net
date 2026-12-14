<?php

declare(strict_types=1);

use OrgBox\SiteOps\Aspro\AsproSettingsGateway;
use OrgBox\SiteOps\Config\Settings;
use OrgBox\SiteOps\Mcp\McpServer;
use OrgBox\SiteOps\Mcp\ToolRegistry;
use OrgBox\SiteOps\Tools\AsproSettingsToolset;
use Tests\Support\ArrayOptionStore;
use Tests\Support\MemoryAudit;

final class FakeAsproSettingsGateway implements AsproSettingsGateway
{
    public array $values = [
        'CONTACTS_PHONE' => '+7 000 000-00-00',
        'CONTACTS_PHONE_ONE' => '+7 000 000-00-00',
        'CONTACTS_EMAIL' => '<a href="mailto:info@example.ru">info@example.ru</a>',
        'FOOTER_EMAIL' => 'info@example.ru',
        'CONTACTS_ADDRESS' => 'г. Москва',
        'FOOTER_ADDRESS' => 'г. Москва',
        'SOCIAL_TELEGRAM' => '',
        'SOCIAL_WHATS' => '',
    ];
    public int $cacheClears = 0;
    public function list(string $siteId, ?string $query, ?array $keys): array
    {
        $keys ??= array_keys($this->values);
        $result = [];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $this->values)) throw new RuntimeException('unknown');
            if ($query !== null && $query !== '' && !str_contains(mb_strtolower($key), mb_strtolower($query))) continue;
            $result[] = ['key' => $key, 'title' => $key, 'value' => $this->values[$key], 'writable' => true];
        }
        return $result;
    }
    public function update(string $siteId, array $changes): void { foreach ($changes as $key => $value) $this->values[$key] = $value; }
    public function values(string $siteId, array $keys): array { return array_intersect_key($this->values, array_flip($keys)); }
    public function clearCache(): void { $this->cacheClears++; }
}

function asproServer(FakeAsproSettingsGateway $gateway, array $options = []): array
{
    $settings = new Settings(new ArrayOptionStore(['mode' => 'readwrite'] + $options));
    $audit = new MemoryAudit();
    $registry = new ToolRegistry();
    (new AsproSettingsToolset($gateway, $settings, $audit))->registerAll($registry);
    return [new McpServer($registry, true, '1.0.0'), $audit];
}

test('Aspro: list возвращает только безопасный allow-list и не исполняет HTML', function (): void {
    [$server, $audit] = asproServer(new FakeAsproSettingsGateway());
    $result = callTool($server, 'aspro_settings_list', ['site_id' => 's2']);
    assertSame(false, $result['isError']);
    assertSame('s2', $result['data']['site_id']);
    assertContains('<a href=', $result['data']['settings'][2]['value']);
    assertSame('aspro.settings.read', $audit->entries[0][0]);
});

test('Aspro: dry_run показывает before/after и не пишет', function (): void {
    $gateway = new FakeAsproSettingsGateway();
    [$server] = asproServer($gateway);
    $result = callTool($server, 'aspro_settings_update', ['site_id' => 's2', 'changes' => ['CONTACTS_PHONE' => '+7 (926) 601-77-21'], 'dry_run' => true]);
    assertSame(true, $result['data']['dry_run']);
    assertSame('+7 000 000-00-00', $result['data']['changes']['CONTACTS_PHONE']['before']);
    assertSame('+7 (926) 601-77-21', $result['data']['changes']['CONTACTS_PHONE']['after']);
    assertSame('+7 000 000-00-00', $gateway->values['CONTACTS_PHONE']);
});

test('Aspro: реальная запись перечитывается и очищает кеш', function (): void {
    $gateway = new FakeAsproSettingsGateway();
    [$server] = asproServer($gateway);
    $result = callTool($server, 'aspro_settings_update', ['changes' => ['CONTACTS_EMAIL' => 'selfmadecure.ru@yandex.ru'], 'dry_run' => false]);
    assertSame(true, $result['data']['verified']);
    assertSame('selfmadecure.ru@yandex.ru', $gateway->values['CONTACTS_EMAIL']);
    assertSame(1, $gateway->cacheClears);
});

test('Aspro: запрещены чужой сайт, ключ вне allow-list и HTML в значениях', function (): void {
    [$server] = asproServer(new FakeAsproSettingsGateway());
    assertSame(true, callTool($server, 'aspro_settings_list', ['site_id' => 's1'])['isError']);
    assertSame(true, callTool($server, 'aspro_settings_update', ['changes' => ['ROBOKASSA_PASSWORD' => 'x']])['isError']);
    assertSame(true, callTool($server, 'aspro_settings_update', ['changes' => ['CONTACTS_EMAIL' => '<script>alert(1)</script>']])['isError']);
});
