<?php

namespace App\Servers;

use App\Minecraft\InstallPlan;
use App\Minecraft\Packs\PackPlan;
use App\Minecraft\Software;
use App\Models\Server;
use App\Models\ServerFileChange;
use App\Models\WorldArchive;
use App\WorldStorage\ArchiveFormat;
use App\WorldStorage\S3Upload;
use App\WorldStorage\StorageSettings;
use InvalidArgumentException;

/**
 * The scripts that move a world between the VPS and world storage (#5288), run as root over
 * SSH, so worlds go straight between the two and never through the app's own server.
 *
 *   prepare: wait for cloud-init, download the current archive, check its size and SHA-256,
 *            unpack it into the server folder, start Minecraft.
 *   save:    (Minecraft already stopped) end whatever its user still runs, zip the server
 *            folder as that user (#7205), upload it as `<path>.part`,
 *            download it again and compare the SHA-256, then rename it to `<path>`.
 *
 * The storage password or key only reaches the VPS while Minecraft isn't running: before the
 * first start and after the stop. It goes over SFTP into /root/.mvm (0600, the minecraft user
 * can't read /root) and the script deletes it when it ends. It's never in a command line,
 * so it never shows up in `ps`. SFTP pins the host key saved in Admin → World storage
 * (StrictHostKeyChecking); FTPS checks the server's certificate.
 *
 * Every value that ends up in a script was pattern-checked when it was saved, and is checked
 * again here; each is single-quoted on top of that.
 */
class WorldSync
{
    public const DIR = '/root/.mvm';

    // prepare.sh writes to a file the log shipper sends while it runs (#6574); the app gets it all
    // at the end. Another one's (75, busy) is left alone.
    public const PREPARE_COMMAND = 'sh '.self::DIR.'/prepare.sh; c=$?; if [ $c != 75 ]; then cat '.RunLog::DIR.'/prepare.log 2>/dev/null; fi; exit $c';

    public const SAVE_COMMAND = 'sh '.self::DIR.'/save.sh';

    /** prepare.sh/save.sh exit with this when another one still holds the lock: try again later. */
    public const EXIT_BUSY = 75;

    // An archive path: `<slug>/<file>.zip`, as Archives::newPath() makes them, or
    // `<slug>/import/<file>.zip` for an import (#6092, Archives::IMPORT_NAME_PATTERN).
    public const ARCHIVE_PATH_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*\/(?:import\/)?[A-Za-z0-9._-]+\.(?:zip|tar\.gz|tgz)$/D';

    /**
     * The files PrepareServerRun puts on the VPS: the script, and the storage login when a
     * world has to be downloaded.
     *
     * @param  bool  $upgrade  put $install on top of the saved world: a version update (#6115), or
     *                         under it, in an empty folder: a modpack update (#7095)
     * @param  bool  $closed  nobody can join: "Update now" starts Minecraft with its port shut
     * @param  list<ServerFileChange>  $changes  the file manager's pending changes (#6116), for a saved world
     * @param  array<int, string>  $changeUrls  S3: a pre-signed link per uploaded change
     * @return array<string, array{0: string, 1: int}> remote path => [contents, mode]
     */
    public static function prepareFiles(Server $server, ?WorldArchive $archive, ?StorageSettings $storage, ?string $downloadUrl = null, InstallPlan|PackPlan|null $install = null, bool $upgrade = false, bool $closed = false, array $changes = [], array $changeUrls = []): array
    {
        self::checkSlug($server);

        if ($changes !== [] && $archive === null) {
            throw new InvalidArgumentException('File changes need a saved world to go on (#6116).');
        }

        if ($upgrade && ($archive === null || $install === null)) {
            throw new InvalidArgumentException('An update needs a saved world and the version to put on it (#6115).');
        }

        if ($archive !== null && $install !== null && ! $upgrade) {
            throw new InvalidArgumentException('A server with a saved world is never installed over (#5351).');
        }

        if ($upgrade && $install instanceof PackPlan) {
            // The admin's start files were for the old pack: its run.sh even names a loader version.
            $server = clone $server;
            $server->run_sh = null;
            $server->user_jvm_args = null;
        }

        // The admin's server.properties / whitelist / ops / run.sh changes (#5377).
        $files = [self::DIR.'/prepare.sh' => [self::prepareScript($server, $archive, $storage, $install, $closed, $changes), 0700]]
            + ServerFiles::overrideFiles($server)
            + FileChanges::files($changes, $changeUrls);

        if ($install instanceof PackPlan && $install->files !== []) {
            // A Modrinth pack's index (#5352): one `<sha512> <url> <path>` line per file.
            $files[self::DIR.'/mrfiles'] = [$install->filesList(), 0600];
        }

        if ($archive !== null) {
            if ($storage === null) {
                throw new InvalidArgumentException('Downloading a world needs the storage settings.');
            }

            if ($storage->isS3()) {
                // S3 (#5347): only a pre-signed link for this one archive, no keys.
                if ($downloadUrl === null) {
                    throw new InvalidArgumentException('Downloading a world from S3 needs a pre-signed link.');
                }

                return $files + [self::DIR.'/get.conf' => [self::curlUrl($downloadUrl), 0600]];
            }

            $files += self::loginFiles($storage);
        }

        return $files;
    }

    /**
     * The files StopServerRun puts on the VPS before SAVE_COMMAND.
     *
     * @param  Software|null  $running  what the run changed the server to (#6553), null = its own software
     * @return array<string, array{0: string, 1: int}>
     */
    public static function saveFiles(Server $server, StorageSettings $storage, ?S3Upload $upload = null, ?Software $running = null): array
    {
        self::checkSlug($server);
        $running ??= $server->software;

        if ($storage->isS3()) {
            if ($upload === null || $upload->partUrls === []) {
                throw new InvalidArgumentException('Saving a world to S3 needs a started upload.');
            }

            self::checkStorage($storage);

            return [
                self::DIR.'/save.sh' => [self::s3SaveScript($server, $upload, $running), 0700],
                // One curl config line per part, so the script copies line n into a file.
                self::DIR.'/parts' => [implode('', array_map(self::curlUrl(...), $upload->partUrls)), 0600],
                self::DIR.'/complete.conf' => [self::curlUrl($upload->completeUrl), 0600],
                self::DIR.'/get.conf' => [self::curlUrl($upload->readBackUrl), 0600],
            ];
        }

        return [self::DIR.'/save.sh' => [self::saveScript($server, $storage, $running), 0700]] + self::loginFiles($storage);
    }

    /**
     * What StopServerRun runs: the save script with the archive path it should write.
     */
    public static function saveCommand(Server $server, string $archivePath): string
    {
        self::checkSlug($server);

        if (preg_match(self::ARCHIVE_PATH_PATTERN, $archivePath) !== 1 || ! str_starts_with($archivePath, $server->slug.'/')) {
            throw new InvalidArgumentException("Refusing archive path [{$archivePath}].");
        }

        return self::SAVE_COMMAND.' '.self::quote($archivePath);
    }

    /**
     * Read what save.sh printed: the archive's size and SHA-256, or that the folder was empty.
     *
     * @return array{size: int, sha256: string, files: array<string, string>}|null null when there was nothing to save
     *
     * @throws InvalidArgumentException when the output has neither
     */
    public static function parseSaveOutput(string $output): ?array
    {
        if (preg_match('/^size=(\d+) sha256=([0-9a-f]{64})$/m', $output, $m) === 1) {
            return ['size' => (int) $m[1], 'sha256' => $m[2], 'files' => ServerFiles::fromSaveOutput($output)];
        }

        if (preg_match('/^empty=1$/m', $output) === 1) {
            return null;
        }

        throw new InvalidArgumentException('The save script ended without saying what it saved.');
    }

    /**
     * check_zip <zip> <what> [own]: the same rules as a world upload (ZipInspector), for server
     * packs, .mrpacks and, since #5527, saved worlds: nothing outside the folder, no symlinks.
     */
    private static function checkZipFunction(): string
    {
        return <<<'SH'
            check_zip() {
                if ! unzip -tqq "$1" >/dev/null 2>&1; then echo "$2 isn't a readable zip file."; exit 27; fi
                # "own": the app's own save. Linux made it, so there a backslash or C: is only an odd name.
                case "${3:-}" in own) rule='^/|(^|/)\.\.(/|$)' ;; *) rule='^/|^[A-Za-z]:|\\|(^|/)\.\.(/|$)' ;; esac
                bad=$(zipinfo -1 "$1" | grep -E "$rule" | head -n 1 || true)
                if [ -n "$bad" ]; then echo "$2 has an entry that would unpack outside the server folder: not unpacking it."; exit 27; fi
                if zipinfo "$1" | grep -q '^l'; then echo "$2 holds a symbolic link, which isn't allowed: not unpacking it."; exit 27; fi
            }
            # check_tar <tar.gz> <what>: the same rules for a tar.gz world (App\WorldStorage\TarGz):
            # nothing outside the folder, and only plain files and folders (no links, devices).
            check_tar() {
                if ! tar -tzf "$1" > "$M/work/names" 2>/dev/null; then echo "$2 isn't a readable tar.gz file."; exit 27; fi
                bad=$(grep -E '^/|^[A-Za-z]:|\\|(^|/)\.\.(/|$)' "$M/work/names" | head -n 1 || true)
                if [ -n "$bad" ]; then echo "$2 has an entry that would unpack outside the server folder: not unpacking it."; exit 27; fi
                if ! [ -s "$M/work/names" ]; then echo "$2 is empty."; exit 27; fi
                if tar -tvzf "$1" 2>/dev/null | grep -qv '^[-d]'; then echo "$2 holds a link or a special file, which isn't allowed: not unpacking it."; exit 27; fi
                rm -f "$M/work/names"
            }

            SH;
    }

    /**
     * drop_windows_names <folder>: a mod with a Windows path in its config makes a folder that is
     * really called "C:\Users\...". The unpacking rules refuse such names, so one in a save kept
     * the server from ever starting again (#7102). Each one removed is named in the log.
     */
    private static function windowsNamesFunction(): string
    {
        return <<<'SH'
            drop_windows_names() {
                ${AS-} find "$1" -mindepth 1 \( -name '*\\*' -o -path "$1/[A-Za-z]:*" \) -prune -exec sh -c '
                    for item; do
                        printf "Left out %s: a mod made it from a Windows path.\n" "${item##*/}"
                        rm -rf "$item"
                    done' sh {} +
            }

            SH;
    }

    /** Minecraft's port (config minecraft.port); unit tests build the scripts without the app. */
    private static function minecraftPort(): int
    {
        return app()->bound('config') ? (int) config('minecraft.port') : 25565;
    }

    /**
     * prepare.sh, once the world or install is in place (#5527): root writes eula.txt,
     * server.properties, user_jvm_args.txt and the rest next, so no symbolic link may be left
     * in the folder for it to write through (a mod or installer could make one). Each one
     * removed is named in the log.
     */
    public static function unlinkScript(): string
    {
        return <<<'SH'
            # No symbolic links in the server folder: root writes files there next (#5527).
            find "$DIR" -type l > "$M/work/links"
            while IFS= read -r link; do
                echo "Removed the symbolic link ${link#"$DIR"/}: links aren't allowed in the server folder."
                rm -f "$link"
            done < "$M/work/links"
            rm -f "$M/work/links"

            SH;
    }

    /**
     * server_files <fabric 0|1>: the files in versions/, libraries/ and cache/ that the server in
     * $DIR runs on (#6555, #6657), one path per line. Mojang's and Paper's jars list what they unpack there;
     * Paper also unpacks Mojang's own jar, which it keeps in cache/; Fabric's launcher names its
     * libraries in its manifest. Fails when a list can't be read, so nothing is guessed.
     */
    private static function serverFilesFunction(): string
    {
        return <<<'SH'
            bundled() {
                ${AS-} unzip -p "$1" META-INF/versions.list 2>/dev/null | tr -d '\r' | awk -F '\t' 'NF >= 3 { print "versions/" $3; n = 1 } END { exit !n }' || return 1
                ${AS-} unzip -p "$1" META-INF/libraries.list 2>/dev/null | tr -d '\r' | awk -F '\t' 'NF >= 3 { print "libraries/" $3; n = 1 } END { exit !n }' || return 1
            }
            server_files() {
                bundled "$DIR/server.jar" || return 1
                base=$(${AS-} unzip -p "$DIR/server.jar" META-INF/download-context 2>/dev/null | tr -d '\r' | awk -F '\t' 'NF >= 3 { print $3; exit }')
                if [ -n "$base" ]; then
                    case "$base" in */*) return 1 ;; esac
                    bundled "$DIR/cache/$base" || return 1
                    echo "cache/$base"
                fi
                if [ "$1" = 1 ]; then
                    # A long manifest line goes on in the next one, after a space.
                    ${AS-} unzip -p "$DIR/fabric-server-launch.jar" META-INF/MANIFEST.MF 2>/dev/null | tr -d '\r' \
                        | awk '/^ / { line = line substr($0, 2); next } { print line; line = $0 } END { print line }' \
                        | sed -n 's/^Class-Path: //p' | tr ' ' '\n' | awk '/^libraries\// { print; n = 1 } END { exit !n }' || return 1
                fi
            }

            SH;
    }

    /**
     * prepare.sh, before an update's jar goes over the old one (#6555): note what the old
     * version runs on. save.sh compares it once the new version has reached "Done".
     */
    private static function noteOldFilesScript(Software $old): string
    {
        return "# What the old version runs on, for the clean-up in save.sh (#6555).\n"
            .self::serverFilesFunction()
            .'if ! server_files '.($old === Software::Fabric ? '1' : '0').<<<'SH'
             > "$M/old-files"; then rm -f "$M/old-files"; fi

            SH;
    }

    /**
     * save.sh after an update (#6555): remove the files only the old version ran on, so they
     * don't add up in every save. Only names the old jars listed, only in versions/,
     * libraries/ and Paper's cache/mojang_*.jar (#6657); a library a plugin asked for isn't on that list and stays. An update is only
     * ever saved after "Done", and the archive from before it isn't touched. Links are gone
     * from the folder by now. Nothing here may stop a save.
     */
    private static function oldFilesStep(Software $running): string
    {
        return self::serverFilesFunction().'FABRIC='.($running === Software::Fabric ? '1' : '0')."\n".<<<'SH'
            drop_old_files() {
                if ! server_files "$FABRIC" > "$M/work/new-files"; then
                    echo "Couldn't tell which files the new version uses: the old version's stay."
                    return 0
                fi
                removed=0
                while IFS= read -r file; do
                    case "$file" in *..*) continue ;; cache/*/*) continue ;; versions/?*|libraries/?*|cache/mojang_?*.jar) ;; *) continue ;; esac
                    if [ ! -f "$DIR/$file" ] || grep -Fxq -e "$file" "$M/work/new-files"; then continue; fi
                    ${AS-} rm -f "${DIR:?}/${file:?}" || continue
                    removed=$((removed + 1))
                    folder=$(dirname "$file")
                    while [ "$folder" != versions ] && [ "$folder" != libraries ] && [ "$folder" != . ]; do
                        ${AS-} rmdir "$DIR/$folder" 2>/dev/null || break
                        folder=$(dirname "$folder")
                    done
                done < "$M/old-files"
                echo "Removed $removed files only the old version used."
            }
            if [ -f "$M/old-files" ]; then
                drop_old_files || echo "Couldn't remove the old version's files: they stay in the save."
                rm -f "$M/work/new-files"
            fi

            SH;
    }

    /**
     * save.sh's zip step: symbolic links are left out of the save (#5527), each named in the
     * output, since a restore refuses them. `-y` stays so zip never follows one. After an
     * update the old version's files go first (oldFilesStep()).
     */
    private static function zipStep(Software $running): string
    {
        return self::handOverScript().self::windowsNamesFunction()."drop_windows_names \"\$DIR\" || true\n".<<<'SH'
            ${AS-} find "$DIR" -type l > "$M/work/links"
            while IFS= read -r link; do
                echo "Not saving the symbolic link ${link#"$DIR"/}."
                ${AS-} rm -f "$link"
            done < "$M/work/links"
            rm -f "$M/work/links"

            SH
            .(in_array($running, Software::versioned(), true) ? self::oldFilesStep($running) : '')
            .<<<'SH'
            # Zipped as the minecraft user, which can't write in $M: in a folder of its own first.
            box=$(mktemp -d /var/tmp/mvm-save.XXXXXXXX)
            chown minecraft "$box"
            ${AS-} sh -c 'cd "$1" && exec zip -q -r -y "$2" .' sh "$DIR" "$box/save.zip"
            mv "$box/save.zip" "$M/work/save.zip"
            rm -rf "${box:?}"

            SH;
    }

    /**
     * save.sh, before anything else in the folder (#7205): the unit has stopped, but a process a
     * mod or start script left behind may not have. It's ended, or there's no save. From here on
     * every command that reads or changes the folder runs as the minecraft user ($AS), so a save
     * only ever holds what that user can read. What an admin put there as root becomes that
     * user's first, so it's saved as before.
     */
    private static function handOverScript(): string
    {
        return <<<'SH'
            # Nothing of the minecraft user may still run (#7205).
            cd /
            for tool in runuser pkill; do
                if ! command -v "$tool" >/dev/null 2>&1; then echo "$tool isn't installed on the VPS."; exit 20; fi
            done
            left=0
            for try in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19 20; do
                left=0
                pkill -KILL -u minecraft || left=$?
                if [ "$left" != 0 ]; then break; fi
                sleep 1
            done
            # 1: nothing is running any more.
            if [ "$left" != 1 ]; then echo "Something of the minecraft user is still running: not saving the world meanwhile."; exit 36; fi
            find "$DIR" ! -user minecraft \( -type d -o -links 1 \) -exec chown -h minecraft:minecraft {} +
            find "$DIR" ! -user minecraft > "$M/work/others"
            while IFS= read -r other; do
                echo "Not saving ${other#"$DIR"/}: it's another user's file."
                rm -f "$other"
            done < "$M/work/others"
            rm -f "$M/work/others"
            AS='runuser -u minecraft --'
            # A mod can leave a file without any permissions; its owner has to be able to read it.
            $AS chmod -R u+rwX "$DIR" || true

            SH;
    }

    /**
     * prepare.sh, before any program runs as the minecraft user (#7205): the cloud's own data
     * about the VPS (169.254.169.254) is for root. The unit refuses the address by itself too, so
     * a VPS without the firewall tool still starts, and says so.
     */
    private static function cloudDataScript(): string
    {
        return <<<'SH'
            # The cloud's own data about this VPS is for root only (#7205).
            cloud_data() { iptables "$1" OUTPUT -d 169.254.169.254 -m owner --uid-owner minecraft -j REJECT; }
            if ! cloud_data -C >/dev/null 2>&1 && ! cloud_data -I; then
                echo "Couldn't add the firewall rule for the cloud's own data; the Minecraft service still can't reach it."
            fi

            SH;
    }

    /** save.sh: the files admins edit in the app, as saved (#5377, ServerFiles). */
    private static function savedFilesStep(): string
    {
        return <<<'SH'
            # The files admins edit in the app, as saved (#5377, ServerFiles).
            for name in server.properties run.sh user_jvm_args.txt whitelist.json ops.json; do
                if [ -f "$DIR/$name" ] && [ ! -L "$DIR/$name" ] && [ "$(stat -c %s "$DIR/$name")" -le 65536 ]; then
                    echo "mvmfile $name $(${AS-} base64 -w 0 "$DIR/$name")"
                fi
            done

            SH;
    }

    /**
     * A fresh install (#5351): download each file, check it against the hash its source
     * published, and for Fabric run the installer in the server folder (it fetches the
     * loader's libraries from Fabric's Maven and writes fabric-server-launch.jar). The URLs,
     * names, hashes and versions were all checked by Download / InstallPlan.
     *
     * $upgrade (#6115): the same on top of the saved world. Only those files change: server.jar,
     * or Fabric's launcher and libraries. The world, configs, plugins and mods stay.
     */
    private static function installScript(InstallPlan $install, bool $upgrade = false): string
    {
        $script = ($upgrade
                ? "# Update the saved world's server to {$install->description} (#6115).\n"
                : "# No saved world yet: install {$install->description} (#5351).\n")
            .'echo '.self::quote(($upgrade ? 'Updating to' : 'Installing')." {$install->description}")."\n"
            .<<<'SH'
            for tool in curl sha1sum sha256sum; do
                if ! command -v "$tool" >/dev/null 2>&1; then echo "$tool isn't installed on the VPS."; exit 20; fi
            done
            get() {
                if ! curl -fsSL --proto '=https' --retry 3 --retry-delay 5 --connect-timeout 20 -o "$2" "$1"; then
                    echo "Couldn't download $1."
                    exit 23
                fi
                sum=$("${3}sum" "$2" | cut -d " " -f 1)
                if [ "$sum" != "$4" ]; then
                    echo "$(basename "$2") doesn't match the $3 its source published: not installing it."
                    rm -f "$2"
                    exit 24
                fi
            }

            SH;

        foreach ($install->downloads as $download) {
            $target = ($download->intoServerFolder ? '"$DIR"/' : '"$M/work"/').$download->file;
            $script .= 'get '.self::quote($download->url).' '.$target.' '.$download->algorithm.' '.self::quote($download->hash)."\n";
        }

        if ($install->software === Software::Fabric) {
            $installer = $install->installer();

            $script .= self::installerFunction().'echo '.self::quote("Running the Fabric installer (loader {$install->fabricLoader})")."\n"
                .'if ! run_installer "$M/work/'.$installer?->file.'" server -mcversion '.self::quote($install->version)
                .' -loader '.self::quote((string) $install->fabricLoader).' -dir "$DIR"; then echo "The Fabric installer failed."; exit 25; fi'."\n"
                .'if [ ! -f "$DIR/fabric-server-launch.jar" ]; then echo "The Fabric installer wrote no fabric-server-launch.jar."; exit 25; fi'."\n";
        }

        return $script."\n";
    }

    /**
     * run_installer <jar> <arguments…> (#7193): a loader's installer, in the server folder. It is
     * somebody else's program, so it runs as the minecraft user, like the server, and never as
     * root: it can't read /root/.mvm, where the storage login comes later. The jar goes to a
     * folder that user can read but not change. Afterwards nothing it started may still run, and
     * its symbolic links go, before root writes in the folder again.
     */
    public static function installerFunction(): string
    {
        return <<<'SH'
            for tool in runuser pkill; do
                if ! command -v "$tool" >/dev/null 2>&1; then echo "$tool isn't installed on the VPS."; exit 20; fi
            done
            run_installer() {
                box=$(mktemp -d /tmp/mvm-installer.XXXXXXXX) || return 1
                cp "$1" "$box/installer.jar" || return 1
                shift
                chmod 0755 "$box" && chmod 0644 "$box/installer.jar" || return 1
                # A zip can store entries with no permissions at all.
                chmod -R u+rwX "$DIR" && chown -R minecraft:minecraft "$DIR" || return 1
                done=0
                (cd "$DIR" && runuser -u minecraft -- java -jar "$box/installer.jar" "$@") || done=1
                pkill -KILL -u minecraft || true
                rm -rf "${box:?}"
                find "$DIR" -type l -exec rm -f {} + || return 1
                return "$done"
            }

            SH;
    }

    /**
     * A modpack install (#5352), see PackPlan. Exits: 23 download failed, 24 hash differs,
     * 25 an installer failed, 26 no way to start the pack found, 27 the zip isn't safe.
     */
    private static function packScript(PackPlan $plan, bool $upgrade = false): string
    {
        $script = ($upgrade
                ? "# Install {$plan->description} in the empty folder (#7095).\n"
                : "# No saved world yet: install {$plan->description} (#5352).\n")
            .self::installerFunction()
            .'echo '.self::quote(($upgrade ? 'Updating to' : 'Installing')." {$plan->description}")."\n"
            .<<<'SH'
            for tool in curl sha256sum sha512sum zipinfo; do
                if ! command -v "$tool" >/dev/null 2>&1; then echo "$tool isn't installed on the VPS."; exit 20; fi
            done
            dl() { curl -fsSL --globoff --proto '=https' --proto-redir '=https' --retry 3 --retry-delay 5 --connect-timeout 20 -o "$2" "$1"; }
            get() {
                if ! dl "$1" "$2"; then echo "Couldn't download $1."; exit 23; fi
                sum=$("${3}sum" "$2" | cut -d " " -f 1)
                if [ "$sum" != "$4" ]; then
                    echo "$(basename "$2") doesn't match the $3 its source published: not installing it."
                    rm -f "$2"
                    exit 24
                fi
            }

            SH;

        if ($plan->software === Software::PackUrl) {
            $script .= 'U='.self::quote((string) $plan->packUrl)."\nWANT=".self::quote((string) $plan->packSha256)."\n"
                .<<<'SH'
                if ! dl "$U" "$M/work/pack.zip"; then echo "Couldn't download the server pack."; exit 23; fi
                # No hash is published for a server-pack URL, so the log keeps what was installed.
                sum=$(sha256sum "$M/work/pack.zip" | cut -d " " -f 1)
                echo "Server pack: $(stat -c %s "$M/work/pack.zip") bytes, SHA-256 $sum"
                if [ -n "$WANT" ] && [ "$sum" != "$WANT" ]; then echo "The server pack doesn't match the SHA-256 on the server's page: not installing it."; exit 24; fi
                check_zip "$M/work/pack.zip" "The server pack"
                mkdir "$M/work/unpack"
                unzip -q "$M/work/pack.zip" -d "$M/work/unpack"
                rm -f "$M/work/pack.zip"
                src="$M/work/unpack"
                # A zip holding one folder: use what's inside it.
                if [ "$(ls -A "$src" | wc -l)" = 1 ]; then
                    only=$(ls -A "$src")
                    if [ -d "$src/$only" ] && [ ! -L "$src/$only" ]; then src="$src/$only"; fi
                fi
                cp -a "$src/." "$DIR/"
                rm -rf "$M/work/unpack"

                SH;
            $script .= self::packLoaderScript();
        } else {
            $mrpack = $plan->mrpack;
            $loader = $plan->loader;

            if ($mrpack === null || $loader === null) {
                throw new InvalidArgumentException('A Modrinth install needs the .mrpack and its loader.');
            }

            $script .= 'get '.self::quote($mrpack->url).' "$M/work/pack.mrpack" sha512 '.self::quote($mrpack->hash)."\n"
                .<<<'SH'
                check_zip "$M/work/pack.mrpack" "The .mrpack"
                n=0
                if [ -f "$M/mrfiles" ]; then
                    while IFS=' ' read -r sha url path; do
                        [ -n "$path" ] || continue
                        case "$path" in /*|*..*) echo "Refusing $path from the pack's index."; exit 27 ;; esac
                        mkdir -p "$(dirname "$DIR/$path")"
                        if ! dl "$url" "$DIR/$path"; then echo "Couldn't download $path."; exit 23; fi
                        sum=$(sha512sum "$DIR/$path" | cut -d " " -f 1)
                        if [ "$sum" != "$sha" ]; then echo "$path doesn't match the SHA-512 in the pack's index: not installing it."; rm -f "$DIR/$path"; exit 24; fi
                        n=$((n + 1))
                    done < "$M/mrfiles"
                fi
                echo "Downloaded $n files from the pack's index."
                mkdir "$M/work/mr"
                unzip -q "$M/work/pack.mrpack" -d "$M/work/mr"
                # Modrinth's format: overrides/ first, then server-overrides/ on top.
                for o in overrides server-overrides; do
                    if [ -d "$M/work/mr/$o" ]; then cp -a "$M/work/mr/$o/." "$DIR/"; fi
                done
                rm -rf "$M/work/mr" "$M/work/pack.mrpack"

                SH;

            foreach ($loader->downloads as $download) {
                $target = ($download->intoServerFolder ? '"$DIR"/' : '"$M/work"/').$download->file;
                $script .= 'get '.self::quote($download->url).' '.$target.' '.$download->algorithm.' '.self::quote($download->hash)."\n";
            }

            $installer = '"$M/work/'.$loader->installer()?->file.'"';
            $mc = self::quote($loader->minecraftVersion);
            $version = self::quote($loader->loaderVersion);

            $script .= 'echo '.self::quote("Installing {$loader->label()}")."\n".match ($loader->loader) {
                'fabric' => "if ! run_installer {$installer} server -mcversion {$mc} -loader {$version} -dir \"\$DIR\"; then echo \"The Fabric installer failed.\"; exit 25; fi\n",
                'quilt' => "if ! run_installer {$installer} install server {$mc} {$version} --install-dir=\"\$DIR\"; then echo \"The Quilt installer failed.\"; exit 25; fi\n",
                default => "if ! run_installer {$installer} --installServer; then echo \"The {$loader->label()} installer failed.\"; exit 25; fi\n",
            };
        }

        return $script.self::launchScript();
    }

    /**
     * A server pack with no libraries/ yet (#5352) gets its Forge/NeoForge installed here; the
     * pack's own start script never runs (it restarts the server forever, and as root).
     *
     *   1. The version in the name of a top-level neoforge-*-installer.jar / forge-*-installer.jar
     *      (All the Mods 10). The pack's own jar never runs (#7193): nothing says who made it.
     *   2. Else the version the pack's start script would download (ATM10 To the Sky's run.sh:
     *      NEOFORGE_VERSION=21.1.250), or ServerPackCreator's variables.txt (MODLOADER,
     *      MODLOADER_VERSION, MINECRAFT_VERSION). Top-level *.sh, variables.txt and an
     *      admin's run.sh from the server page are read as text, never run.
     *
     * Either way the installer comes from the loader's Maven with the .sha256 published next to
     * it (ModLoaders). Uses dl/get from packScript and installerFunction(). Public for the test
     * that runs it with a real sh.
     */
    public static function packLoaderScript(): string
    {
        return <<<'SH'
            if [ ! -d "$DIR/libraries" ]; then
                inst=$(find "$DIR" -maxdepth 1 -type f \( -name 'neoforge-*-installer.jar' -o -name 'forge-*-installer.jar' \) | sort | tail -n 1)
                loader=""
                ver=""
                if [ -n "$inst" ]; then
                    name=$(basename "$inst")
                    loader=${name%%-*}
                    ver=${name#*-}
                    ver=${ver%-installer.jar}
                    case "$ver" in
                        [0-9]*) ;;
                        *) ver="" ;;
                    esac
                    case "$ver" in *[!A-Za-z0-9.+-]*) ver="" ;; esac
                    if [ -z "$ver" ]; then
                        echo "Can't read the loader's version from the pack's $name, and an installer from a pack is never run. Rename it in the zip (neoforge-21.1.250-installer.jar, forge-1.20.1-47.4.0-installer.jar)."
                        exit 25
                    fi
                    found="The pack ships an installer for"
                else
                    # NAME=value lines (export/set, quotes and CRs allowed); values are letters, digits and . + - only.
                    packvar() {
                        for f in "$DIR"/*.sh "$DIR"/variables.txt "$M/files/run.sh"; do
                            if [ -f "$f" ] && [ ! -L "$f" ]; then cat "$f"; echo; fi
                        done | tr -d "\"'\r" | sed -nE "s/^[[:space:]]*((export|set)[[:space:]]+)?$1=([A-Za-z0-9][A-Za-z0-9.+-]*)[[:space:]]*$/\3/p" | head -n 1
                    }
                    found="The pack ships no installer but its start script names"
                    mc=$(packvar MINECRAFT_VERSION)
                    [ -n "$mc" ] || mc=$(packvar MC_VERSION)
                    if [ -n "$(packvar NEOFORGE_VERSION)" ]; then
                        loader=neoforge
                        ver=$(packvar NEOFORGE_VERSION)
                    elif [ -n "$(packvar FORGE_VERSION)" ]; then
                        loader=forge
                        ver=$(packvar FORGE_VERSION)
                    else
                        case "$(packvar MODLOADER | tr 'A-Z' 'a-z')" in
                            neoforge) loader=neoforge; ver=$(packvar MODLOADER_VERSION) ;;
                            forge) loader=forge; ver=$(packvar MODLOADER_VERSION) ;;
                        esac
                    fi
                    # Forge's Maven names versions <minecraft>-<forge>.
                    if [ "$loader" = forge ] && [ -n "$ver" ]; then
                        case "$ver" in
                            *-*) ;;
                            *) if [ -n "$mc" ]; then ver="$mc-$ver"; else ver=""; fi ;;
                        esac
                    fi
                    case "$ver" in
                        [0-9]*) ;;
                        *) ver="" ;;
                    esac
                fi
                if [ -n "$loader" ] && [ -n "$ver" ]; then
                    if [ "$loader" = neoforge ]; then
                        name="NeoForge $ver"
                        url="https://maven.neoforged.net/releases/net/neoforged/neoforge/$ver/neoforge-$ver-installer.jar"
                    else
                        name="Forge $ver"
                        url="https://maven.minecraftforge.net/net/minecraftforge/forge/$ver/forge-$ver-installer.jar"
                    fi
                    echo "$found $name: downloading it from the loader's own site."
                    if ! dl "$url.sha256" "$M/work/installer.sha256"; then echo "Couldn't download $url.sha256 (is $name a real version?)."; exit 23; fi
                    want=$(head -c 64 "$M/work/installer.sha256" | tr 'A-F' 'a-f')
                    case "$want" in
                        *[!0-9a-f]*|"") echo "$url.sha256 isn't a SHA-256."; exit 23 ;;
                    esac
                    if [ "${#want}" != 64 ]; then echo "$url.sha256 isn't a SHA-256."; exit 23; fi
                    get "$url" "$M/work/loader-installer.jar" sha256 "$want"
                    echo "Running the $name installer"
                    if ! run_installer "$M/work/loader-installer.jar" --installServer; then echo "The $name installer failed."; exit 25; fi
                fi
            fi

            SH;
    }

    /**
     * Writes mvm-launch.sh (#5352): Java straight away, never a pack's own restart loop. A
     * Forge/NeoForge install's unix_args.txt first, then a Fabric/Quilt launcher, then a
     * plain server.jar. Public for the test that runs it with a real sh.
     */
    public static function launchScript(): string
    {
        return <<<'SH'
            args=$(cd "$DIR" && find libraries/net/neoforged/neoforge libraries/net/minecraftforge/forge -name unix_args.txt 2>/dev/null | sort -V | tail -n 1)
            if [ -n "$args" ]; then
                case "$args" in *[!A-Za-z0-9._/+-]*) echo "Refusing the loader's argument file $args."; exit 26 ;; esac
                launch="java @user_jvm_args.txt @$args nogui"
            elif [ -f "$DIR/fabric-server-launch.jar" ]; then
                launch="java @user_jvm_args.txt -jar fabric-server-launch.jar nogui"
            elif [ -f "$DIR/quilt-server-launch.jar" ]; then
                launch="java @user_jvm_args.txt -jar quilt-server-launch.jar nogui"
            elif [ -f "$DIR/server.jar" ]; then
                launch="java @user_jvm_args.txt -jar server.jar nogui"
            else
                echo "Couldn't find how to start this pack: no unix_args.txt from a Forge or NeoForge install, and no fabric-server-launch.jar, quilt-server-launch.jar or server.jar. A pack whose start script downloads its loader needs a NEOFORGE_VERSION= or FORGE_VERSION= line (MINECRAFT_VERSION= too for Forge) in a top-level .sh file or the server page's run.sh."
                exit 26
            fi
            printf '#!/bin/sh\n# Written by Minecraft VPS Manager (#5352) when it installed this pack.\nexec %s "$@"\n' "$launch" > "$DIR/mvm-launch.sh"
            echo "Starts with: $launch"

            SH;
    }

    /**
     * A modpack's memory (#5352), on every start: -Xms/-Xmx from the server type's RAM go
     * into user_jvm_args.txt (the pack's own lines replaced, the rest kept), with a warning
     * in the log when the pack asks for more than the type leaves Java. An admin's own
     * user_jvm_args.txt (#5377) is copied over it afterwards and wins.
     */
    public static function heapScript(int $heapMb): string
    {
        return "HEAP={$heapMb}\n".<<<'SH'
            J="$DIR/user_jvm_args.txt"
            if [ -f "$J" ]; then
                asked=$(grep -E '^-Xmx[0-9]+[GgMm]$' "$J" | tail -n 1 | sed 's/^-Xmx//' || true)
                if [ -n "$asked" ]; then
                    num=${asked%?}
                    case "$asked" in *[Gg]) mb=$((num * 1024)) ;; *) mb=$num ;; esac
                    if [ "$mb" -gt "$HEAP" ]; then
                        echo "The pack asks for -Xmx$asked, but this server type leaves Java ${HEAP} MB: it may run out of memory. Pick a server type with more RAM."
                    fi
                fi
                grep -v -E '^-Xm[sx][0-9]' "$J" > "$M/work/jvm" || true
                rm -f "$J"
                cat "$M/work/jvm" > "$J"
                rm -f "$M/work/jvm"
            fi
            printf -- '-Xms%sM\n-Xmx%sM\n' "$HEAP" "$HEAP" >> "$J"
            echo "Java memory: ${HEAP} MB (from the server type)."

            SH;
    }

    /**
     * @param  list<ServerFileChange>  $changes
     */
    private static function prepareScript(Server $server, ?WorldArchive $archive, ?StorageSettings $storage, InstallPlan|PackPlan|null $install = null, bool $closed = false, array $changes = []): string
    {
        $fetch = match (true) {
            $install instanceof InstallPlan => ($archive !== null ? self::noteOldFilesScript($server->software) : '')
                .self::installScript($install, upgrade: $archive !== null)
                .($archive !== null && $server->software === Software::Paper && $install->software !== Software::Paper ? self::leavePaperScript() : ''),
            $install instanceof PackPlan && $archive !== null => self::setAsideScript().self::packScript($install, upgrade: true).self::carryOverScript(),
            $install instanceof PackPlan => self::packScript($install),
            default => '',
        };

        if ($archive !== null && $storage !== null) {
            if (preg_match(self::ARCHIVE_PATH_PATTERN, $archive->path) !== 1) {
                throw new InvalidArgumentException("Refusing archive path [{$archive->path}].");
            }

            if ($archive->sha256 !== null && preg_match('/^[0-9a-f]{64}$/D', $archive->sha256) !== 1) {
                throw new InvalidArgumentException('The archive has no valid SHA-256.');
            }

            $size = (string) $archive->size;
            $sha = $archive->sha256;
            // An import (#6092) has no hash yet: this start works it out and reports it
            // (`world_sha256=`), with the world's own files, for Archives::markChecked().
            $compare = $sha !== null
                ? "if [ \"\$sum\" != '{$sha}' ]; then echo \"The downloaded world doesn't match the saved one (SHA-256 differs).\"; exit 22; fi\n"
                : "echo \"world_sha256=\$sum\"\n";
            $report = $sha !== null ? '' : <<<'SH'
                for name in server.properties run.sh user_jvm_args.txt whitelist.json ops.json; do
                    if [ -f "$DIR/$name" ] && [ ! -L "$DIR/$name" ] && [ "$(stat -c %s "$DIR/$name")" -le 65536 ]; then
                        echo "mvmfile $name $(base64 -w 0 "$DIR/$name")"
                    fi
                done

                SH;
            // A tar.gz world (an upload or import) is unpacked with tar: as root, without the
            // archive's owners or modes, like unzip. The first stop saves the folder as a zip.
            $tar = ArchiveFormat::fromName($archive->path) === ArchiveFormat::TAR_GZ;
            $world = $tar ? '"$M/work/world.tgz"' : '"$M/work/world.zip"';
            $unpack = $tar
                ? "check_tar {$world} \"The saved world\"\nmkdir \"\$M/work/unpack\"\ntar -xzf {$world} -C \"\$M/work/unpack\" --no-same-owner --no-same-permissions\n"
                : ($archive->source === 'save' ? self::windowsNamesFunction() : '')
                    ."check_zip {$world} \"The saved world\"".($archive->source === 'save' ? ' own' : '')
                    ."\nmkdir \"\$M/work/unpack\"\nunzip -q {$world} -d \"\$M/work/unpack\"\n"
                    .($archive->source === 'save' ? "drop_windows_names \"\$M/work/unpack\"\n" : '');
            // An update's jar (#6115) goes in after the world, over the old one.
            $fetch = self::transferFunctions($storage)
                .'P='.self::quote($archive->path)."\n"
                ."fetch \"\$P\" {$world}\n"
                ."size=\$(stat -c %s {$world})\n\n"
                ."if [ \"\$size\" != '{$size}' ]; then echo \"The downloaded world is \$size bytes, but {$size} were saved.\"; exit 21; fi\n"
                ."sum=\$(sha256sum {$world} | cut -d \" \" -f 1)\n"
                .$compare
                ."# A saved world gets the upload rules too (#5527): saves from before then kept links.\n"
                .$unpack
                .<<<'SH'
                # Gone before the copy, so a big world needs two copies of disk, not three (#6092).
                rm -f "$M/work/world.zip" "$M/work/world.tgz"
                src="$M/work/unpack"
                # A zip holding one folder (most modpack server packs): use what's inside it.
                if [ "$(ls -A "$src" | wc -l)" = 1 ]; then
                    only=$(ls -A "$src")
                    if [ -d "$src/$only" ] && [ ! -L "$src/$only" ]; then src="$src/$only"; fi
                fi
                cp -a "$src/." "$DIR/"
                rm -rf "$M/work/unpack"

                SH
                .$report
                // Before an update's jar and the page's own settings, so those win (#6116).
                .FileChanges::script($changes, $storage)
                .$fetch;
        }

        return self::header($server, 'put the world in place and start Minecraft')
            .<<<'SH'
            L=/root/.mvm-log
            if [ -d "$L" ]; then rm -f "$L/prepare.pos"; exec > "$L/prepare.log" 2>&1; fi
            if systemctl is-active --quiet "$UNIT"; then echo "prepared (already running)"; exit 0; fi
            # The log shipper (#5367) goes first, so everything from here on is seen live: the
            # first boot's own setup too, which installs Java.
            if [ -f /root/.mvm-log/mvm-log-ship.service ]; then
                install -m 0644 /root/.mvm-log/mvm-log-ship.service /etc/systemd/system/mvm-log-ship.service
                systemctl daemon-reload
                systemctl restart mvm-log-ship.service || echo "The log shipper didn't start."
            fi
            # The first boot installs Java and the unit; wait for it to finish.
            echo "Waiting for the VPS's first-boot setup (it installs Java)."
            cloud-init status --wait >/dev/null 2>&1 || true
            echo "The first-boot setup is done."
            for tool in java unzip zipinfo; do
                if ! command -v "$tool" >/dev/null 2>&1; then
                    echo "$tool isn't installed: the VPS's first-boot setup (cloud-init) didn't finish."
                    exit 20
                fi
            done
            rm -rf "$M/work"
            mkdir -p "$M/work" "$DIR"

            SH
            .self::cloudDataScript()
            .self::checkZipFunction()
            .$fetch
            .self::unlinkScript()
            .($server->software->isPack() && $server->heap_mb !== null ? self::heapScript($server->heap_mb) : '')
            .ServerFiles::applyScript()
            .ServerFiles::portScript(self::minecraftPort())
            .<<<'SH'
            # A start command like ./run.sh: zips made on Windows lose the executable bit.
            find "$DIR" -maxdepth 1 -type f -name '*.sh' -exec chmod 0755 {} +

            SH
            .($server->eula_accepted_at !== null
                // An admin accepted the Minecraft EULA for this server (#5367): Minecraft won't start without it.
                ? "rm -f \"\$DIR/eula.txt\"\nprintf '%s\\n' '#Accepted for this server in Minecraft VPS Manager (https://aka.ms/MinecraftEULA)' 'eula=true' > \"\$DIR/eula.txt\"\n"
                : '')
            .<<<'SH'
            # Zips can store entries with no permissions at all (a real .mrpack's overrides came out
            # as ---------- on Nov 23, #5352): the owner must be able to read and write everything.
            chmod -R u+rwX "$DIR"
            chown -R minecraft:minecraft /opt/minecraft

            SH
            .Firewall::script(self::minecraftPort(), $server->extra_ports)
            .($closed ? self::closedPortScript(self::minecraftPort()) : '')
            .<<<'SH'
            systemctl start "$UNIT"
            echo prepared

            SH;
    }

    /**
     * "Update now" (#6115): the server starts to load the world in the new version, and nobody
     * may join meanwhile, by name or by IP. The app reads "Done" from the journal over SSH, so
     * it doesn't need the port. The rule goes with the VPS. No firewall tool = no start.
     */
    private static function closedPortScript(int $port): string
    {
        return "PORT={$port}\n".<<<'SH'
            shut() {
                if ! command -v "$1" >/dev/null 2>&1 || ! "$1" -I INPUT -p tcp --dport "$PORT" ! -i lo -j DROP; then
                    echo "Couldn't close Minecraft's port with $1, so players could join during the update: not starting it."
                    exit 28
                fi
            }
            shut iptables
            if [ -s /proc/net/if_inet6 ]; then shut ip6tables; fi
            echo "Players can't join while it updates (port $PORT is closed)."

            SH;
    }

    /**
     * save.sh for a Fabric server (#6115): each mod's SHA-512, so the app can ask Modrinth which
     * ones have a build for a newer version before an update.
     */
    private static function modsStep(Software $running): string
    {
        return $running !== Software::Fabric ? '' : <<<'SH'
            echo mvmmods
            if [ -d "$DIR/mods" ] && [ ! -L "$DIR/mods" ]; then
                ${AS-} find "$DIR/mods" -maxdepth 1 -type f -name '*.jar' | sort | head -n 500 | while IFS= read -r mod; do
                    echo "mvmmod $(${AS-} cat "$mod" | sha512sum | cut -d " " -f 1) $(basename "$mod" | tr -d '\n' | base64 -w 0)"
                done
            fi

            SH;
    }

    /**
     * A modpack update (#7095), once the saved folder is unpacked: move it aside, so the new
     * pack is installed as on a first start and no old mod, config or loader stays. Nothing is
     * downloaded when there's no world to bring over.
     */
    private static function setAsideScript(): string
    {
        return <<<'SH'
            # The saved folder goes aside; the new pack gets an empty one (#7095).
            OLD="$M/work/old"
            mv "$DIR" "$OLD"
            mkdir "$DIR"
            find "$OLD" -type l -exec rm -f {} +

            SH
            .self::levelName('$OLD')
            .<<<'SH'
            level=${level#./}
            level=${level%/}
            case "$level" in ''|.|*/.) echo "The world is the server folder itself (level-name): a modpack update can't tell it from the pack."; exit 35 ;; esac
            if [ ! -f "$OLD/$level/level.dat" ]; then
                echo "The saved folder has no world in $level (no level.dat), so there is nothing to bring over to the new pack."
                exit 35
            fi

            SH;
    }

    /**
     * After the new pack's install (#7095): the world, its Nether and End where a server keeps
     * those apart, any other world at the top level, and PackUpdates::CARRIED. They win over the
     * pack's own. Everything else in the old folder is dropped.
     */
    private static function carryOverScript(): string
    {
        return "# The world and the server's own files from the saved folder (#7095).\n"
            .<<<'SH'
            carry() {
                mkdir -p "$(dirname "$DIR/$1")"
                rm -rf "${DIR:?}/${1:?}"
                mv "$OLD/$1" "$DIR/$1"
                echo "Brought over $1."
            }
            carry "$level"
            for name in "${level}_nether" "${level}_the_end"; do
                if [ -d "$OLD/$name" ]; then carry "$name"; fi
            done
            for world in "$OLD"/*/level.dat; do
                if [ -f "$world" ]; then carry "$(basename "$(dirname "$world")")"; fi
            done
            # A pack's own server.properties may name another world: the saved one must be opened.
            if [ ! -f "$OLD/server.properties" ] && [ -f "$DIR/server.properties" ]; then
                grep -v '^level-name=' "$DIR/server.properties" > "$M/work/properties" || true
                echo "level-name=$level" >> "$M/work/properties"
                cat "$M/work/properties" > "$DIR/server.properties"
            fi

            SH
            .'for name in '.implode(' ', PackUpdates::CARRIED)."; do\n"
            .<<<'SH'
                if [ -f "$OLD/$name" ]; then carry "$name"; fi
            done
            rm -rf "$OLD"

            SH;
    }

    /** $level: the world's folder, level-name in server.properties of $folder. */
    private static function levelName(string $folder = '$DIR'): string
    {
        return 'PROPERTIES="'.$folder."/server.properties\"\n".<<<'SH'
            level=$(${AS-} sed -n 's/^level-name=//p' "$PROPERTIES" 2>/dev/null | head -n 1 | tr -d '\r' || true)
            case "$level" in ''|/*|*..*) level=world ;; esac

            SH;
    }

    /**
     * A server that leaves Paper (#6553): Vanilla and Fabric look for some of the world elsewhere.
     * Up to 1.21 Paper keeps the Nether and the End in folders of their own, and without this
     * they'd start over. From 26.1 it keeps world settings with the overworld, and Vanilla
     * refuses to start ("Overworld settings missing"). Paper moves them itself the other way.
     */
    private static function leavePaperScript(): string
    {
        return "# Paper's world folders as Vanilla and Fabric have them (#6553).\n".self::levelName().<<<'SH'
            W="$DIR/$level"
            for move in nether:DIM-1 the_end:DIM1; do
                from="${W}_${move%%:*}/${move#*:}"
                if [ -d "$from" ]; then
                    if [ -e "$W/${move#*:}" ]; then
                        echo "Left ${level}_${move%%:*} where it is: the world has a ${move#*:} folder already."
                    else
                        mv "$from" "$W/${move#*:}"
                        echo "Moved ${level}_${move%%:*}/${move#*:} into $level."
                    fi
                fi
            done
            for name in world_gen_settings game_rules weather scheduled_events world_clocks; do
                from="$W/dimensions/minecraft/overworld/data/minecraft/$name.dat"
                if [ -f "$from" ]; then
                    mkdir -p "$W/data/minecraft"
                    mv -f "$from" "$W/data/minecraft/$name.dat"
                    echo "Moved $name.dat to where Vanilla keeps it."
                fi
            done

            SH;
    }

    /**
     * save.sh for Vanilla, Paper and Fabric (#6553): the world's level.dat, which names the
     * version that saved it (WorldVersion). Links are gone from the folder by then.
     */
    private static function levelStep(Software $running): string
    {
        return ! in_array($running, Software::versioned(), true) ? '' : 'MAX_LEVEL='.WorldVersion::MAX_BYTES."\n".self::levelName().<<<'SH'
            if [ -f "$DIR/$level/level.dat" ] && [ "$(stat -c %s "$DIR/$level/level.dat")" -le "$MAX_LEVEL" ]; then
                echo "mvmlevel $(${AS-} base64 -w 0 "$DIR/$level/level.dat")"
            fi

            SH;
    }

    private static function saveScript(Server $server, StorageSettings $storage, Software $running): string
    {
        return self::header($server, 'zip the server folder and upload it to world storage')
            .self::transferFunctions($storage)
            .<<<'SH'
            P="$1"
            case "$P" in
                *[!A-Za-z0-9._/-]*|*..*|/*) echo "Refusing archive path $P"; exit 2 ;;
            esac
            if systemctl is-active --quiet "$UNIT"; then echo "Minecraft is still running: not saving a live world."; exit 30; fi
            if [ ! -d "$DIR" ] || [ -z "$(ls -A "$DIR")" ]; then echo "empty=1"; exit 0; fi
            rm -rf "$M/work"
            mkdir -p "$M/work"

            SH
            .self::zipStep($running)
            .<<<'SH'
            size=$(stat -c %s "$M/work/save.zip")
            sum=$(sha256sum "$M/work/save.zip" | cut -d " " -f 1)
            send "$M/work/save.zip" "$P.part"
            fetch "$P.part" "$M/work/check.zip"
            check=$(sha256sum "$M/work/check.zip" | cut -d " " -f 1)
            rm -f "$M/work/check.zip"
            if [ "$check" != "$sum" ]; then
                remove "$P.part" || true
                echo "The uploaded world didn't read back the same (SHA-256 differs): nothing was kept."
                exit 31
            fi
            finish "$P.part" "$P"
            rm -f "$M/work/save.zip"

            SH
            .self::savedFilesStep()
            .self::levelStep($running)
            .self::modsStep($running)
            .<<<'SH'
            echo "size=$size sha256=$sum"

            SH;
    }

    private static function header(Server $server, string $what): string
    {
        $dir = CloudInit::BASE_DIR.'/'.$server->slug;
        $unit = CloudInit::unitName($server);

        return "#!/bin/sh\n# Minecraft VPS Manager (#5288): {$what}.\nset -eu\numask 077\n"
            .'M='.self::quote(self::DIR)."\n"
            .'DIR='.self::quote($dir)."\n"
            .'UNIT='.self::quote($unit)."\n"
            .<<<'SH'
            exec 9>"$M/lock"
            if ! flock -n 9; then echo "Another world setup or save is still running on this VPS."; exit 75; fi
            # The storage login is only here while this script runs.
            box=
            cleanup() { rm -rf ${box:+"$box"} "$M/work" "$M/key" "$M/password" "$M/askpass" "$M/curl.conf" "$M/known_hosts" "$M/get.conf" "$M/parts" "$M/complete.conf" "$M/files" "$M/changes" "$M/mrfiles"; }
            trap cleanup EXIT

            SH;
    }

    /**
     * fetch <remote> <local>, send <local> <remote>, finish <remote.part> <remote> (rename),
     * remove <remote>. Remote paths are relative to the storage base folder.
     */
    private static function transferFunctions(StorageSettings $storage): string
    {
        self::checkStorage($storage);

        if ($storage->isS3()) {
            // The link in get.conf is for one object, so the remote path isn't needed.
            return self::s3Curl()
                .<<<'SH'
                fetch() { cu --config "$M/get.conf" -o "$2"; }

                SH;
        }

        $root = rtrim($storage->root, '/');

        if ($storage->driver === 'ftp') {
            $rootUrl = str_starts_with($root, '/') ? '%2F'.substr($root, 1) : $root;
            $base = 'ftp://'.$storage->host.':'.$storage->port.'/'.$rootUrl.'/';
            $tls = $storage->ftps ? ' --ssl-reqd' : '';

            return 'BASE='.self::quote($base)."\n"
                ."cu() { curl --config \"\$M/curl.conf\" --fail --silent --show-error --connect-timeout 20{$tls} \"\$@\"; }\n"
                .<<<'SH'
                fetch() { cu -o "$2" "$BASE$1"; }
                send() { cu --ftp-create-dirs -T "$1" "$BASE$2"; }
                finish() { cu -o /dev/null -Q "-RNFR $(basename "$1")" -Q "-RNTO $(basename "$2")" "$BASE$(dirname "$2")/"; }
                remove() { cu -o /dev/null -Q "-DELE $(basename "$1")" "$BASE$(dirname "$1")/"; }

                SH;
        }

        $auth = $storage->privateKey !== null
            ? '-i "$M/key" -o IdentitiesOnly=yes -o PreferredAuthentications=publickey'
            : '-o PubkeyAuthentication=no -o PreferredAuthentications=password,keyboard-interactive -o NumberOfPasswordPrompts=1';
        $env = $storage->privateKey !== null ? '' : 'SSH_ASKPASS="$M/askpass" SSH_ASKPASS_REQUIRE=force DISPLAY=none ';

        // -o BatchMode=no must come before -b: sftp's -b adds BatchMode=yes, and ssh keeps the
        // first value it sees. With BatchMode=yes the password (via askpass) is never asked for.
        return 'R='.self::quote($root)."\n"
            .'TARGET='.self::quote($storage->username.'@'.$storage->host)."\n"
            ."st() { {$env}sftp -q -o BatchMode=no -o StrictHostKeyChecking=yes -o UserKnownHostsFile=\"\$M/known_hosts\" "
            .'-o GlobalKnownHostsFile=/dev/null -o ConnectTimeout=20 -o ServerAliveInterval=15 -o ServerAliveCountMax=4 '
            ."-P {$storage->port} {$auth} -b \"\$M/work/batch\" \"\$TARGET\" </dev/null; }\n"
            .<<<'SH'
            fetch() { printf 'get "%s" "%s"\n' "$R/$1" "$2" > "$M/work/batch"; st; }
            send() {
                d=$(dirname "$2")
                : > "$M/work/batch"
                path="$R"
                printf '%s "%s"\n' -mkdir "$path" >> "$M/work/batch"
                for part in $(echo "$d" | tr '/' ' '); do
                    path="$path/$part"
                    printf '%s "%s"\n' -mkdir "$path" >> "$M/work/batch"
                done
                printf 'put "%s" "%s"\n' "$1" "$R/$2" >> "$M/work/batch"
                st
            }
            finish() { printf 'rename "%s" "%s"\n' "$R/$1" "$R/$2" > "$M/work/batch"; st; }
            remove() { printf 'rm "%s"\n' "$R/$1" > "$M/work/batch"; st; }

            SH;
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    private static function loginFiles(StorageSettings $storage): array
    {
        self::checkStorage($storage);

        if ($storage->driver === 'ftp') {
            $password = (string) $storage->password;

            // curl's config file: a double-quoted value takes \\ \" \t \n \r escapes.
            $escaped = strtr($storage->username.':'.$password, ['\\' => '\\\\', '"' => '\\"', "\t" => '\\t', "\n" => '\\n', "\r" => '\\r']);

            return [self::DIR.'/curl.conf' => ['user = "'.$escaped."\"\n", 0600]];
        }

        $blob = StorageSettings::hostKeyBlob($storage->hostKey);

        if ($blob === null) {
            throw new InvalidArgumentException('SFTP world storage has no pinned host key.');
        }

        [$type] = explode(' ', trim((string) $storage->hostKey));

        if (preg_match('/^[a-z0-9@.-]+$/D', $type) !== 1) {
            throw new InvalidArgumentException('The pinned host key has an unknown type.');
        }

        $host = $storage->port === 22 ? $storage->host : "[{$storage->host}]:{$storage->port}";
        $files = [self::DIR.'/known_hosts' => ["{$host} {$type} ".base64_encode($blob)."\n", 0600]];

        if ($storage->privateKey !== null) {
            // OpenSSH refuses a key file without the final newline.
            $files[self::DIR.'/key'] = [rtrim(str_replace("\r\n", "\n", $storage->privateKey))."\n", 0600];
        } else {
            $files[self::DIR.'/password'] = [(string) $storage->password, 0600];
            $files[self::DIR.'/askpass'] = ["#!/bin/sh\ncat ".self::DIR."/password\n", 0700];
        }

        return $files;
    }

    private static function checkSlug(Server $server): void
    {
        if (preg_match(Server::SLUG_PATTERN, $server->slug) !== 1) {
            throw new InvalidArgumentException("Refusing a world script for slug [{$server->slug}].");
        }
    }

    /**
     * save.sh for S3 (#5347). The app has already started a multipart upload at the archive
     * path; this zips the folder, PUTs it in parts with the pre-signed links in $M/parts
     * (one part at a time, so the disk never holds a second copy), completes the upload with
     * the ETags S3 handed back, then downloads the finished object and compares the SHA-256.
     * Nothing is renamed: an unfinished multipart upload is invisible, and the app deletes
     * the object if the check (or its own size check) fails.
     */
    private static function s3SaveScript(Server $server, S3Upload $upload, Software $running): string
    {
        if ($upload->partBytes % (1024 * 1024) !== 0) {
            throw new InvalidArgumentException('S3 part sizes are whole MB.');
        }

        $partMb = intdiv($upload->partBytes, 1024 * 1024);
        $maxParts = count($upload->partUrls);

        return self::header($server, 'zip the server folder and upload it to S3 world storage')
            .self::s3Curl()
            .<<<'SH'
            fetch() { cu --config "$M/get.conf" -o "$2"; }
            P="$1"
            case "$P" in
                *[!A-Za-z0-9._/-]*|*..*|/*) echo "Refusing archive path $P"; exit 2 ;;
            esac
            if systemctl is-active --quiet "$UNIT"; then echo "Minecraft is still running: not saving a live world."; exit 30; fi
            if [ ! -d "$DIR" ] || [ -z "$(ls -A "$DIR")" ]; then echo "empty=1"; exit 0; fi
            rm -rf "$M/work"
            mkdir -p "$M/work"

            SH
            .self::zipStep($running)
            .<<<'SH'
            size=$(stat -c %s "$M/work/save.zip")
            sum=$(sha256sum "$M/work/save.zip" | cut -d " " -f 1)

            SH
            ."PART_MB={$partMb}\nMAX_PARTS={$maxParts}\n"
            .<<<'SH'
            PART=$((PART_MB * 1048576))
            parts=$(( (size + PART - 1) / PART ))
            if [ "$parts" -gt "$MAX_PARTS" ]; then
                echo "The world zip is $size bytes, more than one save can upload ($MAX_PARTS parts of $PART_MB MB). Raise MVM_S3_MAX_WORLD_GB."
                exit 32
            fi
            printf '<CompleteMultipartUpload>' > "$M/work/complete.xml"
            i=1
            while [ "$i" -le "$parts" ]; do
                dd if="$M/work/save.zip" of="$M/work/part" bs=1048576 skip=$(( (i - 1) * PART_MB )) count="$PART_MB" status=none
                sed -n "${i}p" "$M/parts" > "$M/work/part.conf"
                cu --config "$M/work/part.conf" -T "$M/work/part" -D "$M/work/headers" -o /dev/null
                etag=$(grep -i '^etag:' "$M/work/headers" | tail -n 1 | cut -d ':' -f 2- | tr -d ' \r')
                if [ -z "$etag" ]; then echo "World storage sent no ETag for part $i of $parts."; exit 33; fi
                printf '<Part><PartNumber>%s</PartNumber><ETag>%s</ETag></Part>' "$i" "$etag" >> "$M/work/complete.xml"
                rm -f "$M/work/part" "$M/work/part.conf" "$M/work/headers"
                i=$((i + 1))
            done
            printf '</CompleteMultipartUpload>' >> "$M/work/complete.xml"
            cu --config "$M/complete.conf" -X POST -H 'Content-Type: application/xml' --data-binary "@$M/work/complete.xml" -o "$M/work/complete.out"
            # S3 can answer 200 with an error in the body when completing.
            if ! grep -q 'CompleteMultipartUploadResult' "$M/work/complete.out"; then
                echo "World storage didn't finish the upload: $(head -c 300 "$M/work/complete.out")"
                exit 34
            fi
            fetch "$P" "$M/work/check.zip"
            check=$(sha256sum "$M/work/check.zip" | cut -d " " -f 1)
            rm -f "$M/work/check.zip"
            if [ "$check" != "$sum" ]; then
                echo "The uploaded world didn't read back the same (SHA-256 differs): nothing was kept."
                exit 31
            fi
            rm -f "$M/work/save.zip"

            SH
            .self::savedFilesStep()
            .self::levelStep($running)
            .self::modsStep($running)
            .<<<'SH'
            echo "size=$size sha256=$sum"

            SH;
    }

    /**
     * curl for pre-signed links: the link itself is only ever in a --config file.
     */
    private static function s3Curl(): string
    {
        return <<<'SH'
            cu() { curl --fail --silent --show-error --connect-timeout 20 --retry 3 --retry-delay 2 "$@"; }

            SH;
    }

    /**
     * One curl config line: `url = "…"`, with the escapes a double-quoted value takes.
     */
    public static function curlUrl(string $url): string
    {
        if (preg_match('/^https?:\/\/[^\s"\\\\]+$/D', $url) !== 1) {
            throw new InvalidArgumentException('Refusing a pre-signed link with spaces, quotes or backslashes.');
        }

        return 'url = "'.$url."\"\n";
    }

    private static function checkStorage(StorageSettings $storage): void
    {
        if ($storage->isS3()) {
            if (preg_match(StorageSettings::BUCKET_PATTERN, (string) $storage->bucket) !== 1
                || ($storage->root !== '' && (preg_match(StorageSettings::ROOT_PATTERN, $storage->root) !== 1 || str_contains($storage->root, '..')))) {
                throw new InvalidArgumentException('The world storage settings hold characters a script on the VPS must not see.');
            }

            return;
        }

        if (preg_match(StorageSettings::HOST_PATTERN, $storage->host) !== 1
            || preg_match(StorageSettings::USERNAME_PATTERN, $storage->username) !== 1
            || preg_match(StorageSettings::ROOT_PATTERN, $storage->root) !== 1
            || str_contains($storage->root, '..')
            || $storage->port < 1 || $storage->port > 65535) {
            throw new InvalidArgumentException('The world storage settings hold characters a script on the VPS must not see.');
        }
    }

    /**
     * Single quotes for sh by hand: escapeshellarg() quotes for the OS PHP runs on.
     */
    public static function quote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }
}
