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
use AegisGuard\Bot\Services\AutomationService;
use AegisGuard\Bot\Services\ChannelGuardService;
use AegisGuard\Bot\Services\ChatSettingsService;
use AegisGuard\Bot\Services\FederationService;
use AegisGuard\Bot\Services\ModerationService;
use AegisGuard\Bot\Services\WelcomeService;
use AegisGuard\Bot\Telegram\ApiClient;
use AegisGuard\Bot\Telegram\Update;

/**
 * Unified Command Dispatcher covering 110+ slash/prefix commands across
 * GroupHelper, MissRose, GroupButler, TeleGuard, ChannelGuard, and LibreGroupHelp.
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
        private readonly Translator $i18n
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

        // Strip @botusername suffix
        if (str_contains($cmdToken, '@')) {
            [$cmdOnly, $targetBot] = explode('@', $cmdToken, 2);
            $myBot = strtolower(ltrim(Env::get('BOT_USERNAME', ''), '@'));
            if ($myBot !== '' && strtolower($targetBot) !== $myBot) {
                return false;
            }
            $cmdToken = $cmdOnly;
        }

        $cmd = strtolower($cmdToken);
        $chatId = $update->getChatId();
        $userId = $update->getUserId();
        $isPrivate = $update->getChatType() === 'private';
        $messageId = (int) ($msg['message_id'] ?? 0);
        $lang = $this->settings->getChatLanguage($chatId);

        // Optional clean commands in groups
        if (!$isPrivate && $this->settings->isFeatureEnabled($chatId, 'clean_bot_commands')) {
            $this->api->deleteMessage($chatId, $messageId);
        }

        // Resolve effective managed chat if running in PM via /connect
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
                $botName = Env::get('BOT_USERNAME', 'AegisGuardBot');
                $keyboard = [
                    [
                        ['text' => '➕ ' . $this->i18n->get($lang, 'btn_add_to_group'), 'url' => "https://t.me/" . ltrim($botName, '@') . "?startgroup=true"],
                        ['text' => '⚙️ ' . $this->i18n->get($lang, 'btn_admin_panel'), 'callback_data' => 'adm:select_chat'],
                    ],
                    [
                        ['text' => '📖 ' . $this->i18n->get($lang, 'btn_help'), 'callback_data' => 'help:main'],
                    ],
                ];
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'start_welcome', [
                    'total' => FeatureRegistry::countTotal(),
                    'langs' => count(Translator::LANGUAGES),
                ]), $keyboard);
                return true;

            case 'help':
                $keyboard = [
                    [
                        ['text' => '⚖️ Moderation', 'callback_data' => 'help:mod'],
                        ['text' => '🔒 Locks & Anti-Spam', 'callback_data' => 'help:locks'],
                    ],
                    [
                        ['text' => '📡 Channel Guard', 'callback_data' => 'help:channel'],
                        ['text' => '🌐 Federations', 'callback_data' => 'help:fed'],
                    ],
                ];
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'help_overview', ['total' => FeatureRegistry::countTotal()]), $keyboard);
                return true;

            case 'admin':
            case 'panel':
            case 'settings':
            case 'menu':
            case 'dashboard':
                $this->adminPanel->openPanel($chatId, $userId, $isPrivate);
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
                $res = $this->api->sendMessage($chatId, '🏓 Pong...');
                $ms = (int) round((microtime(true) - $start) * 1000);
                if (!empty($res['result']['message_id'])) {
                    $this->api->editMessageText($chatId, (int) $res['result']['message_id'], "🏓 <b>Pong!</b> Latency: <code>{$ms}ms</code>");
                }
                return true;

            case 'status':
                $chatsCnt = Connection::fetchOne('SELECT COUNT(*) AS cnt FROM chats WHERE is_active = 1');
                $usersCnt = Connection::fetchOne('SELECT COUNT(*) AS cnt FROM users');
                $this->api->sendMessage($chatId, sprintf(
                    "🟢 <b>AegisGuard Bot Status</b>\n• PHP: <code>%s</code>\n• Features: <b>%d</b>\n• Languages: <b>%d</b>\n• Tracked Chats: <b>%d</b>\n• Known Users: <b>%d</b>",
                    PHP_VERSION,
                    FeatureRegistry::countTotal(),
                    count(Translator::LANGUAGES),
                    (int) ($chatsCnt['cnt'] ?? 0),
                    (int) ($usersCnt['cnt'] ?? 0)
                ));
                return true;

            case 'features':
                $lines = ["🚀 <b>AegisGuard Capabilities (" . FeatureRegistry::countTotal() . " Features)</b>\n"];
                foreach (FeatureRegistry::all() as $cat) {
                    $lines[] = $cat['icon'] . ' <b>' . $this->i18n->get($lang, $cat['title_key']) . '</b> — ' . count($cat['features']) . ' features';
                }
                $this->api->sendMessage($chatId, implode("\n", $lines));
                return true;

            case 'id':
                $replyId = (int) ($msg['reply_to_message']['from']['id'] ?? 0);
                $text = "🆔 <b>Chat ID:</b> <code>{$chatId}</code>\n👤 <b>Your ID:</b> <code>{$userId}</code>";
                if ($replyId > 0) {
                    $text .= "\n↩️ <b>Replied User ID:</b> <code>{$replyId}</code>";
                }
                $this->api->sendMessage($chatId, $text);
                return true;

            case 'info':
            case 'whois':
                $targetId = $this->resolveTargetUserId($msg, $argString) ?? $userId;
                $u = Connection::fetchOne('SELECT * FROM users WHERE user_id = ?', [$targetId]);
                $m = Connection::fetchOne('SELECT * FROM chat_members WHERE chat_id = ? AND user_id = ?', [$targetChatId, $targetId]);
                $w = $this->moderation->getWarnings($targetChatId, $targetId);
                $name = InputValidator::escapeHtml((string) ($u['first_name'] ?? 'User'));
                $uname = !empty($u['username']) ? '@' . InputValidator::escapeHtml((string) $u['username']) : '-';
                $this->api->sendMessage($chatId, sprintf(
                    "👤 <b>User Info</b>\n• Name: <b>%s</b>\n• Username: %s\n• ID: <code>%d</code>\n• Role: <b>%s</b>\n• Level / XP: <b>Lv.%d (%d XP)</b>\n• Reputation: <b>%d</b>\n• Active Warns: <b>%d</b>",
                    $name,
                    $uname,
                    $targetId,
                    (string) ($m['role'] ?? 'member'),
                    (int) ($m['level'] ?? 1),
                    (int) ($m['xp'] ?? 0),
                    (int) ($m['reputation'] ?? 0),
                    count($w)
                ));
                return true;

            case 'lang':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                if ($argString !== '' && isset(Translator::LANGUAGES[strtolower($argString)])) {
                    $code = strtolower($argString);
                    $this->settings->setChatLanguage($targetChatId, $code);
                    $this->api->sendMessage($chatId, $this->i18n->get($code, 'lang_updated', ['lang' => Translator::LANGUAGES[$code]['name']]));
                    return true;
                }
                $msgRes = $this->api->sendMessage($chatId, 'Loading...');
                $mid = (int) ($msgRes['result']['message_id'] ?? 0);
                if ($mid > 0) {
                    $this->adminPanel->renderLanguageMenu($chatId, $targetChatId, $mid);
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
                $this->api->sendMessage($chatId, "ℹ️ <b>" . InputValidator::escapeHtml((string) ($row['title'] ?? 'Group')) . "</b>\n\n{$about}");
                return true;

            case 'setabout':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                Connection::execute('UPDATE chats SET about_text = ? WHERE chat_id = ?', [$argString, $targetChatId]);
                $this->api->sendMessage($chatId, '✅ Group description updated.');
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
                    $this->api->sendMessage($chatId, 'Usage: <code>/adminmute @admin 6h|2d [reason]</code>');
                    return true;
                }
                [$dur, $reason] = $this->extractDurationAndReason($argString, true);
                if ($dur < 3600) {
                    $dur = 3600;
                }
                $res = $this->adminRestrict->restrictAdminMessages($targetChatId, $targetId, $dur, $userId, $reason);
                if (empty($res['ok'])) {
                    $this->api->sendMessage($chatId, '⛔ Cannot restrict the Group Creator or Bot Owner.');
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
                $this->adminRestrict->registerAdmin($targetChatId, $userId, $userId, $role, 'Registered via /regadmin');
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'admin_reg_done'));
                return true;

            case 'assignadmin':
                if (!$this->permissions->isChatCreator($targetChatId, $userId) && !$this->permissions->isSudo($userId)) {
                    $this->api->sendMessage($chatId, '⛔ Only the Group Creator can assign admins.');
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId === null) {
                    $this->api->sendMessage($chatId, 'Usage: <code>/assignadmin @user [admin|moderator]</code>');
                    return true;
                }
                $role = str_contains(strtolower($argString), 'moderator') ? 'moderator' : 'admin';
                if ($role === 'admin') {
                    $this->api->promoteChatMember($targetChatId, $targetId, true);
                }
                $this->adminRestrict->registerAdmin($targetChatId, $targetId, $userId, $role, 'Assigned by creator');
                $this->api->sendMessage($chatId, "✅ Assigned & registered <code>{$targetId}</code> as <b>{$role}</b>.");
                return true;

            case 'revokeadmin':
                if (!$this->permissions->isChatCreator($targetChatId, $userId) && !$this->permissions->isSudo($userId)) {
                    $this->api->sendMessage($chatId, '⛔ Only the Group Creator can revoke admins.');
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId !== null) {
                    $this->adminRestrict->revokeAssignedAdmin($targetChatId, $targetId, $userId);
                    $this->api->promoteChatMember($targetChatId, $targetId, false);
                    $this->api->sendMessage($chatId, "❌ Revoked admin privileges & registration for <code>{$targetId}</code>.");
                }
                return true;

            case 'autointeract':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $next = $this->settings->toggleFeature($targetChatId, 'auto_interaction_enabled', $userId);
                $this->api->sendMessage($chatId, '🤖 Auto Interaction: <b>' . ($next ? 'ON' : 'OFF') . '</b>');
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
                    $this->api->sendMessage($chatId, "✅ Warn removed. Remaining: <b>{$left}</b>");
                }
                return true;

            case 'resetwarns':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId !== null) {
                    $this->moderation->resetWarns($targetChatId, $targetId, $userId);
                    $this->api->sendMessage($chatId, "✅ All warnings reset for <code>{$targetId}</code>.");
                }
                return true;

            case 'warns':
                $targetId = $this->resolveTargetUserId($msg, $argString) ?? $userId;
                $warns = $this->moderation->getWarnings($targetChatId, $targetId);
                $lines = ["⚠️ <b>Active Warnings (" . count($warns) . ")</b>"];
                foreach ($warns as $i => $w) {
                    $lines[] = ($i + 1) . '. ' . InputValidator::escapeHtml((string) ($w['reason'] ?: 'No reason'));
                }
                $this->api->sendMessage($chatId, implode("\n", $lines));
                return true;

            case 'setwarnlimit':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $lim = max(1, min(20, (int) $argString));
                $this->settings->updateSettingColumn($targetChatId, 'warn_limit', $lim);
                $this->api->sendMessage($chatId, "✅ Warn limit set to <b>{$lim}</b>.");
                return true;

            case 'setwarnmode':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $mode = strtolower(trim($argString));
                if (in_array($mode, ['ban', 'kick', 'mute', 'tmute', 'tban', 'softban'], true)) {
                    $this->settings->updateSettingColumn($targetChatId, 'warn_mode', $mode);
                    $this->api->sendMessage($chatId, "✅ Warn limit action set to <b>{$mode}</b>.");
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
                    $this->api->sendMessage($chatId, '🔒 Available locks: <code>' . implode(', ', array_keys($lockMap)) . '</code>');
                    return true;
                }
                $state = $cmd === 'lock';
                $this->settings->setLock($targetChatId, $lockKey, $state, $userId);
                $this->api->sendMessage($chatId, ($state ? '🔒 Locked' : '🔓 Unlocked') . ": <b>{$lockKey}</b>");
                return true;

            case 'locks':
            case 'locktypes':
                $locks = $this->settings->getAllLocks($targetChatId);
                $lines = ["🔐 <b>Chat Locks Status</b>"];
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
                    $this->api->sendMessage($chatId, "🚨 Anti-Flood enabled: max <b>{$num}</b> msgs/window.");
                } else {
                    $next = $this->settings->toggleFeature($targetChatId, 'anti_flood_enabled', $userId);
                    $this->api->sendMessage($chatId, '🚨 Anti-Flood: <b>' . ($next ? 'ON' : 'OFF') . '</b>');
                }
                return true;

            case 'antiraid':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $next = $this->settings->toggleFeature($targetChatId, 'anti_raid_enabled', $userId);
                $this->api->sendMessage($chatId, '🛡️ Anti-Raid: <b>' . ($next ? 'ON' : 'OFF') . '</b>');
                return true;

            case 'lockdown':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $next = $this->settings->toggleFeature($targetChatId, 'emergency_lockdown_mode', $userId);
                $this->api->sendMessage($chatId, $next ? '🚨 Emergency Lockdown ACTIVATED!' : '✅ Emergency Lockdown lifted.');
                return true;

            case 'nightmode':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $next = $this->settings->toggleFeature($targetChatId, 'night_mode_schedule', $userId);
                $this->api->sendMessage($chatId, '🌙 Night Mode: <b>' . ($next ? 'ON' : 'OFF') . '</b>');
                return true;

            case 'captcha':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $next = $this->settings->toggleFeature($targetChatId, 'captcha_gate_enabled', $userId);
                $this->api->sendMessage($chatId, '🧩 CAPTCHA Gate: <b>' . ($next ? 'ON' : 'OFF') . '</b>');
                return true;

            case 'welcome':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $next = $this->settings->toggleFeature($targetChatId, 'welcome_enabled', $userId);
                $this->api->sendMessage($chatId, '👋 Welcome Messages: <b>' . ($next ? 'ON' : 'OFF') . '</b>');
                return true;

            case 'setwelcome':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $argString === '') {
                    return true;
                }
                $this->welcome->setWelcomeText($targetChatId, $argString);
                $this->api->sendMessage($chatId, '✅ Welcome message updated.');
                return true;

            case 'goodbye':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $next = $this->settings->toggleFeature($targetChatId, 'goodbye_enabled', $userId);
                $this->api->sendMessage($chatId, '👋 Goodbye Messages: <b>' . ($next ? 'ON' : 'OFF') . '</b>');
                return true;

            case 'setgoodbye':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $argString === '') {
                    return true;
                }
                $this->welcome->setGoodbyeText($targetChatId, $argString);
                $this->api->sendMessage($chatId, '✅ Goodbye message updated.');
                return true;

            case 'filter':
            case 'extra':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $fParts = preg_split('/\s+/', $argString, 2) ?: [];
                if (count($fParts) < 2) {
                    $this->api->sendMessage($chatId, 'Usage: <code>/filter keyword reply text</code>');
                    return true;
                }
                $this->automation->saveFilter($targetChatId, $fParts[0], $fParts[1], $userId);
                $this->api->sendMessage($chatId, '⚡ Filter saved for <code>' . InputValidator::escapeHtml($fParts[0]) . '</code>.');
                return true;

            case 'stop':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $argString === '') {
                    return true;
                }
                $this->automation->deleteFilter($targetChatId, $argString);
                $this->api->sendMessage($chatId, '🗑️ Filter removed.');
                return true;

            case 'filters':
                $rows = $this->automation->listFilters($targetChatId);
                $list = array_map(static fn(array $r): string => '• <code>' . InputValidator::escapeHtml((string) $r['trigger_keyword']) . '</code>', $rows);
                $this->api->sendMessage($chatId, "⚡ <b>Active Filters (" . count($rows) . ")</b>\n" . ($list !== [] ? implode("\n", $list) : '-'));
                return true;

            case 'note':
            case 'save':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $nParts = preg_split('/\s+/', $argString, 2) ?: [];
                if (count($nParts) < 2) {
                    $this->api->sendMessage($chatId, 'Usage: <code>/note name content</code>');
                    return true;
                }
                $this->automation->saveNote($targetChatId, $nParts[0], $nParts[1], $userId);
                $this->api->sendMessage($chatId, '📝 Note <code>' . InputValidator::escapeHtml($nParts[0]) . '</code> saved.');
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
                $this->api->sendMessage($chatId, '🗑️ Note deleted.');
                return true;

            case 'notes':
                $rows = $this->automation->listNotes($targetChatId);
                $list = array_map(static fn(array $r): string => '• <code>#' . InputValidator::escapeHtml((string) $r['note_name']) . '</code>', $rows);
                $this->api->sendMessage($chatId, "📝 <b>Saved Notes (" . count($rows) . ")</b>\n" . ($list !== [] ? implode("\n", $list) : '-'));
                return true;

            case 'blocklist':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                if ($argString === '') {
                    $rows = $this->automation->listBlacklists($targetChatId);
                    $list = array_map(static fn(array $r): string => '• <code>' . InputValidator::escapeHtml((string) $r['pattern']) . '</code> (' . $r['action_mode'] . ')', $rows);
                    $this->api->sendMessage($chatId, "🚫 <b>Blacklisted Words</b>\n" . ($list !== [] ? implode("\n", $list) : '-'));
                    return true;
                }
                $this->automation->addBlacklist($targetChatId, $argString, $userId);
                $this->api->sendMessage($chatId, '🚫 Added to blacklist: <code>' . InputValidator::escapeHtml($argString) . '</code>');
                return true;

            case 'rmblocklist':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $argString === '') {
                    return true;
                }
                $this->automation->removeBlacklist($targetChatId, $argString);
                $this->api->sendMessage($chatId, '✅ Removed from blacklist.');
                return true;

            case 'forcejoin':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $argString === '') {
                    return true;
                }
                $chRes = $this->api->getChat($argString);
                if (empty($chRes['ok'])) {
                    $this->api->sendMessage($chatId, '❌ Could not find channel or bot lacks access.');
                    return true;
                }
                $ch = $chRes['result'];
                $this->channelGuard->addForceChannel($targetChatId, (int) $ch['id'], $ch['username'] ?? null, (string) ($ch['title'] ?? 'Channel'), $ch['invite_link'] ?? null);
                $this->api->sendMessage($chatId, '📢 Force-Subscribe enabled for <b>' . InputValidator::escapeHtml((string) ($ch['title'] ?? $argString)) . '</b>.');
                return true;

            case 'rmforcejoin':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $argString === '') {
                    return true;
                }
                $this->channelGuard->removeForceChannel($targetChatId, (int) $argString);
                $this->api->sendMessage($chatId, '✅ Force-Subscribe channel removed.');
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
                $this->api->sendMessage($chatId, '✅ Channel auto-footer configured.');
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
                Connection::execute(
                    'INSERT IGNORE INTO chat_allowlist (chat_id, allow_type, allow_value, added_by) VALUES (?, ?, ?, ?)',
                    [$targetChatId, $type, ltrim(strtolower($argString), '@'), $userId]
                );
                $this->api->sendMessage($chatId, "✅ Added to {$type} allowlist.");
                return true;

            case 'promote':
            case 'demote':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId !== null) {
                    $this->api->promoteChatMember($targetChatId, $targetId, $cmd === 'promote');
                    $this->api->sendMessage($chatId, $cmd === 'promote' ? '👑 User promoted.' : '⬇️ User demoted.');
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
                    $this->api->sendMessage($chatId, "✅ Updated role to <b>{$role}</b> for <code>{$targetId}</code>.");
                }
                return true;

            case 'modlist':
            case 'admins':
                $res = $this->api->getChatAdministrators($targetChatId);
                $lines = ["👑 <b>Group Administrators</b>"];
                foreach (($res['result'] ?? []) as $adm) {
                    $u = $adm['user'] ?? [];
                    $lines[] = '• ' . InputValidator::userMention((int) ($u['id'] ?? 0), (string) ($u['first_name'] ?? 'Admin'));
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
                    $this->api->sendMessage($chatId, "🧹 Purged <b>{$cnt}</b> messages.");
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
                    $this->api->sendMessage($chatId, '🔗 <b>Invite Link:</b> ' . InputValidator::escapeHtml((string) $res['result']));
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
                    $this->api->sendMessage($chatId, 'Usage: <code>/poll Question | Option 1 | Option 2</code>');
                }
                return true;

            case 'afk':
                $this->automation->setAfk($userId, $argString);
                $this->api->sendMessage($chatId, '💤 ' . InputValidator::userMention($userId, (string) ($msg['from']['first_name'] ?? 'User')) . ' is now AFK.');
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
                $lines = [$cmd === 'toprep' ? '🏅 <b>Top Reputation</b>' : '🏆 <b>Top Active Members</b>'];
                foreach ($rows as $i => $r) {
                    $lines[] = ($i + 1) . '. ' . InputValidator::userMention((int) $r['user_id'], (string) ($r['first_name'] ?? 'User'))
                        . " — Lv.{$r['level']} ({$r['xp']} XP | {$r['reputation']} Rep)";
                }
                $this->api->sendMessage($chatId, implode("\n", $lines));
                return true;

            case 'report':
                $targetUserId = isset($msg['reply_to_message']['from']['id']) ? (int) $msg['reply_to_message']['from']['id'] : null;
                $targetMsgId = isset($msg['reply_to_message']['message_id']) ? (int) $msg['reply_to_message']['message_id'] : null;
                $ticketId = $this->automation->createTicket($targetChatId, $userId, $targetUserId, $targetMsgId, $argString);
                $this->api->sendMessage($chatId, "🎫 Report Ticket <b>#{$ticketId}</b> submitted to admins.");
                return true;

            case 'newfed':
                if ($argString === '') {
                    return true;
                }
                $fedId = $this->federation->createFederation($argString, $userId);
                $this->api->sendMessage($chatId, "🌐 Federation created!\nID: <code>{$fedId}</code>");
                return true;

            case 'joinfed':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang) || $argString === '') {
                    return true;
                }
                $ok = $this->federation->joinFederation($targetChatId, $argString);
                $this->api->sendMessage($chatId, $ok ? '🌐 Group joined federation.' : '❌ Federation not found.');
                return true;

            case 'leavefed':
                if (!$this->requireAdmin($chatId, $targetChatId, $userId, $lang)) {
                    return true;
                }
                $this->federation->leaveFederation($targetChatId);
                $this->api->sendMessage($chatId, '🌐 Left federation.');
                return true;

            case 'fban':
            case 'unfban':
                $fedId = $this->federation->getChatFederationId($targetChatId);
                if ($fedId === null || !$this->federation->isFedAdmin($fedId, $userId)) {
                    $this->api->sendMessage($chatId, '❌ You are not a Federation Admin for this chat.');
                    return true;
                }
                $targetId = $this->resolveTargetUserId($msg, $argString);
                if ($targetId !== null) {
                    if ($cmd === 'fban') {
                        $cnt = $this->federation->fedBan($fedId, $targetId, $userId, $this->stripTargetToken($argString));
                        $this->api->sendMessage($chatId, "🌐 Federation Banned <code>{$targetId}</code> across <b>{$cnt}</b> chats.");
                    } else {
                        $cnt = $this->federation->fedUnban($fedId, $targetId);
                        $this->api->sendMessage($chatId, "🌐 Federation Unbanned <code>{$targetId}</code> across <b>{$cnt}</b> chats.");
                    }
                }
                return true;

            case 'fedinfo':
                $fedId = $argString !== '' ? $argString : ($this->federation->getChatFederationId($targetChatId) ?? '');
                $this->api->sendMessage($chatId, $fedId !== '' ? $this->federation->formatFedInfo($fedId) : 'No federation linked.');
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
                        $this->api->sendMessage($chatId, "🌐 Global Ban enforced on <code>{$targetId}</code>.");
                    } else {
                        $this->moderation->globalUnban($targetId);
                        $this->api->sendMessage($chatId, "✅ Global Ban lifted on <code>{$targetId}</code>.");
                    }
                }
                return true;

            case 'forget':
                Connection::transaction(static function () use ($userId): void {
                    Connection::execute('UPDATE users SET username = NULL, first_name = "Deleted", last_name = NULL, afk_reason = NULL WHERE user_id = ?', [$userId]);
                    Connection::execute('DELETE FROM admin_connections WHERE user_id = ?', [$userId]);
                    Connection::execute('DELETE FROM flood_counters WHERE user_id = ?', [$userId]);
                    Connection::execute('DELETE FROM captcha_challenges WHERE user_id = ?', [$userId]);
                });
                $this->api->sendMessage($chatId, '🗑️ Your personal profile cache has been erased.');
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
