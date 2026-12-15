<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Services;

use AegisGuard\Bot\Config\Env;
use AegisGuard\Bot\Config\FeatureRegistry;
use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\I18n\Translator;
use AegisGuard\Bot\Telegram\ApiClient;

/**
 * Manages chat records, 315 modular feature flags, global bot settings,
 * lock states, presets, and audit trails in MySQL.
 */
final class ChatSettingsService
{
    /** @var array<int, array<string, mixed>> */
    private array $settingsCache = [];
    /** @var array<int, string> */
    private array $langCache = [];
    /** @var array<string, string> */
    private array $botStateCache = [];

    public function ensureChat(
        int $chatId,
        string $type,
        string $title,
        ?string $username = null,
        ?string $preferredLang = null
    ): void {
        $initLang = ($preferredLang !== null && isset(Translator::LANGUAGES[$preferredLang]))
            ? $preferredLang
            : $this->getBotDefaultLanguage();

        Connection::execute(
            'INSERT INTO chats (chat_id, type, title, username, language)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               type = VALUES(type),
               title = IF(VALUES(title) <> "", VALUES(title), title),
               username = VALUES(username),
               is_active = 1',
            [$chatId, $type, $title, $username, $initLang]
        );

        $exists = Connection::fetchOne('SELECT chat_id FROM chat_settings WHERE chat_id = ?', [$chatId]);
        if ($exists === null) {
            $defaults = json_encode(FeatureRegistry::defaultFeatureMap(), JSON_UNESCAPED_UNICODE);
            Connection::execute(
                'INSERT INTO chat_settings (chat_id, features_json, warn_limit, flood_limit, flood_window_sec, captcha_timeout_sec)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [
                    $chatId,
                    $defaults,
                    Env::getInt('DEFAULT_WARN_LIMIT', 3),
                    Env::getInt('MAX_FLOOD_MESSAGES', 5),
                    Env::getInt('MAX_FLOOD_WINDOW_SEC', 5),
                    Env::getInt('DEFAULT_CAPTCHA_TIMEOUT', 120),
                ]
            );
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    public function ensureUser(array $user, ?int $chatId = null): void
    {
        $userId = (int) ($user['id'] ?? 0);
        if ($userId === 0) {
            return;
        }
        $username = isset($user['username']) ? (string) $user['username'] : null;
        $first = (string) ($user['first_name'] ?? '');
        $last = isset($user['last_name']) ? (string) $user['last_name'] : null;
        $lang = isset($user['language_code']) ? substr((string) $user['language_code'], 0, 10) : $this->getBotDefaultLanguage();
        $isBot = !empty($user['is_bot']) ? 1 : 0;

        Connection::execute(
            'INSERT INTO users (user_id, username, first_name, last_name, language_code, is_bot)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               username = VALUES(username),
               first_name = VALUES(first_name),
               last_name = VALUES(last_name),
               language_code = IF(VALUES(language_code) <> "", VALUES(language_code), language_code)',
            [$userId, $username, $first, $last, $lang, $isBot]
        );

        if ($chatId !== null && $chatId !== $userId) {
            Connection::execute(
                'INSERT IGNORE INTO chat_members (chat_id, user_id, role) VALUES (?, ?, "member")',
                [$chatId, $userId]
            );
        }
    }

    public function getChatLanguage(int $chatId): string
    {
        if (isset($this->langCache[$chatId])) {
            return $this->langCache[$chatId];
        }
        $row = Connection::fetchOne('SELECT language FROM chats WHERE chat_id = ?', [$chatId]);
        $lang = (string) ($row['language'] ?? $this->getBotDefaultLanguage());
        if (!isset(Translator::LANGUAGES[$lang])) {
            $lang = $this->getBotDefaultLanguage();
        }
        $this->langCache[$chatId] = $lang;
        return $lang;
    }

    public function setChatLanguage(int $chatId, string $lang): void
    {
        Connection::execute('UPDATE chats SET language = ? WHERE chat_id = ?', [$lang, $chatId]);
        $this->langCache[$chatId] = $lang;
    }

    public function getBotState(string $key, string $default = ''): string
    {
        if (array_key_exists($key, $this->botStateCache)) {
            return $this->botStateCache[$key];
        }
        $row = Connection::fetchOne('SELECT state_value FROM bot_state WHERE state_key = ?', [$key]);
        if ($row === null) {
            return $default;
        }
        $val = (string) $row['state_value'];
        $this->botStateCache[$key] = $val;
        return $val;
    }

    public function setBotState(string $key, string $value): void
    {
        Connection::execute(
            'INSERT INTO bot_state (state_key, state_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE state_value = VALUES(state_value)',
            [$key, $value]
        );
        $this->botStateCache[$key] = $value;
    }

    public function getBotDefaultLanguage(): string
    {
        $configured = $this->getBotState('bot_default_lang', Env::get('DEFAULT_LANG', 'en'));
        return isset(Translator::LANGUAGES[$configured]) ? $configured : 'en';
    }

    public function getBotDisplayName(string $lang, Translator $i18n): string
    {
        $custom = trim($this->getBotState('bot_display_name', ''));
        if ($custom !== '') {
            return $custom;
        }
        return $i18n->get($lang, 'bot_default_name');
    }

    public function isBotIconEnabled(): bool
    {
        return $this->getBotState('bot_icon_enabled', '1') !== '0';
    }

    public function getBotIconFileId(ApiClient $api, bool $forceRefresh = false): ?string
    {
        if (!$this->isBotIconEnabled() && !$forceRefresh) {
            return null;
        }
        $stored = trim($this->getBotState('bot_icon_file_id', ''));
        if ($stored !== '' && !$forceRefresh) {
            return $stored;
        }

        if (!$forceRefresh && $this->getBotState('bot_icon_auto_checked', '') === '1') {
            return $stored !== '' ? $stored : null;
        }

        $this->setBotState('bot_icon_auto_checked', '1');
        $me = $api->getMe();
        $botId = (int) ($me['result']['id'] ?? 0);
        if ($botId <= 0) {
            return $stored !== '' ? $stored : null;
        }

        $photos = $api->getUserProfilePhotos($botId, 1);
        $sizes = $photos['result']['photos'][0] ?? [];
        if (is_array($sizes) && $sizes !== []) {
            $largest = end($sizes);
            if (is_array($largest) && !empty($largest['file_id'])) {
                $fileId = (string) $largest['file_id'];
                $this->setBotState('bot_icon_file_id', $fileId);
                return $fileId;
            }
        }

        return $stored !== '' ? $stored : null;
    }

    public function clearRuntimeCaches(): void
    {
        $this->settingsCache = [];
        $this->langCache = [];
        $this->botStateCache = [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getSettings(int $chatId): array
    {
        if (isset($this->settingsCache[$chatId])) {
            return $this->settingsCache[$chatId];
        }

        $row = Connection::fetchOne('SELECT * FROM chat_settings WHERE chat_id = ?', [$chatId]);
        if ($row === null) {
            $this->ensureChat($chatId, 'supergroup', 'Group');
            $row = Connection::fetchOne('SELECT * FROM chat_settings WHERE chat_id = ?', [$chatId]) ?? [];
        }

        $defaults = FeatureRegistry::defaultFeatureMap();
        $decoded = json_decode((string) ($row['features_json'] ?? '{}'), true);
        $features = is_array($decoded) ? array_merge($defaults, $decoded) : $defaults;
        $row['features'] = $features;

        $this->settingsCache[$chatId] = $row;
        return $row;
    }

    public function isFeatureEnabled(int $chatId, string $featureKey): bool
    {
        $settings = $this->getSettings($chatId);
        return !empty($settings['features'][$featureKey]);
    }

    public function setFeature(int $chatId, string $featureKey, bool $enabled, int $actorId = 0, bool $syncChannelGuard = true): void
    {
        $settings = $this->getSettings($chatId);
        $features = $settings['features'];
        $features[$featureKey] = $enabled;

        $encoded = json_encode($features, JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            $encoded = '{}';
        }

        $affected = Connection::execute(
            'UPDATE chat_settings SET features_json = ? WHERE chat_id = ?',
            [$encoded, $chatId]
        );
        if ($affected === 0) {
            // Ensure row exists if chat_settings row was missing
            $this->ensureChat($chatId, 'supergroup', 'Group');
            Connection::execute(
                'UPDATE chat_settings SET features_json = ? WHERE chat_id = ?',
                [$encoded, $chatId]
            );
        }

        // Update in-memory cache immediately BEFORE syncing auxiliary tables
        $settings['features'] = $features;
        $settings['features_json'] = $encoded;
        $this->settingsCache[$chatId] = $settings;

        // Keep chat_locks table synchronized without recursively overwriting features_json
        $lockKey = FeatureRegistry::findLockKeyForFeature($featureKey);
        if ($lockKey !== null) {
            $this->syncLockRow($chatId, $lockKey, $enabled, $actorId);
        }

        // Sync indexed columns when applicable
        if ($featureKey === 'captcha_gate_enabled') {
            $this->updateSettingColumn($chatId, 'captcha_enabled', $enabled ? 1 : 0);
        } elseif ($featureKey === 'anti_raid_enabled') {
            $this->updateSettingColumn($chatId, 'antiraid_enabled', $enabled ? 1 : 0);
        } elseif ($featureKey === 'night_mode_schedule') {
            $this->updateSettingColumn($chatId, 'night_mode_enabled', $enabled ? 1 : 0);
        }

        // Keep channel_guards flags synchronized with matching feature keys
        if ($syncChannelGuard) {
            $guardMap = self::channelGuardFeatureToColumnMap();
            if (isset($guardMap[$featureKey])) {
                $col = $guardMap[$featureKey];
                Connection::execute('INSERT IGNORE INTO channel_guards (channel_id) VALUES (?)', [$chatId]);
                Connection::execute("UPDATE channel_guards SET `{$col}` = ? WHERE channel_id = ?", [$enabled ? 1 : 0, $chatId]);
            }
        }

        if ($actorId > 0) {
            $this->logAudit($chatId, $actorId, 'feature_toggle', ['feature' => $featureKey, 'enabled' => $enabled]);
        }
    }

    public function toggleFeature(int $chatId, string $featureKey, int $actorId = 0): bool
    {
        unset($this->settingsCache[$chatId]);
        $next = !$this->isFeatureEnabled($chatId, $featureKey);
        $this->setFeature($chatId, $featureKey, $next, $actorId);
        return $next;
    }

    public function updateSettingColumn(int $chatId, string $column, int|string $value): void
    {
        $allowed = [
            'warn_limit', 'warn_mode', 'warn_duration_sec',
            'flood_limit', 'flood_window_sec', 'flood_mode', 'flood_duration_sec',
            'captcha_enabled', 'captcha_mode', 'captcha_timeout_sec', 'captcha_fail_action',
            'antiraid_enabled', 'antiraid_threshold', 'antiraid_window_sec', 'antiraid_duration_sec',
            'night_mode_enabled', 'night_start_hour', 'night_end_hour', 'night_timezone',
            'slow_mode_seconds', 'max_message_length', 'min_account_age_days',
            'clean_service_messages', 'clean_commands', 'delete_bot_replies_sec',
        ];
        if (!in_array($column, $allowed, true)) {
            return;
        }
        Connection::execute("UPDATE chat_settings SET `{$column}` = ? WHERE chat_id = ?", [$value, $chatId]);
        unset($this->settingsCache[$chatId]);
    }

    public function isLocked(int $chatId, string $lockKey): bool
    {
        $lockMap = FeatureRegistry::lockKeyToFeatureMap();
        if (isset($lockMap[$lockKey])) {
            return $this->isFeatureEnabled($chatId, $lockMap[$lockKey]);
        }
        $row = Connection::fetchOne(
            'SELECT is_locked FROM chat_locks WHERE chat_id = ? AND lock_key = ?',
            [$chatId, $lockKey]
        );
        return !empty($row['is_locked']);
    }

    public function setLock(int $chatId, string $lockKey, bool $locked, int $actorId = 0, string $actionMode = 'delete'): void
    {
        $this->syncLockRow($chatId, $lockKey, $locked, $actorId, $actionMode);

        $lockMap = FeatureRegistry::lockKeyToFeatureMap();
        if (isset($lockMap[$lockKey])) {
            $featureKey = $lockMap[$lockKey];
            unset($this->settingsCache[$chatId]);
            $settings = $this->getSettings($chatId);
            $features = $settings['features'];
            $features[$featureKey] = $locked;
            $encoded = json_encode($features, JSON_UNESCAPED_UNICODE) ?: '{}';
            Connection::execute(
                'UPDATE chat_settings SET features_json = ? WHERE chat_id = ?',
                [$encoded, $chatId]
            );
            unset($this->settingsCache[$chatId]);
        }
    }

    /**
     * @return array<string, bool>
     */
    public function getAllLocks(int $chatId): array
    {
        $result = [];
        $mapped = FeatureRegistry::lockKeyToFeatureMap();
        foreach ($mapped as $lockKey => $featureKey) {
            $result[$lockKey] = $this->isFeatureEnabled($chatId, $featureKey);
        }
        $rows = Connection::fetchAll('SELECT lock_key, is_locked FROM chat_locks WHERE chat_id = ?', [$chatId]);
        foreach ($rows as $row) {
            $lk = (string) $row['lock_key'];
            if (!isset($mapped[$lk])) {
                $result[$lk] = !empty($row['is_locked']);
            }
        }
        ksort($result);
        return $result;
    }

    public function applySecurityPreset(int $chatId, string $preset, int $actorId): void
    {
        $features = FeatureRegistry::defaultFeatureMap();

        if ($preset === 'strict') {
            foreach (['anti_spam', 'forward_source_locks', 'flood_raid_defense'] as $cat) {
                $all = FeatureRegistry::all();
                foreach ($all[$cat]['features'] as $fk => $_) {
                    if ($fk !== 'lock_all_text' && $fk !== 'lock_all_messages') {
                        $features[$fk] = true;
                    }
                }
            }
            $features['captcha_gate_enabled'] = true;
            $features['lock_apk_exe'] = true;
            $features['lock_bot_add'] = true;
            $features['anti_admin_deletion_guard'] = true;
            $features['anti_unauth_admin_promote'] = true;
            $features['anti_admin_nuke_shield'] = true;
            $this->updateSettingColumn($chatId, 'captcha_enabled', 1);
            $this->updateSettingColumn($chatId, 'antiraid_enabled', 1);
        } elseif ($preset === 'relaxed') {
            foreach ($features as $fk => $_) {
                if (str_starts_with($fk, 'lock_')) {
                    $features[$fk] = false;
                }
            }
            $features['anti_crypto_scam'] = true;
            $features['anti_phishing_domain'] = true;
            $features['lock_apk_exe'] = true;
            $features['captcha_gate_enabled'] = false;
            $this->updateSettingColumn($chatId, 'captcha_enabled', 0);
        }

        Connection::execute(
            'UPDATE chat_settings SET features_json = ? WHERE chat_id = ?',
            [json_encode($features, JSON_UNESCAPED_UNICODE), $chatId]
        );
        foreach (FeatureRegistry::lockKeyToFeatureMap() as $lockKey => $featureKey) {
            $this->syncLockRow($chatId, $lockKey, !empty($features[$featureKey]), $actorId);
        }
        Connection::execute('INSERT IGNORE INTO channel_guards (channel_id) VALUES (?)', [$chatId]);
        foreach (self::channelGuardFeatureToColumnMap() as $featureKey => $col) {
            Connection::execute("UPDATE channel_guards SET `{$col}` = ? WHERE channel_id = ?", [!empty($features[$featureKey]) ? 1 : 0, $chatId]);
        }
        unset($this->settingsCache[$chatId]);
        $this->logAudit($chatId, $actorId, 'preset_applied', ['preset' => $preset]);
    }

    /**
     * @return array<string, string>
     */
    public static function channelGuardFeatureToColumnMap(): array
    {
        return [
            'channel_auto_footer' => 'auto_footer_enabled',
            'channel_author_signature' => 'auto_sign_author',
            'channel_anti_duplicate_media' => 'anti_duplicate_media',
            'channel_anti_external_forward' => 'anti_external_forward',
            'channel_anti_unauth_edit' => 'anti_unauthorized_edit',
            'channel_protected_content' => 'protected_content',
            'anti_admin_deletion_guard' => 'anti_admin_deletion',
            'anti_unauth_admin_promote' => 'anti_unauth_promote',
            'anti_admin_nuke_shield' => 'anti_admin_nuke',
        ];
    }

    private function syncLockRow(int $chatId, string $lockKey, bool $locked, int $actorId = 0, string $actionMode = 'delete'): void
    {
        Connection::execute(
            'INSERT INTO chat_locks (chat_id, lock_key, is_locked, action_mode, updated_by)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE is_locked = VALUES(is_locked), action_mode = VALUES(action_mode), updated_by = VALUES(updated_by)',
            [$chatId, $lockKey, $locked ? 1 : 0, $actionMode, $actorId ?: null]
        );
    }

    /**
     * @param array<string, mixed> $details
     */
    public function logAudit(int $chatId, int $actorId, string $eventType, array $details = []): void
    {
        Connection::execute(
            'INSERT INTO audit_logs (chat_id, actor_id, event_type, details_json) VALUES (?, ?, ?, ?)',
            [$chatId, $actorId, $eventType, json_encode($details, JSON_UNESCAPED_UNICODE)]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRecentAuditLogs(int $chatId, int $limit = 15): array
    {
        return Connection::fetchAll(
            'SELECT actor_id, event_type, details_json, created_at FROM audit_logs WHERE chat_id = ? ORDER BY id DESC LIMIT ?',
            [$chatId, $limit]
        );
    }
}
