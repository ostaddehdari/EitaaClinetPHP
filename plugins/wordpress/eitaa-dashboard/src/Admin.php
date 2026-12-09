<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaDashboard;

use InvalidArgumentException;
use JsonException;
use Ostaddehdari\EitaaDashboard\Vendor\EitaaClient\EitaaClient;
use Ostaddehdari\EitaaDashboard\Vendor\EitaaClient\Transport\TransportException;
use RuntimeException;

final readonly class Admin
{
    public const SLUG = 'eitaa-dashboard';
    private const ACTION = 'ostaddehdari_eitaa_connection';
    private const CAPABILITY = 'manage_options';
    private const NOTICES = [
        'sent' => ['success', 'درخواست کد پذیرفته شد. کد دریافت‌شده از ایتا را وارد کنید.'],
        'password_required' => ['info', 'ایتا رمز دومرحله‌ای می‌خواهد. کد و رمز را وارد کنید.'],
        'connected' => ['success', 'حساب ایتا متصل شد.'],
        'active' => ['success', 'ایتا فعال بودن نشست را تأیید کرد.'],
        'expired' => ['warning', 'نشست در ایتا منقضی شده است. اتصال را قطع و دوباره برقرار کنید.'],
        'disconnected' => ['success', 'اتصال حساب قطع شد.'],
        'forgotten' => ['warning', 'نشست از این سایت پاک شد. برای پایان دادن به نشست در خود ایتا، نشست‌های فعال حساب را بررسی کنید.'],
        'disconnect_failed' => ['error', 'ایتا خروج را تأیید نکرد. دوباره تلاش کنید یا اتصال این سایت را پاک کنید.'],
        'cancelled' => ['info', 'درخواست ورود لغو شد.'],
        'invalid_phone' => ['error', 'شماره را در قالب معتبر وارد کنید.'],
        'invalid_code' => ['error', 'کد تأیید نامعتبر است. کد دریافت‌شده را دوباره بررسی کنید.'],
        'invalid_password' => ['error', 'رمز دومرحله‌ای را بررسی کنید.'],
        'code_expired' => ['error', 'کد تأیید منقضی شده است. کد تازه درخواست کنید.'],
        'cooldown' => ['warning', 'ارسال یا تأیید هنوز مجاز نیست. کمی صبر کنید و دوباره تلاش کنید.'],
        'attempts' => ['error', 'تعداد تلاش‌ها به حد مجاز رسید. درخواست را لغو کنید و کد تازه بگیرید.'],
        'stale' => ['warning', 'این فرم دیگر معتبر نیست. وضعیت فعلی را در همین صفحه ببینید.'],
        'busy' => ['warning', 'یک عملیات اتصال در حال اجراست. کمی بعد دوباره تلاش کنید.'],
        'network_error' => ['error', 'ارتباط با ایتا برقرار نشد. کمی بعد دوباره تلاش کنید.'],
        'rejected' => ['error', 'ایتا این درخواست را نپذیرفت.'],
        'unavailable' => ['error', 'اتصال در دسترس نیست. تنظیمات افزونه و وضعیت سرور را بررسی کنید.'],
    ];

    private function __construct(private string $directory)
    {
    }

    public static function register(string $directory): void
    {
        $admin = new self($directory);
        add_action('admin_menu', [$admin, 'menu']);
        add_action('admin_post_' . self::ACTION, [$admin, 'handle']);
    }

    public function menu(): void
    {
        add_menu_page('داشبورد ایتا', 'داشبورد ایتا', self::CAPABILITY, self::SLUG, [$this, 'render'], 'dashicons-admin-links');
    }

    public function render(): void
    {
        $this->requireCapability();

        $problem = '';
        $state = [];
        $noticeKey = self::input($_GET, 'eitaa_notice');
        $notice = self::NOTICES[$noticeKey] ?? null;

        try {
            [, $store] = $this->services();
            $state = $store->load();
        } catch (RuntimeException | InvalidArgumentException | JsonException $error) {
            $problem = $error instanceof InvalidArgumentException
                ? 'تنظیمات EITAA_API_ID، EITAA_API_HASH و EITAA_DASHBOARD_KEY را در wp-config.php بررسی کنید.'
                : 'داشبورد به هسته یا داده‌های نشست دسترسی ندارد. بستهٔ افزونه، افزونه‌های PHP و کلید رمزگذاری را بررسی کنید.';
        }

        $session = $state['session'] ?? null;
        $pending = $state['pending'] ?? null;
        if ($pending !== null && ($pending['expires'] <= time() || $pending['owner'] !== get_current_user_id())) {
            $pending = null;
        }
        $canSend = ($state['send_after'] ?? 0) <= time();

        require $this->directory . '/src/view.php';
    }

    public function handle(): void
    {
        $this->requireCapability();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('فقط درخواست POST پذیرفته می‌شود.', '', ['response' => 405]);
        }
        check_admin_referer(self::ACTION);

        $operation = self::input($_POST, 'operation');
        $notice = 'stale';

        if (in_array($operation, ['send', 'verify', 'password', 'cancel', 'status', 'disconnect', 'forget'], true)) {
            try {
                [$client, $store] = $this->services();
                $notice = (new Connection($client, $store))->dispatch(
                    $operation,
                    get_current_user_id(),
                    self::input($_POST, 'challenge'),
                    self::input($_POST, 'phone'),
                    self::input($_POST, 'code'),
                    self::input($_POST, 'password'),
                );
            } catch (TransportException) {
                $notice = 'network_error';
            } catch (RuntimeException | InvalidArgumentException | JsonException) {
                $notice = 'unavailable';
            }
        }

        wp_safe_redirect(add_query_arg(['page' => self::SLUG, 'eitaa_notice' => $notice], admin_url('admin.php')), 303);
        exit;
    }

    /** @return array{EitaaClient, OptionStore} */
    private function services(): array
    {
        $autoload = $this->directory . '/core/vendor/autoload.php';
        if (!is_readable($autoload) || !extension_loaded('curl') || !extension_loaded('zlib') || !extension_loaded('openssl')) {
            throw new RuntimeException('The packaged PHP core or a required PHP extension is unavailable.');
        }

        require_once $autoload;
        require_once $this->directory . '/src/OptionStore.php';
        require_once $this->directory . '/src/Connection.php';

        $id = defined('EITAA_API_ID') ? filter_var(EITAA_API_ID, FILTER_VALIDATE_INT) : false;
        $hash = defined('EITAA_API_HASH') && is_string(EITAA_API_HASH) ? EITAA_API_HASH : '';
        $key = defined('EITAA_DASHBOARD_KEY') && is_string(EITAA_DASHBOARD_KEY) ? base64_decode(EITAA_DASHBOARD_KEY, true) : false;

        if ($id === false || $hash === '' || $key === false || strlen($key) !== 32) {
            throw new InvalidArgumentException('Invalid Eitaa dashboard configuration.');
        }

        return [new EitaaClient($id, $hash), new OptionStore($key)];
    }

    private function requireCapability(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die('دسترسی به داشبورد ایتا مجاز نیست.', '', ['response' => 403]);
        }
    }

    private function formFields(string $operation, string $challenge = ''): void
    {
        wp_nonce_field(self::ACTION);
        ?>
        <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
        <input type="hidden" name="operation" value="<?php echo esc_attr($operation); ?>">
        <?php if ($challenge !== '') : ?>
            <input type="hidden" name="challenge" value="<?php echo esc_attr($challenge); ?>">
        <?php endif;
    }

    private static function input(array $source, string $field): string
    {
        $value = $source[$field] ?? null;

        return is_string($value) && strlen($value) <= 8192 ? wp_unslash($value) : '';
    }
}
