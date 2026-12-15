<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Telegram;

use AegisGuard\Bot\Config\Env;
use RuntimeException;

/**
 * Pure PHP Telegram Bot API Client over ext-curl with 429 rate-limit backoff
 * and transparent inline_keyboard helpers.
 */
final class ApiClient
{
    private readonly string $baseUrl;
    private readonly int $timeoutSec;

    public function __construct(?string $token = null)
    {
        $resolvedToken = $token ?? Env::get('BOT_TOKEN', '');
        if ($resolvedToken === '') {
            throw new RuntimeException('BOT_TOKEN is not configured in .env');
        }
        $this->baseUrl = "https://api.telegram.org/bot{$resolvedToken}/";
        $this->timeoutSec = max(5, Env::getInt('API_TIMEOUT_SEC', 15));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function request(string $method, array $params = [], int $retries = 2): array
    {
        $url = $this->baseUrl . $method;

        for ($attempt = 0; $attempt <= $retries; $attempt++) {
            $ch = curl_init($url);
            if ($ch === false) {
                return ['ok' => false, 'description' => 'cURL init failed'];
            }

            $payload = [];
            foreach ($params as $k => $v) {
                if (is_array($v) || is_bool($v)) {
                    $payload[$k] = is_bool($v) ? ($v ? 'true' : 'false') : json_encode($v, JSON_UNESCAPED_UNICODE);
                } elseif ($v !== null) {
                    $payload[$k] = (string) $v;
                }
            }

            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $this->timeoutSec,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
            ]);

            $raw = curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);

            if (!is_string($raw)) {
                if ($attempt < $retries) {
                    usleep(250000);
                    continue;
                }
                return ['ok' => false, 'description' => $err !== '' ? $err : 'Network failure'];
            }

            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                return ['ok' => false, 'description' => 'Invalid JSON from Telegram API'];
            }

            if (empty($decoded['ok']) && (int) ($decoded['error_code'] ?? 0) === 429 && $attempt < $retries) {
                $retryAfter = (int) ($decoded['parameters']['retry_after'] ?? 1);
                sleep(min($retryAfter, 5));
                continue;
            }

            return $decoded;
        }

        return ['ok' => false, 'description' => 'Max retries exceeded'];
    }

    /**
     * @param list<list<array<string, mixed>>>|null $inlineKeyboard
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public function sendMessage(int|string $chatId, string $text, ?array $inlineKeyboard = null, array $extra = []): array
    {
        $params = array_merge([
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ], $extra);

        if ($inlineKeyboard !== null && $inlineKeyboard !== []) {
            $params['reply_markup'] = ['inline_keyboard' => $inlineKeyboard];
        }

        return $this->request('sendMessage', $params);
    }

    /**
     * @param list<list<array<string, mixed>>>|null $inlineKeyboard
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public function sendPhoto(int|string $chatId, string $photo, string $caption = '', ?array $inlineKeyboard = null, array $extra = []): array
    {
        $params = array_merge([
            'chat_id' => $chatId,
            'photo' => $photo,
            'parse_mode' => 'HTML',
        ], $extra);

        if ($caption !== '') {
            $params['caption'] = $caption;
        }
        if ($inlineKeyboard !== null && $inlineKeyboard !== []) {
            $params['reply_markup'] = ['inline_keyboard' => $inlineKeyboard];
        }

        return $this->request('sendPhoto', $params);
    }

    /**
     * @param list<list<array<string, mixed>>>|null $inlineKeyboard
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public function editMessageText(int|string $chatId, int $messageId, string $text, ?array $inlineKeyboard = null, array $extra = []): array
    {
        $params = array_merge([
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ], $extra);

        if ($inlineKeyboard !== null) {
            $params['reply_markup'] = ['inline_keyboard' => $inlineKeyboard];
        }

        return $this->request('editMessageText', $params);
    }

    /**
     * @param list<list<array<string, mixed>>> $inlineKeyboard
     * @return array<string, mixed>
     */
    public function editMessageReplyMarkup(int|string $chatId, int $messageId, array $inlineKeyboard): array
    {
        return $this->request('editMessageReplyMarkup', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'reply_markup' => ['inline_keyboard' => $inlineKeyboard],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function editMessageCaption(int|string $chatId, int $messageId, string $caption, ?array $inlineKeyboard = null): array
    {
        $params = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'caption' => $caption,
            'parse_mode' => 'HTML',
        ];
        if ($inlineKeyboard !== null) {
            $params['reply_markup'] = ['inline_keyboard' => $inlineKeyboard];
        }
        return $this->request('editMessageCaption', $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteMessage(int|string $chatId, int $messageId): array
    {
        return $this->request('deleteMessage', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
        ], 0);
    }

    /**
     * @param list<int> $messageIds
     * @return array<string, mixed>
     */
    public function deleteMessages(int|string $chatId, array $messageIds): array
    {
        if ($messageIds === []) {
            return ['ok' => true];
        }
        $chunks = array_chunk($messageIds, 100);
        $lastRes = ['ok' => true];
        foreach ($chunks as $chunk) {
            $lastRes = $this->request('deleteMessages', [
                'chat_id' => $chatId,
                'message_ids' => $chunk,
            ], 0);
        }
        return $lastRes;
    }

    /**
     * @return array<string, mixed>
     */
    public function banChatMember(int|string $chatId, int $userId, int $untilDate = 0, bool $revokeMessages = false): array
    {
        $params = [
            'chat_id' => $chatId,
            'user_id' => $userId,
        ];
        if ($untilDate > 0) {
            $params['until_date'] = $untilDate;
        }
        if ($revokeMessages) {
            $params['revoke_messages'] = true;
        }
        return $this->request('banChatMember', $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function unbanChatMember(int|string $chatId, int $userId, bool $onlyIfBanned = true): array
    {
        return $this->request('unbanChatMember', [
            'chat_id' => $chatId,
            'user_id' => $userId,
            'only_if_banned' => $onlyIfBanned,
        ]);
    }

    /**
     * @param array<string, bool> $permissions
     * @return array<string, mixed>
     */
    public function restrictChatMember(int|string $chatId, int $userId, array $permissions, int $untilDate = 0): array
    {
        $params = [
            'chat_id' => $chatId,
            'user_id' => $userId,
            'permissions' => $permissions,
        ];
        if ($untilDate > 0) {
            $params['until_date'] = $untilDate;
        }
        return $this->request('restrictChatMember', $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function muteUser(int|string $chatId, int $userId, int $durationSec = 0): array
    {
        $until = $durationSec > 0 ? (time() + $durationSec) : 0;
        return $this->restrictChatMember($chatId, $userId, [
            'can_send_messages' => false,
            'can_send_audios' => false,
            'can_send_documents' => false,
            'can_send_photos' => false,
            'can_send_videos' => false,
            'can_send_video_notes' => false,
            'can_send_voice_notes' => false,
            'can_send_polls' => false,
            'can_send_other_messages' => false,
            'can_add_web_page_previews' => false,
        ], $until);
    }

    /**
     * @return array<string, mixed>
     */
    public function unmuteUser(int|string $chatId, int $userId): array
    {
        return $this->restrictChatMember($chatId, $userId, [
            'can_send_messages' => true,
            'can_send_audios' => true,
            'can_send_documents' => true,
            'can_send_photos' => true,
            'can_send_videos' => true,
            'can_send_video_notes' => true,
            'can_send_voice_notes' => true,
            'can_send_polls' => true,
            'can_send_other_messages' => true,
            'can_add_web_page_previews' => true,
            'can_invite_users' => true,
        ]);
    }

    /**
     * @param array<string, bool> $permissions
     * @return array<string, mixed>
     */
    public function setChatPermissions(int|string $chatId, array $permissions): array
    {
        return $this->request('setChatPermissions', [
            'chat_id' => $chatId,
            'permissions' => $permissions,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function promoteChatMember(int|string $chatId, int $userId, bool $promote = true): array
    {
        return $this->request('promoteChatMember', [
            'chat_id' => $chatId,
            'user_id' => $userId,
            'can_manage_chat' => $promote,
            'can_delete_messages' => $promote,
            'can_manage_video_chats' => $promote,
            'can_restrict_members' => $promote,
            'can_promote_members' => false,
            'can_change_info' => $promote,
            'can_invite_users' => $promote,
            'can_pin_messages' => $promote,
        ]);
    }

    /**
     * Promotes or demotes a chat/channel member with an explicit rights map.
     *
     * @param array<string, bool> $rights
     * @return array<string, mixed>
     */
    public function promoteChatMemberWithRights(int|string $chatId, int $userId, array $rights): array
    {
        $allowedKeys = [
            'is_anonymous',
            'can_manage_chat',
            'can_delete_messages',
            'can_manage_video_chats',
            'can_restrict_members',
            'can_promote_members',
            'can_change_info',
            'can_invite_users',
            'can_post_stories',
            'can_edit_stories',
            'can_delete_stories',
            'can_post_messages',
            'can_edit_messages',
            'can_pin_messages',
            'can_manage_topics',
        ];
        $params = [
            'chat_id' => $chatId,
            'user_id' => $userId,
        ];
        foreach ($allowedKeys as $k) {
            if (array_key_exists($k, $rights)) {
                $params[$k] = (bool) $rights[$k];
            }
        }
        return $this->request('promoteChatMember', $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function setChatAdministratorCustomTitle(int|string $chatId, int $userId, string $customTitle): array
    {
        return $this->request('setChatAdministratorCustomTitle', [
            'chat_id' => $chatId,
            'user_id' => $userId,
            'custom_title' => mb_substr($customTitle, 0, 16, 'UTF-8'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function answerCallbackQuery(string $callbackQueryId, string $text = '', bool $showAlert = false): array
    {
        return $this->request('answerCallbackQuery', [
            'callback_query_id' => $callbackQueryId,
            'text' => mb_substr($text, 0, 200, 'UTF-8'),
            'show_alert' => $showAlert,
        ], 0);
    }

    /**
     * @return array<string, mixed>
     */
    public function getChatMember(int|string $chatId, int $userId): array
    {
        return $this->request('getChatMember', [
            'chat_id' => $chatId,
            'user_id' => $userId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getChatAdministrators(int|string $chatId): array
    {
        return $this->request('getChatAdministrators', ['chat_id' => $chatId]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getChat(int|string $chatId): array
    {
        return $this->request('getChat', ['chat_id' => $chatId]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getChatMemberCount(int|string $chatId): array
    {
        return $this->request('getChatMemberCount', ['chat_id' => $chatId]);
    }

    /**
     * @return array<string, mixed>
     */
    public function pinChatMessage(int|string $chatId, int $messageId, bool $disableNotification = false): array
    {
        return $this->request('pinChatMessage', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'disable_notification' => $disableNotification,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function unpinChatMessage(int|string $chatId, ?int $messageId = null): array
    {
        $params = ['chat_id' => $chatId];
        if ($messageId !== null) {
            $params['message_id'] = $messageId;
        }
        return $this->request('unpinChatMessage', $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function unpinAllChatMessages(int|string $chatId): array
    {
        return $this->request('unpinAllChatMessages', ['chat_id' => $chatId]);
    }

    /**
     * @return array<string, mixed>
     */
    public function exportChatInviteLink(int|string $chatId): array
    {
        return $this->request('exportChatInviteLink', ['chat_id' => $chatId]);
    }

    /**
     * @return array<string, mixed>
     */
    public function createChatInviteLink(int|string $chatId, int $memberLimit = 1, string $name = ''): array
    {
        $params = [
            'chat_id' => $chatId,
            'member_limit' => max(1, min(99999, $memberLimit)),
        ];
        if ($name !== '') {
            $params['name'] = mb_substr($name, 0, 32, 'UTF-8');
        }
        return $this->request('createChatInviteLink', $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function approveChatJoinRequest(int|string $chatId, int $userId): array
    {
        return $this->request('approveChatJoinRequest', [
            'chat_id' => $chatId,
            'user_id' => $userId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function declineChatJoinRequest(int|string $chatId, int $userId): array
    {
        return $this->request('declineChatJoinRequest', [
            'chat_id' => $chatId,
            'user_id' => $userId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function copyMessage(int|string $chatId, int|string $fromChatId, int $messageId, ?string $caption = null, ?array $inlineKeyboard = null): array
    {
        $params = [
            'chat_id' => $chatId,
            'from_chat_id' => $fromChatId,
            'message_id' => $messageId,
        ];
        if ($caption !== null) {
            $params['caption'] = $caption;
            $params['parse_mode'] = 'HTML';
        }
        if ($inlineKeyboard !== null) {
            $params['reply_markup'] = ['inline_keyboard' => $inlineKeyboard];
        }
        return $this->request('copyMessage', $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function sendPoll(int|string $chatId, string $question, array $options): array
    {
        return $this->request('sendPoll', [
            'chat_id' => $chatId,
            'question' => $question,
            'options' => array_map(static fn(string $o): array => ['text' => $o], $options),
            'is_anonymous' => false,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function setWebhook(string $url, string $secretToken = ''): array
    {
        $params = [
            'url' => $url,
            'allowed_updates' => [
                'message',
                'edited_message',
                'channel_post',
                'edited_channel_post',
                'callback_query',
                'chat_member',
                'my_chat_member',
                'chat_join_request',
            ],
            'drop_pending_updates' => false,
        ];
        if ($secretToken !== '') {
            $params['secret_token'] = $secretToken;
        }
        return $this->request('setWebhook', $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteWebhook(bool $dropPending = false): array
    {
        return $this->request('deleteWebhook', ['drop_pending_updates' => $dropPending]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getUpdates(int $offset = 0, int $timeout = 25): array
    {
        return $this->request('getUpdates', [
            'offset' => $offset,
            'timeout' => $timeout,
            'limit' => 100,
            'allowed_updates' => [
                'message',
                'edited_message',
                'channel_post',
                'edited_channel_post',
                'callback_query',
                'chat_member',
                'my_chat_member',
                'chat_join_request',
            ],
        ]);
    }

    /**
     * @param list<array{command: string, description: string}> $commands
     * @param array<string, mixed>|null $scope
     * @return array<string, mixed>
     */
    public function setMyCommands(array $commands, ?array $scope = null, ?string $languageCode = null): array
    {
        $params = ['commands' => $commands];
        if ($scope !== null) {
            $params['scope'] = $scope;
        }
        if ($languageCode !== null && $languageCode !== '') {
            $params['language_code'] = $languageCode;
        }
        return $this->request('setMyCommands', $params);
    }

    /**
     * @param array<string, mixed>|null $scope
     * @return array<string, mixed>
     */
    public function getMyCommands(?array $scope = null, ?string $languageCode = null): array
    {
        $params = [];
        if ($scope !== null) {
            $params['scope'] = $scope;
        }
        if ($languageCode !== null && $languageCode !== '') {
            $params['language_code'] = $languageCode;
        }
        return $this->request('getMyCommands', $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMe(): array
    {
        return $this->request('getMe');
    }

    /**
     * @return array<string, mixed>
     */
    public function getUserProfilePhotos(int $userId, int $limit = 1): array
    {
        return $this->request('getUserProfilePhotos', [
            'user_id' => $userId,
            'offset' => 0,
            'limit' => max(1, min(100, $limit)),
        ]);
    }
}
