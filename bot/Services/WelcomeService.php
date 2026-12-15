<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Services;

use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\I18n\Translator;
use AegisGuard\Bot\Security\InputValidator;
use AegisGuard\Bot\Telegram\ApiClient;

/**
 * Welcome & Goodbye Onboarding Engine with template variables,
 * transparent inline buttons, delete-previous-welcome, and rules button.
 */
final class WelcomeService
{
    public function __construct(
        private readonly ApiClient $api,
        private readonly ChatSettingsService $settings,
        private readonly Translator $i18n
    ) {
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $chat
     */
    public function sendWelcome(int $chatId, array $user, array $chat): void
    {
        if (!empty($user['is_bot'])) {
            return;
        }
        if (!$this->settings->isFeatureEnabled($chatId, 'welcome_enabled')) {
            return;
        }

        $row = Connection::fetchOne('SELECT * FROM welcomes WHERE chat_id = ?', [$chatId]);
        if ($row !== null && empty($row['welcome_enabled'])) {
            return;
        }

        $lang = $this->settings->getChatLanguage($chatId);
        $rawTemplate = !empty($row['welcome_text'])
            ? (string) $row['welcome_text']
            : $this->i18n->get($lang, 'default_welcome');

        $rendered = $this->interpolate($rawTemplate, $chatId, $user, $chat);
        $parsed = InputValidator::parseButtonMarkup($rendered);
        $keyboard = $parsed['keyboard'];

        if (!empty($row['welcome_buttons_json'])) {
            $savedButtons = json_decode((string) $row['welcome_buttons_json'], true);
            if (is_array($savedButtons)) {
                $keyboard = array_merge($keyboard, $savedButtons);
            }
        }

        $showRulesBtn = $row === null || !empty($row['send_rules_button']);
        if ($showRulesBtn && $this->settings->isFeatureEnabled($chatId, 'welcome_rules_button')) {
            $keyboard[] = [
                ['text' => '📜 ' . $this->i18n->get($lang, 'btn_rules'), 'callback_data' => "rule:show:{$chatId}"],
            ];
        }

        if (($row === null || !empty($row['delete_last_welcome'])) && !empty($row['last_welcome_msg_id'])) {
            $this->api->deleteMessage($chatId, (int) $row['last_welcome_msg_id']);
        }

        $sent = $this->api->sendMessage($chatId, $parsed['clean_text'], $keyboard !== [] ? $keyboard : null);
        $sentId = (int) ($sent['result']['message_id'] ?? 0);

        if ($sentId > 0) {
            Connection::execute(
                'INSERT INTO welcomes (chat_id, welcome_enabled, last_welcome_msg_id)
                 VALUES (?, 1, ?)
                 ON DUPLICATE KEY UPDATE last_welcome_msg_id = VALUES(last_welcome_msg_id)',
                [$chatId, $sentId]
            );
        }
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $chat
     */
    public function sendGoodbye(int $chatId, array $user, array $chat): void
    {
        if (!$this->settings->isFeatureEnabled($chatId, 'goodbye_enabled')) {
            return;
        }
        $row = Connection::fetchOne('SELECT goodbye_enabled, goodbye_text FROM welcomes WHERE chat_id = ?', [$chatId]);
        $lang = $this->settings->getChatLanguage($chatId);
        $template = !empty($row['goodbye_text'])
            ? (string) $row['goodbye_text']
            : $this->i18n->get($lang, 'default_goodbye');

        $text = $this->interpolate($template, $chatId, $user, $chat);
        $this->api->sendMessage($chatId, $text);
    }

    public function setWelcomeText(int $chatId, string $rawText): void
    {
        $parsed = InputValidator::parseButtonMarkup($rawText);
        $btnJson = $parsed['keyboard'] !== [] ? json_encode($parsed['keyboard'], JSON_UNESCAPED_UNICODE) : null;

        Connection::execute(
            'INSERT INTO welcomes (chat_id, welcome_enabled, welcome_text, welcome_buttons_json)
             VALUES (?, 1, ?, ?)
             ON DUPLICATE KEY UPDATE welcome_enabled = 1, welcome_text = VALUES(welcome_text), welcome_buttons_json = VALUES(welcome_buttons_json)',
            [$chatId, $parsed['clean_text'], $btnJson]
        );
        $this->settings->setFeature($chatId, 'welcome_enabled', true);
    }

    public function setGoodbyeText(int $chatId, string $rawText): void
    {
        Connection::execute(
            'INSERT INTO welcomes (chat_id, goodbye_enabled, goodbye_text)
             VALUES (?, 1, ?)
             ON DUPLICATE KEY UPDATE goodbye_enabled = 1, goodbye_text = VALUES(goodbye_text)',
            [$chatId, $rawText]
        );
        $this->settings->setFeature($chatId, 'goodbye_enabled', true);
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $chat
     */
    private function interpolate(string $template, int $chatId, array $user, array $chat): string
    {
        $userId = (int) ($user['id'] ?? 0);
        $mentionAllowed = $this->settings->isFeatureEnabled($chatId, 'welcome_mention_user');
        $first = $mentionAllowed ? InputValidator::escapeHtml((string) ($user['first_name'] ?? '')) : '';
        $last = $mentionAllowed ? InputValidator::escapeHtml((string) ($user['last_name'] ?? '')) : '';
        $fullname = $mentionAllowed ? trim($first . ' ' . $last) : '';
        $username = ($mentionAllowed && !empty($user['username'])) ? '@' . InputValidator::escapeHtml((string) $user['username']) : $first;
        $mention = $mentionAllowed && $fullname !== '' ? InputValidator::userMention($userId, $fullname) : '';
        $chatTitle = InputValidator::escapeHtml((string) ($chat['title'] ?? 'Group'));

        $countRes = $this->api->getChatMemberCount($chatId);
        $count = (int) ($countRes['result'] ?? 0);

        $chatRow = Connection::fetchOne('SELECT rules_text FROM chats WHERE chat_id = ?', [$chatId]);
        $rules = InputValidator::escapeHtml((string) ($chatRow['rules_text'] ?? ''));

        return strtr($template, [
            '{first}' => $first,
            '{last}' => $last,
            '{fullname}' => $fullname,
            '{username}' => $username,
            '{mention}' => $mention,
            '{id}' => (string) $userId,
            '{chatname}' => $chatTitle,
            '{count}' => (string) $count,
            '{rules}' => $rules,
        ]);
    }
}
