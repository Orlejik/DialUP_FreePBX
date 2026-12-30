<?php
// Output a merged candidate to stdout. Never modify the source file.
if ($argc !== 3) exit(2);
$old = file_get_contents($argv[1]); $new = file_get_contents($argv[2]);
if ($old === false || $new === false) exit(2);
function sections($s) {
    $out = []; $key = null;
    foreach (preg_split('/\R/', $s) as $line) {
        $line = trim($line);
        if (preg_match('/^\[([^]]+)\]/', $line, $m)) {
            $key = strtolower($m[1]);
            if (isset($out[$key])) throw new RuntimeException("Duplicate context: ".$key);
            $out[$key] = [];
        } elseif ($key !== null && $line !== '' && $line[0] !== ';') {
            $out[$key][] = $line;
        }
    }
    return $out;
}
try {
    $a = sections($old); $b = sections($new);
    $missing = 0;
    foreach ($b as $k => $lines) {
        if (!array_key_exists($k,$a)) $missing++;
        elseif ($a[$k] !== $lines) throw new RuntimeException("Conflicting context: ".$k."; manual merge required");
    }
    if ($missing !== 0 && $missing !== count($b)) throw new RuntimeException("Partial context installation; manual merge required");
    echo $missing ? rtrim($old)."\n\n".$new."\n" : $old;
} catch (Throwable $e) { fwrite(STDERR,$e->getMessage()."\n"); exit(1); }
