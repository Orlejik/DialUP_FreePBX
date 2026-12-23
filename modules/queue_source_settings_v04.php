<?php
// DIALUP_QUEUE_SOURCE_SETTINGS_V01
// PHP 7.4. Full FTP URI stored encrypted.
// Never log submitted FTP URIs or passwords.

require_once __DIR__ . '/queue_source_crypto_v03.php';

function dialupQueueSourceHandlePost(
    $admin,
    bool $canControl,
    $selectedQueue
): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' ||
        !isset($_POST['dialup_ftp_source_save'])) {
        return;
    }

    if (!$canControl) {
        http_response_code(403);
        exit('FTP source administration denied');
    }

    $csrf = $_POST['csrf_token'] ?? null;

    if (!is_string($csrf) ||
        !isset($_SESSION['dialup_csrf_token']) ||
        !hash_equals($_SESSION['dialup_csrf_token'], $csrf)) {
        http_response_code(403);
        exit('Invalid CSRF token');
    }

    $rawQueue = $_POST['source_queue_id'] ?? null;

    if (!is_string($rawQueue) ||
        !preg_match('/^[0-9]{2,10}$/D', $rawQueue) ||
        $selectedQueue === null ||
        (string)$selectedQueue !== $rawQueue) {
        http_response_code(400);
        exit('Invalid selected queue');
    }

    $queueId = (int)$rawQueue;
    $db = null;

    try {
        $uri = $_POST['source_uri'] ?? null;
        $period = $_POST['source_period'] ?? null;
        $delete = $_POST['source_delete'] ?? null;
        $enabled = $_POST['source_enabled'] ?? null;

        if (!is_string($uri) ||
            !is_string($period) ||
            !preg_match('/^[0-9]{2,5}$/D', $period) ||
            (int)$period < 60 ||
            (int)$period > 86400 ||
            (int)$period % 60 !== 0 ||
            !is_string($delete) ||
            !in_array($delete, ['0', '1'], true) ||
            !is_string($enabled) ||
            !in_array($enabled, ['0', '1'], true)) {
            throw new RuntimeException(
                'Invalid FTP source settings'
            );
        }

        $uri = trim($uri);
        $db = FreePBX::Database();

        if ($db->query('SELECT DATABASE()')->fetchColumn()
            !== 'asterisk') {
            throw new RuntimeException('Unexpected database');
        }

        $db->exec('SET SESSION innodb_lock_wait_timeout = 3');
        $db->beginTransaction();

        $stmt = $db->prepare(
            'SELECT mq.queue_id
             FROM dialup_managed_queues mq
             INNER JOIN dialup_group_settings gs
                ON gs.group_id = mq.queue_id
             WHERE mq.queue_id = ?
               AND mq.is_managed = 1
             FOR UPDATE'
        );

        $stmt->execute([$queueId]);

        if (!$stmt->fetchColumn()) {
            throw new RuntimeException(
                'Queue is not managed by Dial Up'
            );
        }

        if (!function_exists('dialupAclV01CanAccessQueue') ||
            !dialupAclV01CanAccessQueue(
                $db,
                $admin,
                $queueId,
                'manage_jobs'
            )) {
            throw new RuntimeException(
                'No permission to manage this queue'
            );
        }

        $stmt = $db->prepare(
            'SELECT queue_id, uri_ciphertext, uri_display
             FROM dialup_queue_sources
             WHERE queue_id = ?
             FOR UPDATE'
        );

        $stmt->execute([$queueId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        $uriChanged = false;

        if ($uri !== '') {
            $parsed = dialupQueueSourceParseUri($uri);
            if ($parsed["folder_queue_id"] !== $queueId) {
                throw new RuntimeException(
                    "FTP folder does not match selected queue"
                );
            }

            $uri = $parsed['normalized_uri'];

            $ciphertext = dialupQueueSourceEncrypt(
                $uri,
                $queueId,
                '/etc/dialup/queue_source.key'
            );

            $display = $parsed['display'];
            $uriChanged = true;

        } elseif ($existing) {
            // Empty input means keep the existing encrypted URI.
            $ciphertext = $existing['uri_ciphertext'];
            $display = $existing['uri_display'];

        } else {
            throw new RuntimeException(
                'FTP source URI is required'
            );
        }

        // Do not configure the same visible endpoint
        // for multiple managed queues.
        $stmt = $db->prepare(
            'SELECT queue_id
             FROM dialup_queue_sources
             WHERE uri_display = ?
               AND queue_id <> ?
             LIMIT 1'
        );

        $stmt->execute([$display, $queueId]);

        if ($stmt->fetchColumn()) {
            throw new RuntimeException(
                'FTP source endpoint belongs to another queue'
            );
        }

        $username = (string)$admin->username;

        if ($existing) {
            $stmt = $db->prepare(
                'UPDATE dialup_queue_sources
                 SET uri_ciphertext = ?,
                     uri_display = ?,
                     update_period_seconds = ?,
                     delete_after_import = ?,
                     enabled = ?,
                     updated_by = ?,
                     updated_at = NOW()
                 WHERE queue_id = ?'
            );

            $stmt->execute([
                $ciphertext,
                $display,
                (int)$period,
                (int)$delete,
                (int)$enabled,
                $username,
                $queueId
            ]);

            if ($uriChanged) {
                $stmt = $db->prepare(
                    'UPDATE dialup_queue_sources
                     SET last_checked_at = NULL,
                         last_imported_at = NULL,
                         last_deleted_at = NULL,
                         last_error_code = NULL
                     WHERE queue_id = ?'
                );

                $stmt->execute([$queueId]);
            }

        } else {
            // Use explicitly selected FTP import state.
            $stmt = $db->prepare(
                'INSERT INTO dialup_queue_sources
                    (queue_id, enabled, uri_ciphertext,
                     uri_display, update_period_seconds,
                     delete_after_import, updated_by,
                     updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
            );

            $stmt->execute([
                $queueId,
                (int)$enabled,
                $ciphertext,
                $display,
                (int)$period,
                (int)$delete,
                $username
            ]);
        }

        $stmt = $db->prepare(
            'INSERT INTO dialup_queue_source_events
                (queue_id, source_key, action,
                 result, error_code, created_at)
             VALUES (?, NULL, ?, ?, NULL, NOW())'
        );

        $stmt->execute([
            $queueId,
            'config_save',
            'success'
        ]);

        $db->commit();

        $_SESSION['dialup_flash'] = [
            'type' => 'success',
            'text' => 'FTP folder configuration saved for Queue ' .
                $queueId . '. FTP Import: ' .
                ((int)$enabled === 1 ? 'Enabled' : 'Disabled') . '.'
        ];

    } catch (Throwable $e) {
        if ($db instanceof PDO && $db->inTransaction()) {
            $db->rollBack();
        }

        // Do not log exceptions containing URI or credentials.
        error_log(
            'Dial Up FTP source save failed: ' .
            get_class($e)
        );

        $_SESSION['dialup_flash'] = [
            'type' => 'danger',
            'text' => ($e instanceof RuntimeException ||
                 $e instanceof InvalidArgumentException) &&
                !($e instanceof PDOException)
                ? $e->getMessage()
                : 'Unable to save FTP source settings'
        ];
    }

    header(
        'Location: config.php?display=dialup' .
        '&tab=settings&queue_id=' . $queueId .
        '#dialup-ftp-source',
        true,
        303
    );

    exit;
}

function dialupQueueSourceRender(
    $queueId,
    $admin,
    bool $canControl
): void {
    if (!$canControl || $queueId === null) {
        return;
    }

    $queueId = (int)$queueId;

    try {
        $db = FreePBX::Database();

        if (!dialupAclV01CanAccessQueue(
            $db,
            $admin,
            $queueId,
            'manage_jobs'
        )) {
            return;
        }

        $stmt = $db->prepare(
            'SELECT enabled, uri_display,
                    update_period_seconds,
                    delete_after_import,
                    last_checked_at,
                    last_imported_at,
                    last_deleted_at,
                    last_error_code
             FROM dialup_queue_sources
             WHERE queue_id = ?'
        );

        $stmt->execute([$queueId]);
        $source = $stmt->fetch(PDO::FETCH_ASSOC);

    } catch (Throwable $e) {
        echo '<div class="alert alert-warning">' .
             'Unable to load FTP source settings.' .
             '</div>';
        return;
    }

    $escape = function ($value): string {
        return htmlspecialchars(
            (string)$value,
            ENT_QUOTES,
            'UTF-8'
        );
    };

    $period = $source
        ? (int)$source['update_period_seconds']
        : 360;

    $delete = $source
        ? (int)$source['delete_after_import']
        : 0;

    $enabled = $source
        ? (int)$source['enabled']
        : 0;

    $display = $source
        ? (string)$source['uri_display']
        : '';

    $csrf = $_SESSION['dialup_csrf_token'] ?? '';

    ?>
    <div id="dialup-ftp-source"
         style="border:1px solid #d5dfdb;
                border-radius:6px;
                padding:16px;
                margin:18px 0;
                background:#fff;">

        <h4 style="margin-top:0;">
            <i class="fa fa-cloud-download"></i>
            FTP Import Settings — Queue <?php
                echo $queueId;
            ?>
        </h4>

        <p class="help-block">
            Configure the FTP folder for this queue.
            Credentials are encrypted in the database.
        </p>

        <?php if ($display === ''): ?>
            <div class="alert alert-warning">
                <strong>Configuration status:</strong>
                Not configured.
            </div>
        <?php endif; ?>

        <?php if ($display !== ''): ?>
            <div class="alert alert-info"
                 style="overflow-wrap:anywhere;">
                <strong>Configured FTP Folder:</strong>
                <?php echo $escape($display); ?>
            </div>
        <?php endif; ?>

        <form method="post"
              action="config.php?display=dialup&amp;tab=settings&amp;queue_id=<?php echo $queueId; ?>"
              autocomplete="off">

            <input type="hidden"
                   name="dialup_ftp_source_save"
                   value="1">

            <input type="hidden"
                   name="source_queue_id"
                   value="<?php echo $queueId; ?>">

            <input type="hidden"
                   name="csrf_token"
                   value="<?php echo $escape($csrf); ?>">

            <?php if ($display !== ''): ?>
                <button type="button"
                        class="btn btn-default"
                        id="dialup-ftp-change-toggle"
                        aria-expanded="false"
                        aria-controls="dialup-ftp-folder-editor"
                        onclick="
                          var el=document.getElementById('dialup-ftp-folder-editor');
                          var open=el.style.display==='none';
                          el.style.display=open?'block':'none';
                          this.setAttribute('aria-expanded',open?'true':'false');
                          if(open){document.getElementById('dialup_source_uri').focus();}
                        ">
                    <i class="fa fa-pencil"></i>
                    Change FTP Folder
                </button>
            <?php endif; ?>

            <div id="dialup-ftp-folder-editor"
                 style="<?php echo $display !== '' ? 'display:none;' : ''; ?>">

            <div class="form-group">
                <label for="dialup_source_uri">
                    Change FTP Folder URI
                </label>

                <input class="form-control"
                       type="text"
                       id="dialup_source_uri"
                       name="source_uri"
                       maxlength="2048"
                       autocomplete="off"
                       spellcheck="false"
                       placeholder="ftp://user:password@server/DU_GR_115/">

                <p class="help-block">
                    <?php echo $display !== ''
                        ? 'Leave empty to keep the existing FTP folder.'
                        : 'Enter the FTP folder URL including credentials.';
                    ?>
                    The saved folder is displayed above with the password hidden.
                </p>
            </div>

            </div><!-- dialup-ftp-folder-editor -->

            <div class="form-group">
                <label for="dialup_source_enabled">
                    FTP Import
                </label>

                <select class="form-control"
                        id="dialup_source_enabled"
                        name="source_enabled"
                        required
                        style="max-width:300px;">
                    <option value="1" <?php
                        echo $enabled === 1 ? 'selected' : '';
                    ?>>Enabled</option>
                    <option value="0" <?php
                        echo $enabled === 0 ? 'selected' : '';
                    ?>>Disabled</option>
                </select>

                <p class="help-block">
                    Controls automatic CSV import for this queue only.
                    Does not start or stop outgoing calls.
                </p>
            </div>

            <div class="form-group">
                <label for="dialup_source_delete">
                    Delete after Retrieving
                </label>

                <select class="form-control"
                        id="dialup_source_delete"
                        name="source_delete"
                        style="max-width:300px;">
                    <option value="0" <?php
                        echo $delete === 0 ? 'selected' : '';
                    ?>>No</option>
                    <option value="1" <?php
                        echo $delete === 1 ? 'selected' : '';
                    ?>>Yes</option>
                </select>
            </div>

            <div class="form-group">
                <label for="dialup_source_period">
                    Update Period (seconds)
                </label>

                <input class="form-control"
                       type="number"
                       id="dialup_source_period"
                       name="source_period"
                       min="60"
                       max="86400"
                       step="60"
                       required
                       style="max-width:300px;"
                       value="<?php echo $period; ?>">
            </div>

            <div class="alert <?php
                echo $enabled === 1
                    ? 'alert-success'
                    : 'alert-warning';
            ?>">
                <strong>FTP Import status:</strong>
                <?php echo $enabled === 1
                    ? 'Enabled'
                    : 'Disabled'; ?>.
            </div>

            <button type="submit"
                    class="btn btn-primary">
                <i class="fa fa-save"></i>
                Save FTP Settings
            </button>
        </form>

        <?php if ($source): ?>
            <hr>
            <small>
                Last checked:
                <?php echo $escape(
                    $source['last_checked_at'] ?? 'Never'
                ); ?>
                |
                Last imported:
                <?php echo $escape(
                    $source['last_imported_at'] ?? 'Never'
                ); ?>
                |
                Last deleted:
                <?php echo $escape(
                    $source['last_deleted_at'] ?? 'Never'
                ); ?>
            </small>
        <?php endif; ?>
    </div>
    <?php
}
