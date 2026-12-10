<?php // phpcs:ignore PSR1.Files.SideEffects.FoundWithSymbols

/**
 * Loads only the shipped dependencies, the way the plugin does, and prints OK when they work on their own.
 *
 * Run standalone in a fresh PHP process: `php tests/bundled-dependencies.php`. WordPress is replaced by
 * the few stubs the Jetpack autoloader calls while loading.
 *
 * @package ThemePlate
 */

use CardanoPress\Clients\BlockfrostClient;
use CardanoPress\Dependencies\GuzzleHttp\Handler\MockHandler;
use CardanoPress\Dependencies\GuzzleHttp\HandlerStack;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
use CardanoPress\Dependencies\Psr\Http\Message\RequestInterface;

$root = dirname(__DIR__);
$bundle = $root . '/dependencies/';
$expected = [
    'cardanopress/framework' => '2.19.3',
    'kermage/external-update-manager' => '3.1.0',
];

define('WP_PLUGIN_DIR', dirname($root));
define('WPMU_PLUGIN_DIR', WP_PLUGIN_DIR . '/mu-plugins');

function wp_normalize_path(string $path): string
{
    return str_replace('\\', '/', $path);
}

function trailingslashit(string $value): string
{
    return rtrim($value, '/\\') . '/';
}

/** @param mixed ...$args */
function add_action(...$args): bool
{
    return true;
}

/** @param mixed ...$args */
function add_filter(...$args): bool
{
    return true;
}

function did_action(string $hook): int
{
    return 1;
}

/**
 * @param mixed $fallback
 * @return mixed
 */
function get_option(string $option, $fallback = false)
{
    return [];
}

/** @return mixed */
function get_transient(string $transient)
{
    return false;
}

/** @param mixed $value */
function set_transient(string $transient, $value, int $expiration = 0): bool
{
    return true;
}

function is_multisite(): bool
{
    return false;
}

require $bundle . 'vendor/autoload_packages.php';

$failures = [];

$locked = [];

foreach (json_decode((string) file_get_contents($bundle . 'composer.lock'), true)['packages'] as $package) {
    $locked[$package['name']] = ltrim($package['version'], 'v');
}

$classmap = require $bundle . 'vendor/composer/jetpack_autoload_classmap.php';
$filemap = require $bundle . 'vendor/composer/jetpack_autoload_filemap.php';
$manifest = [
    'cardanopress/framework' => $classmap[BlockfrostClient::class]['version'] ?? null,
];

foreach ($filemap as $file) {
    if (false !== strpos($file['path'], '/kermage/external-update-manager/')) {
        $manifest['kermage/external-update-manager'] = $file['version'];
    }
}

$eumClass = 'External_Update_Manager_' . str_replace('.', '_', $expected['kermage/external-update-manager']);
$sources = [
    'cardanopress/framework' => BlockfrostClient::class,
    'kermage/external-update-manager' => $eumClass,
];

foreach ($expected as $name => $version) {
    if (($locked[$name] ?? null) !== $version) {
        $failures[] = sprintf('%s is locked at %s, not %s', $name, $locked[$name] ?? 'nothing', $version);
    }

    if (($manifest[$name] ?? null) !== $version . '.0') {
        $failures[] = sprintf('%s is %s in the autoloader manifest', $name, $manifest[$name] ?? 'missing');
    }

    if (! class_exists($sources[$name])) {
        $failures[] = sprintf('%s does not define %s', $name, $sources[$name]);
    } elseif (0 !== strpos((string) (new ReflectionClass($sources[$name]))->getFileName(), $bundle)) {
        $failures[] = sprintf('%s is not loaded from the bundle', $sources[$name]);
    }
}

if (EUM_Handler::get_latest() !== $expected['kermage/external-update-manager']) {
    $failures[] = 'The update manager runs version ' . EUM_Handler::get_latest();
}

$requests = 0;
$mock = new MockHandler([
    new Response(429),
    new Response(200, [], '{"ok":true}'),
]);
$client = new BlockfrostClient('preprodtester', new HandlerStack(
    static function (RequestInterface $request, array $options) use ($mock, &$requests) {
        $requests++;

        return $mock($request, $options);
    }
));
$response = $client->request('GET', 'health');

if (2 !== $requests) {
    $failures[] = sprintf('The client sent %d requests, not 2', $requests);
}

if (200 !== $response['status_code'] || ['ok' => true] !== $response['data']) {
    $failures[] = 'A 429 without Retry-After was not retried: ' . json_encode($response);
}

foreach (get_included_files() as $file) {
    if (0 === strpos($file, $root . '/vendor/')) {
        $failures[] = 'Loaded from the development vendor: ' . $file;
    }
}

echo ([] === $failures ? 'OK' : implode(PHP_EOL, $failures)) . PHP_EOL;

exit([] === $failures ? 0 : 1);
