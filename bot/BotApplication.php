<?php

declare(strict_types=1);

namespace AegisGuard\Bot;

use AegisGuard\Bot\Config\Env;
use AegisGuard\Bot\Handlers\AdminPanelHandler;
use AegisGuard\Bot\Handlers\CallbackHandler;
use AegisGuard\Bot\Handlers\CommandHandler;
use AegisGuard\Bot\Handlers\MessageHandler;
use AegisGuard\Bot\I18n\Translator;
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
 * Central Dependency Container & Application Kernel.
 */
final class BotApplication
{
    public readonly ApiClient $api;
    public readonly Translator $i18n;
    public readonly ChatSettingsService $settings;
    public readonly CaptchaService $captcha;
    public readonly AutomationService $automation;
    private readonly CallbackHandler $callbacks;
    private readonly MessageHandler $messages;
    private readonly PermissionService $permissions;

    public function __construct(?string $rootDir = null)
    {
        $base = $rootDir ?? dirname(__DIR__);
        Env::load($base . '/.env');
        date_default_timezone_set(Env::get('TIMEZONE', 'UTC'));

        $this->api = new ApiClient();
        $this->i18n = new Translator($base . '/locales');
        $this->settings = new ChatSettingsService();
        $this->permissions = new PermissionService($this->api);
        $permissions = $this->permissions;
        $moderation = new ModerationService($this->api, $this->settings, $permissions, $this->i18n);
        $protection = new ProtectionService($this->api, $this->settings, $permissions, $moderation, $this->i18n);
        $autoInteraction = new AutoInteractionService($this->api, $this->settings, $permissions, $this->i18n);
        $channelGuard = new ChannelGuardService($this->api, $this->settings, $permissions, $this->i18n, $autoInteraction);
        $this->captcha = new CaptchaService($this->api, $this->settings, $this->i18n);
        $welcome = new WelcomeService($this->api, $this->settings, $this->i18n);
        $this->automation = new AutomationService($this->api, $this->settings, $permissions, $this->i18n);
        $adminRestrict = new AdminRestrictionService($this->api, $this->settings, $permissions, $this->i18n);
        $federation = new FederationService($this->api);

        $adminPanel = new AdminPanelHandler($this->api, $this->settings, $permissions, $channelGuard, $adminRestrict, $this->i18n, $autoInteraction);
        $commands = new CommandHandler(
            $this->api,
            $this->settings,
            $permissions,
            $moderation,
            $welcome,
            $this->automation,
            $channelGuard,
            $adminRestrict,
            $federation,
            $adminPanel,
            $this->i18n,
            $autoInteraction
        );

        $this->callbacks = new CallbackHandler(
            $this->api,
            $this->settings,
            $permissions,
            $moderation,
            $this->captcha,
            $channelGuard,
            $adminRestrict,
            $adminPanel,
            $this->i18n,
            $autoInteraction
        );

        $this->messages = new MessageHandler(
            $this->api,
            $this->settings,
            $permissions,
            $moderation,
            $protection,
            $channelGuard,
            $this->captcha,
            $welcome,
            $this->automation,
            $autoInteraction,
            $adminRestrict,
            $federation,
            $commands,
            $this->i18n
        );
    }

    /**
     * @param array<string, mixed> $rawUpdate
     */
    public function handleUpdate(array $rawUpdate): void
    {
        $this->settings->clearRuntimeCaches();
        $this->permissions->clearCache();

        $update = new Update($rawUpdate);
        if ($update->kind === 'callback_query') {
            $this->callbacks->handle($update);
            return;
        }
        $this->messages->handle($update);
    }
}
