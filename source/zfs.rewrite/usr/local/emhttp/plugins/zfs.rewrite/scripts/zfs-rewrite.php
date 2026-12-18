#!/usr/bin/env php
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

/**
 * zfs_rewrite_tree_resumable.php
 *
 * Rewrites every eligible file under a root path via:
 *   cd "<dir>" && zfs rewrite -v -P -- "<file>"
 *   -P is included when --physical is set. It keeps each block's original birth time.
 *
 * Behavior:
 * - walks the entire tree once, sizes every file, and produces a global
 *   eligibility-filtered list across the whole root (not per-directory)
 * - --order=largest sorts biggest files first. --order=oldest sorts oldest files first
 * - --order-scope=tree sorts that list across the whole root. --order-scope=folder
 *   sorts each top-level folder on its own and rewrites that folder as one block
 * - eligibility: file size >= min-size
 * - in auto mode, min-size is resolved per dataset (recordsize * data_drives * 1.5
 *   for raidz, recordsize * 1.5 otherwise); each file is filtered against the
 *   threshold of its own dataset
 * - the file-list snapshot is written to a sidecar file (<state>.files.json)
 *   so progress state remains small and cheap to rewrite each iteration
 * - resumable state stays in /tmp and is copied to the flash when the run stops or pauses
 * - no log is kept
 * - records pool free space from zpool list -pj when a run starts
 * - console output prints the current file being processed
 */

$options = getopt('', [
    'root::',
    'state::',
    'log::',
    'lock::',
    'sleep-ms::',
    'min-size::',
    'order::',
    'order-scope::',
    'physical',
    'reset-state',
    'help',
]);

$scriptDir = __DIR__;

if (isset($options['help'])) {
    echo <<<TXT
Usage:
  php zfs_rewrite_tree_resumable.php [options]

Options:
  --root=PATH
  --state=./zfs-rewrite-state.json
  --log=./zfs-rewrite.log
  --lock=./zfs-rewrite.lock
  --sleep-ms=250
  --min-size=auto
  --order=largest
  --order-scope=tree
  --physical
  --reset-state
  --help

--order=largest rewrites the biggest files first. --order=oldest rewrites the oldest files first.
--order-scope=tree sorts the whole list. --order-scope=folder sorts each top-level folder, then rewrites that folder before the next.
--physical passes -P to zfs rewrite. Rewritten blocks keep their original birth time.

min-size examples:
  --min-size=auto   (default; per-dataset: recordsize * data_drives * 1.5 on raidz,
                     recordsize * 1.5 otherwise)
  --min-size=0
  --min-size=512K
  --min-size=1M
  --min-size=2G

Notes:
  The file-list snapshot is stored in <state>.files.json next to the state file.

TXT;
    exit(0);
}

if (!is_string($options['root'] ?? null) || trim($options['root']) === '') {
    fwrite(STDERR, "Choose a root path with --root." . PHP_EOL);
    exit(1);
}
$root = trim($options['root']);
$statePath = $options['state'] ?? $scriptDir . '/zfs-rewrite-state.json';
$logPath = $options['log'] ?? $scriptDir . '/zfs-rewrite.log';
$lockPath = $options['lock'] ?? $scriptDir . '/zfs-rewrite.lock';
$stopRequestPath = '/tmp/zfs.rewrite/zfs-rewrite.stop';
$sleepMs = isset($options['sleep-ms']) ? (int)$options['sleep-ms'] : 0;
$minSizeRaw = $options['min-size'] ?? 'auto';
$order = is_string($options['order'] ?? null) ? strtolower($options['order']) : 'largest';
if ($order !== 'largest' && $order !== 'oldest') {
    fwrite(STDERR, "Invalid --order. Use largest or oldest." . PHP_EOL);
    exit(1);
}
$orderScope = is_string($options['order-scope'] ?? null) ? strtolower($options['order-scope']) : 'tree';
if ($orderScope !== 'tree' && $orderScope !== 'folder') {
    fwrite(STDERR, "Invalid --order-scope. Use tree or folder." . PHP_EOL);
    exit(1);
}
$physical = array_key_exists('physical', $options);
$resetState = array_key_exists('reset-state', $options);

$filesSnapshotPath = preg_replace('/\.json$/i', '', $statePath) . '.files.json';

/**
 * Return the current time as an ISO 8601 string.
 *
 * The value is date('c'), in the server's default timezone. It is stored on the state and on the free-space baseline.
 *
 * @return string ISO 8601 timestamp.
 */
function nowIso(): string
{
    return date('c');
}

/**
 * Create the parent directory of a path.
 *
 * A parent under /mnt/user is refused when /mnt/user itself is not mounted, so a rewrite does not create a directory on the wrong filesystem.
 *
 * @param string $path File path whose parent must exist.
 * @throws RuntimeException When the directory cannot be created.
 * @return void
 */
function ensureParentDir(string $path): void
{
    $dir = dirname($path);
    if (is_dir($dir)) {
        return;
    }
    if (str_starts_with($dir, '/mnt/user/') && !is_dir('/mnt/user')) {
        throw new RuntimeException("Failed creating directory: {$dir}");
    }
    if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Failed creating directory: {$dir}");
    }
}

/**
 * Accept a log call and discard it.
 *
 * A log is not kept. Callers still pass a path and a message so the call sites stay in place.
 *
 * @param string $logPath Unused path that older versions wrote.
 * @param string $message Unused message.
 * @return void
 */
function logLine(string $logPath, string $message): void
{
}

/**
 * Copy the live state, the file list, and the error list onto the flash.
 *
 * A source path that already starts with /boot/ is skipped, so this is not used to copy the flash onto itself. Each file is copied to a temp name and then renamed. A missing source is skipped.
 * The shutdown handler calls this when the process exits. An array stop exits after the current file, so the error list reaches the flash then. A user stop and a finished run copy it the same way.
 *
 * @param string $statePath Live state JSON path.
 * @param string $filesSnapshotPath Live file-list snapshot path.
 * @return void
 */
function persistProgress(string $statePath, string $filesSnapshotPath): void
{
    if (str_starts_with($statePath, '/boot/')) {
        return;
    }
    $boot = '/boot/config/plugins/zfs.rewrite';
    if (!is_dir($boot) && !@mkdir($boot, 0755, true) && !is_dir($boot)) {
        return;
    }
    $sources = [$statePath, $filesSnapshotPath, rewriteErrorsPath($statePath)];
    foreach ($sources as $src) {
        if (!is_file($src)) {
            continue;
        }
        $dest = $boot . '/' . basename($src);
        $tmp = $dest . '.tmp';
        if (@copy($src, $tmp)) {
            @rename($tmp, $dest);
        } else {
            @unlink($tmp);
        }
    }
}

/**
 * Return the path of the error list that belongs with a state file.
 *
 * The file sits beside the state file and is named zfs-rewrite-errors.json. The live copy is under /tmp. The flash copy uses the same name.
 *
 * @param string $statePath Path of the state JSON file.
 * @return string Path of the error list.
 */
function rewriteErrorsPath(string $statePath): string
{
    return dirname($statePath) . '/zfs-rewrite-errors.json';
}

/**
 * Write the error list next to the state file.
 *
 * The object is errors, an array of path, exit code, index, and time. The flash copy is made later by persistProgress().
 *
 * @param string $statePath Path of the state JSON file.
 * @param list<array<string, mixed>> $errors Failures recorded so far.
 * @return void
 */
function saveRewriteErrors(string $statePath, array $errors): void
{
    saveJsonFile(rewriteErrorsPath($statePath), ['errors' => array_values($errors)]);
}

/**
 * Send an Unraid notification when the run finishes.
 *
 * A run with any failed file uses warning importance. A clean run uses normal importance. The notification links to Tools/ZfsRewrite. Nothing is sent when the notify helper is missing. The process exits immediately after this, and that exit publishes a fresh status.
 *
 * @param string $root Root that was rewritten.
 * @param int $completed Files that finished.
 * @param int $failed Files whose zfs rewrite command failed.
 * @param int $total Files in the list.
 * @return void
 */
function notifyRewriteFinished(string $root, int $completed, int $failed, int $total): void
{
    $notify = '/usr/local/emhttp/webGui/scripts/notify';
    if (!is_executable($notify)) {
        $notify = '/usr/local/emhttp/plugins/dynamix/scripts/notify';
    }
    if (!is_executable($notify)) {
        return;
    }
    if ($failed > 0) {
        $subject = 'ZFS Rewrite finished with failures';
        $description = $failed . ' of ' . number_format($total) . ' files failed under ' . $root . '.';
        $importance = 'warning';
    } else {
        $subject = 'ZFS Rewrite finished';
        $description = number_format($completed) . ' files finished under ' . $root . '.';
        $importance = 'normal';
    }
    $cmd = escapeshellarg($notify)
        . ' -e ' . escapeshellarg('ZFS Rewrite')
        . ' -s ' . escapeshellarg($subject)
        . ' -d ' . escapeshellarg($description)
        . ' -i ' . escapeshellarg($importance)
        . ' -l ' . escapeshellarg('/Tools/ZfsRewrite');
    exec($cmd . ' >/dev/null 2>&1');
}

/**
 * Publish the current status for open pages.
 *
 * Loads common.php when needed and replaces the last nchan status message. Used after the scan ends and after each file completes, so the page does not wait for the next 30 second pass.
 * Pass false for $refreshPool on per-file publishes so Current Pool Allocation stays on the publisher's 30 second refresh.
 *
 * @param bool $refreshPool True to refresh pool numbers when the cache is stale. Defaults to true.
 * @return void
 */
function publishStatusNow(bool $refreshPool = true): void
{
    $common = dirname(__DIR__) . '/include/common.php';
    if (!is_file($common)) {
        return;
    }
    require_once $common;
    zr_publish_status($refreshPool);
}

/**
 * Exit when a stop file exists.
 *
 * This is called between files and during the scan, not during a zfs rewrite command, so the current command is left to finish.
 * The process exits 0. That exit publishes a fresh status once this process is gone. A next index of zero or more is included in the message. The default -1 omits it.
 *
 * @param string $stopPath Stop-request file. Absence means keep going.
 * @param string $logPath Passed to logLine(), which discards it.
 * @param string $where Short description of the point where the stop was noticed.
 * @param int $nextIndex File index to include in the message. -1 omits it.
 * @return void This function does not return when a stop file exists.
 */
function exitIfStopRequested(string $stopPath, string $logPath, string $where, int $nextIndex = -1): void
{
    if (!is_file($stopPath)) {
        return;
    }
    $why = trim((string)@file_get_contents($stopPath));
    $extra = $nextIndex >= 0 ? " next_index={$nextIndex}" : '';
    logLine($logPath, "Stop requested ({$why}). {$where}.{$extra}");
    echo "stop: {$where}{$extra}" . PHP_EOL;
    exit(0);
}

/**
 * Run a command and capture its output.
 *
 * Standard error is merged into the output. The command string is run by the shell, so callers must escape arguments themselves.
 *
 * @param string $cmd Shell command.
 * @return array{0: int, 1: list<string>} Exit code, then output lines.
 */
function runCmd(string $cmd): array
{
    $out = [];
    $exit = 0;
    exec($cmd . ' 2>&1', $out, $exit);
    return [$exit, $out];
}

/**
 * Read a JSON object.
 *
 * There is no size cap, matching zr_read_json(). A missing file, empty file, or non-object returns an empty array.
 *
 * @param string $path Absolute path.
 * @return array<string, mixed> Decoded object, or an empty array.
 */
function loadJsonFile(string $path): array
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
 * Write a JSON object.
 *
 * The JSON is pretty-printed into a temp file beside the destination, then renamed into place. A crash during the write leaves the previous file intact. The parent directory is created when needed. Encoding or write failure throws.
 *
 * @param string $path Destination path.
 * @param array<string, mixed> $data Object to encode.
 * @throws RuntimeException When encoding, creating the directory, or the rename fails.
 * @return void
 */
function saveJsonFile(string $path, array $data): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException("Failed to encode JSON for {$path}");
    }
    ensureParentDir($path);
    $tmp = $path . '.tmp.' . getmypid();
    $payload = $json . PHP_EOL;
    $written = @file_put_contents($tmp, $payload, LOCK_EX);
    if ($written !== strlen($payload)) {
        @unlink($tmp);
        throw new RuntimeException("Failed to write {$path}");
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException("Failed to write {$path}");
    }
}

/**
 * Convert a size such as 1M into bytes.
 *
 * The units are B, K, KB, M, MB, G, GB, T, TB, P, and PB, on a 1024 base. A bare number is bytes.
 *
 * @param string $value Size text from --min-size.
 * @throws InvalidArgumentException When the text is empty or the unit is unknown.
 * @return int Size in bytes.
 */
function parseSizeToBytes(string $value): int
{
    $v = trim($value);
    if ($v === '') {
        throw new InvalidArgumentException("Empty --min-size value");
    }

    if (!preg_match('/^(\d+)([KMGTP]?B?)?$/i', $v, $m)) {
        throw new InvalidArgumentException("Invalid --min-size format: {$value}");
    }

    $num = (int)$m[1];
    $unit = strtoupper($m[2] ?? '');

    $mult = match ($unit) {
        '', 'B' => 1,
        'K', 'KB' => 1024,
        'M', 'MB' => 1024 ** 2,
        'G', 'GB' => 1024 ** 3,
        'T', 'TB' => 1024 ** 4,
        'P', 'PB' => 1024 ** 5,
        default => throw new InvalidArgumentException("Unsupported unit in --min-size: {$value}"),
    };

    return $num * $mult;
}

/**
 * Format a byte count with a binary unit.
 *
 * The units run from B through PiB. The value is divided by 1024 until it is under 1024, then printed with two decimal places.
 *
 * @param int $bytes Byte count. Expected to be zero or positive.
 * @return string A value such as 1.50 MiB.
 */
function formatBytes(int $bytes): string
{
    $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
    $v = (float)$bytes;
    $u = 0;
    while ($v >= 1024 && $u < count($units) - 1) {
        $v /= 1024;
        $u++;
    }
    return sprintf('%.2f %s', $v, $units[$u]);
}

/**
 * List ZFS filesystem mount points.
 *
 * The command is zfs list -H -o name,mountpoint -t filesystem. Mount points of -, legacy, or none are skipped. The list is sorted with the longest mount point first so the first match is the deepest dataset.
 *
 * @return list<array{dataset: string, mountpoint: string}> Empty when zfs list fails.
 */
function fetchDatasetMountpoints(): array
{
    [$exit, $out] = runCmd('zfs list -H -o name,mountpoint -t filesystem');
    if ($exit !== 0) {
        return [];
    }

    $list = [];
    foreach ($out as $line) {
        $parts = preg_split('/\t+/', trim($line));
        if (count($parts) < 2) {
            continue;
        }
        [$ds, $mp] = [$parts[0], $parts[1]];
        if ($mp === '-' || $mp === 'legacy' || $mp === 'none') {
            continue;
        }

        $mpNorm = rtrim($mp, '/');
        if ($mpNorm === '') {
            $mpNorm = '/';
        }

        $list[] = ['dataset' => $ds, 'mountpoint' => $mpNorm];
    }

    usort($list, static fn(array $a, array $b): int => strlen($b['mountpoint']) <=> strlen($a['mountpoint']));
    return $list;
}

/**
 * Return the dataset whose mount point contains a path.
 *
 * $datasets must be longest-mount-point first. The first mount point that equals the path, or is a parent of it, wins.
 *
 * @param string $path File or directory path.
 * @param list<array{dataset: string, mountpoint: string}> $datasets Rows from fetchDatasetMountpoints().
 * @return array{dataset: string, mountpoint: string}|null The matching row, or null.
 */
function classifyPathDataset(string $path, array $datasets): ?array
{
    $p = rtrim($path, '/');
    foreach ($datasets as $entry) {
        $mp = $entry['mountpoint'];
        if ($p === $mp || str_starts_with($p . '/', $mp . '/')) {
            return $entry;
        }
    }
    return null;
}

/**
 * Read a dataset recordsize in bytes.
 *
 * The command is zfs get -Hp -o value recordsize. A non-numeric value is treated as missing.
 *
 * @param string $dataset Dataset name. It is shell-escaped.
 * @return int|null Recordsize in bytes, or null when the get fails.
 */
function getDatasetRecordsizeBytes(string $dataset): ?int
{
    [$exit, $out] = runCmd('zfs get -Hp -o value recordsize ' . escapeshellarg($dataset));
    if ($exit !== 0 || empty($out)) {
        return null;
    }
    $v = trim($out[0]);
    return ctype_digit($v) ? (int)$v : null;
}


/**
 * Read a non-negative byte count from JSON.
 *
 * An int is accepted when it is zero or positive. A string is accepted only when it is all digits.
 *
 * @param mixed $value A JSON value parsed with JSON_BIGINT_AS_STRING, or a native int.
 * @return int|null The byte count, or null.
 */
function jsonByteValue(mixed $value): ?int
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
 * Read free space, allocated space, fragmentation, and health for a pool.
 *
 * The command is zpool list -pj. Health falls back to zpool list -H -o health when the JSON has no known health word. Free space must be present.
 *
 * @param string $pool Pool name. It is shell-escaped.
 * @return array{free: int, allocated: int|null, frag: int|null, health: string|null}|null Null when zpool fails or free space is missing.
 */
function getPoolSnapshot(string $pool): ?array
{
    [$exit, $out] = runCmd('zpool list -pj ' . escapeshellarg($pool));
    if ($exit !== 0 || $out === []) {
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
    $free = $entry['properties']['free']['value'] ?? ($entry['free']['value'] ?? ($entry['free'] ?? null));
    $freeBytes = jsonByteValue($free);
    if ($freeBytes === null) {
        return null;
    }
    $fragRaw = $entry['properties']['fragmentation']['value'] ?? ($entry['fragmentation']['value'] ?? ($entry['fragmentation'] ?? null));
    $healthRaw = $entry['properties']['health']['value'] ?? ($entry['health']['value'] ?? ($entry['health'] ?? ($entry['state'] ?? null)));
    $health = is_string($healthRaw) ? strtoupper(trim($healthRaw)) : '';
    if (!in_array($health, ['ONLINE', 'DEGRADED', 'FAULTED', 'OFFLINE', 'UNAVAIL', 'REMOVED', 'SUSPENDED'], true)) {
        $health = '';
        [$hExit, $hOut] = runCmd('zpool list -H -o health ' . escapeshellarg($pool));
        if ($hExit === 0 && $hOut !== []) {
            $fallback = strtoupper(trim($hOut[0]));
            if (in_array($fallback, ['ONLINE', 'DEGRADED', 'FAULTED', 'OFFLINE', 'UNAVAIL', 'REMOVED', 'SUSPENDED'], true)) {
                $health = $fallback;
            }
        }
    }
    $allocRaw = $entry['properties']['allocated']['value'] ?? ($entry['allocated']['value'] ?? ($entry['allocated'] ?? ($entry['properties']['alloc']['value'] ?? ($entry['alloc']['value'] ?? ($entry['alloc'] ?? null)))));
    $allocated = jsonByteValue($allocRaw);
    return ['free' => $freeBytes, 'allocated' => $allocated, 'frag' => jsonPercentValue($fragRaw), 'health' => $health !== '' ? $health : null];
}

/**
 * Read a percent from 0 to 100.
 *
 * An int or a digit string is accepted in that range. A string such as 12.5% is rounded to an int.
 *
 * @param mixed $value JSON fragmentation or a similar field.
 * @return int|null Whole percent, or null.
 */
function jsonPercentValue(mixed $value): ?int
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
 * Return the pool that contains a path.
 *
 * The dataset comes from classifyPathDataset(). The pool is the text before the first slash.
 *
 * @param string $path File or directory path.
 * @param list<array{dataset: string, mountpoint: string}> $datasets Rows from fetchDatasetMountpoints().
 * @return string|null Pool name, or null when the path matches no dataset.
 */
function poolNameForPath(string $path, array $datasets): ?string
{
    $ds = classifyPathDataset($path, $datasets);
    if ($ds === null) {
        return null;
    }
    $pool = explode('/', $ds['dataset'], 2)[0];
    return $pool !== '' ? $pool : null;
}

/**
 * Save a pool's free and allocated bytes the first time this run sees the pool.
 *
 * A pool already present in $baseline is left unchanged. The row stores free, recorded_at, and allocated and frag when zpool reported them.
 *
 * @param array<string, array<string, int|string>> $baseline Pool rows for this run. Updated in place.
 * @param string $pool Pool name.
 * @param string $logPath Passed to logLine(), which discards it.
 * @return void
 */
function recordFreeBaseline(array &$baseline, string $pool, string $logPath): void
{
    if (isset($baseline[$pool]['free'])) {
        return;
    }
    $snap = getPoolSnapshot($pool);
    if ($snap === null) {
        logLine($logPath, "free space baseline: pool {$pool} unavailable");
        return;
    }
    $row = ['free' => $snap['free'], 'recorded_at' => nowIso()];
    $allocNote = '';
    if ($snap['allocated'] !== null) {
        $row['allocated'] = $snap['allocated'];
        $allocNote = formatZfsSpace($snap['allocated']) . ' allocated, ';
    }
    $fragNote = '';
    if ($snap['frag'] !== null) {
        $row['frag'] = $snap['frag'];
        $fragNote = ' (' . $snap['frag'] . '% fragmentation)';
    }
    $baseline[$pool] = $row;
    logLine($logPath, "free space baseline: pool {$pool} " . $allocNote . formatZfsSpace($snap['free']) . ' free' . $fragNote);
}

/**
 * Format a byte count the way zfs prints sizes.
 *
 * Units run from B through E on a 1024 base, with two decimal places. A negative count is formatted with a leading minus.
 *
 * @param int $bytes Byte count.
 * @return string A value such as 1.50G.
 */
function formatZfsSpace(int $bytes): string
{
    if ($bytes < 0) {
        return '-' . formatZfsSpace(-$bytes);
    }
    $units = ['B', 'K', 'M', 'G', 'T', 'P', 'E'];
    $index = 0;
    $n = $bytes;
    while ($n >= 1024 && $index < count($units) - 1) {
        $n = intdiv($n, 1024);
        $index++;
    }
    $value = $bytes / (1024 ** $index);
    return sprintf('%.2f%s', $value, $units[$index]);
}


/**
 * Return the largest ashift sector size in a pool.
 *
 * ashift values come from zdb -C. The result is 2 raised to the largest ashift. An ashift outside 9 through 20, or a failed zdb, returns 4096.
 *
 * @param string $pool Pool name. It is shell-escaped.
 * @return int Sector size in bytes.
 */
function getPoolAshiftSectorBytes(string $pool): int
{
    [$exit, $out] = runCmd('zdb -C ' . escapeshellarg($pool));
    if ($exit !== 0) {
        return 4096;
    }

    $ashifts = [];
    foreach ($out as $line) {
        if (preg_match('/\bashift:\s*(\d+)/', $line, $m)) {
            $ashifts[] = (int)$m[1];
        }
    }

    if (empty($ashifts)) {
        return 4096;
    }

    $maxAshift = max($ashifts);
    if ($maxAshift < 9 || $maxAshift > 20) {
        return 4096;
    }

    return 2 ** $maxAshift;
}

/**
 * Read the first raidz vdev in a pool.
 *
 * The command is zpool status -P. Columns are the member lines under that vdev, stopping at logs, cache, spares, special, dedup, another vdev, or the errors line. data_cols is width minus parity, and at least 1.
 *
 * @param string $pool Pool name. It is shell-escaped.
 * @return array{parity: int, cols: int, data_cols: int}|null Null when the pool has no raidz vdev or zpool status fails.
 */
function detectRaidzGeometry(string $pool): ?array
{
    [$exit, $out] = runCmd('zpool status -P ' . escapeshellarg($pool));
    if ($exit !== 0) {
        return null;
    }

    $lines = array_values($out);
    $count = count($lines);

    for ($i = 0; $i < $count; $i++) {
        $line = $lines[$i];

        if (!preg_match('/^\s*raidz([123])(?:-\d+)?\s+\S+/i', $line, $m)) {
            continue;
        }

        $parity = (int)$m[1];
        $cols = 0;

        for ($j = $i + 1; $j < $count; $j++) {
            $l = $lines[$j];
            $trim = trim($l);

            if ($trim === '') {
                continue;
            }

            if (preg_match('/^(logs|cache|spares|special|dedup|errors:)\b/i', $trim)) {
                break;
            }
            if (preg_match('/^(raidz[123]|mirror|draid)\b/i', $trim)) {
                break;
            }

            if (preg_match('/^\s+\S+\s+(ONLINE|OFFLINE|DEGRADED|FAULTED|REMOVED|UNAVAIL|AVAIL)\b/i', $l)) {
                $cols++;
                continue;
            }

            if (!str_starts_with($l, ' ')) {
                break;
            }
        }

        if ($cols > 0) {
            $dataCols = max(1, $cols - $parity);
            return [
                'parity' => $parity,
                'cols' => $cols,
                'data_cols' => $dataCols,
            ];
        }
    }

    return null;
}

/**
 * Return a dataset's recordsize in bytes, caching one lookup per dataset.
 *
 * @param string $dataset Dataset name.
 * @param array<string, int|null> $cache Dataset-to-recordsize map updated in place.
 * @return int|null Recordsize in bytes, or null when zfs get fails.
 */
function datasetRecordsizeBytes(string $dataset, array &$cache): ?int
{
    if (!array_key_exists($dataset, $cache)) {
        $cache[$dataset] = getDatasetRecordsizeBytes($dataset);
    }
    return $cache[$dataset];
}

/**
 * Choose the automatic minimum file size for one dataset.
 *
 * On raidz the size is recordsize times data columns times 1.5. Otherwise it is recordsize times 1.5.
 * A missing recordsize uses 1 MiB. Integer division is used, so the result is a whole number of bytes.
 *
 * @param string $dataset Dataset name.
 * @param string $logPath Passed to logLine(), which discards it.
 * @param array<string, int|null> $recordsizeCache Dataset-to-recordsize map updated in place.
 * @return int Minimum size in bytes.
 */
function computeAutoMinSizeForDataset(string $dataset, string $logPath, array &$recordsizeCache): int
{
    $pool = explode('/', $dataset, 2)[0];

    $recordsize = datasetRecordsizeBytes($dataset, $recordsizeCache) ?? (1024 ** 2);
    $raidz = detectRaidzGeometry($pool);

    if ($raidz !== null) {
        $dataDrives = $raidz['data_cols'];
        $auto = intdiv($recordsize * $dataDrives * 3, 2);

        logLine(
            $logPath,
            "auto min-size: dataset={$dataset}, pool={$pool}, recordsize={$recordsize}, " .
            "raidz_cols={$raidz['cols']}, parity={$raidz['parity']}, data_cols={$dataDrives}, " .
            "formula=recordsize*data_drives*1.5, chosen={$auto} (" . formatBytes($auto) . ")"
        );

        return $auto;
    }

    $auto = intdiv($recordsize * 3, 2);
    logLine(
        $logPath,
        "auto min-size: dataset={$dataset}, pool={$pool}, non-raidz/unknown geometry, " .
        "recordsize={$recordsize}, formula=recordsize*1.5, chosen={$auto} (" . formatBytes($auto) . ")"
    );

    return $auto;
}

/**
 * Publish scan progress for the page.
 *
 * The file is /tmp/zfs.rewrite/scan.json. Its directory is created when needed. Unless $force is true, writes are at most two per second.
 *
 * @param int $files Eligible files found so far.
 * @param int $bytes Total size of those files.
 * @param string $path Path currently being visited. Empty at the start.
 * @param int $size Size of that path, in bytes.
 * @param bool $force True to write even when the last write was under half a second ago.
 * @return void
 */
function writeScanProgress(int $files, int $bytes, string $path, int $size, bool $force = false): void
{
    static $last = 0.0;
    $now = microtime(true);
    if (!$force && ($now - $last) < 0.5) {
        return;
    }
    $last = $now;
    $payload = json_encode(['files' => $files, 'bytes' => $bytes, 'path' => $path, 'size' => $size]);
    if ($payload === false) {
        return;
    }
    if (!is_dir('/tmp/zfs.rewrite')) {
        @mkdir('/tmp/zfs.rewrite', 0755, true);
    }
    @file_put_contents('/tmp/zfs.rewrite/scan.json', $payload, LOCK_EX);
}

/**
 * Put eligible files into rewrite order.
 *
 * largest puts the biggest file first. oldest puts the earliest modification time first. A tie is broken by path.
 * Modification times are dropped after sorting so the saved list stays path and size.
 *
 * @param list<array{path: string, size: int, mtime?: int}> $files Eligible files.
 * @param string $order largest or oldest.
 * @return list<array{path: string, size: int}> Files in rewrite order.
 */
function sortRewriteFiles(array $files, string $order): array
{
    if ($order === 'oldest') {
        usort($files, static function (array $a, array $b): int {
            $mtime = ((int)($a['mtime'] ?? 0)) <=> ((int)($b['mtime'] ?? 0));
            if ($mtime !== 0) {
                return $mtime;
            }
            return strcmp((string)$a['path'], (string)$b['path']);
        });
    } else {
        usort($files, static function (array $a, array $b): int {
            if ($a['size'] !== $b['size']) {
                return $b['size'] <=> $a['size'];
            }
            return strcmp((string)$a['path'], (string)$b['path']);
        });
    }
    foreach ($files as &$entry) {
        unset($entry['mtime']);
    }
    unset($entry);
    return $files;
}

/**
 * Name the top-level folder that holds a file.
 *
 * A file directly in $root has an empty name. A file under $root/folderA, including files in nested folders, is named folderA.
 *
 * @param string $root Scan root, without a trailing slash.
 * @param string $path Absolute file path.
 * @return string Top-level folder name, or an empty string for a file in the root.
 */
function rewriteFolderKey(string $root, string $path): string
{
    $prefix = rtrim($root, '/') . '/';
    if (!str_starts_with($path, $prefix)) {
        return '';
    }
    $rest = substr($path, strlen($prefix));
    $slash = strpos($rest, '/');
    if ($slash === false) {
        return '';
    }
    return substr($rest, 0, $slash);
}

/**
 * Apply the rewrite order to the whole tree or to each top-level folder.
 *
 * tree sorts every file together. folder sorts the files inside each top-level folder, then appends that folder before the next one. Folder blocks follow path order. Files that sit directly in the root are their own first block.
 *
 * @param list<array{path: string, size: int, mtime?: int}> $files Eligible files.
 * @param string $order largest or oldest.
 * @param string $scope tree or folder.
 * @param string $root Scan root.
 * @return list<array{path: string, size: int}> Files in rewrite order.
 */
function sortRewriteScope(array $files, string $order, string $scope, string $root): array
{
    if ($scope !== 'folder') {
        return sortRewriteFiles($files, $order);
    }
    $groups = [];
    foreach ($files as $entry) {
        $groups[rewriteFolderKey($root, (string)$entry['path'])][] = $entry;
    }
    $keys = array_keys($groups);
    sort($keys, SORT_STRING);
    $sorted = [];
    foreach ($keys as $key) {
        foreach (sortRewriteFiles($groups[$key], $order) as $entry) {
            $sorted[] = $entry;
        }
    }
    return $sorted;
}

/**
 * Walk the tree once and return the files to rewrite.
 *
 * In auto mode each file is compared with the threshold of its own dataset. A path with no dataset uses 1 MiB.
 * A fixed minimum uses $manualMinSize for every file.
 * The stop file is checked every 100 directory entries. $order chooses largest-first or oldest-first. $scope applies that order to the whole tree or to each top-level folder.
 *
 * @param string $root Directory to walk.
 * @param bool $autoMode True when the minimum size is auto.
 * @param int $manualMinSize Byte threshold used when $autoMode is false.
 * @param string $logPath Passed to logLine(), which discards it.
 * @param array<string, int> $datasetMinSizeOut Filled with each dataset's computed threshold. Updated in place.
 * @param array<string, int|null> $datasetRecordsizeOut Filled with each dataset's recordsize in bytes. Updated in place.
 * @param string $stopRequestPath Stop file checked during the walk.
 * @param string $order largest or oldest. Defaults to largest.
 * @param string $scope tree or folder. Defaults to tree.
 * @return list<array{path: string, size: int}> Eligible files in rewrite order.
 */
function buildGlobalFileList(
    string $root,
    bool $autoMode,
    int $manualMinSize,
    string $logPath,
    array &$datasetMinSizeOut,
    array &$datasetRecordsizeOut,
    string $stopRequestPath,
    string $order = 'largest',
    string $scope = 'tree'
): array {
    $datasets = $autoMode ? fetchDatasetMountpoints() : [];
    $datasetMinSize = [];
    $datasetRecordsize = $datasetRecordsizeOut;
    $fallbackLogged = false;
    $fallbackMinSize = 1024 ** 2;

    $files = [];
    $seenInodes = [];
    $scanned = 0;
    $visits = 0;
    $eligible = 0;
    $eligibleBytes = 0;
    $lastPath = '';
    $lastSize = 0;
    writeScanProgress(0, 0, '', 0, true);

    echo "scan: {$root}" . PHP_EOL;

    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($it as $f) {
        $visits++;
        if (($visits % 100) === 0) {
            exitIfStopRequested($stopRequestPath, $logPath, 'Exiting during scan, before rewrite');
        }
        if ($f->isLink()) {
            continue;
        }
        if ($f->isDir()) {
            echo "scan: " . $f->getPathname() . PHP_EOL;
            continue;
        }
        if (!$f->isFile()) {
            continue;
        }

        $path = $f->getPathname();
        $stat = @lstat($path);
        if ($stat === false) {
            continue;
        }
        if (($stat['nlink'] ?? 1) > 1) {
            $inodeKey = $stat['dev'] . ':' . $stat['ino'];
            if (isset($seenInodes[$inodeKey])) {
                continue;
            }
            $seenInodes[$inodeKey] = true;
        }

        $scanned++;
        $size = (int)$stat['size'];

        if ($autoMode) {
            $ds = classifyPathDataset($path, $datasets);
            if ($ds === null) {
                if (!$fallbackLogged) {
                    logLine($logPath, "auto min-size fallback: some paths had no matching dataset, using " . formatBytes($fallbackMinSize));
                    $fallbackLogged = true;
                }
                $threshold = $fallbackMinSize;
            } else {
                $name = $ds['dataset'];
                if (!isset($datasetMinSize[$name])) {
                    $datasetMinSize[$name] = computeAutoMinSizeForDataset($name, $logPath, $datasetRecordsize);
                }
                $threshold = $datasetMinSize[$name];
            }
        } else {
            $threshold = $manualMinSize;
        }

        $lastPath = $path;
        $lastSize = $size;
        if ($size >= $threshold) {
            $entry = ['path' => $path, 'size' => $size];
            if ($order === 'oldest') {
                $entry['mtime'] = (int)$f->getMTime();
            }
            $files[] = $entry;
            $eligible++;
            $eligibleBytes += $size;
        }
        writeScanProgress($eligible, $eligibleBytes, $lastPath, $lastSize);
    }

    $files = sortRewriteScope($files, $order, $scope, $root);

    $datasetMinSizeOut = $datasetMinSize;
    $datasetRecordsizeOut = $datasetRecordsize;
    writeScanProgress($eligible, $eligibleBytes, $lastPath, $lastSize, true);
    logLine($logPath, "Scanned {$scanned} files; " . count($files) . " eligible after min-size filter");
    return $files;
}

/**
 * Build the shell command that rewrites one file.
 *
 * Reject changed or out-of-root paths, then enter and verify the physical parent directory.
 * Recheck the final component before running zfs rewrite -v on the file name.
 * --physical adds -P, which keeps each block's original birth time.
 * The file name follows -- so a name that starts with a dash is still a file.
 *
 * @param string $path Absolute file path.
 * @param bool $physical True to pass -P.
 * @param string $root Canonical root selected for this run.
 * @throws RuntimeException When the saved path no longer resolves to an eligible file.
 * @return string A sh -c command with the inner command quoted.
 */
function buildFileRewriteCommand(string $path, bool $physical, string $root): string
{
    clearstatcache(true);
    $resolved = realpath($path);
    $prefix = rtrim($root, '/') . '/';
    if ($resolved === false || $resolved !== $path ||
        !str_starts_with($resolved, $prefix) || !is_file($path)) {
        throw new RuntimeException('Rewrite target is missing, changed, or outside the selected root: ' . $path);
    }
    $dir = dirname($path);
    $file = basename($path);
    $flags = '-v';
    if ($physical) {
        $flags .= ' -P';
    }
    $rewrite = 'zfs rewrite ' . $flags . ' -- ';
    // Check after cd as well: a parent may have changed since realpath().
    // Once entered, the shell keeps this directory even if its pathname changes.
    // A sentinel preserves trailing newlines in directory names.
    $localFile = escapeshellarg('./' . $file);
    $inner = 'cd -P ' . escapeshellarg($dir)
        . ' && [ "$(pwd -P && printf .)" = ' . escapeshellarg($dir . "\n.") . ' ]'
        . ' && [ -f ' . $localFile . ' ] && [ ! -L ' . $localFile . ' ]'
        . ' && ' . $rewrite . escapeshellarg($file);
    return 'sh -c ' . escapeshellarg($inner);
}

/**
 * Build cumulative sizes for a file list.
 *
 * Index 0 is 0. Index n is the total size of the first n files. A next_index can then select bytes done and bytes remaining.
 *
 * @param list<array{size?: int}> $files Files in rewrite order.
 * @return list<int> One more entry than the file count.
 */
function bytePrefix(array $files): array
{
    $prefix = [0];
    $sum = 0;
    foreach ($files as $entry) {
        $sum += (int)($entry['size'] ?? 0);
        $prefix[] = $sum;
    }
    return $prefix;
}

/**
 * Estimate how many seconds the rest of the run will take.
 *
 * Bytes done are the prefix from $startIndex to $fileIndex. Bytes left are the prefix from $fileIndex to the end.
 * The rate is bytes done divided by the seconds since $startedAt, with a floor of one second.
 * Null is returned when nothing has finished in this run, nothing remains, or an index is out of range.
 *
 * @param int $startedAt Unix time when this run started.
 * @param list<int> $prefix Cumulative sizes from bytePrefix().
 * @param int $startIndex First file index of this run.
 * @param int $fileIndex Next file index. Bytes before it count as done.
 * @return int|null Estimated seconds remaining, or null.
 */
function etaSeconds(int $startedAt, array $prefix, int $startIndex, int $fileIndex): ?int
{
    $count = count($prefix) - 1;
    if ($fileIndex < 0 || $fileIndex > $count || $startIndex < 0 || $startIndex > $fileIndex) {
        return null;
    }
    $doneBytes = $prefix[$fileIndex] - $prefix[$startIndex];
    $remainBytes = $prefix[$count] - $prefix[$fileIndex];
    if ($doneBytes <= 0 || $remainBytes <= 0) {
        return null;
    }
    $elapsed = max(1, time() - $startedAt);
    return (int)round(($elapsed / $doneBytes) * $remainBytes);
}

/**
 * Report whether a pool health word may start a rewrite.
 *
 * Only ONLINE is allowed. A missing reading is refused.
 *
 * @param string|null $health Health word, or null when it could not be read.
 * @return bool True when the rewrite may start.
 */
function poolStartAllowed(?string $health): bool
{
    return $health === 'ONLINE';
}

/**
 * Explain why a pool blocked a rewrite.
 *
 * The sentences match zr_pool_block_message() in common.php. DEGRADED stays lower case. Any other word is shown as stored.
 *
 * @param string $pool Pool name.
 * @param string|null $health Health word, or null when it could not be read.
 * @return string Sentence thrown to the caller.
 */
function poolStartRefusal(string $pool, ?string $health): string
{
    if ($health === null || $health === '') {
        return 'Pool ' . $pool . ' health could not be read. A rewrite will not start until the pool is online.';
    }
    $word = $health === 'DEGRADED' ? 'degraded' : $health;
    return 'Pool ' . $pool . ' is ' . $word . '. A rewrite will not start until the pool is online.';
}

/**
 * Report whether a saved file list can continue this run.
 *
 * The root must match, a file list must be present, and this must not be a reset. Order, order scope, and minimum size must match the snapshot. A difference means the old list would rewrite the wrong files, so the caller scans again.
 *
 * @param array<string, mixed> $state Saved state object.
 * @param array<string, mixed> $snapshot Saved file-list snapshot.
 * @param string $realRoot Resolved rewrite root.
 * @param bool $resetState True when this run discards saved progress.
 * @param string $order largest or oldest.
 * @param string $orderScope tree or folder.
 * @param bool $autoMode True when minimum size is auto.
 * @param int $manualMinSize Minimum size in bytes. Used only when $autoMode is false.
 * @return bool True when the saved file list is still the right list.
 */
function savedListMatchesRun(
    array $state,
    array $snapshot,
    string $realRoot,
    bool $resetState,
    string $order,
    string $orderScope,
    bool $autoMode,
    int $manualMinSize
): bool {
    if (
        $resetState
        || !isset($state['root'], $state['next_index'])
        || $state['root'] !== $realRoot
        || !isset($snapshot['files'])
        || !is_array($snapshot['files'])
    ) {
        return false;
    }
    $mode = $autoMode ? 'auto' : 'manual';
    if (($snapshot['order'] ?? null) !== $order) {
        return false;
    }
    if (($snapshot['order_scope'] ?? null) !== $orderScope) {
        return false;
    }
    if (($snapshot['min_size_mode'] ?? null) !== $mode) {
        return false;
    }
    if ($mode === 'manual' && (int)($snapshot['manual_min_size_bytes'] ?? -1) !== $manualMinSize) {
        return false;
    }
    return true;
}

try {
    $realRoot = realpath($root);
    if ($realRoot === false || !is_dir($realRoot)) {
        throw new RuntimeException("Invalid root directory: {$root}");
    }

    ensureParentDir($statePath);
    ensureParentDir($lockPath);
    ensureParentDir($filesSnapshotPath);
    register_shutdown_function(static function () use ($statePath, $filesSnapshotPath): void {
        persistProgress($statePath, $filesSnapshotPath);
        $common = dirname(__DIR__) . '/include/common.php';
        if (is_file($common)) {
            require_once $common;
            zr_publish_after_exit();
        }
    });

    $lockHandle = fopen($lockPath, 'c+');
    if ($lockHandle === false) {
        throw new RuntimeException("Unable to open lock file: {$lockPath}");
    }

    if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException("Another run is active (lock held): {$lockPath}");
    }

    ftruncate($lockHandle, 0);
    fwrite($lockHandle, (string)getmypid());
    fflush($lockHandle);

    $datasetMountpoints = fetchDatasetMountpoints();
    $rootPool = poolNameForPath($realRoot, $datasetMountpoints);
    if ($rootPool !== null) {
        $healthSnap = getPoolSnapshot($rootPool);
        $health = null;
        if (is_array($healthSnap) && is_string($healthSnap['health'] ?? null) && $healthSnap['health'] !== '') {
            $health = $healthSnap['health'];
        }
        if (!poolStartAllowed($health)) {
            throw new RuntimeException(poolStartRefusal($rootPool, $health));
        }
    }

    if ($resetState) {
        if (is_file($statePath)) {
            unlink($statePath);
        }
        if (is_file($filesSnapshotPath)) {
            unlink($filesSnapshotPath);
        }
    }

    $autoMode = strtolower((string)$minSizeRaw) === 'auto';
    $manualMinSize = 0;
    if (!$autoMode) {
        $manualMinSize = parseSizeToBytes((string)$minSizeRaw);
        logLine($logPath, "manual min-size: {$manualMinSize} bytes (" . formatBytes($manualMinSize) . ")");
    }

    $state = loadJsonFile($statePath);
    $snapshot = loadJsonFile($filesSnapshotPath);

    $canResume = savedListMatchesRun(
        $state,
        $snapshot,
        $realRoot,
        $resetState,
        $order,
        $orderScope,
        $autoMode,
        $manualMinSize
    );

    $rootDataset = classifyPathDataset($realRoot, $datasetMountpoints);
    $startDataset = is_array($rootDataset) ? (string)$rootDataset['dataset'] : '';
    if ($canResume && !empty($state['starting_dataset'])) {
        $startDataset = (string)$state['starting_dataset'];
    }

    $freeBaseline = [];
    if ($canResume && isset($state['free_baseline']) && is_array($state['free_baseline'])) {
        $freeBaseline = $state['free_baseline'];
    }
    if (!$canResume) {
        $rootPool = poolNameForPath($realRoot, $datasetMountpoints);
        if ($rootPool !== null) {
            recordFreeBaseline($freeBaseline, $rootPool, $logPath);
        }
    }

    $datasetRecordsize = [];
    if ($canResume && isset($state['dataset_recordsize']) && is_array($state['dataset_recordsize'])) {
        $datasetRecordsize = $state['dataset_recordsize'];
    }

    if (!$canResume) {
        logLine($logPath, "Scanning tree under {$realRoot}");
        $datasetMinSize = [];
        $files = buildGlobalFileList($realRoot, $autoMode, $manualMinSize, $logPath, $datasetMinSize, $datasetRecordsize, $stopRequestPath, $order, $orderScope);

        $snapshot = [
            'root' => $realRoot,
            'created_at' => nowIso(),
            'order' => $order,
            'order_scope' => $orderScope,
            'min_size_mode' => $autoMode ? 'auto' : 'manual',
            'manual_min_size_bytes' => $autoMode ? null : $manualMinSize,
            'dataset_min_size' => $datasetMinSize,
            'dataset_recordsize' => $datasetRecordsize,
            'files' => $files,
        ];
        saveJsonFile($filesSnapshotPath, $snapshot);

        $state = [
            'root' => $realRoot,
            'created_at' => nowIso(),
            'updated_at' => nowIso(),
            'next_index' => 0,
            'completed' => 0,
            'failed' => 0,
            'total' => count($files),
            'last_path' => null,
            'last_error' => null,
            'errors' => [],
            'min_size_mode' => $autoMode ? 'auto' : 'manual',
            'free_baseline' => $freeBaseline,
            'starting_dataset' => $startDataset,
        ];
        saveJsonFile($statePath, $state);
        saveRewriteErrors($statePath, []);
        @unlink('/tmp/zfs.rewrite/scan.json');
        $orderLabel = $order === 'oldest' ? 'oldest to newest' : 'largest to smallest';
        $scopeLabel = $orderScope === 'folder' ? 'individual folders' : 'entire tree';
        logLine($logPath, "Snapshot written: " . count($files) . " files ({$orderLabel}, {$scopeLabel})");
    } else {
        $files = $snapshot['files'];
        logLine(
            $logPath,
            "Resuming: total=" . count($files) . ", next_index=" . (int)($state['next_index'] ?? 0)
        );
        $state['updated_at'] = nowIso();
        saveJsonFile($statePath, $state);
    }

    $total = count($files);
    $nextIndex = (int)($state['next_index'] ?? 0);
    $completed = (int)($state['completed'] ?? 0);
    $failed = (int)($state['failed'] ?? 0);

    $seenPools = [];
    foreach ($files as $entry) {
        $listedPool = poolNameForPath((string)$entry['path'], $datasetMountpoints);
        if ($listedPool === null || isset($seenPools[$listedPool])) {
            continue;
        }
        $seenPools[$listedPool] = true;
        recordFreeBaseline($freeBaseline, $listedPool, $logPath);
    }
    $state['free_baseline'] = $freeBaseline;
    if ($startDataset !== '') {
        $state['starting_dataset'] = $startDataset;
    }
    $state['updated_at'] = nowIso();
    saveJsonFile($statePath, $state);

    if ($sleepMs > 0) {
        logLine($logPath, "Sleep between files: {$sleepMs}ms");
    }

    if (!isset($state['errors']) || !is_array($state['errors'])) {
        $state['errors'] = [];
        if (is_array($state['last_error'] ?? null) && isset($state['last_error']['path'])) {
            $state['errors'][] = $state['last_error'];
        }
    }
    saveRewriteErrors($statePath, $state['errors']);

    $bytePrefix = bytePrefix($files);
    $runStartedAt = time();
    $runStartIndex = $nextIndex;

    for ($i = $nextIndex; $i < $total; $i++) {
        exitIfStopRequested($stopRequestPath, $logPath, 'Exiting before the next file', $i);
        $entry = $files[$i];
        $path = $entry['path'];
        $size = (int)$entry['size'];
        $n = $i + 1;

        $fileDs = classifyPathDataset($path, $datasetMountpoints);
        $recordsize = $fileDs !== null ? datasetRecordsizeBytes($fileDs['dataset'], $datasetRecordsize) : null;
        $state['dataset_recordsize'] = $datasetRecordsize;
        $state['current_file'] = $path;
        $state['current_size'] = $size;
        $state['current_recordsize'] = $recordsize;
        $state['eta_seconds'] = etaSeconds($runStartedAt, $bytePrefix, $runStartIndex, $i);
        $state['updated_at'] = nowIso();
        saveJsonFile($statePath, $state);
        publishStatusNow($i === $runStartIndex);

        logLine($logPath, "[{$n}/{$total}] file={$path} size=" . formatBytes($size));

        try {
            $cmd = buildFileRewriteCommand($path, $physical, $realRoot);
            logLine($logPath, "  cmd={$cmd}");
            [$exitCode, $output] = runCmd($cmd);
        } catch (RuntimeException $error) {
            $exitCode = 1;
            $output = [$error->getMessage()];
        }

        foreach ($output as $line) {
            logLine($logPath, "  {$line}");
        }

        if ($exitCode !== 0) {
            $failed++;
            logLine($logPath, "  -> FAILED (exit {$exitCode})");
            $error = [
                'at' => nowIso(),
                'index' => $i,
                'path' => $path,
                'exit_code' => $exitCode,
            ];
            $state['errors'][] = $error;
            $state['last_error'] = $error;
            saveRewriteErrors($statePath, $state['errors']);
        } else {
            $completed++;
            logLine($logPath, "  -> OK");
        }

        $state['next_index'] = $i + 1;
        $state['completed'] = $completed;
        $state['failed'] = $failed;
        $state['last_path'] = $path;
        $state['updated_at'] = nowIso();
        saveJsonFile($statePath, $state);

        if ($sleepMs > 0) {
            $left = $sleepMs;
            while ($left > 0) {
                if (is_file($stopRequestPath)) {
                    break;
                }
                $step = min(1000, $left);
                usleep($step * 1000);
                $left -= $step;
            }
        }
    }

    logLine($logPath, "Run complete. completed={$completed}, failed={$failed}, total={$total}");
    notifyRewriteFinished($realRoot, $completed, $failed, $total);
    exit($failed > 0 ? 2 : 0);

} catch (Throwable $e) {
    fwrite(STDERR, "FATAL: " . $e->getMessage() . PHP_EOL);

    try {
        ensureParentDir($logPath);
        logLine($logPath, "FATAL: " . $e->getMessage());
    } catch (Throwable $ignored) {
        // no-op
    }

    exit(1);
}
