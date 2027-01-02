# Minecraft VPS Manager

A web app that lets friends boot a Minecraft server on a cloud VPS on demand. A watchdog
pings the server every minute and, after 15 minutes with no players, stops it and deletes
the VPS so it only costs money while people play. Shay ran it in 2022 on Linode; it's being
revived (Nov 2026) on **Hetzner Cloud** and **Laravel 13**, hosted on **Forge**.

Repo: `ShayPunter/minecraft-vps-manager` (public, Shay's personal account: don't transfer).
GroundStation tag: `minecraft vps manager`. Tracker card #5286. See the control repo's
`CLAUDE.md` for the board, feature workflow and Laravel/Forge notes, which all apply here.

## Stack

Laravel 13 Vue starter kit (#5280): Inertia 3, Vue 3, TypeScript, Fortify (login, password
reset, 2FA, password confirmation; **no registration, no email verification**), Wayfinder,
Vite+ (`vp`), Tailwind 4, shadcn-vue components in `resources/js/components/ui`. Tests are
PHPUnit 13 (the kit's choice, not Pest; 13 since #5432). PHPUnit 13 needs **PHP 8.4**: with
the dev packages installed, any `php artisan` on 8.3 (even `npm run build`'s
`wayfinder:generate`) dies on a parse error in `vendor/phpunit`. The app itself still runs
on 8.3 (`composer check-platform-reqs --no-dev` passes; Forge installs `--no-dev`). On this
PC put the 8.4 folder first on `PATH` (`~/.pvm/versions/php-8.4.27-Win32-vs17-x64`) and use
its `composer/composer.phar`. TypeScript stays on 6.x (Dependabot ignores >=7: vue-tsc
can't run on TS 7's native compiler). The 2022/2023 Laravel 10 / Jetstream / Linode code
was replaced wholesale; it's in git history before #5280 if anyone needs to look.

Versions (#7183): new releases wait 7 days (`composer.json` `policy.cooldown`, `.npmrc` `min-release-age`, Dependabot's
`cooldown`); installing from a lock file isn't affected. Only a named security fix may skip it, for that one package. Actions
in `ci.yml` are pinned to a commit, images (also in `tests/ftps/server.sh`) to a digest. `vite-plus`, the `vite` alias and
`overrides.vite` move together by hand (`npm view vite-plus@<v> dependencies.vite`); `npm audit` and Dependabot don't report
vite-plus, so read its [advisories](https://github.com/voidzero-dev/vite-plus/security/advisories) with the weekly updates.
`WorkflowsTest` checks all of this.

## Commands

- Install: `composer install`, `npm ci`.
- Dev: `composer run dev` (artisan serve + Vite).
- First admin: `php artisan app:create-admin` (prompts; `--name --email --password` for
  scripts). An existing email (any case; emails are trimmed and lowercased) is promoted to
  admin instead. Forge's Commands panel has no terminal, so prompts can't run there: the
  command then needs `--email` (and `--name` for a new account), and generates and prints a
  password when `--password` is left out (#5299). An account whose address was never confirmed is only promoted after a yes,
  or with `--yes` (#7179). Every failure ends "Nothing was changed."
  with exit 1. `php artisan app:users` lists id, email and role to check the result.
- "Where did my world go?": `php artisan app:world-history [slug]` (reads only; no addresses, logins or error
  text, but server names and run times, private servers' too, so give a slug before pasting it somewhere) lists
  every run and save per server, and the zips in storage no server knows (a deleted server's). Files people named
  themselves show as folder and size; `--names` prints them (#7199). `tinker --execute` prints nothing in Forge's Commands panel, so checks on production need a command.
- Checks, same as CI (`.github/workflows/ci.yml`, one job named **Tests**, the required
  check on `main`): `vendor/bin/pint --test`, `vendor/bin/phpstan analyse --memory-limit=1G`
  (the default 128M crashes a worker), `npm run build` (generates Wayfinder routes in
  `resources/js/routes` and `resources/js/actions`, gitignored), `npm run check`,
  `npm run types:check`, `php artisan test`, `npm run test:e2e`.
- Feature tests render the Vite manifest: build before `php artisan test`.
- `laravel/pao` shortens PHPUnit/PHPStan output for agents; `PAO_DISABLE=1` for the full report.

## E2E

Playwright (`playwright.config.ts`, specs in `tests/e2e`). The web server is
`tests/e2e/serve.mjs`: it resets a throwaway SQLite file (`%TEMP%/mvm-e2e/e2e.sqlite`,
override with `E2E_DB`), runs `migrate:fresh --seed --seeder=E2ESeeder` and starts
`php artisan serve` on `E2E_PORT` (default 8795). Seeded accounts: `admin@example.com` and
`player@example.com`, password `password`. Add new seed records at the end of the seeder.
`tests/e2e/fixtures.ts` fails any test that logs a console error, so check 404s with
`page.request`, not `page.goto`.

**On this PC** `php` is a pvm `.bat` shim, which Node can't spawn: serve.mjs exits 1 with no
output. Run with the real binary:
`PHP_BINARY="C:/Users/shayp/.pvm/versions/php-8.4.27-Win32-vs17-x64/php.exe" npx playwright test`.
`two-factor.spec` (#5432) signs in through the 2FA challenge (users seeded with
`E2ESeeder::TOTP_SECRET`, codes made in the spec); its "paste" is `keyboard.insertText`, since
a real paste would use the machine's clipboard.

`tests/e2e/shell.ts` has `openWithServers()` (a page with server cards that aren't in the database,
so other specs' lists stay empty) and `axe()` (`@axe-core/playwright`); `contrast.spec` measures text,
outlines and focus rings in light and dark (#6737; the colour rules are in `resources/css/app.css`).

## Code map

- `App\Enums\Role` (`admin` / `player`), stored in `users.role`. Never mass assigned: only the
  admin pages and `app:create-admin` set it (`$user->role = …`).
- Admin pages: `routes/web.php` `admin.*` group, `auth` + `EnsureUserIsAdmin` (404 for
  non-admins, so players can't tell the pages exist), `Admin\UserController`, `UserPolicy`
  (admins can't delete themselves; `UpdateUserRequest` stops them demoting themselves).
  Vue pages in `resources/js/pages/admin/users`, shared fields in
  `components/admin/UserFields.vue` (native select with `:selected` on the options).
- New email addresses (#7179, `EmailChange`): Settings → Profile keeps the old address until the link sent to the new one is
  opened (24 hours, in a browser logged in to that account; the table only has the token's SHA-256). The old address gets a
  notice. A new password, or an address an admin sets, stops the change (`User::booted()`).
- Password links (#6768, `PasswordLink`): admins never type a password. "New user" makes the account with a random one
  (`users.awaiting_password`, badge "No password yet") and flashes a one-time link (`Inertia::flash('passwordLink')`, shown
  once on the edit page; the table only has its SHA-256). `GET/POST /password-link/{token}` (`PasswordLinkController`): 7 days,
  one per account, a GET uses nothing up, the POST logs in, except with 2FA on (then the login page). Any password change
  ends the link (`User::booted()`). Limiter `password-link` answers next to the field.
- Shared props: `auth.user` (without relations) and `auth.isAdmin` (sidebar "Users" link).
- Accessibility (#6758, #6767): `InputError` ties itself to the first control in its group (`lib/fieldErrors.ts`:
  `aria-invalid`, `aria-describedby`, `role="alert"`), so put it next to its field. `app.ts` focuses the first wrong
  field after any refused form. `Button` takes the focus back after it was disabled for sending; `useActionFocus`
  hands it from Start to Stop on a card (`data-server-action`). `ServerAnnouncer` says "X is online." once per list.
  `Heading` is the page's `h1`; `variant="small"` an `h2`. `accessibility.spec` runs axe over the pages.
- Error page (#6745): `resources/views/errors/page.blade.php` for every status, plain Blade with its own CSS, so it
  works without the database, a session or a build. It never prints the exception's message, and every 404 is the
  same page (`ErrorPageTest`). A new status needs its own `errors/<status>.blade.php`: Laravel's own view wins otherwise.
- Link previews (#6747): `resources/views/link-preview.blade.php`, the same general text and `public/link-preview.png`
  on every page. A share link's preview must never name the server.
- `/version` (`App\Support\DeployedVersion`, copied from MDG): outside the web middleware,
  no cookies.
- Servers (#5282): `Server` (definition, route key = slug, `SLUG_PATTERN`) and `ServerRun`
  (one VPS lifetime). `server_runs.active_server_id` equals `server_id` while a run is
  active and is unique, so the database itself refuses two active runs for one server.
  Every status change goes through `App\Servers\ServerLauncher` (provisioning → booting →
  starting → online; stopping → stopped; failed): `start()` takes a cache lock, checks the
  cap (`config('minecraft.max_running')`, `MVM_MAX_RUNNING`, default 2) and queues
  `ProvisionServerRun` (one try: a retry could make a second VPS). `advanceActive()` runs in
  the queued `AdvanceActiveRuns` job (unique, one try), which home/dashboard/share page views
  queue through `advanceSoon()` when a booting/starting run is due (`MVM_CHECK_INTERVAL`,
  10 s; E2E sets 0), and every minute in `servers:watch` (`force`). Page requests never call
  Hetzner, Cloudflare, the probe or SSH themselves (#5752); the next poll shows the result.
  Each run is checked under a `mvm:advance:<run>` cache lock, re-read, and (without `force`)
  claimed by an UPDATE of `checked_at` that only matches while it's due, so two workers make
  one set of provider calls (`AdvanceOffRequestTest`). Tests and E2E use the sync queue, so
  there a page view still advances inline. "Online" = Minecraft's port takes a TCP
  connection (`MinecraftProbe`; `FakeMinecraftProbe` in testing/e2e, `refuse()` in tests).
  In E2E the fake VPS boots on its first check (`FakeCloudProvider` `autoBoot`).
- `App\Servers\CloudInit`: user data as `#cloud-config` + JSON (valid YAML), files base64,
  commands as argv lists. The admin's start command is the only thing a shell sees (one
  line, in `/usr/local/bin/mvm-start` on the VPS); the unit is `minecraft-<slug>.service`.
  Don't use `escapeshellarg()` there: on Windows it double-quotes, and the script runs on Linux.
- Start is `POST /servers/{slug}/start` (`throttle:server-start`, 5/min per user or IP).
  Public servers can be started by guests (#5276); private ones 404 for guests.
  Guest starts (no user: the public card or a share link) are limited in
  `App\Servers\GuestStarts` (#5526), checked inside `start()`'s lock after the cap:
  `minecraft.guest_starts_per_day` per server per UTC day (runs with `started_by` null,
  failed ones included; 0 = sign-in only) and `guest_free_slots` of `max_running` left free.
  `GuestStarts::props()` feeds the admin form's `data-test="guest-starts"` line.
- Visibility (#5462, `App\Enums\Visibility`, `servers.visibility`, replaced `is_public`):
  public (home page, guests start it), private (every signed-in dashboard), link (only
  admins' dashboard and Admin, plus its share page). A link-only server always has a share
  token (`Server::booted()` saving hook: made when it becomes link only, wiped when it stops
  being one, so switching away kills the link); 40 chars, `share_token` encrypted (Admin
  shows the link again) + `share_token_hash` (SHA-256, unique, the lookup), both `$hidden`.
  After an APP_KEY change the link still works (the hash), but Admin can't show it:
  `share_link_unreadable`, and "New link" makes a readable one (#6587).
  `SharedServerController`: `GET /s/{token}` (Inertia page `Shared`, one `ServerCard` with
  `share-token`, `Referrer-Policy: no-referrer` + `X-Robots-Tag: noindex`) and
  `POST /s/{token}/start` (`throttle:server-start`, same `ServerStartController::launch()`).
  Unknown/old token or a non-link server = 404. The slug start route 404s link-only servers
  for everyone but admins. Guests with the link can't stop; a signed-in player who started
  it can (the usual starter rule). Admin → Servers → Edit: copy + "New link"
  (`POST /admin/servers/{slug}/share-link`).
- Watchdog (#5283, `App\Servers\Watchdog`): `servers:watch` every minute (advance starting
  runs; give up on runs not online `Server::bootTimeoutMinutes()` after Start (the server's own
  `boot_timeout_minutes`, 10–180, form field "Give up on a start after", `data-test="boot-timeout"`;
  else `MVM_BOOT_TIMEOUT_MINUTES` 20, or 60 for a pack's first install, plus `world_minutes_per_gb`
  (2) per started GB of the current archive, capped at 180; Shay, Nov 29; but a run still
  provisioning or booting gets only `vps_timeout_minutes`, 10, so a start whose VPS never
  comes fails then, and `ProvisionServerRun::failed()` fails it at once on a crash), VPS deleted,
  `failed`; ping online runs and stop one after the server's `idle_minutes` (default 15)
  with nobody on, counted from `online_at` or the last ping with players, so boot time never
  counts; `ServerRun::idleStopsAt()`, which `ServerPresenter` also sends as `stops_at` +
  `stops_in_seconds` so the pages count down to the same minute with `useCountdown`, #5378).
  Firewall (#7212, `App\Servers\Firewall`): prepare.sh switches ufw on right before the start:
  25565/tcp and `servers.extra_ports` for everyone, 22 only for the address in `$SSH_CONNECTION`.
  A `systemd-run` timer (`mvm-firewall-undo`, 180 s) switches it off again unless the app logs in
  (`Firewall::CONFIRM`) and ends it; `prepared_at` is only set after that login. `ufw` comes before
  `closedPortScript()`, whose DROP must stay on top.
  Maximum uptime (#7837): `servers.max_uptime_hours` (1–720, null = no limit), read live.
  `stopAtMaxUptime()` stops an online run that many hours after `online_at`, whoever is on
  (`stop_reason` `max_uptime`, the normal saving stop), with one alert an hour before
  (`max_uptime_alerted_hours`); the cards show the time (`max_uptime_ends_at`).
  Start estimates (#5379, `App\Servers\BootEstimate`): median Start → Online of the
  server's last 5 runs that came online, installs (installable software, run without a
  world archive) and ordinary starts counted apart, else no estimate. Never other servers'
  starts (Shay, Nov 29: a fallback to the newest 20 across all servers made every server
  without history show, and change with, the others' times).
  The presenter sends `typical_boot_seconds` (stopped or starting) and
  `boot_elapsed_seconds` (starting); `BootEstimateNote` shows them (#6743).
  `servers:sweep` every 10 minutes (stuck `stopping` → `stop_failed`; retry
  `stop_failed`; delete managed VPSes no active run knows, matching the run id at the end of
  the VPS name so a run still provisioning isn't hit; one alert per run older than
  `MVM_MAX_RUN_HOURS` (8)). Players come from Minecraft's server-list ping
  (`TcpMinecraftProbe::playersOnline`, checked against a real vanilla server in Docker);
  no answer counts as idle. Every step and every run has its own try (#7215): an unexpected
  error is logged, the rest goes on, and the command exits 1. `SchedulerAlerts`: that exit alerts
  once an hour per command, and the sweep alerts when `servers:watch` hasn't finished for 10
  minutes or the queue worker ran no heartbeat job for 30 (not while it's on another job).
  `withoutOverlapping(10)` / `(30)`, so a pass that died can't block the next for a day. When the
  whole scheduler stops, nothing in the app can say so: `OutsideCheck` (#9347) calls `MVM_OUTSIDE_CHECK_URL`
  after every watch pass, also a failed one, and that service warns when the calls stop. Its address is a
  secret: messages and logs only name the host.
- Stopping: `ServerLauncher::requestStop()` sets `stopping` (atomic update, so two clicks
  or the watchdog can't double up) and queues `StopServerRun` (1 try, 11400 s timeout; the
  database queue's `retry_after` defaults to 14700 for it). `stop()`: a run that was ever
  online first gets `CloudInit::stopCommand()` over SSH as root (`systemctl stop` = SIGTERM,
  Minecraft's shutdown hook saves the worlds; the unit has `SuccessExitStatus=0 143` and
  `TimeoutStopSec=300`, and the command fails unless systemd's `Result` is `success`), then
  the VPS is deleted. When the save fails (`couldntSave()`, #6539/#6540): a run that **never came
  online** (`ServerRun::cameUp()`) loses its VPS anyway and ends `failed` with one alert (Shay,
  Dec 24: "always unprovision a VPS never keep it if a world fails to start up"); a run whose VPS
  no longer exists at Hetzner ends `stopped` with reason `vps_gone` and an alert. Any other
  failure → `stop_failed`: the VPS is **kept**, still counts towards
  the cap, one alert (`Alerter`: `MVM_ALERT_MAIL` or every admin, plus
  `MVM_ALERT_DISCORD_WEBHOOK`). Admin → Servers then offers Retry stop and "Delete without
  saving" (`force=1`, only for `stop_failed`). World upload (#5288) goes between the SSH
  stop and the delete (WorldSync below). `provision()` deletes a VPS that arrives after its run ended.
- `app:doctor` (#5285): APP_URL https, Hetzner token (one read-only `locations()` call),
  the app can make an ed25519 pair (nothing to set up since #5324), queue worker (queues
  `QueueHeartbeat` and waits `--wait` s, 15 by default), scheduler (`servers:watch` beat in
  the last 3 minutes), an admin exists, world storage (the real connection test, #5288),
  where alerts go. `App\Support\Heartbeat` keeps the
  beats in the cache as ISO strings; `servers:sweep` also queues a `QueueHeartbeat`. FAIL =
  exit 1, WARN doesn't fail. Never prints a secret (tested). The Forge setup steps are in the README.
- Security log (#7207, `App\Support\SecurityLog`): logins, wrong tries, password, 2FA and address changes, and what admins do with
  accounts and servers, in `storage/logs/security-<day>.log` for 14 days (it has IP addresses). Only ids: never a name, an email
  address, a link, a file path or anything typed. Many wrong tries (10 an hour for an account, 50 on the site) and every new
  admin send an alert. A new admin action gets a line here. `SecurityLogTest`.
- Security headers (#5533, `App\Http\Middleware\SecurityHeaders`, appended globally): HSTS
  one year (no includeSubDomains/preload), CSP `base-uri 'self'; object-src 'none';
  frame-ancestors 'none'`, nosniff, Permissions-Policy, and Referrer-Policy strict-origin-when-cross-origin
  unless the response set its own (the share page keeps no-referrer). No X-Frame-Options:
  nginx sends SAMEORIGIN and frame-ancestors wins. `SecurityHeadersTest`.
  HTML pages carry the full policy (#7185), except with the Vite dev server running. Scripts need the response's
  nonce (`Vite::cspNonce()`), so a new inline script needs `nonce="..."`. A page that sends to another origin names it in
  the request attribute `SecurityHeaders::CONNECT_TO`; the policy belongs to the document, so such a page has to open as a
  whole page (`Inertia::location`, see `ServerController::edit` and the S3 bucket). Every E2E test fails on a break.
  `world-s3-upload.spec.ts` uploads to a real S3 test server on another origin; it only runs with `MVM_S3_TEST_ENDPOINT` set (CI).
- Logging out (#7184): `config/inertia.php` encrypts the browser's history, and logging out, deleting the account and opening a
  password link call `Inertia::clearHistory()`, so Back shows nothing. New form fields that hold a secret go in
  `dontFlash` in `bootstrap/app.php`. `LeftBehindTest`.
- Cloudflare (#5703): the site answers through Cloudflare, so `bootstrap/app.php` trusts
  X-Forwarded-For/-Proto from Cloudflare's published ranges only (`config/trustedproxy.php`,
  copied from MCPacks; `TRUSTED_PROXIES` replaces the list). `$request->ip()` is then the
  visitor, or the VPS for the log shipper, for every per-IP limit and `started_from_ip`.
  Any other address keeps REMOTE_ADDR (`TrustedProxyTest`). Update the ranges from
  https://www.cloudflare.com/ips if Cloudflare adds one. The address is the one in CF-Connecting-IP (#8379,
  `VisitorAddressFromCloudflare`, before TrustProxies). A limit per address uses `App\Http\ClientIp`, never
  `$request->ip()`: an IPv6 /64 counts as one visitor.
- Run errors (`server_runs.error`: script output, SSH/provider messages, storage user@host,
  IPs) go to admins only (#5527): `ServerPresenter::errorFor()` gives everyone else
  `PUBLIC_ERROR` on the cards and in the start/stop toasts; the label still shows.
- Who can stop: admins (Admin → Servers, or the dashboard), and the signed-in user who
  started the run (`POST /servers/{slug}/stop`, 404 for anyone else; `ServerPresenter::mayStop`).
  Guest-started public servers stop by the watchdog or an admin.
- SSH: `RemoteShell` interface, `SshRemoteShell` (phpseclib 3, root), `FakeRemoteShell` in
  testing/e2e (records commands, the key each used and the host key it was pinned to in the
  cache; `failWith()`, `unreachable()`). Host keys are pinned (#5527): `provision()` makes a
  second ed25519 pair per run, cloud-init gets it (`ssh_keys`, `ssh_deletekeys`,
  `ssh_genkeytypes: []`), only `server_runs.ssh_host_key` (`ssh-ed25519 AAAA…`, public) is
  kept, and every `run()`/`putFiles()` offers only that type and refuses ("didn't show the
  SSH host key made for this VPS") before logging in. A prepare that hits it retries like a
  refused connection until the boot timeout. Runs from before #5527 (null) aren't checked.
  Checked for real (Nov 23): `ubuntu:24.04` + cloud-init (NoCloud seed with the app's real
  user data) + sshd ended with only the app's key; SshRemoteShell from `php:8.4-cli` ran and
  wrote files pinned to it and refused a different one. `SshHostKeyIntegrationTest` runs
  against CI's atmoz/sftp service.
  Checked against a real sshd in Docker: exit codes, output, timeout, wrong key, public key
  given as private, and a key from `SshKeyPair::generate()` (#5324).
- SSH keys (#5324): **every run makes its own pair** (`App\Servers\SshKeyPair`, phpseclib,
  no shell) in `ServerLauncher::provision()`. The private half is saved on the run first
  (`server_runs.ssh_private_key`, `encrypted` cast = APP_KEY, `$hidden`), then the public half
  is registered as `mvm-<slug>-<run>` with `managed-by` + `mvm-run-id` labels
  (`provider_ssh_key_id`), then the VPS is created with only that key (`ServerSpec::$sshKeyIds`;
  both providers refuse a spec without one, since Hetzner would email a root password).
  `stop()` passes the run's key to the shell. `ServerLauncher::end()` (stopped/failed, i.e.
  the VPS is gone) deletes the key at the provider and wipes both columns; `stop_failed`
  keeps it for Retry stop. A failed key delete is only logged: the sweep's
  `deleteOrphanKeys()` removes managed keys no active run uses (by id or `mvm-run-id`
  label), never unlabelled ones. A run from before #5324 has no key and falls back to the
  old file at `services.hetzner.legacy_ssh_private_key_path` (not an env var any more).
  `provision()` re-reads the run first, so a late job never writes back a stale status.
- `ServerCatalog` caches the provider's types/locations for an hour as plain arrays
  (`config/cache.php` has `serializable_classes => false`, so objects can't be cached).
  Default for new servers: cheapest non-deprecated type with ≥ 8 GB in the first German location.
  Hetzner marks retired types **per location** (`server_types[].locations[].deprecation`;
  the type-wide `deprecated` was removed on 2 Nov 2026, and reading it showed CPX11/CPX21 as
  current, #5321). `ServerType::$grossPrices` holds only locations where the type can still be
  ordered (monthly + hourly gross), `$retiredIn` the deprecated ones, `$category` Hetzner's
  grouping ("Shared vCPU"; falls back to CPU type). The admin form groups by it in
  `<optgroup>`s, cheapest first. The cache key is versioned (`mvm:catalog:v2`): bump it when
  `ServerType`'s fields change, or the cached arrays no longer fit the constructor.
  E2E's `server-types.spec` signs in as `catalog-admin@example.com` (Fortify's login limit).
- Admin → Servers (#6744): `RunningNow` sends the count, the hourly sum and who started each run (admins only, polled).
  `server_runs.server_type` is what the VPS was made with, since the form's type is for the next start.
  `ServerCatalog::hourlyPrice()` never waits for Hetzner: an expired list reloads after the answer, and until then the
  last one's prices are used. The two admin lists are tables from `lg` up and cards below it, one markup (#6739).
- The welcome page has no app layout, so it mounts its own `<Toaster />`.
- Server edit page sections (Shay, Nov 28: "hard to navigate"): a side menu like Settings
  (General, Machine, Software, Address, server.properties, Players, Start files (key
  `files`), File manager (key `manager`), World, plus a Log link), one section shown at a time. The form sections are all the one server form
  (`ServerFields` / `ServerConfigFields` take a `section` prop and `v-show` their groups;
  the create page passes none and shows everything), so Save keeps every field. The open
  section is in the URL hash and `sessionStorage` (`mvm:server-section:<slug>`), so a save
  or upload comes back to it; a failed save opens the first section with an error
  (`fieldSections` in Edit.vue: add new fields there) and dots it in the menu. Both server forms are
  `novalidate` (a browser can't show its message in a hidden section, #6732): `lib/formErrors.ts` focuses
  the first field with an error, found by its `name`. When a saved
  change counts (#6750): `SavedSettings` words the save message, `applies` in Edit.vue's `sections` says it per
  section; a new setting goes in both. Uploads are
  one button: it opens the file picker and picking a file starts the upload. E2E:
  `openSection(page, key)` and `uploadZip(page, file, scope?)` in `fixtures.ts` (a hidden
  field can't be filled, so open its section first).
- Nothing typed is lost without a question (#6736): `useLeaveGuard({ lost })` names what would be lost, and asks for links,
  Back, Forward and signing out in `LeaveDialog.vue` (one on each page that has something to lose); a reload gets the
  browser's own question. `useUnsavedForm(id, text)` compares what a form would send with what it was. Saves and polls
  aren't asked about, except while an ordinary world upload runs (`onlyRequest`: Inertia stops it for any other request).
  Saving the settings with text open in the file editor sends `stay=1` and comes back to the edit page instead of the list.
- Front-end weight (#5753): the layouts are `defineAsyncComponent`s in `app.ts` (own chunks;
  `/` and `/s/{token}` load none), defined once so Inertia keeps the same layout mounted
  across visits. Server lists poll through `useStatusPoll` (`composables/useStatusPoll.ts`):
  5 s while any server is provisioning/booting/starting/stopping, else 30 s, restarted when
  the statuses change. The run log view keeps the newest `maxLines` (`RunLog::MAX_LINES`).
  Fonts are committed (`resources/fonts/instrument-sans`, latin woff2 + OFL) and loaded with
  `local()`: no font download during `vp build`, so a Bunny timeout can't fail a Forge
  deploy. `performance.spec` drives the polls with `page.clock` (paused, and each poll
  answered before the clock moves on: overlapping polls cancel each other).
- When a request fails (#6733): `useStatusPoll` never lets a failed check reach the page (Inertia would cover it with the
  server's error page); it returns when the list was last right after 3 missed checks, for `StaleNote`, and reloads the list
  when the tab becomes visible. Start and Stop forms spread `serverActionErrors` (`lib/serverActions.ts`): toasts, or the page
  again on a 404/419 (the dashboard then goes to the login page).
- Status on the pages (#6740, #6741): `ServerStatusBadge` + `ServerStatusLine` on the cards and in Admin → Servers. The presenter
  sends `look` (online, moving, attention, off: colour and list order) and, for players and guests, plain words: `Starting` +
  `progress` ("Step 2 of 3: …") and a next step (`nextStep()`) as `error`, with `error_label` null. Admins keep the exact label and
  error. `last_stop` says why and when it stopped, never who. `useStableOrder` keeps the order the page was opened with.
- `start_blocked` (#6742, `App\Servers\StartLimits`): why Start can't work now, the same limits in the same order as
  `ServerLauncher::start()`. A new limit goes in both. One object per page, so a poll costs the same however many servers
  there are. `/s/{token}/login` puts the share page in the session as the intended URL. Error toasts stay until closed
  (`errorToast`).
- Joining (#6735): the presenter's `game` ("Java Edition · Paper 26.2"; a run that updates shows its new version) and
  `HowToJoin.vue`'s steps. `whitelist` comes from `App\Servers\Whitelists` (own setting, else the saved world's
  server.properties, cached per archive) and is null for guests on the home page.
- Waiting (#6743): `BootEstimateNote` ("About 3 min left", "Taking longer than usual (18 min so far)", a modpack's first start),
  `useStartedTitle` (the tab's title follows the server this tab started, `sessionStorage`), `ReadyNotice` /
  `useReadyNotice` (#6766: a browser notification and a sound from the open page; hidden on phones, where pages can't).
- Large text (#6764): cards must fit 390 px with 200% text, so nothing in `ServerCard` may be `nowrap` (`status.spec`).
- Stop is `StopServerButton` everywhere (#6734). It asks first when `players_online` isn't 0 on an online server, so also right
  after it came online (no ping yet): E2E uses `pressStop(scope, name)` from `fixtures.ts`.
- Limits (#6751, `App\Http\TooManyTries`): every throttled route has its own named limiter. Laravel counts all unnamed
  ones (`throttle:10,1`) of a user in one counter; a test refuses them. Over the limit: a toast on Inertia visits, a 200 with
  `error` on the fetch() routes, else the plain 429.
- Account limits (#7182): addresses are counted with `ClientIp::key()` (an IPv6 /64 is one visitor). `login` has a second limit,
  30 wrong tries an hour per account from everywhere (only refused tries count, so E2E sign-ins don't use it up). Fortify has
  no limiter setting for its reset routes: `ThrottleAccountForms` (web group, after `RefuseListInput`) applies
  `TooManyTries::RESET_LINK` / `RESET`. Every Settings form that checks the password shares `password-change`. Nothing says
  whether an address has an account: `App\Http\Responses\Neutral*`, and the reset mail goes out after the answer
  (`User::sendPasswordResetNotification()`, `defer()`: `dispatch()->afterResponse()` runs again on every later request of a test).
- Installers (#7193): every loader's installer runs through `run_installer` (`WorldSync::installerFunction()`): as the `minecraft`
  user, from a folder it can't change, then everything of that user is ended and links are removed before root writes again.
  Anything new that runs somebody else's program in prepare.sh goes through it. A pack's own installer jar only names the
  version (`packLoaderScript()`); no readable version = exit 25. `servers.pack_sha256` (optional, also in `updating_pack` and the
  archives' notes) is compared before the zip is opened, exit 24. Checked for real (Dec 28) in `eclipse-temurin:21-jre` with the
  app's own prepare.sh (`systemctl`/`cloud-init` stubbed, empty packs): NeoForge 21.1.250, Forge 1.20.1-47.4.0 and Fabric 1.21.1
  installed and reached "Done"; a hostile stand-in couldn't read /root/.mvm, write outside, or leave a process or link.
  Quilt and a real VPS weren't tried.
- World storage (#5288, `App\WorldStorage`): one SFTP or FTP(S) server, set in Admin →
  World storage (`WorldStorageSetting`, one row; password and private key `encrypted` +
  `$hidden`, never sent to the page: it only gets `has_password`). The env
  (`config/world_storage.php`, `WORLD_STORAGE_*`) is the fallback while no row exists.
  `WorldStorage::settings()` throws `StorageUnavailable` (message safe to show) when nothing
  is set up, SFTP has no pinned host key, or APP_KEY changed (DecryptException). Saving
  always runs `test()` first: SFTP fetches the host key with phpseclib, refuses a different
  one than the saved key for the same host+port unless "Trust the new host key" is ticked,
  then writes/sizes/deletes `.mvm-connection-test/probe` (in a folder, so a missing base
  folder gets made). Flysystem pins it too (`hostFingerprint` = `sha256:<base64>`).
  Host, user and base folder are pattern-checked (`StorageSettings::*_PATTERN`, no `..`),
  because part 2 puts them in a shell script on the VPS. In testing/e2e (or
  `WORLD_STORAGE_FAKE`) the disk is a local folder (`WORLD_STORAGE_FAKE_ROOT`; E2E uses
  `%TEMP%/mvm-e2e/world-storage`, emptied by serve.mjs), the host key is
  `WorldStorage::FAKE_HOST_KEY` and host `unreachable.invalid` fails the test.
  `Archives`: `WorldArchive` rows + files under `<slug>/` (`Ymd-His-<rand>-upload.zip`),
  `servers.current_world_archive_id` = what the next start downloads, only the newest 3
  kept (`prune()`, never the current one or a pinned one). Uploads go through `ZipInspector` (no absolute
  paths, `..`, backslashes, drive letters or symlinks), are refused while a run is active,
  and are size-checked on storage before they count. Downloads stream through the app.
  Deleting a server keeps its archives unless `delete_archives` is ticked (then see Deleted servers' worlds).
  Imports (#6092, for worlds over the ~100 MB Cloudflare cap): the admin copies a zip into
  `<slug>/import/` on storage by hand; the server page's "Look for files" is an
  `Inertia::optional` `imports` prop (partial reload only, so the page never waits on
  storage; `WorldArchiveController::importsFor`), and `POST /admin/servers/{slug}/world/import`
  (`Archives::adoptImport`) records it **where it is** (no copy, `source=import`,
  `sha256` and `files` null; `IMPORT_NAME_PATTERN`, no `..`). The app never reads it (Forge
  may lack the disk): its first start's prepare.sh still checks the size and `check_zip`,
  then prints `world_sha256=` and `mvmfile` lines instead of comparing a hash, and
  `ServerLauncher::prepare()` calls `Archives::markChecked()` on success only. prepare.sh
  deletes world.zip before the copy into the folder (2× disk, not 3×). Checked for real
  (Nov 28) in `ubuntu:24.04` (curl from a `file://` link, stubbed systemctl/cloud-init/java):
  hash matched `shasum`, files reported, a symlink zip refused with exit 27.
  E2E: `world-import.spec` (`import-admin@example.com`) writes into the fake storage folder.
  tar.gz worlds (Shay, Nov 28): every way in (upload, direct S3, import folder, link) takes
  `.zip`, `.tar.gz` or `.tgz` (`App\WorldStorage\ArchiveFormat`: by name, or by the first
  bytes for uploads and links; links read 4 bytes first and hand them on through
  `Links\PrefixedStream`). The stored file keeps its ending (`-upload.tar.gz`, `-link.tar.gz`,
  `ARCHIVE_PATH_PATTERN`) and prepare.sh unpacks by it: `check_tar` (readable, the zip name
  rules, empty refused, `tar -tvzf` lines must start `-` or `d`, so no symlink, hard link,
  device or fifo) then `tar -xzf … --no-same-owner --no-same-permissions`. The first stop saves
  a zip, so a server is on zip from then on. `App\WorldStorage\TarGz` reads uploads without
  unpacking (ustar, GNU `L` long names, pax `path=`, header checksums; only types 0/7/5 pass)
  for the rules and the world's own files. Server-pack URLs and .mrpacks stay zip-only.
  Checked for real (Nov 28): GNU tar in `ubuntu:24.04` made a world (single folder, 190-char
  path, gnu and pax formats) and symlink/hard link/device/fifo/`../` tarballs; `TarGz` and the
  real prepare.sh both passed the two worlds (long name kept, run.sh 755, owner minecraft) and
  refused the five. `TarGzWorldTest` builds its tars by hand; E2E uses `tests/e2e/tar.ts`.
  The ordinary upload form checks the file against `world.browserUploadMaxMb` (min of
  `upload_max_mb` and `browser_upload_max_mb`, 100: Cloudflare's cap) in `<Form :on-before>`
  and says so on `:on-network-error`: Cloudflare cuts a bigger request off mid-upload, which
  Inertia treats as a network error and shows nothing for (Shay: "clicking the upload button
  does nothing"). Both upload buttons say "Choose a .zip file first." with no file. E2E sets
  the limit to 1 MB; `upload-limits.spec` (`upload-admin@example.com`) takes the expected
  ERR_CONNECTION_RESET out of `consoleErrors` after its simulated cut-off.
  Direct S3 uploads (#6093, `App\WorldStorage\DirectUploads`): with S3 storage the server
  page's upload form (`world.direct`) goes browser → bucket. `POST …/world/direct` (fetch,
  so refusals are a 200 with `error`) starts a multipart upload and returns one signed
  UploadPart link per part (`s3_part_mb`, links last `direct_upload_hours`, 12), pending
  state in the cache under a 40-char token. `composables/useDirectUpload.ts` PUTs the parts
  with XHR (3 at a time, 4 tries, progress + speed, cancel → `…/direct/abort`) and reads each
  ETag, then `router.post('…/direct/complete', {token, etags})`: `S3Transfers::completeUpload()`
  with the app's keys, size checked on the bucket, recorded unchecked (`sha256` null, so
  the first start checks it like an import). The bucket needs a CORS rule (PUT from the
  app's origin, `ExposeHeaders: ETag`): `DirectUploads::corsRule()`, shown on Admin → World
  storage. A dropped connection (#6756) costs only the parts on their way: a request without an answer (network, 5xx, 90 s
  without progress) is tried again until 10 minutes pass with nothing moving (3 when nothing ever arrived, the only case that
  mentions CORS). `…/direct/renew` signs new links: after a 403, and every 30 minutes, which also keeps the 2 h session alive
  for `complete`. Asking `complete` twice gives the same archive. In testing/e2e the part links are `PUT /_fake-s3/{token}/{part}`
  (`FakeS3PartController`, signed, outside the web middleware, registered in those envs
  only), parts kept in `.fake-s3-parts/` on the fake disk; E2E sets `MVM_S3_PART_MB=5`.
  Checked for real (Nov 28): headless Chromium on `artisan serve` (localhost) uploaded a
  12 MB zip in 3 cross-origin PUTs to `adobe/s3mock:5.2.3`, the app completed it, and the
  object's SHA-256 matched. `S3IntegrationTest` covers `completeUpload()` against s3mock.
  E2E: `world-direct-upload.spec` (`direct-admin@example.com`, switches back to SFTP).
  Link imports (#6094, `App\WorldStorage\LinkImports`): `POST …/world/link` (throttled
  10/min) queues `ImportWorldFromLink` (`ShouldBeEncrypted`, so the signed link isn't
  readable in `jobs`; 1 try, `link_import_timeout` 4 h; the database queue's `retry_after`
  default is now 14700 to stay above it). The job streams the body straight into storage
  with Flysystem `writeStream` (S3 `part_size` = `s3_part_mb`, so no 48 GB cap from the
  SDK's 5 MB default), through `Links\CountingFilter` (a read stream filter: counts bytes,
  stops past `link_max_gb`, refuses a body that doesn't start `PK\x03\x04`, reports progress
  to the cache every 3 s). Recorded unchecked at `<slug>/…-link.zip`, `source=import`;
  progress per server in the cache (`linkImport` prop: queued/downloading/done/failed, a
  download silent for 10 min counts as failed), the page polls it every 3 s. The link is
  never stored or logged (host only). `Links\PinnedHttpsFetcher` (PHP's https stream
  wrapper, not Guzzle: curl would buffer the whole body to a temp file): resolves the host
  once, every address must be `FILTER_FLAG_GLOBAL_RANGE`, connects to that address with
  `Host` + TLS `peer_name` = the host name, follows ≤5 redirects by hand (each re-checked,
  dot segments removed). `FakeLinkFetcher` in testing/e2e: `https://fake-links.invalid/<name>`
  serves `.fake-links/<name>` from the fake storage folder. `PinnedHttpsFetcherTest` runs
  against `php -S` (test-only `allowPlainLoopback`). Checked for real (Nov 28): GitHub's
  archive link (302 → codeload, chunked) matched curl byte for byte; localhost,
  169.254.169.254 and an expired certificate refused; a 160 MB body streamed into s3mock
  with a 48 MB peak. E2E: `world-link-import.spec` (`link-admin@example.com`).
  `SftpIntegrationTest` runs against CI's `atmoz/sftp` service (`MVM_SFTP_TEST_*`); locally,
  run it in `php:8.4-cli` on a Docker network with `atmoz/sftp:alpine` (no published port).
  `league/flysystem-ftp` needs ext-ftp, which this PC's PHP lacks: `composer` commands here
  need `--ignore-platform-req=ext-ftp` (CI and Forge have it).
- World sync (#5288 part 2, `App\Servers\WorldSync`): two sh scripts the app writes to
  `/root/.mvm` over SFTP (`RemoteShell::putFiles()`, phpseclib; parent folder 0700, files
  created empty with their mode before the contents) and runs as root. **prepare.sh**
  (`PrepareServerRun`, queued once by `advance()` when the VPS is running, guarded by
  `server_runs.prepare_queued_at`): `cloud-init status --wait`, download the current archive,
  check size + SHA-256 against the `WorldArchive` row, `check_zip` (the upload rules, #5527),
  unzip (a zip holding one folder is unpacked from inside it), remove any symlink in the
  folder (`WorldSync::unlinkScript()`, before root writes eula.txt / server.properties /
  user_jvm_args.txt; `applyScript()` also `rm -f`s each file before writing), `systemctl start`. Cloud-init no longer enables or starts the
  unit. Minecraft is probed only once `prepared_at` is set. Can't connect (sshd not up) or
  exit 75 (another script holds the `flock`) → `prepare_queued_at` cleared, tried on the
  next check; any other failure → `abandon()` (VPS deleted, run failed). **save.sh** (in
  `stop()`, after the clean `systemctl stop`, for runs with `prepared_at` or `online_at`):
  refuses while the unit is active, ends whatever the `minecraft` user still runs (exit 36 if that
  fails: VPS kept), then reads, changes and zips the folder **as that user** (`$AS`, #7205; `cd /`
  first, `find` can't start from /root as another user). It removes symbolic links (each named in the output, #5527)
  and zips the folder (`-y`, so zip never follows one),
  uploads `<path>.part`, downloads it again and compares the SHA-256, renames, prints
  `size=… sha256=…` (or `empty=1` for an empty or missing folder: on a run that was online that's a failed
  save, VPS kept; else nothing to save, the stop goes on). The unit and the folder carry the slug, so it can't change
  while a run is active (#6730).
  The app then checks the size on storage with Flysystem and `Archives::record()`s it
  (`source=save`, `server_runs.saved_world_archive_id`, so a retried stop after a failed
  delete doesn't save twice). Any failure → `stop_failed`, VPS kept. SFTP uses OpenSSH's
  `sftp` with a `known_hosts` holding the pinned key (`StrictHostKeyChecking=yes`); a
  password goes through `SSH_ASKPASS` (`SSH_ASKPASS_REQUIRE=force`), and `-o BatchMode=no`
  must come **before** `-b` or sftp's own BatchMode=yes wins. FTP uses curl with a
  `--config` file (`user = "u:p"`, `\` and `"` escaped), `--ssl-reqd` for FTPS (curl checks
  the certificate, PHP's FTP doesn't), `%2F` for an absolute base folder, rename with
  `-Q "-RNFR …" -Q "-RNTO …"`. Secrets are only on the VPS while Minecraft isn't running and
  never in a command line; the trap deletes them. Starts are refused (`StartRefused::noWorldStorage`)
  while `WorldStorage::settings()` throws, and `app:doctor` runs the connection test.
  Timeouts: prepare 1200 s (2400 s for a pack install) + the world's minutes, at least the
  server's own boot timeout, at most 3 h (`Server::prepareTimeoutSeconds()`, also the S3 link's
  life; job 11100), save 2400 s + the last saved world's minutes, at most 3 h
  (`Server::saveTimeoutSeconds()`, also the S3 part links' life; StopServerRun 11400), a stop
  still `stopping` after that + 15 min is stuck (`Server::stuckStopMinutes()`), queue
  `retry_after` 14700.
  `FakeRemoteShell` answers prepare.sh with "prepared" and save.sh by writing a small zip to
  the fake storage at the given path; `failMatching()`, `emptyWorld()`, `forget()`
  (clears what the start recorded). Tests that start servers `use UsesFakeWorldStorage`
  (`tests/Concerns`) and call it in `setUp`.
  Checked for real (Nov 22) from an `ubuntu:24.04` container (openssh-client, zip, unzip,
  curl; systemctl/cloud-init/java stubbed) on a private Docker network: `atmoz/sftp:alpine`
  with a password holding a space, a quote and a backslash, and with a private key;
  `delfer/alpine-ftp-server` (plain FTP, `chpasswd` for an odd password). Save, read-back,
  rename, download, SHA-256 refusal, running-server refusal, wrong host key, single-folder
  zip. `putFiles()` against an alpine sshd (`openssh-sftp-server` needed) from `php:8.4-cli`.
  FTPS in the app goes through `CurlFtpsAdapter` (#7198), never PHP's FTP functions or
  league/flysystem-ftp, which can't check a certificate (plain FTP still uses them). The VPS's curl
  checks it too, so an FTPS server without a valid certificate never worked for starts.
  `FtpsIntegrationTest` needs `tests/ftps/server.sh <dir>` (vsftpd in Docker, its own CA) and
  `MVM_FTPS_TEST_CA=<dir>/ca.pem`; CI runs it. Checked for real (Dec 28) against vsftpd (LIST) and
  ProFTPD, which Hetzner uses (MLSD, TLS session reuse required).
  A saved password or key is only used for the host, port and user it was saved for, and not with
  less encryption (`StorageSettings::sameLogin()`, mirrored in `Edit.vue`). S3 endpoints must be
  https in production; one saved with http keeps working and `WorldStorage::warning()` says so on
  the page.
- S3-compatible world storage (#5347): driver `s3` in the same `WorldStorageSetting` row.
  The access key is `username`, the secret key `password` (so keep/remove/hidden work as for
  SFTP), `root` is the key prefix (may be `''`), and `host`/`port` are derived from the
  endpoint for messages only (`StorageSettings::endpointHostAndPort`; no endpoint = AWS).
  New columns `endpoint`, `region`, `bucket`, `path_style`. The disk is
  league/flysystem-aws-s3-v3; `StorageSettings::s3ClientConfig()` sets
  `request_checksum_calculation`/`response_checksum_validation` to `when_required` (the SDK's
  default CRC checksums break several S3-compatibles and pre-signed part uploads).
  **The VPS never gets S3 keys.** `App\WorldStorage\S3Transfers`: `downloadUrl()` (pre-signed
  GET, prepare_timeout + 600 s) for prepare.sh, `startUpload()` (the app calls
  CreateMultipartUpload, then pre-signs UploadPart 1..n, CompleteMultipartUpload and a
  read-back GET; n = s3_max_world_gb / s3_part_mb) for save.sh, `abort()` (abort + delete) on
  every save that doesn't count, empty worlds included. Links go to the VPS as curl config
  lines (`url = "…"`, `WorldSync::curlUrl` refuses quotes, spaces, backslashes) in
  `get.conf`, `parts` (one line per part), `complete.conf`; never in a command line. The S3
  save.sh cuts the zip with `dd` one part at a time (no second copy on disk), reads each
  ETag from `curl -D`, POSTs the XML, checks the body for `CompleteMultipartUploadResult`
  (S3 can answer 200 with an error), then downloads and compares the SHA-256. No `.part` +
  rename: an unfinished multipart upload is invisible. Exits: 32 world bigger than the links,
  33 no ETag, 34 completion refused, 31 read-back differs. In testing/e2e the links point at
  `fake-s3.invalid` and `fakeLog()` records started/aborted uploads; the fake secret
  `wrong-password` fails the connection test like SignatureDoesNotMatch.
  `S3IntegrationTest` runs against CI's `adobe/s3mock:5.2.3` service (`MVM_S3_TEST_ENDPOINT`).
  Checked for real (Nov 22) on a private Docker network: s3mock, `php:8.4-cli` (+ ext-zip via
  `docker-php-ext-install`, the tree piped in, `MVM_S3_SCRIPT_DIR` writes the VPS files with
  real links into a shared volume) and `ubuntu:24.04` running prepare.sh/save.sh (stubbed
  systemctl/cloud-init/java): wrong hash refused, single-folder zip unpacked, a 12 MB world in
  three 5 MB parts, too-big refused, running world refused, then `MVM_S3_SCRIPT_CHECK`
  checked size + hash on the mock. s3mock doesn't check signatures, so a wrong key and link
  expiry weren't tested for real; nor was a real provider.
  E2E: "Bucket" also matches the "Path-style URLs (bucket in the path)" label: use `exact: true`.
- Run logs (#5367, `App\Servers\RunLog`, `server_run_logs`): every run keeps what its VPS
  printed, after the VPS is gone. Sources: `prepare` (prepare.sh's output, added by the app
  after each attempt), `setup` (cloud-init-output.log, sent once) and `minecraft` (the unit's
  journal) from the **log shipper**, and `fallback` (the app's own SSH pull before deleting a
  VPS that never came online). The shipper: `RunLog::shipperFiles()` puts `ship.sh`,
  `curl.conf` (URL + bearer token, 0600) and the unit in `/root/.mvm-log` (putFiles chmods
  every parent folder to 0700, so the unit can't be written into /etc/systemd/system: prepare.sh
  `install`s it from there, right after the cloud-init wait). ship.sh reads
  `journalctl -u <unit> --show-cursor --after-cursor … -n $BATCH` (with a cursor `-n` reads
  forward: the oldest; without one `-n +$BATCH`), `RunLog::SHIP_BATCH_ENTRIES` (250) entries,
  each `cut -b` to `MAX_LINE_LENGTH`, so a POST always fits 512 KB, every 2 s or back to back
  while a batch comes back full. The cursor is saved after a 2xx, so nothing is lost or sent
  twice across restarts, and after a 413 too (skipped, never retried: Shay, Nov 29, ATM10 To
  the Sky's boot made 659 KB batches of 2000 lines, each got a 413, the old shipper retried the
  same batch for ever and no Minecraft line arrived again). The Minecraft unit has
  `LogRateLimitIntervalSec=0` (journald drops past 10,000 lines in 30 s by default). Checked
  for real (Nov 29) in `ubuntu:24.04` + systemd 255 with a 30,000-line burst and a receiver
  enforcing 512 KB / 120 a minute: old 0 lines, new all 30,000 in order in 62 s. It exits on
  410/403/404, i.e. only when it next has lines to send after the run ended (runs end once the
  VPS is deleted anyway). Intake: `POST /runs/{run}/log` (`RunLogIntakeController`, outside
  the web middleware like /version: no session, no CSRF, no cookie; `throttle:run-log` 120/min per
  run **and IP** plus 300/min per IP (#5527: it counts before the token check, so a run-only
  key let anyone 429 the real shipper); 404 for an unknown run or a wrong token alike, 410 once ended, 413 over 512 KB). A fresh
  token per prepare attempt, only its SHA-256 on the run (`log_token_hash`, `$hidden`). Lines:
  CR stripped, empty skipped, cut to 2,000 chars, newest 5,000 per run kept, all pruned after
  14 days (`servers:prune-logs`, daily): Minecraft logs player names and IPs, admins only.
  `abandon()` (boot timeout and failed setup) pulls `RunLog::fallbackCommand()` (journal 200
  lines, systemctl status, cloud-init tail; 25 s) before deleting, then appends
  `RunLog::diagnose()` to the error as "Likely cause: …" (EULA, Java too old with the version
  from the class-file numbers, memory, missing jar, start command not runnable, port, Java not
  installed). It reads only from the last `systemd[1]: Started minecraft-…` line, so an earlier
  attempt's error doesn't stick. Crash loops (#5376): `advance()` gives up on a set-up starting
  run once systemd has restarted Minecraft `minecraft.crash_loop_restarts` (3) times, read from
  the newest "Scheduled restart job, restart counter is at N" line the shipper sent; with no
  `minecraft` lines 90 s after setup it asks `CloudInit::restartsCommand()` (`systemctl show -p
  NRestarts --value`) over SSH, at most once a minute (`mvm:restart-check:<run>` cache key).
  Then `abandon(..., 'crash_loop')` (fallback log + Likely cause), one alert. Admin → Servers → Log (`ServerLogController`): the last 10
  runs, the newest 1,000 lines, polls `/admin/servers/{slug}/log/lines?run=&after=` every 2 s
  while the run is active (the shipper sends every 2 s; Shay, Nov 29: a live log), a text
  filter, "Errors and warnings only", error/warning lines coloured, following stops when you
  scroll up. Admins get a "Live log" link on the online card (`can_view_log`).
- Live log from the first seconds (#6574, Shay: "I don't see the logs at all"; replaces parts of the above): prepare.sh starts
  the shipper **before** it waits for cloud-init, and `ship.sh` sends what's new in cloud-init-output.log, in
  `/root/.mvm-log/prepare.log` (prepare.sh writes there; `PREPARE_COMMAND` prints it for the app at the end) and in the
  journal, every 2 s. It says it's there every 10 s and stops only on a 410. `RunLog::finishPrepare()` adds what the
  shipper didn't get to. In production the address is always https (an http APP_URL answers a post with a 301).
  When it isn't heard from for 30 s, `LogPuller` reads the journal over SSH (`servers:watch`, and `PullRunLog` for an open
  log page), writes the reason in the log ("app" line, from `last-code`) and keeps going for that run; the shipper's
  journal lines are dropped from then on. The log page follows the next start (`latest_run`).
  After three failed polls it says "Not updating" and why, at once when signed out; one poll at a time (#6757).
  "Download log" (`servers.log.download`) is every kept line as the page writes it, "Copy" what the filter shows.
  Checked for real (Dec 24) in `ubuntu:24.04` + systemd with the app's own scripts: setup lines arrived while cloud-init
  (a stand-in) still ran, and an app that was away or answered 404 for a while lost no line and doubled none. Why
  nothing arrived on Shay's real VPS isn't known: the "app" line will say.
- Crashes while online (`App\Servers\CrashGuard`, Shay, Nov 29: "it still reports as it being
  online when its not"): the unit is `Restart=always`. `Watchdog::stopIdleServers()` hands
  each ping to `afterPing()`: `server_runs.unresponsive_since` from the first missed ping
  (cleared on an answer; `ServerPresenter::healthOf()` = `not_responding` from the second,
  `restarting` while `restarting_since` is set; `status_label` "Not responding" / "Restarting
  Minecraft", also on the log page). At `unresponsive_restart_minutes` (3) missed pings it
  queues `CheckUnresponsiveRun` (unique, 480 s): `CloudInit::healthCommand()` (`date +%s`,
  `systemctl show … --timestamp=unix`, `ss -Hltn` on the port; `UnitHealth::parse`):
  activating → wait; not active → `startCommand`; active under `restart_grace_minutes` (10, 20
  for packs) → wait; active longer with the port dead, or open but silent (the app's TCP connect
  works, the ping doesn't) → `restartCommand`; listening on the VPS but unreachable from the app
  → network, a note once, no restart. No idle stop while `restarting_since` is set, but for no longer than the
  grace plus the idle minutes (`restartFailed()`, #7178: one alert, then the idle stop runs);
  `recovered_at` restarts the idle countdown. Crash loop: `crash_loop_restarts` (3) restarts
  within `online_crash_window_minutes` (30), counted from the journal's "Scheduled restart job"
  lines and the app's own `watchdog` log lines (`CrashGuard::STARTED_AGAIN` / `RESTARTED`),
  (#7178: only lines systemd itself wrote, `RunLog::restartLines()`: chat is in the same journal under
  `mvm-start[pid]`, so every pattern on journal text starts at the line's time and host; for packs the window is 3 × their
  grace; `RunLog::explain()` reads only the Java runtime's own lines after "Done")
  → `requestStop($run, 'crash_loop')` (`stopCommand(..., acceptUnclean: true)`), error on the
  run ("Stopped after crashes" on the card), one alert. Fakes: `FakeRemoteShell::unit()`,
  `FakeMinecraftProbe::silent()`. Checked for real (Nov 29) in `ubuntu:24.04` + systemd 255
  with the app's unit file and a stand-in on 25565: kill -9 → `activating/auto-restart` (the
  old ActiveEnterTimestamp stays), back after 10 s; exit 0 restarts too; a stop right after a
  crash reports `result=success` and isn't restarted.
  Checked for real (Nov 22) with a systemd container (`ubuntu:24.04` + systemd, `--privileged
  --cgroupns=host -v /sys/fs/cgroup:/sys/fs/cgroup:rw`, real journald, cloud-init's own unit and
  start script, a stub `java` that checks eula.txt like Minecraft) posting to the app under
  `artisan serve` in `php:8.4-cli` on the same network: EULA lines arrived and were diagnosed,
  `./run.sh` went 644 → 755, with the box ticked eula.txt was written and "Done" arrived, the
  restarted shipper resumed from its cursor, it exited on 410, no token on any command line.
- EULA (#5367, from #5351's criteria): `servers.eula_accepted_at/by`, the "I accept the
  Minecraft EULA for this server" box in the server form (ticking again keeps the first
  acceptance, unticking clears it). Ticked, prepare.sh writes `eula.txt` with `eula=true`
  before every start; unticked, it leaves the folder's own eula.txt alone. `Server::needsEula()` (#6749) makes
  Start refuse a first start of anything the app installs without it, before a VPS exists; custom servers,
  any saved or uploaded world and an eula.txt waiting in the file manager pass. prepare.sh also
  `chmod 0755`s top-level `*.sh` files, since the default start command is `./run.sh` and zips
  made on Windows lose the executable bit.
- Software installs (#5351, `App\Minecraft`): `servers.software` (`Software` enum: custom,
  vanilla, paper, fabric; default custom, so every older server and a form without the field
  is custom) and `servers.minecraft_version`. `VersionSource`: `OnlineVersions` (Mojang's
  version manifest + per-version JSON for the server jar's SHA-1 and `javaVersion`; PaperMC's
  Fill API v3 `/versions` with the minimum Java, `/versions/{v}/builds` newest first, only
  STABLE; Fabric meta for stable game/loader/installer, the installer's `.sha256` from Fabric's
  Maven), lists cached an hour, a version's JSON a day, as arrays. Releases from 1.17 on only
  (Mojang's list is cut there; Paper by Java ≥ 16 and no `-rc`/`-pre`; Fabric = its stable list
  ∩ Mojang's). `FakeVersions` in testing/e2e (26.3, 26.2, 1.21.11; 26.x = Java 25;
  `failWith()`/`reset()` in the cache). `ServerRequest::resolveInstall()` checks the version
  is listed, maps the needed Java to the oldest offered one that's enough
  (`Installer::javaFor`, null = refused) and writes `start_command` from the type's RAM
  (`Installer::heapMb`: RAM minus max(1 GB, 20 %), 256 MB steps, ≥ 1 GB; `server.jar`, or
  `fabric-server-launch.jar` for Fabric); the form's own start command/Java are excluded for
  installed servers (`exclude_unless:software,custom`). Use `serverAttributes()`, not `safe()`.
  The install runs in `ServerLauncher::prepare()` only when the server has **no current
  archive**: `plan()` is resolved then (newest stable Paper build / Fabric loader), and a
  `VersionSourceException` is logged on the run and retried on the next check (boot timeout
  still applies). `WorldSync::prepareFiles(..., $install)` refuses an archive and a plan
  together. prepare.sh `get`s each `Download` (https, hosts piston-data.mojang.com,
  fill-data.papermc.io, maven.fabricmc.net only; URL/file/hash pattern-checked) with curl,
  compares `sha1sum`/`sha256sum` (exit 24, file removed), Fabric then runs
  `java -jar fabric-installer.jar server -mcversion V -loader L -dir $DIR` (it downloads the
  loader libraries from Fabric's Maven itself; exit 25 without `fabric-server-launch.jar`).
  The first stop saves the folder, so nothing reinstalls (updates: #6115 below). Modpacks (#5352): see below. Checked for real (Nov 22) against
  the live APIs in an `ubuntu:24.04` container (openjdk-25-jre-headless from noble, stubbed
  systemctl/cloud-init, start script run as the minecraft user): Vanilla 26.3, Paper 26.3
  build 258 and Fabric 26.3 (loader 0.20.1) each reached "Done" and answered
  `TcpMinecraftProbe` from a `php:8.4-cli` container on the same network; a wrong SHA-1 was
  refused (exit 24, no jar left). E2E: `software.spec` (`software-admin@example.com`); older
  specs that set a Java version pick Software → "My own start command" first.
- Modpacks (#5352, `App\Minecraft\Packs`, `App\Minecraft\Modrinth`): `Software::PackUrl`
  (`servers.pack_url`, https, `PackPlan::URL_PATTERN`, Java from the form) and
  `Software::Modrinth` (`modrinth_project_id` / `modrinth_version_id`, 8-char ids;
  `modrinth_title`; `minecraft_version` and Java from the version). `Software::versioned()` =
  Vanilla/Paper/Fabric (version lists); `installable()` includes the packs. Both packs get
  `start_command = sh mvm-launch.sh` and `servers.heap_mb` (`Installer::heapMb`).
  `ServerLauncher::prepare()` with no archive: `PackPlan::forUrl()` or
  `ModrinthSource::plan()` (`ModrinthException`: `permanent` → giveUp, else retry like a
  VersionSourceException). `OnlineModrinth` (API v2, no key, User-Agent names the app; search
  with facets `project_type:modpack` + `server_side:required|optional`, cached 10 min,
  version/title a day) downloads the `.mrpack` in the app, checks its SHA-512 and
  `ZipInspector`, and `ModrinthIndex::plan()` reads `modrinth.index.json`: files with
  `env.server = unsupported` skipped, each `PackFile` (path data only: printable, no
  backslash, ZipInspector-safe; hosts cdn.modrinth.com, github.com, raw.githubusercontent.com,
  gitlab.com; SHA-512) goes to the VPS as `/root/.mvm/mrfiles` lines `<sha512> <url> <path>`
  (deleted by the trap). `ModLoaders`: Fabric = the Fabric plan's downloads, Quilt = vanilla +
  meta.quiltmc.org's newest installer (SHA-256 inline), NeoForge / Forge = the Maven installer
    - its `.sha256`. Real Modrinth links are percent-encoded (`Download` allows `%`) and real
      paths have apostrophes. prepare.sh (`WorldSync::packScript`): `check_zip` (unzip -t, zipinfo
      for `/`, drive letters, `\`, `..`, symlinks; exit 27), pack URL → curl, size + SHA-256 in
      the log, unzip (single-folder rule), the loader a top-level `neoforge-*/forge-*-installer.jar` names (#7193) is installed with
      `--installServer` when there's no `libraries/` (`packLoaderScript()`); with no installer
      jar either (ATM10 To the Sky's `startserver.sh` downloads it), the `NEOFORGE_VERSION=` /
      `FORGE_VERSION=` (+ `MINECRAFT_VERSION=`) line of a top-level `.sh`, ServerPackCreator's
      `variables.txt` or the server page's run.sh is read as text (never run) and that installer
      comes from the loader's Maven, checked against its `.sha256`. Checked for real (Nov 29)
      against ATM10SKY-2.4.0's script: NeoForge 21.1.250's jar matched. Such packs ship no
      server.properties (their script writes one with `level-type`): set it on the server page
      before the first start; Modrinth → mrpack, every file + sha512sum,
      `overrides/` then `server-overrides/`, the loader's installer. `launchScript()` writes
      `mvm-launch.sh` (`exec java @user_jvm_args.txt @<newest unix_args.txt> nogui`, else
      fabric/quilt launcher, else server.jar; exit 26). `heapScript()` on **every** start of a
      pack server (before `applyScript`, so the admin's user_jvm_args wins): drops `-Xms/-Xmx`
      lines, appends the type's, warns when the pack's `-Xmx` is bigger. prepare.sh now
      `chmod -R u+rwX "$DIR"` before the chown: a real .mrpack's overrides unpacked as `----------`.
      Timeouts: `pack_boot_timeout_minutes` 60 (45 until Nov 29; Watchdog, pack server with no current archive, unless the server sets its own),
      `pack_prepare_timeout` 2400 (PrepareServerRun job 2700). `FakeModrinth` in testing/e2e
      (Cobble Pack `AAAAAAAA` Fabric, Forge Frontier `BBBBBBBB` NeoForge; `failWith($m, $permanent)`).
      Admin JSON for the form: `GET /admin/modrinth/search?q=`, `/admin/modrinth/projects/{id}/versions`
      (`ModrinthPicker.vue`). E2E: `modpack.spec` (`modpack-admin@example.com`).
      `PackLaunchScriptTest` runs the launch + memory steps with real sh. Checked for real (Nov 23)
      in `ubuntu:24.04` with Java stubbed: Vanilla Perfected 1.0.3 from the live API (112 files,
      all SHA-512s, Fabric 0.19.3) and Shay's ATM10 ServerFiles-8.6.zip (468 mods, the NeoForge
      installer found, unix_args launch, the 8 GB warning); a `../` zip and a symlink zip refused.
      Then (Shay allowed real jars, #5456) in `eclipse-temurin:25-jre` + curl/unzip with real Java:
      the same install ran the real Fabric installer and `sh mvm-launch.sh` as the minecraft user
      reached "Done" (129 mods), Java was the process itself, SIGTERM saved and exited; ATM10's real
      NeoForge 21.1.266 installer wrote `unix_args.txt`. `su` drops the image's
      `/opt/java/openjdk/bin` from PATH: link java into /usr/bin (a real VPS has it there). ATM10
      itself wasn't started (8 GB).
- Server config (#5377, `App\Servers\ServerFiles` + `ServerConfigForm`): server.properties,
  whitelist.json, ops.json, run.sh and user_jvm_args.txt. `world_archives.files` (json) holds
  the world's own copies: `ServerFiles::fromZip()` on upload (top level or inside a single
  folder, ≤ 64 KB, UTF-8 only), and save.sh prints `mvmfile <name> <base64>` lines before
  `size=…` (both the SFTP/FTP and S3 save scripts) that `parseSaveOutput()` returns as `files`;
  archives from before #5377 have `null` (the form says so). The server keeps **only what
  differs from the world**: `servers.properties` (json key => value; the 12 `COMMON` keys
  have form fields, others go in the "Other settings" box as key=value), `whitelist` /
  `ops` (json, UUIDs from Mojang), `run_sh` / `user_jvm_args` (text). Equal to the world's
  value, an empty field, or a file put back with "Use the pack's file" → not stored, so it
  keeps following the world. Laravel's TrimStrings strips the trailing newline from the file
  textareas: `ServerConfigForm::file()` compares rtrimmed and adds the newline back. Turning
  the whitelist on with nobody on it is refused. `PlayerLookup`: `MojangPlayers` (public bulk
  endpoint `api.minecraftservices.com/minecraft/profile/lookup/bulk/byname`, 10 names a call,
  unknown names left out, found ones cached a day), `FakePlayers` in testing/e2e (every valid
  name exists except `nobody*`; `mojang_down` fails the lookup). Names are looked up only when
  the list changed. On start, `ServerFiles::overrideFiles()` goes over SFTP into
  `/root/.mvm/files` (never in the script) and prepare.sh's `applyScript()` (after the world /
  install, before the chmod + EULA step) merges server.properties with awk (a changed key
  replaced in place, new keys appended, comments and the rest kept) and copies the others
  over the world's; the cleanup trap deletes `$M/files`. Values are written Java-properties
  style (`\` doubled). `server-port` is the app's (`ServerFiles::APP_SET`, #6119: Shay's
  imported world listened on 25584 and never showed Online, since the probe, DNS, the waker
  and the shown address all use `minecraft.port`): `ServerFiles::portScript()` runs after the
  apply step and rewrites any other `server-port` line to 25565 (logged), leaving a file
  without the key or no file alone; "Other settings" refuses the key, and an old saved one
  is neither shown nor written. `ServerFilesApplyScriptTest` runs it with real sh (also
  checked in `ubuntu:24.04`, dash + mawk). The form fields are `v-model` on local state (`ServerConfigFields.vue`):
  with `:value` on a textarea, Vue rewrites it on every re-render and typed text was lost.
  Checked for real (Nov 23) in `ubuntu:24.04` with Vanilla 26.3: Minecraft started with the
  MOTD, whitelist (real Mojang UUIDs), ops level and seed from the app and kept them; the awk
  merge on a file with comments and `key = value` spacing; save.sh's report read back.
  E2E: `server-config.spec` (`config-admin@example.com`); the zip helper is `tests/e2e/zip.ts`.
  Minecraft only checks whitelist.json while `white-list=true` (fresh installs and most packs
  ship it false), so a whitelist saved with Whitelist left off lets everyone in (#5402: "it
  didn't apply"). The form warns while typing, and prepare.sh logs "Whitelist on: N players"
  or "… white-list isn't true …: anyone can join". `ServerFilesApplyScriptTest` runs the
  apply step with real `sh` in a temp folder (Git Bash's sh locally).
- Safe version updates (#6115, `App\Servers\VersionUpdates`; page part `VersionUpdate.vue`,
  under Software): Vanilla/Paper/Fabric servers with a saved world. `servers.updating_to` +
  `update_java_version` = queued; `start()` copies them to the run (`update_to`,
  `update_java_version`, `update_state` = `App\Enums\UpdateState`), so its VPS gets the new
  Java and later clicks don't change a run. `prepare()` pins the current archive
  (`Archives::prune()` skips `pinned_at`) with what a rollback restores, and prepare.sh puts
  the new jar (Fabric: launcher + libraries) on top of the unpacked world
  (`prepareFiles(upgrade: true)`). An open port isn't success (Minecraft opens it before it
  loads the world): `finishUpdateBoot()` reads the journal over SSH and wants "Done" since the
  last start and no cause `RunLog::explain()` knows. **The server only moves to the new version
  in `saveWorld()`, in the same save as its new current archive**, so any earlier end leaves
  version, Java and world as they were (`closeUpdate()`: drops the update, one alert unless
  someone stopped it by hand; a run that never got a VPS keeps it queued). `stop()` never
  saves an update that hasn't said "Done" (`ServerRun::isUnprovenUpdate()`). One rollback
  point per server: the next saved update unpins the older one.
  "Update now" = `start(maintenance: true)`: prepare.sh drops Minecraft's port with
  iptables/ip6tables (exit 28 = no firewall, no start), no DNS, and it stops itself (reason
  `update`) once "Done". Paper builds: `minecraft_build` (null = installed before #6115),
  `VersionSource::latestBuild()`. Once a stop saved the world (`Server::versionIsLocked()`)
  the form's version is read-only; an uploaded world's stays editable. Fabric: save.sh lists
  `mods/*.jar` as `mvmmod <sha512> <base64 name>` (`world_archives.mods`, null until the first
  stop after #6115) and `ModrinthSource::fabricMods()` asks Modrinth's `/version_files` and
  `/version_files/update`; a warning only.
  Old files (#6555): before an update's jar goes in, prepare.sh notes which files in `versions/` and `libraries/`
  the old server runs on (`$M/old-files`), and save.sh removes the ones the new server doesn't list
  (`WorldSync::oldFilesStep()`). The lists are in the jars: `META-INF/versions.list` and `libraries.list`; for Paper
  also in the Mojang jar in `cache/` that `META-INF/download-context` names; for Fabric the launcher's
  `Class-Path`. A list that can't be read = nothing is removed. Plugins' own libraries are on no list and stay.
  Paper's `cache/mojang_*.jar` goes the same way (#6657). Files from updates before Dec 24 stay.
  Checked for real (Dec 22) with the app's own scripts in `ubuntu:24.04` (real Paper jars,
  real sshd as storage, `systemctl`/`cloud-init` stubbed, `--cap-add NET_ADMIN`): Paper 1.21.11
  build 133 → 26.3 build 277 on a small world reached "Done", another container couldn't open
  the port while loopback could, the plugin's config stayed, and the pinned archive started
  1.21.11 again. Fabric and Vanilla updates and systemd itself weren't tried for real.
  E2E: `version-update.spec` (slug `broken-update` fails every update in the fake shell).
- Software changes (#6553): other software (Vanilla/Paper/Fabric) on a server whose world a stop has saved is an
  update too. `ServerRequest::softwareChange()` → `VersionUpdates::queue($server, $version, $to)`; the
  server keeps its own software, version, Java and command until `saveWorld()`. `servers.updating_software` and
  `server_runs.update_software` are null when it stays the same (`updatingLabel()` / `updateLabel()`: "Paper 26.3").
  Same version or newer only; a pack is refused. Before this the form just stored the new values: the page said Paper
  26.2 while the world ran Vanilla 26.4.1, and the check against going back compared with the wrong number.
  Leaving Paper needs `WorldSync::leavePaperScript()`: up to 1.21 its Nether and End are in `<world>_nether` and
  `<world>_the_end`; from 26.1 it keeps world_gen_settings etc. under the overworld's `data/`, and Vanilla stops with
  "Overworld settings missing". Paper converts a Vanilla world itself (it waits 30 s first).
  `App\Servers\WorldVersion` keeps the version true to the world: save.sh prints `mvmlevel <base64 level.dat>`, and
  `servers:sweep` reads level.dat once from current saves without `version_checked_at`. `LevelInfo` reads the NBT.
  `ServerBrands` only grows, so it corrects the software only when it holds one brand.
  Checked for real (Dec 24) with Mojang's and PaperMC's jars in `eclipse-temurin:25-jre`, running the generated step:
  Vanilla 26.3 → Paper, Paper 26.3 → Vanilla → Paper, and Paper 1.21.11 → Vanilla 26.3 with its End regions kept.
  Fabric and a real VPS weren't tried. E2E: `software-change.spec` (helpers in `tests/e2e/updates.ts`).
- Safe modpack updates (#7095, `App\Servers\PackUpdates`; `PackUpdate.vue`, `POST …/pack`): the steps of #6115 (queued, "Update
  now", pinned, "Done", saved, one rollback) for a pack server with a saved world. `servers.updating_pack` / `server_runs.update_pack`
  hold the new link + Java, or the Modrinth version (only newer ones, never for an older Minecraft); `updating_to` is its short name.
  What differs is prepare.sh: the saved folder is unpacked, moved aside (`setAsideScript()`), the pack installed in an empty folder as
  on a first start, then only the world (`level-name`, its `_nether` / `_the_end`, any other top-level folder with a level.dat) and
  `PackUpdates::CARRIED` come over. No world to bring over = exit 35 before anything is downloaded. The form's run.sh and
  user_jvm_args.txt are for the old pack (run.sh can name its loader), so they're dropped and come back with a rollback.
  The pinned archive's settings have the reason `update`, the old pack's name and `edited_files`. `servers.edited_files` lists what
  the file manager changed since Dec 27, so the page can say which of those the new pack replaces. `Server::packIsLocked()`: the form
  can't change the pack of a saved world any more (it was stored and never installed; `PackUpdates::installed()` reads the real one
  from the archive's note). An update gets the time limits of a pack install and doesn't count in `BootEstimate`.
  Checked for real (Dec 27) in `eclipse-temurin:25-jre` with the app's own scripts and real jars (`systemctl`/`cloud-init` stubbed):
  Vanilla Perfected 1.0.3 for 26.1.2 → for 26.2 reached "Done" with the same region files. A Forge/NeoForge pack, a server-pack link
  and a real VPS weren't tried. E2E: `pack-update.spec`.
- Odd names in saves (#7102): a mod with a Windows path in its config makes a folder really called `C:\Users\…` (Vanilla Perfected
  does). The unpacking rules refuse such names, so its server never started again. save.sh leaves them out
  (`WorldSync::windowsNamesFunction()`), and a world the app saved itself (`source` = `save`) may hold them: they go after unpacking.
- Starting over (#6571, Shay: "clear the files and install new ones"): the "Start over" box (`start_over`) →
  `VersionUpdates::startOver()`. Nothing is deleted: `current_world_archive_id` becomes null, so the next start is an
  ordinary first install (any software, any version), and the old archive is pinned with the server's
  `FOLDER_SETTINGS` in `world_archives.settings`. Such a pin stays through later updates (they only unpin rows without
  `settings`), so old worlds add up in storage until the server is deleted. `rollback()` puts world and settings back,
  for packs and custom servers too (`RollBack.vue`). Properties and players on the form stay; run.sh,
  user_jvm_args.txt and waiting file manager changes go. Refused while a run is active.
- Replaced worlds (#6731): an upload, import, link or direct upload pins the world it takes over from
  (`WorldArchive::keepReplaced()`, called in `Archives::record()` for every source but `save`), with the server's
  `SOFTWARE_SETTINGS`. `world_archives.settings['reason']`: `save` (noted on every save, not pinned), `replaced`, or none for a
  start over. A world keeps the note of its own stop when it's replaced, set aside by a start over (#6877) or current again: the form may already be set for the
  next world. "Use this world" (`VersionUpdates::useWorld()`) switches to any archive with the software it was saved with,
  after checking the file on storage, and pins the one it leaves; a rollback does the same. Kept until the server is
  deleted. `has_level` false = no level.dat (a warning; zips are looked into with `ArchiveIndex`, null = not known).
  The page asks first (`ReplaceWorld.vue`; E2E: `confirmReplace(page)` after a second upload). E2E: `world-switch.spec`.
- Deleting a kept world (#6842, `Archives::deleteKept()`): any world but the current one, never while a run is active, looked
  up again under the `mvm:start` lock, which also claims it (`mvm:world-delete:<id>`) while storage deletes the file. Refused when another row has the same path, and the row only goes once storage says the
  file is gone; a file that isn't found is a refusal too (storage may have been changed). `switchTo()` refuses a
  claimed or deleted world.
- Deleted servers' worlds (#6559, `App\WorldStorage\DeletedWorlds`, `deleted_worlds`): deleting a server with
  `delete_archives` ticked removes its older saves at once and keeps the current one (else the newest), plus worlds from
  before a start over, for `world_storage.keep_deleted_days` (30). The files never move. A row holds the server's settings
  and its WorldArchive's fields, so Admin → World storage can restore it as a new server (a free slug, the address only if
  nobody took it, a new share link). `worlds:purge-deleted` runs hourly; one that won't delete stays for the next hour.
  A cache lock per world keeps a purge and a restore apart. A path in `deleted_worlds` counts as taken for imports, since
  a slug can be used again. Without the box every world gets a row without `delete_after` (#6755): listed and
  restored the same way, each with the software noted on it, and only an admin removes it. Worlds kept by deletes before
  that have no row; `app:world-history` lists their files.
- File manager (#6116, `App\Servers\FileManager`; `FileManager.vue`, its own chunk): a stopped
  server's saved folder. `ArchiveIndex` lists the current archive without downloading it:
  `ZipDirectory` reads the zip's central directory (ZIP64 too) and single files with ranged
  reads through `RangeReader` (SFTP and S3; FTP can't, so the page says so). A tar.gz up to
  200 MB is copied to a temp file for a moment, a bigger one refused. Paths are the server
  folder's (the single-folder rule applied); the list is cached an hour per archive when it's
  under 1 MB packed. **The archive never changes**: every edit is a `server_file_changes` row
  (`App\Enums\FileAction`: write, upload, delete, folder), applied in id order. Uploads go to
  `<slug>/pending/*.bin` on world storage. prepare.sh runs `FileChanges::script()` after the
  unpack and before an update's jar, the heap lines and `applyScript()`, so those win
  (`FileManager::note()` says it per file); texts and S3 links go over SFTP into
  `/root/.mvm/changes`, exit 29 = a change can't be applied, nothing starts.
  Rows aren't dropped when the start has prepared but when that run's stop has **saved**
  (`markApplied()` in `prepare()`, `settle()` in `saveWorld()`), so a start that crashes later or
  "Delete without saving" loses no edits. A file can't take the place of a folder in the
  archive even while its delete is pending, so discarding any one change never makes the rest
  impossible. The JSON routes answer 200 with `error`; the body is read raw (TrimStrings would
  eat a file's last newline). At most 200 changes, texts to 256 KB, uploads to the browser limit.
  `FakeRemoteShell`'s save holds what the changes in the last prepare.sh leave.
  Checked for real (Dec 22) with the app's own code and scripts: `atmoz/sftp` and `s3mock` as
  storage, an Info-ZIP world of 40 MB (names with spaces and umlauts), prepare.sh in
  `ubuntu:24.04` (`systemctl`/`cloud-init`/`java` stubbed). A real provider, a real VPS and a
  zip over 4 GB weren't tried (ZIP64 has a hand-built test).
  E2E: `file-manager.spec` (`files-admin@example.com`).
- File manager on a running server (#6496, `App\Servers\LiveFiles`): same page part and routes. While a run is online
  (not in "Update now" or an update that hasn't said "Done") they work on `/opt/minecraft/<slug>` on its VPS, at once,
  and the stop saves it with the world. New contents go over SFTP into `/root/.mvm/live` (`putLocalFile()` streams
  uploads); everything in the server folder is done by `LiveFiles::SCRIPT` with **`runuser -u minecraft`**, so files get
  the right owner and a link planted by a plugin can't reach what root can. It enters the folder, checks no part of the
  way is a link, and then works on names in it; a new file is written beside the old one and moved over it, so a jar
  in use or a full disk does no harm. Exit 40 = refused, its output is shown. World files Minecraft writes itself
  (`IN_USE`, and the same names in the script's `delete`) are refused. Every answer has `run`, and every change sends
  the `run` its page showed: a mismatch (started or stopped since) changes nothing. "Restart Minecraft" is
  `systemctl restart --no-block` and sets `restarting_since`; its log line must not start like CrashGuard's own, or it
  counts as a crash.
  Downloads (#6765): `servers.files.download` sends any file up to `file_download_max_mb` (100) as an attachment of
  type octet-stream, through a temp file. Stopped: `ZipDirectory::copy()` in pieces of 4 MB; online: `SCRIPT`'s `get`
  over `RemoteShell::stream()`. The page fetches it, so a refusal shows as a message. Checked for real (Dec 25):
  `SshRemoteShell` with a 128 MB limit fetched 90 MB from a real sshd in 2 s with the same SHA-256 (30 MB peak).
  The open folder is in the address (`#manager/config/deep`). `lib/popState.ts` takes Back and Forward within the page
  before Inertia does, which would build the page again and drop what's typed; it must stay `app.ts`'s first import.
  Conflicts (#6753): reading a file gives its `version` (SHA-256) and a save sends it back. Under the lock (stopped) or
  in `SCRIPT`'s `put` right before the `mv` (online, exit 41) anything else there is a `FileConflict`, which names the
  version there now; "Overwrite" sends that one. An upload to a running server only replaces a file with `replace=1`
  (#6754). "Discard all" sends the ids the page showed. E2E: `file-conflicts.spec` (two admins).
  `LiveFilesScriptTest` runs the script with real sh (Linux only: GNU find/stat/base64).
  Checked for real (Dec 24): `SshRemoteShell` from `php:8.4-cli` (128 MB limit, 45 MB peak) to sshd in `ubuntu:24.04`,
  a 95 MB upload with the same SHA-256, links to `/etc` refused. `systemctl` was a stand-in, and no real VPS was tried.
- Alert webhook (#6545, Admin → Alerts, `AlertController`, `AlertSetting` one row, `App\Servers\AlertWebhook`):
  `Alerter` posts to the saved address, else to `MVM_ALERT_DISCORD_WEBHOOK`. Discord addresses (and always the
  environment's) get `content`, any other a JSON body `{title, message, server, time}`. The address is a secret:
  encrypted, only its host reaches a page, a log or an error (Guzzle's messages hold the whole URL, so they're never
  passed on). A saved one must be https at a public address, checked on every post with
  `PinnedHttpsFetcher::target()`, and curl may only connect to that address (`CURLOPT_RESOLVE`, no redirects); the
  environment's isn't checked. Saving makes a new row, since Eloquent decrypts the old value to compare it.
  E2E: `alerts.spec` with `FakeAlertWebhook` (host with `private`, path with `gone`).
- DNS names (#5338, `App\Dns`): Admin → DNS (`DnsController`, `DnsSetting`, one row: domain,
  Cloudflare zone id, `api_token` encrypted + `$hidden`). Only `/zones/{id}/dns_records` is
  called, so an "Edit zone DNS" token for one zone is enough (no Zone Read for `/zones`).
  Saving runs `Dns::test()`: make and delete a TXT `_mvm-test-<rand>.<domain>`; Cloudflare
  appends its own zone name to a name outside the zone, so a different returned name means
  the zone id belongs to another domain. `servers.subdomain` (unique, `Server::SUBDOMAIN_PATTERN`,
  a full name inside the zone is cut down to the part before the domain, the app's own host
  is refused). `ServerLauncher` calls `Dns::point()` after provision (VPS has its IP) and
  again when the VPS is running, `Dns::release()` in `end()`; both are wrapped so nothing
  DNS-related can fail a start or stop. `point()`: a record with that name and no managed
  comment → refused (`server_runs.dns_error`, one alert, address stays the IP); a managed one
  from an ended run is replaced; one owned by another active run is left. Record comment
  `managed-by=minecraft-vps-manager mvm-run-id=<id>`; `server_runs.dns_record_id/zone_id/name`.
  `servers:sweep` → `Dns::deleteOrphans()` (managed records no active run owns, by id or run
  id). `ServerPresenter` shows `dns_name` as the address while the record exists, and
  `dns_error` to admins only. `CloudflareDns` (Laravel `Http::`, 10 s timeout, pages of 100,
  re-filters names/comments itself), `FakeDnsProvider` in testing/e2e or `CLOUDFLARE_FAKE`
  (records in the cache; `bad-token`, zone `ffff…` 404, zone `eeee…` = `other.example`;
  `seed()`, `records()`, `failWith()`). Admin → DNS lists the managed A records it finds.
  `app:doctor` WARNs (never FAILs) on DNS. Not checked against the real Cloudflare API.
- Wake on join (#5620, `App\Waker`): `servers.wake_on_join` (needs a subdomain;
  `ServerRequest` refuses it without one) and `dns_settings.waker_ipv4` (Admin → DNS,
  public IPv4 only). **DNS**: while such a server has no active run whose VPS holds its
  name, the name is "parked": an A record at the waker, comment
  `managed-by=minecraft-vps-manager mvm-waker-server=<server id>`
  (`DnsRecord::wakerServerId()`). `Dns::point()` replaces it like any managed record
  with no active owner; `release()` parks again (`syncParked($server)`) when the server
  wakes on join; `syncParked()` (no argument: every server; the sweep, and after saving
  Admin → DNS) makes, moves and deletes waker records to match `shouldPark()`, never
  touches unmanaged records, and `deleteOrphans()` skips waker records. A run still
  provisioning keeps the parked record (pings show "Starting"). `point()` and the park
  share a cache lock per server (`mvm:dns:server:<id>`). Saving a server calls
  `syncParked($server)`, wrapped. **The waker**: `servers:waker` (`RunWaker`, a Forge
  daemon, `--host` 0.0.0.0, `--port` = `MVM_WAKER_PORT` 25565, exits after
  `queue:restart` or `--stop-after` 3600 s; `Heartbeat::WAKER` every minute, which
  Admin → DNS and `app:doctor` (WARN only) show). `WakerLoop` (non-blocking
  `stream_select`, `tick()` drives one round, so tests run it in-process; 256
  connections, 8 per IP, 10 s each, write side shut after the answer then read away for
  2 s, dropped with over 64 KB waiting to be sent), `Session` (handshake → status: one Status Request (#7180) → JSON,
  Ping → Pong; handshake →
  login/transfer: Login Start → Login Disconnect with a JSON text; a first packet that
  isn't id 0, the 0xFE legacy ping, packets over 2 KB → `ProtocolError`, hung up), `Packets`
  (VarInt as Java's int32, strings, framing). The host is cut at `\0` (Forge's `FML3`
  marker), lowercased, trailing dot dropped. `WakerReplies`: `<subdomain>.<domain>` →
  server; status = name + a state line (Asleep / Starting with `BootEstimate` / Online:
  "refresh" or, with no own record, its IP / Stopping), version name = the state with
  protocol -1 (the client shows it in red where the player count goes), favicon from
  `Favicons` (the sweep fetches `icon_url` with `PinnedHttpsFetcher`, 2 MB and 2048 px at most, and caches a 64×64 PNG data URI
  for a day, failures for an hour; needs GD: local PHP here lacks it, load it with
  `-d extension=<php dir>/ext/php_gd.dll` and run `vendor/bin/phpunit` directly, since
  `artisan test` drops `-d`; CI installs gd). Join = `ServerLauncher::start($server,
  null, $ip, byJoin: true)`, with its own limits in `App\Servers\JoinStarts` (Shay, #7200, changing
  #5818's "no guest rules"): `minecraft.join_starts_per_day` (10) per server per UTC day and
  `guest_free_slots` left free. The run gets `server_runs.started_by_join`, which
  `GuestStarts::usedToday()` leaves out, so joins don't use up the website's guest budget.
  `waker-start:<ip>` limiter 5/min, logs "Server started by a join" with the unverified player
  name; no Mojang check. With the whitelist on, `Whitelists::lets()` wants the name on it or among
  the ops (unknown list = let in). Only servers with `wake_on_join` are found. One that isn't public
  gets a fixed "Private server" entry, and no answer names it or gives its IP (#7200): keep it that
  way in new texts, `StartRefused` ones included. `RequestLimit`: 60 answers a minute per IP, in
  memory, then hung up on.
  `WakerLoopTest` runs it over real sockets on 127.0.0.1. Checked for real (Nov 23)
  with PrismarineJS `minecraft-protocol` 1.68 clients (1.21.4, 1.20.1, 1.8.9) against
  `servers:waker` on a throwaway SQLite database: ping (name, line, icon), join started
  it, next ping "Starting", join again "starting", the fourth guest start of the day
  refused (before #5818 took joins out of the guest rules). Its `ping()` puts `host` in the handshake (no `fakeHost`): pass a `connect`
  hook that dials 127.0.0.1. Not tried with the real game or real Cloudflare.
- `App\Cloud` (#5281): `CloudProvider` interface (create/find/delete server, managed
  servers, create/delete/list managed SSH keys, server types, locations), `HetznerCloud`
  (Laravel `Http::`, token from `config('services.hetzner.*')`), `FakeCloudProvider` (state in the cache, so it survives
  `artisan serve`'s separate processes in E2E; `setStatus()` moves a fake VPS on). The binding
  in `AppServiceProvider` returns the fake in the `testing` and `e2e` environments whatever
  `HETZNER_FAKE` says, and `Tests\TestCase` calls `Http::preventStrayRequests()`.
  Fallback locations (Shay, Nov 29): `servers.fallback_locations` (json list, form checkboxes
  under Location, only locations that sell the type; `ServerRequest` drops its own location
  and repeats). `provision()` tries `location` then each fallback the catalog says sells the
  type, moving on only on `CloudException::isOutOfCapacity()` (`resource_unavailable`,
  `placement_error`, per hcloud-go); any other refusal fails the run as before.
  `server_runs.location` = where the VPS was made; `ServerPresenter` `location_note` (admins).
  The fake has no room where `fullIn([...])` says, or in E2E where the VPS name holds
  `full-<location>` (slug `full-nbg1`, `fallback-locations.spec`, `fallback-admin@example.com`).
  Every VPS gets `managed-by=minecraft-vps-manager` + `mvm-server-id=<id>`; `deleteServer()`
  refuses anything without the first; `deleteSshKey()` does the same for keys. Login is
  SSH-key only, with the run's own key (see SSH keys above). Hetzner key names are unique
  per project (`uniqueness_error`, 409; the fake enforces it too). Volumes aren't in the
  interface: worlds go over SFTP (#5288).

## Rules for this app

- Never call a real cloud provider API from tests, CI or local E2E: every provider call goes
  through an interface with a fake. Creating a server costs real money on Shay's account.
- The local `.env` (gitignored) still holds a 2022 Linode token and root password (Shay is
  revoking it, #5278). Don't print it, don't use it. Tests and E2E don't read it.
- Dev containers publish on `127.0.0.1` only (there's no compose file now; Sail was removed).
