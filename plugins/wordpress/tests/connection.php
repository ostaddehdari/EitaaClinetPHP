<?php

declare(strict_types=1);

use Ostaddehdari\EitaaDashboard\Vendor\EitaaClient\EitaaClient;
use Ostaddehdari\EitaaDashboard\Vendor\EitaaClient\Transport\BinaryTransport;
use Ostaddehdari\EitaaDashboard\Vendor\EitaaClient\Transport\TransportException;
use Ostaddehdari\EitaaDashboard\Connection;
use Ostaddehdari\EitaaDashboard\OptionStore;

define('ABSPATH', '/test/wordpress/');
define('DB_NAME', 'wordpress_test');
define('EITAA_API_ID', 12345);
define('EITAA_API_HASH', str_repeat('a', 32));
define('EITAA_DASHBOARD_KEY', base64_encode(str_repeat('x', 32)));

$GLOBALS['options'] = [];
$GLOBALS['hooks'] = [];
$GLOBALS['manager'] = true;
$GLOBALS['user_id'] = 17;
$GLOBALS['site'] = 1;
$GLOBALS['nonce_valid'] = true;

final class WordPressAbort extends RuntimeException
{
}

final class DatabaseDouble
{
    public string $options = 'wp_options';
    public bool $busy = false;
    public bool $locked = false;

    public function prepare(string $query, string $name): string
    {
        return $query;
    }

    public function get_var(string $query): string
    {
        if (str_contains($query, 'RELEASE_LOCK')) {
            $this->locked = false;
            return '1';
        }
        if ($this->busy || $this->locked) {
            return '0';
        }
        $this->locked = true;

        return '1';
    }
}

$wpdb = new DatabaseDouble();

function add_action(string $hook, callable $callback): void { $GLOBALS['hooks'][$hook] = $callback; }
function is_admin(): bool { return true; }
function current_user_can(string $capability): bool { return $capability === 'manage_options' && $GLOBALS['manager']; }
function get_current_user_id(): int { return $GLOBALS['user_id']; }
function get_current_blog_id(): int { return $GLOBALS['site']; }
function wp_unslash(string $value): string { return stripslashes($value); }
function wp_die(string $message, string $title, array $args): never { throw new WordPressAbort($message, $args['response']); }
function check_admin_referer(string $action): void
{
    if ($action !== 'ostaddehdari_eitaa_connection' || !$GLOBALS['nonce_valid']) {
        throw new WordPressAbort('Invalid nonce', 403);
    }
}
function get_option(string $name, mixed $fallback = false): mixed
{
    return $GLOBALS['options'][$name] ?? (in_array($name, ['date_format', 'time_format'], true) ? 'Y' : $fallback);
}
function update_option(string $name, string $value, bool $autoload): bool
{
    if ($autoload) {
        throw new RuntimeException('Dashboard data must not be autoloaded.');
    }
    $GLOBALS['options'][$name] = $value;
    return true;
}
function esc_attr(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function esc_html(string $text): string { return esc_attr($text); }
function esc_url(string $text): string { return esc_attr($text); }
function admin_url(string $path): string { return 'https://wp.test/wp-admin/' . $path; }
function add_query_arg(string|array $key, string $value, string $url = ''): string
{
    return is_array($key) ? $value . '?' . http_build_query($key) : $url . '?' . http_build_query([$key => $value]);
}
function wp_nonce_field(string $action): void { echo '<input type="hidden" name="_wpnonce" value="test-nonce">'; }
function submit_button(string $label, string $class = '', string $name = 'submit', bool $wrap = true): void { echo '<button>' . esc_html($label) . '</button>'; }
function wp_date(string $format, int $timestamp): string { return gmdate($format, $timestamp); }
function wp_safe_redirect(string $url, int $status): never { throw new WordPressAbort($url, $status); }
function is_multisite(): bool { return false; }
function delete_option(string $name): void { unset($GLOBALS['options'][$name]); }

function same(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Failed: ' . $label);
    }
}

function expectAbort(callable $operation, int $status): void
{
    try {
        $operation();
    } catch (WordPressAbort $abort) {
        same($status, $abort->getCode(), 'WordPress error status');
        return;
    }
    throw new RuntimeException('Expected a WordPress error.');
}

function page(): string
{
    ob_start();
    try {
        $GLOBALS['hooks']['admin_menu'][0]->render();
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

$plugin = $argv[1] ?? throw new InvalidArgumentException('Pass the extracted installable plugin directory.');
require $plugin . '/eitaa-dashboard.php';
require_once $plugin . '/core/vendor/autoload.php';
require_once $plugin . '/src/OptionStore.php';
require_once $plugin . '/src/Connection.php';

$handler = $GLOBALS['hooks']['admin_post_ostaddehdari_eitaa_connection'];
$GLOBALS['manager'] = false;
expectAbort($handler, 403);
expectAbort($GLOBALS['hooks']['admin_menu'][0]->render(...), 403);
$GLOBALS['manager'] = true;
$_SERVER['REQUEST_METHOD'] = 'GET';
expectAbort($handler, 405);
$_SERVER['REQUEST_METHOD'] = 'POST';
$GLOBALS['nonce_valid'] = false;
expectAbort($handler, 403);
$GLOBALS['nonce_valid'] = true;

same(true, str_contains(page(), 'دریافت کد تأیید'), 'request form renders');
same(true, str_contains(page(), 'dir="rtl"'), 'Persian layout');

$coreTests = dirname(__DIR__, 3) . '/packages/core/tests/fixtures/';
$send = json_decode(file_get_contents($coreTests . 'send-code.json'), true, flags: JSON_THROW_ON_ERROR)['responses']['plain'];
$auth = json_decode(file_get_contents($coreTests . 'session.json'), true, flags: JSON_THROW_ON_ERROR)['responses'];

$transport = new class implements BinaryTransport {
    public array $responses = [];
    public int $calls = 0;

    public function post(string $body): string
    {
        ++$this->calls;
        $next = array_shift($this->responses);
        if ($next instanceof Throwable) {
            throw $next;
        }
        if (!is_string($next)) {
            throw new RuntimeException('Unexpected transport call.');
        }
        return hex2bin($next);
    }
};

$store = new OptionStore(str_repeat('x', 32));
$flow = new Connection(new EitaaClient(EITAA_API_ID, EITAA_API_HASH, $transport), $store);
$transport->responses = [$send];
same('invalid_phone', $flow->dispatch('send', 17, '', 'invalid', '', ''), 'invalid phone rejected');
same('sent', $flow->dispatch('send', 17, '', '۰۹۰۰ ۰۰۰ ۰۰۰۰', '', ''), 'Persian phone accepted');
$pending = $store->load()['pending'];
same('+989000000000', $pending['phone'], 'normalized phone');
same('cooldown', $flow->dispatch('send', 17, '', $pending['phone'], '', ''), 'resend limit');
same('stale', $flow->dispatch('verify', 22, $pending['id'], '', '01234', ''), 'other admin cannot reuse a challenge');
same('stale', $flow->dispatch('verify', 17, 'wrong', '', '01234', ''), 'stale challenge ID');
same(1, $transport->calls, 'blocked requests do not contact Eitaa');
same(true, str_contains(page(), 'name="code"'), 'code field after request');
$GLOBALS['user_id'] = 22;
same(false, str_contains(page(), 'name="code"'), 'other admin cannot see the code form');
$GLOBALS['user_id'] = 17;

$wpdb->busy = true;
same('busy', $flow->dispatch('verify', 17, $pending['id'], '', '01234', ''), 'concurrent request blocked');
$wpdb->busy = false;
$transport->responses = [$auth['needsPassword'], $auth['passwordSalt'], $auth['authorization']];
same('password_required', $flow->dispatch('verify', 17, $pending['id'], '', '۰۱۲۳۴', ''), '2FA state');
same(true, str_contains(page(), 'name="password"'), '2FA field appears');
same('connected', $flow->dispatch('password', 17, $pending['id'], '', '01234', 'synthetic-password'), '2FA connects account');
$saved = $GLOBALS['options'][OptionStore::NAME];
$connected = page();
same(null, $store->load()['pending'], 'consumed challenge removed');
same(true, str_contains($connected, 'بررسی اتصال'), 'connected page renders');
same(false, str_contains($connected, '+989000000000'), 'connected page masks phone');
same(false, str_contains($connected, 'synthetic-token'), 'token not rendered');
same(false, str_contains(base64_decode($saved), 'synthetic-token'), 'token encrypted in options');
same('stale', $flow->dispatch('verify', 17, $pending['id'], '', '01234', ''), 'code cannot be replayed');

$transport->responses = [$auth['status'], new TransportException('Network unavailable.'), new TransportException('Network unavailable.'), $auth['logout']];
same('active', $flow->dispatch('status', 17, '', '', '', ''), 'active status');
try {
    $flow->dispatch('status', 17, '', '', '', '');
    throw new RuntimeException('Expected network failure.');
} catch (TransportException) {
    same('active', $store->load()['session']['status'], 'network failure retains last result');
}
same(false, $wpdb->locked, 'lock released after error');
same('disconnect_failed', $flow->dispatch('disconnect', 17, '', '', '', ''), 'failed remote logout reported');
same(true, $store->load()['session'] !== null, 'remote failure retains session');
same('disconnected', $flow->dispatch('disconnect', 17, '', '', '', ''), 'remote logout confirmed');
same(null, $store->load()['session'], 'local session cleared');

$state = $store->load();
$state['send_after'] = 0;
$store->save($state);
$transport->responses = [$send, $auth['expiredCode']];
same('sent', $flow->dispatch('send', 17, '', '+989000000000', '', ''), 'second login starts');
same('code_expired', $flow->dispatch('verify', 17, $store->load()['pending']['id'], '', '01234', ''), 'expired code reported');
same(null, $store->load()['pending'], 'expired challenge cleared');

define('WP_UNINSTALL_PLUGIN', true);
require $plugin . '/uninstall.php';
same(false, get_option(OptionStore::NAME), 'uninstall removes encrypted state');

echo "WordPress dashboard flow, capability, nonce and storage tests passed.\n";
