<?php

##################################
#                                #
# ZFS Rewrite                    #
# Copyright 2026 Andrew Zawadzki #
#                                #
# Licenced under GPLv2           #
#                                #
##################################
declare(strict_types=1);

require_once dirname(__DIR__) . '/include/common.php';

/**
 * Report whether a path is a mount point.
 *
 * Uses mountpoint -q from /usr/bin or /bin. When that binary is missing, a directory counts as mounted so resume is not blocked on a system without the helper.
 *
 * @param string $path Path to test.
 * @return bool True when the path is a mount point.
 */
function zr_mountpoint(string $path): bool
{
    $mountpoint = '/usr/bin/mountpoint';
    if (!is_executable($mountpoint)) {
        $mountpoint = '/bin/mountpoint';
    }
    if (!is_executable($mountpoint)) {
        return is_dir($path);
    }
    $exit = 1;
    @exec(escapeshellarg($mountpoint) . ' -q ' . escapeshellarg($path), $unused, $exit);
    return $exit === 0;
}

/**
 * Report whether a path is on a mounted filesystem.
 *
 * The path itself is tested, then each parent, stopping at /mnt. A missing directory is false. The walk does not continue above /mnt.
 *
 * @param string $path File or directory path. A trailing slash is ignored.
 * @return bool True when the path or a parent through /mnt is a mount point.
 */
function zr_path_mounted(string $path): bool
{
    $path = rtrim($path, '/');
    if ($path === '' || !is_dir($path)) {
        return false;
    }
    while ($path !== '' && $path !== '/' && $path !== '/mnt') {
        if (zr_mountpoint($path)) {
            return true;
        }
        $slash = strrpos($path, '/');
        if ($slash === false || $slash < 1) {
            break;
        }
        $path = substr($path, 0, $slash);
    }
    return false;
}

/**
 * Decide whether auto-resume should wait, stop, or continue.
 *
 * Null means the array is Started, appdata is mounted, and the rewrite root is mounted.
 * stopped means the array is Stopped or Stopping, and the caller should exit without logging an error.
 * Any other string is a reason to keep waiting, or to log and give up once the deadline passes.
 *
 * @param string $root Saved rewrite root.
 * @return string|null Null when resume may launch. stopped when the array is down. Otherwise a wait reason.
 */
function zr_resume_wait_reason(string $root): ?string
{
    $var = @parse_ini_file('/var/local/emhttp/var.ini');
    $fs = is_array($var) ? (string)($var['fsState'] ?? '') : '';
    if ($fs === 'Stopped' || $fs === 'Stopping') {
        return 'stopped';
    }
    if ($fs !== 'Started') {
        return 'array state is ' . ($fs !== '' ? $fs : 'unknown');
    }
    if (!zr_path_mounted('/mnt/user/appdata')) {
        return 'appdata is not mounted';
    }
    if (!zr_path_mounted($root)) {
        return 'root is not mounted: ' . $root;
    }
    return null;
}

/**
 * Continue an unfinished run after the array starts.
 *
 * Exits immediately when auto-resume is off, another resume holds the lock,
 * a rewrite is already running, the saved run is finished, or the user stopped
 * it on the page. Otherwise it waits up to 180 seconds for the array and the
 * root to be mounted, then launches the saved settings without a reset.
 */
$cfg = zr_read_cfg();
if (($cfg['auto_resume'] ?? 'no') !== 'yes') {
    exit(0);
}

$lock = fopen('/tmp/zfs.rewrite-resume.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$root = (string)($cfg['root'] ?? '');
$deadline = time() + 180;
$reason = 'array state is unknown';
while (true) {
    $reason = zr_resume_wait_reason($root);
    if ($reason === null || $reason === 'stopped') {
        break;
    }
    if (time() >= $deadline) {
        break;
    }
    sleep(2);
}
if ($reason !== null) {
    if ($reason !== 'stopped') {
        zr_syslog('auto-resume skipped: ' . $reason);
    }
    exit(0);
}

$cfg = zr_read_cfg();
if (($cfg['auto_resume'] ?? 'no') !== 'yes') {
    exit(0);
}
if (zr_running()['running']) {
    exit(0);
}

$state = zr_load_saved_state();
$total = (int)($state['total'] ?? 0);
$next = (int)($state['next_index'] ?? 0);
if ($total < 1 || $next >= $total) {
    exit(0);
}
if (zr_stop_reason() === 'user') {
    zr_syslog('auto-resume skipped: the run was stopped from the page');
    exit(0);
}

$result = zr_launch($cfg, false);
if (!($result['ok'] ?? false)) {
    zr_syslog('auto-resume failed: ' . (string)($result['error'] ?? 'unknown'));
    exit(1);
}
zr_syslog('auto-resume continued at file index ' . $next);
exit(0);
