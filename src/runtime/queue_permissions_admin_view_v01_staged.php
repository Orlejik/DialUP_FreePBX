<?php
// DIALUP_QUEUE_ACL_ADMIN_VIEW_V01
// Administrative view only.
// Requires separate server-side save handler.
// No database writes in this component.

if (
    !defined('FREEPBX_IS_AUTH') ||
    empty($hasDialupAccess) ||
    empty($hasDialupControlAccess) ||
    ($activeTab ?? null) !== 'settings'
) {
    return;
}

$aclUiError = null;
$aclTableReady = false;
$aclUsers = [];
$aclQueues = [];
$aclAssignments = [];
$aclSelectedUser = '';

try {
    $aclDb = FreePBX::Database();
    $aclDb->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    if ($aclDb->query('SELECT DATABASE()')->fetchColumn()
        !== 'asterisk') {
        throw new RuntimeException('Unexpected database');
    }

    // Load users from existing FreePBX accounts.
    // No passwords or credentials are selected.
    $aclUserRows = $aclDb->query("
        SELECT username, sections
        FROM ampusers
        ORDER BY username
        LIMIT 250
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($aclUserRows as $aclUser) {
        $username = (string)$aclUser['username'];
        $sections = explode(
            ';',
            (string)$aclUser['sections']
        );

        // Administrators already have full Dial Up access.
        if (in_array('*', $sections, true)) {
            continue;
        }

        // Only users with existing Dial Up module access.
        if (!in_array('dialup', $sections, true)) {
            continue;
        }

        $aclUsers[$username] = $username;
    }

    // Queue assignments are possible only for managed queues.
    $aclQueues = $aclDb->query("
        SELECT
            mq.queue_id,
            COALESCE(
                q.descr,
                '[Missing in FreePBX]'
            ) AS queue_name
        FROM dialup_managed_queues mq
        LEFT JOIN queues_config q
            ON q.extension =
               CAST(
                   mq.queue_id AS CHAR CHARACTER SET utf8mb4
               ) COLLATE utf8mb4_unicode_ci
        WHERE mq.is_managed = 1
        ORDER BY mq.queue_id
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Do not rely on an ACL table until deployed.
    $check = $aclDb->query("
        SELECT COUNT(*)
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'dialup_user_queue_permissions'
          AND TABLE_TYPE = 'BASE TABLE'
    ");

    $aclTableReady = (int)$check->fetchColumn() === 1;

    $requestedUser = $_GET['dialup_acl_user'] ?? '';

    if (!is_string($requestedUser)) {
        throw new InvalidArgumentException(
            'Invalid user selection'
        );
    }

    if ($requestedUser !== '') {
        if (!isset($aclUsers[$requestedUser])) {
            throw new InvalidArgumentException(
                'Selected user has no Dial Up access'
            );
        }

        $aclSelectedUser = $requestedUser;

    } elseif (!empty($aclUsers)) {
        $aclSelectedUser = (string)array_key_first($aclUsers);
    }

    if ($aclTableReady && $aclSelectedUser !== '') {
        $stmt = $aclDb->prepare("
            SELECT
                queue_id,
                can_view_history,
                can_manage_jobs,
                can_add_number,
                can_add_duplicate
            FROM dialup_user_queue_permissions
            WHERE username = ?
        ");

        $stmt->execute([$aclSelectedUser]);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $entry) {
            $aclAssignments[
                (int)$entry['queue_id']
            ] = $entry;
        }
    }

} catch (InvalidArgumentException $e) {
    $aclUiError = $e->getMessage();

} catch (Throwable $e) {
    error_log(
        'Dial Up ACL Admin UI: ' . $e->getMessage()
    );

    $aclUiError = 'Unable to load queue permissions.';
}
?>

<details id="dialup-queue-permissions"
         class="panel panel-default"
         style="margin-top:20px;margin-bottom:20px;">

    <summary style="padding:14px 16px;
                    cursor:pointer;
                    font-size:14px;
                    font-weight:600;">
        User Queue Permissions
        <small class="text-muted"
               style="font-weight:normal;">
            (Administrator only)
        </small>
    </summary>

    <div class="panel-body"
         style="border-top:1px solid #ddd;">

        <p class="text-muted">
            Assign permissions for each managed Dial Up queue.
            Full FreePBX administrators have automatic access.
        </p>

        <?php if ($aclUiError !== null): ?>

            <div class="alert alert-warning">
                <?php echo dialup_escape($aclUiError); ?>
            </div>

        <?php elseif (!$aclTableReady): ?>

            <div class="alert alert-info">
                Queue permissions are not activated yet.
                The database table has not been deployed.
                Current Dial Up permissions remain unchanged.
            </div>

        <?php elseif (empty($aclUsers)): ?>

            <div class="alert alert-info">
                No non-administrator Dial Up users found.
            </div>

        <?php else: ?>

            <form method="get"
                  action="config.php"
                  class="form-inline"
                  style="margin-bottom:18px;">

                <input type="hidden"
                       name="display"
                       value="dialup">

                <input type="hidden"
                       name="tab"
                       value="settings">

                <?php if (!empty($queueId)): ?>
                    <input type="hidden"
                           name="queue_id"
                           value="<?php echo dialup_escape(
                               $queueId
                           ); ?>">
                <?php endif; ?>

                <label for="dialup-acl-user">
                    FreePBX User:
                </label>

                <select id="dialup-acl-user"
                        name="dialup_acl_user"
                        class="form-control">

                    <?php foreach ($aclUsers as $username): ?>
                        <option
                            value="<?php echo dialup_escape(
                                $username
                            ); ?>"
                            <?php echo
                                $aclSelectedUser === $username
                                ? 'selected'
                                : '';
                            ?>>
                            <?php echo dialup_escape(
                                $username
                            ); ?>
                        </option>
                    <?php endforeach; ?>

                </select>

                <button type="submit"
                        class="btn btn-default">
                    Load Permissions
                </button>

            </form>

            <form method="post"
                  action="config.php?display=dialup&amp;tab=settings">

                <input type="hidden"
                       name="dialup_acl_action"
                       value="save">

                <input type="hidden"
                       name="acl_username"
                       value="<?php echo dialup_escape(
                           $aclSelectedUser
                       ); ?>">

                <input type="hidden"
                       name="csrf_token"
                       value="<?php echo dialup_escape(
                           $_SESSION['dialup_csrf_token']
                       ); ?>">

                <?php if (!empty($queueId)): ?>
                    <input type="hidden"
                           name="queue_id"
                           value="<?php echo dialup_escape(
                               $queueId
                           ); ?>">
                <?php endif; ?>

                <div class="table-responsive">
                    <table class="table table-bordered
                                  table-striped">

                        <thead>
                            <tr>
                                <th rowspan="2">Queue</th>
                                <th rowspan="2">Queue Name</th>
                                <th rowspan="2" class="text-center">
                                    View History
                                </th>
                                <th rowspan="2" class="text-center">
                                    Manage Jobs
                                </th>
                                <th colspan="2" class="text-center">
                                    Add Number
                                </th>
                            </tr>
                            <tr>
                                <th class="text-center">Normal</th>
                                <th class="text-center">Duplicate</th>
                            </tr>
                        </thead>

                        <tbody>
                        <?php foreach ($aclQueues as $queue): ?>
                            <?php
                            $qid = (int)$queue['queue_id'];

                            $assigned =
                                $aclAssignments[$qid] ?? [];

                            $canView = (int)(
                                $assigned['can_view_history'] ?? 0
                            ) === 1;

                            $canManage = (int)(
                                $assigned['can_manage_jobs'] ?? 0
                            ) === 1;

                            $canAddNumber = (int)(
                                $assigned['can_add_number'] ?? 0
                            ) === 1;

                            $canAddDuplicate = (int)(
                                $assigned['can_add_duplicate'] ?? 0
                            ) === 1;
                            ?>

                            <tr>
                                <td>
                                    <strong><?php echo $qid; ?></strong>
                                </td>

                                <td><?php echo dialup_escape(
                                    $queue['queue_name']
                                ); ?></td>

                                <td class="text-center">
                                    <input type="checkbox"
                                           name="dialup_acl_view[<?php
                                               echo $qid;
                                           ?>]"
                                           value="1"
                                           <?php echo $canView
                                               ? 'checked'
                                               : ''; ?>>
                                </td>

                                <td class="text-center">
                                    <input type="checkbox"
                                           name="dialup_acl_manage[<?php
                                               echo $qid;
                                           ?>]"
                                           value="1"
                                           <?php echo $canManage
                                               ? 'checked'
                                               : ''; ?>>
                                </td>

                                <td class="text-center">
                                    <input type="checkbox"
                                           name="dialup_acl_add_number[<?php
                                               echo $qid;
                                           ?>]"
                                           value="1"
                                           <?php echo $canAddNumber
                                               ? 'checked'
                                               : ''; ?>>
                                </td>

                                <td class="text-center">
                                    <input type="checkbox"
                                           name="dialup_acl_add_duplicate[<?php
                                               echo $qid;
                                           ?>]"
                                           value="1"
                                           <?php echo $canAddDuplicate
                                               ? 'checked'
                                               : ''; ?>>
                                </td>
                            </tr>

                        <?php endforeach; ?>
                        </tbody>

                    </table>
                </div>

                <p class="text-muted"
                   style="font-size:12px;">
                    Unchecked permissions are denied.
                    Add Duplicate requires Add Number.
                    Duplicate insertion is permitted only when
                    Dial Up Group Status is OFF for that queue.
                    Only currently managed queues are listed.
                    Changes require administrative approval
                    and server-side validation.
                </p>

                <button type="submit"
                        class="btn btn-primary">
                    Save Permissions
                </button>

            </form>

        <?php endif; ?>
    </div>
</details>
