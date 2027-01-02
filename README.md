# Minecraft VPS Manager

A web app that lets friends start a Minecraft server on its own cloud VPS when they want to
play. A watchdog checks the server every minute and, after 15 minutes with nobody online,
saves the world and deletes the VPS, so it only costs money while people play.

## Status

Being revived (November 2026) on Laravel 13, Hetzner Cloud and Laravel Forge. Done so far:
accounts, admin pages for users and servers, the Hetzner client, start, the watchdog, and
world storage: worlds live on an SFTP or FTP(S) server or in an S3-compatible bucket between
sessions (Admin → World storage). A start downloads the server's current world onto the VPS; a stop uploads a new
one before the VPS is deleted. Servers can't start until world storage is set up.

- Sign-up is off. An admin creates every account (Admin → Users).
- Two roles: **admin** (manages users and servers) and **player**.
- Public servers can be started from the home page by anyone; private ones need an account.
  At most `MVM_MAX_RUNNING` (2) run at once. Guests (not signed in) can start each server
  `MVM_GUEST_STARTS_PER_DAY` (3) times a day, and only while `MVM_GUEST_FREE_SLOTS` (1) of
  those slots stay free for signed-in players; signed-in players aren't limited.

## Hosting on Forge

1. **Site.** A Laravel site on PHP 8.4 for the domain, deploying `main` (push to deploy on).
   SQLite is fine (`DB_CONNECTION=sqlite`, the default file in `database/`). The deploy
   script runs `php artisan migrate --force`.
2. **Hetzner Cloud.** Make a project for these servers and a **Read & Write** API token
   (Security → API tokens). Every VPS the app makes carries the label
   `managed-by=minecraft-vps-manager`; the app never touches anything without it.
   There's no SSH key to make: the app makes a fresh key pair for every VPS, registers it
   with Hetzner (same label), logs in with it to save the world, and deletes it with the VPS.
   The private half is stored encrypted with `APP_KEY`, so keep `APP_KEY` as it is.
3. **Environment** (Forge → site → Environment):

    | Key                         | Meaning                                                                                  |
    | --------------------------- | ---------------------------------------------------------------------------------------- |
    | `APP_URL`                   | `https://` + the domain                                                                  |
    | `HETZNER_TOKEN`             | the token from step 2                                                                    |
    | `QUEUE_CONNECTION`          | `database` (starts and stops run on the queue)                                           |
    | `MAIL_*`                    | a real mailer, so alerts arrive (with `log` they only reach the log)                     |
    | `MVM_ALERT_MAIL`            | where alerts go; empty = every admin                                                     |
    | `MVM_ALERT_DISCORD_WEBHOOK` | optional: alerts in a Discord channel too (or set it in Admin → Alerts)                  |
    | `MVM_OUTSIDE_CHECK_URL`     | optional, in quotes: an address called every minute (Uptime Kuma "Push" monitor)         |
    | `MVM_MAX_RUNNING`           | VPSes at once, across all servers (default 2)                                            |
    | `MVM_GUEST_STARTS_PER_DAY`  | guest starts per server per day, UTC (default 3; 0 = sign-in only)                       |
    | `MVM_GUEST_FREE_SLOTS`      | slots a guest start or a join must leave free for signed-in players (default 1)          |
    | `MVM_JOIN_STARTS_PER_DAY`   | starts by joining a Wake on join server, per server per day, UTC (default 10; 0 = never) |
    | `MVM_MAX_RUN_HOURS`         | alert once when a run is older than this (default 8)                                     |
    | `MVM_BOOT_TIMEOUT_MINUTES`  | give up on a start that isn't online by then (default 20)                                |
    | `MVM_WORLD_MINUTES_PER_GB`  | extra start minutes per GB of saved world (default 2)                                    |
    | `MVM_VPS_TIMEOUT_MINUTES`   | a start whose VPS isn't made and running by then fails (default 10)                      |

4. **Queue worker** (Forge → site → Queue): connection `database`, timeout `2800`, and
   **2 processes**. A stop zips the world and uploads it from the VPS (40 minutes plus 2 per
   GB of the last saved world, at most 3 hours), and a start waits for the VPS's first boot and
   downloads the world (20 minutes plus 2 per GB). With one process, another server's start
   waits behind them.
5. **Scheduler** (Forge → site → Laravel scheduler, on). `servers:watch` runs every minute
   (idle stop, boot timeout) and `servers:sweep` every 10 minutes (orphan VPSes and SSH
   keys, retries).
6. **First admin**: `php artisan app:create-admin --name="Your Name" --email=you@example.com`
   (a password is generated and printed), then `php artisan app:users` to check.
7. **World storage**: in the app, Admin → World storage. Pick SFTP (a Hetzner Storage Box
   or your own server; a sub-account limited to one folder is best, since each VPS gets
   these credentials) or FTP (TLS on by default), fill in host, port, user, password or
   private key and a base folder, then **Test and save**. Saving tests the connection,
   pins the SFTP host key and stores the secrets encrypted with `APP_KEY`. Each VPS gets
   the login only while Minecraft isn't running (before the start, after the stop), in a
   root-only folder that is deleted when the transfer ends.
   Or pick **S3-compatible** (Hetzner Object Storage, Cloudflare R2, Backblaze B2, AWS,
   MinIO): endpoint (empty for AWS), region, bucket, access key, secret key and an optional
   folder prefix; tick "Path-style URLs" for MinIO-style servers. A key limited to that one
   bucket is best. With S3 the VPS never gets the keys: the app gives it pre-signed links
   (one download link on start; on stop, links for a multipart upload in 128 MB parts, the
   completion and a read-back) that expire after the job. Worlds up to 50 GB fit
   (`MVM_S3_MAX_WORLD_GB`, `MVM_S3_PART_MB`). A bucket lifecycle rule that aborts incomplete
   multipart uploads after a day cleans up after a VPS that died mid-save.
   For world/modpack uploads bigger than PHP's default 2 MB, raise `upload_max_filesize`
   and `post_max_size` (Forge → server → PHP) and nginx's `client_max_body_size` to match
   `MVM_WORLD_UPLOAD_MAX_MB` (default 4096). Behind Cloudflare (Free/Pro) a browser upload
   over 100 MB fails whatever these say, so the form refuses a bigger file before sending it
   (`MVM_BROWSER_UPLOAD_MAX_MB`, default 100; raise it on a paid Cloudflare plan). Uploads and imports take `.zip`, `.tar.gz` or `.tgz`; a server is saved as a zip from its first stop on. **Bigger worlds:** copy the file yourself into
   `<base folder>/<server slug>/import/` on world storage (sftp, rsync, or any S3 client
   with the bucket and prefix), then on the server's page press **Look for files** and
   **Use this**. Nothing is copied again: the next start downloads it, checks the zip and
   works out its SHA-256. The VPS needs room for the zip plus the unpacked world (and the
   world twice over while a stop saves it).
   **With S3 storage** the server page's upload goes from the browser straight to the
   bucket in parts (up to `MVM_S3_MAX_WORLD_GB`, links valid `MVM_DIRECT_UPLOAD_HOURS`,
   default 12), so there's no 100 MB limit. The bucket needs the CORS rule shown on Admin →
   World storage (PUT from the app's address, ETag exposed); set it in the provider's
   console or with `aws s3api put-bucket-cors`.
   **From a download link:** paste an https:// link straight to the zip (a pre-signed S3
   link, an old host's backup link, a direct Dropbox/Drive link) under "Import from a
   download link". A queued job streams it into world storage (up to
   `MVM_LINK_IMPORT_MAX_GB`, 50; `MVM_LINK_IMPORT_TIMEOUT`, 4 h); the page shows progress.
   It occupies one queue worker while it runs. If Forge's env sets `DB_QUEUE_RETRY_AFTER`,
   keep it above the timeout (the default is 14700 s).
8. **DNS (optional)**: give servers a name like `atm9.example.com` instead of an IP. The domain
   must be on Cloudflare. In Cloudflare, My Profile → API Tokens → Create Token → the
   **Edit zone DNS** template, Zone Resources: Include → Specific zone → your domain. Copy
   the token, and the **Zone ID** from the domain's Overview page (API section). In the app,
   Admin → DNS: domain, Zone ID and token, then **Test and save** (it makes and deletes a
   `_mvm-test-…` TXT record). Then set a **Subdomain** on a server in Admin → Servers.
   While that server runs, an A record (DNS only, TTL 60) points the name at its VPS; it
   is deleted when the server stops. Records the app makes carry
   `managed-by=minecraft-vps-manager` in their comment; records you made yourself are never
   changed, and a name that already has one is left alone (players get the IP instead).
9. **Wake on join (optional, needs DNS)**: a stopped server starts when someone joins its
   name. While such a server is stopped, its name points at the waker instead of being
   deleted. In the Minecraft server list it shows its name, "Asleep. Join to start it" and
   its icon; joining starts it, at most `MVM_JOIN_STARTS_PER_DAY` (10) times a day per server
   and only while `MVM_GUEST_FREE_SLOTS` slots stay free. With the whitelist on, only names on
   it start it. A private or link-only server shows as "Private server", with no name or IP. A
   join tells the
   player to join again once it's up. Pings never start anything. Once the VPS has its IP
   the name moves to it as usual, and back to the waker when it stops. To set it up, add a
   Forge daemon (server → Daemons): command `php artisan servers:waker`, directory the
   site's folder (`/home/forge/<site>`), user `forge`. It listens on TCP 25565 and restarts
   itself after `php artisan queue:restart` (Forge's deploy script runs it), so it picks up
   new code. Open TCP port 25565 to everyone (server → Network). In the app, Admin → DNS:
   **Waker address** = the Forge server's public IPv4, then **Test and save**. Then tick
   **Wake on join** on a server that has a subdomain.
10. **Check it**: `php artisan app:doctor`. It tries the token with one read-only call, checks
    the app can make SSH keys, has the worker run a test job, checks the scheduler ran in the last
    3 minutes, tests world storage (writes and deletes a small file) and DNS if it's set up, checks the waker answered in the last 3 minutes when a waker address is set, sends the outside check one signal if it's set, and says where alerts go. It prints no secrets and exits 1 if anything fails (DNS and the waker only warn).

### How a start works

Hetzner sometimes has no room for a server type in a location. Under Machine, tick the
**fallback locations** to try then ("If Nuremberg has no room, try"): the start tries the
server's own location, then each ticked one, top to bottom, with the same type (only
locations that sell it can be ticked). Admins see "Running in fsn1: nbg1 had no room" on the
server's card while it runs there. A start whose VPS isn't created and running 10 minutes
after Start (`MVM_VPS_TIMEOUT_MINUTES`: the queue worker is down, or Hetzner never started
it) fails then and the VPS is deleted, instead of waiting out the whole start timeout.

Before the first start, tick **I accept the Minecraft EULA for this server** in the server's
settings: Minecraft won't run without it, and the app then writes `eula.txt` for you.

Pick the **Software**: **Vanilla**, **Paper** or **Fabric** at a Minecraft version (releases
from 1.17 on, newest first, from Mojang's, PaperMC's and Fabric's own version lists), or
**My own start command** for a modpack server pack or a world you upload. For Vanilla, Paper
and Fabric the app sets the Java version (what Mojang or PaperMC say the version needs) and
the start command, with the memory flags sized to the server type's RAM. The first start of
a server with no saved world installs it on the VPS: the server jar (Paper's newest stable
build; for Fabric the vanilla jar plus Fabric's installer, which sets up the newest stable
loader), each checked against the SHA-1 or SHA-256 its source publishes. The first stop then
saves the whole folder like any world, so later starts download that and never reinstall.
Once a server has a saved world, **Update** (under Software) moves it to a newer version: on the
next start, or now with nobody able to join. The world from before is kept to roll back to, and
nothing is saved unless the new version starts properly.

Modpacks have two more choices. **Modpack from a server-pack URL** takes the https link to a
pack's server files zip (CurseForge: the pack's Files tab → Server Pack) and the Java version
it needs. The first start downloads it, refuses it if an entry would land outside the server
folder or is a symlink, and runs a Forge or NeoForge installer it ships (All the Mods 10 does).
**Modrinth modpack** searches Modrinth by name (no key needed): pick the pack and a version, and
the app sets Java from the version's Minecraft. The first start installs every server file in
the pack's index, each checked against its SHA-512, skips client-only ones, applies the pack's
overrides, and installs its loader (Fabric, Quilt, NeoForge or Forge). Either way the server
starts Java directly through `mvm-launch.sh` (never the pack's own restart script, so a stop
still saves the world), with `-Xms`/`-Xmx` in the pack's `user_jvm_args.txt` sized to the
server type. The run's log warns when the pack asks for more memory than that. CurseForge
search by name isn't offered (it needs an API key). A first start that installs a modpack gets
60 minutes before the boot timeout (`MVM_PACK_BOOT_TIMEOUT_MINUTES`) instead of 20. A saved
world adds 2 minutes for every started GB (`MVM_WORLD_MINUTES_PER_GB`), to the boot timeout
and to the setup step's own limit, since it's downloaded, checked and unpacked first: a 17 GB
world gets 54 minutes. Any server can have its own limit instead: "Give up on a start after"
in its Machine settings (10 to 180 minutes); a longer one gives the setup step that long too.

The server's settings also hold **server.properties** (MOTD, difficulty, game mode, max
players, PvP, whitelist, view and simulation distance, spawn protection, flight, hardcore,
plus any other `key=value`), the **whitelisted players** and **operators** (names are
checked against Mojang), and a pack's **run.sh** and **user_jvm_args.txt**. They start from
what the saved world has (read from an upload, or recorded on every stop). Only what you
change is kept, and it's written over the world's files before every start, so a running
server picks it up on its next start. "Use the pack's file" puts a file back to the pack's.

With your own start command, set the Java version the server jar needs (Paper and vanilla
26.x need Java 25). A `run.sh` at the top of the world zip is made executable, so `./run.sh`
works as the start command.

**Admin → Servers → Log** shows what the VPS and Minecraft printed, live while it starts or
runs, and still there after the VPS is deleted (14 days). If a server never comes online, the
app pulls the last log lines before deleting the VPS and names the likely cause (EULA, Java
version, memory, a missing jar…) in the error.

The VPS boots and installs Java (cloud-init). The app then logs in over SSH, downloads the
server's current world archive straight from world storage onto the VPS, checks its size and
SHA-256, unpacks it into the server folder (a zip holding a single folder, like most modpack
server packs, is unpacked from inside that folder) and starts Minecraft. A server with no
saved world starts with a new one. If the download or the check fails, the start fails and
the VPS is deleted.

### The firewall

Right before Minecraft starts, the VPS's own firewall (ufw) goes on: Minecraft's port is open to
everyone, SSH only to the address the app logs in from, and nothing else comes in. A mod that
needs its own port (voice chat, a web map) gets it under **Extra open ports** on the server's
edit page, from the next start. The app then logs in once more; if it can't, the firewall goes
off by itself after three minutes and the server's log says so.

Moving the app to another machine, or giving it another address? Stop every server first: a
running VPS only accepts SSH from the old address, so the app couldn't save and stop it.

### When Minecraft crashes

systemd restarts Minecraft 10 seconds after any exit, a crash or a clean one (`Restart=always`).
The watchdog pings every online server each minute. From the second missed ping in a row the
card says **Not responding** instead of Online; after the third, the app asks systemd over SSH:
not running → it starts it; restarting or still loading (10 minutes, 20 for modpacks) → it
waits and the card says **Restarting Minecraft**; running a while but its port dead or silent →
`systemctl restart` (SIGTERM first, so it saves if it can). If the VPS says Minecraft is
listening but the app can't reach it, that's the network, and nothing is restarted. No idle
stop happens while it's coming back, and the idle countdown starts over once it answers. Three
restarts (systemd's or the app's) within 30 minutes stop the server, saving the world, with an
alert. Every step the app takes is a line in the server's log (`[app]`).

The log (the card's **Live log** link, or Admin → Servers → Log) follows a running server
within a few seconds, highlights errors and warnings, and can be filtered or cut down to
errors and warnings only.

### How a stop works

After a server's idle minutes with nobody on (default 15, set per server; boot time doesn't
count), the watchdog runs `systemctl stop` on the VPS over SSH. That saves the world. When
systemd reports a clean stop, the VPS zips the server folder, uploads it to world storage,
downloads it again and compares the SHA-256, and the app checks the size on storage. Only
then does it become the server's current world (the newest 3 are kept) and the VPS is deleted. If any step fails, the VPS is **kept**
(it still costs money), an alert goes out, and the watchdog retries every 10 minutes.
Admin → Servers shows the error, with Retry stop or Delete without saving. Admins and the
person who started a server can also stop it by hand.

A server can have a maximum uptime too (empty by default). That many hours after it came
online it's saved and stopped the same way, also with players on. Its card shows the time, and
admins get an alert an hour before.

## Development

Requires PHP 8.3+, Composer and Node 24.

```bash
composer install
npm ci
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate
php artisan app:create-admin     # the first admin account
npm run build
composer run dev                 # app + Vite at http://localhost:8000
```

Checks (the same as CI):

```bash
vendor/bin/pint --test
vendor/bin/phpstan analyse --memory-limit=1G
npm run check
npm run types:check
php artisan test
npm run test:e2e                 # Playwright, on a throwaway SQLite file
```

## Licence

MIT. See [LICENSE](LICENSE).
