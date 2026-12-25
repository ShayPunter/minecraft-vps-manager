<?php

namespace App\Servers;

/**
 * Runs a command on a Minecraft VPS as root. SshRemoteShell logs in with the run's own SSH
 * key (#5324) and checks the VPS's host key the app made for the run (#5527);
 * FakeRemoteShell stands in for it in tests and E2E.
 */
interface RemoteShell
{
    /**
     * @param  string|null  $privateKey  the run's OpenSSH private key; null for a run started
     *                                   before #5324, which falls back to the old key file
     * @param  string|null  $hostKey  the host key the VPS must show (`ssh-ed25519 AAAA…`);
     *                                null for a run started before #5527 (not checked)
     *
     * @throws RemoteShellException when it can't connect or log in, or the host key differs
     */
    public function run(string $host, string $command, int $timeoutSeconds, ?string $privateKey = null, ?string $hostKey = null): ShellResult;

    /**
     * Run a command and write its output (stdout only) to a stream as it comes (#6765), so a big
     * file never sits in memory. Stops and throws past $maxBytes.
     *
     * @param  resource  $to
     * @return int the exit code
     *
     * @throws RemoteShellException
     */
    public function stream(string $host, string $command, int $timeoutSeconds, $to, int $maxBytes, ?string $privateKey = null, ?string $hostKey = null): int;

    /**
     * Write files on the VPS over SFTP (#5288), so their contents (the world storage login)
     * never appear in a command line. Parent folders are made with mode 0700.
     *
     * @param  array<string, array{0: string, 1: int}>  $files  absolute path => [contents, mode]
     *
     * @throws RemoteShellException
     */
    public function putFiles(string $host, array $files, ?string $privateKey = null, ?string $hostKey = null): void;

    /**
     * Copy one file from the app's disk to the VPS (#6496), read a piece at a time so a big
     * upload never sits in memory. Mode 0600, its folder 0700.
     *
     * @throws RemoteShellException
     */
    public function putLocalFile(string $host, string $localPath, string $path, ?string $privateKey = null, ?string $hostKey = null): void;
}
