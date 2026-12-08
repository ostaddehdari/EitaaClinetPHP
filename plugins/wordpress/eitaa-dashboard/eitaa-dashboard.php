<?php
/**
 * Plugin Name: داشبورد ایتا
 * Description: اتصال حساب ایتا از پیشخوان وردپرس با کلاینت غیررسمی PHP.
 * Version: 0.1.0-dev
 * Requires at least: 6.5
 * Requires PHP: 8.3
 * Text Domain: eitaa-dashboard
 */

declare(strict_types=1);

namespace Ostaddehdari\EitaaDashboard;

if (!defined('ABSPATH')) {
    exit;
}

if (is_admin()) {
    require_once __DIR__ . '/src/Admin.php';
    Admin::register(__DIR__);
}
