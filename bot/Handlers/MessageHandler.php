<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Handlers;

use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\I18n\Translator;
use AegisGuard\Bot\Security\InputValidator;
use AegisGuard\Bot\Security\IntentModerationLibrary;
use AegisGuard\Bot\Security\PermissionService;
use AegisGuard\Bot\Services\AdminRestrictionService;
use AegisGuard\Bot\Services\AutoInteractionService;
use AegisGuard\Bot\Services\AutomationService;
use AegisGuard\Bot\Services\CaptchaService;
use AegisGuard\Bot\Services\ChannelGuardService;
use AegisGuard\Bot\Services\ChatSettingsService;
use AegisGuard\Bot\Services\FederationService;
use AegisGuard\Bot\Services\ModerationService;
use AegisGuard\Bot\Services\ProtectionService;
use AegisGuard\Bot\Services\WelcomeService;
use AegisGuard\Bot\Telegram\ApiClient;
use AegisGuard\Bot\Telegram\Update;

/**
 * Main Update Processing Pipeline for Messages, Edits, Channel Posts,
 * Membership Events, Join Requests, Admin Timed Locks, and Auto-Interaction.
 */
final class MessageHandler
{
    public function __construct(
        private readonly ApiClient $api,
        private readonly ChatSettingsService $settings,
        private readonly PermissionService $permissions,
        private readonly ModerationService $moderation,
        private readonly ProtectionService $protection,
        private readonly ChannelGuardService $channelGuard,
        private readonly CaptchaService $captcha,
        private readonly WelcomeService $welcome,
        private readonly AutomationService $automation,
        private readonly AutoInteractionService $autoInteraction,
        private readonly AdminRestrictionService $adminRestrict,
        private readonly FederationService $federation,
        private readonly CommandHandler $commands,
        private readonly Translator $i18n
    ) {
    }

    public function handle(Update $update): void
    {
        if ($update->isChannelPost) {
            $chatId = $update->getChatId();
            if ($chatId !== 0) {
                $this->settings->ensureChat($chatId, 'channel', $update->getChatTitle(), $update->message['chat']['username'] ?? null);
            }
            $this->channelGuard->handleChannelPost($update);
            return;
        }

        if ($update->kind === 'my_chat_member' && $update->myChatMember !== null) {
            $this->handleBotMembershipChange($update);
            return;
        }

        if ($update->kind === 'chat_join_request' && $update->chatJoinRequest !== null) {
            $this->handleJoinRequest($update->chatJoinRequest);
            return;
        }

        if ($update->kind === 'chat_member' && $update->chatMember !== null) {
            $this->handleChatMemberUpdate($update->chatMember);
            return;
        }

        $msg = $update->message;
        if ($msg === null) {
            return;
        }

        $chatId = $update->getChatId();
        $chatType = $update->getChatType();
        $from = $update->getFromUser();
        $preferredLang = null;
        if ($chatType === 'private' && $from !== null) {
            $preferredLang = $this->i18n->detectUserLanguage(
                isset($from['language_code']) ? (string) $from['language_code'] : null,
                $this->settings->getBotDefaultLanguage()
            );
        }

        if ($chatId !== 0) {
            $this->settings->ensureChat($chatId, $chatType, $update->getChatTitle(), $msg['chat']['username'] ?? null, $preferredLang);
        }

        if ($from !== null) {
            $this->settings->ensureUser($from, $chatId);
        }

        // First thing when a user messages the bot in private chat: delete any blocked-command notice sent in groups/channels
        if ($chatType === 'private' && !$update->isEdited && $from !== null) {
            $userId = (int) ($from['id'] ?? 0);
            if ($userId > 0) {
                $notices = Connection::fetchAll(
                    'SELECT chat_id, notice_message_id FROM pending_group_notices WHERE user_id = ?',
                    [$userId]
                );
                foreach ($notices as $notice) {
                    $this->api->deleteMessage((int) $notice['chat_id'], (int) $notice['notice_message_id']);
                }
                if ($notices !== []) {
                    Connection::execute('DELETE FROM pending_group_notices WHERE user_id = ?', [$userId]);
                }

                if ($this->handlePendingAdminInput($chatId, $userId, $msg)) {
                    return;
                }
            }
        }

        // Handle new_chat_members & left_chat_member events
        if (isset($msg['new_chat_members']) && is_array($msg['new_chat_members']) && $update->isGroup()) {
            $this->handleNewMembers($chatId, $msg['chat'] ?? [], $msg['new_chat_members'], $update->getUserId());
        }
        if (isset($msg['left_chat_member']) && is_array($msg['left_chat_member']) && $update->isGroup()) {
            $this->welcome->sendGoodbye($chatId, $msg['left_chat_member'], $msg['chat'] ?? []);
            return;
        }

        // Security pipeline on group messages and edited messages
        if ($update->isGroup()) {
            $userId = $update->getUserId();
            $messageId = (int) ($msg['message_id'] ?? 0);

            if ($this->adminRestrict->enforceAdminMessageLock($chatId, $userId, $messageId)) {
                return;
            }

            if (!$this->permissions->isWhitelistedOrExempt($chatId, $userId)) {
                $fedBan = $this->federation->checkFedBanOnChat($chatId, $userId);
                if ($fedBan !== null && $this->settings->isFeatureEnabled($chatId, 'fed_auto_enforce_msg')) {
                    $this->api->deleteMessage($chatId, $messageId);
                    $this->api->banChatMember($chatId, $userId);
                    return;
                }

                if ($this->channelGuard->enforceForceSubscribe($chatId, $userId, $messageId)) {
                    return;
                }
            }

            if ($this->protection->inspectMessage($update)) {
                return;
            }

            if ($update->isEdited) {
                $editedText = trim($update->getText());
                if ($editedText !== '' && str_starts_with($editedText, '/') && ($userId <= 0 || !$this->permissions->isChatAdmin($chatId, $userId))) {
                    $this->api->deleteMessage($chatId, $messageId);
                    return;
                }
            }

            $text = $update->getText();
            if ($text !== '' && preg_match('/(?:^|\s)@admins?\b/i', $text) && $this->settings->isFeatureEnabled($chatId, 'at_admin_mention_alert')) {
                $this->notifyAdmins($chatId, $userId, $messageId, $text);
            }
        }

        if (!$update->isEdited && $this->commands->handle($update)) {
            return;
        }

        if (!$update->isEdited && $update->isGroup() && $this->handleNaturalModeration($update)) {
            return;
        }

        if (!$update->isEdited) {
            $this->automation->handleMessageAutomation($update);
            $this->autoInteraction->process($update);
        }
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function handlePendingAdminInput(int $chatId, int $userId, array $msg): bool
    {
        $conn = Connection::fetchOne('SELECT pending_input_action FROM admin_connections WHERE user_id = ?', [$userId]);
        $pending = (string) ($conn['pending_input_action'] ?? '');
        if ($pending === '') {
            return false;
        }

        $text = trim((string) ($msg['text'] ?? ''));
        if ($text !== '' && str_starts_with($text, '/')) {
            Connection::execute('UPDATE admin_connections SET pending_input_action = NULL WHERE user_id = ?', [$userId]);
            return false;
        }

        $lang = $this->settings->getChatLanguage($chatId);

        if (str_starts_with($pending, 'ai_add:')) {
            $parts = explode(':', $pending, 3);
            $targetChatId = (int) ($parts[1] ?? 0);
            $targetSender = (string) ($parts[2] ?? 'all');
            if ($targetChatId !== 0 && $this->permissions->isChatAdmin($targetChatId, $userId) && $text !== '') {
                $parsed = $this->autoInteraction->parseRulePayload($text);
                if ($parsed === null) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'ai_bad_format'));
                    return true;
                }
                $rid = $this->autoInteraction->addRule($targetChatId, $targetSender, $parsed['trigger'], $parsed['reply'], $userId);
                Connection::execute('UPDATE admin_connections SET pending_input_action = NULL WHERE user_id = ?', [$userId]);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'ai_rule_added', [
                    'id' => $rid,
                    'target' => $this->i18n->get($lang, 'ai_target_' . $targetSender),
                ]));
                return true;
            }
            Connection::execute('UPDATE admin_connections SET pending_input_action = NULL WHERE user_id = ?', [$userId]);
            return false;
        }

        if (!$this->permissions->isSudo($userId)) {
            return false;
        }

        if ($pending === 'bot_name' && $text !== '') {
            $newName = mb_substr($text, 0, 64, 'UTF-8');
            $this->settings->setBotState('bot_display_name', $newName);
            Connection::execute('UPDATE admin_connections SET pending_input_action = NULL WHERE user_id = ?', [$userId]);
            $this->api->sendMessage($chatId, $this->i18n->get($lang, 'bot_name_updated', [
                'bot_name' => InputValidator::escapeHtml($newName),
            ]));
            return true;
        }

        if ($pending === 'bot_icon' && !empty($msg['photo']) && is_array($msg['photo'])) {
            $largest = end($msg['photo']);
            if (is_array($largest) && !empty($largest['file_id'])) {
                $this->settings->setBotState('bot_icon_file_id', (string) $largest['file_id']);
                $this->settings->setBotState('bot_icon_enabled', '1');
                Connection::execute('UPDATE admin_connections SET pending_input_action = NULL WHERE user_id = ?', [$userId]);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'bot_icon_synced'));
                return true;
            }
        }

        return false;
    }

    private function handleBotMembershipChange(Update $update): void
    {
        $m = $update->myChatMember;
        if ($m === null) {
            return;
        }
        $chat = $m['chat'] ?? [];
        $chatId = (int) ($chat['id'] ?? 0);
        if ($chatId === 0) {
            return;
        }

        $newStatus = (string) ($m['new_chat_member']['status'] ?? 'left');
        $isActive = in_array($newStatus, ['administrator', 'member', 'restricted'], true) ? 1 : 0;
        $isAdmin = $newStatus === 'administrator' ? 1 : 0;

        $this->settings->ensureChat($chatId, (string) ($chat['type'] ?? 'supergroup'), (string) ($chat['title'] ?? ''), $chat['username'] ?? null);
        Connection::execute('UPDATE chats SET is_active = ?, bot_is_admin = ? WHERE chat_id = ?', [$isActive, $isAdmin, $chatId]);

        if (!empty($m['from']) && is_array($m['from'])) {
            $this->settings->ensureUser($m['from'], $chatId);
            if ($isAdmin === 1) {
                $adderId = (int) ($m['from']['id'] ?? 0);
                if ($adderId > 0) {
                    $this->channelGuard->getOrCreateGuard($chatId);
                    Connection::execute(
                        'UPDATE channel_guards SET owner_id = ? WHERE channel_id = ? AND owner_id = 0',
                        [$adderId, $chatId]
                    );
                }
            }
        }

        if ($isAdmin === 1) {
            $this->channelGuard->syncChatAdminsToSnapshots($chatId);
        }
    }

    /**
     * @param array<string, mixed> $req
     */
    private function handleJoinRequest(array $req): void
    {
        $chat = $req['chat'] ?? [];
        $user = $req['from'] ?? [];
        $chatId = (int) ($chat['id'] ?? 0);
        $userId = (int) ($user['id'] ?? 0);
        if ($chatId === 0 || $userId === 0) {
            return;
        }

        $this->settings->ensureChat($chatId, (string) ($chat['type'] ?? 'supergroup'), (string) ($chat['title'] ?? ''));
        $this->settings->ensureUser($user, $chatId);

        if ($this->moderation->isGloballyBanned($userId) || $this->federation->checkFedBanOnChat($chatId, $userId) !== null) {
            $this->api->declineChatJoinRequest($chatId, $userId);
            return;
        }

        $cfg = $this->settings->getSettings($chatId);
        if (!empty($cfg['features']['captcha_gate_enabled']) && ($cfg['captcha_mode'] ?? '') === 'join_request') {
            $userLang = $this->i18n->detectUserLanguage(
                isset($user['language_code']) ? (string) $user['language_code'] : null,
                $this->settings->getChatLanguage($chatId)
            );
            $title = InputValidator::escapeHtml((string) ($chat['title'] ?? (string) $chatId));
            $this->api->sendMessage($userId, $this->i18n->get($userLang, 'join_req_verify_prompt', ['chat' => $title]), [
                [['text' => '✅ ' . $this->i18n->get($userLang, 'btn_verify_join_req'), 'callback_data' => "cap:ans:{$chatId}:{$userId}:pass"]],
            ]);
            return;
        }
    }

    /**
     * @param array<string, mixed> $cm
     */
    private function handleChatMemberUpdate(array $cm): void
    {
        // Enforce Channel & Group Anti-Admin Deletion, Anti-Unauth Promote, and Nuke Shield
        $this->channelGuard->handleChatMemberSecurity($cm);

        $oldStatus = (string) ($cm['old_chat_member']['status'] ?? '');
        $newStatus = (string) ($cm['new_chat_member']['status'] ?? '');
        $user = $cm['new_chat_member']['user'] ?? [];
        $chat = $cm['chat'] ?? [];
        $chatId = (int) ($chat['id'] ?? 0);
        $userId = (int) ($user['id'] ?? 0);
        if ($chatId === 0 || $userId === 0) {
            return;
        }

        $chatType = (string) ($chat['type'] ?? 'supergroup');
        if ($chatType === 'channel') {
            return;
        }

        if (in_array($oldStatus, ['left', 'kicked'], true) && in_array($newStatus, ['member', 'restricted'], true)) {
            $memberRow = Connection::fetchOne('SELECT role FROM chat_members WHERE chat_id = ? AND user_id = ?', [$chatId, $userId]);
            if ($memberRow !== null && in_array($memberRow['role'], ['creator', 'admin'], true)) {
                return;
            }
            $this->handleNewMembers($chatId, $chat, [$user], (int) ($cm['from']['id'] ?? 0));
        }
    }

    /**
     * @param array<string, mixed> $chat
     * @param list<array<string, mixed>> $members
     */
    private function handleNewMembers(int $chatId, array $chat, array $members, int $inviterId): void
    {
        foreach ($members as $member) {
            $userId = (int) ($member['id'] ?? 0);
            if ($userId === 0) {
                continue;
            }
            $this->settings->ensureUser($member, $chatId);

            if (!empty($member['is_bot'])) {
                if ($this->settings->isLocked($chatId, 'bots') && !$this->permissions->isChatAdmin($chatId, $inviterId)) {
                    $this->api->banChatMember($chatId, $userId);
                }
                continue;
            }

            // Deduplicate double join events fired by both new_chat_members and chat_member
            $dedupKey = "join_seen_{$chatId}_{$userId}";
            $now = time();
            $lastSeen = (int) $this->settings->getBotState($dedupKey, '0');
            if ($lastSeen > 0 && ($now - $lastSeen) <= 15) {
                continue;
            }
            $this->settings->setBotState($dedupKey, (string) $now);

            if ($this->settings->isFeatureEnabled($chatId, 'global_ban_enforce') && $this->moderation->isGloballyBanned($userId)) {
                $this->api->banChatMember($chatId, $userId);
                continue;
            }
            if ($this->settings->isFeatureEnabled($chatId, 'fed_auto_enforce_join') && $this->federation->checkFedBanOnChat($chatId, $userId) !== null) {
                $this->api->banChatMember($chatId, $userId);
                continue;
            }

            if ($this->protection->trackJoinAndCheckRaid($chatId, $userId)) {
                continue;
            }

            if ($this->settings->isFeatureEnabled($chatId, 'captcha_gate_enabled')) {
                $this->captcha->challengeNewMember($chatId, $member);
            } else {
                $this->welcome->sendWelcome($chatId, $member, $chat);
            }
        }
    }

    /**
     * Handles plain-language moderation replies by group admins and moderators
     * without requiring slash commands (e.g., "mute", "mute for an hour", "block", "remove", "unblock").
     */
    private function handleNaturalModeration(Update $update): bool
    {
        $msg = $update->message;
        if ($msg === null || !$update->isGroup()) {
            return false;
        }

        $chatId = $update->getChatId();
        $actorId = $update->getUserId();
        $messageId = (int) ($msg['message_id'] ?? 0);
        if ($chatId === 0 || $actorId <= 0 || $messageId === 0) {
            return false;
        }

        if (!$this->permissions->isChatAdmin($chatId, $actorId)) {
            return false;
        }

        $text = trim($update->getText());
        if ($text === '') {
            return false;
        }

        $hasReply = isset($msg['reply_to_message']['message_id']);
        $intent = IntentModerationLibrary::parse($text, $hasReply);
        if ($intent === null) {
            return false;
        }

        $action = $intent['action'];
        $duration = $intent['duration_sec'];
        $reason = $intent['reason'];
        $lang = $this->settings->getChatLanguage($chatId);

        if ($action === 'delete') {
            $repliedMsgId = (int) ($msg['reply_to_message']['message_id'] ?? 0);
            if ($repliedMsgId <= 0) {
                return false;
            }
            $this->api->deleteMessage($chatId, $repliedMsgId);
            $this->api->deleteMessage($chatId, $messageId);
            $this->api->sendMessage($chatId, $this->i18n->get($lang, 'mod_msg_deleted'));
            return true;
        }

        if ($action === 'pin') {
            $repliedMsgId = (int) ($msg['reply_to_message']['message_id'] ?? 0);
            if ($repliedMsgId <= 0) {
                return false;
            }
            $res = $this->api->pinChatMessage($chatId, $repliedMsgId);
            $replyKey = !empty($res['ok']) ? 'mod_msg_pinned' : 'err_bot_missing_perm';
            $this->api->sendMessage($chatId, $this->i18n->get($lang, $replyKey), null, ['reply_to_message_id' => $messageId]);
            return true;
        }

        if ($action === 'unpin') {
            $repliedMsgId = isset($msg['reply_to_message']['message_id']) ? (int) $msg['reply_to_message']['message_id'] : null;
            $res = $this->api->unpinChatMessage($chatId, $repliedMsgId);
            $replyKey = !empty($res['ok']) ? 'mod_msg_unpinned' : 'err_bot_missing_perm';
            $this->api->sendMessage($chatId, $this->i18n->get($lang, $replyKey), null, ['reply_to_message_id' => $messageId]);
            return true;
        }

        $targetId = $this->resolveNaturalTarget($msg, $intent['target_token']);
        if ($targetId === null || $targetId <= 0) {
            $this->api->sendMessage($chatId, $this->i18n->get($lang, 'err_need_target'), null, ['reply_to_message_id' => $messageId]);
            return true;
        }

        $res = match ($action) {
            'mute' => $this->moderation->muteUser($chatId, $targetId, $actorId, $reason, $duration, false, $messageId),
            'unmute' => $this->moderation->unmuteUser($chatId, $targetId, $actorId, false, $messageId),
            'ban' => $this->moderation->banUser($chatId, $targetId, $actorId, $reason, $duration, false, $messageId),
            'unban' => $this->executeCombinedUnblock($chatId, $targetId, $actorId, $messageId),
            'kick' => $this->moderation->kickUser($chatId, $targetId, $actorId, $reason, false, $messageId),
            'warn' => $this->moderation->warnUser($chatId, $targetId, $actorId, $reason, false, $messageId),
            'unwarn' => $this->executeUnwarnReply($chatId, $targetId, $actorId, $lang, $messageId),
            default => ['ok' => false],
        };

        if (empty($res['ok']) && isset($res['error'])) {
            $errKey = $res['error'] === 'cannot_mod_admin' ? 'err_cannot_mod_admin' : 'err_bot_missing_perm';
            $this->api->sendMessage($chatId, $this->i18n->get($lang, $errKey), null, ['reply_to_message_id' => $messageId]);
        }

        return true;
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function resolveNaturalTarget(array $msg, ?string $token): ?int
    {
        if (isset($msg['reply_to_message']['from']['id'])) {
            return (int) $msg['reply_to_message']['from']['id'];
        }
        if ($token === null || $token === '') {
            return null;
        }
        if (preg_match('/^\d+$/', $token)) {
            return (int) $token;
        }
        if (str_starts_with($token, '@')) {
            $uname = ltrim($token, '@');
            $row = Connection::fetchOne('SELECT user_id FROM users WHERE LOWER(username) = LOWER(?)', [$uname]);
            if ($row !== null) {
                return (int) $row['user_id'];
            }
        }
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function executeCombinedUnblock(int $chatId, int $targetId, int $actorId, int $replyToMsgId): array
    {
        $res = $this->moderation->unbanUser($chatId, $targetId, $actorId, false, $replyToMsgId);
        $this->moderation->unmuteUser($chatId, $targetId, $actorId, true);
        return $res;
    }

    /**
     * @return array<string, mixed>
     */
    private function executeUnwarnReply(int $chatId, int $targetId, int $actorId, string $lang, int $replyToMsgId): array
    {
        $left = $this->moderation->removeLastWarn($chatId, $targetId, $actorId);
        $this->api->sendMessage($chatId, $this->i18n->get($lang, 'mod_unwarn_ok', [
            'user' => InputValidator::userMention($targetId, (string) $targetId),
            'left' => $left,
        ]), null, ['reply_to_message_id' => $replyToMsgId]);
        return ['ok' => true];
    }

    private function notifyAdmins(int $chatId, int $reporterId, int $messageId, string $text): void
    {
        $ticketId = $this->automation->createTicket($chatId, $reporterId, null, $messageId, $text);
        $lang = $this->settings->getChatLanguage($chatId);
        $this->api->sendMessage(
            $chatId,
            $this->i18n->get($lang, 'admins_notified', ['ticket' => $ticketId]),
            null,
            ['reply_to_message_id' => $messageId]
        );
    }
}
