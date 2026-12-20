<?php
/**
 * Removes from a built catalog every pre-release older than its package's newest stable release.
 * A site on an older core could otherwise install such a beta, because core picks the newest version that fits.
 *
 * Usage: php tools/drop-old-betas.php <catalog-out>/v1
 */

declare(strict_types=1);

$dir = rtrim($argv[1] ?? '', '/');
if ($dir === '' || !is_file($dir . '/index.json')) {
    fwrite(STDERR, "usage: php drop-old-betas.php <catalog-out>/v1\n");
    exit(2);
}

function read_json(string $file): array
{
    $data = json_decode((string) file_get_contents($file), true);
    if (!is_array($data)) {
        fwrite(STDERR, "not JSON: $file\n");
        exit(1);
    }

    return $data;
}

function write_json(string $file, array $data): void
{
    file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
}

function is_pre(string $version): bool
{
    return str_contains($version, '-') || preg_match('/(alpha|beta|rc)\.?\d*$/i', $version) === 1;
}

/** @return array{0: array, 1: ?string} the kept versions and their lowest core requirement */
function keep(array $versions): array
{
    $stable = null;
    foreach ($versions as $v) {
        $ver = (string) ($v['version'] ?? '');
        if ($ver !== '' && !is_pre($ver) && ($stable === null || version_compare($ver, $stable, '>'))) {
            $stable = $ver;
        }
    }
    if ($stable === null) {
        return array($versions, null);
    }
    $kept = array_values(array_filter(
        $versions,
        static fn (array $v): bool => !is_pre((string) $v['version']) || version_compare((string) $v['version'], $stable, '>')
    ));
    $min = null;
    foreach ($kept as $v) {
        $req = (string) ($v['requires'] ?? '');
        if ($req !== '' && ($min === null || version_compare($req, $min, '<'))) {
            $min = $req;
        }
    }

    return array($kept, $min);
}

$dropped = 0;
$mins    = array();

foreach (glob($dir . '/packages/*.json') ?: array() as $file) {
    $pkg = read_json($file);
    $before = count($pkg['versions'] ?? array());
    [$kept, $min] = keep($pkg['versions'] ?? array());
    if (count($kept) === $before) {
        continue;
    }
    $dropped += $before - count($kept);
    $pkg['versions'] = $kept;
    if ($min !== null) {
        $pkg['requires_min'] = $min;
        $mins[$pkg['slug']] = $min;
    }
    write_json($file, $pkg);
    echo $pkg['slug'] . ': kept ' . count($kept) . ' of ' . $before . "\n";
}

if (is_file($dir . '/updates.json')) {
    $updates = read_json($dir . '/updates.json');
    foreach ($updates as $slug => $versions) {
        if (is_array($versions)) {
            $updates[$slug] = keep($versions)[0];
        }
    }
    write_json($dir . '/updates.json', $updates);
}

$index = read_json($dir . '/index.json');
foreach ($index as $i => $entry) {
    if (isset($mins[$entry['slug'] ?? ''])) {
        $index[$i]['requires_min'] = $mins[$entry['slug']];
    }
}
write_json($dir . '/index.json', $index);

if (is_file($dir . '/manifest.json')) {
    $manifest = read_json($dir . '/manifest.json');
    if (isset($manifest['resolved_version_count'])) {
        $manifest['resolved_version_count'] = max(0, (int) $manifest['resolved_version_count'] - $dropped);
        write_json($dir . '/manifest.json', $manifest);
    }
}

echo "dropped $dropped old pre-release(s)\n";
