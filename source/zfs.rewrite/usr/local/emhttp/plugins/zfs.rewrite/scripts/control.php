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
 * Change a run from the page, or from array shutdown.
 *
 * POST action is save, start, stop, abandon, resume, or defaults. save and start take the form fields.
 * save writes the settings and publishes a fresh status, so the pool allocation follows the saved path.
 * start refuses when the form differs from the saved settings, and does not write those settings.
 * resume stores only auto_resume, yes or no, and leaves the other settings alone.
 * start may include reset=yes. stop asks the rewrite to exit after the current file.
 * abandon deletes saved progress when nothing is running.
 * defaults deletes saved progress and both settings files when nothing is running.
 *
 * The command line accepts only --array-stop. That writes an array stop and does not return until the current file has finished.
 */
require_once dirname(__DIR__) . '/include/common.php';

if (PHP_SAPI === 'cli') {
    if (($argv[1] ?? '') === '--array-stop') {
        $result = zr_request_stop('array');
        if (($result['ok'] ?? false) && !empty($result['running'])) {
            $state = zr_read_json(ZR_LIVE . '/zfs-rewrite-state.json');
            $file = (string)($state['current_file'] ?? '');
            echo $file !== ''
                ? 'ZFS Rewrite: waiting for ' . $file . " file to finish\n"
                : "ZFS Rewrite: waiting for the current operation to finish\n";
            flush();
            zr_wait_for_exit();
        } elseif (!($result['ok'] ?? false)) {
            fwrite(STDERR, 'ZFS Rewrite: ' . (string)($result['error'] ?? 'Could not stop the rewrite.') . "\n");
        }
        exit(($result['ok'] ?? false) ? 0 : 1);
    }
    fwrite(STDERR, "usage: control.php --array-stop\n");
    exit(1);
}

header('Content-Type: application/json; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Use POST.']);
    exit;
}

$action = (string)($_POST['action'] ?? '');
if ($action === 'abandon') {
    echo json_encode(zr_clear_marker());
    exit;
}
if ($action === 'defaults') {
    echo json_encode(zr_reset_settings());
    exit;
}
if ($action === 'save' || $action === 'start') {
    if (zr_running()['running']) {
        echo json_encode(['ok' => false, 'error' => 'A rewrite is running. Settings cannot be changed until it stops.']);
        exit;
    }
    $mustExist = zr_array_started();
    $cfg = zr_normalize_cfg($_POST, $action === 'start' ? true : $mustExist);
    if (is_string($cfg)) {
        echo json_encode(['ok' => false, 'error' => $cfg]);
        exit;
    }
    if ($action === 'start' && zr_settings_unapplied($cfg)) {
        echo json_encode([
            'ok' => false,
            'unsaved' => true,
            'error' => 'Save or cancel the changes in the settings first.',
        ]);
        exit;
    }
    zr_write_cfg($cfg);
    if ($action === 'save') {
        zr_publish_status();
        echo json_encode(['ok' => true, 'warning' => zr_root_warning($cfg['root'])]);
        exit;
    }
    $reset = (($_POST['reset'] ?? '') === 'yes');
    $result = zr_launch($cfg, $reset);
    $result['warning'] = zr_root_warning($cfg['root']);
    echo json_encode($result);
    exit;
}

if ($action === 'stop') {
    echo json_encode(zr_request_stop('user'));
    exit;
}
if ($action === 'resume') {
    echo json_encode(zr_set_auto_resume((string)($_POST['auto_resume'] ?? '')));
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
