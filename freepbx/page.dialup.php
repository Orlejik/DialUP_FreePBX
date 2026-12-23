<?php
if (!defined('FREEPBX_IS_AUTH')) {
    die('No direct script access allowed');
}

// // Dial Up group settings
// $groupSettings = [];
// $groupSettingsError = null;

// try {
//     $pdo = FreePBX::Database();

//     $stmt = $pdo->prepare("
//         SELECT
//             group_id,
//             enabled,
//             max_attempts_per_day,
//             retry_at_end,
//             wrapup_seconds,
//             updated_at
//         FROM dialup_group_settings
//         WHERE group_id = ?
//     ");

//     $stmt->execute([115]);

//     $groupSettings = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

//     if (empty($groupSettings)) {
//         $groupSettingsError = 'Group 115 settings not found.';
//     }

// } catch (Throwable $e) {
//     error_log('Dial Up group settings error: ' . $e->getMessage());
//     $groupSettingsError = 'Unable to load group settings.';
// }

function dialup_escape($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// $queueId = '115';
// Multi-Queue: selected queue is local to this request.
$queueId = null;
$queueSelectionError = null;
$managedQueues = [];
$managedQueuesLoaded = false;

try {
    $pdo = FreePBX::Database();

    $stmt = $pdo->query("
        SELECT
            mq.queue_id,
            COALESCE(q.descr, '[Missing in FreePBX]') AS queue_name
        FROM dialup_managed_queues mq
        LEFT JOIN queues_config q
            ON q.extension = CAST(mq.queue_id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci
        WHERE mq.is_managed = 1
        ORDER BY mq.queue_id
    ");

    $managedQueues = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $managedQueuesLoaded = true;

    $requestedQueue = $_GET['queue_id'] ?? null;
    // DIALUP_JOB_FILTER_FIX_V01
    if ($requestedQueue === '') {
        $requestedQueue = null;
    }

    if ($requestedQueue !== null) {
        if (!is_string($requestedQueue)
            || !preg_match('/^[0-9]{2,10}$/D', $requestedQueue)) {
            throw new RuntimeException('Invalid queue ID');
        }

        foreach ($managedQueues as $queue) {
            if ((string)$queue['queue_id'] === $requestedQueue) {
                $queueId = $requestedQueue;
                break;
            }
        }

        if ($queueId === null) {
            throw new RuntimeException('Queue is not managed by Dial Up');
        }
    } elseif (!empty($managedQueues)) {
        $queueId = (string)$managedQueues[0]['queue_id'];
    } else {
        $queueSelectionError = 'No queues configured for Dial Up.';
    }

} catch (Throwable $e) {
    error_log('Dial Up queue selection error: ' . $e->getMessage());
    $queueSelectionError = 'Unable to load selected queue.';
}


// Queue name is available on all tabs, not only Operators.
$queueName = '';

if ($queueId !== null) {
    foreach ($managedQueues as $managedQueue) {
        if ((string)$managedQueue['queue_id'] === $queueId) {
            $queueName = (string)$managedQueue['queue_name'];
            break;
        }
    }
}

$allowedTabs = ['monitoring', 'operators', 'settings'];
$activeTab = (isset($_GET['tab']) && is_string($_GET['tab'])) ? $_GET['tab'] : 'monitoring';
if (!in_array($activeTab, $allowedTabs, true)) {
    $activeTab = 'monitoring';
}

$admin = $_SESSION['AMP_user'] ?? null;
$hasDialupAccess = is_object($admin)
    && method_exists($admin, 'checkSection')
    && $admin->checkSection('dialup');
if (!$hasDialupAccess) {
    http_response_code(403);
    die('Access denied');
}

// DIALUP_QUEUE_SELECTION_ACL_V01
// Enforce queue authorization before AJAX and Monitoring.
// View History OR Manage Jobs permits reading queue data.
require_once '/opt/dialup/queue_permissions_v01_staged.php';

$dialupVisibleQueueIds = [];

try {
    $dialupQueueAclDb = FreePBX::Database();

    $dialupViewQueueIds = dialupAclV01AllowedQueues(
        $dialupQueueAclDb,
        $admin,
        'view_history'
    );

    $dialupManageQueueIds = dialupAclV01AllowedQueues(
        $dialupQueueAclDb,
        $admin,
        'manage_jobs'
    );

    $dialupVisibleQueueIds = array_values(
        array_unique(
            array_filter(
                array_map(
                    'intval',
                    array_merge(
                        $dialupViewQueueIds,
                        $dialupManageQueueIds
                    )
                ),
                function ($id) {
                    return $id > 0;
                }
            )
        )
    );

    sort($dialupVisibleQueueIds, SORT_NUMERIC);

    // Restrict the existing managed-queue navigation list.
    // Administrators retain all managed queues through ACL.
    $managedQueues = array_values(
        array_filter(
            $managedQueues,
            function ($row) use ($dialupVisibleQueueIds) {
                return in_array(
                    (int)$row['queue_id'],
                    $dialupVisibleQueueIds,
                    true
                );
            }
        )
    );

    $dialupExplicitQueue =
        array_key_exists('queue_id', $_GET) &&
        $_GET['queue_id'] !== '';

    // A crafted URL must not select another queue.
    if (
        $dialupExplicitQueue &&
        is_string($_GET['queue_id']) &&
        ctype_digit($_GET['queue_id']) &&
        !in_array(
            (int)$_GET['queue_id'],
            $dialupVisibleQueueIds,
            true
        )
    ) {
        http_response_code(403);
        die('Selected Dial Up queue access denied');
    }

    // Without an explicit queue, choose the first permitted
    // queue rather than the first globally managed queue.
    if (
        !$dialupExplicitQueue &&
        $queueSelectionError === null &&
        !empty($managedQueues) &&
        (
            $queueId === null ||
            !in_array(
                (int)$queueId,
                $dialupVisibleQueueIds,
                true
            )
        )
    ) {
        $queueId = (string)$managedQueues[0]['queue_id'];
    }

    // Default deny for users without queue assignments.
    // Preserve the original no-queues workflow for admins.
    $dialupQueueAclIsAdmin =
        is_object($admin) &&
        method_exists($admin, 'checkSection') &&
        ($admin->checkSection('*') || $admin->checkSection('dialup_admin'));

    if (
        empty($managedQueues) &&
        !$dialupQueueAclIsAdmin
    ) {
        $queueId = null;
        $queueSelectionError =
            'No Dial Up queue permissions assigned.';
    }

    // Recalculate the selected queue name from the
    // filtered list. Never reuse a name selected earlier
    // from the unrestricted managed-queue list.
    $queueName = '';

    if ($queueId !== null) {
        foreach ($managedQueues as $managedQueue) {
            if ((string)$managedQueue['queue_id'] ===
                (string)$queueId) {
                $queueName =
                    (string)$managedQueue['queue_name'];
                break;
            }
        }
    }

} catch (Throwable $e) {
    error_log(
        'Dial Up queue authorization: ' . $e->getMessage()
    );

    http_response_code(503);
    die('Dial Up queue authorization unavailable');
}
// END DIALUP_QUEUE_SELECTION_ACL_V01

if (empty($_SESSION['dialup_csrf_token']) || !is_string($_SESSION['dialup_csrf_token'])) {
    $_SESSION['dialup_csrf_token'] = bin2hex(random_bytes(32));
}

// DIALUP_LIVE_CALLS_API_V01
// DIALUP_LIVE_QUEUE_ACL_HELPER_V01
require_once '/opt/dialup/queue_permissions_v01_staged.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
    && ($_GET['dialup_live_calls'] ?? null) === '1') {

    try {
        $db = FreePBX::Database();

        // DIALUP_LIVE_QUEUE_ACL_V01
        // Queue visibility: View History OR Manage Jobs.

        $dialupLiveViewQueues = dialupAclV01AllowedQueues(
            $db,
            $admin,
            'view_history'
        );

        $dialupLiveManageQueues = dialupAclV01AllowedQueues(
            $db,
            $admin,
            'manage_jobs'
        );

        $dialupLiveAllowedQueues = array_values(
            array_unique(
                array_filter(
                    array_map(
                        'intval',
                        array_merge(
                            $dialupLiveViewQueues,
                            $dialupLiveManageQueues
                        )
                    ),
                    function ($id) {
                        return $id > 0;
                    }
                )
            )
        );

        sort($dialupLiveAllowedQueues, SORT_NUMERIC);

        // Empty permissions always return zero calls.
        $dialupLiveAclClause = empty($dialupLiveAllowedQueues)
            ? 'AND 1 = 0'
            : 'AND c.queue_id IN (' .
                implode(',', $dialupLiveAllowedQueues) . ')';

        $dialupLiveIsAdmin = is_object($admin)
            && method_exists($admin, 'checkSection')
            && ($admin->checkSection('*') || $admin->checkSection('dialup_admin'));

        // DIALUP_LIVE_AMI_V02
        // Use a recent snapshot; never contact AMI from HTTP.
        $snapshotRaw = @file_get_contents(
            '/run/dialup-live-channels.json'
        );

        $snapshot = is_string($snapshotRaw)
            ? json_decode($snapshotRaw, true)
            : null;

        $snapshotTime = is_array($snapshot)
            ? ($snapshot['checked_at_unix'] ?? null)
            : null;

        $snapshotAge = is_numeric($snapshotTime)
            ? time() - (int)$snapshotTime
            : -1;

        $snapshotFresh = is_array($snapshot)
            && ($snapshot['status'] ?? '') === 'ok'
            && is_array($snapshot['call_ids'] ?? null)
            && $snapshotAge >= 0
            && $snapshotAge <= 45;

        $activeAsteriskCalls = [];

        if ($snapshotFresh) {
            foreach ($snapshot['call_ids'] as $snapshotCallId) {
                if (is_int($snapshotCallId) && $snapshotCallId > 0) {
                    $activeAsteriskCalls[$snapshotCallId] = true;
                }
            }
        }

        $stmt = $db->query("
            SELECT
                c.id,
                c.job_id,
                c.queue_id,
                c.extension,
                c.status,
                c.action_id,
                c.started_at,
                TIMESTAMPDIFF(
                    SECOND,
                    COALESCE(c.started_at, c.created_at),
                    NOW()
                ) AS elapsed_seconds,
                TIMESTAMPDIFF(
                    SECOND,
                    c.updated_at,
                    NOW()
                ) AS update_age_seconds,
                CASE
                    WHEN pc.call_id IS NULL THEN 0
                    ELSE 1
                END AS pending_completion
            FROM dialup_calls c
            LEFT JOIN dialup_pending_completions pc
                ON pc.call_id = c.id
               AND pc.applied_at IS NULL
            WHERE c.status IN (
                'reserved',
                'originating',
                'ringing',
                'client_answered',
                'agent_connected'
            )
              {$dialupLiveAclClause}
            ORDER BY c.created_at DESC, c.id DESC
            LIMIT 101
        ");

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $truncated = count($rows) > 100;

        $calls = [];

        foreach (array_slice($rows, 0, 100) as $row) {
            $callId = (int)$row['id'];
            $asteriskState = 'ami_unavailable';

            if ($snapshotFresh) {
                if (isset($activeAsteriskCalls[$callId])) {
                    $asteriskState = 'active';
                } elseif (
                    $row['status'] === 'reserved' &&
                    $row['action_id'] === null &&
                    $row['started_at'] === null
                ) {
                    $asteriskState = 'not_dispatched';
                } else {
                    $asteriskState = 'not_detected';
                }
            }
            $calls[] = [
                'id' => (int)$row['id'],
                'job_id' => (int)$row['job_id'],
                'queue_id' => (int)$row['queue_id'],
                'extension' => (string)$row['extension'],
                'status' => (string)$row['status'],
                'elapsed_seconds' => max(0, (int)$row['elapsed_seconds']),
                'update_age_seconds' => max(0, (int)$row['update_age_seconds']),
                'pending_completion' => (bool)$row['pending_completion'],
                'asterisk_state' => $asteriskState
            ];
        }

        $payload = [
            'success' => true,
            'calls' => $calls,
            'count' => count($calls),
            'truncated' => $truncated,
            'channel_snapshot' => [
                'status' => $snapshotFresh ? 'fresh' : 'unavailable',
                'age_seconds' => $snapshotFresh ? $snapshotAge : null,
                // DIALUP_LIVE_GLOBAL_COUNT_ADMIN_ONLY_V01
                'asterisk_channels' => (
                    $dialupLiveIsAdmin && $snapshotFresh
                )
                    ? (int)($snapshot['asterisk_channels'] ?? 0)
                    : null
            ],
            'checked_at' => date('c')
        ];

        $httpStatus = 200;

    } catch (Throwable $e) {
        error_log('DialUp Live Monitoring: ' . $e->getMessage());

        $payload = [
            'success' => false,
            'error' => 'Live monitoring unavailable'
        ];

        $httpStatus = 500;
    }

    while (ob_get_level() > 0) {
        if (!ob_end_clean()) {
            exit;
        }
    }

    http_response_code($httpStatus);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');

    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

// DIALUP_LIVE_STATUS_V01
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
    && ($_GET['dialup_engine_status'] ?? null) === '1') {

    $running = function ($script) {
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $path) {
            $cmd = @file_get_contents($path);
            if (!is_string($cmd) || $cmd === '') {
                continue;
            }

            $args = explode("\0", trim($cmd, "\0"));
            if (
                in_array($script, $args, true) ||
                (
                    $script === '__DIALUP_LISTENER__' &&
                    in_array('--managed-queues', $args, true) &&
                    count(preg_grep(
                        '~^/opt/dialup/ami_listener_v[0-9]+_[A-Za-z0-9_]+\.php$~D',
                        $args
                    )) === 1
                )
            ) {
                return true;
            }
        }
        return false;
    };

    $listener = $running('__DIALUP_LISTENER__');
    $scheduler = $running('/opt/dialup/scheduler_v01.sh');

    $heartbeat = json_decode(
        (string)@file_get_contents('/run/dialup-listener-heartbeat.json'),
        true
    );

    $age = is_array($heartbeat) && isset($heartbeat['updated_at'])
        ? time() - (int)$heartbeat['updated_at']
        : -1;

    $ready = $listener
        && is_array($heartbeat)
        && ($heartbeat['mode'] ?? '') === 'managed-queues'
        && $age >= 0
        && $age <= 45;

    // DIALUP_ENGINE_STATUS_ACL_V02
    // Global recovery diagnostics execute for administrators only.
    $dialupEngineIsAdmin = is_object($admin)
        && method_exists($admin, 'checkSection')
        && ($admin->checkSection('*') || $admin->checkSection('dialup_admin'));

    $recovery = [
        'status' => 'unknown',
        'checked_at' => null,
        'last_success_at' => null,
        'mode' => 'monitoring_only',
        'pre_dispatch' => null,
        'aged_calls' => null
    ];

    if ($dialupEngineIsAdmin) {
    // DIALUP_RECOVERY_UI_V01
    $recovery = [
        'status' => 'unknown',
        'checked_at' => null,
        'last_success_at' => null,
        'mode' => 'unknown',
        'pre_dispatch' => null,
        'aged_calls' => null
    ];

    $raw = @file_get_contents('/run/dialup-recovery-status.json');
    $meta = is_string($raw) ? json_decode($raw, true) : null;

    if (is_array($meta)) {
        $age = time() - (int)($meta['checked_at_unix'] ?? 0);

        $recovery['status'] = ($age >= 0 && $age <= 720)
            ? (string)($meta['result'] ?? 'unknown')
            : 'stale';

        $recovery['checked_at'] = $meta['checked_at'] ?? null;
        $recovery['last_success_at'] = $meta['last_success_at'] ?? null;
        $recovery['mode'] = ($meta['mode'] ?? '') === 'pre_dispatch_auto'
            ? 'pre_dispatch_auto' : 'monitoring_only';
    }

    try {
        $rdb = FreePBX::Database();

        $counts = $rdb->query("
            SELECT
                SUM(CASE
                    WHEN c.status = 'reserved'
                     AND c.action_id IS NULL
                     AND c.started_at IS NULL
                     AND c.call_id IS NULL
                     AND c.updated_at <= DATE_SUB(NOW(), INTERVAL 180 SECOND)
                     AND j.status = 'reserved'
                     AND j.group_id = c.queue_id
                     AND os.state = 'reserved'
                     AND os.queue_id = c.queue_id
                     AND os.reservation_expires_at <= NOW()
                     AND pc.call_id IS NULL
                    THEN 1 ELSE 0
                END) AS pre_dispatch,

                SUM(CASE
                    WHEN c.status IN (
                        'originating',
                        'ringing',
                        'client_answered',
                        'agent_connected'
                    )
                     AND c.updated_at <= DATE_SUB(NOW(), INTERVAL 180 SECOND)
                    THEN 1 ELSE 0
                END) AS aged_calls

            FROM dialup_calls c

            LEFT JOIN dialup_jobs j
                ON j.id = c.job_id

            LEFT JOIN dialup_operator_state os
                ON os.extension = c.extension
               AND os.job_id = c.job_id
               AND os.reservation_token = c.reservation_token

            LEFT JOIN dialup_pending_completions pc
                ON pc.call_id = c.id

            WHERE c.status IN (
                'reserved',
                'originating',
                'ringing',
                'client_answered',
                'agent_connected'
            )
        ")->fetch(PDO::FETCH_ASSOC);

        $recovery['pre_dispatch'] = (int)$counts['pre_dispatch'];
        $recovery['aged_calls'] = (int)$counts['aged_calls'];

    } catch (Throwable $e) {
        error_log('DialUp Recovery UI: ' . $e->getMessage());
    }


    }
    // END DIALUP_ENGINE_STATUS_ACL_V02
    // DIALUP_LIVE_STATUS_BUFFER_FIX_V01
    // Remove FreePBX HTML output buffers before returning JSON.
    while (ob_get_level() > 0) {
        if (!ob_end_clean()) {
            exit;
        }
    }

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');

    echo json_encode([
        'listener' => !$listener
            ? 'stopped'
            : ($ready ? 'running' : 'warning'),
        'scheduler' => $scheduler ? 'running' : 'stopped',
        'recovery' => $recovery,
        'checked_at' => date('c')
    ]);

    exit;
}
$dialupMessage = '';
$dialupMessageType = 'info';
$groups = [];
$jobs = [];
$error = null;
$operators = [];
$queueError = null;
$settingsError = null;
$operatorSettings = [];

// DIALUP_ENGINE_BUTTONS_V01
$hasDialupControlAccess = is_object($admin)
    && method_exists($admin, 'checkSection')
    && ($admin->checkSection('*') || $admin->checkSection('dialup_admin'));

// Job management is available to authorized Dial Up users.
// Engine Start/Stop continues to require administrative access.
$hasDialupJobManagementAccess = $hasDialupAccess;

// DIALUP_JOBS_ACL_HELPER_V01
require_once '/opt/dialup/queue_permissions_v01_staged.php';

// DIALUP_QUEUE_ACL_SAVE_ROUTER_V01
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && array_key_exists('dialup_acl_action', $_POST)) {

    if (!$hasDialupControlAccess) {
        http_response_code(403);
        die('ACL administration access denied');
    }

    require_once '/opt/dialup/queue_permissions_save_v01_staged.php';

    try {
        $aclSaveDb = FreePBX::Database();

        $aclSaveDb->setAttribute(
            PDO::ATTR_ERRMODE,
            PDO::ERRMODE_EXCEPTION
        );

        $aclResult = dialupAclSaveV01(
            $aclSaveDb,
            $admin,
            $_POST,
            $_SESSION['dialup_csrf_token']
        );

        $_SESSION['dialup_acl_feedback'] = [
            'username' => (string)$aclResult['username'],
            'changed' => (int)$aclResult['changed_queues']
        ];

        $aclRedirect = 'config.php?display=dialup&tab=settings';

        if ($queueId !== null) {
            $aclRedirect .= '&queue_id='
                . rawurlencode((string)$queueId);
        }

        $aclRedirect .= '&dialup_acl_user='
            . rawurlencode((string)$aclResult['username']);

        header('Location: ' . $aclRedirect, true, 303);
        exit;

    } catch (InvalidArgumentException $e) {
        http_response_code(400);
        die('Invalid queue permission request');

    } catch (Throwable $e) {
        error_log(
            'Dial Up ACL save failed: ' . $e->getMessage()
        );

        http_response_code(500);
        die('Unable to save queue permissions');
    }
}
// DIALUP_BULK_JOB_MANAGEMENT_V01
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && isset($_POST['dialup_bulk_action'])) {

    if (!$hasDialupJobManagementAccess) {
        http_response_code(403);
        die('Bulk Job management access denied');
    }

    $csrf = $_POST['csrf_token'] ?? null;

    if (!is_string($csrf) ||
        !hash_equals($_SESSION['dialup_csrf_token'], $csrf)) {
        http_response_code(403);
        die('Invalid CSRF token');
    }

    $bulkAction = $_POST['dialup_bulk_action'];
    $bulkSource = $_POST['bulk_source_file'] ?? null;
    $rawCount = $_POST['bulk_expected_count'] ?? null;

    if (!is_string($bulkAction) ||
        !in_array($bulkAction, ['cancel', 'reactivate'], true) ||
        !is_string($bulkSource) ||
        $bulkSource === '' ||
        strlen($bulkSource) > 190 ||
        !is_string($rawCount) ||
        !ctype_digit($rawCount) ||
        (int)$rawCount < 1 ||
        (int)$rawCount > 100) {
        http_response_code(400);
        die('Invalid bulk operation');
    }

    $expectedCount = (int)$rawCount;
    $bulkDb = null;

    try {
        $bulkDb = FreePBX::Database();

        if ($bulkDb->query('SELECT DATABASE()')->fetchColumn()
            !== 'asterisk') {
            throw new RuntimeException('Unexpected database');
        }

        $bulkDb->exec('SET SESSION innodb_lock_wait_timeout = 3');
        $bulkDb->beginTransaction();

        $manifestStmt = $bulkDb->prepare("
            SELECT source_file, group_id, list_date, row_count
            FROM dialup_import_files_v02
            WHERE source_file = ?
            FOR UPDATE
        ");
        $manifestStmt->execute([$bulkSource]);
        $manifest = $manifestStmt->fetch(PDO::FETCH_ASSOC);

        if (!$manifest) {
            throw new RuntimeException('Import not found');
        }

        $queue = (int)$manifest['group_id'];

        if (!dialupAclV01CanAccessQueue(
            $bulkDb,
            $admin,
            $queue,
            'manage_jobs'
        )) {
            throw new RuntimeException('Queue management denied');
        }

        $today = $bulkDb->query('SELECT CURDATE()')->fetchColumn();

        if ($manifest['list_date'] !== $today) {
            throw new RuntimeException(
                'Bulk actions require a current-day import'
            );
        }

        // DIALUP_BULK_IMPORT_INTEGRITY_GUARD_V01
        // The registry and all numbered Jobs must match before any update.
        $integrityStmt = $bulkDb->prepare("
            SELECT COUNT(*)
            FROM dialup_jobs
            WHERE group_id = ?
              AND LEFT(
                  source_file, CHAR_LENGTH(?) + 1
              ) = CONCAT(?, '#')
              AND SUBSTRING(
                  source_file, CHAR_LENGTH(?) + 2
              ) REGEXP '^[0-9]{6,}$'
        ");

        $integrityStmt->execute([
            $queue,
            $bulkSource,
            $bulkSource,
            $bulkSource
        ]);

        $actualRows = (int)$integrityStmt->fetchColumn();

        if ($actualRows !== (int)$manifest['row_count'] ||
            $actualRows < 1) {
            throw new RuntimeException(
                'Import integrity mismatch: bulk action denied'
            );
        }

        $oldStatus = $bulkAction === 'cancel'
            ? 'pending' : 'cancelled';

        $newStatus = $bulkAction === 'cancel'
            ? 'cancelled' : 'pending';

        $settings = null;

        if ($bulkAction === 'reactivate') {
            $settingsStmt = $bulkDb->prepare("
                SELECT gs.enabled, gs.max_attempts_per_day,
                       mq.is_managed
                FROM dialup_group_settings gs
                JOIN dialup_managed_queues mq
                    ON mq.queue_id = gs.group_id
                WHERE gs.group_id = ?
                FOR UPDATE
            ");
            $settingsStmt->execute([$queue]);
            $settings = $settingsStmt->fetch(PDO::FETCH_ASSOC);

            if (!$settings ||
                (int)$settings['enabled'] !== 1 ||
                (int)$settings['is_managed'] !== 1 ||
                (int)$settings['max_attempts_per_day'] < 1) {
                throw new RuntimeException(
                    'Queue not enabled for reactivation'
                );
            }
        }

        // Exact file prefix, numeric record suffix, locked Jobs.
        $jobsStmt = $bulkDb->prepare("
            SELECT id, group_id, list_date,
                   attempts_today, status
            FROM dialup_jobs
            WHERE group_id = ?
              AND LEFT(
                  source_file, CHAR_LENGTH(?) + 1
              ) = CONCAT(?, '#')
              AND SUBSTRING(
                  source_file, CHAR_LENGTH(?) + 2
              ) REGEXP '^[0-9]{6,}$'
              AND status = ?
            ORDER BY id
            LIMIT 101
            FOR UPDATE
        ");

        $jobsStmt->execute([
            $queue,
            $bulkSource,
            $bulkSource,
            $bulkSource,
            $oldStatus
        ]);

        $jobs = $jobsStmt->fetchAll(PDO::FETCH_ASSOC);
        $count = count($jobs);

        if ($count < 1 || $count > 100 ||
            $count !== $expectedCount) {
            throw new RuntimeException(
                'Eligible Job count changed or exceeds safety limit'
            );
        }

        $activeStmt = $bulkDb->prepare("
            SELECT id
            FROM dialup_calls
            WHERE job_id = ?
              AND status IN (
                  'reserved', 'originating', 'ringing',
                  'client_answered', 'agent_connected'
              )
            LIMIT 1
            FOR UPDATE
        ");

        $operatorStmt = $bulkDb->prepare("
            SELECT extension
            FROM dialup_operator_state
            WHERE job_id = ?
            FOR UPDATE
        ");

        $updateStmt = $bulkDb->prepare("
            UPDATE dialup_jobs
            SET status = ?, updated_at = NOW()
            WHERE id = ? AND status = ?
        ");

        $auditStmt = $bulkDb->prepare("
            INSERT INTO dialup_job_action_log
                (job_id, queue_id, admin_username,
                 action, old_status, new_status)
            VALUES (?, ?, ?, ?, ?, ?)
        ");

        // Precheck all jobs before modifying any.
        foreach ($jobs as $job) {
            $jobId = (int)$job['id'];

            if ($job['list_date'] !== $today ||
                (int)$job['group_id'] !== $queue ||
                $job['status'] !== $oldStatus) {
                throw new RuntimeException(
                    'Job date, queue or status mismatch'
                );
            }

            if ($bulkAction === 'reactivate' &&
                (int)$job['attempts_today'] >=
                (int)$settings['max_attempts_per_day']) {
                throw new RuntimeException(
                    'Daily attempt limit reached for Job #' . $jobId
                );
            }

            $activeStmt->execute([$jobId]);

            if ($activeStmt->fetchColumn() !== false) {
                throw new RuntimeException(
                    'Active Call for Job #' . $jobId
                );
            }

            $activeStmt->closeCursor();

            $operatorStmt->execute([$jobId]);

            if ($operatorStmt->fetchColumn() !== false) {
                throw new RuntimeException(
                    'Operator reservation for Job #' . $jobId
                );
            }

            $operatorStmt->closeCursor();
        }

        foreach ($jobs as $job) {
            $jobId = (int)$job['id'];

            $updateStmt->execute([
                $newStatus,
                $jobId,
                $oldStatus
            ]);

            if ($updateStmt->rowCount() !== 1) {
                throw new RuntimeException(
                    'Concurrent modification of Job #' . $jobId
                );
            }

            $auditStmt->execute([
                $jobId,
                $queue,
                (string)$admin->username,
                $bulkAction,
                $oldStatus,
                $newStatus
            ]);
        }

        $bulkDb->commit();

        $_SESSION['dialup_job_notice'] = [
            'type' => 'success',
            'message' => 'Bulk ' . $bulkAction .
                ': ' . $count . ' Jobs updated successfully'
        ];

    } catch (Throwable $e) {
        if ($bulkDb instanceof PDO &&
            $bulkDb->inTransaction()) {
            $bulkDb->rollBack();
        }

        error_log('Dial Up Bulk Jobs: ' . $e->getMessage());

        $_SESSION['dialup_job_notice'] = [
            'type' => 'danger',
            'message' => 'Bulk operation rejected: ' .
                $e->getMessage()
        ];
    }

    header(
        'Location: config.php?display=dialup&tab=monitoring'
        . '&jobs_file=' . rawurlencode($bulkSource)
        . '#dialup-imported-jobs',
        true,
        303
    );
    exit;
}
// DIALUP_FTP_SOURCE_HANDLER_V01
require_once '/opt/dialup/queue_source_settings_v04.php';

dialupQueueSourceHandlePost(
    $admin,
    (bool)($hasDialupControlAccess ?? false),
    $queueId
);
// END DIALUP_FTP_SOURCE_HANDLER_V01
// DIALUP_MANUAL_JOB_CREATE_V01
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && isset($_POST['dialup_manual_add'])) {

    if (!$hasDialupJobManagementAccess) {
        http_response_code(403);
        die('Job management access denied');
    }

    $token = $_POST['csrf_token'] ?? null;

    if (!is_string($token) ||
        !isset($_SESSION['dialup_csrf_token']) ||
        !hash_equals($_SESSION['dialup_csrf_token'], $token)) {
        http_response_code(403);
        die('Invalid CSRF token');
    }

    $db = null;
    $targetQueue = 0;

    try {
        $rawQueue = $_POST['manual_queue'] ?? null;
        $rawPhone = $_POST['manual_phone'] ?? null;
        $rawEvent = $_POST['manual_event_id'] ?? '';
        $rawTestMode = $_POST['manual_allow_duplicate'] ?? '0';

        if (!is_string($rawTestMode) ||
            !in_array($rawTestMode, ['0', '1'], true)) {
            throw new RuntimeException('Invalid test mode');
        }

        $allowDuplicate = $rawTestMode === '1';

        if ($allowDuplicate && !$hasDialupControlAccess) {
            throw new RuntimeException(
                'Administrator access required for test mode'
            );
        }

        if (!is_string($rawQueue) ||
            !preg_match('/^[0-9]{2,10}$/D', $rawQueue) ||
            !is_string($rawPhone) ||
            !is_string($rawEvent)) {
            throw new RuntimeException('Invalid manual job fields');
        }

        $targetQueue = (int)$rawQueue;
        $rawPhone = trim($rawPhone);

        if (preg_match('/^0[0-9]{8}$/D', $rawPhone)) {
            $phone = '992' . $rawPhone;
        } elseif (preg_match('/^9920[0-9]{8}$/D', $rawPhone)) {
            $phone = $rawPhone;
        } else {
            throw new RuntimeException(
                'Phone must be 0XXXXXXXX or 9920XXXXXXXX'
            );
        }

        $localPhone = substr($phone, 3);
        $event = trim($rawEvent);

        if ($event === '') {
            $event = 'MANUAL-' .
                strtoupper(bin2hex(random_bytes(10)));
        } elseif (!preg_match(
            '/^[A-Za-z0-9_-]{1,64}$/D',
            $event
        )) {
            throw new RuntimeException('Invalid Event ID');
        }

        $db = FreePBX::Database();

        if ($db->query('SELECT DATABASE()')->fetchColumn()
            !== 'asterisk') {
            throw new RuntimeException('Unexpected database');
        }

        $db->exec('SET SESSION innodb_lock_wait_timeout = 3');
        $db->beginTransaction();

        $stmt = $db->prepare(
            'SELECT queue_id
             FROM dialup_managed_queues
             WHERE queue_id = ?
               AND is_managed = 1
             FOR UPDATE'
        );

        $stmt->execute([$targetQueue]);

        if (!$stmt->fetchColumn()) {
            throw new RuntimeException(
                'Queue is not managed by Dial Up'
            );
        }

        if (!dialupAclV01CanAccessQueue(
            $db,
            $admin,
            $targetQueue,
            'manage_jobs'
        )) {
            throw new RuntimeException(
                'No permission to manage this queue'
            );
        }

        if ($allowDuplicate) {
            $stmt = $db->prepare(
                'SELECT enabled
                 FROM dialup_group_settings
                 WHERE group_id = ?
                 FOR UPDATE'
            );

            $stmt->execute([$targetQueue]);
            $callsEnabled = $stmt->fetchColumn();

            if ($callsEnabled === false ||
                (int)$callsEnabled !== 0) {
                throw new RuntimeException(
                    'Disable queue dialing before using test mode'
                );
            }
        } else {
            $stmt = $db->prepare(
                'SELECT id
                 FROM dialup_jobs
                 WHERE group_id = ?
                   AND list_date = CURDATE()
                   AND phone IN (?, ?)
                 LIMIT 1'
            );

            $stmt->execute([
                $targetQueue,
                $phone,
                $localPhone
            ]);

            if ($stmt->fetchColumn()) {
                throw new RuntimeException(
                    'Phone already has a job in this queue today'
                );
            }
        }

        $dateKey = $db->query(
            "SELECT DATE_FORMAT(CURDATE(), '%Y%m%d')"
        )->fetchColumn();

        $source = 'manual:' . $targetQueue .
            ':' . $dateKey . ':' . $phone;

        if ($allowDuplicate) {
            $source .= ':test:' . bin2hex(random_bytes(12));
        }

        $stmt = $db->prepare(
            "INSERT INTO dialup_jobs
                (source_file, group_id, event_id, phone,
                 list_date, status, attempts_today,
                 attempts_total, created_at, updated_at)
             VALUES
                (?, ?, ?, ?, CURDATE(), 'pending',
                 0, 0, NOW(), NOW())"
        );

        $stmt->execute([
            $source,
            $targetQueue,
            $event,
            $phone
        ]);

        $newId = (int)$db->lastInsertId();

        $stmt = $db->prepare(
            'INSERT INTO dialup_job_action_log
                (job_id, queue_id, admin_username,
                 action, old_status, new_status)
             VALUES (?, ?, ?, ?, ?, ?)'
        );

        $stmt->execute([
            $newId,
            $targetQueue,
            (string)$admin->username,
            $allowDuplicate ? 'create_test' : 'create',
            'none',
            'pending'
        ]);

        $db->commit();

        $_SESSION['dialup_job_notice'] = [
            'type' => 'success',
            'message' => 'Manual Job #' . $newId .
                ' added to Queue ' . $targetQueue .
                '. Scheduler may start dialing immediately.'
        ];

    } catch (Throwable $e) {
        if ($db instanceof PDO && $db->inTransaction()) {
            $db->rollBack();
        }

        error_log(
            'Dial Up Manual Job Create: ' . $e->getMessage()
        );

        $_SESSION['dialup_job_notice'] = [
            'type' => 'danger',
            'message' => $e instanceof PDOException
                ? 'Database error while adding number'
                : ($e instanceof RuntimeException
                    ? $e->getMessage()
                    : 'Unable to add manual job')
        ];
    }

    $redirect = 'config.php?display=dialup&tab=monitoring';

    if ($targetQueue > 0) {
        $redirect .= '&queue_id=' . $targetQueue .
            '&jobs_queue=' . $targetQueue;
    }

    header(
        'Location: ' . $redirect . '#dialup-imported-jobs',
        true,
        303
    );
    exit;
}
// END DIALUP_MANUAL_JOB_CREATE_V01
// DIALUP_JOB_MANAGEMENT_V01
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && isset($_POST['dialup_job_action'])) {

    if (!$hasDialupJobManagementAccess) {
        http_response_code(403);
        die('Job management access denied');
    }

    $csrf = $_POST['csrf_token'] ?? null;

    if (!is_string($csrf) ||
        !hash_equals($_SESSION['dialup_csrf_token'], $csrf)) {
        http_response_code(403);
        die('Invalid CSRF token');
    }

    $action = $_POST['dialup_job_action'];
    $rawId = $_POST['job_id'] ?? null;

    if (!is_string($action) ||
        !in_array($action, ['cancel', 'reactivate'], true) ||
        !is_string($rawId) ||
        !ctype_digit($rawId) ||
        (int)$rawId <= 0) {
        http_response_code(400);
        die('Invalid Job action');
    }

    $jobId = (int)$rawId;
    $db = null;

    try {
        $db = FreePBX::Database();

        if ($db->query('SELECT DATABASE()')->fetchColumn()
            !== 'asterisk') {
            throw new RuntimeException('Unexpected database');
        }

        $db->exec("SET SESSION innodb_lock_wait_timeout = 3");
        $db->beginTransaction();

        $stmt = $db->prepare("
            SELECT id, group_id, status, list_date,
                   attempts_today, attempts_total, next_attempt_at
            FROM dialup_jobs
            WHERE id = ?
            FOR UPDATE
        ");
        $stmt->execute([$jobId]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$job) {
            throw new RuntimeException('Job not found');
        }

        $oldStatus = (string)$job['status'];
        $queue = (int)$job['group_id'];

        // DIALUP_JOB_POST_QUEUE_ACL_V01
        // Authorize the queue from the locked database Job,
        // not from a user-supplied POST field.
        if (!dialupAclV01CanAccessQueue(
            $db,
            $admin,
            $queue,
            'manage_jobs'
        )) {
            throw new RuntimeException(
                'Job management access denied for this queue'
            );
        }

        $expected = $action === 'cancel'
            ? 'pending'
            : 'cancelled';

        $newStatus = $action === 'cancel'
            ? 'cancelled'
            : 'pending';

        if ($oldStatus !== $expected) {
            throw new RuntimeException(
                'Job status changed or action is not allowed'
            );
        }

        // Never modify a Job that still has an active Call.
        $stmt = $db->prepare("
            SELECT id
            FROM dialup_calls
            WHERE job_id = ?
              AND status IN (
                  'reserved', 'originating', 'ringing',
                  'client_answered', 'agent_connected'
              )
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([$jobId]);

        if ($stmt->fetchColumn() !== false) {
            throw new RuntimeException('Job has an active Call');
        }

        $stmt = $db->prepare("
            SELECT extension
            FROM dialup_operator_state
            WHERE job_id = ?
            FOR UPDATE
        ");
        $stmt->execute([$jobId]);

        if ($stmt->fetchColumn() !== false) {
            throw new RuntimeException(
                'Job still has an operator reservation'
            );
        }

        if ($action === 'reactivate') {
            // Historical jobs must not be silently rescheduled.
            $today = $db->query(
                "SELECT CURDATE()"
            )->fetchColumn();

            if ($job['list_date'] !== $today) {
                throw new RuntimeException(
                    'Only jobs dated today can be reactivated'
                );
            }

            $stmt = $db->prepare("
                SELECT gs.enabled,
                       gs.max_attempts_per_day,
                       mq.is_managed
                FROM dialup_group_settings gs
                JOIN dialup_managed_queues mq
                    ON mq.queue_id = gs.group_id
                WHERE gs.group_id = ?
                FOR UPDATE
            ");
            $stmt->execute([$queue]);
            $settings = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$settings ||
                (int)$settings['enabled'] !== 1 ||
                (int)$settings['is_managed'] !== 1) {
                throw new RuntimeException(
                    'Queue is not enabled for Dial Up'
                );
            }

            if ((int)$job['attempts_today'] >=
                (int)$settings['max_attempts_per_day']) {
                throw new RuntimeException(
                    'Daily attempt limit reached'
                );
            }
        }

        $stmt = $db->prepare("
            UPDATE dialup_jobs
            SET status = ?, updated_at = NOW()
            WHERE id = ? AND status = ?
        ");

        $stmt->execute([
            $newStatus,
            $jobId,
            $expected
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Concurrent Job modification');
        }

        // Audit and Job modification commit together.
        $stmt = $db->prepare("
            INSERT INTO dialup_job_action_log
                (job_id, queue_id, admin_username,
                 action, old_status, new_status)
            VALUES (?, ?, ?, ?, ?, ?)
        ");

        $stmt->execute([
            $jobId,
            $queue,
            (string)$admin->username,
            $action,
            $oldStatus,
            $newStatus
        ]);

        $db->commit();

        $_SESSION['dialup_job_notice'] = [
            'type' => 'success',
            'message' => 'Job #' . $jobId .
                ' successfully ' .
                ($action === 'cancel' ? 'cancelled' : 'reactivated')
        ];

    } catch (Throwable $e) {
        if ($db instanceof PDO && $db->inTransaction()) {
            $db->rollBack();
        }

        error_log(
            'Dial Up Job Management: ' . $e->getMessage()
        );

        $_SESSION['dialup_job_notice'] = [
            'type' => 'danger',
            'message' => 'Job #' . $jobId .
                ': ' . $e->getMessage()
        ];
    }

    $returnSelectedQueue = $_POST['return_selected_queue'] ?? '';
    $returnSelectedQueue =
        is_string($returnSelectedQueue) &&
        preg_match('/^[0-9]{2,10}$/D', $returnSelectedQueue)
        ? $returnSelectedQueue : '';

    $returnQueue = $_POST['return_queue'] ?? '';
    $returnStatus = $_POST['return_status'] ?? '';
    $returnQuery = $_POST['return_q'] ?? '';

    $returnQueue = is_string($returnQueue)
        && ctype_digit($returnQueue) ? $returnQueue : '';

    $returnStatus = is_string($returnStatus)
        && in_array($returnStatus, [
            'pending', 'reserved', 'calling',
            'completed', 'failed', 'cancelled'
        ], true) ? $returnStatus : '';

    $returnQuery = is_string($returnQuery)
        && preg_match('/^[0-9]{0,32}$/D', $returnQuery)
        ? $returnQuery : '';

    $redirect = 'config.php?display=dialup&tab=monitoring'
        . ($returnSelectedQueue !== ''
            ? '&queue_id=' . rawurlencode($returnSelectedQueue)
            : '')
        . '&jobs_queue=' . rawurlencode($returnQueue)
        . '&jobs_status=' . rawurlencode($returnStatus)
        . '&jobs_q=' . rawurlencode($returnQuery);

    header('Location: ' . $redirect, true, 303);
    exit;
}
// DIALUP_PARALLEL_TOGGLE_POST_V01
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && array_key_exists('dialup_parallel_toggle', $_POST)) {

    if (!$hasDialupControlAccess) {
        http_response_code(403);
        die('Administrator access required');
    }

    $csrf = $_POST['csrf_token'] ?? null;

    if (!is_string($csrf) ||
        !isset($_SESSION['dialup_csrf_token']) ||
        !hash_equals($_SESSION['dialup_csrf_token'], $csrf)) {
        http_response_code(403);
        die('Invalid CSRF token');
    }

    $action = $_POST['dialup_parallel_toggle'];

    if (!is_string($action) ||
        !in_array($action, ['enable', 'disable'], true)) {
        http_response_code(400);
        die('Invalid Parallel Dispatch action');
    }

    $desiredMode = $action === 'enable' ? 1 : 0;
    $db = null;

    try {
        $db = FreePBX::Database();
        $db->exec('SET SESSION innodb_lock_wait_timeout = 3');
        $db->beginTransaction();

        // Same mutex used by production call reservations.
        $config = $db->query("
            SELECT parallel_enabled, max_workers, max_active_calls
            FROM dialup_dispatch_settings
            WHERE id = 1
            FOR UPDATE
        ")->fetch(PDO::FETCH_ASSOC);

        if (!$config) {
            throw new RuntimeException('Dispatch configuration missing');
        }

        $currentMode = (int)$config['parallel_enabled'];

        if ($currentMode !== $desiredMode) {
            $workers = (int)$config['max_workers'];
            $globalLimit = (int)$config['max_active_calls'];

            if ($workers < 1 || $workers > 8 ||
                $globalLimit < 1 || $globalLimit > 100) {
                throw new RuntimeException('Invalid global dispatch limits');
            }

            $state = $db->query("
                SELECT
                    (SELECT COUNT(*)
                     FROM dialup_calls
                     WHERE status NOT IN ('ended', 'failed')
                        OR status IS NULL) AS active_calls,

                    (SELECT COUNT(*)
                     FROM dialup_operator_state) AS operator_states,

                    (SELECT COUNT(*)
                     FROM dialup_group_settings gs
                     JOIN dialup_managed_queues mq
                       ON mq.queue_id = gs.group_id
                     WHERE mq.is_managed = 1
                       AND gs.enabled = 1) AS enabled_queues,

                    (SELECT COUNT(*)
                     FROM dialup_managed_queues
                     WHERE is_managed = 1) AS managed_queues,

                    (SELECT COUNT(*)
                     FROM dialup_managed_queues mq
                     LEFT JOIN dialup_queue_dispatch_settings qds
                       ON qds.queue_id = mq.queue_id
                     WHERE mq.is_managed = 1
                       AND (
                           qds.queue_id IS NULL
                           OR qds.max_active_calls NOT BETWEEN 1 AND 100
                           OR qds.priority > 100
                       )) AS invalid_queues
            ")->fetch(PDO::FETCH_ASSOC);

            if ((int)$state['active_calls'] !== 0 ||
                (int)$state['operator_states'] !== 0) {
                throw new RuntimeException(
                    'Wait until all calls and operator reservations finish'
                );
            }

            // Prevent a mode change while campaigns can dispatch calls.
            if ((int)$state['enabled_queues'] !== 0) {
                throw new RuntimeException(
                    'Disable all managed queues before changing mode'
                );
            }

            if ((int)$state['managed_queues'] === 0 ||
                (int)$state['invalid_queues'] !== 0) {
                throw new RuntimeException(
                    'Managed queue dispatch settings are incomplete'
                );
            }

            $stmt = $db->prepare("
                UPDATE dialup_dispatch_settings
                SET parallel_enabled = ?, updated_at = NOW()
                WHERE id = 1
            ");
            $stmt->execute([$desiredMode]);

            $details = json_encode([
                'action' => 'parallel_mode_change',
                'old_mode' => $currentMode,
                'new_mode' => $desiredMode,
                'max_workers' => $workers,
                'global_limit' => $globalLimit,
                'active_calls' => 0,
                'operator_states' => 0,
                'enabled_queues' => 0
            ], JSON_UNESCAPED_SLASHES);

            if ($details === false) {
                throw new RuntimeException('Cannot encode audit');
            }

            $stmt = $db->prepare("
                INSERT INTO dialup_dispatch_settings_audit
                    (admin_username, details)
                VALUES (?, ?)
            ");

            $stmt->execute([
                (string)$admin->username,
                $details
            ]);
        }

        $db->commit();

        $_SESSION['dialup_dispatch_notice'] = [
            'type' => 'success',
            'message' => $desiredMode === 1
                ? 'Parallel Dispatch enabled. Queue activation is separate.'
                : 'Parallel Dispatch disabled. Legacy routing selected.'
        ];

    } catch (Throwable $e) {
        if ($db instanceof PDO && $db->inTransaction()) {
            $db->rollBack();
        }

        error_log('Dial Up Parallel toggle: ' . $e->getMessage());

        $_SESSION['dialup_dispatch_notice'] = [
            'type' => 'danger',
            'message' => 'Mode change blocked: ' . $e->getMessage()
        ];
    }

    $redirect = 'config.php?display=dialup'
        . '&tab=' . rawurlencode($activeTab);

    if ($queueId !== null) {
        $redirect .= '&queue_id=' . rawurlencode($queueId);
    }

    header('Location: ' . $redirect, true, 303);
    exit;
}
// DIALUP_DISPATCH_SETTINGS_POST_V01
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && isset($_POST['dialup_dispatch_action'])) {

    if (!$hasDialupControlAccess) {
        http_response_code(403);
        die('Dispatch settings access denied');
    }

    $csrf = $_POST['csrf_token'] ?? null;

    if (!is_string($csrf) ||
        !hash_equals($_SESSION['dialup_csrf_token'], $csrf)) {
        http_response_code(403);
        die('Invalid CSRF token');
    }

    if ($_POST['dialup_dispatch_action'] !== 'save') {
        http_response_code(400);
        die('Invalid Dispatch action');
    }

    $db = null;

    try {
        $workers = $_POST['dispatch_workers'] ?? null;
        $globalLimit = $_POST['dispatch_global_limit'] ?? null;
        $priorities = $_POST['dispatch_priority'] ?? null;
        $queueLimits = $_POST['dispatch_queue_limit'] ?? null;

        $validInt = function ($value, $min, $max) {
            return is_string($value)
                && ctype_digit($value)
                && (int)$value >= $min
                && (int)$value <= $max;
        };

        if (!$validInt($workers, 1, 8) ||
            !$validInt($globalLimit, 1, 100) ||
            !is_array($priorities) ||
            !is_array($queueLimits)) {
            throw new RuntimeException('Invalid global Dispatch settings');
        }

        $db = FreePBX::Database();

        if ($db->query('SELECT DATABASE()')->fetchColumn()
            !== 'asterisk') {
            throw new RuntimeException('Unexpected database');
        }

        $db->exec("SET SESSION innodb_lock_wait_timeout = 3");
        $db->beginTransaction();

        // Same global lock used by reservation admission.
        $current = $db->query("
            SELECT parallel_enabled
            FROM dialup_dispatch_settings
            WHERE id = 1
            FOR UPDATE
        ")->fetch(PDO::FETCH_ASSOC);

        if (!$current) {
            throw new RuntimeException('Dispatch configuration missing');
        }

        $queueRows = $db->query("
            SELECT queue_id
            FROM dialup_managed_queues
            WHERE is_managed = 1
            ORDER BY queue_id
            FOR UPDATE
        ")->fetchAll(PDO::FETCH_COLUMN);

        $ids = array_map('intval', $queueRows);
        $expectedKeys = array_map('strval', $ids);

        $receivedPriority = array_map('strval', array_keys($priorities));
        $receivedLimits = array_map('strval', array_keys($queueLimits));

        sort($expectedKeys);
        sort($receivedPriority);
        sort($receivedLimits);

        if ($expectedKeys !== $receivedPriority ||
            $expectedKeys !== $receivedLimits) {
            throw new RuntimeException(
                'Queue list changed; refresh the page'
            );
        }

        foreach ($ids as $queueId) {
            if (!$validInt((string)$priorities[$queueId], 0, 100) ||
                !$validInt((string)$queueLimits[$queueId], 1, 100)) {
                throw new RuntimeException(
                    'Invalid settings for Queue ' . $queueId
                );
            }
        }

        $stmt = $db->prepare("
            UPDATE dialup_dispatch_settings
            SET max_workers = ?,
                max_active_calls = ?,
                updated_at = NOW()
            WHERE id = 1
        ");
        $stmt->execute([
            (int)$workers,
            (int)$globalLimit
        ]);

        $stmt = $db->prepare("
            INSERT INTO dialup_queue_dispatch_settings
                (queue_id, priority, max_active_calls, updated_at)
            VALUES (?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE
                priority = VALUES(priority),
                max_active_calls = VALUES(max_active_calls),
                updated_at = NOW()
        ");

        $auditQueues = [];

        foreach ($ids as $queueId) {
            $priority = (int)$priorities[$queueId];
            $limit = (int)$queueLimits[$queueId];

            $stmt->execute([$queueId, $priority, $limit]);

            $auditQueues[] = [
                'queue' => $queueId,
                'priority' => $priority,
                'limit' => $limit
            ];
        }

        $details = json_encode([
            'workers' => (int)$workers,
            'global_limit' => (int)$globalLimit,
            'parallel_enabled' => (int)$current['parallel_enabled'],
            'queues' => $auditQueues
        ], JSON_UNESCAPED_SLASHES);

        if ($details === false) {
            throw new RuntimeException('Cannot encode Dispatch audit');
        }

        $stmt = $db->prepare("
            INSERT INTO dialup_dispatch_settings_audit
                (admin_username, details)
            VALUES (?, ?)
        ");

        $stmt->execute([
            (string)$admin->username,
            $details
        ]);

        $db->commit();

        $_SESSION['dialup_dispatch_notice'] = [
            'type' => 'success',
            'message' => 'Dispatch settings saved successfully'
        ];

    } catch (Throwable $e) {
        if ($db instanceof PDO && $db->inTransaction()) {
            $db->rollBack();
        }

        error_log('Dial Up Dispatch settings: ' . $e->getMessage());

        $_SESSION['dialup_dispatch_notice'] = [
            'type' => 'danger',
            'message' => 'Unable to save Dispatch settings. '
                . $e->getMessage()
        ];
    }

    $redirect = 'config.php?display=dialup'
        . '&tab=' . rawurlencode($activeTab);

    if ($queueId !== null) {
        $redirect .= '&queue_id=' . rawurlencode($queueId);
    }

    header('Location: ' . $redirect, true, 303);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && array_key_exists('dialup_engine_action', $_POST)) {

    if (!$hasDialupControlAccess) {
        http_response_code(403);
        die('Engine control access denied');
    }

    $token = $_POST['csrf_token'] ?? null;

    if (!is_string($token)
        || !hash_equals($_SESSION['dialup_csrf_token'], $token)) {
        http_response_code(403);
        die('Invalid CSRF token');
    }

    $action = $_POST['dialup_engine_action'];

    if (!is_string($action)
        || !in_array($action, ['start', 'stop', 'restart'], true)) {
        http_response_code(400);
        die('Invalid engine action');
    }

    $output = [];
    $exitCode = 127;

    // DIALUP_ENGINE_AUDIT_V01
    $auditId = null;
    $auditDb = null;

    try {
        $auditDb = FreePBX::Database();

        $auditInsert = $auditDb->prepare("
            INSERT INTO asterisk.dialup_engine_action_log
                (admin_username, action, status)
            VALUES (?, ?, 'pending')
        ");

        $auditInsert->execute([
            (string)$admin->username,
            $action
        ]);

        $auditId = (int)$auditDb->lastInsertId();
    } catch (Throwable $auditError) {
        error_log(
            'Dial Up Engine audit insert failed: '
            . $auditError->getMessage()
        );
    }

    if (function_exists('exec')) {
        set_time_limit(90);

        exec(
            '/usr/bin/sudo -n /usr/local/sbin/dialup-service-control '
            . escapeshellarg($action) . ' 2>&1',
            $output,
            $exitCode
        );
    }

    error_log(
        'Dial Up Engine control: user=' . (string)$admin->username
        . ' action=' . $action
        . ' exit=' . $exitCode
    );

    if ($auditId !== null && $auditDb !== null) {
        try {
            $resultText = implode(' | ', $output);

            $auditStatus = $exitCode === 0 ? 'success' : 'failed';

            if ($exitCode === 0 &&
                $action === 'stop' &&
                strpos($resultText, 'STOP_PENDING') !== false) {
                $auditStatus = 'pending';
            }

            $auditDetails = substr(
                'exit=' . $exitCode . '; ' . $resultText,
                0,
                255
            );

            $auditUpdate = $auditDb->prepare("
                UPDATE asterisk.dialup_engine_action_log
                SET
                    status = ?,
                    finished_at = IF(? = 'pending', NULL, NOW()),
                    details = ?
                WHERE id = ?
            ");

            $auditUpdate->execute([
                $auditStatus,
                $auditStatus,
                $auditDetails,
                $auditId
            ]);
        } catch (Throwable $auditError) {
            error_log(
                'Dial Up Engine audit update failed: '
                . $auditError->getMessage()
            );
        }
    }
    if ($exitCode === 0) {
        $messages = [
            'start' => 'Automatic dialing started.',
            'stop' => 'Automatic dialing stopped.',
            'restart' => 'Automatic dialing restarted.'
        ];

        $message = $messages[$action];
        $type = 'success';

        if ($action === 'stop'
            && strpos(implode("\n", $output), 'STOP_PENDING') !== false) {
            $message = 'Stop requested. Scheduler is finishing its current iteration.';
            $type = 'warning';
        }
    } else {
        $message = 'Engine operation failed. Check server logs.';
        $type = 'danger';
    }

    $_SESSION['dialup_engine_notice'] = [
        'type' => $type,
        'message' => $message
    ];

    $redirect = 'config.php?display=dialup';

    if ($queueId !== null) {
        $redirect .= '&queue_id=' . rawurlencode((string)$queueId);
    }

    $redirect .= '&tab=' . rawurlencode((string)$activeTab);

    header('Location: ' . $redirect, true, 303);
    exit;
}

// // POST operations affect only Dial Up settings, not queue membership or SIP.
// if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
// POST operations affect only Dial Up settings, not queue membership or SIP.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && array_key_exists('dialup_action', $_POST)) {

    // DIALUP_ADMIN_ACTIONS_SERVER_GUARD_V01
    // Queue, group and operator settings require admin access.
    // Job actions and ACL administration are handled earlier.
    if (!$hasDialupControlAccess) {
        http_response_code(403);
        die('Dial Up settings administration access denied');
    }

    $dialupAction = $_POST['dialup_action'] ?? null;

    // Adding a queue must remain possible when no queues are managed.
    // Other actions require a valid selected managed queue.
    if ($queueSelectionError !== null
        && !($dialupAction === 'add_queue'
            && $managedQueuesLoaded
            && empty($managedQueues)
            && $queueId === null
            && !isset($_GET['queue_id']))) {
        http_response_code(503);
        die('Dial Up queue selection unavailable. Changes are blocked.');
    }

    if (!is_string($dialupAction)
        || !in_array($dialupAction, ['set_operator', 'set_group_settings', 'add_queue', 'remove_queue'], true)) {
        http_response_code(400);
        die('Invalid action');
    }

    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !hash_equals($_SESSION['dialup_csrf_token'], $token)) {
        http_response_code(403);
        die('Invalid CSRF token');
    }


if ($dialupAction === 'add_queue') {
    $newQueueId = $_POST['queue_id'] ?? null;

    if (!is_string($newQueueId)
        || !preg_match('/^[0-9]{2,10}$/D', $newQueueId)) {
        http_response_code(400);
        die('Invalid queue ID');
    }

    $pdo = null;

    try {
        $pdo = FreePBX::Database();
        $pdo->beginTransaction();

        // Verify that the queue exists in FreePBX.
        $stmt = $pdo->prepare("
            SELECT extension
            FROM queues_config
            WHERE extension = ?
        ");
        $stmt->execute([$newQueueId]);

        if ($stmt->fetchColumn() === false) {
            throw new RuntimeException('Queue not found in FreePBX');
        }

        // Check whether this queue is already managed.
        $stmt = $pdo->prepare("
            SELECT is_managed
            FROM dialup_managed_queues
            WHERE queue_id = ?
            FOR UPDATE
        ");

        $stmt->execute([(int)$newQueueId]);
        $existingManaged = $stmt->fetchColumn();

        if ($existingManaged !== false
            && (int)$existingManaged === 1) {
            throw new RuntimeException(
                'Queue already managed by Dial Up'
            );
        }

        // Register or reactivate the queue.
        // The primary key prevents duplicate registrations.
        if ($existingManaged === false) {
            $stmt = $pdo->prepare("
                INSERT INTO dialup_managed_queues
                    (queue_id, is_managed, added_at, updated_at)
                VALUES (?, 1, NOW(), NOW())
            ");
            $stmt->execute([(int)$newQueueId]);
        } else {
            $stmt = $pdo->prepare("
                UPDATE dialup_managed_queues
                SET is_managed = 1,
                    updated_at = NOW()
                WHERE queue_id = ?
                  AND is_managed = 0
            ");
            $stmt->execute([(int)$newQueueId]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException(
                    'Queue was already reactivated by another request'
                );
            }
        }

        // Create default settings only if they do not exist.
        $stmt = $pdo->prepare("
            INSERT INTO dialup_group_settings
                (group_id, enabled, max_attempts_per_day,
                 retry_at_end, wrapup_seconds, updated_at)
            VALUES (?, 0, 2, 1, 30, NOW())
            ON DUPLICATE KEY UPDATE
                enabled = 0
        ");
        $stmt->execute([(int)$newQueueId]);

        // Audit the queue registration in the same transaction.
        $stmt = $pdo->prepare("
            INSERT INTO dialup_managed_queue_audit
                (queue_id, action, changed_by, changed_at)
            VALUES (?, 'add', ?, NOW())
        ");

        $stmt->execute([
            (int)$newQueueId,
            (string)$admin->username
        ]);

        $pdo->commit();

        $_SESSION['dialup_flash'] = [
            'type' => 'success',
            'text' => 'Queue ' . $newQueueId . ' added to Dial Up.'
        ];

        header(
            'Location: config.php?display=dialup&queue_id='
                . rawurlencode($newQueueId)
                . '&tab=settings',
            true,
            303
        );
        exit;

    } catch (Throwable $e) {
        if ($pdo && $pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('Dial Up add queue error: ' . $e->getMessage());
        $dialupMessage = 'Unable to add queue.';
        $dialupMessageType = 'danger';
    }
}

if ($dialupAction === 'remove_queue') {
    $removeQueueId = $_POST['queue_id'] ?? null;

    if (!is_string($removeQueueId)
        || !preg_match('/^[0-9]{2,10}$/D', $removeQueueId)
        || $removeQueueId !== $queueId) {
        http_response_code(400);
        die('Invalid queue ID');
    }

    $pdo = null;

    try {
        $pdo = FreePBX::Database();
        $pdo->beginTransaction();

        // Lock only the selected managed queue.
        $stmt = $pdo->prepare("
            SELECT queue_id
            FROM dialup_managed_queues
            WHERE queue_id = ?
              AND is_managed = 1
            FOR UPDATE
        ");
        $stmt->execute([(int)$removeQueueId]);

        if ($stmt->fetchColumn() === false) {
            throw new RuntimeException(
                'Queue is not managed by Dial Up'
            );
        }

        // Lock settings and require Dial Up OFF.
        $stmt = $pdo->prepare("
            SELECT enabled
            FROM dialup_group_settings
            WHERE group_id = ?
            FOR UPDATE
        ");
        $stmt->execute([(int)$removeQueueId]);

        $enabled = $stmt->fetchColumn();

        if ($enabled === false) {
            throw new RuntimeException(
                'Queue settings not found'
            );
        }

        if ((int)$enabled !== 0) {
            throw new RuntimeException(
                'Disable Dial Up before removing this queue'
            );
        }

        // Lock existing active jobs to prevent concurrent changes.
        $stmt = $pdo->prepare("
            SELECT id
            FROM dialup_jobs
            WHERE group_id = ?
              AND status IN ('reserved', 'calling')
            FOR UPDATE
        ");
        $stmt->execute([(int)$removeQueueId]);

        if ($stmt->fetchColumn() !== false) {
            throw new RuntimeException(
                'Queue has reserved or calling jobs'
            );
        }

        // Unmanage the queue without deleting its data.
        $stmt = $pdo->prepare("
            UPDATE dialup_managed_queues
            SET is_managed = 0,
                updated_at = NOW()
            WHERE queue_id = ?
              AND is_managed = 1
        ");
        $stmt->execute([(int)$removeQueueId]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                'Unable to unmanage queue'
            );
        }

        // Audit removal in the same transaction.
        $stmt = $pdo->prepare("
            INSERT INTO dialup_managed_queue_audit
                (queue_id, action, changed_by, changed_at)
            VALUES (?, 'remove', ?, NOW())
        ");
        $stmt->execute([
            (int)$removeQueueId,
            (string)$admin->username
        ]);

        $pdo->commit();

        $_SESSION['dialup_flash'] = [
            'type' => 'success',
            'text' => 'Queue ' . $removeQueueId
                . ' removed from Dial Up management.'
        ];

        header(
            'Location: config.php?display=dialup&tab=monitoring',
            true,
            303
        );
        exit;

    } catch (Throwable $e) {
        if ($pdo && $pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log(
            'Dial Up remove queue error: ' . $e->getMessage()
        );

        $dialupMessage = 'Unable to remove queue. '
            . 'Check that Dial Up is OFF and no jobs are active.';
        $dialupMessageType = 'danger';
    }
}

// Multi-Queue: global switch_queue handler removed.

    if ($dialupAction === 'set_group_settings') {
        $postedQueue = $_POST['queue_id'] ?? null;
        $postedEnabled = $_POST['enabled'] ?? null;
        $postedAttempts = $_POST['max_attempts_per_day'] ?? null;
        $postedRetry = $_POST['retry_at_end'] ?? null;
        $postedWrapup = $_POST['wrapup_seconds'] ?? null;
        $postedStartDay = $_POST['start_day'] ?? null;
        $postedEndDay = $_POST['end_day'] ?? null;
        $postedStartTime = $_POST['start_time'] ?? null;
        $postedEndTime = $_POST['end_time'] ?? null;

        if ($postedQueue !== $queueId
            || !is_string($postedEnabled)
            || !in_array($postedEnabled, ['0', '1'], true)
            || !is_string($postedAttempts)
            || !preg_match('/^[1-9][0-9]?$/D', $postedAttempts)
            || !is_string($postedRetry)
            || !in_array($postedRetry, ['0', '1'], true)
            || !is_string($postedWrapup)
            || !preg_match('/^[0-9]{1,3}$/D', $postedWrapup)
            || (int)$postedWrapup > 600
            || !is_string($postedStartDay)
            || !in_array($postedStartDay, ['1','2','3','4','5','6','7'], true)
            || !is_string($postedEndDay)
            || !in_array($postedEndDay, ['1','2','3','4','5','6','7'], true)
            || !is_string($postedStartTime)
            || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $postedStartTime)
            || !is_string($postedEndTime)
            || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $postedEndTime)
            || $postedStartTime >= $postedEndTime) {
            http_response_code(400);
            die('Invalid group settings');
        }

        $pdo = null;

        try {
            $pdo = FreePBX::Database();
            $pdo->beginTransaction();

            // Do not enable Dial Up for a queue missing in FreePBX.
            // Disabling remains allowed so an orphaned queue can be removed.
            if ($postedEnabled === '1') {
                $stmt = $pdo->prepare("
                    SELECT extension
                    FROM queues_config
                    WHERE extension = ?
                ");
                $stmt->execute([$postedQueue]);

                if ($stmt->fetchColumn() === false) {
                    throw new RuntimeException(
                        'Cannot enable Dial Up: queue is missing in FreePBX'
                    );
                }
            }

            // Lock the managed queue before updating its settings.
$stmt = $pdo->prepare("
    SELECT queue_id
    FROM dialup_managed_queues
    WHERE queue_id = ?
      AND is_managed = 1
    FOR UPDATE
");

$stmt->execute([(int)$postedQueue]);

if ($stmt->fetchColumn() === false) {
    throw new RuntimeException(
        'Queue is no longer managed by Dial Up'
    );
}

$stmt = $pdo->prepare("
SELECT group_id
    FROM dialup_group_settings
    WHERE group_id = ?
    FOR UPDATE
");

$stmt->execute([(int)$queueId]);

if ($stmt->fetchColumn() === false) {
    throw new RuntimeException('Dial Up group not found');
}

            // $stmt = $pdo->prepare("
            //     UPDATE dialup_group_settings
            //     SET enabled = ?,
            //         max_attempts_per_day = ?,
            //         retry_at_end = ?,
            //         wrapup_seconds = ?,
            //         updated_at = NOW()
            //     WHERE group_id = ?
            // ");

            // $stmt->execute([
            //     (int)$postedEnabled,
            //     (int)$postedAttempts,
            //     (int)$postedRetry,
            //     (int)$postedWrapup,
            //     (int)$queueId
            // ]);
            $stmt = $pdo->prepare("
            UPDATE dialup_group_settings
            SET enabled = ?,
                max_attempts_per_day = ?,
                retry_at_end = ?,
                wrapup_seconds = ?,
                start_day = ?,
                end_day = ?,
                start_time = ?,
                end_time = ?,
                updated_at = NOW()
            WHERE group_id = ?
        ");

        $stmt->execute([
            (int)$postedEnabled,
            (int)$postedAttempts,
            (int)$postedRetry,
            (int)$postedWrapup,
            (int)$postedStartDay,
            (int)$postedEndDay,
            $postedStartTime . ':00',
            $postedEndTime . ':00',
            (int)$queueId
        ]);

            // if ($stmt->rowCount() !== 1) {
            //     throw new RuntimeException(
            //         'Group settings update failed or group not found'
            //     );
            // }

            $pdo->commit();

            $_SESSION['dialup_flash'] = [
                'type' => 'success',
                'text' => 'Group ' . $queueId . ' settings saved successfully.'
            ];

            header(
                'Location: config.php?display=dialup&queue_id=' . rawurlencode($queueId) . '&tab=settings',
                true,
                303
            );
            exit;

        } catch (Throwable $e) {
            if ($pdo && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log(
                'Dial Up group settings update error: ' . $e->getMessage()
            );

            $dialupMessage = 'Unable to save group settings.';
            $dialupMessageType = 'danger';
        }
    }

    if ($dialupAction === 'set_operator') {
    $postedQueue = $_POST['queue_id'] ?? null;
    $postedExtension = $_POST['extension'] ?? null;
    $postedEnabled = $_POST['enabled'] ?? null;
    if ($postedQueue !== $queueId
        || !is_string($postedExtension)
        || !preg_match('/^[0-9]{2,10}$/D', $postedExtension)
        || !is_string($postedEnabled)
        || !in_array($postedEnabled, ['0', '1'], true)) {
        http_response_code(400);
        die('Invalid operator settings');
    }

    $pdo = null;
    try {
        $queueDetailsPost = FreePBX::Queues()->getQueuesDetails($queueId);
        $membersPost = $queueDetailsPost[$queueId]['members'] ?? [];
        if (!is_array($membersPost) || !array_key_exists($postedExtension, $membersPost)) {
    throw new RuntimeException(
        'Operator is not in queue ' . $queueId
    );
}

        $pdo = FreePBX::Database();
        $pdo->beginTransaction();

        // Lock the managed queue before changing operator settings.
        $stmt = $pdo->prepare("
            SELECT queue_id
            FROM dialup_managed_queues
            WHERE queue_id = ?
              AND is_managed = 1
            FOR UPDATE
        ");

        $stmt->execute([(int)$postedQueue]);

        if ($stmt->fetchColumn() === false) {
            throw new RuntimeException(
                'Queue is no longer managed by Dial Up'
            );
        }

        $stmt = $pdo->prepare('INSERT INTO dialup_operator_settings (queue_id, extension, enabled, updated_at) VALUES (?, ?, 0, NOW()) ON DUPLICATE KEY UPDATE id = id');
        $stmt->execute([$queueId, $postedExtension]);

        $stmt = $pdo->prepare('SELECT enabled FROM dialup_operator_settings WHERE queue_id = ? AND extension = ? FOR UPDATE');
        $stmt->execute([$queueId, $postedExtension]);
        $oldValue = $stmt->fetchColumn();
        if ($oldValue === false) {
            throw new RuntimeException('Operator setting not found after insert');
        }
        $oldEnabled = (int)$oldValue;
        $newEnabled = (int)$postedEnabled;

        if ($oldEnabled !== $newEnabled) {
            $stmt = $pdo->prepare('UPDATE dialup_operator_settings SET enabled = ?, updated_at = NOW() WHERE queue_id = ? AND extension = ?');
            $stmt->execute([$newEnabled, $queueId, $postedExtension]);

            $stmt = $pdo->prepare('INSERT INTO dialup_operator_audit (queue_id, extension, old_enabled, new_enabled, changed_by, changed_at) VALUES (?, ?, ?, ?, ?, NOW())');
            $stmt->execute([$queueId, $postedExtension, $oldEnabled, $newEnabled, (string)$admin->username]);
        }
        $pdo->commit();

        // One-time session message; redirect prevents browser refresh from resubmitting POST.
        $_SESSION['dialup_flash'] = [
            'type' => 'success',
            'text' => 'Operator ' . $postedExtension . ' Dial Up ' . ($newEnabled ? 'enabled' : 'disabled') . '.'
        ];
        header('Location: config.php?display=dialup&queue_id=' . rawurlencode($queueId) . '&tab=operators', true, 303);
        exit;
    } catch (Throwable $e) {
        if ($pdo && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Dial Up operator update error: ' . $e->getMessage());
        $dialupMessage = 'Unable to update operator settings. Check server logs.';
        $dialupMessageType = 'danger';
    }
}// End set_operator
}// End POST

if (isset($_SESSION['dialup_flash']) && is_array($_SESSION['dialup_flash'])) {
    $flash = $_SESSION['dialup_flash'];
    unset($_SESSION['dialup_flash']);
    $dialupMessage = (string)($flash['text'] ?? '');
    $dialupMessageType = in_array(
    ($flash['type'] ?? ''),
    ['success', 'danger', 'warning', 'info'],
    true
) ? $flash['type'] : 'info';
}

// Load settings for the selected Dial Up queue
$groupSettings = [];
$groupSettingsError = null;

if ($queueSelectionError !== null) {
    $groupSettingsError = $queueSelectionError;
} else {
    try {
        $pdo = FreePBX::Database();

        $stmt = $pdo->prepare("
            SELECT
                group_id,
                enabled,
                max_attempts_per_day,
                retry_at_end,
                wrapup_seconds,
                start_day,
                end_day,
                start_time,
                end_time,
                updated_at
            FROM dialup_group_settings
            WHERE group_id = ?
        ");

        $stmt->execute([(int)$queueId]);

        $groupSettings = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        if (empty($groupSettings)) {
            $groupSettingsError =
                'Group ' . $queueId . ' is not configured for Dial Up.';
        }

    } catch (Throwable $e) {
        error_log('Dial Up group settings error: ' . $e->getMessage());
        $groupSettingsError = 'Unable to load group settings.';
    }
}

// Available FreePBX queues
$availableQueues = [];
$availableQueuesError = null;

try {
    $pdo = FreePBX::Database();

    $stmt = $pdo->query("
        SELECT extension, descr
        FROM queues_config
        ORDER BY CAST(extension AS UNSIGNED)
    ");

    $availableQueues = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    error_log('Dial Up queues list error: ' . $e->getMessage());
    $availableQueuesError = 'Unable to load FreePBX queues.';
}

// Build the list of FreePBX queues not managed by Dial Up.
$unmanagedQueues = [];

if ($managedQueuesLoaded && $availableQueuesError === null) {
    $managedQueueIds = [];

    foreach ($managedQueues as $managedQueue) {
        $managedQueueIds[(string)$managedQueue['queue_id']] = true;
    }

    foreach ($availableQueues as $queue) {
        $candidateId = (string)$queue['extension'];

        if (!isset($managedQueueIds[$candidateId])
            && preg_match('/^[0-9]{2,10}$/D', $candidateId)) {
            $unmanagedQueues[] = $queue;
        }
    }
}

if ($queueId !== null
    && $queueSelectionError === null
    && $activeTab === 'operators') {
    try {
        $queueDetails = FreePBX::Queues()->getQueuesDetails($queueId);

if (!isset($queueDetails[$queueId])) {
    throw new RuntimeException(
        'Queue ' . $queueId . ' not found'
    );
}
        $queueInfo = $queueDetails[$queueId];
        $queueName = (string)($queueInfo['name'] ?? '');
        $operators = $queueInfo['members'] ?? [];
        if (!is_array($operators)) {
            throw new RuntimeException('Invalid queue members response');
        }
    } catch (Throwable $e) {
        error_log('Dial Up queue error: ' . $e->getMessage());
        $queueError = 'Unable to load queue operators.';
    }

    try {
        $pdo = FreePBX::Database();
        $stmt = $pdo->prepare('SELECT extension, enabled FROM dialup_operator_settings WHERE queue_id = ?');
        $stmt->execute([$queueId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $operatorSettings[(string)$row['extension']] = (int)$row['enabled'];
        }
    } catch (Throwable $e) {
        error_log('Dial Up settings error: ' . $e->getMessage());
        $settingsError = 'Unable to load Dial Up operator settings.';
    }
}

if ($activeTab === 'monitoring') {
    $monitoringQueueName = '';
    try {
        if ($queueSelectionError !== null || $queueId === null) {
            throw new RuntimeException('Selected Dial Up queue unavailable');
        }

        $pdo = FreePBX::Database();
        $stmt = $pdo->prepare("
    SELECT descr
    FROM queues_config
    WHERE extension = ?
");
$stmt->execute([$queueId]);

$monitoringQueueName = (string)($stmt->fetchColumn() ?: '');

        // Statistics for the single selected Dial Up queue.
        $stmt = $pdo->prepare("
            SELECT
                group_id,
                COUNT(*) AS total,
                SUM(status = 'pending') AS pending,
                SUM(status = 'reserved') AS reserved,
                SUM(status = 'calling') AS calling,
                SUM(status = 'completed') AS completed,
                SUM(status = 'failed') AS failed,
                SUM(status = 'cancelled') AS cancelled
            FROM dialup_jobs
            WHERE group_id = ?
              AND list_date = CURDATE()
              /* DIALUP_LEGACY_QUEUE_VIEW_FILTER_V01 */
              AND NOT EXISTS (
                  SELECT 1
                  FROM dialup_jobs_legacy_archive archived
                  WHERE archived.id = dialup_jobs.id
              )
            GROUP BY group_id
        ");
        $stmt->execute([(int)$queueId]);
        $groups = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Imported jobs for the selected queue only.
        $stmt = $pdo->prepare("
            SELECT
                id, group_id, event_id, phone, list_date,
                status, attempts_today, attempts_total
            FROM dialup_jobs
            WHERE group_id = ?
              AND list_date = CURDATE()
              AND NOT EXISTS (
                  SELECT 1
                  FROM dialup_jobs_legacy_archive archived
                  WHERE archived.id = dialup_jobs.id
              )
            ORDER BY id DESC
            LIMIT 100
        ");
        $stmt->execute([(int)$queueId]);
        $jobs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    } catch (Throwable $e) {
        error_log('Dial Up monitoring error: ' . $e->getMessage());
        $error = 'Unable to load Dial Up data. Check server logs.';
    }
}
?>
<div class="container-fluid">
    <h1>Dial Up - Microinvest</h1>

    <?php if ($dialupMessage !== ''): ?>
        <div class="alert alert-<?php echo dialup_escape($dialupMessageType); ?>">
            <?php echo dialup_escape($dialupMessage); ?>
        </div>
    <?php endif; ?>

    <ul class="nav nav-tabs" style="margin-bottom:15px;">
        <?php foreach ($managedQueues as $managedQueue): ?>
            <?php
                $managedId = (string)$managedQueue['queue_id'];
                $managedName = (string)$managedQueue['queue_name'];
            ?>
            <li class="<?php echo $managedId === $queueId ? 'active' : ''; ?>">
                <a href="config.php?display=dialup&amp;queue_id=<?php echo dialup_escape($managedId); ?>&amp;tab=monitoring">
                    <?php echo dialup_escape($managedId . ' — ' . $managedName); ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>

    <div style="margin-bottom:20px;">
        <button type="button"
                class="btn btn-success"
                onclick="document.getElementById('dialup_add_queue_form').style.display='block';">
            + Add Queue
        </button>

        <div id="dialup_add_queue_form"
             style="display:none;max-width:450px;margin-top:15px;">

            <form method="post"
                  action="config.php?display=dialup&amp;tab=settings">

                <input type="hidden"
                       name="dialup_action"
                       value="add_queue">

                <input type="hidden"
                       name="csrf_token"
                       value="<?php echo dialup_escape($_SESSION['dialup_csrf_token']); ?>">

                <?php if (!$managedQueuesLoaded): ?>

                    <div class="alert alert-danger">
                        Unable to load managed queues.
                        Adding queues is unavailable.
                    </div>

                <?php elseif ($availableQueuesError !== null): ?>

                    <div class="alert alert-danger">
                        <?php echo dialup_escape($availableQueuesError); ?>
                    </div>

                <?php elseif (empty($unmanagedQueues)): ?>

                    <div class="alert alert-info">
                        No available FreePBX queues to add.
                    </div>

                <?php else: ?>

                    <div class="form-group">
                        <label for="dialup_new_queue">FreePBX Queue</label>

                        <select class="form-control"
                                id="dialup_new_queue"
                                name="queue_id"
                                required>

                            <?php foreach ($unmanagedQueues as $queue): ?>
                                <option value="<?php echo dialup_escape($queue['extension']); ?>">
                                    <?php echo dialup_escape($queue['extension'] . ' — ' . $queue['descr']); ?>
                                </option>
                            <?php endforeach; ?>

                        </select>
                    </div>

                    <button type="submit" class="btn btn-primary">
                        Add Queue
                    </button>

                <?php endif; ?>

                <button type="button"
                        class="btn btn-default"
                        onclick="document.getElementById('dialup_add_queue_form').style.display='none';">
                    Cancel
                </button>
            </form>
        </div>
    </div>
    <?php
// DIALUP_ENGINE_CONTROL_STATUS_V01
$processRunning = function ($script) {
    foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $path) {
        $cmdline = @file_get_contents($path);
        if (!is_string($cmdline) || $cmdline === '') {
            continue;
        }
        $args = explode("\0", trim($cmdline, "\0"));
        if (
                in_array($script, $args, true) ||
                (
                    $script === '__DIALUP_LISTENER__' &&
                    in_array('--managed-queues', $args, true) &&
                    count(preg_grep(
                        '~^/opt/dialup/ami_listener_v[0-9]+_[A-Za-z0-9_]+\.php$~D',
                        $args
                    )) === 1
                )
            ) {
            return true;
        }
    }
    return false;
};

$listenerRunning = $processRunning('__DIALUP_LISTENER__');
$schedulerRunning = $processRunning('/opt/dialup/scheduler_v01.sh');

$heartbeat = json_decode(
    (string)@file_get_contents('/var/run/dialup-listener-heartbeat.json'),
    true
);

$heartbeatHealthy = $listenerRunning
    && is_array($heartbeat)
    && ($heartbeat['mode'] ?? '') === 'managed-queues'
    && isset($heartbeat['updated_at'])
    && time() - (int)$heartbeat['updated_at'] >= 0
    && time() - (int)$heartbeat['updated_at'] <= 45;
?>
<!-- DIALUP_FRONTEND_LAYOUT_V01 -->
<div id="dialup-main-layout-v01">
<section id="dialup-layout-engine">
<div class="dialup-engine-global" style="
    border:1px solid #d5dfdb;
    border-radius:6px;
    padding:14px 18px;
    margin:14px 0 20px;
    background:#fafcfb;
">
    <div style="display:flex;align-items:center;flex-wrap:wrap;gap:14px 28px;">

        <div style="display:flex;align-items:center;gap:9px;">
            <strong style="font-size:15px;">Dial Up Engine</strong>
            <span class="label label-default">GLOBAL</span>
        </div>

        <div style="display:flex;align-items:center;gap:9px;">
            <span>AMI Listener</span>
            <?php if ($heartbeatHealthy): ?>
                <span id="dialupListenerStatus" class="label label-success">Running</span>
            <?php elseif ($listenerRunning): ?>
                <span id="dialupListenerStatus" class="label label-warning">Heartbeat unavailable</span>
            <?php else: ?>
                <span id="dialupListenerStatus" class="label label-danger">Stopped</span>
            <?php endif; ?>
        </div>

        <div style="display:flex;align-items:center;gap:9px;">
            <span>Scheduler</span>
            <span id="dialupSchedulerStatus" class="label label-<?php echo $schedulerRunning ? 'success' : 'danger'; ?>">
                <?php echo $schedulerRunning ? 'Running' : 'Stopped'; ?>
            </span>
        </div>

        <!-- DIALUP_RECOVERY_MONITOR_V01 -->
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <span>Recovery</span>
            <span id="dialupRecoveryStatus" class="label label-default">Checking</span>
            <small id="dialupRecoveryCounts" style="color:#666;">
                Monitoring Only
            </small>
        </div>
        <?php if ($hasDialupControlAccess): ?>
        <form method="post"
              style="display:flex;gap:6px;flex-wrap:wrap;margin:0 0 0 auto;">

            <input type="hidden"
                   name="csrf_token"
                   value="<?php echo dialup_escape($_SESSION['dialup_csrf_token']); ?>">

            <button type="submit"
                    name="dialup_engine_action"
                    value="start"
                    class="btn btn-success btn-sm"
                    <?php echo ($schedulerRunning && $heartbeatHealthy) ? 'disabled' : ''; ?>>
                <i class="fa fa-play"></i> Start
            </button>

            <button type="submit"
                    name="dialup_engine_action"
                    value="stop"
                    class="btn btn-default btn-sm"
                    <?php echo !$schedulerRunning ? 'disabled' : ''; ?>
                    onclick="return confirm('Stop automatic dialing? Active calls will continue.');">
                <i class="fa fa-stop"></i> Stop
            </button>

            <button type="submit"
                    name="dialup_engine_action"
                    value="restart"
                    class="btn btn-default btn-sm"
                    <?php echo !$schedulerRunning ? 'disabled' : ''; ?>
                    onclick="return confirm('Restart automatic dialing?');">
                <i class="fa fa-refresh"></i> Restart
            </button>

        </form>
        <?php endif; ?>

    </div>

    <?php if (isset($_SESSION['dialup_engine_notice'])): ?>
        <?php
            $notice = $_SESSION['dialup_engine_notice'];
            unset($_SESSION['dialup_engine_notice']);
        ?>
        <div class="alert alert-<?php echo dialup_escape($notice['type'] ?? 'info'); ?>"
             style="margin-top:12px;margin-bottom:0;">
            <?php echo dialup_escape($notice['message'] ?? ''); ?>
        </div>
    <?php endif; ?>

</div>
<script>
(function () {
    'use strict';

    var listener = document.getElementById('dialupListenerStatus');
    var scheduler = document.getElementById('dialupSchedulerStatus');
    var recoveryStatus = document.getElementById('dialupRecoveryStatus');
    var recoveryCounts = document.getElementById('dialupRecoveryCounts');

    if (!listener || !scheduler) {
        return;
    }

    var busy = false;

    function updateLabel(element, state) {
        var styles = {
            running: ['label-success', 'Running'],
            stopped: ['label-danger', 'Stopped'],
            warning: ['label-warning', 'Heartbeat unavailable']
        };

        var current = styles[state];

        if (!current) {
            return;
        }

        element.className = 'label ' + current[0];
        element.textContent = current[1];
    }

    function refreshStatus() {
        if (busy || document.hidden) {
            return;
        }

        busy = true;

        fetch('config.php?display=dialup&dialup_engine_status=1', {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {'Accept': 'application/json'}
        })
        .then(function (response) {
            if (!response.ok) {
                throw new Error('Status request failed');
            }
            return response.json();
        })
        .then(function (data) {
            if (!data ||
                !['running', 'stopped', 'warning'].includes(data.listener) ||
                !['running', 'stopped'].includes(data.scheduler)) {
                throw new Error('Invalid engine status');
            }

            updateLabel(listener, data.listener);
            updateLabel(scheduler, data.scheduler);

            if (recoveryStatus && recoveryCounts && data.recovery) {
                var r = data.recovery;
                var pre = r.pre_dispatch;
                var aged = r.aged_calls;
                var issues = (pre > 0 || aged > 0);

                var cls = 'label-default';
                var label = 'Unknown';

                if (r.status === 'ok') {
                    cls = issues ? 'label-warning' : 'label-success';
                    label = issues ? 'Review' : 'Monitoring';
                } else if (r.status === 'timeout' ||
                           r.status === 'error' ||
                           r.status === 'stale') {
                    cls = 'label-danger';
                    label = r.status === 'stale' ? 'Stale' : 'Error';
                }

                recoveryStatus.className = 'label ' + cls;
                recoveryStatus.textContent = label;

                var p = pre === null ? '?' : String(pre);
                var a = aged === null ? '?' : String(aged);

                recoveryCounts.textContent =
                    'Pre-dispatch: ' + p +
                    ' | Aged calls: ' + a +
                    ' | ' + (r.mode === 'pre_dispatch_auto' ? 'Auto: Pre-dispatch' : 'Monitoring Only');

                recoveryStatus.title =
                    'Last check: ' + (r.checked_at || 'Unavailable') +
                    '\nLast success: ' + (r.last_success_at || 'Unavailable') +
                    '\nAged calls are not verified against live AMI channels.';
            }


            var running = data.scheduler === 'running';
            var ready = data.listener === 'running';

            var start = document.querySelector(
                'button[name="dialup_engine_action"][value="start"]'
            );
            var stop = document.querySelector(
                'button[name="dialup_engine_action"][value="stop"]'
            );
            var restart = document.querySelector(
                'button[name="dialup_engine_action"][value="restart"]'
            );

            if (start) start.disabled = running && ready;
            if (stop) stop.disabled = !running;
            if (restart) restart.disabled = !running;
        })
        .catch(function () {
            // Preserve the last known state if the request fails.
        })
        .then(function () {
            busy = false;
        });
    }

    refreshStatus();
    setInterval(refreshStatus, 5000);

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) {
            refreshStatus();
        }
    });
})();
</script>

<!-- DIALUP_DISPATCH_SETTINGS_UI_V01 -->
<?php
$dispatchGlobal = null;
$dispatchQueues = [];
$dispatchError = false;

try {
    $dispatchDb = FreePBX::Database();

    $dispatchGlobal = $dispatchDb->query("
        SELECT parallel_enabled, max_workers, max_active_calls
        FROM dialup_dispatch_settings
        WHERE id = 1
    ")->fetch(PDO::FETCH_ASSOC);

    $dispatchQueues = $dispatchDb->query("
        SELECT
            mq.queue_id,
            COALESCE(qds.priority, 50) AS priority,
            COALESCE(qds.max_active_calls, 1) AS max_active_calls
        FROM dialup_managed_queues mq
        LEFT JOIN dialup_queue_dispatch_settings qds
            ON qds.queue_id = mq.queue_id
        WHERE mq.is_managed = 1
        ORDER BY mq.queue_id
    ")->fetchAll(PDO::FETCH_ASSOC);

    // DIALUP_ENABLED_OPERATOR_CAPACITY_V01
    // Count enabled operators in managed Dial Up queues.
    $operatorRows = $dispatchDb->query("
        SELECT
            mq.queue_id,
            COUNT(DISTINCT os.extension) AS enabled_count
        FROM dialup_managed_queues mq
        LEFT JOIN dialup_operator_settings os
            ON CAST(os.queue_id AS UNSIGNED) = mq.queue_id
           AND os.enabled = 1
        WHERE mq.is_managed = 1
        GROUP BY mq.queue_id
    ")->fetchAll(PDO::FETCH_ASSOC);

    $dispatchOperatorCounts = [];

    foreach ($operatorRows as $operatorRow) {
        $dispatchOperatorCounts[(int)$operatorRow['queue_id']] =
            (int)$operatorRow['enabled_count'];
    }

    $dispatchUniqueEnabled = (int)$dispatchDb->query("
        SELECT COUNT(DISTINCT os.extension)
        FROM dialup_operator_settings os
        JOIN dialup_managed_queues mq
            ON CAST(os.queue_id AS UNSIGNED) = mq.queue_id
        WHERE mq.is_managed = 1
          AND os.enabled = 1
    ")->fetchColumn();

    $dispatchRecommendedWorkers = min(
        8,
        max(1, $dispatchUniqueEnabled)
    );

    $dispatchRecommendedGlobal = min(
        100,
        max(1, $dispatchUniqueEnabled)
    );

    $dispatchRecommendationUsable =
        $dispatchUniqueEnabled > 0 && count($dispatchQueues) > 0;

    foreach ($dispatchQueues as $dqCheck) {
        if (($dispatchOperatorCounts[(int)$dqCheck['queue_id']] ?? 0) < 1) {
            $dispatchRecommendationUsable = false;
            break;
        }
    }
    if (!$dispatchGlobal) {
        throw new RuntimeException('Dispatch configuration missing');
    }

} catch (Throwable $e) {
    $dispatchError = true;
    error_log('Dial Up Dispatch UI: ' . $e->getMessage());
}

$dispatchNotice = $_SESSION['dialup_dispatch_notice'] ?? null;
unset($_SESSION['dialup_dispatch_notice']);
?>

</section>
<section id="dialup-layout-dispatch">
<details id="dialup-dispatch-collapse-v01"
         class="panel panel-default"
         style="margin-bottom:20px;"
         <?php echo ($dispatchError || is_array($dispatchNotice))
             ? 'open' : ''; ?>>
    <summary style="cursor:pointer;padding:12px 15px;
                    font-weight:600;font-size:14px;">
        Dispatch &amp; Queue Priorities
    </summary>
<div style="border:1px solid #d5dfdb;border-radius:6px;
            padding:14px 18px;margin:0 0 20px;background:#fff;">

    <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
        <!-- Dispatch heading moved to details summary -->

        <?php if ($dispatchGlobal): ?>
            <span class="label label-<?php
                echo (int)$dispatchGlobal['parallel_enabled'] === 1
                    ? 'success' : 'default';
            ?>">
                <?php echo (int)$dispatchGlobal['parallel_enabled'] === 1
                    ? 'Parallel ON' : 'Parallel OFF'; ?>
            </span>
        <?php endif; ?>
    </div>

    <p style="color:#777;margin-top:8px;">
        Configure Worker Pool capacity and queue priorities.
        Parallel Dispatch activation is controlled separately.
    </p>

    <?php if (is_array($dispatchNotice)): ?>
        <div class="alert alert-<?php
            echo dialup_escape($dispatchNotice['type']);
        ?>">
            <?php echo dialup_escape($dispatchNotice['message']); ?>
        </div>
    <?php endif; ?>

    <?php if ($dispatchError): ?>
        <div class="alert alert-danger">
            Unable to load Dispatch settings.
        </div>
    <?php else: ?>
        <!-- DIALUP_PARALLEL_TOGGLE_UI_V01 -->
        <?php if ($hasDialupControlAccess): ?>
            <form method="post"
                  action="config.php?display=dialup<?php
                      echo $queueId !== null
                          ? '&amp;queue_id=' . rawurlencode($queueId)
                          : '';
                  ?>&amp;tab=<?php echo rawurlencode($activeTab); ?>"
                  style="margin-bottom:18px;">

                <input type="hidden"
                       name="dialup_parallel_toggle"
                       value="<?php echo
                           (int)$dispatchGlobal['parallel_enabled'] === 1
                               ? 'disable' : 'enable';
                       ?>">

                <input type="hidden"
                       name="csrf_token"
                       value="<?php echo dialup_escape(
                           $_SESSION['dialup_csrf_token']
                       ); ?>">

                <button type="submit"
                        class="btn btn-sm <?php echo
                            (int)$dispatchGlobal['parallel_enabled'] === 1
                                ? 'btn-warning' : 'btn-success';
                        ?>"
                        onclick="return confirm(
                            'Change Parallel Dispatch mode? All managed queues must be disabled and all calls finished.'
                        );">

                    <?php echo
                        (int)$dispatchGlobal['parallel_enabled'] === 1
                            ? 'Disable Parallel Dispatch'
                            : 'Enable Parallel Dispatch';
                    ?>
                </button>

                <small style="margin-left:10px;color:#777;">
                    Mode changes require disabled queues and zero active calls.
                    Disabling Parallel does not stop the Dial Up Scheduler.
                </small>
            </form>
        <?php endif; ?>
        <form method="post"
              action="config.php?display=dialup<?php
                  echo $queueId !== null
                      ? '&amp;queue_id=' . rawurlencode($queueId)
                      : '';
              ?>&amp;tab=<?php echo rawurlencode($activeTab); ?>">

            <input type="hidden"
                   name="dialup_dispatch_action"
                   value="save">

            <input type="hidden"
                   name="csrf_token"
                   value="<?php echo dialup_escape(
                       $_SESSION['dialup_csrf_token']
                   ); ?>">

            <div style="display:flex;gap:20px;flex-wrap:wrap;margin-bottom:14px;">
                <label>
                    Max Workers
                    <input type="number"
                           class="form-control input-sm"
                           name="dispatch_workers"
                           min="1" max="8" required
                           style="width:110px;"
                           value="<?php echo (int)$dispatchGlobal['max_workers']; ?>">
                </label>

                <label>
                    Global Max Active Calls
                    <input type="number"
                           class="form-control input-sm"
                           name="dispatch_global_limit"
                           min="1" max="100" required
                           style="width:110px;"
                           value="<?php echo (int)$dispatchGlobal['max_active_calls']; ?>">
                </label>
            </div>

            <!-- Enabled Operator Capacity Recommendations -->
            <div style="border:1px solid #d5dfdb;
                        border-radius:5px;padding:12px;
                        margin-bottom:14px;background:#f8faf9;">

                <strong>Enabled Operator Capacity</strong>

                <div style="margin:8px 0;">
                    Unique Enabled Operators:
                    <strong><?php echo $dispatchUniqueEnabled; ?></strong>

                    &nbsp;|&nbsp; Recommended Workers:
                    <strong><?php echo $dispatchRecommendedWorkers; ?></strong>

                    &nbsp;|&nbsp; Recommended Global Limit:
                    <strong><?php echo $dispatchRecommendedGlobal; ?></strong>
                </div>

                <?php if (
                    $hasDialupControlAccess &&
                    $dispatchRecommendationUsable
                ): ?>
                    <button type="button"
                            id="dialup-apply-operator-capacity"
                            class="btn btn-default btn-sm"
                            data-workers="<?php
                                echo $dispatchRecommendedWorkers;
                            ?>"
                            data-global="<?php
                                echo $dispatchRecommendedGlobal;
                            ?>">
                        Apply Recommended Limits
                    </button>

                    <span style="color:#777;margin-left:10px;">
                        Fills the fields only. Click Save Dispatch Settings
                        to store the values.
                    </span>

                    <script>
                    (function () {
                        var button = document.getElementById(
                            'dialup-apply-operator-capacity'
                        );
                        if (!button) return;

                        button.addEventListener('click', function () {
                            var form = button.form;
                            if (!form) return;

                            form.elements['dispatch_workers'].value =
                                button.getAttribute('data-workers');

                            form.elements['dispatch_global_limit'].value =
                                button.getAttribute('data-global');

                            var fields = form.querySelectorAll(
                                'input[data-enabled-operator-limit]'
                            );

                            for (var i = 0; i < fields.length; i++) {
                                fields[i].value = fields[i].getAttribute(
                                    'data-enabled-operator-limit'
                                );
                            }
                        });
                    })();
                    </script>
                <?php else: ?>
                    <span style="color:#777;">
                        Recommendations unavailable: each managed queue
                        must have at least one Enabled Operator.
                    </span>
                <?php endif; ?>
            </div>
            <div style="overflow-x:auto;">
                <table class="table table-bordered table-condensed"
                       style="max-width:650px;">
                    <thead>
                        <tr>
                            <th>Queue</th>
                            <th>Enabled Operators</th>
                            <th>Priority (0–100)</th>
                            <th>Max Active Calls</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($dispatchQueues as $dq): ?>
                            <tr>
                                <td><?php echo (int)$dq['queue_id']; ?></td>
                                <td>
                                    <strong><?php echo (int)(
                                        $dispatchOperatorCounts[
                                            (int)$dq['queue_id']
                                        ] ?? 0
                                    ); ?></strong>
                                </td>
                                <td>
                                    <input type="number"
                                           class="form-control input-sm"
                                           style="max-width:130px;"
                                           name="dispatch_priority[<?php echo (int)$dq['queue_id']; ?>]"
                                           min="0" max="100" required
                                           value="<?php echo (int)$dq['priority']; ?>">
                                </td>
                                <td>
                                    <input type="number"
                                           class="form-control input-sm"
                                           style="max-width:130px;"
                                           name="dispatch_queue_limit[<?php echo (int)$dq['queue_id']; ?>]"
                                           data-enabled-operator-limit="<?php
                                               echo max(1, (int)(
                                                   $dispatchOperatorCounts[
                                                       (int)$dq['queue_id']
                                                   ] ?? 0
                                               ));
                                           ?>"
                                           min="1" max="100" required
                                           value="<?php echo (int)$dq['max_active_calls']; ?>">
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($hasDialupControlAccess): ?>
                <button type="submit"
                        class="btn btn-primary btn-sm">
                    Save Dispatch Settings
                </button>
            <?php else: ?>
                <small style="color:#777;">
                    Administrator access required to modify these settings.
                </small>
            <?php endif; ?>
        </form>
    <?php endif; ?>
</div>
</details>
</section>
<section id="dialup-layout-live">
<!-- DIALUP_LIVE_CALLS_UI_V01 -->
<div id="dialup-live-monitor" style="
    border:1px solid #d5dfdb;
    border-radius:6px;
    padding:14px 18px;
    margin:0 0 20px;
    background:#fff;
">
    <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:12px;">
        <strong style="font-size:15px;">Live Call Monitoring</strong>
        <span id="dialupLiveCount" class="label label-default">Loading</span>
        <span id="dialupLiveHealth" class="label label-default">Checking</span>
        <!-- DIALUP_LIVE_QUEUE_FILTER_V02 -->
        <select id="dialupLiveQueueFilter"
                class="form-control input-sm"
                style="width:auto;max-width:220px;"
                aria-label="Filter live calls by queue">
            <option value="">All active queues</option>
        </select>
        <small id="dialupChannelSnapshot" style="color:#777;">AMI snapshot: Checking</small>
        <small id="dialupLiveUpdated" style="color:#777;margin-left:auto;"></small>
    </div>

    <div style="overflow-x:auto;">
        <table class="table table-striped table-bordered table-condensed"
               style="margin-bottom:8px;">
            <thead>
                <tr>
                    <th>Call ID</th>
                    <th>Queue</th>
                    <th>Job ID</th>
                    <th>Operator</th>
                    <th>Call Status</th>
                    <th>Asterisk State</th>
                    <th>Duration</th>
                    <th>Last Update</th>
                    <th>Completion</th>
                </tr>
            </thead>
            <tbody id="dialupLiveRows">
                <tr>
                    <td colspan="9" style="text-align:center;color:#777;">
                        Loading active Dial Up calls...
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <small style="color:#777;">
        Updates every 5 seconds. Shows active Dial Up records from MySQL.
        Channel presence is checked against a recent AMI snapshot when available.
        Missing channels and old database timestamps do not independently prove a stalled call.
        Last Update measures database activity, not necessarily call activity.
        Queue filtering applies to loaded calls only (API limit: 100).
    </small>
</div>

<script>
(function () {
    'use strict';

    var rows = document.getElementById('dialupLiveRows');
    var counter = document.getElementById('dialupLiveCount');
    var health = document.getElementById('dialupLiveHealth');
    var updated = document.getElementById('dialupLiveUpdated');
    var snapshotLabel = document.getElementById('dialupChannelSnapshot');
    var queueFilter = document.getElementById('dialupLiveQueueFilter');

    if (!rows || !counter || !health || !updated) return;

    var busy = false;

    function duration(seconds) {
        var s = Math.max(0, Number(seconds) || 0);
        var h = Math.floor(s / 3600);
        var m = Math.floor((s % 3600) / 60);
        var sec = Math.floor(s % 60);

        function pad(n) {
            return String(n).padStart(2, '0');
        }

        return h > 0
            ? h + ':' + pad(m) + ':' + pad(sec)
            : pad(m) + ':' + pad(sec);
    }

    function cell(tr, value) {
        var td = document.createElement('td');
        td.textContent = String(value);
        tr.appendChild(td);
        return td;
    }

    function statusBadge(tr, status) {
        var td = document.createElement('td');
        var span = document.createElement('span');

        var labels = {
            reserved: ['default', 'Reserved'],
            originating: ['info', 'Originating'],
            ringing: ['info', 'Ringing'],
            client_answered: ['warning', 'Client Answered'],
            agent_connected: ['success', 'Agent Connected']
        };

        var details = labels[status] || ['default', status];

        span.className = 'label label-' + details[0];
        span.textContent = details[1];

        td.appendChild(span);
        tr.appendChild(td);
    }

    function asteriskBadge(tr, state) {
        var td = document.createElement('td');
        var span = document.createElement('span');

        var states = {
            active: ['success', 'Active'],
            not_dispatched: ['default', 'Not dispatched'],
            not_detected: ['warning', 'Not detected'],
            ami_unavailable: ['danger', 'AMI unavailable']
        };

        var info = states[state] || ['default', 'Unknown'];

        span.className = 'label label-' + info[0];
        span.textContent = info[1];

        if (state === 'not_detected') {
            span.title =
                'Channel absent from the latest AMI snapshot. ' +
                'This does not prove the call is stalled.';
        }

        td.appendChild(span);
        tr.appendChild(td);
    }
    function showMessage(message) {
        rows.replaceChildren();
        var tr = document.createElement('tr');
        var td = cell(tr, message);
        td.colSpan = 9;
        td.style.textAlign = 'center';
        td.style.color = '#777';
        rows.appendChild(tr);
    }

    function refresh() {
        if (busy || document.hidden) return;

        busy = true;

        fetch('config.php?display=dialup&dialup_live_calls=1', {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {'Accept': 'application/json'}
        })
        .then(function (response) {
            if (!response.ok) throw new Error('Request failed');
            return response.json();
        })
        .then(function (data) {
            if (!data || data.success !== true || !Array.isArray(data.calls)) {
                throw new Error('Invalid response');
            }

            // DIALUP_LIVE_QUEUE_FILTER_V02
            // Only queue IDs returned by the ACL-filtered API.
            var selectedQueue = queueFilter ? queueFilter.value : '';
            var visibleIds = [...new Set(data.calls.map(function (call) {
                return String(call.queue_id);
            }))].sort(function (a, b) {
                return Number(a) - Number(b);
            });

            if (queueFilter) {
                queueFilter.replaceChildren();
                var allOption = document.createElement('option');
                allOption.value = '';
                allOption.textContent = 'All active queues';
                queueFilter.appendChild(allOption);

                visibleIds.forEach(function (id) {
                    var option = document.createElement('option');
                    option.value = id;
                    option.textContent = 'Queue ' + id;
                    queueFilter.appendChild(option);
                });

                if (selectedQueue &&
                    !visibleIds.includes(selectedQueue)) {
                    var previous = document.createElement('option');
                    previous.value = selectedQueue;
                    previous.textContent = 'Queue ' + selectedQueue +
                        ' (no active calls)';
                    queueFilter.appendChild(previous);
                }

                queueFilter.value = selectedQueue;
            }

            var displayedCalls = selectedQueue
                ? data.calls.filter(function (call) {
                    return String(call.queue_id) === selectedQueue;
                })
                : data.calls;

            // DIALUP_LIVE_TRUNCATION_NOTICE_V01
            counter.textContent = selectedQueue
                ? displayedCalls.length + ' shown / ' +
                    data.count + (data.truncated ? '+' : '') + ' loaded'
                : data.count + (data.truncated ? '+' : '') + ' active';

            if (data.truncated) {
                counter.title =
                    'API result limited to 100 calls. ' +
                    'Queue filtering applies only to loaded records.';
                counter.className = 'label label-warning';
            } else {
                counter.title = '';
                counter.className = 'label label-default';
            }

            health.className = 'label label-success';
            health.textContent = 'Online';

            updated.textContent = 'Updated ' +
                new Date(data.checked_at).toLocaleTimeString();

            if (snapshotLabel) {
                var snap = data.channel_snapshot;

                if (snap && snap.status === 'fresh') {
                    snapshotLabel.textContent =
                        'AMI snapshot: Fresh (' +
                        snap.age_seconds + 's ago)';
                    snapshotLabel.style.color = '#337a47';
                } else {
                    snapshotLabel.textContent =
                        'AMI snapshot: Unavailable / stale';
                    snapshotLabel.style.color = '#b33';
                    health.className = 'label label-warning';
                    health.textContent = 'AMI snapshot stale';
                }
            }
            rows.replaceChildren();

            if (displayedCalls.length === 0) {
                showMessage(selectedQueue
                    ? 'No active calls in selected queue'
                    : 'No active Dial Up calls');
                return;
            }

            displayedCalls.forEach(function (call) {
                var tr = document.createElement('tr');

                cell(tr, call.id);
                cell(tr, call.queue_id);
                cell(tr, call.job_id);
                cell(tr, call.extension);

                statusBadge(tr, call.status);
                asteriskBadge(tr, call.asterisk_state);
                cell(tr, duration(call.elapsed_seconds));

                var age = Number(call.update_age_seconds) || 0;
                var ageCell = cell(tr, duration(age) + ' ago');

                if (age >= 180) {
                    ageCell.style.fontWeight = 'bold';
                    ageCell.style.color = '#a16b00';
                    ageCell.title =
                        'No database update for 3+ minutes. ' +
                        'This does not confirm a stalled call.';
                }

                cell(tr, call.pending_completion ? 'Pending' : '-');

                rows.appendChild(tr);
            });
        })
        .catch(function () {
            health.className = 'label label-danger';
            health.textContent = 'Unavailable';
            showMessage('Unable to load live calls');
        })
        .then(function () {
            busy = false;
        });
    }

    if (queueFilter) {
        queueFilter.addEventListener('change', refresh);
    }

    refresh();
    setInterval(refresh, 5000);

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) refresh();
    });
})();
</script>
<?php
// DIALUP_TODAY_ONLY_JOBS_V01
// DIALUP_JOB_MANAGEMENT_UI_V01
// DIALUP_JOBS_GLOBAL_ATTEMPTS_V01
// Global section: visible on every Dial Up tab.
    $jobRows = [];
    $jobLoadError = false;

    // DIALUP_JOB_LIST_ACL_STATE_V01
    $jobAclViewQueues = [];
    $jobAclManageQueues = [];
    $jobAclVisibleQueues = [];

    // DIALUP_JOBS_DEFAULT_ACTIVE_QUEUE_V01
// Default to currently selected Dial Up queue.
// Preserve explicitly selected Jobs queue filter.
$jobQueue = array_key_exists('jobs_queue', $_GET)
    ? $_GET['jobs_queue']
    : (
        $queueSelectionError === null && $queueId !== null
        ? (string)$queueId
        : ''
    );
    $jobQueue = is_string($jobQueue) &&
        ctype_digit($jobQueue) && (int)$jobQueue > 0
        ? (int)$jobQueue : 0;

    $jobStatusFilter = $_GET['jobs_status'] ?? '';
    $allowedJobStatuses = [
        'pending', 'reserved', 'calling',
        'completed', 'failed', 'cancelled'
    ];

    if (!is_string($jobStatusFilter) ||
        !in_array($jobStatusFilter, $allowedJobStatuses, true)) {
        $jobStatusFilter = '';
    }

    // DIALUP_IMPORTED_JOBS_FILTER_V02
    $jobImportRaw = $_GET['jobs_file'] ?? '';
    $jobImportRequested = $jobImportRaw !== '';
    $jobImportRecord = null;
    $jobImportRows = [];
    $jobImportInvalid = false;

    if ($jobImportRequested &&
        (!is_string($jobImportRaw) ||
         strlen($jobImportRaw) > 190)) {
        $jobImportInvalid = true;
    }

    $jobSearch = $_GET['jobs_q'] ?? '';

    if (!is_string($jobSearch) ||
        !preg_match('/^[0-9]{0,32}$/D', $jobSearch)) {
        $jobSearch = '';
    }

    try {
        $jobDb = FreePBX::Database();

        // DIALUP_JOB_LIST_ALLOWED_QUEUES_V01
        $jobAclViewQueues = dialupAclV01AllowedQueues(
            $jobDb,
            $admin,
            'view_history'
        );

        $jobAclManageQueues = dialupAclV01AllowedQueues(
            $jobDb,
            $admin,
            'manage_jobs'
        );

        $jobAclVisibleQueues = array_values(
            array_unique(
                array_map(
                    'intval',
                    array_merge(
                        $jobAclViewQueues,
                        $jobAclManageQueues
                    )
                )
            )
        );

        sort($jobAclVisibleQueues, SORT_NUMERIC);

        // DIALUP_BULK_JOBS_SERVER_DATE_V01
        $jobImportToday = $jobDb->query(
            'SELECT CURDATE()'
        )->fetchColumn();

        if ($jobImportRequested &&
            !$jobImportInvalid &&
            !empty($jobAclVisibleQueues)) {

            $importCheck = $jobDb->prepare("
                SELECT source_file, group_id, list_date, row_count
                FROM dialup_import_files_v02
                WHERE source_file = ?
                  AND group_id IN (" .
                    implode(',', $jobAclVisibleQueues) .
                ")
                LIMIT 1
            ");

            $importCheck->execute([$jobImportRaw]);
            $jobImportRecord = $importCheck->fetch(PDO::FETCH_ASSOC);

            if (!$jobImportRecord) {
                $jobImportInvalid = true;
            }
        } elseif ($jobImportRequested) {
            $jobImportInvalid = true;
        }

        $jobImportDateCondition = $jobImportRecord !== null
            ? ''
            : 'AND j.list_date = CURDATE()';

        $sql = "
            SELECT j.id, j.group_id, j.phone, j.event_id,
                   j.list_date, j.status,
                   j.attempts_today, j.attempts_total,
                   j.last_attempt_at, j.next_attempt_at,
                   j.created_at,
                   gs.max_attempts_per_day,
                   CASE WHEN j.list_date = CURDATE()
                        THEN 1 ELSE 0 END AS job_is_today
            FROM dialup_jobs j
            LEFT JOIN dialup_group_settings gs
                ON gs.group_id = j.group_id
            WHERE 1 = 1
              -- DIALUP_IMPORTED_JOBS_DATE_SCOPE_V01
              {$jobImportDateCondition}
              -- DIALUP_LEGACY_JOBS_ARCHIVE_FILTER_V01
              AND NOT EXISTS (
                  SELECT 1
                  FROM dialup_jobs_legacy_archive legacy
                  WHERE legacy.id = j.id
              )
        ";

        $params = [];

        // DIALUP_JOB_LIST_SQL_ACL_V01
        // Mandatory for All queues and crafted GET requests.
        if (empty($jobAclVisibleQueues)) {
            $sql .= " AND 1 = 0";
        } else {
            $sql .= " AND j.group_id IN (" .
                implode(',', $jobAclVisibleQueues) .
                ")";
        }

        // DIALUP_IMPORTED_JOBS_SQL_FILTER_V01
        if ($jobImportInvalid) {
            $sql .= " AND 1 = 0";
        } elseif ($jobImportRecord !== null) {
            $sql .= "
                AND j.group_id = ?
                AND j.source_file LIKE ? ESCAPE '!'
                AND SUBSTRING(
                    j.source_file,
                    CHAR_LENGTH(?) + 2
                ) REGEXP '^[0-9]{6,}$'
            ";

            $params[] = (int)$jobImportRecord['group_id'];

            $escapedSource = str_replace(
                ['!', '%', '_'],
                ['!!', '!%', '!_'],
                $jobImportRecord['source_file']
            );

            $params[] = $escapedSource . '#%';
            $params[] = $jobImportRecord['source_file'];
        }

        if ($jobQueue > 0) {
            $sql .= " AND j.group_id = ?";
            $params[] = $jobQueue;
        }

        if ($jobStatusFilter !== '') {
            $sql .= " AND j.status = ?";
            $params[] = $jobStatusFilter;
        }

        if ($jobSearch !== '') {
            $sql .= " AND (
                j.phone LIKE ?
                OR CAST(j.id AS CHAR) = ?
            )";
            $params[] = '%' . $jobSearch . '%';
            $params[] = $jobSearch;
        }

        $sql .= " ORDER BY j.id DESC LIMIT 100";

        $stmt = $jobDb->prepare($sql);
        $stmt->execute($params);
        $jobRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // DIALUP_IMPORTED_FILES_OVERVIEW_SQL_V01
        if (!empty($jobAclVisibleQueues)) {
            $overviewSql = "
                SELECT
                    i.source_file,
                    i.group_id,
                    i.list_date,
                    i.row_count,
                    i.imported_at,
                    COUNT(j.id) AS matched_jobs,
                    SUM(j.status = 'pending') AS pending,
                    SUM(j.status = 'reserved') AS reserved,
                    SUM(j.status = 'calling') AS calling,
                    SUM(j.status = 'completed') AS completed,
                    SUM(j.status = 'failed') AS failed,
                    SUM(j.status = 'cancelled') AS cancelled
                FROM dialup_import_files_v02 i
                LEFT JOIN dialup_jobs j
                  ON j.group_id = i.group_id
                 AND LEFT(
                    j.source_file,
                    CHAR_LENGTH(i.source_file) + 1
                 ) = CONCAT(i.source_file, '#')
                 AND SUBSTRING(
                    j.source_file,
                    CHAR_LENGTH(i.source_file) + 2
                 ) REGEXP '^[0-9]{6,}$'
                WHERE i.group_id IN (" .
                    implode(',', $jobAclVisibleQueues) .
                ")
                GROUP BY
                    i.source_file,
                    i.group_id,
                    i.list_date,
                    i.row_count,
                    i.imported_at
                ORDER BY i.imported_at DESC, i.source_file DESC
                LIMIT 50
            ";

            $overviewStmt = $jobDb->query($overviewSql);
            $jobImportRows = $overviewStmt->fetchAll(PDO::FETCH_ASSOC);
        }

    } catch (Throwable $e) {
        $jobLoadError = true;
        error_log(
            'Dial Up Job list: ' . $e->getMessage()
        );
    }

    $jobNotice = $_SESSION['dialup_job_notice'] ?? null;
    unset($_SESSION['dialup_job_notice']);
?>
</section>
<section id="dialup-layout-imported">
<details id="dialup-imported-files-collapse-v01"
         class="panel panel-default"
         style="margin-bottom:20px;"
         <?php echo $jobLoadError ? 'open' : ''; ?>>
    <summary style="cursor:pointer;padding:12px 15px;
                    font-weight:600;font-size:14px;">
        Imported Files
    </summary>
<!-- DIALUP_IMPORTED_FILES_OVERVIEW_V01 -->
<div style="border:1px solid #d5dfdb;border-radius:6px;
            padding:14px 18px;margin:0 0 20px;background:#fff;">

    <!-- Imported Files heading moved to details summary -->

    <small style="color:#777;">
        Read-only import overview. Up to 50 latest files
        from permitted queues.
    </small>

    <?php if ($jobLoadError): ?>
        <div class="alert alert-danger">
            Unable to load imported files.
        </div>
    <?php else: ?>
        <div style="overflow-x:auto;margin-top:12px;">
            <table class="table table-striped table-bordered table-condensed">
                <thead>
                    <tr>
                        <th>Source File</th>
                        <th>Queue</th>
                        <th>List Date</th>
                        <th>Imported At</th>
                        <th>Rows</th>
                        <th>Matched</th>
                        <th>Pending</th>
                        <th>Reserved</th>
                        <th>Calling</th>
                        <th>Completed</th>
                        <th>Failed</th>
                        <th>Cancelled</th>
                        <th>View / Bulk Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($jobImportRows as $import): ?>
                        <tr>
                            <td><?php echo dialup_escape($import['source_file']); ?></td>
                            <td><?php echo (int)$import['group_id']; ?></td>
                            <td><?php echo dialup_escape($import['list_date']); ?></td>
                            <td><?php echo dialup_escape($import['imported_at']); ?></td>
                            <td><?php echo (int)$import['row_count']; ?></td>
                            <td><?php echo (int)$import['matched_jobs']; ?></td>
                            <td><?php echo (int)$import['pending']; ?></td>
                            <td><?php echo (int)$import['reserved']; ?></td>
                            <td><?php echo (int)$import['calling']; ?></td>
                            <td><?php echo (int)$import['completed']; ?></td>
                            <td><?php echo (int)$import['failed']; ?></td>
                            <td><?php echo (int)$import['cancelled']; ?></td>
                            <td>
                                <a href="config.php?display=dialup&amp;tab=monitoring&amp;jobs_file=<?php
                                    echo rawurlencode($import['source_file']);
                                ?>#dialup-imported-jobs">
                                    View Jobs
                                </a>

                                <!-- DIALUP_BULK_JOBS_ACTIONS_UI_V01 -->
                                <?php
                                    $canBulkManage =
                                        $hasDialupJobManagementAccess &&
                                        in_array(
                                            (int)$import['group_id'],
                                            $jobAclManageQueues,
                                            true
                                        ) &&
                                        $import['list_date'] === $jobImportToday &&
                                        (int)$import['row_count'] ===
                                            (int)$import['matched_jobs'];

                                    $bulkOptions = [
                                        'cancel' => [
                                            'count' => (int)$import['pending'],
                                            'label' => 'Cancel Pending'
                                        ],
                                        'reactivate' => [
                                            'count' => (int)$import['cancelled'],
                                            'label' => 'Reactivate Cancelled'
                                        ]
                                    ];
                                ?>

                                <?php if ($canBulkManage): ?>
                                    <?php foreach ($bulkOptions as
                                        $bulkAction => $bulkOption): ?>
                                        <?php if ($bulkOption['count'] < 1 ||
                                            $bulkOption['count'] > 100) {
                                            continue;
                                        } ?>

                                        <form method="post"
                                              style="display:inline-block;margin:4px 4px 0 0;"
                                              onsubmit="return confirm('Confirm <?php
                                                  echo $bulkAction;
                                              ?> for <?php
                                                  echo $bulkOption['count'];
                                              ?> Jobs in this import?');">

                                            <input type="hidden"
                                                   name="csrf_token"
                                                   value="<?php echo dialup_escape(
                                                       $_SESSION['dialup_csrf_token']
                                                   ); ?>">

                                            <input type="hidden"
                                                   name="bulk_source_file"
                                                   value="<?php echo dialup_escape(
                                                       $import['source_file']
                                                   ); ?>">

                                            <input type="hidden"
                                                   name="bulk_expected_count"
                                                   value="<?php echo
                                                       $bulkOption['count'];
                                                   ?>">

                                            <button type="submit"
                                                    name="dialup_bulk_action"
                                                    value="<?php echo
                                                        $bulkAction;
                                                    ?>"
                                                    class="btn btn-<?php
                                                        echo $bulkAction === 'cancel'
                                                            ? 'warning' : 'success';
                                                    ?> btn-xs">
                                                <?php echo
                                                    $bulkOption['label'];
                                                ?> (<?php echo
                                                    $bulkOption['count'];
                                                ?>)
                                            </button>
                                        </form>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (!$jobImportRows): ?>
                        <tr>
                            <td colspan="13" class="text-center">
                                No registered imports in permitted queues.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

</details>
</section>
<section id="dialup-layout-jobs">
<!-- DIALUP_JOB_MANAGEMENT_TABLE_V01 -->
<div style="border:1px solid #d5dfdb;border-radius:6px;
            padding:14px 18px;margin:0 0 20px;background:#fff;">

    <h4 id="dialup-imported-jobs" style="margin-top:0;">
        Manage Imported Jobs
    </h4>
    <!-- DIALUP_ADD_NUMBER_UI_V01 -->
    <?php if (!empty($jobAclManageQueues)): ?>
    <details style="margin:0 0 15px;">
        <summary class="btn btn-success btn-sm"
                 style="display:inline-block;cursor:pointer;">
            <i class="fa fa-plus" aria-hidden="true"></i>
            Add Number
        </summary>

        <form method="post"
              action="config.php?display=dialup&amp;tab=monitoring"
              class="form-inline"
              style="padding:14px 0 4px;">

            <input type="hidden"
                   name="dialup_manual_add"
                   value="1">

            <input type="hidden"
                   name="csrf_token"
                   value="<?php echo dialup_escape(
                       $_SESSION['dialup_csrf_token']
                   ); ?>">

            <label style="margin-right:8px;">
                Queue
                <select name="manual_queue"
                        class="form-control input-sm"
                        required>
                    <?php foreach ($managedQueues as $mq):
                        $optionQueue = (int)$mq['queue_id'];
                        if (!in_array(
                            $optionQueue,
                            $jobAclManageQueues,
                            true
                        )) continue;
                    ?>
                    <option value="<?php echo $optionQueue; ?>"
                        <?php echo $jobQueue === $optionQueue
                            ? 'selected' : ''; ?>>
                        Queue <?php echo $optionQueue; ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label style="margin-right:8px;">
                Phone
                <input name="manual_phone"
                       type="text"
                       required
                       class="form-control input-sm"
                       maxlength="12"
                       pattern="(?:0[0-9]{8}|9920[0-9]{8})"
                       placeholder="992079305150">
            </label>

            <label style="margin-right:8px;">
                Event ID (optional)
                <input name="manual_event_id"
                       type="text"
                       class="form-control input-sm"
                       maxlength="64"
                       pattern="[A-Za-z0-9_-]{1,64}"
                       placeholder="Generated if empty">
            </label>

            <?php if ($hasDialupControlAccess): ?>
            <label style="margin-right:8px;">
                <input type="checkbox"
                       name="manual_allow_duplicate"
                       value="1">
                Allow duplicate phone (Test Mode)
            </label>
            <?php endif; ?>

            <button type="submit"
                    class="btn btn-primary btn-sm">
                Add Job
            </button>

            <p class="help-block" style="margin-top:10px;">
                The number is added as Pending for today.
                If Scheduler and the queue are enabled,
                dialing may start immediately.
                Duplicate numbers in the same queue
                are blocked for the current day.
                Administrators can bypass this only when
                dialing is disabled for that queue.
            </p>
        </form>
    </details>
    <?php endif; ?>
    <!-- END DIALUP_ADD_NUMBER_UI_V01 -->

    <?php if ($jobImportInvalid): ?>
        <div class="alert alert-warning">
            Selected import is invalid or not permitted.
        </div>
    <?php elseif ($jobImportRecord !== null): ?>
        <div class="alert alert-info">
            Viewing import:
            <strong><?php echo dialup_escape(
                $jobImportRecord['source_file']
            ); ?></strong>
            — including historical Jobs.
        </div>
    <?php endif; ?>

    <?php if (is_array($jobNotice)): ?>
        <div class="alert alert-<?php
            echo dialup_escape($jobNotice['type']);
        ?>">
            <?php echo dialup_escape($jobNotice['message']); ?>
        </div>
    <?php endif; ?>

    <form method="get" action="config.php"
          class="form-inline" style="margin-bottom:14px;">

        <input type="hidden" name="display" value="dialup">
        <input type="hidden" name="tab" value="monitoring">
        <?php if ($queueId !== null): ?>
            <input type="hidden" name="queue_id"
                   value="<?php echo dialup_escape($queueId); ?>">
        <?php endif; ?>

        <select name="jobs_queue" class="form-control input-sm">
            <option value="">All permitted queues</option>
            <?php foreach ($managedQueues as $mq): ?>
                <?php if (!in_array(
                    (int)$mq['queue_id'],
                    $jobAclVisibleQueues,
                    true
                )) continue; ?>
                <option value="<?php echo (int)$mq['queue_id']; ?>"
                    <?php echo $jobQueue === (int)$mq['queue_id']
                        ? 'selected' : ''; ?>>
                    Queue <?php echo (int)$mq['queue_id']; ?>
                </option>
            <?php endforeach; ?>
        </select>

        <select name="jobs_file" class="form-control input-sm"
                aria-label="Filter Jobs by imported file">
            <option value="">Current day - all files</option>
            <?php foreach ($jobImportRows as $import): ?>
                <option value="<?php echo dialup_escape(
                    $import['source_file']
                ); ?>" <?php echo
                    $jobImportRecord !== null &&
                    $jobImportRecord['source_file'] === $import['source_file']
                    ? 'selected' : '';
                ?>>
                    <?php echo dialup_escape(
                        $import['source_file']
                    ); ?>
                </option>
            <?php endforeach; ?>
        </select>

        <select name="jobs_status" class="form-control input-sm">
            <option value="">All statuses</option>
            <?php foreach ($allowedJobStatuses as $js): ?>
                <option value="<?php echo dialup_escape($js); ?>"
                    <?php echo $jobStatusFilter === $js
                        ? 'selected' : ''; ?>>
                    <?php echo ucfirst(dialup_escape($js)); ?>
                </option>
            <?php endforeach; ?>
        </select>

        <input type="text"
               name="jobs_q"
               pattern="[0-9]*"
               maxlength="32"
               class="form-control input-sm"
               placeholder="Job ID / Phone"
               value="<?php echo dialup_escape($jobSearch); ?>">

        <button type="submit" class="btn btn-primary btn-sm">
            Search
        </button>
    </form>

    <?php if ($jobLoadError): ?>
        <div class="alert alert-danger">
            Unable to load imported Jobs.
        </div>
    <?php else: ?>
        <div style="overflow-x:auto;">
            <table class="table table-striped table-bordered table-condensed">
                <thead>
                    <tr>
                        <th>Job ID</th>
                        <th>Queue</th>
                        <th>Phone</th>
                        <th>List Date</th>
                        <th>Status</th>
                        <th>Daily Attempts / Max</th>
                        <th>Total Attempts</th>
                        <th>Last Attempt</th>
                        <th>Next Attempt</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($jobRows as $job): ?>
                    <tr>
                        <td><?php echo (int)$job['id']; ?></td>
                        <td><?php echo (int)$job['group_id']; ?></td>
                        <td><?php echo dialup_escape($job['phone']); ?></td>
                        <td><?php echo dialup_escape($job['list_date']); ?></td>
                        <td><?php echo dialup_escape($job['status']); ?></td>
                        <td>
                            <?php echo (int)$job['attempts_today']; ?>
                            /
                            <?php echo $job['max_attempts_per_day'] !== null
                                ? (int)$job['max_attempts_per_day']
                                : '—'; ?>
                        </td>
                        <td>
                            <?php echo (int)$job['attempts_total']; ?>
                        </td>
                        <td><?php echo dialup_escape(
                            $job['last_attempt_at'] ?? '-'
                        ); ?></td>
                        <td><?php echo dialup_escape(
                            $job['next_attempt_at'] ?? '-'
                        ); ?></td>
                        <td>
                            <?php if ($hasDialupJobManagementAccess &&
                                ($jobImportRecord === null ||
                                 (int)$job['job_is_today'] === 1) &&
                                in_array(
                                    (int)$job['group_id'],
                                    $jobAclManageQueues,
                                    true
                                ) &&
                                (
                                    $job['status'] === 'pending' ||
                                    (
                                        $job['status'] === 'cancelled' &&
                                        (int)$job['job_is_today'] === 1
                                    )
                                )): ?>

                                <?php
                                $jobAction = $job['status'] === 'pending'
                                    ? 'cancel' : 'reactivate';
                                ?>

                                <form method="post"
                                      style="margin:0;"
                                      onsubmit="return confirm('Confirm <?php
                                          echo $jobAction;
                                      ?> for Job #<?php
                                          echo (int)$job['id'];
                                      ?>?');">

                                    <input type="hidden"
                                           name="csrf_token"
                                           value="<?php echo dialup_escape(
                                               $_SESSION['dialup_csrf_token']
                                           ); ?>">

                                    <input type="hidden"
                                           name="job_id"
                                           value="<?php echo (int)$job['id']; ?>">

                                    <input type="hidden"
                                           name="return_selected_queue"
                                           value="<?php echo dialup_escape($queueId ?? ''); ?>">

                                    <input type="hidden"
                                           name="return_queue"
                                           value="<?php echo $jobQueue ?: ''; ?>">

                                    <input type="hidden"
                                           name="return_status"
                                           value="<?php echo dialup_escape(
                                               $jobStatusFilter
                                           ); ?>">

                                    <input type="hidden"
                                           name="return_q"
                                           value="<?php echo dialup_escape(
                                               $jobSearch
                                           ); ?>">

                                    <button type="submit"
                                            name="dialup_job_action"
                                            value="<?php echo $jobAction; ?>"
                                            class="btn btn-<?php
                                                echo $jobAction === 'cancel'
                                                    ? 'default' : 'success';
                                            ?> btn-xs">
                                        <?php echo ucfirst($jobAction); ?>
                                    </button>
                                </form>
                            <?php else: ?>
                                <span style="color:#999;">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>

                <?php if (!$jobRows): ?>
                    <tr>
                        <td colspan="10" class="text-center">
                            No Jobs found.
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <small style="color:#777;">
            Showing up to 100 newest matching Jobs.
            Cancelling is allowed only for pending Jobs.
            Reactivation is allowed only for today's cancelled Jobs
            with available attempts and an enabled managed queue.
            Attempt counters are preserved.
        </small>
    <?php endif; ?>
</div>

</section>
<section id="dialup-layout-tabs">
<?php if ($queueSelectionError !== null): ?>
        <?php if ($managedQueuesLoaded && empty($managedQueues) && !isset($_GET['queue_id'])): ?>
            <div class="alert alert-info">
                No queues are currently managed by Dial Up.
                Use Add Queue to configure the first queue.
            </div>
        <?php else: ?>
            <div class="alert alert-danger">
                <?php echo dialup_escape($queueSelectionError); ?>
            </div>
        <?php endif; ?>
    <?php else: ?>

    <ul class="nav nav-tabs" style="margin-bottom:20px;">
        <?php foreach ([
            'monitoring' => 'Monitoring',
            'operators' => 'Operators',
            'settings' => 'Settings'
        ] as $tab => $label): ?>
            <li class="<?php echo $activeTab === $tab ? 'active' : ''; ?>">
                <a href="config.php?display=dialup&amp;queue_id=<?php echo dialup_escape($queueId); ?>&amp;tab=<?php echo dialup_escape($tab); ?>">
                    <?php echo dialup_escape($label); ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
<?php if ($activeTab === 'monitoring'): ?>
        <div class="alert alert-info">Dial Up Monitoring - Read Only</div>
         <p>
    <strong>Selected Queue:</strong>
    <?php echo dialup_escape($queueId); ?>
    —
    <?php echo dialup_escape($monitoringQueueName); ?>
</p>
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo dialup_escape($error); ?></div>
        <?php else: ?>
            <h3>Groups Overview</h3>
            <div class="table-responsive">
                <table class="table table-striped table-bordered">
                    <thead><tr>
                        <?php foreach (['Group', 'Total', 'Pending', 'Reserved', 'Calling', 'Completed', 'Failed', 'Cancelled'] as $label): ?>
                            <th><?php echo dialup_escape($label); ?></th>
                        <?php endforeach; ?>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($groups as $group): ?>
                            <tr>
                                <?php foreach (['group_id', 'total', 'pending', 'reserved', 'calling', 'completed', 'failed', 'cancelled'] as $field): ?>
                                    <td><?php echo dialup_escape($group[$field] ?? ''); ?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$groups): ?><tr><td colspan="8">No groups found.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>

            <h3>Latest Imported Jobs</h3>
            <div class="table-responsive">
                <table class="table table-striped table-bordered">
                    <thead><tr>
                        <?php foreach (['ID', 'Group', 'Event ID', 'Phone', 'List Date', 'Status', 'Attempts Today', 'Attempts Total'] as $label): ?>
                            <th><?php echo dialup_escape($label); ?></th>
                        <?php endforeach; ?>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($jobs as $job): ?>
                            <tr>
                                <?php foreach (['id', 'group_id', 'event_id', 'phone', 'list_date', 'status', 'attempts_today', 'attempts_total'] as $field): ?>
                                    <td><?php echo dialup_escape($job[$field] ?? ''); ?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$jobs): ?><tr><td colspan="8">No imported jobs found.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

    <?php elseif ($activeTab === 'operators'): ?>
        <h3>Queue Operators</h3>

        <p><strong>Queue:</strong> <?php echo dialup_escape($queueId); ?> — <?php echo dialup_escape($queueName); ?></p>
        <?php if ($queueError || $settingsError): ?>
            <div class="alert alert-warning"><?php echo dialup_escape($queueError ?: $settingsError); ?></div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-striped table-bordered">
                    <thead><tr>
                        <th>Extension</th><th>Operator</th><th>In Call</th><th>Paused</th><th>Dial Up</th>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($operators as $extension => $operator): ?>
                            <?php $dialupEnabled = ($operatorSettings[(string)$extension] ?? 0) === 1; ?>
                            <tr>
                                <td><?php echo dialup_escape($extension); ?></td>
                                <td><?php echo dialup_escape($operator['user'] ?? ''); ?></td>
                                <td><?php echo !empty($operator['incall']) ? 'Yes' : 'No'; ?></td>
                                <td><?php echo !empty($operator['ispaused']) ? 'Yes' : 'No'; ?></td>
                                <td>
                                    <span class="label <?php echo $dialupEnabled ? 'label-success' : 'label-default'; ?>">
                                        <?php echo $dialupEnabled ? 'ON' : 'OFF'; ?>
                                    </span>
                                    <form method="post" action="config.php?display=dialup&amp;queue_id=<?php echo dialup_escape($queueId); ?>&amp;tab=operators" style="display:inline-block;margin-left:10px;margin-bottom:0;">
                                        <input type="hidden" name="dialup_action" value="set_operator">
                                        <input type="hidden" name="csrf_token" value="<?php echo dialup_escape($_SESSION['dialup_csrf_token']); ?>">
                                        <input type="hidden" name="queue_id" value="<?php echo dialup_escape($queueId); ?>">
                                        <input type="hidden" name="extension" value="<?php echo dialup_escape($extension); ?>">
                                        <input type="hidden" name="enabled" value="<?php echo $dialupEnabled ? '0' : '1'; ?>">
                                        <button type="submit" class="btn btn-xs <?php echo $dialupEnabled ? 'btn-danger' : 'btn-success'; ?>">
                                            <?php echo $dialupEnabled ? 'Disable' : 'Enable'; ?>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$operators): ?><tr><td colspan="5">No operators found.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

    <?php elseif ($activeTab === 'settings'): ?>

    <h3>Dial Up Settings</h3>

<!-- DIALUP_FTP_SOURCE_UI_V01 -->
<?php
dialupQueueSourceRender(
    $queueId,
    $admin,
    (bool)($hasDialupControlAccess ?? false)
);
?>
<!-- END DIALUP_FTP_SOURCE_UI_V01 -->
    <hr>

    <?php if ($groupSettingsError): ?>
        <div class="alert alert-warning">
            <?php echo dialup_escape($groupSettingsError); ?>
        </div>

    <?php else: ?>

<div class="alert alert-info">
    Group <?php echo dialup_escape($queueId); ?>
    —
    <?php echo dialup_escape($queueName); ?>
</div>

<form method="post" action="config.php?display=dialup&amp;queue_id=<?php echo dialup_escape($queueId); ?>&amp;tab=settings">

    <input type="hidden" name="dialup_action" value="set_group_settings">
    <input type="hidden"
       name="queue_id"
       value="<?php echo dialup_escape($queueId); ?>">
    <input type="hidden"
           name="csrf_token"
           value="<?php echo dialup_escape($_SESSION['dialup_csrf_token']); ?>">

    <div class="form-group">
        <label for="dialup_enabled">Dial Up Group Status</label>
        <select class="form-control" id="dialup_enabled" name="enabled" style="max-width:300px;">
            <option value="0" <?php echo (int)$groupSettings['enabled'] === 0 ? 'selected' : ''; ?>>OFF</option>
            <option value="1" <?php echo (int)$groupSettings['enabled'] === 1 ? 'selected' : ''; ?>>ON</option>
        </select>
    </div>

    <div class="form-group">
        <label for="dialup_attempts">Max Attempts Per Day</label>
        <input type="number" class="form-control"
               id="dialup_attempts"
               name="max_attempts_per_day"
               min="1" max="99" required
               style="max-width:300px;"
               value="<?php echo dialup_escape($groupSettings['max_attempts_per_day']); ?>">
    </div>

    <div class="form-group">
        <label for="dialup_retry">Retry At End Of List</label>
        <select class="form-control" id="dialup_retry" name="retry_at_end" style="max-width:300px;">
            <option value="1" <?php echo (int)$groupSettings['retry_at_end'] === 1 ? 'selected' : ''; ?>>Yes</option>
            <option value="0" <?php echo (int)$groupSettings['retry_at_end'] === 0 ? 'selected' : ''; ?>>No</option>
        </select>
    </div>

    <div class="form-group">
        <label for="dialup_wrapup">Operator Wrap-Up (seconds)</label>
        <input type="number" class="form-control"
               id="dialup_wrapup"
               name="wrapup_seconds"
               min="0" max="600" required
               style="max-width:300px;"
               value="<?php echo dialup_escape($groupSettings['wrapup_seconds']); ?>">
    </div>
        <!-- <div class="form-group">
    <label for="dialup_start_time">Start Time (HH:MM)</label>
    <input type="text"
           class="form-control"
           id="dialup_start_time"
           name="start_time"
           maxlength="5"
           pattern="(?:[01][0-9]|2[0-3]):[0-5][0-9]"
           placeholder="09:00"
           title="Enter time in 24-hour format HH:MM"
           required
           style="max-width:300px;"
           value="<?php echo dialup_escape(substr($groupSettings['start_time'], 0, 5)); ?>">
</div>

    <div class="form-group">
    <label for="dialup_end_time">End Time (HH:MM)</label>
    <input type="text"
           class="form-control"
           id="dialup_end_time"
           name="end_time"
           maxlength="5"
           pattern="(?:[01][0-9]|2[0-3]):[0-5][0-9]"
           placeholder="17:30"
           title="Enter time in 24-hour format HH:MM"
           required
           style="max-width:300px;"
           value="<?php echo dialup_escape(substr($groupSettings['end_time'], 0, 5)); ?>">
</div> -->

<?php
$dialupWeekdays = [
    1 => 'Monday',
    2 => 'Tuesday',
    3 => 'Wednesday',
    4 => 'Thursday',
    5 => 'Friday',
    6 => 'Saturday',
    7 => 'Sunday'
];
?>

<?php foreach ([
    'start_day' => 'Start Day',
    'end_day' => 'End Day'
] as $dayField => $dayLabel): ?>

    <div class="form-group">
        <label for="dialup_<?php echo dialup_escape($dayField); ?>">
            <?php echo dialup_escape($dayLabel); ?>
        </label>

        <select class="form-control"
                id="dialup_<?php echo dialup_escape($dayField); ?>"
                name="<?php echo dialup_escape($dayField); ?>"
                style="max-width:300px;"
                required>

            <?php foreach ($dialupWeekdays as $dayNumber => $dayName): ?>
                <option value="<?php echo $dayNumber; ?>"
                    <?php echo (int)$groupSettings[$dayField] === $dayNumber ? 'selected' : ''; ?>>
                    <?php echo dialup_escape($dayName); ?>
                </option>
            <?php endforeach; ?>

        </select>
    </div>

<?php endforeach; ?>

<?php
$startParts = explode(':', $groupSettings['start_time']);
$endParts = explode(':', $groupSettings['end_time']);
?>

<?php foreach ([
    'start' => ['Start Time', $startParts],
    'end'   => ['End Time', $endParts]
] as $timeType => $timeConfig): ?>

    <div class="form-group">
        <label>
            <?php echo dialup_escape($timeConfig[0]); ?>
        </label>

        <div style="display:flex; align-items:center; gap:8px;">

            <select class="form-control"
                    id="dialup_<?php echo $timeType; ?>_hour"
                    style="width:90px;">

                <?php for ($h = 0; $h < 24; $h++): ?>
                    <?php $hour = sprintf('%02d', $h); ?>

                    <option value="<?php echo $hour; ?>"
                        <?php echo $hour === $timeConfig[1][0] ? 'selected' : ''; ?>>
                        <?php echo $hour; ?>
                    </option>
                <?php endfor; ?>

            </select>

            <strong>:</strong>

            <select class="form-control"
                    id="dialup_<?php echo $timeType; ?>_minute"
                    style="width:90px;">

                <?php for ($m = 0; $m < 60; $m++): ?>
                    <?php $minute = sprintf('%02d', $m); ?>

                    <option value="<?php echo $minute; ?>"
                        <?php echo $minute === $timeConfig[1][1] ? 'selected' : ''; ?>>
                        <?php echo $minute; ?>
                    </option>
                <?php endfor; ?>

            </select>

            <input type="hidden"
                   id="dialup_<?php echo $timeType; ?>_time"
                   name="<?php echo $timeType; ?>_time"
                   value="<?php echo dialup_escape(substr(
                       $groupSettings[$timeType . '_time'], 0, 5
                   )); ?>">

        </div>
    </div>

<?php endforeach; ?>

<script>
(function () {
    function updateTime(type) {
        var hour = document.getElementById('dialup_' + type + '_hour');
        var minute = document.getElementById('dialup_' + type + '_minute');
        var hidden = document.getElementById('dialup_' + type + '_time');

        if (hour && minute && hidden) {
            hidden.value = hour.value + ':' + minute.value;
        }
    }

    ['start', 'end'].forEach(function (type) {
        var hour = document.getElementById('dialup_' + type + '_hour');
        var minute = document.getElementById('dialup_' + type + '_minute');

        hour.addEventListener('change', function () {
            updateTime(type);
        });

        minute.addEventListener('change', function () {
            updateTime(type);
        });

        updateTime(type);
    });
})();
</script>

    <button type="submit" class="btn btn-primary">
        Save Settings
    </button>
</form>

<hr>

        <table class="table table-striped table-bordered">
            <thead>
                <tr>
                    <th>Parameter</th>
                    <th>Value</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>Group</td>
                    <td><?php echo dialup_escape($groupSettings['group_id']); ?></td>
                </tr>

                <tr>
                    <td>Dial Up Status</td>
                    <td>
                        <?php if ((int)$groupSettings['enabled'] === 1): ?>
                            <span class="label label-success">ON</span>
                        <?php else: ?>
                            <span class="label label-default">OFF</span>
                        <?php endif; ?>
                    </td>
                </tr>

                <tr>
                    <td>Max Attempts Per Day</td>
                    <td><?php echo dialup_escape($groupSettings['max_attempts_per_day']); ?></td>
                </tr>

                <tr>
                    <td>Retry At End Of List</td>
                    <td><?php echo (int)$groupSettings['retry_at_end'] === 1 ? 'Yes' : 'No'; ?></td>
                </tr>

                <tr>
                    <td>Operator Wrap-Up</td>
                    <td><?php echo dialup_escape($groupSettings['wrapup_seconds']); ?> seconds</td>
                </tr>
                <tr>
                    <td>Start Day</td>
                    <td><?php echo dialup_escape($dialupWeekdays[(int)$groupSettings['start_day']] ?? 'Unknown'); ?></td>
                </tr>

                <tr>
                    <td>End Day</td>
                    <td><?php echo dialup_escape($dialupWeekdays[(int)$groupSettings['end_day']] ?? 'Unknown'); ?></td>
                </tr>

                <tr>
                    <td>Start Time</td>
                    <td><?php echo dialup_escape(substr($groupSettings['start_time'], 0, 5)); ?></td>
                </tr>

                <tr>
                    <td>End Time</td>
                    <td><?php echo dialup_escape(substr($groupSettings['end_time'], 0, 5)); ?></td>
                </tr>
                <tr>
                    <td>Last Updated</td>
                    <td><?php echo dialup_escape($groupSettings['updated_at']); ?></td>
                </tr>
            </tbody>
        </table>

        <hr>

        <h4>Queue Management</h4>

        <p>
            Remove this queue from Dial Up management.
            The FreePBX queue, operator settings and job history
            will be preserved.
        </p>

        <?php if ((int)$groupSettings['enabled'] === 0): ?>

            <form method="post"
                  action="config.php?display=dialup&amp;queue_id=<?php echo dialup_escape($queueId); ?>&amp;tab=settings"
                  onsubmit="return confirm('Remove queue <?php echo dialup_escape($queueId); ?> from Dial Up management?');">

                <input type="hidden"
                       name="dialup_action"
                       value="remove_queue">

                <input type="hidden"
                       name="queue_id"
                       value="<?php echo dialup_escape($queueId); ?>">

                <input type="hidden"
                       name="csrf_token"
                       value="<?php echo dialup_escape($_SESSION['dialup_csrf_token']); ?>">

                <button type="submit" class="btn btn-danger">
                    Remove Queue
                </button>
            </form>

        <?php else: ?>

            <div class="alert alert-warning">
                Disable Dial Up for this queue before removing it.
            </div>

        <?php endif; ?>

    <?php endif; ?>
    <?php endif; ?>
    <?php endif; // Queue selection ?>

<!-- DIALUP_QUEUE_ACL_SETTINGS_V02 -->
<!-- DIALUP_QUEUE_ACL_ADMIN_INTEGRATION_V01 -->
<?php if ($activeTab === 'settings' && $hasDialupControlAccess): ?>

    <?php
    $aclFeedback = $_SESSION['dialup_acl_feedback'] ?? null;
    unset($_SESSION['dialup_acl_feedback']);
    ?>

    <?php if (is_array($aclFeedback)): ?>
        <div class="alert alert-success">
            Queue permissions saved for
            <strong><?php echo dialup_escape(
                $aclFeedback['username'] ?? ''
            ); ?></strong>.
            Changed queues:
            <?php echo (int)(
                $aclFeedback['changed'] ?? 0
            ); ?>.
        </div>
    <?php endif; ?>

    <?php require '/opt/dialup/queue_permissions_admin_view_v01_staged.php'; ?>

    <?php if (
        isset($_GET['dialup_acl_user']) &&
        is_string($_GET['dialup_acl_user'])
    ): ?>
        <script>
        (function () {
            var panel = document.getElementById(
                'dialup-queue-permissions'
            );
            if (panel) panel.open = true;
        })();
        </script>
    <?php endif; ?>

<?php endif; ?>

</div>



</section>
<section id="dialup-layout-activity">
<!-- DIALUP_OPERATOR_ACTIVITY_INTEGRATION_V01 -->
<?php if ($activeTab === 'monitoring'): ?>
    <?php require '/opt/dialup/operator_activity_view_v04_pagination_staged.php'; ?>
<?php endif; ?>

</section>
</div>

<script>
/* DIALUP_FRONTEND_LAYOUT_REORDER_V02 */
(function () {
    'use strict';

    function applyDialupLayout() {
        var container = document.getElementById(
            'dialup-main-layout-v01'
        );

        if (!container) {
            return;
        }

        var order = [
            'dialup-layout-engine',
            'dialup-layout-live',
            'dialup-layout-tabs',
            'dialup-layout-jobs',
            'dialup-layout-activity',
            'dialup-layout-dispatch',
            'dialup-layout-imported'
        ];

        var sections = [];

        for (var i = 0; i < order.length; i++) {
            var section = document.getElementById(order[i]);

            if (!section) {
                container.setAttribute(
                    'data-layout-status',
                    'missing-' + order[i]
                );
                return;
            }

            if (section === container ||
                section.contains(container)) {
                container.setAttribute(
                    'data-layout-status',
                    'invalid-hierarchy'
                );
                return;
            }

            sections.push(section);
        }

        /*
         * Move existing DOM nodes, including any nested nodes,
         * without recreating forms or event handlers.
         */
        for (var j = 0; j < sections.length; j++) {
            container.appendChild(sections[j]);
        }

        container.setAttribute(
            'data-layout-status',
            'applied-v02'
        );
    }

    if (document.readyState === 'loading') {
        document.addEventListener(
            'DOMContentLoaded',
            applyDialupLayout
        );
    } else {
        applyDialupLayout();
    }
})();
</script>
<?php
// DIALUP_ENGINE_HISTORY_V01
$dialupHistoryRows = [];
$dialupHistoryError = false;
$dialupLastTimes = ['start' => null, 'stop' => null];

if ($hasDialupControlAccess) {
    try {
        $historyDb = FreePBX::Database();

        $stmt = $historyDb->query("
            SELECT
                DATE_FORMAT(created_at, '%d.%m.%Y %H:%i:%s') AS action_time,
                admin_username,
                action,
                status,
                details
            FROM asterisk.dialup_engine_action_log
            ORDER BY id DESC
            LIMIT 10
        ");

        $dialupHistoryRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $historyDb->query("
            SELECT
                action,
                DATE_FORMAT(MAX(created_at), '%d.%m.%Y %H:%i:%s') AS last_time
            FROM asterisk.dialup_engine_action_log
            WHERE action IN ('start', 'stop')
              AND status = 'success'
            GROUP BY action
        ");

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $dialupLastTimes[$row['action']] = $row['last_time'];
        }
    } catch (Throwable $e) {
        error_log('Dial Up Engine history: ' . $e->getMessage());
        $dialupHistoryError = true;
    }
}
?>

<?php if ($hasDialupControlAccess): ?>
<details id="dialup-engine-history"
         class="panel panel-default"
         style="margin-top:25px;margin-bottom:15px;margin-left:10px;margin-right:10px;">

    <summary style="
        padding:12px 16px;
        cursor:pointer;
        font-weight:600;
        font-size:13px;
        user-select:none;
    ">
        Engine Control History
        <span class="text-muted" style="font-weight:normal;">
            (Last 10 actions)
        </span>
    </summary>

    <div class="panel-body" style="border-top:1px solid #ddd;">

        <div class="text-muted"
             style="display:flex;gap:25px;flex-wrap:wrap;margin-bottom:15px;">

            <span>
                Last Start:
                <strong><?php echo dialup_escape($dialupLastTimes['start'] ?? '—'); ?></strong>
            </span>

            <span>
                Last Stop:
                <strong><?php echo dialup_escape($dialupLastTimes['stop'] ?? '—'); ?></strong>
            </span>

        </div>

        <?php if ($dialupHistoryError): ?>
            <div class="alert alert-warning">
                Unable to load engine control history.
            </div>
        <?php else: ?>

        <div class="table-responsive">
            <table class="table table-striped table-condensed table-bordered">
                <thead>
                    <tr>
                        <th>Date / Time</th>
                        <th>Administrator</th>
                        <th>Action</th>
                        <th>Result</th>
                        <th>Details</th>
                    </tr>
                </thead>
                <tbody>

                <?php foreach ($dialupHistoryRows as $entry): ?>
                    <?php
                    $status = (string)$entry['status'];
                    $statusClass = $status === 'success'
                        ? 'success'
                        : ($status === 'failed' ? 'danger' : 'warning');
                    ?>
                    <tr>
                        <td><?php echo dialup_escape($entry['action_time']); ?></td>
                        <td><?php echo dialup_escape($entry['admin_username']); ?></td>
                        <td><?php echo dialup_escape(ucfirst($entry['action'])); ?></td>
                        <td>
                            <span class="label label-<?php echo $statusClass; ?>">
                                <?php echo dialup_escape($status); ?>
                            </span>
                        </td>
                        <td><?php echo dialup_escape($entry['details'] ?? ''); ?></td>
                    </tr>
                <?php endforeach; ?>

                <?php if (!$dialupHistoryRows): ?>
                    <tr>
                        <td colspan="5" class="text-muted">
                            No control actions recorded yet.
                        </td>
                    </tr>
                <?php endif; ?>

                </tbody>
            </table>
        </div>

        <?php endif; ?>
    </div>
</details>

<script>
(function () {
    var history = document.getElementById('dialup-engine-history');

    if (!history) return;

    // Always start collapsed, including after page refresh.
    history.open = false;

    window.addEventListener('pageshow', function () {
        history.open = false;
    });
})();
</script>
<?php endif; ?>
