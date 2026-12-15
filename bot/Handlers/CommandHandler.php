<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Handlers;

use AegisGuard\Bot\Config\Env;
use AegisGuard\Bot\Config\FeatureRegistry;
use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\I18n\Translator;
use AegisGuard\Bot\Security\InputValidator;
use AegisGuard\Bot\Security\PermissionService;
use AegisGuard\Bot\Services\AdminRestrictionService;
use AegisGuard\Bot\Services\AutoInteractionService;
use AegisGuard\Bot\Services\AutomationService;
use AegisGuard\Bot\Services\ChannelGuardService;
use AegisGuard\Bot\Services\ChatSettingsService;
use AegisGuard\Bot\Services\FederationService;
use AegisGuard\Bot\Services\ModerationService;
use AegisGuard\Bot\Services\WelcomeService;
use AegisGuard\Bot\Telegram\ApiClient;
use AegisGuard\Bot\Telegram\Update;

/**
 * Unified Command Dispatcher covering 110+ slash/prefix commands
 * with strict role separation (/admin strictly for Bot Administrator)
 * and 100% localized 8-language replies.
 */
final class CommandHandler
{
    public function __construct(
        private readonly ApiClient $api,
        private readonly ChatSettingsService $settings,
        private readonly PermissionService $permissions,
        private readonly ModerationService $moderation,
        private readonly WelcomeService $welcome,
        private readonly AutomationService $automation,
        private readonly ChannelGuardService $channelGuard,
        private readonly AdminRestrictionService $adminRestrict,
        private readonly FederationService $federation,
        private readonly AdminPanelHandler $adminPanel,
        private readonly Translator $i18n,
        private readonly ?AutoInteractionService $autoInteraction = null
    ) {
    }

    public function handle(Update $update): bool
    {
        $msg = $update->message;
        if ($msg === null) {
            return false;
        }
        $rawText = trim($update->getText());
        if ($rawText === '') {
            return false;
        }

        $prefixes = Env::getList('COMMAND_PREFIXES', '/,!,.');
        $prefix = $rawText[0];
        if (!in_array($prefix, $prefixes, true) && $prefix !== '/') {
            return false;
        }

        $parts = preg_split('/\s+/', $rawText, 2) ?: [];
        $cmdToken = substr($parts[0], 1);
        $argString = trim($parts[1] ?? '');

        if (str_contains($cmdToken, '@')) {
            [$cmdOnly, $targetBot] = explode('@', $cmdToken, 2);
            $myBot = strtolower(ltrim(Env::get('BOT_USERNAME', ''), '@'));
            if ($myBot !== '' && strtolower($targetBot) !== $myBot) {
                return false;
            }
            $cmdToken = $cmdOnly;
        }

        if ($cmdToken === '' || preg_match('/^[a-z0-9_]+$/i', $cmdToken) !== 1) {
            return false;
        }

        $cmd = strtolower($cmdToken);
        $chatId = $update->getChatId();
        $userId = $update->getUserId();
        $from = $msg['from'] ?? [];
        $isPrivate = $update->getChatType() === 'private';
        $messageId = (int) ($msg['message_id'] ?? 0);
        $lang = $this->settings->getChatLanguage($chatId);

        $botOnlyCommands = [
            'start',
            'admin',
            'mypanel',
            'panel',
            'settings',
            'menu',
            'dashboard',
            'setbotname',
            'setbotlang',
            'setboticon',
        ];

        $isGroupAdminOrMod = $isPrivate || ($userId > 0 && $this->permissions->isChatAdmin($chatId, $userId));

        if (!$isPrivate && (in_array($cmd, $botOnlyCommands, true) || !$isGroupAdminOrMod)) {
            $this->api->deleteMessage($chatId, $messageId);
            if (in_array($cmd, $botOnlyCommands, true)) {
                $botUsername = ltrim(Env::get('BOT_USERNAME', 'AegisGuardBot'), '@');
                $noticeRes = $this->api->sendMessage(
                    $chatId,
                    $this->i18n->get($lang, 'err_cmd_bot_only'),
                    [[['text' => '🤖 ' . $this->i18n->get($lang, 'btn_contact_bot'), 'url' => "https://t.me/{$botUsername}?start=grp_{$chatId}"]]]
                );
                $noticeMsgId = (int) ($noticeRes['result']['message_id'] ?? 0);
                if ($noticeMsgId > 0 && $userId > 0) {
                    Connection::execute(
                        'INSERT INTO pending_group_notices (user_id, chat_id, notice_message_id) VALUES (?, ?, ?)',
                        [$userId, $chatId, $noticeMsgId]
                    );
                }
            }
            return true;
        }

        if (!$isPrivate && $this->settings->isFeatureEnabled($chatId, 'clean_bot_commands')) {
            $this->api->deleteMessage($chatId, $messageId);
        }

        $targetChatId = $chatId;
        if ($isPrivate) {
            $conn = Connection::fetchOne('SELECT connected_chat_id FROM admin_connections WHERE user_id = ?', [$userId]);
            if ($conn !== null && (int) $conn['connected_chat_id'] !== 0) {
                $targetChatId = (int) $conn['connected_chat_id'];
            }
        }

        switch ($cmd) {
            case 'start':
                if ($isPrivate && str_starts_with($argString, 'admin_')) {
                    $cid = (int) substr($argString, 6);
                    $this->adminPanel->openPanel($chatId, $userId, true, $cid);
                    return true;
                }
                $this->adminPanel->renderStartScreen($chatId, $from);
                return true;

            case 'help':
                $keyboard = InputValidator::layoutButtons([
                    ['text' => '⚖️ ' . $this->i18n->get($lang, 'help_btn_mod'), 'callback_data' => 'help:mod'],
                    ['text' => '🔒 ' . $this->i18n->get($lang, 'help_btn_locks'), 'callback_data' => 'help:locks'],
                    ['text' => '📡 ' . $this->i18n->get($lang, 'help_btn_channel'), 'callback_data' => 'help:channel'],
                    ['text' => '🌐 ' . $this->i18n->get($lang, 'help_btn_fed'), 'callback_data' => 'help:fed'],
                ]);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'help_overview', ['total' => FeatureRegistry::countTotal()]), $keyboard);
                return true;

            case 'admin':
                if (!$this->permissions->isSudo($userId)) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'err_bot_admin_only'));
                    return true;
                }
                $this->adminPanel->openPanel($chatId, $userId, $isPrivate);
                return true;

            case 'mypanel':
            case 'panel':
            case 'settings':
            case 'menu':
            case 'dashboard':
                if ($this->permissions->isSudo($userId)) {
                    $this->adminPanel->openPanel($chatId, $userId, $isPrivate);
                } else {
                    $this->adminPanel->renderUserControlPanel($chatId, $userId, $from);
                }
                return true;

            case 'setbotname':
                if (!$this->permissions->isSudo($userId)) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'err_bot_admin_only'));
                    return true;
                }
                if ($argString === '') {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'bot_name_prompt'));
                    return true;
                }
                $newName = mb_substr($argString, 0, 64, 'UTF-8');
                $this->settings->setBotState('bot_display_name', $newName);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'bot_name_updated', [
                    'bot_name' => InputValidator::escapeHtml($newName),
                ]));
                return true;

            case 'setbotlang':
                if (!$this->permissions->isSudo($userId)) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'err_bot_admin_only'));
                    return true;
                }
                $code = strtolower(trim($argString));
                if (!isset(Translator::LANGUAGES[$code])) {
                    $msgRes = $this->api->sendMessage($chatId, $this->i18n->get($lang, 'loading_text'));
                    $mid = (int) ($msgRes['result']['message_id'] ?? 0);
                    if ($mid > 0) {
                        $this->adminPanel->renderBotDefaultLangMenu($chatId, $userId, $mid);
                    }
                    return true;
                }
                $this->settings->setBotState('bot_default_lang', $code);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'bot_default_lang_updated', [
                    'lang' => $this->i18n->localizedLanguageName($lang, $code),
                ]));
                return true;

            case 'setboticon':
                if (!$this->permissions->isSudo($userId)) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'err_bot_admin_only'));
                    return true;
                }
                $photos = $msg['reply_to_message']['photo'] ?? $msg['photo'] ?? null;
                if (is_array($photos) && $photos !== []) {
                    $largest = end($photos);
                    if (is_array($largest) && !empty($largest['file_id'])) {
                        $this->settings->setBotState('bot_icon_file_id', (string) $largest['file_id']);
                        $this->settings->setBotState('bot_icon_enabled', '1');
                        $this->api->sendMessage($chatId, $this->i18n->get($lang, 'bot_icon_synced'));
                        return true;
                    }
                }
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'bot_icon_prompt'));
                return true;

            case 'connect':
                if ($argString === '' || !preg_match('/^-?\d+$/', $argString)) {
                    $this->adminPanel->showManagedChatSelector($chatId, $userId);
                    return true;
                }
                $cid = (int) $argString;
                if (!$this->permissions->isChatAdmin($cid, $userId)) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'err_admin_only'));
                    return true;
                }
                Connection::execute(
                    'INSERT INTO admin_connections (user_id, connected_chat_id, active_menu) VALUES (?, ?, "main")
                     ON DUPLICATE KEY UPDATE connected_chat_id = VALUES(connected_chat_id)',
                    [$userId, $cid]
                );
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'connected_chat', ['chat_id' => $cid]));
                return true;

            case 'disconnect':
                Connection::execute('DELETE FROM admin_connections WHERE user_id = ?', [$userId]);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'disconnected_chat'));
                return true;

            case 'ping':
                $start = microtime(true);
                $res = $this->api->sendMessage($chatId, $this->i18n->get($lang, 'bot_ping_waiting'));
                $ms = (int) round((microtime(true) - $start) * 1000);
                if (!empty($res['result']['message_id'])) {
                    $this->api->editMessageText($chatId, (int) $res['result']['message_id'], $this->i18n->get($lang, 'bot_ping_result', ['ms' => $ms]));
                }
                return true;

            case 'status':
                $chatsCnt = Connection::fetchOne('SELECT COUNT(*) AS cnt FROM chats WHERE is_active = 1');
                $usersCnt = Connection::fetchOne('SELECT COUNT(*) AS cnt FROM users');
                $botName = $this->settings->getBotDisplayName($lang, $this->i18n);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'bot_status_title', [
                    'bot_name' => InputValidator::escapeHtml($botName),
                    'features' => FeatureRegistry::countTotal(),
                    'langs' => count(Translator::LANGUAGES),
                    'chats' => (int) ($chatsCnt['cnt'] ?? 0),
                    'users' => (int) ($usersCnt['cnt'] ?? 0),
                ]));
                return true;

            case 'features':
                $botName = $this->settings->getBotDisplayName($lang, $this->i18n);
                $lines = [
                    $this->i18n->get($lang, 'features_catalog_title', [
                        'bot_name' => InputValidator::escapeHtml($botName),
                        'total' => FeatureRegistry::countTotal(),
                    ]),
                    '',
                ];
                foreach (FeatureRegistry::all() as $cat) {
                    $lines[] = $cat['icon'] . ' <b>' . $this->i18n->get($lang, $cat['title_key']) . '</b> — ' . count($cat['features']);
                }
                $this->api->sendMessage($chatId, implode("\n", $lines));
                return true;

            case 'id':
                $replyId = (int) ($msg['reply_to_message']['from']['id'] ?? 0);
                $text = $this->i18n->get($lang, 'cmd_id_text', [
                    'chat_id' => $chatId,
                    'user_id' => $userId,
                ]);
                if ($replyId > 0) {
                    $text .= $this->i18n->get($lang, 'cmd_id_reply', ['reply_id' => $replyId]);
                }
                $this->api->sendMessage($chatId, $text);
                return true;

            case 'info':
            case 'whois':
                $targetId = $this->resolveTargetUserId($msg, $argString) ?? $userId;
                $u = Connection::fetchOne('SELECT * FROM users WHERE user_id = ?', [$targetId]);
                $m = Connection::fetchOne('SELECT * FROM chat_members WHERE chat_id = ? AND user_id = ?', [$targetChatId, $targetId]);
                $w = $this->moderation->getWarnings($targetChatId, $targetId);
                $name = InputValidator::escapeHtml((string) ($u['first_name'] ?? (string) $targetId));
                $uname = !empty($u['username']) ? '@' . InputValidator::escapeHtml((string) $u['username']) : '-';
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_whois_title', [
                    'name' => $name,
                    'uname' => $uname,
                    'id' => $targetId,
                    'level' => (int) ($m['level'] ?? 1),
                    'xp' => (int) ($m['xp'] ?? 0),
                    'rep' => (int) ($m['reputation'] ?? 0),
                    'warns' => count($w),
                ]));
                return true;

            case 'lang':
                if (!$isPrivate && !$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $langTarget = $isPrivate ? $chatId : $targetChatId;
                if ($argString !== '' && isset(Translator::LANGUAGES[strtolower($argString)])) {
                    $code = strtolower($argString);
                    $this->settings->setChatLanguage($langTarget, $code);
                    $this->api->sendMessage($chatId, $this->i18n->get($code, 'lang_updated', [
                        'lang' => $this->i18n->localizedLanguageName($code, $code),
                    ]));
                    return true;
                }
                $msgRes = $this->api->sendMessage($chatId, $this->i18n->get($lang, 'loading_text'));
                $mid = (int) ($msgRes['result']['message_id'] ?? 0);
                if ($mid > 0) {
                    $this->adminPanel->renderUserLanguageMenu($chatId, $langTarget, $mid);
                }
                return true;

            case 'rules':
                $row = Connection::fetchOne('SELECT rules_text FROM chats WHERE chat_id = ?', [$targetChatId]);
                $rules = !empty($row['rules_text']) ? InputValidator::escapeHtml((string) $row['rules_text']) : $this->i18n->get($lang, 'rules_empty');
                $this->api->sendMessage($chatId, "📜 <b>" . $this->i18n->get($lang, 'rules_title') . "</b>\n\n{$rules}");
                return true;

            case 'setrules':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                Connection::execute('UPDATE chats SET rules_text = ? WHERE chat_id = ?', [$argString, $targetChatId]);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'rules_saved'));
                return true;

            case 'about':
                $row = Connection::fetchOne('SELECT about_text, title FROM chats WHERE chat_id = ?', [$targetChatId]);
                $about = !empty($row['about_text']) ? InputValidator::escapeHtml((string) $row['about_text']) : '-';
                $this->api->sendMessage($chatId, "ℹ️ <b>" . InputValidator::escapeHtml((string) ($row['title'] ?? (string) $targetChatId)) . "</b>\n\n{$about}");
                return true;

            case 'setabout':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                Connection::execute('UPDATE chats SET about_text = ? WHERE chat_id = ?', [$argString, $targetChatId]);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_about_saved'));
                return true;

            case 'ban':
            case 'block':
            case 'sban':
            case 'dban':
            case 'tban':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId === null) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'err_need_target'));
                    return true;
                }
                if ($cmd === 'dban' && isset($msg['reply_to_message']['message_id'])) {
                    $this->api->deleteMessage($targetChatId, (int) $msg['reply_to_message']['message_id']);
                }
                [$dur, $reason] = $this->extractDurationAndReason($argString, $cmd === 'tban');
                $this->moderation->banUser($targetChatId, $targetId, $userId, $reason, $dur, $cmd === 'sban');
                return true;

            case 'unban':
            case 'unblock':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId !== null) {
                    $this->moderation->unbanUser($targetChatId, $targetId, $userId);
                    $this->moderation->unmuteUser($targetChatId, $targetId, $userId, true);
                }
                return true;

            case 'adminmute':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId === null) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_adminmute_usage'));
                    return true;
                }
                [$dur, $reason] = $this->extractDurationAndReason($argString, true);
                if ($dur < 3600) {
                    $dur = 3600;
                }
                $res = $this->adminRestrict->restrictAdminMessages($targetChatId, $targetId, $dur, $userId, $reason);
                if (empty($res['ok'])) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'err_cannot_restrict_creator'));
                    return true;
                }
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'admin_muted_ok', [
                    'user' => InputValidator::userMention($targetId, (string) $targetId),
                    'duration' => InputValidator::formatDuration($dur),
                    'until' => (string) $res['expires_at'],
                ]));
                return true;

            case 'adminunmute':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId !== null) {
                    $this->adminRestrict->unrestrictAdminMessages($targetChatId, $targetId, $userId);
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'admin_unmuted_ok', [
                        'user' => InputValidator::userMention($targetId, (string) $targetId),
                    ]));
                }
                return true;

            case 'regadmin':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $role = $this->permissions->isChatCreator($targetChatId, $userId) ? 'creator' : 'admin';
                $this->adminRestrict->registerAdmin($targetChatId, $userId, $userId, $role, '');
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'admin_reg_done'));
                return true;

            case 'assignadmin':
                if (!$this->permissions->isChatCreator($targetChatId, $userId) && !$this->permissions->isSudo($userId)) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'err_creator_only'));
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId === null) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_assign_usage'));
                    return true;
                }
                $role = str_contains(strtolower($argString), 'moderator') ? 'moderator' : 'admin';
                if ($role === 'admin') {
                    $this->api->promoteChatMember($targetChatId, $targetId, true);
                }
                $this->adminRestrict->registerAdmin($targetChatId, $targetId, $userId, $role, '');
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_assigned_ok', [
                    'user_id' => $targetId,
                    'role' => $role,
                ]));
                return true;

            case 'revokeadmin':
                if (!$this->permissions->isChatCreator($targetChatId, $userId) && !$this->permissions->isSudo($userId)) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'err_creator_only'));
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId !== null) {
                    $this->adminRestrict->revokeAssignedAdmin($targetChatId, $targetId, $userId);
                    $this->api->promoteChatMember($targetChatId, $targetId, false);
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_revoked_ok', ['user_id' => $targetId]));
                }
                return true;

            case 'autointeract':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $next = $this->settings->toggleFeature($targetChatId, 'auto_interaction_enabled', $userId);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_action_toggled', [
                    'name' => $this->i18n->featureLabel($lang, 'auto_interaction_enabled'),
                    'state' => $this->i18n->get($lang, $next ? 'status_on' : 'status_off'),
                ]));
                return true;

            case 'kick':
            case 'softban':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId !== null) {
                    $this->moderation->kickUser($targetChatId, $targetId, $userId, $this->stripTargetToken($argString), $cmd === 'softban');
                }
                return true;

            case 'mute':
            case 'smute':
            case 'dmute':
            case 'tmute':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId === null) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'err_need_target'));
                    return true;
                }
                if ($cmd === 'dmute' && isset($msg['reply_to_message']['message_id'])) {
                    $this->api->deleteMessage($targetChatId, (int) $msg['reply_to_message']['message_id']);
                }
                [$dur, $reason] = $this->extractDurationAndReason($argString, $cmd === 'tmute');
                $this->moderation->muteUser($targetChatId, $targetId, $userId, $reason, $dur, $cmd === 'smute');
                return true;

            case 'unmute':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId !== null) {
                    $this->moderation->unmuteUser($targetChatId, $targetId, $userId);
                }
                return true;

            case 'warn':
            case 'swarn':
            case 'dwarn':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId === null) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'err_need_target'));
                    return true;
                }
                if ($cmd === 'dwarn' && isset($msg['reply_to_message']['message_id'])) {
                    $this->api->deleteMessage($targetChatId, (int) $msg['reply_to_message']['message_id']);
                }
                $this->moderation->warnUser($targetChatId, $targetId, $userId, $this->stripTargetToken($argString), $cmd === 'swarn');
                return true;

            case 'unwarn':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId !== null) {
                    $left = $this->moderation->removeLastWarn($targetChatId, $targetId, $userId);
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_warn_removed', ['left' => $left]));
                }
                return true;

            case 'resetwarns':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId !== null) {
                    $this->moderation->resetWarns($targetChatId, $targetId, $userId);
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_warns_reset', ['user_id' => $targetId]));
                }
                return true;

            case 'warns':
                $targetId = $this->resolveTargetUserId($msg, $argString) ?? $userId;
                $warns = $this->moderation->getWarnings($targetChatId, $targetId);
                $lines = [$this->i18n->get($lang, 'cmd_warns_title', ['count' => count($warns)])];
                foreach ($warns as $i => $w) {
                    $lines[] = ($i + 1) . '. ' . InputValidator::escapeHtml((string) ($w['reason'] ?: '-'));
                }
                $this->api->sendMessage($chatId, implode("\n", $lines));
                return true;

            case 'setwarnlimit':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $lim = max(1, min(20, (int) $argString));
                $this->settings->updateSettingColumn($targetChatId, 'warn_limit', $lim);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_warn_limit_set', ['limit' => $lim]));
                return true;

            case 'setwarnmode':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $mode = strtolower(trim($argString));
                if (in_array($mode, ['ban', 'kick', 'mute', 'tmute', 'tban', 'softban'], true)) {
                    $this->settings->updateSettingColumn($targetChatId, 'warn_mode', $mode);
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_warn_mode_set', [
                        'mode' => $this->i18n->get($lang, 'warn_mode_' . $mode),
                    ]));
                }
                return true;

            case 'lock':
            case 'unlock':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $lockKey = strtolower(trim($argString));
                $lockMap = FeatureRegistry::lockKeyToFeatureMap();
                if ($lockKey === '' || !isset($lockMap[$lockKey])) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_locks_avail', ['locks' => implode(', ', array_keys($lockMap))]));
                    return true;
                }
                $state = $cmd === 'lock';
                $this->settings->setLock($targetChatId, $lockKey, $state, $userId);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, $state ? 'cmd_locked_ok' : 'cmd_unlocked_ok', ['lock' => $lockKey]));
                return true;

            case 'locks':
            case 'locktypes':
                $locks = $this->settings->getAllLocks($targetChatId);
                $lines = [$this->i18n->get($lang, 'cmd_locks_status')];
                foreach ($locks as $k => $v) {
                    $lines[] = ($v ? '🔒' : '🔓') . " <code>{$k}</code>";
                }
                $this->api->sendMessage($chatId, implode("\n", $lines));
                return true;

            case 'antiflood':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $num = (int) $argString;
                if ($num > 0) {
                    $this->settings->setFeature($targetChatId, 'anti_flood_enabled', true, $userId);
                    $this->settings->updateSettingColumn($targetChatId, 'flood_limit', max(2, min(50, $num)));
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_antiflood_set', ['num' => $num]));
                } else {
                    $next = $this->settings->toggleFeature($targetChatId, 'anti_flood_enabled', $userId);
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_action_toggled', [
                        'name' => $this->i18n->featureLabel($lang, 'anti_flood_enabled'),
                        'state' => $this->i18n->get($lang, $next ? 'status_on' : 'status_off'),
                    ]));
                }
                return true;

            case 'antiraid':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $next = $this->settings->toggleFeature($targetChatId, 'anti_raid_enabled', $userId);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_action_toggled', [
                    'name' => $this->i18n->featureLabel($lang, 'anti_raid_enabled'),
                    'state' => $this->i18n->get($lang, $next ? 'status_on' : 'status_off'),
                ]));
                return true;

            case 'lockdown':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $next = $this->settings->toggleFeature($targetChatId, 'emergency_lockdown_mode', $userId);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, $next ? 'cmd_lockdown_on' : 'cmd_lockdown_off'));
                return true;

            case 'nightmode':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $next = $this->settings->toggleFeature($targetChatId, 'night_mode_schedule', $userId);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_action_toggled', [
                    'name' => $this->i18n->featureLabel($lang, 'night_mode_schedule'),
                    'state' => $this->i18n->get($lang, $next ? 'status_on' : 'status_off'),
                ]));
                return true;

            case 'captcha':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $next = $this->settings->toggleFeature($targetChatId, 'captcha_gate_enabled', $userId);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_action_toggled', [
                    'name' => $this->i18n->get($lang, 'btn_captcha'),
                    'state' => $this->i18n->get($lang, $next ? 'status_on' : 'status_off'),
                ]));
                return true;

            case 'welcome':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $next = $this->settings->toggleFeature($targetChatId, 'welcome_enabled', $userId);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_action_toggled', [
                    'name' => $this->i18n->featureLabel($lang, 'welcome_enabled'),
                    'state' => $this->i18n->get($lang, $next ? 'status_on' : 'status_off'),
                ]));
                return true;

            case 'setwelcome':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $argString === '') {
                    return true;
                }
                $this->welcome->setWelcomeText($targetChatId, $argString);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_welcome_saved'));
                return true;

            case 'goodbye':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $next = $this->settings->toggleFeature($targetChatId, 'goodbye_enabled', $userId);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_action_toggled', [
                    'name' => $this->i18n->featureLabel($lang, 'goodbye_enabled'),
                    'state' => $this->i18n->get($lang, $next ? 'status_on' : 'status_off'),
                ]));
                return true;

            case 'setgoodbye':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $argString === '') {
                    return true;
                }
                $this->welcome->setGoodbyeText($targetChatId, $argString);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_goodbye_saved'));
                return true;

            case 'filter':
            case 'extra':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $fParts = preg_split('/\s+/', $argString, 2) ?: [];
                if (count($fParts) < 2) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_filter_usage'));
                    return true;
                }
                $this->automation->saveFilter($targetChatId, $fParts[0], $fParts[1], $userId);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_filter_saved', ['kw' => InputValidator::escapeHtml($fParts[0])]));
                return true;

            case 'stop':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $argString === '') {
                    return true;
                }
                $this->automation->deleteFilter($targetChatId, $argString);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_filter_removed'));
                return true;

            case 'filters':
                $rows = $this->automation->listFilters($targetChatId);
                $list = array_map(static fn(array $r): string => '• <code>' . InputValidator::escapeHtml((string) $r['trigger_keyword']) . '</code>', $rows);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_filters_title', ['count' => count($rows)]) . "\n" . ($list !== [] ? implode("\n", $list) : '-'));
                return true;

            case 'note':
            case 'save':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $nParts = preg_split('/\s+/', $argString, 2) ?: [];
                if (count($nParts) < 2) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_note_usage'));
                    return true;
                }
                $this->automation->saveNote($targetChatId, $nParts[0], $nParts[1], $userId);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_note_saved', ['name' => InputValidator::escapeHtml($nParts[0])]));
                return true;

            case 'get':
                if ($argString !== '') {
                    $note = $this->automation->getNote($targetChatId, $argString);
                    if ($note !== null) {
                        $this->automation->sendNote($chatId, $note);
                    }
                }
                return true;

            case 'clear':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $argString === '') {
                    return true;
                }
                $this->automation->deleteNote($targetChatId, $argString);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_note_deleted'));
                return true;

            case 'notes':
                $rows = $this->automation->listNotes($targetChatId);
                $list = array_map(static fn(array $r): string => '• <code>#' . InputValidator::escapeHtml((string) $r['note_name']) . '</code>', $rows);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_notes_title', ['count' => count($rows)]) . "\n" . ($list !== [] ? implode("\n", $list) : '-'));
                return true;

            case 'blocklist':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                if ($argString === '') {
                    $rows = $this->automation->listBlacklists($targetChatId);
                    $list = array_map(static fn(array $r): string => '• <code>' . InputValidator::escapeHtml((string) $r['pattern']) . '</code>', $rows);
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_blacklist_title') . "\n" . ($list !== [] ? implode("\n", $list) : '-'));
                    return true;
                }
                $this->automation->addBlacklist($targetChatId, $argString, $userId);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_blacklist_added', ['word' => InputValidator::escapeHtml($argString)]));
                return true;

            case 'rmblocklist':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $argString === '') {
                    return true;
                }
                $this->automation->removeBlacklist($targetChatId, $argString);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_blacklist_removed'));
                return true;

            case 'forcejoin':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $argString === '') {
                    return true;
                }
                $chRes = $this->api->getChat($argString);
                if (empty($chRes['ok'])) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_forcejoin_err'));
                    return true;
                }
                $ch = $chRes['result'];
                $chTitle = (string) ($ch['title'] ?? $argString);
                $this->channelGuard->addForceChannel($targetChatId, (int) $ch['id'], $ch['username'] ?? null, $chTitle, $ch['invite_link'] ?? null);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_forcejoin_ok', ['title' => InputValidator::escapeHtml($chTitle)]));
                return true;

            case 'rmforcejoin':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $argString === '') {
                    return true;
                }
                $this->channelGuard->removeForceChannel($targetChatId, (int) $argString);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_forcejoin_removed'));
                return true;

            case 'setfooter':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $this->channelGuard->getOrCreateGuard($targetChatId);
                Connection::execute(
                    'UPDATE channel_guards SET auto_footer_enabled = 1, footer_text = ? WHERE channel_id = ?',
                    [$argString, $targetChatId]
                );
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_footer_saved'));
                return true;

            case 'allowdomain':
            case 'allowchannel':
            case 'allowbot':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $argString === '') {
                    return true;
                }
                $type = match ($cmd) {
                    'allowdomain' => 'domain',
                    'allowchannel' => 'channel',
                    default => 'bot',
                };
                $cleanVal = ltrim(strtolower($argString), '@');
                Connection::execute(
                    'INSERT IGNORE INTO chat_allowlist (chat_id, allow_type, allow_value, added_by) VALUES (?, ?, ?, ?)',
                    [$targetChatId, $type, $cleanVal, $userId]
                );
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_allowlist_added', ['val' => InputValidator::escapeHtml($cleanVal)]));
                return true;

            case 'promote':
            case 'demote':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId !== null) {
                    $this->api->promoteChatMember($targetChatId, $targetId, $cmd === 'promote');
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, $cmd === 'promote' ? 'cmd_promoted_ok' : 'cmd_demoted_ok'));
                }
                return true;

            case 'mod':
            case 'unmod':
            case 'vip':
            case 'unvip':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId !== null) {
                    $role = match ($cmd) {
                        'mod' => 'moderator',
                        'vip' => 'vip',
                        default => 'member',
                    };
                    $wl = $cmd === 'vip' ? 1 : 0;
                    Connection::execute(
                        'INSERT INTO chat_members (chat_id, user_id, role, is_whitelisted) VALUES (?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE role = VALUES(role), is_whitelisted = VALUES(is_whitelisted)',
                        [$targetChatId, $targetId, $role, $wl]
                    );
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_role_updated', ['user_id' => $targetId]));
                }
                return true;

            case 'modlist':
            case 'admins':
                $res = $this->api->getChatAdministrators($targetChatId);
                $lines = [$this->i18n->get($lang, 'cmd_admins_title')];
                foreach (($res['result'] ?? []) as $adm) {
                    $u = $adm['user'] ?? [];
                    $uid = (int) ($u['id'] ?? 0);
                    $lines[] = '• ' . InputValidator::userMention($uid, (string) ($u['first_name'] ?? (string) $uid));
                }
                $this->api->sendMessage($chatId, implode("\n", $lines));
                return true;

            case 'del':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                if (isset($msg['reply_to_message']['message_id'])) {
                    $this->api->deleteMessage($targetChatId, (int) $msg['reply_to_message']['message_id']);
                }
                $this->api->deleteMessage($chatId, $messageId);
                return true;

            case 'purge':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                if (isset($msg['reply_to_message']['message_id'])) {
                    $cnt = $this->moderation->purgeRange($targetChatId, (int) $msg['reply_to_message']['message_id'], $messageId);
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_purged_ok', ['count' => $cnt]));
                }
                return true;

            case 'pin':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                if (isset($msg['reply_to_message']['message_id'])) {
                    $this->api->pinChatMessage($targetChatId, (int) $msg['reply_to_message']['message_id']);
                }
                return true;

            case 'unpin':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $this->api->unpinChatMessage($targetChatId, isset($msg['reply_to_message']['message_id']) ? (int) $msg['reply_to_message']['message_id'] : null);
                return true;

            case 'unpinall':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $this->api->unpinAllChatMessages($targetChatId);
                return true;

            case 'link':
            case 'revokelink':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $res = $this->api->exportChatInviteLink($targetChatId);
                if (!empty($res['result'])) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_invite_link', ['link' => InputValidator::escapeHtml((string) $res['result'])]));
                }
                return true;

            case 'poll':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $chunks = array_map('trim', explode('|', $argString));
                if (count($chunks) >= 3) {
                    $q = array_shift($chunks);
                    $this->api->sendPoll($targetChatId, $q, array_slice($chunks, 0, 10));
                } else {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_poll_usage'));
                }
                return true;

            case 'afk':
                $this->automation->setAfk($userId, $argString);
                $mention = InputValidator::userMention($userId, (string) ($msg['from']['first_name'] ?? (string) $userId));
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_afk_set', ['user' => $mention]));
                return true;

            case 'top':
            case 'toprep':
                $order = $cmd === 'toprep' ? 'reputation DESC' : 'xp DESC';
                $rows = Connection::fetchAll(
                    "SELECT m.user_id, m.xp, m.level, m.reputation, u.first_name
                     FROM chat_members m LEFT JOIN users u ON u.user_id = m.user_id
                     WHERE m.chat_id = ? ORDER BY {$order} LIMIT 10",
                    [$targetChatId]
                );
                $lines = [$this->i18n->get($lang, $cmd === 'toprep' ? 'cmd_top_rep' : 'cmd_top_xp')];
                foreach ($rows as $i => $r) {
                    $uid = (int) $r['user_id'];
                    $lines[] = ($i + 1) . '. ' . InputValidator::userMention($uid, (string) ($r['first_name'] ?? (string) $uid))
                        . " — {$r['level']} ({$r['xp']} | {$r['reputation']})";
                }
                $this->api->sendMessage($chatId, implode("\n", $lines));
                return true;

            case 'report':
                $targetUserId = isset($msg['reply_to_message']['from']['id']) ? (int) $msg['reply_to_message']['from']['id'] : null;
                $targetMsgId = isset($msg['reply_to_message']['message_id']) ? (int) $msg['reply_to_message']['message_id'] : null;
                $ticketId = $this->automation->createTicket($targetChatId, $userId, $targetUserId, $targetMsgId, $argString);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_ticket_submitted', ['ticket' => $ticketId]));
                return true;

            case 'newfed':
                if ($argString === '') {
                    return true;
                }
                $fedId = $this->federation->createFederation($argString, $userId);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_fed_created', ['fed_id' => $fedId]));
                return true;

            case 'joinfed':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $argString === '') {
                    return true;
                }
                $ok = $this->federation->joinFederation($targetChatId, $argString);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, $ok ? 'cmd_fed_joined' : 'cmd_fed_not_found'));
                return true;

            case 'leavefed':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $this->federation->leaveFederation($targetChatId);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_fed_left'));
                return true;

            case 'fban':
            case 'unfban':
                $fedId = $this->federation->getChatFederationId($targetChatId);
                if ($fedId === null || !$this->federation->isFedAdmin($fedId, $userId)) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_not_fed_admin'));
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId !== null) {
                    if ($cmd === 'fban') {
                        $cnt = $this->federation->fedBan($fedId, $targetId, $userId, $this->stripTargetToken($argString));
                        $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_fban_ok', ['user_id' => $targetId, 'count' => $cnt]));
                    } else {
                        $cnt = $this->federation->fedUnban($fedId, $targetId);
                        $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_unfban_ok', ['user_id' => $targetId, 'count' => $cnt]));
                    }
                }
                return true;

            case 'fedinfo':
                $fedId = $argString !== '' ? $argString : ($this->federation->getChatFederationId($targetChatId) ?? '');
                $this->api->sendMessage($chatId, $fedId !== '' ? $this->federation->formatFedInfo($fedId, $this->i18n, $lang) : $this->i18n->get($lang, 'cmd_fed_none'));
                return true;

            case 'gban':
            case 'ungban':
                if (!$this->permissions->isSudo($userId)) {
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId !== null) {
                    if ($cmd === 'gban') {
                        $this->moderation->globalBan($targetId, $userId, $this->stripTargetToken($argString));
                        $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_gban_ok', ['user_id' => $targetId]));
                    } else {
                        $this->moderation->globalUnban($targetId);
                        $this->api->sendMessage($chatId, $this->i18n->get($lang, 'cmd_ungban_ok', ['user_id' => $targetId]));
                    }
                }
                return true;

            case 'addinteract':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $this->autoInteraction === null) {
                    return true;
                }
                $tokens = preg_split('/\s+/', trim($argString), 2) ?: [];
                $first = strtolower($tokens[0] ?? '');
                $targetSender = 'all';
                $payloadRaw = $argString;
                if (in_array($first, ['users', 'admins', 'all'], true) && isset($tokens[1])) {
                    $targetSender = $first;
                    $payloadRaw = $tokens[1];
                }
                $parsedRule = $this->autoInteraction->parseRulePayload($payloadRaw);
                if ($parsedRule === null) {
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'ai_bad_format'));
                    return true;
                }
                $rid = $this->autoInteraction->addRule($targetChatId, $targetSender, $parsedRule['trigger'], $parsedRule['reply'], $userId);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'ai_rule_added', [
                    'id' => $rid,
                    'target' => $this->i18n->get($lang, 'ai_target_' . $targetSender),
                ]));
                return true;

            case 'interacts':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $msgRes = $this->api->sendMessage($chatId, $this->i18n->get($lang, 'loading_text'));
                $mid = (int) ($msgRes['result']['message_id'] ?? 0);
                if ($mid > 0) {
                    $this->adminPanel->renderAutoInteractionMenu($chatId, $targetChatId, $mid);
                }
                return true;

            case 'delinteract':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $this->autoInteraction === null) {
                    return true;
                }
                $rid = (int) $argString;
                if ($rid > 0) {
                    $this->autoInteraction->deleteRule($targetChatId, $rid);
                    $this->api->sendMessage($chatId, $this->i18n->get($lang, 'ai_rule_deleted'));
                }
                return true;

            case 'forget':
                Connection::transaction(static function () use ($userId): void {
                    Connection::execute('UPDATE users SET username = NULL, first_name = "-", last_name = NULL, afk_reason = NULL WHERE user_id = ?', [$userId]);
                    Connection::execute('DELETE FROM admin_connections WHERE user_id = ?', [$userId]);
                    Connection::execute('DELETE FROM flood_counters WHERE user_id = ?', [$userId]);
                    Connection::execute('DELETE FROM captcha_challenges WHERE user_id = ?', [$userId]);
                });
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'user_cache_erased'));
                return true;
        }

        return false;
    }

    private function requireAdmin(int $displayChatId, int $targetChatId, int $userId, string $lang): bool
    {
        if ($this->permissions->isChatAdmin($targetChatId, $userId)) {
            return true;
        }
        $this->api->sendMessage($displayChatId, $this->i18n->get($lang, 'err_admin_only'));
        return false;
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function resolveTargetUserId(array $msg, string $argString): ?int
    {
        if (isset($msg['reply_to_message']['from']['id'])) {
            return (int) $msg['reply_to_message']['from']['id'];
        }
        $firstToken = preg_split('/\s+/', trim($argString), 2)[0] ?? '';
        if ($firstToken === '') {
            return null;
        }
        if (preg_match('/^\d+$/', $firstToken)) {
            return (int) $firstToken;
        }
        if (str_starts_with($firstToken, '@')) {
            $uname = ltrim($firstToken, '@');
            $row = Connection::fetchOne('SELECT user_id FROM users WHERE LOWER(username) = LOWER(?)', [$uname]);
            if ($row !== null) {
                return (int) $row['user_id'];
            }
        }
        return null;
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function extractDurationAndReason(string $argString, bool $expectDuration): array
    {
        $tokens = preg_split('/\s+/', trim($argString)) ?: [];
        if ($tokens !== [] && (preg_match('/^\d+$/', $tokens[0]) || str_starts_with($tokens[0], '@'))) {
            array_shift($tokens);
        }
        $dur = 0;
        if ($tokens !== []) {
            $parsed = InputValidator::parseDuration($tokens[0]);
            if ($parsed !== null) {
                $dur = $parsed;
                array_shift($tokens);
            } elseif ($expectDuration) {
                $dur = 3600;
            }
        } elseif ($expectDuration) {
            $dur = 3600;
        }
        return [$dur, trim(implode(' ', $tokens))];
    }

    private function stripTargetToken(string $argString): string
    {
        $tokens = preg_split('/\s+/', trim($argString)) ?: [];
        if ($tokens !== [] && (preg_match('/^\d+$/', $tokens[0]) || str_starts_with($tokens[0], '@'))) {
            array_shift($tokens);
        }
        return trim(implode(' ', $tokens));
    }
}
