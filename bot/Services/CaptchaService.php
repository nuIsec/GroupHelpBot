<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Services;

use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\I18n\Translator;
use AegisGuard\Bot\Security\InputValidator;
use AegisGuard\Bot\Telegram\ApiClient;

/**
 * Multi-mode CAPTCHA Verification Gatekeeper:
 * Button, Math Challenge, Emoji Picker, Rules Gate, Quiz, and Join Request Verification.
 */
final class CaptchaService
{
    public function __construct(
        private readonly ApiClient $api,
        private readonly ChatSettingsService $settings,
        private readonly Translator $i18n
    ) {
    }

    /**
     * @param array<string, mixed> $user
     */
    public function challengeNewMember(int $chatId, array $user): void
    {
        $userId = (int) ($user['id'] ?? 0);
        if ($userId === 0 || !empty($user['is_bot'])) {
            return;
        }
        if (!$this->settings->isFeatureEnabled($chatId, 'captcha_gate_enabled')) {
            return;
        }

        // Skip returning verified members if enabled
        if ($this->settings->isFeatureEnabled($chatId, 'captcha_whitelist_returning')) {
            $member = Connection::fetchOne(
                'SELECT is_verified FROM chat_members WHERE chat_id = ? AND user_id = ?',
                [$chatId, $userId]
            );
            if (!empty($member['is_verified'])) {
                return;
            }
        }

        $cfg = $this->settings->getSettings($chatId);
        $mode = (string) ($cfg['captcha_mode'] ?? 'button');
        $timeout = max(30, (int) ($cfg['captcha_timeout_sec'] ?? 120));

        // Restrict newcomer permissions until verified
        if ($this->settings->isFeatureEnabled($chatId, 'captcha_restrict_until_pass')) {
            $this->api->muteUser($chatId, $userId, $timeout + 60);
        }

        $lang = $this->settings->getChatLanguage($chatId);
        $name = trim((string) ($user['first_name'] ?? ''));
        $mentionLabel = ($this->settings->isFeatureEnabled($chatId, 'welcome_mention_user') && $name !== '') ? $name : '👤';
        $mention = InputValidator::userMention($userId, $mentionLabel);

        [$promptText, $expected, $keyboard] = $this->buildChallenge($chatId, $userId, $mode, $lang, $mention, $timeout);

        $sent = $this->api->sendMessage($chatId, $promptText, $keyboard);
        $msgId = (int) ($sent['result']['message_id'] ?? 0);

        $expiresAt = date('Y-m-d H:i:s', time() + $timeout);
        Connection::execute(
            'INSERT INTO captcha_challenges (chat_id, user_id, message_id, challenge_type, expected_answer, attempts, expires_at)
             VALUES (?, ?, ?, ?, ?, 0, ?)
             ON DUPLICATE KEY UPDATE message_id = VALUES(message_id), challenge_type = VALUES(challenge_type),
             expected_answer = VALUES(expected_answer), attempts = 0, expires_at = VALUES(expires_at)',
            [$chatId, $userId, $msgId ?: null, $mode, $expected, $expiresAt]
        );
    }

    public function handleVerificationCallback(string $callbackId, int $chatId, int $clickerId, int $targetUserId, string $answer, int $messageId): bool
    {
        $lang = $this->settings->getChatLanguage($chatId);
        if ($clickerId !== $targetUserId) {
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'captcha_not_yours'), true);
            return false;
        }

        $challenge = Connection::fetchOne(
            'SELECT * FROM captcha_challenges WHERE chat_id = ? AND user_id = ?',
            [$chatId, $targetUserId]
        );
        if ($challenge === null) {
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'captcha_expired'), true);
            return false;
        }

        if ((string) $challenge['expected_answer'] === $answer) {
            Connection::execute('DELETE FROM captcha_challenges WHERE id = ?', [(int) $challenge['id']]);
            Connection::execute(
                'UPDATE chat_members SET is_verified = 1 WHERE chat_id = ? AND user_id = ?',
                [$chatId, $targetUserId]
            );
            $this->api->unmuteUser($chatId, $targetUserId);
            if ($this->settings->isFeatureEnabled($chatId, 'captcha_delete_prompt_after') && $messageId > 0) {
                $this->api->deleteMessage($chatId, $messageId);
            }
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'captcha_passed'), false);
            return true;
        }

        $attempts = ((int) $challenge['attempts']) + 1;
        Connection::execute('UPDATE captcha_challenges SET attempts = ? WHERE id = ?', [$attempts, (int) $challenge['id']]);

        if ($attempts >= 3 && $this->settings->isFeatureEnabled($chatId, 'captcha_max_attempts_3')) {
            Connection::execute('DELETE FROM captcha_challenges WHERE id = ?', [(int) $challenge['id']]);
            if ($messageId > 0) {
                $this->api->deleteMessage($chatId, $messageId);
            }
            $this->api->banChatMember($chatId, $targetUserId, time() + 300);
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'captcha_failed_kick'), true);
            return false;
        }

        $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'captcha_wrong_answer'), true);
        return false;
    }

    /**
     * Sweeps expired CAPTCHAs (called periodically by poll.php or cron).
     */
    public function cleanupExpired(): int
    {
        $expired = Connection::fetchAll('SELECT * FROM captcha_challenges WHERE expires_at <= NOW() LIMIT 50');
        $handled = 0;

        foreach ($expired as $row) {
            $chatId = (int) $row['chat_id'];
            $userId = (int) $row['user_id'];
            $msgId = (int) ($row['message_id'] ?? 0);

            if ($msgId > 0) {
                $this->api->deleteMessage($chatId, $msgId);
            }
            $cfg = $this->settings->getSettings($chatId);
            $action = (string) ($cfg['captcha_fail_action'] ?? 'kick');

            if ($action === 'ban') {
                $this->api->banChatMember($chatId, $userId);
            } elseif ($action === 'kick') {
                $this->api->banChatMember($chatId, $userId, time() + 60);
                $this->api->unbanChatMember($chatId, $userId, true);
            }

            Connection::execute('DELETE FROM captcha_challenges WHERE id = ?', [(int) $row['id']]);
            $handled++;
        }

        return $handled;
    }

    /**
     * @return array{0: string, 1: string, 2: list<list<array<string, mixed>>>}
     */
    private function buildChallenge(int $chatId, int $userId, string $mode, string $lang, string $mention, int $timeout): array
    {
        if ($mode === 'math') {
            $a = random_int(2, 15);
            $b = random_int(2, 12);
            $ans = (string) ($a + $b);
            $options = [$ans, (string) ($a + $b + 2), (string) max(1, $a + $b - 1), (string) ($a + $b + 4)];
            shuffle($options);

            $row = [];
            foreach ($options as $opt) {
                $row[] = ['text' => $opt, 'callback_data' => "cap:ans:{$chatId}:{$userId}:{$opt}"];
            }
            $text = $this->i18n->get($lang, 'captcha_prompt_math', [
                'user' => $mention,
                'expr' => "{$a} + {$b}",
                'sec' => $timeout,
            ]);
            return [$text, $ans, [$row]];
        }

        if ($mode === 'emoji') {
            $pool = ['🛡️', '🚀', '🔑', '🌟', '🔥', '💎'];
            $target = $pool[array_rand($pool)];
            shuffle($pool);
            $row = [];
            foreach (array_slice($pool, 0, 4) as $idx => $emoji) {
                if ($idx === 3 && !in_array($target, array_slice($pool, 0, 3), true)) {
                    $emoji = $target;
                }
                $row[] = ['text' => $emoji, 'callback_data' => "cap:ans:{$chatId}:{$userId}:{$emoji}"];
            }
            shuffle($row);
            $text = $this->i18n->get($lang, 'captcha_prompt_emoji', [
                'user' => $mention,
                'emoji' => $target,
                'sec' => $timeout,
            ]);
            return [$text, $target, [$row]];
        }

        // Default transparent inline button or rules gate
        $btnLabel = $mode === 'rules'
            ? '📜 ' . $this->i18n->get($lang, 'btn_accept_rules')
            : '✅ ' . $this->i18n->get($lang, 'btn_verify_human');

        $text = $this->i18n->get($lang, 'captcha_prompt_button', [
            'user' => $mention,
            'sec' => $timeout,
        ]);

        return [
            $text,
            'pass',
            [[['text' => $btnLabel, 'callback_data' => "cap:ans:{$chatId}:{$userId}:pass"]]],
        ];
    }
}
