<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Handlers;

use AegisGuard\Bot\Config\FeatureRegistry;
use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\I18n\Translator;
use AegisGuard\Bot\Security\InputValidator;
use AegisGuard\Bot\Security\PermissionService;
use AegisGuard\Bot\Services\AdminRestrictionService;
use AegisGuard\Bot\Services\CaptchaService;
use AegisGuard\Bot\Services\ChannelGuardService;
use AegisGuard\Bot\Services\ChatSettingsService;
use AegisGuard\Bot\Services\ModerationService;
use AegisGuard\Bot\Telegram\ApiClient;
use AegisGuard\Bot\Telegram\Update;

/**
 * Dispatches all Transparent Inline Button (callback_query) interactions.
 */
final class CallbackHandler
{
    public function __construct(
        private readonly ApiClient $api,
        private readonly ChatSettingsService $settings,
        private readonly PermissionService $permissions,
        private readonly ModerationService $moderation,
        private readonly CaptchaService $captcha,
        private readonly ChannelGuardService $channelGuard,
        private readonly AdminRestrictionService $adminRestrict,
        private readonly AdminPanelHandler $adminPanel,
        private readonly Translator $i18n
    ) {
    }

    public function handle(Update $update): void
    {
        $cb = $update->callbackQuery;
        if ($cb === null) {
            return;
        }

        $callbackId = (string) ($cb['id'] ?? '');
        $data = (string) ($cb['data'] ?? '');
        $clicker = $cb['from'] ?? [];
        $clickerId = (int) ($clicker['id'] ?? 0);
        $message = $cb['message'] ?? [];
        $displayChatId = (int) ($message['chat']['id'] ?? 0);
        $messageId = (int) ($message['message_id'] ?? 0);

        if ($clickerId > 0) {
            $this->settings->ensureUser($clicker);
        }

        if ($data === '' || $data === 'noop') {
            $this->api->answerCallbackQuery($callbackId);
            return;
        }

        $parts = explode(':', $data);
        $ns = $parts[0] ?? '';

        if ($ns === 'cap' && ($parts[1] ?? '') === 'ans') {
            $chatId = (int) ($parts[2] ?? 0);
            $targetUserId = (int) ($parts[3] ?? 0);
            $answer = implode(':', array_slice($parts, 4));
            $this->captcha->handleVerificationCallback($callbackId, $chatId, $clickerId, $targetUserId, $answer, $messageId);
            return;
        }

        if ($ns === 'chn' && ($parts[1] ?? '') === 'verify_sub') {
            $chatId = (int) ($parts[2] ?? 0);
            $targetUserId = (int) ($parts[3] ?? 0);
            $lang = $this->settings->getChatLanguage($chatId);
            if ($clickerId !== $targetUserId) {
                $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'captcha_not_yours'), true);
                return;
            }
            $channels = Connection::fetchAll('SELECT channel_id FROM force_channels WHERE chat_id = ? AND is_active = 1', [$chatId]);
            foreach ($channels as $ch) {
                $res = $this->api->getChatMember((int) $ch['channel_id'], $targetUserId);
                $status = $res['result']['status'] ?? 'left';
                if (!in_array($status, ['creator', 'administrator', 'member', 'restricted'], true)) {
                    $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'force_sub_still_missing'), true);
                    return;
                }
            }
            if ($messageId > 0) {
                $this->api->deleteMessage($displayChatId, $messageId);
            }
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'force_sub_verified'), false);
            return;
        }

        if ($ns === 'rule' && ($parts[1] ?? '') === 'show') {
            $chatId = (int) ($parts[2] ?? 0);
            $lang = $this->settings->getChatLanguage($chatId);
            $row = Connection::fetchOne('SELECT rules_text FROM chats WHERE chat_id = ?', [$chatId]);
            $rules = !empty($row['rules_text']) ? InputValidator::escapeHtml((string) $row['rules_text']) : $this->i18n->get($lang, 'rules_empty');
            $this->api->answerCallbackQuery($callbackId);
            $this->api->sendMessage($displayChatId, "📜 <b>" . $this->i18n->get($lang, 'rules_title') . "</b>\n\n{$rules}");
            return;
        }

        if ($ns === 'mod') {
            $this->handleModerationCallback($callbackId, $parts, $clickerId, $displayChatId, $messageId);
            return;
        }

        if ($ns === 'adm') {
            $this->handleAdminCallback($callbackId, $parts, $clickerId, $displayChatId, $messageId);
            return;
        }

        if ($ns === 'help') {
            $lang = $this->settings->getChatLanguage($displayChatId);
            $section = $parts[1] ?? 'main';
            $this->api->answerCallbackQuery($callbackId);
            $this->sendHelpSection($displayChatId, $messageId, $lang, $section);
            return;
        }

        $this->api->answerCallbackQuery($callbackId);
    }

    /**
     * @param list<string> $parts
     */
    private function handleModerationCallback(string $callbackId, array $parts, int $clickerId, int $displayChatId, int $messageId): void
    {
        $action = $parts[1] ?? '';
        $chatId = (int) ($parts[2] ?? 0);
        $targetId = (int) ($parts[3] ?? 0);
        $lang = $this->settings->getChatLanguage($chatId);

        if (!$this->permissions->isChatAdmin($chatId, $clickerId)) {
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'err_admin_only'), true);
            return;
        }

        if ($action === 'unwarn') {
            $remaining = $this->moderation->removeLastWarn($chatId, $targetId, $clickerId);
            $this->api->answerCallbackQuery($callbackId, "Warn removed ({$remaining} left)", false);
            $this->api->editMessageText($displayChatId, $messageId, "✅ Warning removed for <code>{$targetId}</code> (remaining: {$remaining}).");
        } elseif ($action === 'ban') {
            $this->moderation->banUser($chatId, $targetId, $clickerId, 'Admin inline action');
            $this->api->answerCallbackQuery($callbackId, 'User banned', false);
        } elseif ($action === 'unmute') {
            $this->moderation->unmuteUser($chatId, $targetId, $clickerId);
            $this->api->answerCallbackQuery($callbackId, 'User unmuted', false);
            $this->api->editMessageText($displayChatId, $messageId, "🔊 User <code>{$targetId}</code> unmuted.");
        }
    }

    /**
     * @param list<string> $parts
     */
    private function handleAdminCallback(string $callbackId, array $parts, int $clickerId, int $displayChatId, int $messageId): void
    {
        $action = $parts[1] ?? '';

        if ($action === 'close') {
            $this->api->answerCallbackQuery($callbackId);
            if ($messageId > 0) {
                $this->api->deleteMessage($displayChatId, $messageId);
            }
            return;
        }

        if ($action === 'select_chat') {
            $this->api->answerCallbackQuery($callbackId);
            $this->adminPanel->showManagedChatSelector($displayChatId, $clickerId, $messageId);
            return;
        }

        $targetChatId = (int) ($parts[2] ?? 0);
        $lang = $this->settings->getChatLanguage($targetChatId ?: $displayChatId);

        if ($targetChatId === 0 || !$this->permissions->isChatAdmin($targetChatId, $clickerId)) {
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'err_admin_only'), true);
            return;
        }

        // Handle self-registration callback directly
        if ($action === 'regself') {
            $role = $this->permissions->isChatCreator($targetChatId, $clickerId) ? 'creator' : 'admin';
            $this->adminRestrict->registerAdmin($targetChatId, $clickerId, $clickerId, $role, 'Self-registered via /admin');
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'admin_reg_done'), false);
            $this->adminPanel->renderMainMenu($displayChatId, $targetChatId, $messageId);
            return;
        }

        // Enforce mandatory admin registration on all other panel actions
        if ($this->adminRestrict->requiresRegistration($targetChatId) && !$this->adminRestrict->isAdminRegistered($targetChatId, $clickerId)) {
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'admin_reg_toast'), true);
            $this->adminPanel->renderMandatoryRegistrationScreen($displayChatId, $targetChatId, $clickerId, $messageId);
            return;
        }

        switch ($action) {
            case 'main':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderMainMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'mtog':
                $featureKey = FeatureRegistry::featureKeyByGlobalIndex((string) ($parts[3] ?? '0'));
                if ($featureKey !== '' && FeatureRegistry::exists($featureKey)) {
                    $next = $this->settings->toggleFeature($targetChatId, $featureKey, $clickerId);
                    $this->api->answerCallbackQuery($callbackId, ($next ? '✅ ON: ' : '❌ OFF: ') . $featureKey, false);
                } else {
                    $this->api->answerCallbackQuery($callbackId);
                }
                $this->adminPanel->renderMainMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'admrest':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderAdminRestrictionMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'arex':
                $targetAdminId = (int) ($parts[3] ?? 0);
                $durSec = (int) ($parts[4] ?? 0);
                if ($durSec <= 0) {
                    $this->adminRestrict->unrestrictAdminMessages($targetChatId, $targetAdminId, $clickerId);
                    $this->api->answerCallbackQuery($callbackId, '🔊 Admin unrestricted', false);
                } else {
                    $res = $this->adminRestrict->restrictAdminMessages($targetChatId, $targetAdminId, $durSec, $clickerId, 'Admin panel restriction');
                    $this->api->answerCallbackQuery($callbackId, !empty($res['ok']) ? '🔇 Admin message lock applied' : '⛔ Cannot restrict Creator', !empty($res['ok']) ? false : true);
                }
                $this->adminPanel->renderAdminRestrictionMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'admreg':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderAdminRegistrationMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'regtog':
                $next = $this->settings->toggleFeature($targetChatId, 'mandatory_admin_registration', $clickerId);
                $this->api->answerCallbackQuery($callbackId, 'Mandatory Reg: ' . ($next ? 'ON' : 'OFF'), false);
                $this->adminPanel->renderAdminRegistrationMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'regrev':
                $targetAdminId = (int) ($parts[3] ?? 0);
                if (!$this->permissions->isChatCreator($targetChatId, $clickerId) && !$this->permissions->isSudo($clickerId)) {
                    $this->api->answerCallbackQuery($callbackId, '⛔ Only Chat Creator can revoke registered admins.', true);
                    return;
                }
                $this->adminRestrict->revokeAssignedAdmin($targetChatId, $targetAdminId, $clickerId);
                $this->api->answerCallbackQuery($callbackId, '❌ Admin registration revoked', false);
                $this->adminPanel->renderAdminRegistrationMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'blkmenu':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderBlockUnblockMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'uact':
                $subAct = (string) ($parts[3] ?? 'unban');
                $targetUid = (int) ($parts[4] ?? 0);
                if ($subAct === 'unban') {
                    $this->moderation->unbanUser($targetChatId, $targetUid, $clickerId, true);
                    $this->api->answerCallbackQuery($callbackId, '🔓 User unbanned', false);
                } else {
                    $this->moderation->unmuteUser($targetChatId, $targetUid, $clickerId, true);
                    $this->api->answerCallbackQuery($callbackId, '🔊 User unmuted', false);
                }
                $this->adminPanel->renderBlockUnblockMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'cats':
                $this->api->answerCallbackQuery($callbackId);
                $page = (int) ($parts[3] ?? 0);
                $this->adminPanel->renderCategoryIndex($displayChatId, $targetChatId, $page, $messageId);
                break;

            case 'cat':
                $this->api->answerCallbackQuery($callbackId);
                $catKey = FeatureRegistry::categoryKeyByIndex((string) ($parts[3] ?? '0'));
                $page = (int) ($parts[4] ?? 0);
                $this->adminPanel->renderCategoryFeatures($displayChatId, $targetChatId, $catKey, $page, $messageId);
                break;

            case 'tog':
                $catKey = FeatureRegistry::categoryKeyByIndex((string) ($parts[3] ?? '0'));
                $page = (int) ($parts[4] ?? 0);
                $featureKey = FeatureRegistry::featureKeyByIndex($catKey, (string) ($parts[5] ?? '0'));
                if ($featureKey !== '' && FeatureRegistry::exists($featureKey)) {
                    $next = $this->settings->toggleFeature($targetChatId, $featureKey, $clickerId);
                    $this->api->answerCallbackQuery($callbackId, ($next ? '✅ ON: ' : '❌ OFF: ') . $featureKey, false);
                } else {
                    $this->api->answerCallbackQuery($callbackId);
                }
                $this->adminPanel->renderCategoryFeatures($displayChatId, $targetChatId, $catKey, $page, $messageId);
                break;

            case 'catall':
                $this->api->answerCallbackQuery($callbackId);
                $catKey = FeatureRegistry::categoryKeyByIndex((string) ($parts[3] ?? '0'));
                $enable = ((int) ($parts[4] ?? 1)) === 1;
                $page = (int) ($parts[5] ?? 0);
                $all = FeatureRegistry::all();
                if (isset($all[$catKey])) {
                    foreach ($all[$catKey]['features'] as $fk => $_) {
                        $this->settings->setFeature($targetChatId, $fk, $enable, $clickerId);
                    }
                }
                $this->adminPanel->renderCategoryFeatures($displayChatId, $targetChatId, $catKey, $page, $messageId);
                break;

            case 'lang':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderLanguageMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'setlang':
                $code = $this->i18n->normalizeLang((string) ($parts[3] ?? 'en'));
                $this->settings->setChatLanguage($targetChatId, $code);
                $this->settings->logAudit($targetChatId, $clickerId, 'lang_changed', ['lang' => $code]);
                $this->api->answerCallbackQuery($callbackId, '🌐 ' . Translator::LANGUAGES[$code]['name'], false);
                $this->adminPanel->renderLanguageMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'captcha':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderCaptchaMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'captog':
                $this->api->answerCallbackQuery($callbackId);
                $this->settings->toggleFeature($targetChatId, 'captcha_gate_enabled', $clickerId);
                $this->adminPanel->renderCaptchaMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'capmode':
                $this->api->answerCallbackQuery($callbackId);
                $mode = (string) ($parts[3] ?? 'button');
                if (in_array($mode, ['button', 'math', 'emoji', 'rules', 'quiz', 'join_request'], true)) {
                    $this->settings->updateSettingColumn($targetChatId, 'captcha_mode', $mode);
                }
                $this->adminPanel->renderCaptchaMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'captime':
                $this->api->answerCallbackQuery($callbackId);
                $sec = max(30, min(600, (int) ($parts[3] ?? 120)));
                $this->settings->updateSettingColumn($targetChatId, 'captcha_timeout_sec', $sec);
                $this->adminPanel->renderCaptchaMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'warns':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderWarningsMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'warnlim':
                $this->api->answerCallbackQuery($callbackId);
                $lim = max(1, min(15, (int) ($parts[3] ?? 3)));
                $this->settings->updateSettingColumn($targetChatId, 'warn_limit', $lim);
                $this->adminPanel->renderWarningsMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'warnmode':
                $this->api->answerCallbackQuery($callbackId);
                $mode = (string) ($parts[3] ?? 'mute');
                if (in_array($mode, ['ban', 'kick', 'mute', 'tmute', 'tban', 'softban'], true)) {
                    $this->settings->updateSettingColumn($targetChatId, 'warn_mode', $mode);
                }
                $this->adminPanel->renderWarningsMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'channel':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderChannelGuardMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'chntog':
                $this->api->answerCallbackQuery($callbackId);
                $col = (string) ($parts[3] ?? '');
                $this->channelGuard->toggleGuardFlag($targetChatId, $col);
                $this->adminPanel->renderChannelGuardMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'presets':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderPresetsMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'preset':
                $preset = (string) ($parts[3] ?? 'balanced');
                if (in_array($preset, ['strict', 'balanced', 'relaxed'], true)) {
                    $this->settings->applySecurityPreset($targetChatId, $preset, $clickerId);
                }
                $this->api->answerCallbackQuery($callbackId, '⚡ Preset: ' . ucfirst($preset), false);
                $this->adminPanel->renderMainMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'stats':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderStatsAndAudit($displayChatId, $targetChatId, $messageId);
                break;
        }
    }

    private function sendHelpSection(int $chatId, int $messageId, string $lang, string $section): void
    {
        $text = match ($section) {
            'mod' => $this->i18n->get($lang, 'help_mod'),
            'locks' => $this->i18n->get($lang, 'help_locks'),
            'channel' => $this->i18n->get($lang, 'help_channel'),
            'fed' => $this->i18n->get($lang, 'help_fed'),
            default => $this->i18n->get($lang, 'help_overview', ['total' => FeatureRegistry::countTotal()]),
        };

        $keyboard = [
            [
                ['text' => '⚖️ Moderation', 'callback_data' => 'help:mod'],
                ['text' => '🔒 Locks & Anti-Spam', 'callback_data' => 'help:locks'],
            ],
            [
                ['text' => '📡 Channel Guard', 'callback_data' => 'help:channel'],
                ['text' => '🌐 Federations', 'callback_data' => 'help:fed'],
            ],
            [
                ['text' => '✖️ ' . $this->i18n->get($lang, 'btn_close'), 'callback_data' => 'adm:close'],
            ],
        ];

        $this->api->editMessageText($chatId, $messageId, $text, $keyboard);
    }
}
