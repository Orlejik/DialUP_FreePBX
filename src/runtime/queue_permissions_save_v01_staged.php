<?php
// DIALUP_QUEUE_PERMISSIONS_SAVE_V01
//
// Staged function only.
// Must be invoked explicitly by an authenticated page.
// No automatic execution on include.
//
// The permissions and audit tables must already exist.
// All permission changes and audit records are transactional.

function dialupAclSaveV01(
    PDO $db,
    $admin,
    array $post,
    string $sessionToken
): array {

    // 1. FreePBX authentication and administrator authorization.
    if (
        !is_object($admin) ||
        !method_exists($admin, 'checkSection') ||
        !$admin->checkSection('dialup') ||
        !($admin->checkSection('*') || $admin->checkSection('dialup_admin'))
    ) {
        throw new RuntimeException(
            'Administrator permission required'
        );
    }

    $actor = $admin->username ?? null;

    if (
        !is_string($actor) ||
        $actor === '' ||
        strlen($actor) > 190
    ) {
        throw new RuntimeException(
            'Invalid administrator identity'
        );
    }

    // 2. Action and CSRF validation.
    if (
        ($post['dialup_acl_action'] ?? null) !== 'save'
    ) {
        throw new InvalidArgumentException(
            'Invalid ACL action'
        );
    }

    $submittedToken = $post['csrf_token'] ?? null;

    if (
        !is_string($submittedToken) ||
        strlen($sessionToken) < 32 ||
        !hash_equals($sessionToken, $submittedToken)
    ) {
        throw new RuntimeException(
            'Invalid CSRF token'
        );
    }

    // 3. Target user validation.
    $target = $post['acl_username'] ?? null;

    if (
        !is_string($target) ||
        $target === '' ||
        strlen($target) > 190
    ) {
        throw new InvalidArgumentException(
            'Invalid target username'
        );
    }

    $viewInput = $post['dialup_acl_view'] ?? [];
    $manageInput = $post['dialup_acl_manage'] ?? [];
    $addInput = $post['dialup_acl_add_number'] ?? [];
    $duplicateInput = $post['dialup_acl_add_duplicate'] ?? [];

    if (
        !is_array($viewInput) ||
        !is_array($manageInput) ||
        !is_array($addInput) ||
        !is_array($duplicateInput) ||
        count($viewInput) > 1000 ||
        count($manageInput) > 1000 ||
        count($addInput) > 1000 ||
        count($duplicateInput) > 1000
    ) {
        throw new InvalidArgumentException(
            'Invalid permission fields'
        );
    }

    // 4. Verify database and required permanent tables.
    if (
        $db->query('SELECT DATABASE()')->fetchColumn()
        !== 'asterisk'
    ) {
        throw new RuntimeException(
            'Unexpected database'
        );
    }

    if ($db->inTransaction()) {
        throw new RuntimeException(
            'Existing transaction detected'
        );
    }

    $tableCheck = $db->query("
        SELECT TABLE_NAME, ENGINE
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = 'asterisk'
          AND TABLE_NAME IN (
              'dialup_user_queue_permissions',
              'dialup_user_queue_permissions_audit'
          )
          AND TABLE_TYPE = 'BASE TABLE'
    ");

    $tables = [];

    foreach (
        $tableCheck->fetchAll(PDO::FETCH_ASSOC)
        as $table
    ) {
        $tables[$table['TABLE_NAME']] =
            strtoupper((string)$table['ENGINE']);
    }

    foreach ([
        'dialup_user_queue_permissions',
        'dialup_user_queue_permissions_audit'
    ] as $requiredTable) {

        if (
            !isset($tables[$requiredTable]) ||
            $tables[$requiredTable] !== 'INNODB'
        ) {
            throw new RuntimeException(
                'Required InnoDB ACL table unavailable'
            );
        }
    }

    // 5. Transaction protects both assignments and audit.
    $db->beginTransaction();

    try {
        // Lock target user to serialize concurrent saves
        // for the same account.
        $userStmt = $db->prepare("
            SELECT username, sections
            FROM ampusers
            WHERE username = ?
            LIMIT 1
            FOR UPDATE
        ");

        $userStmt->execute([$target]);

        $user = $userStmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$user ||
            (string)$user['username'] !== $target
        ) {
            throw new RuntimeException(
                'Target FreePBX user not found'
            );
        }

        $sections = array_map(
            'trim',
            explode(';', (string)$user['sections'])
        );

        // Existing administrators already have full access.
        // Only ordinary Dial Up users can receive assignments.
        if (
            !in_array('dialup', $sections, true) ||
            in_array('*', $sections, true)
        ) {
            throw new RuntimeException(
                'Target user is not eligible for queue ACL'
            );
        }

        // Read and lock all currently managed queues.
        $queueStmt = $db->query("
            SELECT queue_id
            FROM dialup_managed_queues
            WHERE is_managed = 1
            ORDER BY queue_id
            FOR UPDATE
        ");

        $managed = [];

        foreach (
            $queueStmt->fetchAll(PDO::FETCH_COLUMN)
            as $qid
        ) {
            $managed[(int)$qid] = true;
        }

        if (!$managed) {
            throw new RuntimeException(
                'No managed queues available'
            );
        }

        // Validate every submitted checkbox key and value.
        foreach (
            [
                'view' => $viewInput,
                'manage' => $manageInput,
                'add_number' => $addInput,
                'add_duplicate' => $duplicateInput
            ] as $permission => $input
        ) {
            foreach ($input as $key => $value) {
                $raw = (string)$key;

                if (
                    !preg_match(
                        '/^[1-9][0-9]{0,9}$/D',
                        $raw
                    ) ||
                    !isset($managed[(int)$raw]) ||
                    $value !== '1'
                ) {
                    throw new InvalidArgumentException(
                        'Invalid queue permission assignment'
                    );
                }
            }
        }

        // Load existing assignments while locked.
        $existingStmt = $db->prepare("
            SELECT
                queue_id,
                can_view_history,
                can_manage_jobs,
                can_add_number,
                can_add_duplicate
            FROM dialup_user_queue_permissions
            WHERE username = ?
            FOR UPDATE
        ");

        $existingStmt->execute([$target]);
        $existing = [];

        foreach ($existingStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existing[(int)$row['queue_id']] = $row;
        }

        $upsert = $db->prepare("
            INSERT INTO dialup_user_queue_permissions
                (
                    username,
                    queue_id,
                    can_view_history,
                    can_manage_jobs,
                    can_add_number,
                    can_add_duplicate,
                    created_at,
                    updated_at
                )
            VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
            ON DUPLICATE KEY UPDATE
                can_view_history = VALUES(can_view_history),
                can_manage_jobs = VALUES(can_manage_jobs),
                can_add_number = VALUES(can_add_number),
                can_add_duplicate = VALUES(can_add_duplicate),
                updated_at = NOW()
        ");

        $delete = $db->prepare("
            DELETE FROM dialup_user_queue_permissions
            WHERE username = ?
              AND queue_id = ?
        ");

        $auditInsert = $db->prepare("
            INSERT INTO dialup_user_queue_permissions_audit
                (
                    admin_username,
                    target_username,
                    queue_id,
                    old_view_history,
                    new_view_history,
                    old_manage_jobs,
                    new_manage_jobs,
                    old_add_number,
                    new_add_number,
                    old_add_duplicate,
                    new_add_duplicate,
                    changed_at
                )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");

        $changes = 0;

        foreach (array_keys($managed) as $qid) {
            $old = $existing[$qid] ?? [];

            $oldView = (int)($old['can_view_history'] ?? 0);
            $oldManage = (int)($old['can_manage_jobs'] ?? 0);
            $oldAdd = (int)($old['can_add_number'] ?? 0);
            $oldDuplicate = (int)($old['can_add_duplicate'] ?? 0);

            $newView = isset($viewInput[$qid]) ? 1 : 0;
            $newManage = isset($manageInput[$qid]) ? 1 : 0;
            $newAdd = isset($addInput[$qid]) ? 1 : 0;
            $newDuplicate = isset($duplicateInput[$qid]) ? 1 : 0;

            // Duplicate permission cannot exist independently.
            if ($newDuplicate === 1 && $newAdd !== 1) {
                throw new InvalidArgumentException(
                    'Add Duplicate requires Add Number for queue ' .
                    $qid
                );
            }

            if (
                $oldView === $newView &&
                $oldManage === $newManage &&
                $oldAdd === $newAdd &&
                $oldDuplicate === $newDuplicate
            ) {
                continue;
            }

            if (
                $newView === 0 &&
                $newManage === 0 &&
                $newAdd === 0 &&
                $newDuplicate === 0
            ) {
                $delete->execute([$target, $qid]);
            } else {
                $upsert->execute([
                    $target,
                    $qid,
                    $newView,
                    $newManage,
                    $newAdd,
                    $newDuplicate
                ]);
            }

            $auditInsert->execute([
                $actor,
                $target,
                $qid,
                $oldView,
                $newView,
                $oldManage,
                $newManage,
                $oldAdd,
                $newAdd,
                $oldDuplicate,
                $newDuplicate
            ]);

            $changes++;
        }
        $db->commit();

        return [
            'username' => $target,
            'changed_queues' => $changes
        ];

    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        throw $e;
    }
}
