<?php
// Read-only probe; no Originate. Avoid exposing credentials.
if (PHP_SAPI !== 'cli') exit(2);
try {
    require_once '/opt/dialup/ami_client.php';
    $ami = new DialupAmiClient();
    try {
        $channels = $ami->coreShowChannels();
        echo "AMI snapshot: ".count($channels)." channels\n";
        if ($argc === 3 && preg_match('/^[0-9]{1,10}$/D',$argv[1]) && preg_match('/^[0-9]{2,20}$/D',$argv[2])) {
            echo "Queue members: ".count($ami->queueStatus($argv[1]))."\n";
            echo "Extension status: ".($ami->extensionState($argv[2])['Status'] ?? 'unknown')."\n";
            echo "SIP peer: ".($ami->sipPeerAvailable($argv[2]) ? 'AVAILABLE' : 'BLOCKED')."\n";
        } elseif ($argc !== 1) exit(2);
    } finally { $ami->close(); }
} catch (Throwable $e) { fwrite(STDERR,"AMI probe failed. Inspect local configuration and AMI permissions.\n"); exit(1); }
