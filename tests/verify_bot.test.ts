import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';

const ROOT = process.cwd();

function collectFiles(dir: string, ext: string): string[] {
  const results: string[] = [];
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) {
      results.push(...collectFiles(full, ext));
    } else if (entry.name.endsWith(ext)) {
      results.push(full);
    }
  }
  return results;
}

function scanPhpStructure(source: string): {
  braceBalance: number;
  parenBalance: number;
  bracketBalance: number;
  unterminatedString: boolean;
} {
  let i = 0;
  const n = source.length;
  let braceBalance = 0;
  let parenBalance = 0;
  let bracketBalance = 0;
  let inSingle = false;
  let inDouble = false;
  let inLineComment = false;
  let inBlockComment = false;

  while (i < n) {
    const ch = source[i];
    const next = i + 1 < n ? source[i + 1] : '';

    if (inLineComment) {
      if (ch === '\n') inLineComment = false;
      i++;
      continue;
    }
    if (inBlockComment) {
      if (ch === '*' && next === '/') {
        inBlockComment = false;
        i += 2;
        continue;
      }
      i++;
      continue;
    }
    if (inSingle) {
      if (ch === '\\') {
        i += 2;
        continue;
      }
      if (ch === "'") inSingle = false;
      i++;
      continue;
    }
    if (inDouble) {
      if (ch === '\\') {
        i += 2;
        continue;
      }
      if (ch === '"') inDouble = false;
      i++;
      continue;
    }

    if (ch === '/' && next === '/') {
      inLineComment = true;
      i += 2;
      continue;
    }
    if (ch === '#') {
      inLineComment = true;
      i++;
      continue;
    }
    if (ch === '/' && next === '*') {
      inBlockComment = true;
      i += 2;
      continue;
    }
    if (ch === "'") {
      inSingle = true;
      i++;
      continue;
    }
    if (ch === '"') {
      inDouble = true;
      i++;
      continue;
    }

    if (ch === '{') braceBalance++;
    else if (ch === '}') braceBalance--;
    else if (ch === '(') parenBalance++;
    else if (ch === ')') parenBalance--;
    else if (ch === '[') bracketBalance++;
    else if (ch === ']') bracketBalance--;

    i++;
  }

  return {
    braceBalance,
    parenBalance,
    bracketBalance,
    unterminatedString: inSingle || inDouble,
  };
}

function parsePhpLocaleKeys(filePath: string): Set<string> {
  const src = fs.readFileSync(filePath, 'utf8');
  const keys = new Set<string>();
  const re = /^\s*'([a-z0-9_]+)'\s*=>/gm;
  let m: RegExpExecArray | null;
  while ((m = re.exec(src)) !== null) {
    keys.add(m[1]);
  }
  return keys;
}

test('All PHP files have valid opening tags, balanced delimiters, and valid PSR-4 imports', () => {
  const phpFiles = [
    ...collectFiles(path.join(ROOT, 'bot'), '.php'),
    ...collectFiles(path.join(ROOT, 'locales'), '.php'),
    path.join(ROOT, 'autoload.php'),
    path.join(ROOT, 'webhook.php'),
    path.join(ROOT, 'migrate.php'),
    path.join(ROOT, 'poll.php'),
    path.join(ROOT, 'cli.php'),
  ];

  assert.ok(phpFiles.length >= 28, `Expected >=28 PHP files, found ${phpFiles.length}`);

  for (const file of phpFiles) {
    const src = fs.readFileSync(file, 'utf8');
    const rel = path.relative(ROOT, file);
    assert.ok(src.startsWith('<?php'), `${rel} must start with <?php`);

    const scan = scanPhpStructure(src);
    assert.equal(scan.unterminatedString, false, `${rel} has an unterminated string`);
    assert.equal(scan.braceBalance, 0, `${rel} has unbalanced curly braces (${scan.braceBalance})`);
    assert.equal(scan.parenBalance, 0, `${rel} has unbalanced parentheses (${scan.parenBalance})`);
    assert.equal(scan.bracketBalance, 0, `${rel} has unbalanced brackets (${scan.bracketBalance})`);

    if (rel.startsWith('bot' + path.sep)) {
      const expectedSubDir = path.dirname(rel.slice(4));
      const expectedNs = expectedSubDir === '.'
        ? 'AegisGuard\\Bot'
        : 'AegisGuard\\Bot\\' + expectedSubDir.replaceAll(path.sep, '\\');
      assert.ok(
        src.includes(`namespace ${expectedNs};`),
        `${rel} missing expected namespace ${expectedNs}`
      );
    }

    const useRe = /^use\s+(AegisGuard\\Bot\\[A-Za-z0-9_\\]+);/gm;
    let m: RegExpExecArray | null;
    while ((m = useRe.exec(src)) !== null) {
      const fqcn = m[1];
      const targetRel = 'bot/' + fqcn.replace('AegisGuard\\Bot\\', '').replaceAll('\\', '/') + '.php';
      assert.ok(fs.existsSync(path.join(ROOT, targetRel)), `${rel} imports missing class ${fqcn} (${targetRel})`);
    }
  }
});

test('FeatureRegistry contains 310 distinct features across 15 categories and valid title keys', () => {
  const registrySrc = fs.readFileSync(path.join(ROOT, 'bot/Config/FeatureRegistry.php'), 'utf8');
  const enKeys = parsePhpLocaleKeys(path.join(ROOT, 'locales/en.php'));

  const titleKeyRe = /'title_key'\s*=>\s*'([a-z0-9_]+)'/g;
  const titleKeys: string[] = [];
  let tm: RegExpExecArray | null;
  while ((tm = titleKeyRe.exec(registrySrc)) !== null) {
    titleKeys.push(tm[1]);
    assert.ok(enKeys.has(tm[1]), `Missing locale key ${tm[1]} in en.php`);
  }
  assert.equal(titleKeys.length, 15, `Expected 15 categories, found ${titleKeys.length}`);

  const featureKeyRe = /^\s{20}'([a-z0-9_]+)'\s*=>\s*\['default'\s*=>/gm;
  const featureKeys: string[] = [];
  let fm: RegExpExecArray | null;
  while ((fm = featureKeyRe.exec(registrySrc)) !== null) {
    featureKeys.push(fm[1]);
  }
  assert.equal(featureKeys.length, 310, `Expected 310 features, found ${featureKeys.length}`);
  assert.equal(new Set(featureKeys).size, 310, 'Feature keys must all be unique');
});

test('AdminPanel main menu has 50 distinct transparent buttons and all feature keys exist', () => {
  const panelSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/AdminPanelHandler.php'), 'utf8');
  const registrySrc = fs.readFileSync(path.join(ROOT, 'bot/Config/FeatureRegistry.php'), 'utf8');

  const mainStart = panelSrc.indexOf('public function renderMainMenu(');
  const mainEnd = panelSrc.indexOf('public function renderAdminRestrictionMenu(');
  assert.ok(mainStart > 0 && mainEnd > mainStart, 'Could not locate renderMainMenu bounds');

  const mainBlock = panelSrc.slice(mainStart, mainEnd);

  // Count $t('feature_key', 'Label') instant toggles + explicit module buttons
  const toggleRe = /\$t\('([a-z0-9_]+)',\s*'([^']+)'\)/g;
  const toggles: string[] = [];
  let m: RegExpExecArray | null;
  while ((m = toggleRe.exec(mainBlock)) !== null) {
    toggles.push(m[1]);
    assert.ok(registrySrc.includes(`'${m[1]}' =>`), `AdminPanel toggle references unknown feature ${m[1]}`);
  }

  const moduleBtnRe = /'callback_data'\s*=>\s*"adm:([a-z0-9_]+):/g;
  const moduleBtns: string[] = [];
  while ((m = moduleBtnRe.exec(mainBlock)) !== null) {
    if (m[1] !== 'mtog') {
      moduleBtns.push(m[1]);
    }
  }

  const totalMainButtons = toggles.length + moduleBtns.length;
  assert.equal(toggles.length, 40, `Expected 40 distinct instant toggles in /admin, found ${toggles.length}`);
  assert.equal(moduleBtns.length, 10, `Expected 10 distinct module buttons in /admin, found ${moduleBtns.length}`);
  assert.equal(totalMainButtons, 50, `Expected 50 distinct buttons in /admin main panel, found ${totalMainButtons}`);
  assert.equal(new Set(toggles).size, 40, 'All 40 feature toggle buttons must be unique');
  assert.equal(new Set(moduleBtns).size, 10, 'All 10 module buttons must be unique');
});

test('All 8 language packs exist and have 100% key parity with English default', () => {
  const langs = ['en', 'ar', 'zh', 'ru', 'es', 'ko', 'id', 'tr'];
  const enKeys = parsePhpLocaleKeys(path.join(ROOT, 'locales/en.php'));
  assert.ok(enKeys.size >= 83, `Expected >=83 English locale keys, got ${enKeys.size}`);

  for (const lang of langs) {
    const file = path.join(ROOT, `locales/${lang}.php`);
    assert.ok(fs.existsSync(file), `Missing locale file locales/${lang}.php`);
    const keys = parsePhpLocaleKeys(file);
    for (const k of enKeys) {
      assert.ok(keys.has(k), `Locale ${lang}.php is missing key '${k}'`);
    }
  }
});

test('MySQL schema defines all 30 tables including admin_registrations and admin_restrictions without chat_backups', () => {
  const schemaSrc = fs.readFileSync(path.join(ROOT, 'database/schema.sql'), 'utf8');
  const tables = new Set<string>();
  const tableRe = /CREATE TABLE IF NOT EXISTS `([a-z0-9_]+)`/g;
  let m: RegExpExecArray | null;
  while ((m = tableRe.exec(schemaSrc)) !== null) {
    tables.add(m[1]);
  }

  const requiredTables = [
    'chats', 'chat_settings', 'chat_locks', 'chat_allowlist', 'force_channels',
    'users', 'chat_members', 'admin_connections', 'admin_registrations', 'admin_restrictions',
    'warnings', 'moderation_actions', 'global_bans', 'filters', 'blacklists', 'notes',
    'welcomes', 'captcha_challenges', 'federations', 'fed_chats', 'fed_admins', 'fed_bans',
    'channel_guards', 'channel_media_hashes', 'flood_counters', 'raid_events',
    'scheduled_messages', 'tickets', 'audit_logs', 'bot_state',
  ];

  for (const t of requiredTables) {
    assert.ok(tables.has(t), `database/schema.sql missing table '${t}'`);
  }
  assert.equal(tables.has('chat_backups'), false, 'database/schema.sql must not contain chat_backups');
});

test('.env, webhook.php, and migrate.php configure automatic webhook & DB setup safely', () => {
  const envExample = fs.readFileSync(path.join(ROOT, '.env.example'), 'utf8');
  const envFile = fs.readFileSync(path.join(ROOT, '.env'), 'utf8');
  const webhookSrc = fs.readFileSync(path.join(ROOT, 'webhook.php'), 'utf8');
  const migrateSrc = fs.readFileSync(path.join(ROOT, 'migrate.php'), 'utf8');

  const requiredVars = [
    'BOT_TOKEN', 'BOT_USERNAME', 'BOT_OWNER_ID', 'WEBHOOK_URL', 'WEBHOOK_SECRET',
    'AUTO_SETUP_WEBHOOK', 'REQUIRE_ADMIN_REGISTRATION',
    'DEFAULT_LANG', 'SUPPORTED_LANGS', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD',
  ];

  for (const v of requiredVars) {
    assert.ok(envExample.includes(`${v}=`), `.env.example missing ${v}`);
    assert.ok(envFile.includes(`${v}=`), `.env missing ${v}`);
  }
  assert.ok(!envExample.includes('VITE_'), '.env.example must not leak private keys via VITE_');

  const cliSrc = fs.readFileSync(path.join(ROOT, 'cli.php'), 'utf8');
  assert.ok(webhookSrc.includes('setWebhook('), 'webhook.php must automatically call setWebhook');
  assert.ok(webhookSrc.includes('BotCommands::syncAll('), 'webhook.php must automatically sync commands on webhook setup');
  assert.ok(webhookSrc.includes('getMyCommands('), 'webhook.php must verify commands are registered even if webhook already exists');
  assert.ok(cliSrc.includes('BotCommands::syncAll('), 'cli.php set-webhook must automatically sync commands');
  assert.ok(webhookSrc.includes('HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'), 'webhook.php must verify secret token');
  assert.ok(migrateSrc.includes('Migrator::migrate('), 'migrate.php must invoke Migrator::migrate');
});

test('Callback routes in AdminPanelHandler are handled by CallbackHandler and <= 64 bytes', () => {
  const cbSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/CallbackHandler.php'), 'utf8');
  const panelSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/AdminPanelHandler.php'), 'utf8');

  const admEmitted = new Set<string>();
  const re = /callback_data'\s*=>\s*"?adm:([a-z_]+)/g;
  let m: RegExpExecArray | null;
  while ((m = re.exec(panelSrc)) !== null) {
    admEmitted.add(m[1]);
  }

  for (const action of admEmitted) {
    assert.ok(
      cbSrc.includes(`case '${action}':`) || cbSrc.includes(`$action === '${action}'`),
      `AdminPanelHandler emits adm:${action}, which is not handled in CallbackHandler`
    );
  }

  const sampleChatId = '-10012345678901';
  const worstCases = [
    `adm:mtog:${sampleChatId}:309`,
    `adm:tog:${sampleChatId}:14:9:19`,
    `adm:catall:${sampleChatId}:14:1:9`,
    `adm:arex:${sampleChatId}:9999999999:604800`,
    `adm:uact:${sampleChatId}:unmute:9999999999`,
    `adm:chntog:${sampleChatId}:anti_unauthorized_edit`,
    `cap:ans:${sampleChatId}:9999999999:pass`,
  ];
  for (const data of worstCases) {
    assert.ok(Buffer.byteLength(data, 'utf8') <= 64, `callback_data exceeds 64 bytes: ${data}`);
  }
});

test('Security policy: zero backup features, zero file uploads, and zero hosting domain disclosure', () => {
  assert.equal(fs.existsSync(path.join(ROOT, 'bot/Services/BackupService.php')), false, 'BackupService.php must not exist');

  const phpFiles = [
    ...collectFiles(path.join(ROOT, 'bot'), '.php'),
    ...collectFiles(path.join(ROOT, 'locales'), '.php'),
    path.join(ROOT, 'webhook.php'),
    path.join(ROOT, 'migrate.php'),
    path.join(ROOT, 'cli.php'),
    path.join(ROOT, 'poll.php'),
  ];

  for (const file of phpFiles) {
    const src = fs.readFileSync(file, 'utf8');
    const rel = path.relative(ROOT, file);
    assert.equal(src.includes('$_FILES'), false, `${rel} must not handle $_FILES uploads`);
    assert.equal(src.includes('move_uploaded_file'), false, `${rel} must not move uploaded files`);
    assert.equal(src.includes('BackupService'), false, `${rel} must not reference BackupService`);
    assert.equal(src.includes('btn_backup_export'), false, `${rel} must not contain btn_backup_export`);
    assert.equal(src.includes('backup_created'), false, `${rel} must not contain backup_created`);
    assert.equal(src.includes('adm:backup:'), false, `${rel} must not emit adm:backup callback`);
  }

  const webhookSrc = fs.readFileSync(path.join(ROOT, 'webhook.php'), 'utf8');
  assert.equal(webhookSrc.includes("'webhook_url'"), false, 'webhook.php must never disclose webhook_url in responses');

  const cmdSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/CommandHandler.php'), 'utf8');
  assert.equal(cmdSrc.includes("case 'export':"), false, 'CommandHandler must not implement /export');
  assert.equal(cmdSrc.includes("case 'import':"), false, 'CommandHandler must not implement /import');
});

test('BotCommands defines valid Telegram commands (/start, /admin, etc.) for default and admin scopes', () => {
  const botCmdsSrc = fs.readFileSync(path.join(ROOT, 'bot/Config/BotCommands.php'), 'utf8');
  const cmdRe = /\['command'\s*=>\s*'([a-z0-9_]+)',\s*'description'\s*=>\s*'([^']+)'\]/g;
  const cmds: Array<{ command: string; description: string }> = [];
  let m: RegExpExecArray | null;
  while ((m = cmdRe.exec(botCmdsSrc)) !== null) {
    cmds.push({ command: m[1], description: m[2] });
  }

  assert.ok(cmds.length >= 20, `Expected >= 20 command entries across scopes, got ${cmds.length}`);
  const names = new Set(cmds.map((c) => c.command));
  for (const required of ['start', 'admin', 'help', 'lang', 'regadmin', 'assignadmin', 'adminmute', 'block', 'unblock', 'locks', 'captcha', 'forcejoin']) {
    assert.ok(names.has(required), `BotCommands missing required command /${required}`);
  }
  for (const c of cmds) {
    assert.match(c.command, /^[a-z0-9_]{1,32}$/, `Invalid Telegram command name: ${c.command}`);
    assert.ok(c.description.length >= 3 && c.description.length <= 256, `Invalid description length for /${c.command}`);
    assert.notEqual(c.command, 'export');
    assert.notEqual(c.command, 'import');
  }
  assert.ok(botCmdsSrc.includes('all_chat_administrators'), 'BotCommands must register admin command scope too');
});
