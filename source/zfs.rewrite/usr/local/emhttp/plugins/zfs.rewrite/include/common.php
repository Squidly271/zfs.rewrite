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

const ZR_DATA = '/mnt/user/appdata/zfsrewrite';
const ZR_BOOT_DIR = '/boot/config/plugins/zfs.rewrite';
const ZR_LIVE = '/tmp/zfs.rewrite';
const ZR_BOOT_CFG = ZR_BOOT_DIR . '/zfsrewrite.cfg';
const ZR_PLUGIN_ROOT = '/usr/local/emhttp/plugins/zfs.rewrite';
const ZR_START = ZR_PLUGIN_ROOT . '/scripts/start.sh';

const ZR_CFG = ZR_DATA . '/zfsrewrite.cfg';
const ZR_STATE = ZR_BOOT_DIR . '/zfs-rewrite-state.json';
const ZR_LOCK = ZR_LIVE . '/zfs-rewrite.lock';
const ZR_PID = ZR_LIVE . '/zfsrewrite.pid';
const ZR_PROGRESS = ZR_LIVE . '/launch.err';
const ZR_STOP = '/tmp/zfs.rewrite.stop';
const ZR_RUN = ZR_LIVE . '/run.json';
const ZR_POOL_CACHE = '/tmp/zfs.rewrite-pool-free.json';
const ZR_POOL_CACHE_SECONDS = 30;
const ZR_PUBLISH_PID = '/var/run/zfs.rewrite-publish.pid';
const ZR_PUBLISH_SCRIPT = ZR_PLUGIN_ROOT . '/scripts/zfs-rewrite-publish.php';
const ZR_PUBLISH_CHANNEL = 'zfsrewrite';

function zr_array_started(): bool
{
    $var = @parse_ini_file('/var/local/emhttp/var.ini');
    return is_array($var) && (($var['fsState'] ?? '') === 'Started');
}

function zr_defaults(): array
{
    return [
        'root' => '/mnt/storage',
        'min_size' => 'auto',
        'sleep_ms' => '0',
        'physical' => 'yes',
        'auto_resume' => 'no',
    ];
}

function zr_parse_cfg(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $parsed = @parse_ini_file($path);
    return is_array($parsed) ? $parsed : [];
}

function zr_read_cfg(): array
{
    $cfg = zr_defaults();
    $boot = zr_parse_cfg(ZR_BOOT_CFG);
    $app = zr_parse_cfg(ZR_CFG);
    foreach ([$boot, $app] as $layer) {
        foreach ($cfg as $key => $unused) {
            if (isset($layer[$key]) && is_string($layer[$key])) {
                $cfg[$key] = $layer[$key];
            }
        }
    }
    return $cfg;
}

function zr_ensure_dir(string $dir): bool
{
    if (is_dir($dir)) {
        return true;
    }
    return mkdir($dir, 0775, true) || is_dir($dir);
}

function zr_ini_quote(string $value): string
{
    return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
}

function zr_write_cfg(array $cfg): void
{
    $body = '';
    foreach (zr_defaults() as $key => $unused) {
        $body .= $key . '=' . zr_ini_quote((string)($cfg[$key] ?? $unused)) . "\n";
    }
    if (zr_ensure_dir(dirname(ZR_BOOT_CFG))) {
        file_put_contents(ZR_BOOT_CFG, $body, LOCK_EX);
    }
    if (zr_array_started() && zr_ensure_dir(ZR_DATA)) {
        file_put_contents(ZR_CFG, $body, LOCK_EX);
    }
}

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

function zr_yes_no(string $value): ?string
{
    $value = strtolower(trim($value));
    if ($value === 'yes' || $value === 'no') {
        return $value;
    }
    return null;
}

function zr_normalize_cfg(array $in, bool $mustExist): array|string
{
    $rootIn = trim((string)($in['root'] ?? ''));
    if ($rootIn === '__custom__') {
        $rootIn = trim((string)($in['root_custom'] ?? ''));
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
    $auto = zr_yes_no((string)($in['auto_resume'] ?? 'no'));
    if ($auto === null) {
        return 'Choose yes or no for resume when the array starts.';
    }
    return [
        'root' => $root,
        'min_size' => $min,
        'sleep_ms' => (string)$sleep,
        'physical' => $physical,
        'auto_resume' => $auto,
    ];
}

function zr_read_json(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $size = filesize($path);
    if ($size === false || $size > 1048576) {
        return [];
    }
    $raw = file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function zr_is_ours(int $pid): bool
{
    if ($pid <= 1 || !@is_dir('/proc/' . $pid)) {
        return false;
    }
    $cmd = (string)@file_get_contents('/proc/' . $pid . '/cmdline');
    $cmd = str_replace("\0", ' ', $cmd);
    return str_contains($cmd, 'zfs-rewrite.php') || str_contains($cmd, 'zfs.rewrite/scripts/start.sh');
}

function zr_publish_pid_read(): int
{
    $raw = @file_get_contents(ZR_PUBLISH_PID);
    if (!is_string($raw)) {
        return 0;
    }
    return (int)trim($raw);
}

function zr_publish_write_pid(int $pid): void
{
    $tmp = ZR_PUBLISH_PID . '.' . $pid;
    if (file_put_contents($tmp, (string)$pid) === false) {
        return;
    }
    rename($tmp, ZR_PUBLISH_PID);
}

function zr_publish_is_pid(int $pid): bool
{
    if ($pid <= 1 || !@is_dir('/proc/' . $pid)) {
        return false;
    }
    $cmd = str_replace("\0", ' ', (string)@file_get_contents('/proc/' . $pid . '/cmdline'));
    return str_contains($cmd, 'zfs-rewrite-publish.php');
}

function zr_publish_running(): bool
{
    return zr_publish_is_pid(zr_publish_pid_read());
}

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

function zr_publish_release(): void
{
    if (zr_publish_pid_read() === getmypid()) {
        @unlink(ZR_PUBLISH_PID);
    }
}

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

function zr_progress_names(): array
{
    return ['zfs-rewrite-state.json', 'zfs-rewrite-state.files.json'];
}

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

function zr_clear_saved_progress(): void
{
    foreach (zr_progress_names() as $name) {
        @unlink(ZR_BOOT_DIR . '/' . $name);
        @unlink(ZR_LIVE . '/' . $name);
        @unlink(ZR_DATA . '/' . $name);
    }
}

function zr_load_saved_state(): array
{
    zr_migrate_saved_progress();
    if (is_file(ZR_STATE)) {
        return zr_read_json(ZR_STATE);
    }
    return zr_read_json(ZR_DATA . '/zfs-rewrite-state.json');
}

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

function zr_stop_reason(): string
{
    if (!is_file(ZR_STOP)) {
        return '';
    }
    $reason = trim((string)@file_get_contents(ZR_STOP));
    return $reason === 'user' || $reason === 'array' ? $reason : 'user';
}

function zr_syslog(string $message): void
{
    @exec('logger -t zfs.rewrite -- ' . escapeshellarg($message));
}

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
    if (file_put_contents(ZR_STOP, $reason . "\n", LOCK_EX) === false) {
        return ['ok' => false, 'error' => 'Could not write the stop request.'];
    }
    zr_syslog($reason === 'user'
        ? 'Stop requested. The current file will finish, then the run will exit.'
        : 'Array is stopping. The current file will finish, then the run will exit.');
    return ['ok' => true, 'running' => true, 'phase' => 'stopping'];
}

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

function zr_zfs_bin(): ?string
{
    foreach (['/usr/sbin/zfs', '/usr/bin/zfs'] as $bin) {
        if (is_executable($bin)) {
            return $bin;
        }
    }
    return null;
}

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
    $degraded = zr_degraded_pool($root);
    if ($degraded !== null) {
        $message = 'Pool ' . $degraded . ' is degraded. A rewrite will not start until the pool is online.';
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
    if (!zr_ensure_dir(ZR_LIVE)) {
        return ['ok' => false, 'error' => 'Could not create /tmp/zfs.rewrite.'];
    }
    if ($reset) {
        zr_clear_saved_progress();
    } else {
        zr_stage_live_progress();
    }
    @unlink(ZR_STOP);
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
        'reset' => $reset,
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

function zr_format_clock(int $timestamp, DateTimeZone $zone): string
{
    return (new DateTimeImmutable('@' . $timestamp))->setTimezone($zone)->format('M j, Y g:i A');
}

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

function zr_format_signed_space(int $bytes, int $places = 2): string
{
    if ($bytes > 0) {
        return '+' . zr_format_space($bytes, $places);
    }
    return zr_format_space($bytes, $places);
}

function zr_format_signed_mb(int $bytes): string
{
    return sprintf('%+.2f MB', $bytes / 1048576);
}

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

function zr_degraded_pool(string $root): ?string
{
    $pool = zr_pool_for_path($root);
    if ($pool === '') {
        return null;
    }
    $snap = zr_current_pool_snapshot($pool);
    if ($snap === null || ($snap['health'] ?? null) !== 'DEGRADED') {
        return null;
    }
    return $pool;
}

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

function zr_format_frag(?int $frag): string
{
    if ($frag === null) {
        return '';
    }
    return ' (' . $frag . '% fragmentation)';
}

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
    $free = zr_json_bytes($entry['properties']['free']['value'] ?? ($entry['free']['value'] ?? ($entry['free'] ?? null)));
    if ($free === null) {
        return null;
    }
    $allocated = zr_json_bytes($entry['properties']['allocated']['value'] ?? ($entry['allocated']['value'] ?? ($entry['allocated'] ?? ($entry['properties']['alloc']['value'] ?? ($entry['alloc']['value'] ?? ($entry['alloc'] ?? null))))));
    $size = zr_json_bytes($entry['properties']['size']['value'] ?? ($entry['size']['value'] ?? ($entry['size'] ?? null)));
    $frag = zr_json_percent($entry['properties']['fragmentation']['value'] ?? ($entry['fragmentation']['value'] ?? ($entry['fragmentation'] ?? null)));
    $health = zr_pool_health_text($entry['properties']['health']['value'] ?? ($entry['health']['value'] ?? ($entry['health'] ?? ($entry['state'] ?? null))));
    if ($health === null) {
        $health = zr_pool_health_cli($pool);
    }
    return ['free' => $free, 'allocated' => $allocated, 'size' => $size, 'frag' => $frag, 'health' => $health];
}

function zr_saved_pool_snapshot(string $pool): ?array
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
    if ((time() - (int)$saved['at']) >= ZR_POOL_CACHE_SECONDS) {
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

function zr_current_pool_snapshot(string $pool): ?array
{
    $saved = zr_saved_pool_snapshot($pool);
    if ($saved !== null) {
        return $saved;
    }
    $snap = zr_pool_snapshot($pool);
    if ($snap === null) {
        return null;
    }
    $saved = zr_saved_pool_snapshot($pool);
    if ($saved !== null) {
        return $saved;
    }
    $payload = json_encode(['pool' => $pool, 'bytes' => $snap['free'], 'allocated' => $snap['allocated'] ?? null, 'size' => $snap['size'] ?? null, 'frag' => $snap['frag'], 'health' => $snap['health'] ?? null, 'at' => time()]);
    if ($payload === false) {
        return $snap;
    }
    $tmp = ZR_POOL_CACHE . '.' . getmypid();
    if (file_put_contents($tmp, $payload) === false) {
        return $snap;
    }
    $saved = zr_saved_pool_snapshot($pool);
    if ($saved !== null) {
        @unlink($tmp);
        return $saved;
    }
    rename($tmp, ZR_POOL_CACHE);
    return $snap;
}

function zr_status_stats(array $state, ?array $progress = null, bool $scanning = false): array
{
    if ($scanning) {
        $filesRemain = is_array($progress) ? number_format((int)($progress['files_remain'] ?? 0)) : '0';
        $bytesRemain = is_array($progress) ? zr_format_space((int)($progress['bytes_remain'] ?? 0), 3) : '0.000K';
        $file = is_array($progress) ? trim((string)($progress['path'] ?? '')) : '';
        $fileSize = '';
        if ($file !== '' && is_array($progress) && isset($progress['size']) && is_numeric($progress['size'])) {
            $fileSize = zr_format_space((int)$progress['size'], 3);
        }
        return [
            ['group' => 'pool', 'label' => 'Starting Pool Allocation', 'value' => ''],
            ['group' => 'pool', 'label' => 'Current Pool Allocation', 'value' => ''],
            ['group' => 'pool', 'label' => 'Difference', 'value' => ''],
            ['group' => 'work', 'label' => 'Files done', 'value' => ''],
            ['group' => 'work', 'label' => 'Files remaining', 'value' => $filesRemain],
            ['group' => 'work', 'label' => 'Bytes done', 'value' => ''],
            ['group' => 'work', 'label' => 'Bytes remaining', 'value' => $bytesRemain],
            [
                'group' => 'file',
                'label' => 'Current file',
                'value' => $file,
                'extra' => $fileSize,
                'wide' => true,
            ],
        ];
    }
    $pool = zr_pool_name($state);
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
        $currentSnap = zr_current_pool_snapshot($pool);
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
    return [
        ['group' => 'pool', 'label' => 'Starting Pool Allocation', 'value' => $startValue],
        ['group' => 'pool', 'label' => 'Current Pool Allocation', 'value' => $currentValue],
        ['group' => 'pool', 'label' => 'Difference', 'value' => $diffValue],
        ['group' => 'work', 'label' => 'Files done', 'value' => $filesDone],
        ['group' => 'work', 'label' => 'Files remaining', 'value' => $filesRemain],
        ['group' => 'work', 'label' => 'Bytes done', 'value' => $bytesDone],
        ['group' => 'work', 'label' => 'Bytes remaining', 'value' => $bytesRemain],
        [
            'group' => 'file',
            'label' => 'Current file',
            'value' => $file,
            'extra' => $fileSize,
            'wide' => true,
        ],
    ];
}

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

function zr_clear_marker(): array
{
    if (zr_running()['running']) {
        return ['ok' => false, 'error' => 'A rewrite is running.'];
    }
    zr_clear_saved_progress();
    @unlink(ZR_STOP);
    zr_syslog('Saved progress cleared because the path changed');
    return ['ok' => true];
}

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

function zr_files_snapshot_path(string $statePath): string
{
    return preg_replace('/\.json$/i', '', $statePath) . '.files.json';
}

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
    $cache = '/tmp/zfs.rewrite-byte-prefix.json';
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
    if ($payload !== false) {
        $tmp = $cache . '.' . getmypid();
        if (file_put_contents($tmp, $payload) !== false) {
            rename($tmp, $cache);
        }
    }
    return $prefix;
}

function zr_status(string $requestedRoot = ''): array
{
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
        $scanRaw = @file_get_contents('/tmp/zfs.rewrite.scan.json');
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
        $activeState['current_file'] = '';
    }

    $spaceStats = zr_status_stats($activeState, $progress, $phase === 'scanning');
    $spaceLines = zr_stats_as_lines($spaceStats);
    $poolRoot = zr_root_syntax($requestedRoot) ?? (string)(zr_read_cfg()['root'] ?? '');
    $poolName = $poolRoot !== '' ? zr_pool_for_path($poolRoot) : '';
    $runRoot = (string)($activeState['root'] ?? ($run['root'] ?? ''));
    $runPool = $runRoot !== '' ? zr_pool_for_path($runRoot) : '';
    $poolHealth = null;
    if ($poolName !== '') {
        $poolSnap = zr_current_pool_snapshot($poolName);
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
        'cfg_root' => (string)(zr_read_cfg()['root'] ?? ''),
        'run_pool' => $runPool,
        'pool_health' => $poolHealth,
        'degraded' => $poolHealth === 'DEGRADED',
    ];
}
