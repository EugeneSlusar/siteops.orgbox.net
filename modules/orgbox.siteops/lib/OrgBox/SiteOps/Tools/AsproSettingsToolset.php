<?php

declare(strict_types=1);

namespace OrgBox\SiteOps\Tools;

use OrgBox\SiteOps\Aspro\AsproSettingsGateway;
use OrgBox\SiteOps\Audit\AuditLogger;
use OrgBox\SiteOps\Config\Settings;
use OrgBox\SiteOps\Mcp\Tool;
use OrgBox\SiteOps\Mcp\ToolException;
use OrgBox\SiteOps\Mcp\ToolRegistry;

final class AsproSettingsToolset
{
    public function __construct(private AsproSettingsGateway $gateway, private Settings $settings, private AuditLogger $audit)
    {
    }

    public function registerAll(ToolRegistry $registry): void
    {
        $site = ['type' => 'string', 'enum' => ['s2'], 'default' => 's2'];
        $registry->register(new Tool('aspro_settings_list', 'Прочитать безопасный allow-list настроек Aspro Max сайта s2. Контакты берутся из site-scoped include-файлов Aspro, Telegram и WhatsApp — из site-scoped опций b_option; HTML возвращается только как текст.', [
            'type' => 'object',
            'properties' => [
                'site_id' => $site,
                'query' => ['type' => 'string', 'maxLength' => 100],
                'keys' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ], false, fn (array $a): array => $this->list($a)));
        $registry->register(new Tool('aspro_settings_update', 'Изменить только контактные настройки Aspro Max сайта s2. Allow-list: CONTACTS_PHONE, CONTACTS_PHONE_ONE, CONTACTS_EMAIL, FOOTER_EMAIL, CONTACTS_ADDRESS, FOOTER_ADDRESS, SOCIAL_TELEGRAM и SOCIAL_WHATS. SOCIAL_WHATS хранит номер без плюса и пробелов, а шаблон Aspro сам формирует https://wa.me/. По умолчанию dry_run=true; после записи очищается кеш и выполняется повторное чтение.', [
            'type' => 'object',
            'properties' => [
                'site_id' => $site,
                'changes' => ['type' => 'object', 'minProperties' => 1],
                'dry_run' => ['type' => 'boolean', 'default' => true],
            ],
            'required' => ['changes'],
        ], true, fn (array $a): array => $this->update($a)));
    }

    private function list(array $args): array
    {
        $siteId = $this->site($args['site_id'] ?? 's2');
        $query = isset($args['query']) ? $this->text($args['query'], 'query', 100, true) : null;
        $keys = $args['keys'] ?? null;
        if ($keys !== null && (!is_array($keys) || array_filter($keys, 'is_string') !== $keys)) {
            throw new ToolException('keys должен быть массивом строк.');
        }
        try {
            $items = $this->gateway->list($siteId, $query, $keys);
            $this->audit->log('aspro.settings.read', ['site_id' => $siteId, 'keys' => array_column($items, 'key'), 'result' => 'success']);
            return ['site_id' => $siteId, 'storage' => 'Aspro Max: include-файлы сайта и site-scoped b_option модуля aspro.max', 'settings' => $items];
        } catch (\Throwable $exception) {
            $this->audit->log('aspro.settings.read', ['site_id' => $siteId, 'result' => 'failed']);
            throw new ToolException('Не удалось прочитать настройки Aspro Max: ' . $exception->getMessage());
        }
    }

    private function update(array $args): array
    {
        $siteId = $this->site($args['site_id'] ?? 's2');
        if (!is_array($args['changes'] ?? null) || $args['changes'] === []) throw new ToolException('changes должен быть непустым объектом.');
        $changes = [];
        foreach ($args['changes'] as $key => $value) {
            if (!is_string($key) || !is_string($value)) throw new ToolException('Ключи и значения changes должны быть строками.');
            $changes[$key] = $this->validate($key, $value);
        }
        try {
            $before = $this->gateway->values($siteId, array_keys($changes));
        } catch (\Throwable $exception) {
            throw new ToolException('Не удалось прочитать исходные значения: ' . $exception->getMessage());
        }
        $diff = [];
        foreach ($changes as $key => $after) {
            if ($before[$key] !== $after) $diff[$key] = ['before' => $this->safeValue($key, $before[$key]), 'after' => $this->safeValue($key, $after)];
        }
        if (($args['dry_run'] ?? true) === true) {
            $this->audit->log('aspro.settings.update', ['site_id' => $siteId, 'keys' => array_keys($changes), 'result' => 'dry_run']);
            return ['site_id' => $siteId, 'dry_run' => true, 'changes' => $diff, 'verified' => false];
        }
        if ($diff === []) return ['site_id' => $siteId, 'dry_run' => false, 'changes' => [], 'verified' => true, 'cache_cleared' => false];
        try {
            $this->gateway->update($siteId, $changes);
            $this->gateway->clearCache();
            $actual = $this->gateway->values($siteId, array_keys($changes));
            $verified = $actual === $changes;
            if (!$verified) {
                $this->gateway->update($siteId, $before);
                $this->gateway->clearCache();
                throw new ToolException('Повторное чтение не подтвердило все значения; исходные значения восстановлены.');
            }
            $this->audit->log('aspro.settings.update', ['site_id' => $siteId, 'keys' => array_keys($changes), 'result' => 'success', 'verified' => true]);
            return ['site_id' => $siteId, 'dry_run' => false, 'changes' => $diff, 'verified' => true, 'cache_cleared' => true];
        } catch (\Throwable $exception) {
            $this->audit->log('aspro.settings.update', ['site_id' => $siteId, 'keys' => array_keys($changes), 'result' => 'failed']);
            throw new ToolException('Настройки не сохранены или откат выполнен: ' . $exception->getMessage());
        }
    }

    private function validate(string $key, string $value): string
    {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > 1000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) throw new ToolException('Пустое, слишком длинное или управляющее значение для ' . $key . '.');
        if (preg_match('/password|secret|token|key|smtp|api|robokassa|maxma/i', $key)) throw new ToolException('Секретные настройки запрещены.');
        if (in_array($key, ['CONTACTS_EMAIL', 'FOOTER_EMAIL'], true) && (!filter_var($value, FILTER_VALIDATE_EMAIL) || str_contains($value, '<') || str_contains($value, '>'))) throw new ToolException('E-mail должен быть plain-text адресом без HTML.');
        if (in_array($key, ['CONTACTS_PHONE', 'CONTACTS_PHONE_ONE'], true) && !preg_match('/^\+?[0-9][0-9 ()\-]{5,30}$/', $value)) throw new ToolException('Телефон содержит недопустимые символы.');
        if (in_array($key, ['CONTACTS_ADDRESS', 'FOOTER_ADDRESS'], true) && preg_match('/<[^>]*>|javascript\s*:/i', $value)) throw new ToolException('Адрес должен быть plain-text без HTML.');
        if ($key === 'SOCIAL_TELEGRAM' && !preg_match('#^https://[^\s<>]+$#i', $value)) throw new ToolException('Ссылка Telegram должна начинаться с https:// и не содержать HTML.');
        if ($key === 'SOCIAL_WHATS' && !preg_match('/^[0-9]{8,15}$/', $value)) throw new ToolException('SOCIAL_WHATS должен содержать номер WhatsApp цифрами без плюса и пробелов; Aspro сформирует ссылку wa.me.');
        $allowed = ['CONTACTS_PHONE', 'CONTACTS_PHONE_ONE', 'CONTACTS_EMAIL', 'FOOTER_EMAIL', 'CONTACTS_ADDRESS', 'FOOTER_ADDRESS', 'SOCIAL_TELEGRAM', 'SOCIAL_WHATS'];
        if (!in_array($key, $allowed, true)) throw new ToolException('Ключ не входит в allow-list контактных настроек Aspro Max.');
        return $value;
    }

    private function safeValue(string $key, string $value): string
    {
        return preg_match('/password|secret|token|key|smtp|api|robokassa|maxma/i', $key) ? '***' : $value;
    }

    private function site(mixed $value): string
    {
        if (!is_string($value) || $value !== 's2') throw new ToolException('Разрешён только site_id=s2.');
        return $value;
    }

    private function text(mixed $value, string $name, int $max, bool $emptyAllowed = false): string
    {
        if (!is_string($value) || (!$emptyAllowed && trim($value) === '') || mb_strlen($value) > $max) throw new ToolException($name . ' должен быть строкой допустимой длины.');
        return trim($value);
    }
}
