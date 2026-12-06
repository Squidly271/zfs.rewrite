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
 *   eligibility-filtered list sorted largest-first across the whole root
 *   (not per-directory)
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
  --root=/mnt/storage
  --state=./zfs-rewrite-state.json
  --log=./zfs-rewrite.log
  --lock=./zfs-rewrite.lock
  --sleep-ms=250
  --min-size=auto
  --physical
  --reset-state
  --help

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

$root = $options['root'] ?? '/mnt/storage';
$statePath = $options['state'] ?? $scriptDir . '/zfs-rewrite-state.json';
$logPath = $options['log'] ?? $scriptDir . '/zfs-rewrite.log';
$lockPath = $options['lock'] ?? $scriptDir . '/zfs-rewrite.lock';
$stopRequestPath = '/tmp/zfs.rewrite.stop';
$sleepMs = isset($options['sleep-ms']) ? (int)$options['sleep-ms'] : 0;
$minSizeRaw = $options['min-size'] ?? 'auto';
$physical = array_key_exists('physical', $options);
$resetState = array_key_exists('reset-state', $options);

$filesSnapshotPath = preg_replace('/\.json$/i', '', $statePath) . '.files.json';

function nowIso(): string
{
    return date('c');
}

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

function logLine(string $logPath, string $message): void
{
}

function persistProgress(string $statePath, string $filesSnapshotPath): void
{
    if (str_starts_with($statePath, '/boot/')) {
        return;
    }
    $boot = '/boot/config/plugins/zfs.rewrite';
    if (!is_dir($boot) && !@mkdir($boot, 0755, true) && !is_dir($boot)) {
        return;
    }
    foreach ([$statePath, $filesSnapshotPath] as $src) {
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

function runCmd(string $cmd): array
{
    $out = [];
    $exit = 0;
    exec($cmd . ' 2>&1', $out, $exit);
    return [$exit, $out];
}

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

function saveJsonFile(string $path, array $data): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException("Failed to encode JSON for {$path}");
    }
    $dir = dirname($path);
    if (!is_dir($dir)) {
        return;
    }
    @file_put_contents($path, $json . PHP_EOL, LOCK_EX);
}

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

function getDatasetRecordsizeBytes(string $dataset): ?int
{
    [$exit, $out] = runCmd('zfs get -Hp -o value recordsize ' . escapeshellarg($dataset));
    if ($exit !== 0 || empty($out)) {
        return null;
    }
    $v = trim($out[0]);
    return ctype_digit($v) ? (int)$v : null;
}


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


function poolNameForPath(string $path, array $datasets): ?string
{
    $ds = classifyPathDataset($path, $datasets);
    if ($ds === null) {
        return null;
    }
    $pool = explode('/', $ds['dataset'], 2)[0];
    return $pool !== '' ? $pool : null;
}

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

function computeAutoMinSizeForDataset(string $dataset, string $logPath): int
{
    $pool = explode('/', $dataset, 2)[0];

    $recordsize = getDatasetRecordsizeBytes($dataset) ?? (1024 ** 2);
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
    @file_put_contents('/tmp/zfs.rewrite.scan.json', $payload, LOCK_EX);
}

function buildGlobalFileList(
    string $root,
    bool $autoMode,
    int $manualMinSize,
    string $logPath,
    array &$datasetMinSizeOut,
    string $stopRequestPath
): array {
    $datasets = $autoMode ? fetchDatasetMountpoints() : [];
    $datasetMinSize = [];
    $fallbackLogged = false;
    $fallbackMinSize = 1024 ** 2;

    $files = [];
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
        if ($f->isDir()) {
            echo "scan: " . $f->getPathname() . PHP_EOL;
            continue;
        }
        if (!$f->isFile()) {
            continue;
        }

        $scanned++;
        $size = $f->getSize();
        $path = $f->getPathname();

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
                    $datasetMinSize[$name] = computeAutoMinSizeForDataset($name, $logPath);
                }
                $threshold = $datasetMinSize[$name];
            }
        } else {
            $threshold = $manualMinSize;
        }

        $lastPath = $path;
        $lastSize = $size;
        if ($size >= $threshold) {
            $files[] = ['path' => $path, 'size' => $size];
            $eligible++;
            $eligibleBytes += $size;
        }
        writeScanProgress($eligible, $eligibleBytes, $lastPath, $lastSize);
    }

    usort($files, static function (array $a, array $b): int {
        if ($a['size'] !== $b['size']) {
            return $b['size'] <=> $a['size'];
        }
        return strcmp($a['path'], $b['path']);
    });

    $datasetMinSizeOut = $datasetMinSize;
    writeScanProgress($eligible, $eligibleBytes, $lastPath, $lastSize, true);
    logLine($logPath, "Scanned {$scanned} files; " . count($files) . " eligible after min-size filter");
    return $files;
}

function buildFileRewriteCommand(string $path, bool $physical): string
{
    $dir = dirname($path);
    $file = basename($path);
    $rewrite = $physical ? 'zfs rewrite -v -P -- ' : 'zfs rewrite -v -- ';
    $inner = 'cd ' . escapeshellarg($dir) . ' && ' . $rewrite . escapeshellarg($file);
    return 'sh -c ' . escapeshellarg($inner);
}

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
        if (($healthSnap['health'] ?? null) === 'DEGRADED') {
            throw new RuntimeException("Pool {$rootPool} is degraded. A rewrite will not start until the pool is online.");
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

    $canResume = (
        isset($state['root'], $state['next_index']) &&
        $state['root'] === $realRoot &&
        isset($snapshot['files']) &&
        is_array($snapshot['files']) &&
        !$resetState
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

    if (!$canResume) {
        logLine($logPath, "Scanning tree under {$realRoot}");
        $datasetMinSize = [];
        $files = buildGlobalFileList($realRoot, $autoMode, $manualMinSize, $logPath, $datasetMinSize, $stopRequestPath);

        $snapshot = [
            'root' => $realRoot,
            'created_at' => nowIso(),
            'min_size_mode' => $autoMode ? 'auto' : 'manual',
            'manual_min_size_bytes' => $autoMode ? null : $manualMinSize,
            'dataset_min_size' => $datasetMinSize,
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
            'min_size_mode' => $autoMode ? 'auto' : 'manual',
            'free_baseline' => $freeBaseline,
            'starting_dataset' => $startDataset,
        ];
        saveJsonFile($statePath, $state);
        @unlink('/tmp/zfs.rewrite.scan.json');
        logLine($logPath, "Snapshot written: " . count($files) . " files (largest first)");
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

    $bytePrefix = bytePrefix($files);
    $runStartedAt = time();
    $runStartIndex = $nextIndex;

    for ($i = $nextIndex; $i < $total; $i++) {
        exitIfStopRequested($stopRequestPath, $logPath, 'Exiting before the next file', $i);
        $entry = $files[$i];
        $path = $entry['path'];
        $size = (int)$entry['size'];
        $n = $i + 1;

        $state['current_file'] = $path;
        $state['current_size'] = $size;
        $state['eta_seconds'] = etaSeconds($runStartedAt, $bytePrefix, $runStartIndex, $i);
        $state['updated_at'] = nowIso();
        saveJsonFile($statePath, $state);

        logLine($logPath, "[{$n}/{$total}] file={$path} size=" . formatBytes($size));

        $cmd = buildFileRewriteCommand($path, $physical);
        logLine($logPath, "  cmd={$cmd}");

        [$exitCode, $output] = runCmd($cmd);

        foreach ($output as $line) {
            logLine($logPath, "  {$line}");
        }

        if ($exitCode !== 0) {
            $failed++;
            logLine($logPath, "  -> FAILED (exit {$exitCode})");
            $state['last_error'] = [
                'at' => nowIso(),
                'index' => $i,
                'path' => $path,
                'exit_code' => $exitCode,
            ];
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
