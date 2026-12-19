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

// Shared helpers for the page, the status publisher, and resume.
// Settings, progress files, pool numbers, and the status object live here.
// The rewrite script does not include this file.
const ZR_DATA = '/mnt/user/appdata/zfsrewrite';
const ZR_BOOT_DIR = '/boot/config/plugins/zfs.rewrite';
const ZR_LIVE = '/tmp/zfs.rewrite';
const ZR_BOOT_CFG = ZR_BOOT_DIR . '/zfsrewrite.cfg';
const ZR_PLUGIN_ROOT = '/usr/local/emhttp/plugins/zfs.rewrite';
const ZR_START = ZR_PLUGIN_ROOT . '/scripts/start.sh';

const ZR_STATE = ZR_BOOT_DIR . '/zfs-rewrite-state.json';
const ZR_LOCK = ZR_LIVE . '/zfs-rewrite.lock';
const ZR_PID = ZR_LIVE . '/zfsrewrite.pid';
const ZR_PROGRESS = ZR_LIVE . '/launch.err';
const ZR_STOP = ZR_LIVE . '/zfs-rewrite.stop';
// Stop file watched by a rewrite started before 2026.12.18a.
const ZR_STOP_OLD = '/tmp/zfs.rewrite.stop';
const ZR_STOP_SAVED = ZR_BOOT_DIR . '/zfs-rewrite.stop';
const ZR_RUN = ZR_LIVE . '/run.json';
const ZR_SCAN = ZR_LIVE . '/scan.json';
const ZR_RESUME_LOCK = ZR_LIVE . '/resume.lock';
const ZR_BYTE_PREFIX = ZR_LIVE . '/byte-prefix.json';
const ZR_POOL_CACHE = ZR_LIVE . '/pool-free.json';
const ZR_POOL_CACHE_SECONDS = 30;
const ZR_PUBLISH_PID = '/var/run/zfs.rewrite-publish.pid';
const ZR_PUBLISH_SCRIPT = ZR_PLUGIN_ROOT . '/scripts/zfs-rewrite-publish.php';
const ZR_PUBLISH_CHANNEL = 'zfsrewrite';

/**
 * Return true when the Unraid array state is Started.
 *
 * Reads fsState from /var/local/emhttp/var.ini. Any other state, including a missing file, is false.
 *
 * @return bool True only when fsState is Started.
 */
function zr_array_started(): bool
{
    $var = @parse_ini_file('/var/local/emhttp/var.ini');
    return is_array($var) && (($var['fsState'] ?? '') === 'Started');
}

/**
 * Return the settings used when a key is missing from the config files.
 *
 * The keys are root, min_size, sleep_ms, physical, order, order_scope, and auto_resume. root is empty until a path is chosen. physical defaults to yes. order defaults to largest. order_scope defaults to tree. auto_resume defaults to no.
 *
 * @return array<string, string> Default settings.
 */
function zr_defaults(): array
{
    return [
        'root' => '',
        'min_size' => 'auto',
        'sleep_ms' => '0',
        'physical' => 'yes',
        'order' => 'largest',
        'order_scope' => 'tree',
        'auto_resume' => 'no',
    ];
}

/**
 * Read one ini file.
 *
 * A missing, unreadable, or non-ini file returns an empty array. The caller decides which keys to keep.
 *
 * @param string $path Absolute path of the ini file.
 * @return array<string, string> Parsed keys, or an empty array.
 */
function zr_parse_cfg(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $parsed = @parse_ini_file($path);
    return is_array($parsed) ? $parsed : [];
}

/**
 * Read the saved settings.
 *
 * Start from zr_defaults() and apply the flash settings file.
 * Only string values for known keys are copied.
 *
 * @return array<string, string> The merged settings.
 */
function zr_read_cfg(): array
{
    $cfg = zr_defaults();
    $boot = zr_parse_cfg(ZR_BOOT_CFG);
    foreach ($cfg as $key => $unused) {
        if (isset($boot[$key]) && is_string($boot[$key])) {
            $cfg[$key] = $boot[$key];
        }
    }
    return $cfg;
}

/**
 * Create a directory when it is missing.
 *
 * The mode is 0775. A directory that already exists counts as success.
 * ZR_LIVE is in /tmp, where any local process can create it first, so it must be a real directory owned by root.
 *
 * @param string $dir Absolute directory path.
 * @return bool True when the directory exists afterwards and is safe to use.
 */
function zr_ensure_dir(string $dir): bool
{
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }
    clearstatcache(true, $dir);
    return $dir !== ZR_LIVE || (!is_link($dir) && fileowner($dir) === 0);
}

/**
 * Quote a value so it can be stored as one ini line.
 *
 * Backslashes and double quotes inside the value are escaped.
 *
 * @param string $value Raw setting value.
 * @return string The value wrapped in double quotes.
 */
function zr_ini_quote(string $value): string
{
    return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
}

/**
 * Write the settings.
 *
 * Write the settings to the flash settings file.
 * Unknown keys are dropped. Each known key is quoted with zr_ini_quote().
 *
 * @param array<string, string> $cfg Settings to store.
 * @return void
 */
function zr_write_cfg(array $cfg): void
{
    $body = '';
    foreach (zr_defaults() as $key => $unused) {
        $body .= $key . '=' . zr_ini_quote((string)($cfg[$key] ?? $unused)) . "\n";
    }
    if (zr_ensure_dir(dirname(ZR_BOOT_CFG))) {
        file_put_contents(ZR_BOOT_CFG, $body, LOCK_EX);
    }
}

/**
 * Store whether an array start should resume an unfinished run.
 *
 * Only auto_resume changes. The other saved settings stay as they are. yes resumes. no leaves the run where it is.
 *
 * @param string $value yes or no. Letter case is ignored.
 * @return array{ok: bool, auto_resume?: string, error?: string} ok is false when the value is not yes or no.
 */
function zr_set_auto_resume(string $value): array
{
    $auto = zr_yes_no($value);
    if ($auto === null) {
        return ['ok' => false, 'error' => 'Choose yes or no for resume when the array starts.'];
    }
    $cfg = zr_read_cfg();
    $cfg['auto_resume'] = $auto;
    zr_write_cfg($cfg);
    return ['ok' => true, 'auto_resume' => $auto];
}

/**
 * Accept a path that is safe to treat as a rewrite root.
 *
 * The path must start with /mnt/, be at most 512 characters, and contain no NUL, newline, parent-directory traversal, or shell characters.
 * This check does not look at the filesystem.
 *
 * @param string $root Candidate path. Surrounding whitespace is ignored.
 * @return string|null The trimmed path, or null when it is rejected.
 */
function zr_root_syntax(string $root): ?string
{
    $root = trim($root);
    if ($root === '' || strlen($root) > 512) {
        return null;
    }
    if (!str_starts_with($root, '/mnt/')) {
        return null;
    }
    if (str_contains($root, "\0") || preg_match('/[\r\n]/', $root)) {
        return null;
    }
    if (preg_match('#(^|/)\.\.(/|$)#', $root)) {
        return null;
    }
    if (preg_match('/[;|&`$<>]/', $root)) {
        return null;
    }
    return $root;
}

/**
 * Validate a rewrite root.
 *
 * The syntax rules come from zr_root_syntax(). When $mustExist is true, the path must also be a real directory that still sits under /mnt/.
 *
 * @param string $root Candidate path.
 * @param bool $mustExist True when the directory has to exist now.
 * @return string|null The accepted path, or null.
 */
function zr_valid_root(string $root, bool $mustExist): ?string
{
    $syntax = zr_root_syntax($root);
    if ($syntax === null) {
        return null;
    }
    if (!$mustExist) {
        return $syntax;
    }
    $real = realpath($syntax);
    if ($real === false || !is_dir($real)) {
        return null;
    }
    if (!str_starts_with($real, '/mnt/')) {
        return null;
    }
    return $real;
}

/**
 * Describe a path that zfs rewrite cannot use.
 *
 * A user share (/mnt/user or below) and an array disk mount (/mnt/diskN) get a warning. Any other path returns an empty string.
 *
 * @param string $root Path to check.
 * @return string Warning text, or an empty string.
 */
function zr_root_warning(string $root): string
{
    if ($root === '/mnt/user' || str_starts_with($root, '/mnt/user/')) {
        return 'This path is a user share. zfs rewrite needs the dataset mount, such as /mnt/storage, not /mnt/user.';
    }
    if (preg_match('#^/mnt/disk[0-9]+(?:/|$)#', $root)) {
        return 'This path is an array disk mount. zfs rewrite needs the dataset mount, not /mnt/disk.';
    }
    return '';
}

/**
 * Accept a minimum file size.
 *
 * auto is accepted as written. A number may be followed by B, K, KB, M, MB, G, GB, T, TB, P, or PB. The unit is returned in upper case.
 *
 * @param string $value Form value, such as auto or 1M.
 * @return string|null The normalized size, or null when it is not a size.
 */
function zr_valid_min_size(string $value): ?string
{
    $value = trim($value);
    if (strtolower($value) === 'auto') {
        return 'auto';
    }
    if (!preg_match('/^(\d+)([KMGTP]?B?)?$/i', $value, $m)) {
        return null;
    }
    if ((int)$m[1] < 0) {
        return null;
    }
    $unit = strtoupper($m[2] ?? '');
    if (!in_array($unit, ['', 'B', 'K', 'KB', 'M', 'MB', 'G', 'GB', 'T', 'TB', 'P', 'PB'], true)) {
        return null;
    }
    return $m[1] . $unit;
}

/**
 * Accept a pause between files.
 *
 * The value must be a whole number of milliseconds from 0 through 3600000. A decimal is rejected.
 *
 * @param string $value Form value.
 * @return int|null Milliseconds, or null when the value is rejected.
 */
function zr_valid_sleep(string $value): ?int
{
    if (!preg_match('/^\d+$/', trim($value))) {
        return null;
    }
    $sleep = (int)$value;
    if ($sleep < 0 || $sleep > 3600000) {
        return null;
    }
    return $sleep;
}

/**
 * Accept a yes or no setting.
 *
 * Letter case is ignored. Anything other than yes or no is rejected.
 *
 * @param string $value Form value.
 * @return string|null Lower-case yes or no, or null.
 */
function zr_yes_no(string $value): ?string
{
    $value = strtolower(trim($value));
    if ($value === 'yes' || $value === 'no') {
        return $value;
    }
    return null;
}

/**
 * Accept a rewrite order.
 *
 * largest rewrites the biggest files first. oldest rewrites the oldest files first. Letter case is ignored.
 *
 * @param string $value Form value.
 * @return string|null largest or oldest, or null when the value is rejected.
 */
function zr_valid_order(string $value): ?string
{
    $value = strtolower(trim($value));
    if ($value === 'largest' || $value === 'oldest') {
        return $value;
    }
    return null;
}

/**
 * Accept where the rewrite order is applied.
 *
 * tree sorts the whole file list together. folder sorts each top-level folder on its own and keeps that folder as one block. Letter case is ignored.
 *
 * @param string $value Form value.
 * @return string|null tree or folder, or null when the value is rejected.
 */
function zr_valid_order_scope(string $value): ?string
{
    $value = strtolower(trim($value));
    if ($value === 'tree' || $value === 'folder') {
        return $value;
    }
    return null;
}

/**
 * Turn a form post into settings.
 *
 * root may be __custom__, in which case root_custom is used. min_size may be custom, in which case min_size_custom is used.
 * The first invalid field stops the check and becomes the returned error string.
 *
 * @param array<string, mixed> $in Posted fields.
 * @param bool $mustExist True when the root directory must exist. Start uses true. Save uses true only while the array is started.
 * @return array<string, string>|string Settings on success, or an error string.
 */
function zr_normalize_cfg(array $in, bool $mustExist): array|string
{
    $rootIn = trim((string)($in['root'] ?? ''));
    if ($rootIn === '__custom__') {
        $rootIn = trim((string)($in['root_custom'] ?? ''));
    }
    if ($rootIn === '') {
        return 'Choose a root path.';
    }
    $root = zr_valid_root($rootIn, $mustExist);
    if ($root === null) {
        return $mustExist
            ? 'Choose a directory under /mnt that exists.'
            : 'Root must be a path under /mnt.';
    }
    $minSel = trim((string)($in['min_size'] ?? 'auto'));
    if ($minSel === 'custom') {
        $minSel = trim((string)($in['min_size_custom'] ?? ''));
    }
    $min = zr_valid_min_size($minSel);
    if ($min === null) {
        return 'Minimum size must be auto, or a size such as 1M or 2G.';
    }
    $sleep = zr_valid_sleep((string)($in['sleep_ms'] ?? '0'));
    if ($sleep === null) {
        return 'Sleep must be a whole number of milliseconds from 0 to 3600000.';
    }
    $physical = zr_yes_no((string)($in['physical'] ?? 'yes'));
    if ($physical === null) {
        return 'Choose yes or no for physical rewrite.';
    }
    $order = zr_valid_order((string)($in['order'] ?? 'largest'));
    if ($order === null) {
        return 'Choose largest to smallest, or oldest to newest.';
    }
    $scope = zr_valid_order_scope((string)($in['order_scope'] ?? 'tree'));
    if ($scope === null) {
        return 'Choose the entire tree, or individual folders.';
    }
    $auto = zr_yes_no((string)($in['auto_resume'] ?? 'no'));
    if ($auto === null) {
        return 'Choose yes or no for resume when the array starts.';
    }
    return [
        'root' => $root,
        'min_size' => $min,
        'sleep_ms' => (string)$sleep,
        'physical' => $physical,
        'order' => $order,
        'order_scope' => $scope,
        'auto_resume' => $auto,
    ];
}

/**
 * Report whether a start would apply settings that have not been saved.
 *
 * Compares the normalized form with the saved file. The resume switch is ignored because moving it saves by itself. A difference means Start must wait.
 *
 * @param array<string, string> $posted Settings from zr_normalize_cfg().
 * @return bool True when Start should refuse and the page should ask for Save or Cancel.
 */
function zr_settings_unapplied(array $posted): bool
{
    $saved = zr_read_cfg();
    foreach (['root', 'min_size', 'sleep_ms', 'physical', 'order', 'order_scope'] as $key) {
        if ((string)($posted[$key] ?? '') !== (string)($saved[$key] ?? '')) {
            return true;
        }
    }
    return false;
}

/**
 * Read a JSON object from a file.
 *
 * Progress and error files can exceed 1 MiB after many failures. Read them without
 * a size cap, matching the worker. Callers must not pass the file-list snapshot.
 * A missing file, empty file, or non-object returns an empty array.
 *
 * @param string $path Absolute path.
 * @return array<string, mixed> Decoded object, or an empty array.
 */
function zr_read_json(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

/**
 * Report whether a pid is the rewrite script.
 *
 * The command line must contain zfs-rewrite.php or zfs.rewrite/scripts/start.sh. Pid 0, pid 1, and a dead pid are false.
 *
 * @param int $pid Process id from the pid file or the lock file.
 * @return bool True when that process is the rewrite.
 */
function zr_is_ours(int $pid): bool
{
    if ($pid <= 1 || !@is_dir('/proc/' . $pid)) {
        return false;
    }
    $cmd = (string)@file_get_contents('/proc/' . $pid . '/cmdline');
    $cmd = str_replace("\0", ' ', $cmd);
    return str_contains($cmd, 'zfs-rewrite.php') || str_contains($cmd, 'zfs.rewrite/scripts/start.sh');
}

/**
 * Read the pid saved for the status publisher.
 *
 * The file is /var/run/zfs.rewrite-publish.pid. A missing or unreadable file returns 0.
 *
 * @return int Saved pid, or 0.
 */
function zr_publish_pid_read(): int
{
    $raw = @file_get_contents(ZR_PUBLISH_PID);
    if (!is_string($raw)) {
        return 0;
    }
    return (int)trim($raw);
}

/**
 * Replace the publisher pid file.
 *
 * The pid is written to a temp file in the same directory and then renamed, so a reader does not see a partial value.
 *
 * @param int $pid Process id to store.
 * @return void
 */
function zr_publish_write_pid(int $pid): void
{
    $tmp = ZR_PUBLISH_PID . '.' . $pid;
    if (file_put_contents($tmp, (string)$pid) === false) {
        return;
    }
    rename($tmp, ZR_PUBLISH_PID);
}

/**
 * Report whether a pid is the status publisher.
 *
 * The command line must contain zfs-rewrite-publish.php, and /proc for that pid must exist.
 *
 * @param int $pid Process id to test.
 * @return bool True when that process is the publisher.
 */
function zr_publish_is_pid(int $pid): bool
{
    if ($pid <= 1 || !@is_dir('/proc/' . $pid)) {
        return false;
    }
    $cmd = str_replace("\0", ' ', (string)@file_get_contents('/proc/' . $pid . '/cmdline'));
    return str_contains($cmd, 'zfs-rewrite-publish.php');
}

/**
 * Report whether the saved publisher pid is still the publisher.
 *
 * A stale pid file whose process has exited returns false, so a new publisher may be started.
 *
 * @return bool True when the publisher process is alive.
 */
function zr_publish_running(): bool
{
    return zr_publish_is_pid(zr_publish_pid_read());
}

/**
 * Decide whether this process is the publisher that should continue.
 *
 * A matching pid keeps going. A different saved pid means a newer publisher owns the file, so this process must exit.
 * A missing, empty, or zero pid is claimed by writing this process id.
 *
 * @return bool True to keep publishing. False to exit without removing the other pid.
 */
function zr_publish_claim(): bool
{
    $mine = getmypid();
    $saved = zr_publish_pid_read();
    if ($saved === $mine) {
        return true;
    }
    if ($saved > 1) {
        return false;
    }
    zr_publish_write_pid($mine);
    return true;
}

/**
 * Remove the publisher pid file on the way out.
 *
 * The file is removed only when it still names this process. A newer publisher's pid is left in place.
 *
 * @return void
 */
function zr_publish_release(): void
{
    if (zr_publish_pid_read() === getmypid()) {
        @unlink(ZR_PUBLISH_PID);
    }
}

/**
 * Start the status publisher when it is not already running.
 *
 * The script is launched with setsid and nohup, so it outlives this request.
 * This function does not wait for the first published message.
 *
 * @return array{ok: bool, running: bool} running is true when a publisher was already alive.
 */
function zr_publish_start(): array
{
    if (zr_publish_running()) {
        return ['ok' => true, 'running' => true];
    }
    $php = is_executable('/usr/bin/php') ? '/usr/bin/php' : 'php';
    $cmd = 'setsid nohup ' . escapeshellarg($php) . ' ' . escapeshellarg(ZR_PUBLISH_SCRIPT) . ' >/dev/null 2>&1 </dev/null &';
    shell_exec($cmd);
    return ['ok' => true, 'running' => false];
}

/**
 * Replace the last status message on the channel.
 *
 * The publisher keeps one message and writes a new one every 30 seconds. A reloaded page receives that message at once, so a cleared run stays on screen until the next pass. This sends the status as it is now. The no-listener abort is left off so this request cannot exit the web process.
 * When $refreshPool is false, Current Pool Allocation reuses the saved snapshot and does not run zpool list. The 30 second publisher keeps $refreshPool true.
 *
 * @param bool $refreshPool True to refresh pool numbers when the cache is stale. Defaults to true.
 * @return void
 */
function zr_publish_status(bool $refreshPool = true): void
{
    if (!function_exists('publish')) {
        if (($_SERVER['DOCUMENT_ROOT'] ?? '') === '') {
            $_SERVER['DOCUMENT_ROOT'] = '/usr/local/emhttp';
        }
        $publish = '/usr/local/emhttp/plugins/dynamix/include/publish.php';
        if (!is_file($publish)) {
            return;
        }
        require_once $publish;
    }
    $payload = json_encode(zr_status('', $refreshPool), JSON_UNESCAPED_SLASHES);
    if ($payload === false) {
        return;
    }
    publish(ZR_PUBLISH_CHANNEL, $payload, 1, false);
}

/**
 * Publish status after this process has exited.
 *
 * A status read while this process is still alive still says running or stopping. The helper waits until this pid is gone, then publishes the finished or stopped status. setsid keeps the helper alive after this process exits.
 *
 * @return void
 */
function zr_publish_after_exit(): void
{
    $pid = getmypid();
    if ($pid <= 1) {
        return;
    }
    $php = is_executable('/usr/bin/php') ? '/usr/bin/php' : 'php';
    $code = '$_SERVER["DOCUMENT_ROOT"]="/usr/local/emhttp";'
        . 'require ' . var_export(__FILE__, true) . ';'
        . '$pid=' . $pid . ';'
        . '$deadline=microtime(true)+15;'
        . 'while (microtime(true)<$deadline && @is_dir("/proc/".$pid)) { usleep(50000); }'
        . 'zr_publish_status();';
    $cmd = 'setsid nohup ' . escapeshellarg($php) . ' -r ' . escapeshellarg($code) . ' >/dev/null 2>&1 </dev/null &';
    shell_exec($cmd);
}

/**
 * Return the progress file names.
 *
 * The names are zfs-rewrite-state.json, zfs-rewrite-state.files.json, and zfs-rewrite-errors.json. Callers join them onto the flash, appdata, or /tmp directory.
 *
 * @return list<string> The state name, the file-list snapshot name, then the error-list name.
 */
function zr_progress_names(): array
{
    return ['zfs-rewrite-state.json', 'zfs-rewrite-state.files.json', 'zfs-rewrite-errors.json'];
}

/**
 * Copy a file by writing beside the destination and then renaming.
 *
 * The destination directory is created at mode 0755 when needed. A missing source returns false and does not remove the destination.
 *
 * @param string $src File to copy.
 * @param string $dest Final path.
 * @return bool True when the rename landed.
 */
function zr_copy_file(string $src, string $dest): bool
{
    if (!is_file($src)) {
        return false;
    }
    $dir = dirname($dest);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return false;
    }
    $tmp = $dest . '.tmp';
    if (!@copy($src, $tmp)) {
        @unlink($tmp);
        return false;
    }
    return @rename($tmp, $dest);
}

/**
 * Move an older progress pair onto the flash.
 *
 * Each file is copied from appdata only when the flash copy is missing. Leftover zfs-rewrite.log and progress.log files under appdata are removed.
 *
 * @return void
 */
function zr_migrate_saved_progress(): void
{
    if (!is_dir(ZR_BOOT_DIR) && !@mkdir(ZR_BOOT_DIR, 0755, true) && !is_dir(ZR_BOOT_DIR)) {
        return;
    }
    foreach (zr_progress_names() as $name) {
        $boot = ZR_BOOT_DIR . '/' . $name;
        $legacy = ZR_DATA . '/' . $name;
        if (!is_file($boot) && is_file($legacy)) {
            zr_copy_file($legacy, $boot);
        }
    }
    foreach (['zfs-rewrite.log', 'progress.log'] as $logName) {
        @unlink(ZR_DATA . '/' . $logName);
    }
}

/**
 * Copy the saved progress pair into /tmp.
 *
 * The flash copies are staged so a new run can continue from them. A missing flash file is skipped.
 *
 * @return void
 */
function zr_stage_live_progress(): void
{
    zr_migrate_saved_progress();
    if (!zr_ensure_dir(ZR_LIVE)) {
        return;
    }
    foreach (zr_progress_names() as $name) {
        $boot = ZR_BOOT_DIR . '/' . $name;
        if (is_file($boot)) {
            zr_copy_file($boot, ZR_LIVE . '/' . $name);
        }
    }
}

/**
 * Delete the progress pair everywhere it is stored.
 *
 * The state file and the file-list snapshot are removed from the flash, from /tmp, and from appdata.
 *
 * @return void
 */
function zr_clear_saved_progress(): void
{
    foreach (zr_progress_names() as $name) {
        @unlink(ZR_BOOT_DIR . '/' . $name);
        @unlink(ZR_LIVE . '/' . $name);
        @unlink(ZR_DATA . '/' . $name);
    }
}

/**
 * Load the progress state that survives a reboot.
 *
 * The flash state is preferred. When it is missing, the older appdata state is read. Both misses return an empty array.
 *
 * @return array<string, mixed> Decoded state object.
 */
function zr_load_saved_state(): array
{
    zr_migrate_saved_progress();
    if (is_file(ZR_STATE)) {
        return zr_read_json(ZR_STATE);
    }
    return zr_read_json(ZR_DATA . '/zfs-rewrite-state.json');
}

/**
 * Choose which state file the page should read.
 *
 * A running rewrite uses the live file under /tmp when that file exists. Otherwise the flash copy is used, then the older appdata copy.
 *
 * @param bool $running True when zr_running() says the rewrite process is alive.
 * @return string Absolute path of the state file to read.
 */
function zr_status_state_path(bool $running): string
{
    $live = ZR_LIVE . '/zfs-rewrite-state.json';
    if ($running && is_file($live)) {
        return $live;
    }
    zr_migrate_saved_progress();
    if (is_file(ZR_STATE)) {
        return ZR_STATE;
    }
    $legacy = ZR_DATA . '/zfs-rewrite-state.json';
    return is_file($legacy) ? $legacy : ZR_STATE;
}

/**
 * Find the live rewrite process.
 *
 * The pid file is checked first, then the lock file. Older copies of both files under appdata are checked after that.
 * A pid counts only when zr_is_ours() accepts it.
 *
 * @return array{running: bool, pid: int} pid is 0 when nothing is running.
 */
function zr_running(): array
{
    $pid = 0;
    if (is_file(ZR_PID)) {
        $pid = (int)trim((string)@file_get_contents(ZR_PID));
    }
    if (!zr_is_ours($pid) && is_file(ZR_LOCK)) {
        $lockPid = (int)trim((string)@file_get_contents(ZR_LOCK));
        if (zr_is_ours($lockPid)) {
            $pid = $lockPid;
        }
    }
    if (!zr_is_ours($pid)) {
        $legacyPid = ZR_DATA . '/zfsrewrite.pid';
        if (is_file($legacyPid)) {
            $pid = (int)trim((string)@file_get_contents($legacyPid));
        }
    }
    if (!zr_is_ours($pid)) {
        $legacyLock = ZR_DATA . '/zfs-rewrite.lock';
        if (is_file($legacyLock)) {
            $lockPid = (int)trim((string)@file_get_contents($legacyLock));
            if (zr_is_ours($lockPid)) {
                $pid = $lockPid;
            }
        }
    }
    if (!zr_is_ours($pid)) {
        return ['running' => false, 'pid' => 0];
    }
    return ['running' => true, 'pid' => $pid];
}

/**
 * Read one stop file.
 *
 * A missing file returns an empty string. The stored word user or array is returned as-is. Any other contents, including an empty file, count as user.
 *
 * @param string $path Stop file to read.
 * @return string user, array, or an empty string.
 */
function zr_reason_in_file(string $path): string
{
    if (!is_file($path)) {
        return '';
    }
    $reason = trim((string)@file_get_contents($path));
    return $reason === 'user' || $reason === 'array' ? $reason : 'user';
}

/**
 * Combine the live stop file with the copy that survives a reboot.
 *
 * user wins over array. A page stop is stored on the flash, so it still counts after /tmp is cleared. An array stop is live only.
 *
 * @param string $livePath Live stop file, normally /tmp/zfs.rewrite/zfs-rewrite.stop.
 * @param string $savedPath Flash copy of a user stop.
 * @return string user, array, or an empty string.
 */
function zr_stop_reason_from(string $livePath, string $savedPath): string
{
    $live = zr_reason_in_file($livePath);
    $saved = zr_reason_in_file($savedPath);
    if ($live === 'user' || $saved === 'user') {
        return 'user';
    }
    if ($live === 'array' || $saved === 'array') {
        return 'array';
    }
    return '';
}

/**
 * Read why a stop was requested.
 *
 * The live file is /tmp/zfs.rewrite/zfs-rewrite.stop. A user stop is also stored at /boot/config/plugins/zfs.rewrite/zfs-rewrite.stop. user wins when either file says user.
 * When neither exists, a stop left by an older version in /tmp/zfs.rewrite.stop still counts.
 *
 * @return string user, array, or an empty string.
 */
function zr_stop_reason(): string
{
    $reason = zr_stop_reason_from(ZR_STOP, ZR_STOP_SAVED);
    return $reason !== '' ? $reason : zr_reason_in_file(ZR_STOP_OLD);
}

/**
 * Write one stop file by renaming a temp file into place.
 *
 * The parent directory is created when needed. A failed write removes the temp file and leaves the previous file in place.
 *
 * @param string $path Destination path.
 * @param string $reason user or array.
 * @return bool True when the rename landed.
 */
function zr_write_stop_file(string $path, string $reason): bool
{
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return false;
    }
    // A fixed temp name in /tmp could already be a symlink. tempnam() creates a new file.
    // It falls back to another directory when $dir is not writable, and that rename would not be atomic.
    $tmp = @tempnam($dir, 'zfs-rewrite-stop-');
    if ($tmp === false) {
        return false;
    }
    if (dirname($tmp) !== $dir || @file_put_contents($tmp, $reason . "\n", LOCK_EX) === false) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * Record a stop for the running rewrite.
 *
 * user is written to /tmp and to the flash. array is written to /tmp only, so a reboot can auto-resume. A failed flash write still leaves the live user stop in place.
 * A run started by an older version watches /tmp/zfs.rewrite.stop, so the stop is written there too. Such a run has no stop_file in run.json.
 *
 * @param string $reason user or array.
 * @return bool False when the live file could not be written, or when a user stop could not be saved on the flash.
 */
function zr_write_stop(string $reason): bool
{
    if ($reason !== 'user' && $reason !== 'array') {
        return false;
    }
    if (!zr_write_stop_file(ZR_STOP, $reason)) {
        return false;
    }
    $run = zr_read_json(ZR_RUN);
    if ($run !== [] && !isset($run['stop_file']) && !zr_write_stop_file(ZR_STOP_OLD, $reason)) {
        return false;
    }
    if ($reason === 'user' && !zr_write_stop_file(ZR_STOP_SAVED, 'user')) {
        return false;
    }
    return true;
}

/**
 * Remove the live stop file, the flash copy, and any stop left by an older version.
 *
 * @return void
 */
function zr_clear_stop(): void
{
    @unlink(ZR_STOP);
    @unlink(ZR_STOP_SAVED);
    @unlink(ZR_STOP_OLD);
    @unlink(ZR_STOP . '.tmp');
    @unlink(ZR_STOP_OLD . '.tmp');
    @unlink(ZR_STOP_SAVED . '.tmp');
}

/**
 * Decide which stop reason must remain after a launch attempt.
 *
 * A launch that stays up clears the stop. A launch that exits restores the previous user or array stop.
 *
 * @param string $prior Reason returned by zr_stop_reason() before the launch cleared the files.
 * @param bool $stayedUp True when the rewrite pid stayed up.
 * @return string user, array, or an empty string when the stop should stay cleared.
 */
function zr_stop_kept_after_launch(string $prior, bool $stayedUp): string
{
    if ($stayedUp) {
        return '';
    }
    return $prior === 'user' || $prior === 'array' ? $prior : '';
}

/**
 * Write one line to the system log.
 *
 * The logger tag is zfs.rewrite. Failure to log is ignored.
 *
 * @param string $message Text to log. It is passed as one argument.
 * @return void
 */
function zr_syslog(string $message): void
{
    @exec('logger -t zfs.rewrite -- ' . escapeshellarg($message));
}

/**
 * Ask the rewrite to exit after the current file.
 *
 * The request is a small file. The running zfs rewrite command is not killed.
 * An array stop does not replace a stop the user already requested.
 * An array stop while nothing is running is success. A user stop while nothing is running is an error.
 *
 * @param string $reason user for the page, or array for array shutdown.
 * @return array{ok: bool, error?: string, running?: bool, phase?: string} phase is stopping when a request was recorded.
 */
function zr_request_stop(string $reason): array
{
    if ($reason !== 'user' && $reason !== 'array') {
        return ['ok' => false, 'error' => 'Unknown stop reason.'];
    }
    $running = zr_running();
    if (!$running['running']) {
        if ($reason === 'array') {
            return ['ok' => true, 'running' => false];
        }
        return ['ok' => false, 'error' => 'No rewrite is running.'];
    }
    if ($reason === 'array' && zr_stop_reason() === 'user') {
        return ['ok' => true, 'running' => true, 'phase' => 'stopping'];
    }
    if (!zr_write_stop($reason)) {
        return ['ok' => false, 'error' => 'Could not write the stop request.'];
    }
    zr_syslog($reason === 'user'
        ? 'Stop requested. The current file will finish, then the run will exit.'
        : 'Array is stopping. The current file will finish, then the run will exit.');
    return ['ok' => true, 'running' => true, 'phase' => 'stopping'];
}

/**
 * Wait until the rewrite process has exited.
 *
 * Array shutdown calls this after the stop request. The rewrite leaves the current file running, then exits. This call returns when that process is gone. When nothing is running, it returns immediately.
 *
 * @return void
 */
function zr_wait_for_exit(): void
{
    $logged = false;
    while (zr_running()['running']) {
        if (!$logged) {
            zr_syslog('Waiting for the current file to finish.');
            $logged = true;
        }
        usleep(250000);
    }
}

/**
 * Return the last lines of a file.
 *
 * Reading starts at most $maxBytes before the end. When that window is not the start of the file, the first partial line is dropped.
 *
 * @param string $path File to read.
 * @param int $lines How many trailing lines to keep.
 * @param int $maxBytes Most bytes to read from the end. Defaults to 65536.
 * @return string The kept lines joined by newlines, or an empty string.
 */
function zr_tail(string $path, int $lines, int $maxBytes = 65536): string
{
    if (!is_file($path)) {
        return '';
    }
    $size = filesize($path);
    if ($size === false || $size === 0) {
        return '';
    }
    $fh = fopen($path, 'rb');
    if ($fh === false) {
        return '';
    }
    $read = (int)min($size, max(1, $maxBytes));
    if (fseek($fh, -$read, SEEK_END) !== 0) {
        fclose($fh);
        return '';
    }
    $data = fread($fh, $read);
    fclose($fh);
    if (!is_string($data) || $data === '') {
        return '';
    }
    if ($read < $size) {
        $pos = strpos($data, "\n");
        if ($pos !== false) {
            $data = substr($data, $pos + 1);
        }
    }
    $all = explode("\n", rtrim($data, "\n"));
    if (count($all) > $lines) {
        $all = array_slice($all, -$lines);
    }
    return implode("\n", $all);
}

/**
 * Find the zfs binary.
 *
 * /usr/sbin/zfs is tried first, then /usr/bin/zfs.
 *
 * @return string|null Executable path, or null when neither is installed.
 */
function zr_zfs_bin(): ?string
{
    foreach (['/usr/sbin/zfs', '/usr/bin/zfs'] as $bin) {
        if (is_executable($bin)) {
            return $bin;
        }
    }
    return null;
}

/**
 * List ZFS filesystems mounted under /mnt.
 *
 * Datasets whose mount point is -, legacy, none, or empty are skipped. The list is sorted by mount point.
 *
 * @return list<array{dataset: string, mountpoint: string}> One row per filesystem.
 */
function zr_mountpoints(): array
{
    $bin = zr_zfs_bin();
    if ($bin === null) {
        return [];
    }
    $out = [];
    $rc = 0;
    exec(escapeshellarg($bin) . ' list -H -o name,mountpoint -t filesystem 2>/dev/null', $out, $rc);
    if ($rc !== 0) {
        return [];
    }
    $list = [];
    foreach ($out as $line) {
        $parts = preg_split('/\t+/', trim($line));
        if (!is_array($parts) || count($parts) < 2) {
            continue;
        }
        [$dataset, $mount] = [$parts[0], $parts[1]];
        if ($mount === '-' || $mount === 'legacy' || $mount === 'none' || $mount === '') {
            continue;
        }
        if (!str_starts_with($mount, '/mnt/')) {
            continue;
        }
        $list[] = ['dataset' => $dataset, 'mountpoint' => $mount];
    }
    usort($list, static fn(array $a, array $b): int => strcmp($a['mountpoint'], $b['mountpoint']));
    return $list;
}

/**
 * List the ZFS volumes a path may be chosen from.
 *
 * A volume is a mounted filesystem that is not inside another mounted filesystem. Nested datasets stay inside their volume and are reached by browsing that volume.
 * Pass the mount points already collected for the page to avoid a second zfs list. With no list, the mounts are read again.
 *
 * @param list<string>|null $mounts Mount points from zr_mountpoints(). Null reads them.
 * @return list<string> Volume mount points, sorted, without a trailing slash.
 */
function zr_zfs_volumes(?array $mounts = null): array
{
    static $cached = null;
    $read = $mounts === null;
    if ($read && is_array($cached)) {
        return $cached;
    }
    if ($read) {
        $mounts = array_column(zr_mountpoints(), 'mountpoint');
    }
    $clean = [];
    foreach ($mounts as $mount) {
        if (!is_string($mount)) {
            continue;
        }
        $mount = rtrim($mount, '/');
        if ($mount !== '') {
            $clean[$mount] = $mount;
        }
    }
    $tops = [];
    foreach ($clean as $mount) {
        $nested = false;
        foreach ($clean as $other) {
            if ($other !== $mount && str_starts_with($mount, $other . '/')) {
                $nested = true;
                break;
            }
        }
        if (!$nested) {
            $tops[] = $mount;
        }
    }
    sort($tops, SORT_STRING);
    if ($read) {
        $cached = $tops;
    }
    return $tops;
}

/**
 * Resolve a directory the picker is allowed to show.
 *
 * / and /mnt are the picker root, where the volumes are listed. They are not a folder that can be chosen.
 * Any other path must be a real directory on or under a volume. .. is folded before the check. A symlink whose target leaves the volume is rejected.
 *
 * @param string $path Requested directory.
 * @return string|null /mnt for the picker root, the real directory when it is on a volume, or null when it is refused.
 */
function zr_browse_dir(string $path): ?string
{
    $parts = [];
    foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $part;
    }
    $canon = '/' . implode('/', $parts);
    if ($canon === '/' || $canon === '/mnt') {
        return '/mnt';
    }
    $real = realpath($canon);
    if ($real === false || !is_dir($real)) {
        return null;
    }
    foreach (zr_zfs_volumes() as $volume) {
        $root = realpath($volume);
        if ($root === false) {
            continue;
        }
        if ($real === $root || str_starts_with($real, $root . '/')) {
            return $real;
        }
    }
    return null;
}

/**
 * Start a rewrite in the background.
 *
 * The array must be Started, no rewrite may already be running, and the root must be an existing directory whose pool is online. A missing health reading also refuses the start.
 * A reset deletes saved progress and the script scans again. Otherwise the saved progress is staged into /tmp and the script continues from next_index when the root matches.
 * The process is started with setsid and nohup. This function waits up to about three seconds for the rewrite pid file to appear.
 *
 * @param array<string, string> $cfg Normalized settings.
 * @param bool $reset True to discard saved progress and scan again.
 * @return array{ok: bool, error?: string, pid?: int} pid is present only on success.
 */
function zr_launch(array $cfg, bool $reset): array
{
    if (!zr_array_started()) {
        return ['ok' => false, 'error' => 'The array is stopped.'];
    }
    if (zr_running()['running']) {
        return ['ok' => false, 'error' => 'A rewrite is already running.'];
    }
    $root = zr_valid_root((string)$cfg['root'], true);
    if ($root === null) {
        return ['ok' => false, 'error' => 'Choose a directory under /mnt that exists.'];
    }
    $pool = zr_pool_for_path($root);
    $health = $pool !== '' ? zr_pool_health_cli($pool) : null;
    if (zr_start_blocked($pool, $health)) {
        $message = zr_pool_block_message($pool, $health);
        zr_syslog('rewrite refused: ' . $message);
        return ['ok' => false, 'error' => $message];
    }
    $min = zr_valid_min_size((string)$cfg['min_size']);
    if ($min === null) {
        return ['ok' => false, 'error' => 'Minimum size must be auto, or a size such as 1M or 2G.'];
    }
    $sleep = zr_valid_sleep((string)$cfg['sleep_ms']);
    if ($sleep === null) {
        return ['ok' => false, 'error' => 'Sleep must be a whole number of milliseconds from 0 to 3600000.'];
    }
    $physical = zr_yes_no((string)($cfg['physical'] ?? 'yes'));
    if ($physical === null) {
        return ['ok' => false, 'error' => 'Choose yes or no for physical rewrite.'];
    }
    $order = zr_valid_order((string)($cfg['order'] ?? 'largest'));
    if ($order === null) {
        return ['ok' => false, 'error' => 'Choose largest to smallest, or oldest to newest.'];
    }
    $scope = zr_valid_order_scope((string)($cfg['order_scope'] ?? 'tree'));
    if ($scope === null) {
        return ['ok' => false, 'error' => 'Choose the entire tree, or individual folders.'];
    }
    if (!zr_ensure_dir(ZR_LIVE)) {
        return ['ok' => false, 'error' => 'Could not create /tmp/zfs.rewrite, or it is not owned by root.'];
    }
    if ($reset) {
        zr_clear_saved_progress();
    } else {
        zr_stage_live_progress();
    }
    $priorStop = zr_stop_reason();
    zr_clear_stop();
    $state = $reset ? [] : zr_read_json(ZR_LIVE . '/zfs-rewrite-state.json');
    $startIndex = 0;
    if (!$reset && (($state['root'] ?? '') === $root)) {
        $startIndex = (int)($state['next_index'] ?? 0);
    }
    $run = [
        'started_at' => time(),
        'start_index' => $startIndex,
        'root' => $root,
        'min_size' => $min,
        'sleep_ms' => $sleep,
        'physical' => $physical === 'yes',
        'order' => $order,
        'order_scope' => $scope,
        'reset' => $reset,
        'stop_file' => ZR_STOP,
    ];
    file_put_contents(ZR_RUN, json_encode($run, JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
    file_put_contents(ZR_PROGRESS, '');
    $args = [
        '--root=' . $root,
        '--state=' . ZR_LIVE . '/zfs-rewrite-state.json',
        '--log=' . '/dev/null',
        '--lock=' . ZR_LOCK,
        '--sleep-ms=' . (string)$sleep,
        '--min-size=' . $min,
        '--order=' . $order,
        '--order-scope=' . $scope,
    ];
    if ($physical === 'yes') {
        $args[] = '--physical';
    }
    if ($reset) {
        $args[] = '--reset-state';
    }
    $cmd = 'setsid nohup ' . escapeshellarg(ZR_START) . ' '
        . implode(' ', array_map('escapeshellarg', $args))
        . ' >> ' . escapeshellarg(ZR_PROGRESS) . ' 2>&1 < /dev/null & echo $!';
    shell_exec($cmd);
    $pid = 0;
    for ($i = 0; $i < 30; $i++) {
        $got = (int)trim((string)@file_get_contents(ZR_PID));
        if (zr_is_ours($got)) {
            $pid = $got;
            break;
        }
        usleep(100000);
    }
    if ($pid <= 1) {
        $keep = zr_stop_kept_after_launch($priorStop, false);
        if ($keep !== '') {
            zr_write_stop($keep);
        }
        $tail = trim(zr_tail(ZR_PROGRESS, 6, 4096));
        zr_syslog('rewrite did not stay running' . ($tail !== '' ? ': ' . $tail : ''));
        return [
            'ok' => false,
            'error' => $tail !== '' ? $tail : 'The rewrite did not stay running.',
        ];
    }
    zr_syslog('Live run started' . ($reset ? ' from a new scan' : '') . " at {$root}");
    return ['ok' => true, 'pid' => $pid];
}

/**
 * Format a byte count as K, M, G, or T.
 *
 * The base is 1024. A negative count is formatted with a leading minus. When rounding would show 1024 of a unit below T, the next unit is used.
 *
 * @param int $bytes Byte count. Negative values are allowed.
 * @param int $places Digits after the decimal point. Defaults to 2.
 * @return string A number and a unit, such as 1.50G.
 */
function zr_format_space(int $bytes, int $places = 2): string
{
    if ($bytes < 0) {
        return '-' . zr_format_space(-$bytes, $places);
    }
    $scale = [
        'T' => 1024 ** 4,
        'G' => 1024 ** 3,
        'M' => 1024 ** 2,
        'K' => 1024,
    ];
    $unit = 'K';
    foreach ($scale as $name => $threshold) {
        if ($bytes >= $threshold) {
            $unit = $name;
            break;
        }
    }
    $order = ['K', 'M', 'G', 'T'];
    $value = $bytes / $scale[$unit];
    if ($unit !== 'T' && round($value, $places) >= 1024) {
        $unit = $order[array_search($unit, $order, true) + 1];
        $value = $bytes / $scale[$unit];
    }
    return sprintf("%.{$places}f%s", $value, $unit);
}

/**
 * Format a transfer rate.
 *
 * The units are KB/s, MB/s, and GB/s on a 1024 base, with one decimal place. A value that rounds to 1024 of a smaller unit uses the next unit.
 *
 * @param float $bytesPerSec Bytes per second. Expected to be zero or positive.
 * @return string A rate such as 786.4MB/s.
 */
function zr_format_rate(float $bytesPerSec): string
{
    $units = ['GB/s' => 1024 ** 3, 'MB/s' => 1024 ** 2, 'KB/s' => 1024];
    $unit = 'KB/s';
    $scale = 1024;
    foreach ($units as $name => $threshold) {
        if ($bytesPerSec >= $threshold) {
            $unit = $name;
            $scale = $threshold;
            break;
        }
    }
    $value = $bytesPerSec / $scale;
    if ($unit !== 'GB/s' && round($value, 1) >= 1024) {
        $next = $unit === 'KB/s' ? 'MB/s' : 'GB/s';
        $value = $bytesPerSec / $units[$next];
        $unit = $next;
    }
    return sprintf('%.1f%s', $value, $unit);
}

/**
 * Format an ISO timestamp as a clock time.
 *
 * The pattern is M j, Y g:i A. An empty string or a value date_create() rejects returns an empty string.
 *
 * @param string $iso Timestamp stored in the state, or an empty string.
 * @return string Display clock time, or an empty string.
 */
function zr_format_kickoff(string $iso): string
{
    if ($iso === '') {
        return '';
    }
    $when = date_create($iso);
    if ($when === false) {
        return '';
    }
    return $when->format('M j, Y g:i A');
}

/**
 * Format a unix time in a timezone.
 *
 * The pattern is M j, Y g:i A. The timestamp is treated as UTC and then shown in $zone.
 *
 * @param int $timestamp Unix time.
 * @param DateTimeZone $zone Zone to display.
 * @return string Display clock time.
 */
function zr_format_clock(int $timestamp, DateTimeZone $zone): string
{
    return (new DateTimeImmutable('@' . $timestamp))->setTimezone($zone)->format('M j, Y g:i A');
}

/**
 * Format a number of seconds as a short duration.
 *
 * A day or more is shown as days and hours. Under a day, hours and minutes are shown. Under an hour, minutes are shown. Under a minute, seconds are shown. A negative count is treated as zero.
 *
 * @param int $seconds Elapsed or remaining seconds.
 * @return string A duration such as 16h 12m.
 */
function zr_format_duration(int $seconds): string
{
    $seconds = max(0, $seconds);
    $days = intdiv($seconds, 86400);
    $seconds %= 86400;
    $hours = intdiv($seconds, 3600);
    $seconds %= 3600;
    $minutes = intdiv($seconds, 60);
    if ($days > 0) {
        return $days . 'd ' . $hours . 'h';
    }
    if ($hours > 0) {
        return $hours . 'h ' . $minutes . 'm';
    }
    if ($minutes > 0) {
        return $minutes . 'm';
    }
    return $seconds . 's';
}

/**
 * Format a byte difference.
 *
 * A positive difference gets a leading plus. Zero and negative differences use zr_format_space() as-is, so a negative value already has its minus.
 *
 * @param int $bytes Difference in bytes.
 * @param int $places Digits after the decimal point. Defaults to 2.
 * @return string A signed size.
 */
function zr_format_signed_space(int $bytes, int $places = 2): string
{
    if ($bytes > 0) {
        return '+' . zr_format_space($bytes, $places);
    }
    return zr_format_space($bytes, $places);
}

/**
 * Format a byte difference as signed megabytes.
 *
 * The divisor is 1048576. The sign is always present, including for zero.
 *
 * @param int $bytes Difference in bytes.
 * @return string A value such as +1.25 MB.
 */
function zr_format_signed_mb(int $bytes): string
{
    return sprintf('%+.2f MB', $bytes / 1048576);
}

/**
 * Return the pool that holds a path.
 *
 * The dataset comes from the longest matching mount point. The pool is the text before the first slash. A name with characters outside the pool name set returns an empty string.
 *
 * @param string $path File or directory path.
 * @return string Pool name, or an empty string.
 */
function zr_pool_for_path(string $path): string
{
    $dataset = zr_dataset_for_path($path);
    if ($dataset === null || $dataset === '') {
        return '';
    }
    $pool = explode('/', $dataset, 2)[0];
    if (!preg_match('/^[A-Za-z0-9_.:-]+$/', $pool)) {
        return '';
    }
    return $pool;
}

/**
 * Accept a pool health word.
 *
 * The known words are ONLINE, DEGRADED, FAULTED, OFFLINE, UNAVAIL, REMOVED, and SUSPENDED. Letter case is ignored.
 *
 * @param mixed $value Health text from zpool, or some other JSON value.
 * @return string|null The upper-case word, or null.
 */
function zr_pool_health_text(mixed $value): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $health = strtoupper(trim($value));
    if (!in_array($health, ['ONLINE', 'DEGRADED', 'FAULTED', 'OFFLINE', 'UNAVAIL', 'REMOVED', 'SUSPENDED'], true)) {
        return null;
    }
    return $health;
}

/**
 * Read pool health with zpool list.
 *
 * The command is zpool list -H -o health. A pool name outside the allowed set is not passed to the command.
 *
 * @param string $pool Pool name.
 * @return string|null Health word, or null when the command fails.
 */
function zr_pool_health_cli(string $pool): ?string
{
    if (!preg_match('/^[A-Za-z0-9_.:-]+$/', $pool)) {
        return null;
    }
    $out = [];
    $rc = 0;
    exec('zpool list -H -o health ' . escapeshellarg($pool) . ' 2>/dev/null', $out, $rc);
    if ($rc !== 0 || $out === []) {
        return null;
    }
    return zr_pool_health_text($out[0]);
}

/**
 * Report whether a rewrite must not start.
 *
 * A named pool starts only when its health is ONLINE. A missing health reading blocks the start. An empty pool name does not, because the path did not map to a pool.
 *
 * @param string $pool Pool name. Empty when the path did not map to a pool.
 * @param string|null $health Health word, or null when it could not be read.
 * @return bool True when the start must be refused.
 */
function zr_start_blocked(string $pool, ?string $health): bool
{
    return $pool !== '' && $health !== 'ONLINE';
}

/**
 * Explain why a pool blocked a rewrite.
 *
 * DEGRADED keeps the existing sentence. Any other known word is shown as stored. A missing reading says the health could not be read.
 *
 * @param string $pool Pool name.
 * @param string|null $health Health word, or null when it could not be read.
 * @return string Sentence for the page and the system log.
 */
function zr_pool_block_message(string $pool, ?string $health): string
{
    if ($health === null || $health === '') {
        return 'Pool ' . $pool . ' health could not be read. A rewrite will not start until the pool is online.';
    }
    $word = $health === 'DEGRADED' ? 'degraded' : $health;
    return 'Pool ' . $pool . ' is ' . $word . '. A rewrite will not start until the pool is online.';
}

/**
 * Find the dataset mounted at a path.
 *
 * The longest mount point that is the path, or a parent of the path, wins. Mounts outside /mnt are not in the list.
 *
 * @param string $path File or directory path. A trailing slash is ignored.
 * @return string|null Dataset name, or null when no mount matches.
 */
function zr_dataset_for_path(string $path): ?string
{
    $path = rtrim($path, '/');
    if ($path === '') {
        return null;
    }
    $best = null;
    $bestLen = -1;
    foreach (zr_mountpoints() as $row) {
        $mount = rtrim((string)$row['mountpoint'], '/');
        if ($mount === '') {
            continue;
        }
        if ($path === $mount || str_starts_with($path . '/', $mount . '/')) {
            if (strlen($mount) > $bestLen) {
                $best = (string)$row['dataset'];
                $bestLen = strlen($mount);
            }
        }
    }
    return $best;
}

/**
 * Read a non-negative byte count from JSON.
 *
 * An int is accepted when it is zero or positive. A string is accepted only when it is all digits. Floats and other types are rejected so a decoded float cannot silently truncate.
 *
 * @param mixed $value A JSON value parsed with JSON_BIGINT_AS_STRING, or a native int.
 * @return int|null The byte count, or null.
 */
function zr_json_bytes(mixed $value): ?int
{
    if (is_int($value)) {
        return $value >= 0 ? $value : null;
    }
    if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
        return (int)$value;
    }
    return null;
}

/**
 * Return the pool recorded on a run state.
 *
 * A free_baseline with one pool uses that name. Otherwise the pool is taken from starting_dataset, then from the state's root path, then from the first baseline key.
 *
 * @param array<string, mixed> $state Rewrite state object.
 * @return string Pool name, or an empty string.
 */
function zr_pool_name(array $state): string
{
    $baseline = $state['free_baseline'] ?? null;
    if (is_array($baseline) && count($baseline) === 1) {
        return (string)array_key_first($baseline);
    }
    $dataset = trim((string)($state['starting_dataset'] ?? ''));
    if ($dataset === '' && !empty($state['root'])) {
        $dataset = zr_dataset_for_path((string)$state['root']) ?? '';
    }
    if ($dataset !== '') {
        return explode('/', $dataset, 2)[0];
    }
    if (is_array($baseline) && $baseline !== []) {
        return (string)array_key_first($baseline);
    }
    return '';
}

/**
 * Read a percent from 0 to 100.
 *
 * An int or a digit string is accepted in that range. A string such as 12.5% is rounded to an int. Values outside 0 through 100 are rejected.
 *
 * @param mixed $value JSON fragmentation or a similar field.
 * @return int|null Whole percent, or null.
 */
function zr_json_percent(mixed $value): ?int
{
    if (is_int($value) || (is_string($value) && preg_match('/^\d+$/', $value) === 1)) {
        $n = (int)$value;
        return ($n >= 0 && $n <= 100) ? $n : null;
    }
    if (is_string($value) && preg_match('/^(\d+(?:\.\d+)?)%$/', trim($value), $m) === 1) {
        $n = (int)round((float)$m[1]);
        return ($n >= 0 && $n <= 100) ? $n : null;
    }
    return null;
}

/**
 * Format fragmentation for a single line of text.
 *
 * Null returns an empty string so the caller can append this to a sentence.
 *
 * @param int|null $frag Whole percent, or null when zpool did not report one.
 * @return string A phrase such as ' (12% fragmentation)', or an empty string.
 */
function zr_format_frag(?int $frag): string
{
    if ($frag === null) {
        return '';
    }
    return ' (' . $frag . '% fragmentation)';
}

/**
 * Format allocated space, free space, and fragmentation as separate lines.
 *
 * A null field is omitted. Sizes use three decimal places.
 *
 * @param int|null $allocated Allocated bytes, or null.
 * @param int|null $free Free bytes, or null.
 * @param int|null $frag Fragmentation percent, or null.
 * @return string Lines joined by newlines. May be empty.
 */
function zr_format_pool_facts(?int $allocated, ?int $free, ?int $frag): string
{
    $lines = [];
    if ($allocated !== null) {
        $lines[] = zr_format_space($allocated, 3) . ' allocated';
    }
    if ($free !== null) {
        $lines[] = zr_format_space($free, 3) . ' free';
    }
    if ($frag !== null) {
        $lines[] = $frag . '% frag';
    }
    return implode("\n", $lines);
}

/**
 * Read free, allocated, size, fragmentation, and health from one zpool JSON object.
 *
 * Free space must be present. The other fields are null when the JSON does not have them. Health is only the word stored on this object. The caller asks zpool again when that word is missing.
 *
 * @param array<string, mixed> $entry One pool object from zpool list -pj.
 * @return array{free: int, allocated: int|null, size: int|null, frag: int|null, health: string|null}|null Null when free space is missing.
 */
function zr_pool_entry(array $entry): ?array
{
    $free = zr_json_bytes($entry['properties']['free']['value'] ?? ($entry['free']['value'] ?? ($entry['free'] ?? null)));
    if ($free === null) {
        return null;
    }
    $allocated = zr_json_bytes($entry['properties']['allocated']['value'] ?? ($entry['allocated']['value'] ?? ($entry['allocated'] ?? ($entry['properties']['alloc']['value'] ?? ($entry['alloc']['value'] ?? ($entry['alloc'] ?? null))))));
    $size = zr_json_bytes($entry['properties']['size']['value'] ?? ($entry['size']['value'] ?? ($entry['size'] ?? null)));
    $frag = zr_json_percent($entry['properties']['fragmentation']['value'] ?? ($entry['fragmentation']['value'] ?? ($entry['fragmentation'] ?? null)));
    $health = zr_pool_health_text($entry['properties']['health']['value'] ?? ($entry['health']['value'] ?? ($entry['health'] ?? ($entry['state'] ?? null))));
    return ['free' => $free, 'allocated' => $allocated, 'size' => $size, 'frag' => $frag, 'health' => $health];
}

/**
 * Read the current pool numbers from zpool.
 *
 * The command is zpool list -pj. Health falls back to zpool list -H -o health when the JSON has no known health word. A pool name outside the allowed set is not passed to the command.
 *
 * @param string $pool Pool name.
 * @return array{free: int, allocated: int|null, size: int|null, frag: int|null, health: string|null}|null Null when zpool fails or free space is missing.
 */
function zr_pool_snapshot(string $pool): ?array
{
    if (!preg_match('/^[A-Za-z0-9_.:-]+$/', $pool)) {
        return null;
    }
    $out = [];
    $rc = 0;
    exec('zpool list -pj ' . escapeshellarg($pool) . ' 2>/dev/null', $out, $rc);
    if ($rc !== 0 || $out === []) {
        return null;
    }
    $json = json_decode(implode("\n", $out), true, 512, JSON_BIGINT_AS_STRING);
    if (!is_array($json) || !isset($json['pools']) || !is_array($json['pools'])) {
        return null;
    }
    $entry = $json['pools'][$pool] ?? null;
    if (!is_array($entry) && count($json['pools']) === 1) {
        $entry = reset($json['pools']);
    }
    if (!is_array($entry)) {
        return null;
    }
    $parsed = zr_pool_entry($entry);
    if ($parsed === null) {
        return null;
    }
    if ($parsed['health'] === null) {
        $parsed['health'] = zr_pool_health_cli($pool);
    }
    return $parsed;
}

/**
 * List every pool from one zpool list.
 *
 * The command is zpool list -pj with no pool name. Names are sorted. Allocated and free are formatted sizes. Frag is a percent. This list is a snapshot for the pool panel and is not cached.
 *
 * @return list<array{name: string, allocated: string, free: string, frag: string}> One row per pool that has free space.
 */
function zr_pool_rows(): array
{
    $out = [];
    $rc = 0;
    exec('zpool list -pj 2>/dev/null', $out, $rc);
    if ($rc !== 0 || $out === []) {
        return [];
    }
    $json = json_decode(implode("\n", $out), true, 512, JSON_BIGINT_AS_STRING);
    if (!is_array($json) || !isset($json['pools']) || !is_array($json['pools'])) {
        return [];
    }
    $rows = [];
    foreach ($json['pools'] as $name => $entry) {
        if (!is_string($name) || !preg_match('/^[A-Za-z0-9_.:-]+$/', $name) || !is_array($entry)) {
            continue;
        }
        $parsed = zr_pool_entry($entry);
        if ($parsed === null) {
            continue;
        }
        $rows[] = [
            'name' => $name,
            'allocated' => $parsed['allocated'] === null ? '' : zr_format_space($parsed['allocated'], 3),
            'free' => zr_format_space($parsed['free'], 3),
            'frag' => $parsed['frag'] === null ? '' : ((string)$parsed['frag'] . '%'),
        ];
    }
    usort($rows, static function (array $a, array $b): int {
        return strcmp($a['name'], $b['name']);
    });
    return $rows;
}

/**
 * Return pool numbers from the on-disk cache.
 *
 * The file is /tmp/zfs.rewrite/pool-free.json. It must be for this pool and must contain free, allocated, size, frag, health, and a timestamp.
 * When $freshOnly is true, a timestamp of 30 seconds or older is rejected.
 *
 * @param string $pool Pool name the cache must match.
 * @param bool $freshOnly True to require a cache younger than 30 seconds. Defaults to true.
 * @return array{free: int, allocated: int|null, size: int|null, frag: int|null, health: string|null}|null Null when the cache cannot be used.
 */
function zr_saved_pool_snapshot(string $pool, bool $freshOnly = true): ?array
{
    if (!is_file(ZR_POOL_CACHE)) {
        return null;
    }
    $saved = json_decode((string)file_get_contents(ZR_POOL_CACHE), true);
    if (!is_array($saved) || ($saved['pool'] ?? '') !== $pool || !isset($saved['bytes'], $saved['at'])) {
        return null;
    }
    if (!array_key_exists('frag', $saved) || !array_key_exists('health', $saved) || !array_key_exists('allocated', $saved) || !array_key_exists('size', $saved)) {
        return null;
    }
    if ($freshOnly && (time() - (int)$saved['at']) >= ZR_POOL_CACHE_SECONDS) {
        return null;
    }
    return [
        'free' => (int)$saved['bytes'],
        'allocated' => is_numeric($saved['allocated']) ? (int)$saved['allocated'] : null,
        'size' => is_numeric($saved['size']) ? (int)$saved['size'] : null,
        'frag' => is_numeric($saved['frag']) ? (int)$saved['frag'] : null,
        'health' => is_string($saved['health']) ? $saved['health'] : null,
    ];
}

/**
 * Return pool numbers, running zpool list at most once per 30 seconds.
 *
 * A fresh cache hit returns immediately. After zpool list, the cache timestamp is checked again before the file is replaced.
 * A newer copy written by another status call is kept, and the temp file from this call is removed.
 * When $refresh is false, a stale cache is reused and zpool list is not run. That keeps Current Pool Allocation on the publisher's 30 second pass during per-file status publishes.
 *
 * @param string $pool Pool name.
 * @param bool $refresh True to run zpool list when the fresh cache is missing. Defaults to true.
 * @return array{free: int, allocated: int|null, size: int|null, frag: int|null, health: string|null}|null Null when no snapshot is available.
 */
function zr_current_pool_snapshot(string $pool, bool $refresh = true): ?array
{
    $saved = zr_saved_pool_snapshot($pool, true);
    if ($saved !== null) {
        return $saved;
    }
    if (!$refresh) {
        return zr_saved_pool_snapshot($pool, false);
    }
    $snap = zr_pool_snapshot($pool);
    if ($snap === null) {
        return null;
    }
    $saved = zr_saved_pool_snapshot($pool, true);
    if ($saved !== null) {
        return $saved;
    }
    $payload = json_encode(['pool' => $pool, 'bytes' => $snap['free'], 'allocated' => $snap['allocated'] ?? null, 'size' => $snap['size'] ?? null, 'frag' => $snap['frag'], 'health' => $snap['health'] ?? null, 'at' => time()]);
    if ($payload === false) {
        return $snap;
    }
    $tmp = ZR_POOL_CACHE . '.' . getmypid();
    if (!zr_ensure_dir(ZR_LIVE) || file_put_contents($tmp, $payload) === false) {
        return $snap;
    }
    $saved = zr_saved_pool_snapshot($pool, true);
    if ($saved !== null) {
        @unlink($tmp);
        return $saved;
    }
    rename($tmp, ZR_POOL_CACHE);
    return $snap;
}

/**
 * Strip the rewrite root prefix from a file path for display.
 *
 * @param string $path Full file path.
 * @param string $root Rewrite root path.
 * @return string Relative path under $root, or $path unchanged when it does not start with $root.
 */
function zr_strip_root(string $path, string $root): string
{
    $root = rtrim(trim($root), '/');
    if ($path === '' || $root === '') {
        return $path;
    }
    $prefix = $root . '/';
    if (str_starts_with($path, $prefix)) {
        return substr($path, strlen($prefix));
    }
    return $path;
}

/**
 * Format a ZFS recordsize in bytes as a compact binary size (for example 128K or 1M).
 *
 * @param int $bytes Recordsize in bytes.
 * @return string Formatted size, or empty string when non-positive.
 */
function zr_format_recordsize(int $bytes): string
{
    if ($bytes <= 0) {
        return '';
    }
    $units = ['B', 'K', 'M', 'G', 'T'];
    $v = (float)$bytes;
    $i = 0;
    while ($v >= 1024 && $i < count($units) - 1) {
        $v /= 1024;
        $i++;
    }
    $text = abs($v - round($v)) < 0.0005 ? (string)(int)round($v) : rtrim(rtrim(sprintf('%.2f', $v), '0'), '.');
    return $text . $units[$i];
}

/**
 * Build the pool and work rows shown on the page.
 *
 * Pool rows show the free space saved at the start of the run, the current free space, and the difference.
 * Work rows show bytes done and remaining, then files done and remaining. Bytes done shows the size, then the percent in brackets, then the rate in parentheses while the run is moving.
 * A scan fills bytes remaining, files remaining, and the path currently being visited. The other rows stay empty.
 * When the state names no pool, $fallbackPool supplies the current allocation only. Starting allocation and the difference stay empty.
 * Starting Pool Allocation, Current Pool Allocation, Difference, and Bytes done can include a help tip for the page info icon.
 *
 * @param array<string, mixed> $state Rewrite state, including free_baseline.
 * @param array<string, int|float>|null $progress Counts and byte totals for the current position. Null when there is no list yet.
 * @param bool $scanning True while the tree walk has not finished. Defaults to false.
 * @param float $percent Percent done, from bytes when the file list has sizes, otherwise from the file index. Defaults to 0.
 * @param string $fallbackPool Pool for the saved path when no run has named a pool. Defaults to empty.
 * @param bool $refreshPool True to refresh Current Pool Allocation when the cache is stale. Defaults to true.
 * @param string $displayRoot Root prefix to strip from the displayed Current file path. Defaults to empty.
 * @return list<array{group: string, label: string, value: string, wide?: bool, extra?: string, help?: string}> Rows in display order.
 */
function zr_status_stats(array $state, ?array $progress = null, bool $scanning = false, float $percent = 0.0, string $fallbackPool = '', bool $refreshPool = true, string $displayRoot = ''): array
{
    $startHelp = 'Pool information at the start of the rewrite process.';
    $currentHelp = 'Updated every 30 seconds.';
    $diffHelp = 'Change in free space since the run started. You may see this decrease during a rewrite. Until the rewrite is completed, there are two copies of the file.';
    $bytesHelp = 'The rate averages all bytes rewritten over the time so far.';
    $stripRoot = $displayRoot !== '' ? $displayRoot : (string)($state['root'] ?? '');
    if ($scanning) {
        $filesRemain = is_array($progress) ? number_format((int)($progress['files_remain'] ?? 0)) : '0';
        $bytesRemain = is_array($progress) ? zr_format_space((int)($progress['bytes_remain'] ?? 0), 3) : '0.000K';
        $file = is_array($progress) ? trim((string)($progress['path'] ?? '')) : '';
        $fileSize = '';
        if ($file !== '' && is_array($progress) && isset($progress['size']) && is_numeric($progress['size'])) {
            $fileSize = zr_format_space((int)$progress['size'], 3);
        }
        $file = zr_strip_root($file, $stripRoot);
        return [
            ['group' => 'pool', 'label' => 'Starting Pool Allocation', 'value' => '', 'help' => $startHelp],
            ['group' => 'pool', 'label' => 'Current Pool Allocation', 'value' => '', 'help' => $currentHelp],
            ['group' => 'pool', 'label' => 'Difference', 'value' => '', 'help' => $diffHelp],
            ['group' => 'work', 'label' => 'Bytes done', 'value' => '', 'help' => $bytesHelp],
            ['group' => 'work', 'label' => 'Bytes remaining', 'value' => $bytesRemain],
            ['group' => 'work', 'label' => 'Files done', 'value' => ''],
            ['group' => 'work', 'label' => 'Files remaining', 'value' => $filesRemain],
            [
                'group' => 'file',
                'label' => 'Current file',
                'value' => $file,
                'wide' => true,
            ],
            ['group' => 'file', 'label' => 'Size', 'value' => $fileSize],
        ];
    }
    $pool = zr_pool_name($state);
    if ($pool === '') {
        $pool = $fallbackPool;
    }
    $start = null;
    $startFrag = null;
    $startAlloc = null;
    if ($pool !== '' && isset($state['free_baseline'][$pool]['free']) && is_numeric($state['free_baseline'][$pool]['free'])) {
        $start = (int)$state['free_baseline'][$pool]['free'];
        if (isset($state['free_baseline'][$pool]['frag']) && is_numeric($state['free_baseline'][$pool]['frag'])) {
            $startFrag = (int)$state['free_baseline'][$pool]['frag'];
        }
        if (isset($state['free_baseline'][$pool]['allocated']) && is_numeric($state['free_baseline'][$pool]['allocated'])) {
            $startAlloc = (int)$state['free_baseline'][$pool]['allocated'];
        }
    }
    $currentValue = '';
    $diffValue = '';
    $currentSnap = null;
    if ($pool !== '') {
        $currentSnap = zr_current_pool_snapshot($pool, $refreshPool);
        if ($currentSnap !== null) {
            $current = (int)$currentSnap['free'];
            $currentAlloc = isset($currentSnap['allocated']) && is_numeric($currentSnap['allocated']) ? (int)$currentSnap['allocated'] : null;
            $currentFrag = isset($currentSnap['frag']) && is_numeric($currentSnap['frag']) ? (int)$currentSnap['frag'] : null;
            $currentValue = zr_format_pool_facts($currentAlloc, $current, $currentFrag);
            if ($start !== null) {
                $diffValue = zr_format_signed_space($current - $start, 3);
            }
            if ($startAlloc === null && $start !== null && $currentAlloc !== null && isset($currentSnap['size']) && is_numeric($currentSnap['size']) && ($currentAlloc + $current) === (int)$currentSnap['size']) {
                $inferred = (int)$currentSnap['size'] - $start;
                if ($inferred >= 0) {
                    $startAlloc = $inferred;
                }
            }
        }
    }
    $startValue = '';
    if ($start !== null || $startAlloc !== null || $startFrag !== null) {
        $startValue = zr_format_pool_facts($startAlloc, $start, $startFrag);
    }
    $filesDone = '';
    $filesRemain = '';
    $bytesDone = '';
    $bytesRemain = '';
    if (is_array($progress)) {
        $filesDone = number_format((int)$progress['files_done']);
        $filesRemain = number_format((int)$progress['files_remain']);
        if (isset($progress['bytes_done'], $progress['bytes_remain'])) {
            $bytesDone = zr_format_space((int)$progress['bytes_done'], 3);
            $pct = sprintf('%.1f', $percent);
            if (str_ends_with($pct, '.0')) {
                $pct = substr($pct, 0, -2);
            }
            $bytesDone .= ' (' . $pct . '%)';
            if (isset($progress['bytes_rate']) && is_numeric($progress['bytes_rate']) && (float)$progress['bytes_rate'] > 0) {
                $bytesDone .= ' (' . zr_format_rate((float)$progress['bytes_rate']) . ')';
            }
            $bytesRemain = zr_format_space((int)$progress['bytes_remain'], 3);
        }
    }
    $file = trim((string)($state['current_file'] ?? ''));
    if ($file === '') {
        $file = trim((string)($state['last_path'] ?? ''));
    }
    $fileSize = '';
    if ($file !== '' && isset($state['current_size']) && is_numeric($state['current_size'])) {
        $fileSize = zr_format_space((int)$state['current_size'], 3);
    }
    $file = zr_strip_root($file, $stripRoot);
    $recordSize = '';
    if (isset($state['current_recordsize']) && is_numeric($state['current_recordsize']) && (int)$state['current_recordsize'] > 0) {
        $recordSize = zr_format_recordsize((int)$state['current_recordsize']);
    }
    return [
        ['group' => 'pool', 'label' => 'Starting Pool Allocation', 'value' => $startValue, 'help' => $startHelp],
        ['group' => 'pool', 'label' => 'Current Pool Allocation', 'value' => $currentValue, 'help' => $currentHelp],
        ['group' => 'pool', 'label' => 'Difference', 'value' => $diffValue, 'help' => $diffHelp],
        ['group' => 'work', 'label' => 'Bytes done', 'value' => $bytesDone, 'help' => $bytesHelp],
        ['group' => 'work', 'label' => 'Bytes remaining', 'value' => $bytesRemain],
        ['group' => 'work', 'label' => 'Files done', 'value' => $filesDone],
        ['group' => 'work', 'label' => 'Files remaining', 'value' => $filesRemain],
        [
            'group' => 'file',
            'label' => 'Current file',
            'value' => $file,
            'wide' => true,
        ],
        ['group' => 'file', 'label' => 'Size', 'value' => $fileSize],
    ];
}

/**
 * Flatten status rows into lines of text.
 *
 * Each line is the label, the value, and the extra text when that row has a file size beside the path. Empty lines are skipped.
 *
 * @param list<array<string, mixed>> $stats Rows from zr_status_stats().
 * @return list<string> One display line per non-empty row.
 */
function zr_stats_as_lines(array $stats): array
{
    $lines = [];
    foreach ($stats as $stat) {
        if (!is_array($stat)) {
            continue;
        }
        $line = trim((string)($stat['label'] ?? '') . ' ' . (string)($stat['value'] ?? ''));
        $extra = trim((string)($stat['extra'] ?? ''));
        if ($extra !== '') {
            $line .= '  ' . $extra;
        }
        if ($line !== '') {
            $lines[] = $line;
        }
    }
    return $lines;
}

/**
 * Delete saved progress when the user confirms a change that wipes the run.
 *
 * Refuses while a rewrite is running. On success the progress files and the stop file are removed, a fresh status is published, and a syslog line is written.
 *
 * @return array{ok: bool, error?: string} ok is false when a rewrite is running.
 */
function zr_clear_marker(): array
{
    if (zr_running()['running']) {
        return ['ok' => false, 'error' => 'A rewrite is running.'];
    }
    zr_clear_saved_progress();
    zr_clear_stop();
    zr_publish_status();
    zr_syslog('Saved progress cleared');
    return ['ok' => true];
}

/**
 * Clear a paused or stopped run and delete the saved settings.
 *
 * Refuses while a rewrite is running. Progress files, the stop file, and both settings files are removed. A fresh status is published so the page does not keep the previous message. The next page load uses the built-in defaults.
 *
 * @return array{ok: bool, error?: string} ok is false when a rewrite is running.
 */
function zr_reset_settings(): array
{
    if (zr_running()['running']) {
        return ['ok' => false, 'error' => 'A rewrite is running.'];
    }
    zr_clear_saved_progress();
    zr_clear_stop();
    @unlink(ZR_BOOT_CFG);
    zr_publish_status();
    zr_syslog('Settings reset to defaults');
    return ['ok' => true];
}

/**
 * List every recorded rewrite failure.
 *
 * errors in the state is the full list. The saved error file is used when the state has none. An older state that only kept last_error contributes that one row. Each row has a path and an exit code.
 *
 * @param array<string, mixed> $state Rewrite state.
 * @return list<array{path: string, exit_code: int}> Failures in the order they happened.
 */
function zr_error_list(array $state): array
{
    $rows = [];
    $source = $state['errors'] ?? null;
    if (!is_array($source) || $source === []) {
        $saved = zr_read_json(ZR_BOOT_DIR . '/zfs-rewrite-errors.json');
        $live = zr_read_json(ZR_LIVE . '/zfs-rewrite-errors.json');
        if (isset($live['errors']) && is_array($live['errors']) && $live['errors'] !== []) {
            $source = $live['errors'];
        } elseif (isset($saved['errors']) && is_array($saved['errors']) && $saved['errors'] !== []) {
            $source = $saved['errors'];
        } else {
            $source = isset($state['last_error']) && is_array($state['last_error']) ? [$state['last_error']] : [];
        }
    }
    foreach ($source as $row) {
        if (!is_array($row) || !isset($row['path']) || (string)$row['path'] === '') {
            continue;
        }
        $rows[] = [
            'path' => (string)$row['path'],
            'exit_code' => (int)($row['exit_code'] ?? 0),
        ];
    }
    return $rows;
}

/**
 * Summarize a progress state for the page.
 *
 * unfinished is true when total is positive and next_index has not reached it. percent is next_index divided by total, to one decimal place.
 *
 * @param array<string, mixed> $state State object. Missing keys count as zero or empty.
 * @return array{root: string, next_index: int, completed: int, failed: int, total: int, percent: float, last_path: string, last_error: mixed, updated_at: string, unfinished: bool}
 */
function zr_marker_summary(array $state): array
{
    $total = (int)($state['total'] ?? 0);
    $next = (int)($state['next_index'] ?? 0);
    return [
        'root' => (string)($state['root'] ?? ''),
        'next_index' => $next,
        'completed' => (int)($state['completed'] ?? 0),
        'failed' => (int)($state['failed'] ?? 0),
        'total' => $total,
        'percent' => $total > 0 ? round(100 * $next / $total, 1) : 0.0,
        'last_path' => (string)($state['last_path'] ?? ''),
        'last_error' => $state['last_error'] ?? null,
        'updated_at' => (string)($state['updated_at'] ?? ''),
        'unfinished' => $total > 0 && $next < $total,
    ];
}

/**
 * Return the sidecar path that lists the files for a state file.
 *
 * A state path ending in .json becomes the same path with .files.json. The suffix match is case-insensitive.
 *
 * @param string $statePath Path of the state JSON file.
 * @return string Path of the file-list snapshot.
 */
function zr_files_snapshot_path(string $statePath): string
{
    return preg_replace('/\.json$/i', '', $statePath) . '.files.json';
}

/**
 * Return cumulative file sizes for the file-list snapshot.
 *
 * Index 0 is 0. Index n is the total size of the first n files, so a next_index selects bytes done and bytes remaining.
 * The result is cached in /tmp/zfs.rewrite/byte-prefix.json and reused until the snapshot path, mtime, or size changes.
 *
 * @param string $snapshotPath Path of the .files.json snapshot.
 * @return list<int>|null The prefix, or null when the snapshot is missing or has no files array.
 */
function zr_byte_prefix(string $snapshotPath): ?array
{
    if (!is_file($snapshotPath)) {
        return null;
    }
    $mtime = filemtime($snapshotPath);
    $bytesOnDisk = filesize($snapshotPath);
    if ($mtime === false || $bytesOnDisk === false) {
        return null;
    }
    $cache = ZR_BYTE_PREFIX;
    if (is_file($cache)) {
        $saved = json_decode((string)file_get_contents($cache), true);
        if (is_array($saved) && ($saved['path'] ?? '') === $snapshotPath && ($saved['mtime'] ?? null) === $mtime && ($saved['size'] ?? null) === $bytesOnDisk && isset($saved['prefix']) && is_array($saved['prefix'])) {
            return array_map('intval', $saved['prefix']);
        }
    }
    $raw = file_get_contents($snapshotPath);
    $snapshot = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($snapshot) || !isset($snapshot['files']) || !is_array($snapshot['files'])) {
        return null;
    }
    $prefix = [0];
    $sum = 0;
    foreach ($snapshot['files'] as $entry) {
        if (is_array($entry) && isset($entry['size']) && is_numeric($entry['size'])) {
            $sum += (int)$entry['size'];
        }
        $prefix[] = $sum;
    }
    $payload = json_encode(['path' => $snapshotPath, 'mtime' => $mtime, 'size' => $bytesOnDisk, 'prefix' => $prefix]);
    if ($payload !== false && zr_ensure_dir(ZR_LIVE)) {
        $tmp = $cache . '.' . getmypid();
        if (file_put_contents($tmp, $payload) !== false) {
            rename($tmp, $cache);
        }
    }
    return $prefix;
}

/**
 * Build the status object the page displays.
 *
 * phase is one of offline, scanning, stopping, running, finished, stopped, paused, or idle.
 * stopped means the user asked to stop and the run is unfinished. paused is an unfinished run with no user stop, which resume may continue.
 * An empty $requestedRoot uses the saved root when choosing pool health. cfg_root is always the saved root, even when the request names another path.
 * When no run has started, Current Pool Allocation uses the saved path's pool. A path chosen on the form does not change that number until it is saved.
 * degraded is true when the pool health is a known word other than ONLINE. A missing health reading leaves it false here. zr_launch() still refuses that reading from a live zpool query. Bytes done shows the size, then the percent in brackets, then the rate. The rate clock stops at the state's updated_at.
 * errors is every recorded failure, one path and exit code each. An older state that only kept last_error contributes that one row.
 *
 * @param string $requestedRoot Root chosen on this tab. Empty uses the saved setting for pool health.
 * published_at is the time the progress files were read. The page ignores an older message that arrives later.
 * @param bool $refreshPool True to refresh Current Pool Allocation when the cache is stale. Defaults to true. Per-file publishes pass false so pool numbers stay on the 30 second publisher.
 *
 * @return array<string, mixed> Status fields consumed by zrApply(). Includes phase, running, progress counts, clocks, stats, errors, pool, cfg_root, run_pool, degraded, and published_at.
 */
function zr_status(string $requestedRoot = '', bool $refreshPool = true): array
{
    $publishedAt = microtime(true);
    $running = zr_running();
    $statePath = zr_status_state_path($running['running']);
    $run = $running['running'] ? zr_read_json(ZR_RUN) : [];
    $activeState = zr_read_json($statePath);
    $live = zr_marker_summary($activeState);
    $stop = zr_stop_reason();
    $total = (int)($activeState['total'] ?? 0);
    $next = (int)($activeState['next_index'] ?? 0);
    $startedAt = (int)($run['started_at'] ?? 0);
    $updatedRaw = (string)($activeState['updated_at'] ?? '');
    $updatedAt = $updatedRaw !== '' ? (int)strtotime($updatedRaw) : 0;
    $scanning = $running['running'] && ($updatedAt === 0 || ($startedAt > 0 && $updatedAt + 1 < $startedAt));

    if (!zr_array_started()) {
        $phase = 'offline';
    } elseif ($running['running'] && $stop !== '') {
        $phase = 'stopping';
    } elseif ($running['running'] && $scanning) {
        $phase = 'scanning';
    } elseif ($running['running']) {
        $phase = 'running';
    } elseif ($total > 0 && $next >= $total) {
        $phase = 'finished';
    } elseif ($total > 0 && $next < $total && $stop === 'user') {
        $phase = 'stopped';
    } elseif ($total > 0 && $next < $total) {
        $phase = 'paused';
    } else {
        $phase = 'idle';
    }

    $current = '';
    if ($running['running'] && !empty($activeState['current_file'])) {
        $current = (string)$activeState['current_file'];
    }
    if ($current === '' && !empty($activeState['last_path'])) {
        $current = (string)$activeState['last_path'];
    }

    $eta = null;
    if (in_array($phase, ['running', 'stopping'], true) && isset($activeState['eta_seconds']) && is_numeric($activeState['eta_seconds'])) {
        $eta = (int)$activeState['eta_seconds'];
    }
    $showProgress = !in_array($phase, ['scanning', 'offline', 'idle'], true) && $total > 0;
    $prefix = $showProgress ? zr_byte_prefix(zr_files_snapshot_path($statePath)) : null;
    $bytesDone = null;
    $bytesRemain = null;
    if (is_array($prefix)) {
        $fileCount = count($prefix) - 1;
        $doneTo = max(0, min($next, $fileCount));
        $bytesDone = $prefix[$doneTo];
        $bytesRemain = $prefix[$fileCount] - $prefix[$doneTo];
    }
    $progress = null;
    if ($showProgress) {
        $filesDone = max(0, min($next, $total));
        $progress = [
            'files_done' => $filesDone,
            'files_remain' => $total - $filesDone,
        ];
        if ($bytesDone !== null && $bytesRemain !== null) {
            $progress['bytes_done'] = $bytesDone;
            $progress['bytes_remain'] = $bytesRemain;
            if (in_array($phase, ['running', 'stopping'], true) && is_array($prefix) && isset($run['start_index']) && is_numeric($run['start_index']) && $startedAt > 0) {
                $fileCount = count($prefix) - 1;
                $from = max(0, min((int)$run['start_index'], $fileCount));
                $to = max(0, min($next, $fileCount));
                // Finished bytes stay put until the next file is taken, so the clock must too.
                $elapsed = $updatedAt > $startedAt ? $updatedAt - $startedAt : 0;
                if ($elapsed > 0 && $to > $from) {
                    $doneThisRun = $prefix[$to] - $prefix[$from];
                    if ($doneThisRun > 0) {
                        $progress['bytes_rate'] = $doneThisRun / $elapsed;
                    }
                }
            }
        }
    }
    if ($bytesDone !== null && $bytesRemain !== null && ($bytesDone + $bytesRemain) > 0) {
        $percent = round(100 * $bytesDone / ($bytesDone + $bytesRemain), 1);
    } else {
        $percent = $total > 0 ? round(100 * $next / $total, 1) : 0.0;
    }

    if ($phase === 'scanning') {
        $scanRaw = @file_get_contents(ZR_SCAN);
        $scan = is_string($scanRaw) ? json_decode($scanRaw, true) : null;
        $progress = [
            'files_remain' => is_array($scan) ? (int)($scan['files'] ?? 0) : 0,
            'bytes_remain' => is_array($scan) ? (int)($scan['bytes'] ?? 0) : 0,
            'path' => is_array($scan) ? (string)($scan['path'] ?? '') : '',
            'size' => is_array($scan) && isset($scan['size']) && is_numeric($scan['size']) ? (int)$scan['size'] : null,
        ];
        $percent = 0.0;
        $total = 0;
        $next = 0;
        $current = '';
        $activeState['last_path'] = '';
        $activeState['last_error'] = null;
        $activeState['errors'] = [];
        $activeState['current_file'] = '';
    }

    $cfgRoot = (string)(zr_read_cfg()['root'] ?? '');
    $poolRoot = zr_root_syntax($requestedRoot) ?? $cfgRoot;
    $poolName = $poolRoot !== '' ? zr_pool_for_path($poolRoot) : '';
    $savedPool = $cfgRoot !== '' ? zr_pool_for_path($cfgRoot) : '';
    $fallbackPool = zr_pool_name($activeState) === '' ? $savedPool : '';
    $runRoot = (string)($activeState['root'] ?? ($run['root'] ?? ''));
    $displayRoot = $runRoot !== '' ? $runRoot : $cfgRoot;
    $spaceStats = zr_status_stats($activeState, $progress, $phase === 'scanning', $percent, $fallbackPool, $refreshPool, $displayRoot);
    $spaceLines = zr_stats_as_lines($spaceStats);
    $runPool = $runRoot !== '' ? zr_pool_for_path($runRoot) : '';
    $poolHealth = null;
    if ($poolName !== '') {
        $poolSnap = zr_current_pool_snapshot($poolName, $refreshPool);
        $poolHealth = is_array($poolSnap) ? ($poolSnap['health'] ?? null) : null;
    }
    $started = '';
    $elapsed = '';
    $finish = '';
    if ($phase !== 'scanning') {
        $createdRaw = (string)($activeState['created_at'] ?? '');
        $created = $createdRaw !== '' ? date_create($createdRaw) : false;
        if ($created instanceof DateTime) {
            $started = $created->format('M j, Y g:i A');
            $origin = $created->getTimestamp();
            $end = time();
            if ($phase === 'finished' && $updatedAt > $origin) {
                $end = $updatedAt;
            }
            if ($end >= $origin) {
                $elapsed = zr_format_duration($end - $origin);
            }
            if ($eta !== null && $updatedAt > 0) {
                $finish = zr_format_clock($updatedAt + $eta, $created->getTimezone());
            }
        }
    }
    return [
        'phase' => $phase,
        'running' => $running['running'],
        'pid' => $running['pid'],
        'stop_reason' => $stop,
        'root' => (string)($activeState['root'] ?? ($run['root'] ?? '')),
        'next_index' => $next,
        'completed' => (int)($activeState['completed'] ?? 0),
        'failed' => (int)($activeState['failed'] ?? 0),
        'total' => $total,
        'percent' => $percent,
        'last_path' => (string)($activeState['last_path'] ?? ''),
        'current' => $current,
        'last_error' => $activeState['last_error'] ?? null,
        'errors' => zr_error_list($activeState),
        'updated_at' => $updatedRaw,
        'started' => $started,
        'elapsed' => $elapsed,
        'finish' => $finish,
        'eta_seconds' => $eta,
        'stats' => $spaceStats,
        'free_line' => implode("\n", $spaceLines),
        'free_lines' => $spaceLines,
        'marker' => ZR_STATE,
        'live' => $live,
        'zfs' => zr_zfs_bin() !== null,
        'pool' => $poolName,
        'cfg_root' => $cfgRoot,
        'run_pool' => $runPool,
        'pool_health' => $poolHealth,
        'degraded' => is_string($poolHealth) && zr_start_blocked($poolName, $poolHealth),
        'published_at' => $publishedAt,
    ];
}
