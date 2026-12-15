<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Handlers;

use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\I18n\Translator;
use AegisGuard\Bot\Security\InputValidator;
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
        if ($chatId !== 0) {
            $this->settings->ensureChat($chatId, $chatType, $update->getChatTitle(), $msg['chat']['username'] ?? null);
        }

        $from = $update->getFromUser();
        if ($from !== null) {
            $this->settings->ensureUser($from, $chatId);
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

            // Enforce timed administrator message restrictions (hours/days)
            if ($this->adminRestrict->enforceAdminMessageLock($chatId, $userId, $messageId)) {
                return;
            }

            // Check Federation ban if not exempt
            if (!$this->permissions->isWhitelistedOrExempt($chatId, $userId)) {
                $fedBan = $this->federation->checkFedBanOnChat($chatId, $userId);
                if ($fedBan !== null && $this->settings->isFeatureEnabled($chatId, 'fed_auto_enforce_msg')) {
                    $this->api->deleteMessage($chatId, $messageId);
                    $this->api->banChatMember($chatId, $userId);
                    return;
                }

                // Force-subscribe gate
                if ($this->channelGuard->enforceForceSubscribe($chatId, $userId, $messageId)) {
                    return;
                }
            }

            // Anti-edit bypass check + full protection/locks/flood/blacklist pipeline
            if ($this->protection->inspectMessage($update)) {
                return;
            }

            // @admin alert trigger
            $text = $update->getText();
            if ($text !== '' && preg_match('/(?:^|\s)@admins?\b/i', $text) && $this->settings->isFeatureEnabled($chatId, 'at_admin_mention_alert')) {
                $this->notifyAdmins($chatId, $userId, $messageId, $text);
            }
        }

        // Command dispatch (do not re-run commands on edits)
        if (!$update->isEdited && $this->commands->handle($update)) {
            return;
        }

        // Filters, #notes, reputation, XP, AFK, and Automatic Interactions
        if (!$update->isEdited) {
            $this->automation->handleMessageAutomation($update);
            $this->autoInteraction->process($update);
        }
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
            $this->api->sendMessage($userId, "🛡️ Please solve verification to join <b>" . InputValidator::escapeHtml((string) ($chat['title'] ?? 'Group')) . "</b>.", [
                [['text' => '✅ Verify & Join', 'callback_data' => "cap:ans:{$chatId}:{$userId}:pass"]],
            ]);
            return;
        }
    }

    /**
     * @param array<string, mixed> $cm
     */
    private function handleChatMemberUpdate(array $cm): void
    {
        $oldStatus = (string) ($cm['old_chat_member']['status'] ?? '');
        $newStatus = (string) ($cm['new_chat_member']['status'] ?? '');
        $user = $cm['new_chat_member']['user'] ?? [];
        $chat = $cm['chat'] ?? [];
        $chatId = (int) ($chat['id'] ?? 0);
        if ($chatId === 0 || empty($user['id'])) {
            return;
        }

        if (in_array($oldStatus, ['left', 'kicked'], true) && in_array($newStatus, ['member', 'restricted'], true)) {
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

            // Lock unauthorized bot additions
            if (!empty($member['is_bot']) && $this->settings->isLocked($chatId, 'bots')) {
                if (!$this->permissions->isChatAdmin($chatId, $inviterId)) {
                    $this->api->banChatMember($chatId, $userId);
                    continue;
                }
            }

            // Global ban & Federation ban enforcement on join
            if ($this->settings->isFeatureEnabled($chatId, 'global_ban_enforce') && $this->moderation->isGloballyBanned($userId)) {
                $this->api->banChatMember($chatId, $userId);
                continue;
            }
            if ($this->settings->isFeatureEnabled($chatId, 'fed_auto_enforce_join') && $this->federation->checkFedBanOnChat($chatId, $userId) !== null) {
                $this->api->banChatMember($chatId, $userId);
                continue;
            }

            // Anti-Raid burst check
            if ($this->protection->trackJoinAndCheckRaid($chatId, $userId)) {
                continue;
            }

            // CAPTCHA gate vs immediate Welcome
            if ($this->settings->isFeatureEnabled($chatId, 'captcha_gate_enabled')) {
                $this->captcha->challengeNewMember($chatId, $member);
            } else {
                $this->welcome->sendWelcome($chatId, $member, $chat);
            }
        }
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
