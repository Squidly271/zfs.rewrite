<?php
declare(strict_types=1);

// Run with php tests/regressions.php [plugin-directory]. Never starts the worker.
$plugin = $argv[1] ?? dirname(__DIR__);
require $plugin . '/include/common.php';
$worker = file_get_contents($plugin . '/scripts/zfs-rewrite.php');
$start = strpos($worker, 'function nowIso(): string');
$end = strpos($worker, "\ntry {\n    \$realRoot", $start);
if ($start === false || $end === false) {
    throw new RuntimeException('Cannot isolate worker helper declarations.');
}
eval(substr($worker, $start, $end - $start));

$tmp = sys_get_temp_dir() . '/zr-regression-' . bin2hex(random_bytes(8));
mkdir($tmp, 0700);
$tmp = realpath($tmp);
$failures = 0;
function check(bool $passed, string $name): void
{
    global $failures;
    echo ($passed ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    $failures += $passed ? 0 : 1;
}
function rejects(string $path, string $root): bool
{
    try {
        buildFileRewriteCommand($path, false, $root);
        return false;
    } catch (RuntimeException $e) {
        return true;
    }
}
function removeFixture(string $path): void
{
    if (is_link($path) || !is_dir($path)) {
        unlink($path);
        return;
    }
    foreach (new FilesystemIterator($path) as $child) {
        removeFixture($child->getPathname());
    }
    rmdir($path);
}

$oldPath = getenv('PATH');
try {
    mkdir($tmp . '/root');
    mkdir($tmp . '/root/folder');
    mkdir($tmp . '/root-other');
    mkdir($tmp . '/bin');
    // A harmless command double records arguments. No real ZFS executable runs.
    file_put_contents($tmp . '/bin/zfs', "#!/bin/sh\nprintf '%s\\n' \"\$@\"\n");
    chmod($tmp . '/bin/zfs', 0700);
    putenv('PATH=' . $tmp . '/bin:' . $oldPath);
    $root = $tmp . '/root';
    $file = $root . '/folder/file';
    file_put_contents($file, 'inside');
    file_put_contents($tmp . '/root-other/file', 'outside');

    [$code, $out] = runCmd(buildFileRewriteCommand($file, true, $root));
    check($code === 0 && $out === ['rewrite', '-v', '-P', '--', 'file'], 'ordinary file and physical flag');
    $odd = $root . "/-quote' dollar\$ file";
    file_put_contents($odd, 'inside');
    [$code, $out] = runCmd(buildFileRewriteCommand($odd, false, $root));
    check($code === 0 && end($out) === basename($odd), 'shell quoting and dash-prefixed filename');
    mkdir($root . "/trailing\n");
    $newlineFile = $root . "/trailing\n/file";
    file_put_contents($newlineFile, 'inside');
    [$code, $out] = runCmd(buildFileRewriteCommand($newlineFile, false, $root));
    check($code === 0 && end($out) === 'file', 'directory name ending in newline');
    check(rejects($tmp . '/root-other/file', $root), 'reject sibling root with shared prefix');
    symlink($tmp . '/root-other/file', $root . '/link');
    check(rejects($root . '/link', $root), 'reject direct symlink');
    check(rejects($root . '/missing', $root), 'reject missing file');

    $command = buildFileRewriteCommand($file, false, $root);
    rename($root . '/folder', $root . '/original');
    symlink($tmp . '/root-other', $root . '/folder');
    check(rejects($file, $root), 'reject parent symlink in saved snapshot');
    [$code, $out] = runCmd($command);
    check($code !== 0 && !in_array('rewrite', $out, true), 'reject parent replaced after command preparation');
    unlink($root . '/folder');
    rename($root . '/original', $root . '/folder');
    $command = buildFileRewriteCommand($file, false, $root);
    unlink($file);
    symlink($tmp . '/root-other/file', $file);
    [$code, $out] = runCmd($command);
    check($code !== 0 && !in_array('rewrite', $out, true), 'reject final symlink after command preparation');

    $errors = [];
    for ($i = 0; $i < 6000; $i++) {
        $errors[] = ['path' => '/mnt/pool/' . str_repeat('a', 160) . $i,
            'exit_code' => 1, 'index' => $i, 'at' => '2026-12-09T00:00:00+00:00'];
    }
    $state = ['next_index' => 6000, 'total' => 10000, 'failed' => 6000, 'errors' => $errors];
    $statePath = $tmp . '/state.json';
    saveJsonFile($statePath, $state);
    check(filesize($statePath) > 1048576, 'fixture exceeds former 1 MiB limit');
    check(zr_read_json($statePath) === $state, 'large checkpoint preserves resume index and errors');
    saveRewriteErrors($statePath, $errors);
    check(zr_read_json(rewriteErrorsPath($statePath)) === ['errors' => $errors], 'large error sidecar remains readable');
    check(count(zr_error_list(zr_read_json($statePath))) === 6000, 'status error list retains all failures');
    file_put_contents($tmp . '/invalid.json', '{');
    check(zr_read_json($tmp . '/invalid.json') === [], 'invalid JSON remains rejected');
    check(zr_read_json($tmp . '/absent.json') === [], 'missing JSON remains empty');
} finally {
    putenv('PATH=' . $oldPath);
    removeFixture($tmp);
}
exit($failures === 0 ? 0 : 1);
