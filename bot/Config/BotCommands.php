<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Config;

use AegisGuard\Bot\Telegram\ApiClient;

/**
 * Central Telegram Bot Command Menu Registry.
 * Automatically registered via setMyCommands whenever a webhook is created.
 */
final class BotCommands
{
    /**
     * Core commands visible in private chats and general group chats (default scope).
     *
     * @return list<array{command: string, description: string}>
     */
    public static function defaultCommands(): array
    {
        return [
            ['command' => 'start', 'description' => 'Start & bot overview'],
            ['command' => 'mypanel', 'description' => 'Open your personal control panel'],
            ['command' => 'admin', 'description' => 'Bot Administrator control panel'],
            ['command' => 'help', 'description' => 'Browse commands & modules'],
            ['command' => 'lang', 'description' => 'Switch language (8 languages)'],
            ['command' => 'rules', 'description' => 'Read group rules'],
            ['command' => 'locks', 'description' => 'View all chat locks'],
            ['command' => 'regadmin', 'description' => 'Complete mandatory admin registration'],
            ['command' => 'assignadmin', 'description' => 'Assign & register a group admin'],
            ['command' => 'adminmute', 'description' => 'Restrict admin messages for hours/days'],
            ['command' => 'adminunmute', 'description' => 'Lift admin message restriction'],
            ['command' => 'block', 'description' => 'Block/ban a user'],
            ['command' => 'unblock', 'description' => 'Unblock/unban a user'],
            ['command' => 'captcha', 'description' => 'Toggle newcomer CAPTCHA'],
            ['command' => 'antiraid', 'description' => 'Toggle anti-raid shield'],
            ['command' => 'forcejoin', 'description' => 'Require channel subscription'],
            ['command' => 'features', 'description' => 'List all 315 bot features'],
            ['command' => 'status', 'description' => 'Check bot status'],
            ['command' => 'forget', 'description' => 'Erase your personal profile cache'],
        ];
    }

    /**
     * Full administrator command suite for group/channel admins scope.
     *
     * @return list<array{command: string, description: string}>
     */
    public static function adminCommands(): array
    {
        return [
            ['command' => 'start', 'description' => 'Start & bot overview'],
            ['command' => 'mypanel', 'description' => 'Open your control panel'],
            ['command' => 'admin', 'description' => 'Bot Administrator control panel'],
            ['command' => 'help', 'description' => 'Browse commands & modules'],
            ['command' => 'lang', 'description' => 'Switch language (8 languages)'],
            ['command' => 'regadmin', 'description' => 'Complete mandatory admin registration'],
            ['command' => 'assignadmin', 'description' => 'Assign & register a group admin'],
            ['command' => 'revokeadmin', 'description' => 'Revoke assigned group admin'],
            ['command' => 'adminmute', 'description' => 'Restrict admin messages for hours/days'],
            ['command' => 'adminunmute', 'description' => 'Lift admin message restriction'],
            ['command' => 'block', 'description' => 'Block/ban a user'],
            ['command' => 'unblock', 'description' => 'Unblock/unban a user'],
            ['command' => 'warn', 'description' => 'Warn a member'],
            ['command' => 'mute', 'description' => 'Mute a member'],
            ['command' => 'ban', 'description' => 'Ban a member'],
            ['command' => 'kick', 'description' => 'Kick a member'],
            ['command' => 'lock', 'description' => 'Lock content/link type'],
            ['command' => 'unlock', 'description' => 'Unlock content/link type'],
            ['command' => 'locks', 'description' => 'View all chat locks'],
            ['command' => 'antiflood', 'description' => 'Configure anti-flood limit'],
            ['command' => 'antiraid', 'description' => 'Toggle anti-raid shield'],
            ['command' => 'nightmode', 'description' => 'Toggle scheduled night mode'],
            ['command' => 'lockdown', 'description' => 'Toggle emergency lockdown'],
            ['command' => 'captcha', 'description' => 'Toggle newcomer CAPTCHA'],
            ['command' => 'forcejoin', 'description' => 'Require channel subscription'],
            ['command' => 'setfooter', 'description' => 'Set channel auto-footer'],
            ['command' => 'setwelcome', 'description' => 'Set group welcome message'],
            ['command' => 'setrules', 'description' => 'Set group rules'],
            ['command' => 'autointeract', 'description' => 'Toggle automatic chat interaction'],
            ['command' => 'addinteract', 'description' => 'Add user/admin/channel auto-reply rule'],
            ['command' => 'interacts', 'description' => 'Manage auto-interaction rules'],
            ['command' => 'delinteract', 'description' => 'Delete an auto-interaction rule'],
            ['command' => 'setbotname', 'description' => 'Change bot display name (Bot Admin)'],
            ['command' => 'setbotlang', 'description' => 'Change default bot language (Bot Admin)'],
            ['command' => 'setboticon', 'description' => 'Set bot icon above menu (Bot Admin)'],
            ['command' => 'features', 'description' => 'List all 315 bot features'],
        ];
    }

    /**
     * Registers default and administrator command scopes on Telegram Bot API.
     *
     * @return array{ok: bool, default_ok: bool, admin_scope_ok: bool, command_count: int}
     */
    public static function syncAll(ApiClient $api): array
    {
        $defaultCmds = self::defaultCommands();
        $adminCmds = self::adminCommands();

        $defaultRes = $api->setMyCommands($defaultCmds);
        $adminRes = $api->setMyCommands($adminCmds, ['type' => 'all_chat_administrators']);

        $defaultOk = !empty($defaultRes['ok']);
        $adminOk = !empty($adminRes['ok']);

        return [
            'ok' => $defaultOk,
            'default_ok' => $defaultOk,
            'admin_scope_ok' => $adminOk,
            'command_count' => count($defaultCmds),
        ];
    }
}
