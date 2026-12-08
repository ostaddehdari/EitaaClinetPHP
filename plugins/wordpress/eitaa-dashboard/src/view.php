<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaDashboard;

if (!defined('ABSPATH')) {
    exit;
}

$formUrl = admin_url('admin-post.php');
?>
<div class="wrap" dir="rtl" lang="fa">
    <h1>داشبورد ایتا</h1>
    <nav class="nav-tab-wrapper" aria-label="داشبورد ایتا">
        <a href="<?php echo esc_url(add_query_arg('page', Admin::SLUG, admin_url('admin.php'))); ?>" class="nav-tab nav-tab-active" aria-current="page">اتصال حساب</a>
    </nav>

    <?php if ($notice !== null) : ?>
        <div class="notice notice-<?php echo esc_attr($notice[0]); ?>"><p><?php echo esc_html($notice[1]); ?></p></div>
    <?php endif; ?>

    <div class="card">
    <?php if ($problem !== '') : ?>
        <h2>راه‌اندازی اتصال</h2>
        <p><?php echo esc_html($problem); ?></p>
    <?php elseif ($session !== null) : ?>
        <h2><?php echo $session['status'] === 'active' ? 'حساب متصل است' : 'نشست منقضی شده است'; ?></h2>
        <p>شمارهٔ حساب <bdi dir="ltr"><?php echo esc_html('•••• ' . substr($session['phone'], -4)); ?></bdi></p>
        <p>آخرین بررسی <span><?php echo esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $session['checked'])); ?></span></p>
        <form method="post" action="<?php echo esc_url($formUrl); ?>">
            <?php $this->formFields('status'); ?>
            <?php submit_button('بررسی اتصال', 'secondary', 'submit', false); ?>
        </form>
        <form method="post" action="<?php echo esc_url($formUrl); ?>">
            <?php $this->formFields('disconnect'); ?>
            <?php submit_button('قطع اتصال', 'secondary'); ?>
        </form>
        <?php if ($noticeKey === 'disconnect_failed') : ?>
            <form method="post" action="<?php echo esc_url($formUrl); ?>">
                <?php $this->formFields('forget'); ?>
                <?php submit_button('پاک‌کردن اتصال از این سایت', 'secondary'); ?>
            </form>
        <?php endif; ?>
    <?php elseif ($pending !== null) : ?>
        <h2><?php echo $pending['step'] === 'password' ? 'رمز دومرحله‌ای' : 'تأیید کد'; ?></h2>
        <p>شمارهٔ حساب <bdi dir="ltr"><?php echo esc_html('•••• ' . substr($pending['phone'], -4)); ?></bdi></p>
        <form method="post" action="<?php echo esc_url($formUrl); ?>">
            <?php $this->formFields($pending['step'], $pending['id']); ?>
            <p><label for="eitaa-code">کد تأیید ایتا</label></p>
            <input type="text" id="eitaa-code" name="code" maxlength="32" inputmode="numeric" autocomplete="one-time-code" dir="ltr" required>
            <?php if ($pending['step'] === 'password') : ?>
                <p><label for="eitaa-password">رمز دومرحله‌ای ایتا</label></p>
                <input type="password" id="eitaa-password" name="password" maxlength="4096" autocomplete="current-password" dir="ltr" required>
            <?php endif; ?>
            <?php submit_button('تأیید و اتصال'); ?>
        </form>
        <form method="post" action="<?php echo esc_url($formUrl); ?>">
            <?php $this->formFields('cancel', $pending['id']); ?>
            <?php submit_button('لغو درخواست', 'secondary', 'submit', false); ?>
        </form>
    <?php else : ?>
        <h2>اتصال حساب ایتا</h2>
        <form method="post" action="<?php echo esc_url($formUrl); ?>">
            <?php $this->formFields('send'); ?>
            <p><label for="eitaa-phone">شمارهٔ حساب ایتا</label></p>
            <input type="tel" id="eitaa-phone" name="phone" maxlength="32" autocomplete="tel" dir="ltr" aria-describedby="eitaa-phone-help" required>
            <p id="eitaa-phone-help" class="description">شماره را با ۰۹ یا کد بین‌المللی وارد کنید.</p>
            <?php if ($canSend) : ?>
                <?php submit_button('دریافت کد تأیید'); ?>
            <?php else : ?>
                <p>برای ارسال دوباره صبر کنید و سپس صفحه را تازه کنید.</p>
            <?php endif; ?>
        </form>
    <?php endif; ?>
    </div>
</div>
