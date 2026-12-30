<?php

require_once __DIR__ . '/sip_availability_guard_v01.php';

// Dial Up AMI Client v0.1
// PHP 7.4 compatible. Read-only AMI actions.

class DialupAmiClient
{
    private $socket;
    private $sequence = 0;

    public function __construct($configPath = '/etc/dialup/ami.ini')
    {
        $config = parse_ini_file($configPath);

        if ($config === false) {
            throw new RuntimeException('Cannot read AMI configuration');
        }

        foreach (['host', 'port', 'username', 'secret'] as $key) {
            if (!isset($config[$key]) || trim((string)$config[$key]) === '') {
                throw new RuntimeException('Missing AMI setting: ' . $key);
            }
        }

        $errno = 0;
        $errstr = '';

        $this->socket = @fsockopen(
            $config['host'],
            (int)$config['port'],
            $errno,
            $errstr,
            5
        );

        if (!$this->socket) {
            throw new RuntimeException('AMI connection failed: ' . $errstr);
        }

        stream_set_timeout($this->socket, 5);

        $banner = fgets($this->socket);

        if ($banner === false || strpos($banner, 'Asterisk Call Manager/') !== 0) {
            throw new RuntimeException('Invalid AMI banner');
        }

        $result = $this->action('Login', [
            'Username' => $config['username'],
            'Secret' => $config['secret'],
            'Events' => 'off'
        ]);

        if (($result['response']['Response'] ?? '') !== 'Success') {
            throw new RuntimeException('AMI authentication failed');
        }
    }

    private function readPacket()
    {
        $packet = [];

        while (true) {
            $line = fgets($this->socket);

            if ($line === false) {
                throw new RuntimeException('AMI connection closed or timed out');
            }

            $line = rtrim($line, "\r\n");

            if ($line === '') {
                if ($packet) {
                    return $packet;
                }
                continue;
            }

            $pos = strpos($line, ':');

            if ($pos !== false) {
                $key = substr($line, 0, $pos);
                $value = ltrim(substr($line, $pos + 1));
                $packet[$key] = $value;
            }
        }
    }

    private function action($name, array $parameters = [], $customActionId = null)
    {
        $allowed = ['Login', 'QueueStatus', 'ExtensionState', 'Originate', 'CoreShowChannels', 'SIPshowpeer'];

        if (!in_array($name, $allowed, true)) {
            throw new RuntimeException('AMI action not allowed');
        }

        if ($customActionId !== null &&
            !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', (string)$customActionId)) {
            throw new InvalidArgumentException('Invalid AMI ActionID');
        }

        $actionId = $customActionId !== null
            ? (string)$customActionId
            : 'dialup-' . (++$this->sequence);

        $request = "Action: {$name}\r\nActionID: {$actionId}\r\n";

        foreach ($parameters as $key => $value) {
            $values = is_array($value) ? $value : [$value];

            foreach ($values as $item) {
                $request .= $key . ': ' . $item . "\r\n";
            }
        }

        $request .= "\r\n";

        $written = 0;
        $length = strlen($request);

        while ($written < $length) {
            $n = fwrite($this->socket, substr($request, $written));

            if ($n === false || $n === 0) {
                throw new RuntimeException('AMI write failed');
            }

            $written += $n;
        }

        $response = null;
        $events = [];

        while (true) {
            $packet = $this->readPacket();

            if (($packet['ActionID'] ?? '') !== $actionId) {
                continue;
            }

            if (isset($packet['Response'])) {
                $response = $packet;

                if ($packet['Response'] !== 'Success') {
                    return ['response' => $response, 'events' => []];
                }

                if ($name !== 'QueueStatus' && $name !== 'CoreShowChannels') {
                    return ['response' => $response, 'events' => []];
                }
            }

            if (isset($packet['Event'])) {
                $events[] = $packet;

                if (
                    ($name === 'QueueStatus' &&
                     $packet['Event'] === 'QueueStatusComplete') ||
                    ($name === 'CoreShowChannels' &&
                     $packet['Event'] === 'CoreShowChannelsComplete')
                ) {
                    return ['response' => $response, 'events' => $events];
                }
            }
        }
    }

    public function queueStatus($queue)
    {
        $result = $this->action('QueueStatus', [
            'Queue' => (string)$queue
        ]);

        if (($result['response']['Response'] ?? '') !== 'Success') {
            throw new RuntimeException('QueueStatus failed');
        }

        $members = [];

        foreach ($result['events'] as $event) {
            if (($event['Event'] ?? '') === 'QueueMember') {
                $members[] = $event;
            }
        }

        return $members;
    }

    public function extensionState($extension)
    {
        $result = $this->action('ExtensionState', [
            'Exten' => (string)$extension,
            'Context' => 'ext-local'
        ]);

        if (($result['response']['Response'] ?? '') !== 'Success') {
            throw new RuntimeException('ExtensionState failed');
        }

        return $result['response'];
    }

    public function sipShowPeerRaw($extension)
    {
        $extension = (string)$extension;

        if (!preg_match('/^[0-9]{2,20}$/D', $extension)) {
            throw new InvalidArgumentException('Invalid SIP extension');
        }

        return $this->action('SIPshowpeer', [
            'Peer' => $extension
        ]);
    }

    public function sipPeerAvailable($extension)
    {
        $extension = (string)$extension;
        $result = $this->sipShowPeerRaw($extension);

        return dialupSipPeerAvailable(
            $result['response'] ?? [],
            $extension
        );
    }
    public function originateClient($phone, $extension, $eventId, $jobId, $callId)
    {
        $phone = (string)$phone;
        $extension = (string)$extension;
        $eventId = (string)$eventId;
        $jobId = (string)$jobId;
        $callId = (string)$callId;

        // Prevent AMI header injection and invalid dial destinations.
        if (!preg_match('/^[0-9]{5,20}$/D', $phone) ||
            !preg_match('/^[0-9]{2,20}$/D', $extension) ||
            !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $eventId) ||
            !preg_match('/^[0-9]{1,20}$/D', $jobId) ||
            !preg_match('/^[1-9][0-9]{0,19}$/D', $callId)) {
            throw new InvalidArgumentException('Invalid Originate parameters');
        }

        $result = $this->action('Originate', [
            'Channel' => 'Local/' . $phone . '@from-internal/n',
            'Context' => 'from-promo-agent',
            'Exten' => $extension,
            'Priority' => '1',
            'Async' => 'true',
            'Timeout' => '30000',
            'ChannelId' => 'dialup-' . $callId . '-a',
            'OtherChannelId' => 'dialup-' . $callId . '-b',
            'Variable' => [
                'PROMO_EVENT_ID=' . $eventId,
                'PROMO_CLIENT_ID=' . $jobId,
                'PROMO_AGENT=' . $extension,
                'PROMO_CLIENT_PHONE=' . $phone,
                '__DIALUP_CALL_ID=' . $callId,
                '__DIALUP_CDR_USERFIELD=1C_' . $eventId
            ]
        ], 'dialup-call-' . $callId);

        return $result['response'];
    }
    public function coreShowChannels()
    {
        $result = $this->action('CoreShowChannels');

        if (($result['response']['Response'] ?? '') !== 'Success') {
            throw new RuntimeException('CoreShowChannels failed');
        }

        $channels = [];

        foreach ($result['events'] as $event) {
            if (($event['Event'] ?? '') === 'CoreShowChannel') {
                $channels[] = $event;
            }
        }

        return $channels;
    }
    public function close()
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
