<?php

declare(strict_types=1);

namespace OrgBox\SiteOps\Aspro;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use RuntimeException;

/**
 * Безопасный адаптер Aspro Max для сайта s2.
 *
 * Источники:
 *  - CONTACTS_* и FOOTER_* — заранее перечисленные include-файлы конкретного сайта;
 *  - SOCIAL_TELEGRAM/SOCIAL_WHATS — site-scoped options модуля aspro.max в b_option.
 */
final class BitrixAsproSettingsGateway implements AsproSettingsGateway
{
    private const MODULE = 'aspro.max';
    private const DEFINITIONS = [
        'CONTACTS_PHONE' => ['title' => 'Телефон страницы контактов', 'kind' => 'file', 'path' => 'include/contacts-site-phone.php'],
        'CONTACTS_PHONE_ONE' => ['title' => 'Основной телефон страницы контактов', 'kind' => 'file', 'path' => 'include/contacts-site-phone-one.php'],
        'CONTACTS_EMAIL' => ['title' => 'E-mail страницы контактов', 'kind' => 'file', 'path' => 'include/contacts-site-email.php'],
        'FOOTER_EMAIL' => ['title' => 'E-mail футера', 'kind' => 'file', 'path' => 'include/footer/site-email.php'],
        'CONTACTS_ADDRESS' => ['title' => 'Адрес страницы контактов', 'kind' => 'file', 'path' => 'include/contacts-site-address.php'],
        'FOOTER_ADDRESS' => ['title' => 'Адрес футера', 'kind' => 'file', 'path' => 'include/top_page/site-address.php'],
        'SOCIAL_TELEGRAM' => ['title' => 'Telegram футера', 'kind' => 'option'],
        'SOCIAL_WHATS' => ['title' => 'WhatsApp футера', 'kind' => 'option'],
    ];

    public function __construct(private string $documentRoot)
    {
    }

    public function list(string $siteId, ?string $query, ?array $keys): array
    {
        $this->assertSite($siteId);
        $selected = $keys === null ? array_keys(self::DEFINITIONS) : $keys;
        $result = [];
        foreach ($selected as $key) {
            if (!isset(self::DEFINITIONS[$key])) {
                throw new RuntimeException('Настройка не входит в allow-list Aspro Max: ' . $key);
            }
            $definition = self::DEFINITIONS[$key];
            if ($query !== null && $query !== '' && !str_contains(mb_strtolower($key . ' ' . $definition['title']), mb_strtolower($query))) {
                continue;
            }
            $result[] = ['key' => $key, 'title' => $definition['title'], 'value' => $this->readValue($siteId, $definition), 'writable' => true];
        }
        return $result;
    }

    public function update(string $siteId, array $changes): void
    {
        $this->assertSite($siteId);
        $before = $this->values($siteId, array_keys($changes));
        try {
            foreach ($changes as $key => $value) {
                if (!isset(self::DEFINITIONS[$key])) {
                    throw new RuntimeException('Настройка не входит в allow-list Aspro Max: ' . $key);
                }
                $definition = self::DEFINITIONS[$key];
                if ($definition['kind'] === 'option') {
                    Option::set(self::MODULE, $key, $value, $siteId);
                    continue;
                }
                $path = $this->filePath($siteId, $definition['path']);
                if (!is_file($path) || is_link($path) || !is_writable($path)) {
                    throw new RuntimeException('Файл настройки недоступен для записи: ' . $definition['path']);
                }
                $tmp = $path . '.siteops-' . bin2hex(random_bytes(6));
                if (file_put_contents($tmp, $value, LOCK_EX) === false || !@rename($tmp, $path)) {
                    @unlink($tmp);
                    throw new RuntimeException('Не удалось атомарно сохранить настройку ' . $key . '.');
                }
            }
        } catch (\Throwable $exception) {
            foreach ($before as $key => $value) {
                try {
                    $this->restore($siteId, $key, $value);
                } catch (\Throwable) {
                    // Сохраняем исходную ошибку, а запись не объявляем успешной.
                }
            }
            throw $exception;
        }
    }

    public function values(string $siteId, array $keys): array
    {
        $this->assertSite($siteId);
        $result = [];
        foreach ($keys as $key) {
            if (!isset(self::DEFINITIONS[$key])) {
                throw new RuntimeException('Настройка не входит в allow-list Aspro Max: ' . $key);
            }
            $result[$key] = $this->readRawValue($siteId, self::DEFINITIONS[$key]);
        }
        return $result;
    }

    public function clearCache(): void
    {
        if (function_exists('BXClearCache')) {
            BXClearCache(true);
        }
        \Bitrix\Main\Application::getInstance()->getManagedCache()->cleanAll();
    }

    /** @param array<string,mixed> $definition */
    private function readValue(string $siteId, array $definition): string
    {
        $value = $this->readRawValue($siteId, $definition);
        return $this->isSensitive($definition['key'] ?? '') ? '***' : $value;
    }

    /** @param array<string,mixed> $definition */
    private function readRawValue(string $siteId, array $definition): string
    {
        if ($definition['kind'] === 'option') {
            return (string) Option::get(self::MODULE, (string) array_search($definition, self::DEFINITIONS, true), '', $siteId);
        }
        $path = $this->filePath($siteId, $definition['path']);
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('Файл настройки не найден: ' . $definition['path']);
        }
        $value = file_get_contents($path);
        if ($value === false || strlen($value) > 10000 || str_contains($value, "\0") || preg_match('//u', $value) !== 1) {
            throw new RuntimeException('Значение настройки имеет неподдерживаемый формат.');
        }
        return $value;
    }

    private function restore(string $siteId, string $key, string $value): void
    {
        $definition = self::DEFINITIONS[$key];
        if ($definition['kind'] === 'option') {
            Option::set(self::MODULE, $key, $value, $siteId);
            return;
        }
        $path = $this->filePath($siteId, $definition['path']);
        file_put_contents($path, $value, LOCK_EX);
    }

    /** @param array<string,mixed> $definition */
    private function filePath(string $siteId, string $relative): string
    {
        $site = \CSite::GetByID($siteId)->Fetch();
        $dir = is_array($site) ? trim((string) ($site['DIR'] ?? ''), '/') : '';
        $root = realpath($this->documentRoot);
        if ($root === false) {
            throw new RuntimeException('Корень сайта недоступен.');
        }
        $path = $root . '/' . ($dir !== '' ? $dir . '/' : '') . $relative;
        $parent = realpath(dirname($path));
        if ($parent === false || !str_starts_with($parent, $root . '/') || !str_starts_with($path, $parent . '/')) {
            throw new RuntimeException('Путь настройки выходит за пределы сайта s2.');
        }
        return $path;
    }

    private function assertSite(string $siteId): void
    {
        if ($siteId !== 's2') {
            throw new RuntimeException('Разрешён только сайт s2.');
        }
        if (!Loader::includeModule(self::MODULE)) {
            throw new RuntimeException('Модуль aspro.max недоступен.');
        }
    }

    private function isSensitive(string $key): bool
    {
        return (bool) preg_match('/password|secret|token|key|smtp|api|robokassa|maxma/i', $key);
    }
}
