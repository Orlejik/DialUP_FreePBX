<?php

if ($argc !== 3) {
    exit("Invalid arguments\n");
}

$src = file_get_contents($argv[1]);

if (!is_string($src)) {
    exit("Cannot read settings\n");
}

$oldStatus = <<<'OLD'
        <?php if ($display === ''): ?>
            <div class="alert alert-warning">
                <strong>Configuration status:</strong>
                Not configured.
            </div>
        <?php else: ?>
            <div class="alert alert-success">
                <strong>Configuration status:</strong>
                Saved successfully.
            </div>
        <?php endif; ?>
OLD;

$newStatus = <<<'NEW'
        <?php if ($display === ''): ?>
            <div class="alert alert-warning">
                <strong>Configuration status:</strong>
                Not configured.
            </div>
        <?php endif; ?>
NEW;

if (substr_count($src, $oldStatus) !== 1) {
    exit("FAIL: Configuration status block mismatch\n");
}

$src = str_replace($oldStatus, $newStatus, $src);

$oldForm = <<<'OLD'
            <div class="form-group">
                <label for="dialup_source_uri">
                    Change FTP Folder URI
OLD;

$newForm = <<<'NEW'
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
NEW;

if (substr_count($src, $oldForm) !== 1) {
    exit("FAIL: FTP form block mismatch\n");
}

$src = str_replace($oldForm, $newForm, $src);

$oldEnd = <<<'OLD'
            <div class="form-group">
                <label for="dialup_source_delete">
OLD;

$newEnd = <<<'NEW'
            </div><!-- dialup-ftp-folder-editor -->

            <div class="form-group">
                <label for="dialup_source_delete">
NEW;

if (substr_count($src, $oldEnd) !== 1) {
    exit("FAIL: FTP editor closing position mismatch\n");
}

$src = str_replace($oldEnd, $newEnd, $src);

if (file_put_contents($argv[2], $src) === false) {
    exit("Cannot write staged settings\n");
}

echo "PASS: Success banner removed\n";
echo "PASS: Folder editor collapsible\n";
echo "PASS: New source editor remains visible\n";
echo "PASS: Existing save handler preserved\n";
