<?php
// DIALUP_OPERATOR_ACTIVITY_VIEW_V03_ACL
// Read-only history view. Included from authenticated Dial Up page.

if (!defined('FREEPBX_IS_AUTH') || empty($hasDialupAccess)) {
    return;
}

$historyGet = static function (string $key): string {
    $value = $_GET['dialup_history_' . $key] ?? '';
    return is_string($value) ? trim($value) : '';
};

$historyFilters = [
    'queue' => $historyGet('queue'),
    'extension' => $historyGet('extension'),
    'phone' => $historyGet('phone'),
    'result' => $historyGet('result'),
    'from' => $historyGet('from'),
    'to' => $historyGet('to')
];

$historyActive = false;
foreach ($historyFilters as $value) {
    if ($value !== '') {
        $historyActive = true;
        break;
    }
}

$historyRows = [];
$historyError = null;
$historyAllowedQueues = [];
$historyVisibleQueues = [];

require_once '/opt/dialup/queue_permissions_v01_staged.php';

try {
    $f = $historyFilters;

    if ($f['queue'] !== '' &&
        !preg_match('/^[0-9]{1,10}$/D', $f['queue'])) {
        throw new InvalidArgumentException('Invalid queue filter');
    }

    if ($f['extension'] !== '' &&
        !preg_match('/^[a-zA-Z0-9_.-]{1,20}$/D', $f['extension'])) {
        throw new InvalidArgumentException('Invalid operator filter');
    }

    if ($f['phone'] !== '' &&
        !preg_match('/^\+?[0-9]{3,32}$/D', $f['phone'])) {
        throw new InvalidArgumentException(
            'Phone search must contain at least 3 digits'
        );
    }

    $allowedResults = [
        '', 'completed', 'no_answer', 'busy',
        'agent_no_answer', 'failed',
        'reservation_test_cancelled'
    ];

    if (!in_array($f['result'], $allowedResults, true)) {
        throw new InvalidArgumentException('Invalid result filter');
    }

    foreach (['from', 'to'] as $key) {
        if ($f[$key] === '') {
            continue;
        }

        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $f[$key]
        );

        if (!$date || $date->format('Y-m-d') !== $f[$key]) {
            throw new InvalidArgumentException('Invalid date filter');
        }
    }

    if ($f['from'] !== '' && $f['to'] !== '' &&
        $f['from'] > $f['to']) {
        throw new InvalidArgumentException('Invalid date range');
    }

    $conditions = ['1=1'];
    $params = [];

    if ($f['queue'] !== '') {
        $conditions[] = 'c.queue_id = :queue';
        $params[':queue'] = $f['queue'];
    }

    if ($f['extension'] !== '') {
        $conditions[] = 'c.extension = :extension';
        $params[':extension'] = $f['extension'];
    }

    if ($f['phone'] !== '') {
        $conditions[] = 'j.phone LIKE :phone';
        $params[':phone'] = '%' . $f['phone'] . '%';
    }

    if ($f['result'] !== '') {
        $conditions[] = 'c.result = :result';
        $params[':result'] = $f['result'];
    }

    if ($f['from'] !== '') {
        $conditions[] = 'c.started_at >= :date_from';
        $params[':date_from'] = $f['from'] . ' 00:00:00';
    }

    if ($f['to'] !== '') {
        $conditions[] = 'c.started_at < :date_to';
        $toDate = new DateTimeImmutable($f['to']);
        $params[':date_to'] = $toDate
            ->modify('+1 day')
            ->format('Y-m-d 00:00:00');
    }

    $historyDb = FreePBX::Database();
    $historyDb->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    if ($historyDb->query('SELECT DATABASE()')->fetchColumn()
        !== 'asterisk') {
        throw new RuntimeException('Unexpected database');
    }

    // DIALUP_HISTORY_QUEUE_ACL_V01
    // Queue permissions are enforced for every history query,
    // regardless of which filter the browser submitted.

    $historyAllowedQueues = dialupAclV01AllowedQueues(
        $historyDb,
        $admin,
        'view_history'
    );

    $historyAllowedQueues = array_values(array_unique(
        array_map('intval', $historyAllowedQueues)
    ));

    foreach ($managedQueues as $managedQueue) {
        $managedId = (int)$managedQueue['queue_id'];

        if (in_array($managedId, $historyAllowedQueues, true)) {
            $historyVisibleQueues[] = $managedQueue;
        }
    }

    // Reject attempts to request a queue outside the ACL.
    if (
        $f['queue'] !== '' &&
        !in_array(
            (int)$f['queue'],
            $historyAllowedQueues,
            true
        )
    ) {
        throw new InvalidArgumentException(
            'Selected queue is not available'
        );
    }

    // The ACL filter is mandatory, including when the user
    // selects "All queues" or does not submit a filter.
    if (empty($historyAllowedQueues)) {
        $conditions[] = '1 = 0';
    } else {
        $conditions[] = 'c.queue_id IN (' .
            implode(',', $historyAllowedQueues) .
            ')';
    }

    $sql = "
        SELECT
            c.id,
            c.job_id,
            c.queue_id,
            c.extension,
            u.name AS operator_name,
            c.status,
            c.result,
            c.started_at,
            c.connected_at,
            c.ended_at,
            j.phone,
            CASE
                WHEN c.connected_at IS NOT NULL
                 AND c.ended_at IS NOT NULL
                 AND c.ended_at >= c.connected_at
                THEN TIMESTAMPDIFF(
                    SECOND, c.connected_at, c.ended_at
                )
                ELSE NULL
            END AS talk_seconds
        FROM asterisk.dialup_calls c
        LEFT JOIN asterisk.dialup_jobs j
            ON j.id = c.job_id
        LEFT JOIN asterisk.users u
            ON u.extension COLLATE utf8mb4_unicode_ci
             = c.extension COLLATE utf8mb4_unicode_ci
        WHERE " . implode(' AND ', $conditions) . "
        ORDER BY c.id DESC
        LIMIT 100
    ";

    $stmt = $historyDb->prepare($sql);
    $stmt->execute($params);

    $historyRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (InvalidArgumentException $e) {
    $historyError = $e->getMessage();
} catch (Throwable $e) {
    error_log('Dial Up Operator Activity: query failed');
    $historyError = 'Unable to load call history.';
}
?>

<details id="dialup-operator-activity"
         class="panel panel-default"
         style="margin-top:20px;margin-bottom:20px;"
         <?php echo $historyActive ? 'open' : ''; ?>>

    <summary style="padding:13px 16px;cursor:pointer;
                    font-size:14px;font-weight:600;">
        Operator Activity / Call History
        <small class="text-muted" style="font-weight:normal;">
            (Latest 100 matching calls)
        </small>
    </summary>

    <div class="panel-body" style="border-top:1px solid #ddd;">

        <form method="get" action="config.php"
              class="form-inline"
              style="margin-bottom:15px;">

            <input type="hidden" name="display" value="dialup">
            <input type="hidden" name="tab"
                   value="<?php echo dialup_escape(
                       $activeTab ?? 'monitoring'
                   ); ?>">

            <?php if (!empty($queueId)): ?>
                <input type="hidden" name="queue_id"
                       value="<?php echo dialup_escape($queueId); ?>">
            <?php endif; ?>

            <select name="dialup_history_queue"
                    class="form-control"
                    aria-label="Call queue">
                <option value="">All queues</option>
                <?php foreach ($historyVisibleQueues as $queue): ?>
                    <?php $q = (string)$queue['queue_id']; ?>
                    <option value="<?php echo dialup_escape($q); ?>"
                        <?php echo $historyFilters['queue'] === $q
                            ? 'selected' : ''; ?>>
                        <?php echo dialup_escape($q); ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <input type="text"
                   class="form-control"
                   name="dialup_history_extension"
                   maxlength="20"
                   placeholder="Operator extension"
                   value="<?php echo dialup_escape(
                       $historyFilters['extension']
                   ); ?>">

            <input type="text"
                   class="form-control"
                   name="dialup_history_phone"
                   maxlength="32"
                   placeholder="Phone (min. 3 digits)"
                   value="<?php echo dialup_escape(
                       $historyFilters['phone']
                   ); ?>">

            <select name="dialup_history_result"
                    class="form-control"
                    aria-label="Call result">
                <?php
                $resultOptions = [
                    '' => 'All results',
                    'completed' => 'Completed',
                    'no_answer' => 'No answer',
                    'busy' => 'Busy',
                    'agent_no_answer' => 'Agent no answer',
                    'failed' => 'Failed',
                    'reservation_test_cancelled' => 'Test cancelled'
                ];
                ?>
                <?php foreach ($resultOptions as $value => $label): ?>
                    <option value="<?php echo dialup_escape($value); ?>"
                        <?php echo $historyFilters['result'] === $value
                            ? 'selected' : ''; ?>>
                        <?php echo dialup_escape($label); ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <input type="date"
                   class="form-control"
                   name="dialup_history_from"
                   aria-label="From date"
                   value="<?php echo dialup_escape(
                       $historyFilters['from']
                   ); ?>">

            <input type="date"
                   class="form-control"
                   name="dialup_history_to"
                   aria-label="To date"
                   value="<?php echo dialup_escape(
                       $historyFilters['to']
                   ); ?>">

            <button type="submit" class="btn btn-primary">
                Search
            </button>

        </form>

        <?php if (
            $historyError === null &&
            empty($historyAllowedQueues)
        ): ?>
            <div class="alert alert-info">
                No call history permissions are assigned
                for your account.
            </div>
        <?php endif; ?>

        <?php if ($historyError !== null): ?>
            <div class="alert alert-warning">
                <?php echo dialup_escape($historyError); ?>
            </div>
        <?php else: ?>

            <?php
            $activityTotal = count($historyRows);
            $activityCompleted = 0;
            $activityVerified = 0;
            $activityTalkSeconds = 0;

            foreach ($historyRows as $activityCall) {
                if ($activityCall['result'] === 'completed') {
                    $activityCompleted++;

                    if (
                        $activityCall['connected_at'] !== null &&
                        $activityCall['ended_at'] !== null &&
                        $activityCall['talk_seconds'] !== null
                    ) {
                        $activityVerified++;
                        $activityTalkSeconds += max(
                            0,
                            (int)$activityCall['talk_seconds']
                        );
                    }
                }
            }

            $activityTalkFormatted = sprintf(
                '%02d:%02d:%02d',
                intdiv($activityTalkSeconds, 3600),
                intdiv($activityTalkSeconds % 3600, 60),
                $activityTalkSeconds % 60
            );

            $activityMetrics = [
                'Attempts shown' => $activityTotal,
                'Completed' => $activityCompleted,
                'Verified connections' => $activityVerified,
                'Total talk time' => $activityTalkFormatted
            ];
            ?>

            <div class="row" style="margin-bottom:12px;">
                <?php foreach ($activityMetrics as $metric => $value): ?>
                    <div class="col-sm-3" style="margin-bottom:6px;">
                        <div style="padding:10px 12px;
                                    border:1px solid #ddd;
                                    border-radius:4px;">
                            <div class="text-muted"
                                 style="font-size:12px;">
                                <?php echo dialup_escape($metric); ?>
                            </div>
                            <strong style="font-size:19px;">
                                <?php echo dialup_escape($value); ?>
                            </strong>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <p class="text-muted" style="font-size:11px;">
                Statistics cover displayed calls only (maximum 100).
                Verified connections require both connection
                and end timestamps.
            </p>

            <div class="table-responsive">
                <table class="table table-striped table-bordered
                              table-condensed">
                    <thead>
                        <tr>
                            <th>Call ID</th>
                            <th>Started</th>
                            <th>Queue</th>
                            <th>Operator</th>
                            <th>Phone</th>
                            <th>Job ID</th>
                            <th>Result</th>
                            <th>Talk Time</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$historyRows): ?>
                            <tr>
                                <td colspan="8" class="text-center">
                                    No calls found.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($historyRows as $call): ?>
                                <?php
                                $seconds = $call['talk_seconds'];
                                $talkTime = '-';

                                if ($seconds !== null && (int)$seconds >= 0) {
                                    $seconds = (int)$seconds;
                                    $talkTime = sprintf(
                                        '%02d:%02d',
                                        intdiv($seconds, 60),
                                        $seconds % 60
                                    );
                                }
                                ?>
                                <tr>
                                    <td><?php echo (int)$call['id']; ?></td>
                                    <td><?php echo dialup_escape(
                                        $call['started_at'] ?? '-'
                                    ); ?></td>
                                    <td><?php echo (int)$call['queue_id']; ?></td>
                                    <td>
                                        <?php
                                        $operatorName = trim((string)(
                                            $call['operator_name'] ?? ''
                                        ));
                                        ?>
                                        <strong><?php echo dialup_escape(
                                            $operatorName !== ''
                                                ? $operatorName
                                                : 'Unknown operator'
                                        ); ?></strong>
                                        <div class="text-muted"
                                             style="font-size:11px;">
                                            Ext. <?php echo dialup_escape(
                                                $call['extension'] ?? '-'
                                            ); ?>
                                        </div>
                                    </td>
                                    <td><?php echo dialup_escape(
                                        $call['phone'] ?? '-'
                                    ); ?></td>
                                    <td><?php echo (int)$call['job_id']; ?></td>
                                    <td>
                                        <?php
                                        $resultCode = (string)(
                                            $call['result'] ?? ''
                                        );

                                        $resultLabels = [
                                            'completed' => 'Completed',
                                            'no_answer' => 'Client No Answer',
                                            'busy' => 'Busy',
                                            'agent_no_answer' => 'Agent No Answer',
                                            'failed' => 'Failed',
                                            'reservation_test_cancelled' =>
                                                'Test Cancelled'
                                        ];

                                        $resultLabel =
                                            $resultLabels[$resultCode] ??
                                            ($resultCode === ''
                                                ? 'In Progress'
                                                : ucwords(str_replace(
                                                    '_', ' ', $resultCode
                                                )));

                                        $resultClass = 'label-default';

                                        if ($resultCode === 'completed') {
                                            $resultClass = 'label-success';
                                        } elseif ($resultCode === 'busy') {
                                            $resultClass = 'label-warning';
                                        }
                                        ?>
                                        <span class="label <?php
                                            echo $resultClass;
                                        ?>">
                                            <?php echo dialup_escape(
                                                $resultLabel
                                            ); ?>
                                        </span>
                                        <?php if (
                                            $resultCode === 'completed' &&
                                            empty($call['connected_at'])
                                        ): ?>
                                            <div class="text-muted"
                                                 style="font-size:11px;">
                                                Connection time unavailable
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo dialup_escape(
                                        $talkTime
                                    ); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <p class="text-muted" style="font-size:12px;">
                Showing up to 100 latest matching calls.
                Talk Time is calculated only when the operator
                was connected to the client.
                Each call attempt is shown separately.
            </p>

        <?php endif; ?>
    </div>
</details>
