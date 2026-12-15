<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Services;

use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\I18n\Translator;
use AegisGuard\Bot\Security\InputValidator;
use AegisGuard\Bot\Telegram\ApiClient;
use AegisGuard\Bot\Telegram\Update;

/**
 * Channel Protection & Force-Subscribe Gatekeeper:
 * - Anti-duplicate / anti-stolen channel media by file_unique_id hash
 * - Anti-external forward in channels
 * - Auto-footer & author signature
 * - Force-subscribe check before group chat
 */
final class ChannelGuardService
{
    public function __construct(
        private readonly ApiClient $api,
        private readonly ChatSettingsService $settings,
        private readonly Translator $i18n
    ) {
    }

    public function handleChannelPost(Update $update): void
    {
        $post = $update->message;
        if ($post === null || !$update->isChannelPost) {
            return;
        }

        $channelId = $update->getChatId();
        $messageId = (int) ($post['message_id'] ?? 0);
        if ($channelId === 0 || $messageId === 0) {
            return;
        }

        $guard = $this->getOrCreateGuard($channelId);

        // 1. Anti-external forward in protected channel
        if (!$update->isEdited && !empty($guard['anti_external_forward']) && (isset($post['forward_origin']) || isset($post['forward_from_chat']))) {
            $this->api->deleteMessage($channelId, $messageId);
            return;
        }

        // 2. Anti-duplicate / anti-stolen media hash check (inspired by Telegram-channel-controller)
        if (!$update->isEdited && !empty($guard['anti_duplicate_media'])) {
            $uniqueId = $this->extractMediaUniqueId($post);
            if ($uniqueId !== null) {
                $existing = Connection::fetchOne(
                    'SELECT message_id FROM channel_media_hashes WHERE channel_id = ? AND file_unique_id = ?',
                    [$channelId, $uniqueId['id']]
                );
                if ($existing !== null) {
                    $this->api->deleteMessage($channelId, $messageId);
                    return;
                }
                Connection::execute(
                    'INSERT IGNORE INTO channel_media_hashes (channel_id, file_unique_id, media_type, message_id) VALUES (?, ?, ?, ?)',
                    [$channelId, $uniqueId['id'], $uniqueId['type'], $messageId]
                );
            }
        }

        // 3. Auto-footer / watermark injection on text or caption
        if (!$update->isEdited && !empty($guard['auto_footer_enabled']) && !empty($guard['footer_text'])) {
            $footer = (string) $guard['footer_text'];
            if (isset($post['text']) && !str_contains((string) $post['text'], $footer)) {
                $newText = $post['text'] . "\n\n" . $footer;
                $this->api->editMessageText($channelId, $messageId, $newText);
            } elseif (isset($post['caption']) && !str_contains((string) $post['caption'], $footer)) {
                $newCaption = $post['caption'] . "\n\n" . $footer;
                $this->api->editMessageCaption($channelId, $messageId, $newCaption);
            }
        }
    }

    /**
     * Checks if user is subscribed to all Force-Subscribe channels for a group.
     * Returns true if blocked (message deleted + prompt sent).
     */
    public function enforceForceSubscribe(int $chatId, int $userId, int $messageId): bool
    {
        if (!$this->settings->isFeatureEnabled($chatId, 'channel_force_subscribe')) {
            return false;
        }

        $channels = Connection::fetchAll(
            'SELECT channel_id, channel_username, channel_title, invite_link FROM force_channels WHERE chat_id = ? AND is_active = 1',
            [$chatId]
        );
        if ($channels === []) {
            return false;
        }

        $missing = [];
        foreach ($channels as $ch) {
            $res = $this->api->getChatMember((int) $ch['channel_id'], $userId);
            $status = $res['result']['status'] ?? 'left';
            if (!in_array($status, ['creator', 'administrator', 'member', 'restricted'], true)) {
                $missing[] = $ch;
            }
        }

        if ($missing === []) {
            return false;
        }

        $this->api->deleteMessage($chatId, $messageId);
        $lang = $this->settings->getChatLanguage($chatId);

        $keyboard = [];
        foreach ($missing as $ch) {
            $url = (string) ($ch['invite_link'] ?? '');
            if ($url === '' && !empty($ch['channel_username'])) {
                $url = 'https://t.me/' . ltrim((string) $ch['channel_username'], '@');
            }
            if ($url !== '') {
                $title = (string) ($ch['channel_title'] ?: $ch['channel_username'] ?: 'Channel');
                $keyboard[] = [['text' => '📢 ' . $title, 'url' => $url]];
            }
        }
        $keyboard[] = [['text' => '✅ ' . $this->i18n->get($lang, 'btn_verify_join'), 'callback_data' => "chn:verify_sub:{$chatId}:{$userId}"]];

        $this->api->sendMessage(
            $chatId,
            $this->i18n->get($lang, 'force_sub_required', [
                'user' => InputValidator::userMention($userId, (string) $userId),
            ]),
            $keyboard
        );

        return true;
    }

    public function addForceChannel(int $chatId, int $channelId, ?string $username, string $title, ?string $inviteLink = null): void
    {
        Connection::execute(
            'INSERT INTO force_channels (chat_id, channel_id, channel_username, channel_title, invite_link, is_active)
             VALUES (?, ?, ?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE channel_username = VALUES(channel_username), channel_title = VALUES(channel_title), invite_link = VALUES(invite_link), is_active = 1',
            [$chatId, $channelId, $username, $title, $inviteLink]
        );
        $this->settings->setFeature($chatId, 'channel_force_subscribe', true);
    }

    public function removeForceChannel(int $chatId, int $channelId): void
    {
        Connection::execute('DELETE FROM force_channels WHERE chat_id = ? AND channel_id = ?', [$chatId, $channelId]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getOrCreateGuard(int $channelId): array
    {
        $row = Connection::fetchOne('SELECT * FROM channel_guards WHERE channel_id = ?', [$channelId]);
        if ($row !== null) {
            return $row;
        }
        Connection::execute('INSERT IGNORE INTO channel_guards (channel_id) VALUES (?)', [$channelId]);
        return Connection::fetchOne('SELECT * FROM channel_guards WHERE channel_id = ?', [$channelId]) ?? [];
    }

    public function toggleGuardFlag(int $channelId, string $column): bool
    {
        $allowed = ['auto_footer_enabled', 'anti_duplicate_media', 'anti_external_forward', 'anti_unauthorized_edit', 'auto_sign_author', 'protected_content'];
        if (!in_array($column, $allowed, true)) {
            return false;
        }
        $guard = $this->getOrCreateGuard($channelId);
        $next = empty($guard[$column]) ? 1 : 0;
        Connection::execute("UPDATE channel_guards SET `{$column}` = ? WHERE channel_id = ?", [$next, $channelId]);
        return $next === 1;
    }

    /**
     * @param array<string, mixed> $post
     * @return array{id: string, type: string}|null
     */
    private function extractMediaUniqueId(array $post): ?array
    {
        if (isset($post['photo']) && is_array($post['photo'])) {
            $largest = end($post['photo']);
            if (is_array($largest) && !empty($largest['file_unique_id'])) {
                return ['id' => (string) $largest['file_unique_id'], 'type' => 'photo'];
            }
        }
        foreach (['video', 'document', 'audio', 'animation', 'voice', 'video_note'] as $type) {
            if (isset($post[$type]['file_unique_id'])) {
                return ['id' => (string) $post[$type]['file_unique_id'], 'type' => $type];
            }
        }
        return null;
    }
}
