<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Services;

use AegisGuard\Bot\Config\Env;
use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\I18n\Translator;
use AegisGuard\Bot\Security\InputValidator;
use AegisGuard\Bot\Security\PermissionService;
use AegisGuard\Bot\Security\ProfanityLibrary;
use AegisGuard\Bot\Telegram\ApiClient;
use AegisGuard\Bot\Telegram\Update;

/**
 * Channel & Group Admin Protection + Force-Subscribe Gatekeeper:
 * - Anti-Admin Deletion & Auto-Restore (for channels and groups)
 * - Anti-Unauthorized Admin Promotion & Admin Nuke Shield
 * - Anti-duplicate / anti-stolen channel media by file_unique_id hash
 * - Anti-external forward & auto-footer in channels
 * - Force-subscribe check before group chat
 */
final class ChannelGuardService
{
    private const ADMIN_RIGHT_KEYS = [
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

    public function __construct(
        private readonly ApiClient $api,
        private readonly ChatSettingsService $settings,
        private readonly PermissionService $permissions,
        private readonly Translator $i18n,
        private readonly ?AutoInteractionService $autoInteraction = null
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

        $postText = trim((string) ($post['text'] ?? $post['caption'] ?? ''));
        $senderId = (int) ($post['from']['id'] ?? 0);

        if ($postText !== '' && str_starts_with($postText, '/')) {
            $firstWord = strtolower((string) (preg_split('/\s+/', $postText, 2)[0] ?? ''));
            $cmdToken = explode('@', $firstWord, 2)[0];
            $cmdName = substr($cmdToken, 1);
            if ($cmdName !== '' && preg_match('/^[a-z0-9_]+$/', $cmdName) === 1) {
                $botOnly = ['start', 'admin', 'mypanel', 'panel', 'settings', 'menu', 'dashboard', 'setbotname', 'setbotlang', 'setboticon'];
                if (!$update->isEdited && in_array($cmdName, $botOnly, true)) {
                    $this->api->deleteMessage($channelId, $messageId);
                    $lang = $this->settings->getChatLanguage($channelId);
                    $botUsername = ltrim(Env::get('BOT_USERNAME', 'AegisGuardBot'), '@');
                    $noticeRes = $this->api->sendMessage(
                        $channelId,
                        $this->i18n->get($lang, 'err_cmd_bot_only'),
                        [[['text' => '🤖 ' . $this->i18n->get($lang, 'btn_contact_bot'), 'url' => "https://t.me/{$botUsername}?start=grp_{$channelId}"]]]
                    );
                    $noticeMsgId = (int) ($noticeRes['result']['message_id'] ?? 0);
                    if ($noticeMsgId > 0 && $senderId > 0) {
                        Connection::execute(
                            'INSERT INTO pending_group_notices (user_id, chat_id, notice_message_id) VALUES (?, ?, ?)',
                            [$senderId, $channelId, $noticeMsgId]
                        );
                    }
                    return;
                }

                // Delete ANY command sent in channel by a member who is not an admin/moderator
                if ($senderId === 0 || !$this->permissions->isChatAdmin($channelId, $senderId)) {
                    $this->api->deleteMessage($channelId, $messageId);
                    return;
                }
            }
        }

        $guard = $this->getOrCreateGuard($channelId);

        // 1. Anti-external forward in protected channel
        $antiForward = !empty($guard['anti_external_forward']) || $this->settings->isFeatureEnabled($channelId, 'channel_anti_external_forward');
        if (!$update->isEdited && $antiForward && (isset($post['forward_origin']) || isset($post['forward_from_chat']))) {
            $this->api->deleteMessage($channelId, $messageId);
            return;
        }

        // 2. Anti-duplicate / anti-stolen media hash check
        $antiDup = !empty($guard['anti_duplicate_media']) || $this->settings->isFeatureEnabled($channelId, 'channel_anti_duplicate_media');
        if (!$update->isEdited && $antiDup) {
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

        // 3. Channel Content Protection (profanity / links / scam / custom blocklist) for non-admin or open-shield channels
        if ($postText !== '' && ($senderId === 0 || !$this->permissions->isChatAdmin($channelId, $senderId))) {
            $entities = is_array($post['entities'] ?? null) ? $post['entities'] : (is_array($post['caption_entities'] ?? null) ? $post['caption_entities'] : []);
            $openShield = $this->settings->isFeatureEnabled($channelId, 'open_chat_shield_mode');

            if ($this->settings->isFeatureEnabled($channelId, 'channel_post_link_strip') || $openShield) {
                if (ProfanityLibrary::containsTelegramChannelLink($postText, $entities) !== null || InputValidator::extractUrls($postText, $entities) !== []) {
                    $this->api->deleteMessage($channelId, $messageId);
                    return;
                }
            }

            $checkEn = $this->settings->isFeatureEnabled($channelId, 'profanity_filter_en') || $openShield;
            $checkAr = $this->settings->isFeatureEnabled($channelId, 'profanity_filter_ar') || $openShield;
            $checkMulti = $this->settings->isFeatureEnabled($channelId, 'profanity_filter_multi') || $openShield;
            $checkLeet = $this->settings->isFeatureEnabled($channelId, 'profanity_leetspeak_guard') || $openShield;
            if (($checkEn || $checkAr || $checkMulti) && ProfanityLibrary::containsOffensiveLanguage($postText, $checkEn, $checkAr, $checkMulti, $checkLeet) !== null) {
                $this->api->deleteMessage($channelId, $messageId);
                return;
            }

            if ($this->settings->isFeatureEnabled($channelId, 'blocklist_words_enabled')) {
                $rows = Connection::fetchAll('SELECT pattern, is_regex FROM blacklists WHERE chat_id = ?', [$channelId]);
                $lowerPost = mb_strtolower($postText, 'UTF-8');
                foreach ($rows as $row) {
                    $pat = (string) $row['pattern'];
                    $matched = !empty($row['is_regex'])
                        ? ($this->settings->isFeatureEnabled($channelId, 'blocklist_regex_enabled') && InputValidator::matchSafeRegex($pat, $postText))
                        : str_contains($lowerPost, mb_strtolower($pat, 'UTF-8'));
                    if ($matched) {
                        $this->api->deleteMessage($channelId, $messageId);
                        return;
                    }
                }
            }
        }

        // 4. Auto-footer / watermark injection on text or caption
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

        // 5. Custom channel auto-interactions (admin/channel post rules)
        if (!$update->isEdited && empty($post['from']['is_bot']) && $postText !== '' && $this->autoInteraction !== null) {
            $this->autoInteraction->processChannelPost($channelId, $messageId, $postText);
        }
    }

    /**
     * Snapshots current chat administrators (group or channel) for restoration protection.
     */
    public function syncChatAdminsToSnapshots(int $chatId): void
    {
        $res = $this->api->getChatAdministrators($chatId);
        $admins = $res['result'] ?? [];
        if (!is_array($admins)) {
            return;
        }
        $botId = $this->getBotUserId();

        foreach ($admins as $adm) {
            $user = $adm['user'] ?? [];
            $uid = (int) ($user['id'] ?? 0);
            $status = (string) ($adm['status'] ?? '');
            if ($uid <= 0 || $uid === $botId) {
                continue;
            }
            $this->settings->ensureUser($user, $chatId);
            $dbRole = $status === 'creator' ? 'creator' : 'admin';
            Connection::execute(
                'INSERT INTO chat_members (chat_id, user_id, role) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE role = VALUES(role)',
                [$chatId, $uid, $dbRole]
            );
            $rights = $this->extractAdminRights($adm);
            $this->upsertSnapshot($chatId, $uid, $status, $rights, false);

            if ($status === 'creator') {
                $this->getOrCreateGuard($chatId);
                Connection::execute(
                    'UPDATE channel_guards SET owner_id = ? WHERE channel_id = ? AND owner_id = 0',
                    [$uid, $chatId]
                );
            }
        }
    }

    /**
     * Protects Channels and Groups against:
     * - Appointed admins deleting/demoting other admins (removes rogue admin + restores deleted admin)
     * - Unauthorized admin promotions
     * - Admin mass-ban / nuke attacks
     * - Promotion privilege escalation
     *
     * @param array<string, mixed> $cm
     */
    public function handleChatMemberSecurity(array $cm): void
    {
        $chat = $cm['chat'] ?? [];
        $chatId = (int) ($chat['id'] ?? 0);
        if ($chatId === 0) {
            return;
        }
        $chatType = (string) ($chat['type'] ?? 'supergroup');
        $chatTitle = (string) ($chat['title'] ?? (string) $chatId);
        $this->settings->ensureChat($chatId, $chatType, $chatTitle, $chat['username'] ?? null);

        $oldMember = is_array($cm['old_chat_member'] ?? null) ? $cm['old_chat_member'] : [];
        $newMember = is_array($cm['new_chat_member'] ?? null) ? $cm['new_chat_member'] : [];
        $oldStatus = (string) ($oldMember['status'] ?? '');
        $newStatus = (string) ($newMember['status'] ?? '');

        $victim = is_array($newMember['user'] ?? null)
            ? $newMember['user']
            : (is_array($oldMember['user'] ?? null) ? $oldMember['user'] : []);
        $victimId = (int) ($victim['id'] ?? 0);
        $actor = is_array($cm['from'] ?? null) ? $cm['from'] : [];
        $actorId = (int) ($actor['id'] ?? 0);
        $botId = $this->getBotUserId();

        if ($victimId <= 0 || $victimId === $botId) {
            return;
        }
        if ($actor !== []) {
            $this->settings->ensureUser($actor, $chatId);
        }
        $this->settings->ensureUser($victim, $chatId);

        $guard = $this->getOrCreateGuard($chatId);
        $lang = $this->settings->getChatLanguage($chatId);

        // 1. Auto-restore admin rights immediately when a previously deleted admin rejoins via invite link
        if (in_array($newStatus, ['member', 'restricted'], true)) {
            $snap = Connection::fetchOne(
                'SELECT permissions_json, pending_restore FROM admin_snapshots WHERE chat_id = ? AND user_id = ?',
                [$chatId, $victimId]
            );
            if ($snap !== null && !empty($snap['pending_restore'])) {
                $rights = json_decode((string) $snap['permissions_json'], true);
                if (!is_array($rights) || $rights === []) {
                    $rights = $this->defaultAdminRights($chatType);
                }
                if ($this->settings->isFeatureEnabled($chatId, 'lock_admin_promote_right')) {
                    $rights['can_promote_members'] = false;
                }
                $this->api->promoteChatMemberWithRights($chatId, $victimId, $rights);
                Connection::execute(
                    'UPDATE admin_snapshots SET pending_restore = 0 WHERE chat_id = ? AND user_id = ?',
                    [$chatId, $victimId]
                );
                Connection::execute(
                    'INSERT INTO chat_members (chat_id, user_id, role) VALUES (?, ?, "admin")
                     ON DUPLICATE KEY UPDATE role = "admin"',
                    [$chatId, $victimId]
                );
                return;
            }
        }

        // 2. Track newly promoted admins & guard against unauthorized promotion / promote escalation
        if (in_array($newStatus, ['administrator', 'creator'], true)) {
            if ($newStatus === 'creator') {
                Connection::execute('UPDATE channel_guards SET owner_id = ? WHERE channel_id = ?', [$victimId, $chatId]);
            }

            if (
                $newStatus === 'administrator'
                && !in_array($oldStatus, ['administrator', 'creator'], true)
                && $actorId > 0
                && $actorId !== $botId
                && $actorId !== $victimId
            ) {
                $blockUnauth = !empty($guard['anti_unauth_promote']) || $this->settings->isFeatureEnabled($chatId, 'anti_unauth_admin_promote');
                if ($blockUnauth && !$this->permissions->isChatCreator($chatId, $actorId) && !$this->permissions->isSudo($actorId)) {
                    $empty = $this->emptyAdminRights();
                    $this->api->promoteChatMemberWithRights($chatId, $victimId, $empty);
                    $this->api->promoteChatMemberWithRights($chatId, $actorId, $empty);
                    Connection::execute(
                        'UPDATE chat_members SET role = "member" WHERE chat_id = ? AND user_id IN (?, ?)',
                        [$chatId, $victimId, $actorId]
                    );
                    $this->settings->logAudit($chatId, $actorId, 'anti_unauth_promote', ['victim' => $victimId]);
                    $this->notifyOwnerAndCreator($chatId, $guard, $lang, 'alert_unauth_promote_blocked', [
                        'chat' => InputValidator::escapeHtml($chatTitle),
                        'chat_id' => $chatId,
                        'actor' => $this->formatUserRef($actor, $actorId),
                        'victim' => $this->formatUserRef($victim, $victimId),
                    ]);
                    return;
                }
            }

            $rights = $this->extractAdminRights($newMember);
            if ($newStatus === 'administrator' && $this->settings->isFeatureEnabled($chatId, 'lock_admin_promote_right') && !empty($rights['can_promote_members'])) {
                $rights['can_promote_members'] = false;
                $this->api->promoteChatMemberWithRights($chatId, $victimId, $rights);
            }

            $this->upsertSnapshot($chatId, $victimId, $newStatus, $rights, false);
            Connection::execute(
                'INSERT INTO chat_members (chat_id, user_id, role) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE role = VALUES(role)',
                [$chatId, $victimId, $newStatus === 'creator' ? 'creator' : 'admin']
            );
            return;
        }

        // 3. Anti-Admin Deletion Guard (appointed admin removed or demoted another admin)
        if ($oldStatus === 'administrator' && in_array($newStatus, ['left', 'kicked', 'member', 'restricted'], true)) {
            if ($actorId <= 0 || $actorId === $victimId || $actorId === $botId) {
                return;
            }
            if ($this->permissions->isChatCreator($chatId, $actorId) || $this->permissions->isSudo($actorId)) {
                Connection::execute('DELETE FROM admin_snapshots WHERE chat_id = ? AND user_id = ?', [$chatId, $victimId]);
                return;
            }

            $guardActive = !empty($guard['anti_admin_deletion']) || $this->settings->isFeatureEnabled($chatId, 'anti_admin_deletion_guard');
            if (!$guardActive) {
                return;
            }

            // Strip offending admin rights and ban them from the channel/group
            $this->api->promoteChatMemberWithRights($chatId, $actorId, $this->emptyAdminRights());
            $this->api->banChatMember($chatId, $actorId);
            Connection::execute(
                'UPDATE admin_registrations SET is_active = 0 WHERE chat_id = ? AND user_id = ?',
                [$chatId, $actorId]
            );
            Connection::execute(
                'INSERT INTO chat_members (chat_id, user_id, role) VALUES (?, ?, "banned")
                 ON DUPLICATE KEY UPDATE role = "banned"',
                [$chatId, $actorId]
            );
            $this->settings->logAudit($chatId, $actorId, 'anti_admin_deletion', [
                'victim' => $victimId,
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
            ]);

            // Load victim's previous rights
            $snap = Connection::fetchOne(
                'SELECT permissions_json FROM admin_snapshots WHERE chat_id = ? AND user_id = ?',
                [$chatId, $victimId]
            );
            $rights = ($snap !== null) ? json_decode((string) $snap['permissions_json'], true) : null;
            if (!is_array($rights) || $rights === []) {
                $rights = $this->extractAdminRights($oldMember);
                if ($rights === []) {
                    $rights = $this->defaultAdminRights($chatType);
                }
            }
            if ($this->settings->isFeatureEnabled($chatId, 'lock_admin_promote_right')) {
                $rights['can_promote_members'] = false;
            }

            if ($newStatus === 'kicked') {
                $this->api->unbanChatMember($chatId, $victimId, true);
            }

            $restoredDirectly = false;
            if (in_array($newStatus, ['member', 'restricted'], true)) {
                $promRes = $this->api->promoteChatMemberWithRights($chatId, $victimId, $rights);
                $restoredDirectly = !empty($promRes['ok']);
            }

            if ($restoredDirectly) {
                $this->upsertSnapshot($chatId, $victimId, 'administrator', $rights, false);
                Connection::execute(
                    'INSERT INTO chat_members (chat_id, user_id, role) VALUES (?, ?, "admin")
                     ON DUPLICATE KEY UPDATE role = "admin"',
                    [$chatId, $victimId]
                );
                $this->notifyOwnerAndCreator($chatId, $guard, $lang, 'alert_admin_deleted_restored', [
                    'chat' => InputValidator::escapeHtml($chatTitle),
                    'chat_id' => $chatId,
                    'actor' => $this->formatUserRef($actor, $actorId),
                    'victim' => $this->formatUserRef($victim, $victimId),
                ]);
            } else {
                // Victim was kicked/removed from channel or group: mark pending restore and PM single-use invite link
                $this->upsertSnapshot($chatId, $victimId, 'administrator', $rights, true);
                $invRes = $this->api->createChatInviteLink($chatId, 1, 'Admin Restore');
                $inviteLink = (string) ($invRes['result']['invite_link'] ?? '');
                if ($inviteLink !== '') {
                    $victimLang = $this->settings->getChatLanguage($victimId);
                    $this->api->sendMessage($victimId, $this->i18n->get($victimLang, 'pm_restored_channel_invite', [
                        'chat' => InputValidator::escapeHtml($chatTitle),
                        'invite_link' => InputValidator::escapeHtml($inviteLink),
                    ]));
                }
                $this->notifyOwnerAndCreator($chatId, $guard, $lang, 'alert_admin_deleted_invite_sent', [
                    'chat' => InputValidator::escapeHtml($chatTitle),
                    'chat_id' => $chatId,
                    'actor' => $this->formatUserRef($actor, $actorId),
                    'victim' => $this->formatUserRef($victim, $victimId),
                ]);
            }
            return;
        }

        // 4. Anti-Admin-Nuke Shield: detect rogue admin mass-banning regular members in a short window
        if ($newStatus === 'kicked' && $oldStatus !== 'kicked' && $actorId > 0 && $actorId !== $botId && $actorId !== $victimId) {
            $nukeGuard = !empty($guard['anti_admin_nuke']) || $this->settings->isFeatureEnabled($chatId, 'anti_admin_nuke_shield');
            if ($nukeGuard && !$this->permissions->isChatCreator($chatId, $actorId) && !$this->permissions->isSudo($actorId)) {
                $key = "nuke_{$chatId}_{$actorId}";
                $raw = $this->settings->getBotState($key, '');
                $now = time();
                $count = 1;
                if ($raw !== '' && str_contains($raw, ':')) {
                    [$tsStr, $cntStr] = explode(':', $raw, 2);
                    if (($now - (int) $tsStr) <= 60) {
                        $count = ((int) $cntStr) + 1;
                    }
                }
                $this->settings->setBotState($key, "{$now}:{$count}");

                if ($count >= 5) {
                    $this->api->promoteChatMemberWithRights($chatId, $actorId, $this->emptyAdminRights());
                    Connection::execute(
                        'UPDATE chat_members SET role = "member" WHERE chat_id = ? AND user_id = ?',
                        [$chatId, $actorId]
                    );
                    $this->settings->logAudit($chatId, $actorId, 'anti_admin_nuke', ['count' => $count]);
                    $this->notifyOwnerAndCreator($chatId, $guard, $lang, 'alert_admin_nuke_stopped', [
                        'chat' => InputValidator::escapeHtml($chatTitle),
                        'chat_id' => $chatId,
                        'actor' => $this->formatUserRef($actor, $actorId),
                    ]);
                }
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
                $title = (string) ($ch['channel_title'] ?: $ch['channel_username'] ?: (string) $ch['channel_id']);
                $keyboard[] = [['text' => '📢 ' . $title, 'url' => $url]];
            }
        }
        $keyboard[] = [['text' => '✅ ' . $this->i18n->get($lang, 'btn_verify_join'), 'callback_data' => "chn:verify_sub:{$chatId}:{$userId}"]];

        $this->api->sendMessage(
            $chatId,
            $this->i18n->get($lang, 'force_sub_required', [
                'user' => InputValidator::userMention($userId, '👤'),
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
        $allowed = [
            'auto_footer_enabled',
            'anti_duplicate_media',
            'anti_external_forward',
            'anti_unauthorized_edit',
            'auto_sign_author',
            'protected_content',
            'anti_admin_deletion',
            'anti_unauth_promote',
            'anti_admin_nuke',
        ];
        if (!in_array($column, $allowed, true)) {
            return false;
        }
        $guard = $this->getOrCreateGuard($channelId);
        $next = empty($guard[$column]) ? 1 : 0;
        Connection::execute("UPDATE channel_guards SET `{$column}` = ? WHERE channel_id = ?", [$next, $channelId]);

        $colToFeature = array_flip(ChatSettingsService::channelGuardFeatureToColumnMap());
        if (isset($colToFeature[$column])) {
            $this->settings->setFeature($channelId, $colToFeature[$column], $next === 1, 0, false);
        }
        return $next === 1;
    }

    /**
     * @param array<string, bool> $rights
     */
    private function upsertSnapshot(int $chatId, int $userId, string $roleStatus, array $rights, bool $pendingRestore): void
    {
        Connection::execute(
            'INSERT INTO admin_snapshots (chat_id, user_id, role_status, permissions_json, pending_restore)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               role_status = VALUES(role_status),
               permissions_json = VALUES(permissions_json),
               pending_restore = VALUES(pending_restore)',
            [$chatId, $userId, $roleStatus, json_encode($rights, JSON_UNESCAPED_UNICODE), $pendingRestore ? 1 : 0]
        );
    }

    /**
     * @param array<string, mixed> $member
     * @return array<string, bool>
     */
    private function extractAdminRights(array $member): array
    {
        $rights = [];
        foreach (self::ADMIN_RIGHT_KEYS as $key) {
            if (array_key_exists($key, $member)) {
                $rights[$key] = !empty($member[$key]);
            }
        }
        return $rights;
    }

    /**
     * @return array<string, bool>
     */
    private function emptyAdminRights(): array
    {
        $rights = [];
        foreach (self::ADMIN_RIGHT_KEYS as $key) {
            $rights[$key] = false;
        }
        return $rights;
    }

    /**
     * @return array<string, bool>
     */
    private function defaultAdminRights(string $chatType): array
    {
        if ($chatType === 'channel') {
            return [
                'can_manage_chat' => true,
                'can_post_messages' => true,
                'can_edit_messages' => true,
                'can_delete_messages' => true,
                'can_invite_users' => true,
                'can_manage_video_chats' => true,
                'can_promote_members' => false,
            ];
        }
        return [
            'can_manage_chat' => true,
            'can_delete_messages' => true,
            'can_manage_video_chats' => true,
            'can_restrict_members' => true,
            'can_change_info' => true,
            'can_invite_users' => true,
            'can_pin_messages' => true,
            'can_promote_members' => false,
        ];
    }

    /**
     * @param array<string, mixed> $guard
     * @param array<string, string|int> $vars
     */
    private function notifyOwnerAndCreator(int $chatId, array $guard, string $defaultLang, string $localeKey, array $vars): void
    {
        $recipients = [];
        $creatorRow = Connection::fetchOne(
            'SELECT user_id FROM chat_members WHERE chat_id = ? AND role = "creator" LIMIT 1',
            [$chatId]
        );
        if ($creatorRow !== null) {
            $recipients[] = (int) $creatorRow['user_id'];
        }
        if (!empty($guard['owner_id'])) {
            $recipients[] = (int) $guard['owner_id'];
        }
        if ($this->settings->isFeatureEnabled($chatId, 'channel_owner_security_alerts')) {
            $botOwnerId = Env::getInt('BOT_OWNER_ID', 0);
            if ($botOwnerId > 0) {
                $recipients[] = $botOwnerId;
            }
        }

        foreach (array_unique($recipients) as $uid) {
            if ($uid <= 0) {
                continue;
            }
            $uLang = $this->settings->getChatLanguage($uid);
            $text = $this->i18n->get($uLang ?: $defaultLang, $localeKey, $vars);
            $this->api->sendMessage($uid, $text);
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    private function formatUserRef(array $user, int $userId): string
    {
        $name = trim((string) ($user['first_name'] ?? ''));
        if ($name === '' && !empty($user['username'])) {
            $name = '@' . $user['username'];
        }
        if ($name === '') {
            $name = (string) $userId;
        }
        return InputValidator::userMention($userId, $name) . " (<code>{$userId}</code>)";
    }

    private function getBotUserId(): int
    {
        $token = Env::get('BOT_TOKEN', '');
        return (int) (explode(':', $token, 2)[0] ?? 0);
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
