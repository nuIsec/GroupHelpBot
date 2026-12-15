# AegisGuard — PHP 8.1+ & MySQL Telegram Group & Channel Helper Bot

AegisGuard is a modular, production-grade **PHP 8.1+ & MySQL** Telegram Group & Channel Protection Bot (running **strictly inside Telegram with zero website UI**), unifying the strongest protections and management capabilities from open-source Telegram Group Helper, Rose, GroupButler, TeleGuard, JoinCaptcha, and Channel-Controller projects into a single engine with **310 features**, **8 languages**, a **50-button transparent inline `/admin` panel**, **mandatory admin registration & assignment**, **timed admin message restrictions**, and **automatic webhook registration via `webhook.php`**.

---

## Key Features

### 1. 50-Button Transparent Inline Admin Panel (`/admin`)
- **Mandatory Admin Registration & Assignment**: Admins must register via the transparent registration gate (`📝 Complete Mandatory Registration`) or be assigned by the Group Creator (`/assignadmin @user`, `/revokeadmin @user`).
- **50 Distinct Transparent Buttons (25 × 2 Grid)**: Every protection and moderation toggle sits directly inside `/admin` as an independent button — tap once to enable (`✅`), tap again to disable (`❌`):
  - **Open Chat & Offensive Language Library (`ProfanityLibrary`)**: Blocks offensive words across 8 languages, Arabic diacritic/Alef/Teh-Marbuta obfuscation, and leetspeak (`f*ck`, `sh1t`, `@ss`), plus dedicated **Open Chat Shield Mode**.
  - **Links & Telegram Channel Links**: Separate instant toggles for **Block All Links**, **Block TG Channel Links** (`t.me/...`, `t.me/s/...`, `t.me/+...`, `tg://`), **Block Invite Links**, **Block Shorteners**, **Block Crypto Scams**, and **Block Phishing Domains**.
  - **Timed Administrator Message Restrictions**: Silence any administrator from sending messages for X hours or X days (`/adminmute @admin 6h` or `3d`, `/adminunmute @admin`, or directly via `🔇 Admin Mute (Hrs/Days)` in `/admin`).
  - **Block / Unblock Control Center**: Instant 1-tap unblock/unban/unmute list plus `/block`, `/unblock`, `/ban`, `/tban`, `/sban`, `/dban`, `/mute`, `/tmute`, `/kick`, `/softban`.
  - **Automatic Interaction Engine (`AutoInteractionService`)**: Separate toggles for contextual greetings, automatic rules assistance, and thank-you replies, plus custom `#extra` / `/filter` triggers, `/notes`, reputation (`++`/`--`), XP leveling, and AFK tracking.
  - **Media & Source Locks**: Separate toggles for Photos, Videos, Stickers, GIFs, Voice, Video Notes, Documents, APK/EXE Malware, Polls, Contacts, Forwards, Channel Forwards, Inline Bots, Adding Bots, and Edit-Bypass Guard.
  - **Flood, Raid, Night Mode & CAPTCHA**: Sliding-window Anti-Flood, Anti-Raid surge lockdown, scheduled Night Mode, and 6-mode CAPTCHA verification (Button, Math, Emoji, Rules, Quiz, Join Request).
  - **Channel Protection & Force-Subscribe**: Anti-duplicate/stolen media hash detection (`file_unique_id`), anti-external forward, auto-footer watermark, and `/forcejoin @channel`.
  - **Federations & Privacy**: Multi-group unified bans (`/newfed`, `/joinfed`, `/fban`, `/unfban`) and GDPR personal cache erasure (`/forget`).
  - **Strict Hosting Isolation**: Zero backup/export/import commands, zero file-upload buttons or hosting upload endpoints, and strict masking of the hosting domain from users and admins.

### 2. 8 Built-In Languages (`locales/`)
English (`en`, default), Arabic (`ar`), Chinese (`zh`), Russian (`ru`), Spanish (`es`), Korean (`ko`), Indonesian (`id`), and Turkish (`tr`).

---

## Setup & Running Instructions

### Step 1: Configure `.env`
Edit `.env` (or copy `.env.example` to `.env`):

```env
BOT_TOKEN="123456789:AAF_your_telegram_bot_token"
BOT_USERNAME="YourBotUsername"
BOT_OWNER_ID="123456789"
WEBHOOK_URL="https://yourdomain.com/webhook.php"
WEBHOOK_SECRET="choose_a_strong_random_secret"
AUTO_SETUP_WEBHOOK="true"
REQUIRE_ADMIN_REGISTRATION="true"

DB_HOST="127.0.0.1"
DB_PORT="3306"
DB_DATABASE="aegisguard_bot"
DB_USERNAME="root"
DB_PASSWORD="your_mysql_password"
```

### Step 2: Upload / Create MySQL Database Tables via `Migrator.php`
All 30 tables (`utf8mb4_unicode_ci`) are created automatically by `AegisGuard\Bot\Database\Migrator`:

- **Via CLI (VPS / Terminal):**
  ```bash
  php migrate.php
  # or
  php cli.php migrate
  ```
- **Via Shared Hosting (HTTPS with `WEBHOOK_SECRET` from `.env`):**
  Open in your browser or request:
  ```
  https://yourdomain.com/migrate.php?secret=YOUR_WEBHOOK_SECRET
  ```
- **Programmatically in PHP:**
  ```php
  require_once __DIR__ . '/autoload.php';
  \AegisGuard\Bot\Config\Env::load(__DIR__ . '/.env');
  $executed = \AegisGuard\Bot\Database\Migrator::migrate(__DIR__ . '/database/schema.sql');
  ```

### Step 3: Automatic Webhook Setup (`webhook.php`) — No `curl` Needed
`webhook.php` automatically reads `BOT_TOKEN`, `WEBHOOK_URL` (auto-detecting HTTPS host if left blank), and `WEBHOOK_SECRET` from `.env`:
1. Deploy this folder to your HTTPS PHP 8.1+ server.
2. Simply open `webhook.php` once in your browser (or visit `?refresh=1` after changing commands).
3. `webhook.php` automatically calls Telegram `setWebhook` (with secret token verification) and `BotCommands::syncAll()` (`setMyCommands` for both default users and chat administrators), returning a domain-masked JSON status confirmation without exposing your hosting domain.
4. Both `webhook.php` (on first visit or `?refresh=1`) and `php cli.php set-webhook` automatically add `/start`, `/admin`, `/help`, `/lang`, `/regadmin`, `/assignadmin`, `/adminmute`, `/block`, `/unblock`, and all core commands to Telegram's command menu.
5. From that moment onward, Telegram sends all `POST` updates directly to `webhook.php`.

### Step 4: Alternative — CLI Long Polling (No Domain/HTTPS Needed)
```bash
php poll.php
```

---

## PHP Developer Documentation

### Directory & PSR-4 Namespace (`AegisGuard\Bot\`)

| File / Class | Responsibility |
| --- | --- |
| `autoload.php` | Zero-dependency PSR-4 autoloader (also compatible with Composer `vendor/autoload.php`). |
| `webhook.php` | Self-configuring webhook entry point: `GET` auto-registers webhook & commands from `.env`; `POST` verifies `X-Telegram-Bot-Api-Secret-Token` and dispatches updates. |
| `migrate.php` | Standalone CLI & secret-protected HTTPS database table installer calling `Migrator::migrate()`. |
| `poll.php` | CLI long-polling daemon (`getUpdates`) with MySQL offset persistence and periodic CAPTCHA/broadcast housekeeping. |
| `cli.php` | CLI maintenance tool (`migrate`, `set-webhook`, `delete-webhook`, `sync-commands`, `features-count`, `health`). |
| `bot/BotApplication.php` | Central dependency container & update router (`handleUpdate(array $rawUpdate)`). |
| `bot/Config/BotCommands.php` | Central Telegram Bot API command menu registry (`defaultCommands`, `adminCommands`, `syncAll`) auto-synced on webhook creation. |
| `bot/Config/Env.php` | `.env` parser (`Env::load`, `Env::get`, `Env::getInt`, `Env::getBool`, `Env::getList`). |
| `bot/Config/FeatureRegistry.php` | Master catalog of 310 features across 15 categories with compact index mappers (`globalFeatureIndex`, `categoryIndex`) keeping Telegram `callback_data` <= 64 bytes. |
| `bot/Database/Connection.php` | Singleton PDO MySQL wrapper (`fetchAll`, `fetchOne`, `execute`, `transaction`) with explicit typed parameter binding (`PARAM_INT`, `PARAM_BOOL`, `PARAM_NULL`, `PARAM_STR`). |
| `bot/Database/Migrator.php` | `Migrator::migrate(string $schemaPath): int` — creates database if missing and executes `database/schema.sql`. |
| `bot/Security/ProfanityLibrary.php` | Multilingual offensive text library (`containsOffensiveLanguage`) with Arabic diacritic & leetspeak normalization (`normalize`), plus `containsTelegramChannelLink`. |
| `bot/Security/PermissionService.php` | Role hierarchy (`isOwner`, `isSudo`, `isChatCreator`, `isChatAdmin`, `isWhitelistedOrExempt`, `getManagedChatsForUser`). |
| `bot/Security/InputValidator.php` | HTML escaping, duration parsing (`10m`, `2h`, `3d`, `1w`), ReDoS-safe regex validation, URL/domain extraction, and inline button markup parsing. |
| `bot/Services/AdminRestrictionService.php` | Mandatory admin registration (`isAdminRegistered`, `registerAdmin`, `revokeAssignedAdmin`) and timed admin message locks (`restrictAdminMessages`, `unrestrictAdminMessages`, `enforceAdminMessageLock`). |
| `bot/Services/ProtectionService.php` | Core security engine: Open Chat Shield, profanity library, link & channel-link locks, 40+ media/source locks, anti-flood, anti-raid, night mode, and blacklists. |
| `bot/Services/ModerationService.php` | `banUser`, `unbanUser`, `kickUser`, `muteUser`, `unmuteUser`, `warnUser`, `removeLastWarn`, `resetWarns`, `globalBan`, `purgeRange`. |
| `bot/Services/ChannelGuardService.php` | Channel post protection (`handleChannelPost`), `file_unique_id` anti-duplicate media guard, auto-footer, and `enforceForceSubscribe`. |
| `bot/Services/CaptchaService.php` | 6-mode newcomer verification (`challengeNewMember`, `handleVerificationCallback`, `cleanupExpired`). |
| `bot/Services/AutoInteractionService.php` | Contextual automatic replies (`process`) for greetings, rules queries, and appreciation messages. |
| `bot/Services/AutomationService.php` | Custom filters, `#extra` triggers, `/notes`, blacklists, XP leveling, reputation `++`/`--`, AFK, tickets, and scheduled broadcasts. |
| `bot/Services/FederationService.php` | Multi-group trust networks (`createFederation`, `joinFederation`, `fedBan`, `fedUnban`). |
| `bot/Handlers/AdminPanelHandler.php` | 50-button `/admin` inline dashboard, mandatory registration screen, timed admin mute menu, admin assignment menu, block/unblock menu, and 310+ feature hub. |
| `bot/Handlers/CallbackHandler.php` | Routes all inline callbacks (`adm:*`, `cap:*`, `mod:*`, `chn:*`, `rule:*`, `help:*`) with admin & registration verification. |
| `bot/Handlers/CommandHandler.php` | Dispatches 110+ bot commands (`/admin`, `/block`, `/unblock`, `/adminmute`, `/adminunmute`, `/assignadmin`, `/revokeadmin`, `/regadmin`, `/lock`, `/warn`, `/mute`, `/ban`, `/forget`, etc.). |
| `bot/Handlers/MessageHandler.php` | Full update pipeline ordering timed admin locks, force-subscribe, protection checks, commands, automation, and auto-interaction. |

### Key MySQL Tables (`database/schema.sql`)
- `chats`, `chat_settings`, `chat_locks`, `chat_allowlist`, `force_channels`
- `users`, `chat_members`, `admin_connections`, `admin_registrations`, `admin_restrictions`
- `warnings`, `moderation_actions`, `global_bans`, `filters`, `blacklists`, `notes`, `welcomes`, `captcha_challenges`
- `federations`, `fed_chats`, `fed_admins`, `fed_bans`
- `channel_guards`, `channel_media_hashes`, `flood_counters`, `raid_events`, `scheduled_messages`, `tickets`, `audit_logs`, `bot_state`
