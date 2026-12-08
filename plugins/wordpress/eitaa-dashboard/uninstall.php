<?php

declare(strict_types=1);

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$option = 'ostaddehdari_eitaa_connection_v1';
if (!is_multisite()) {
    delete_option($option);
    return;
}

$offset = 0;
do {
    $sites = get_sites(['fields' => 'ids', 'number' => 100, 'offset' => $offset, 'orderby' => 'id', 'order' => 'ASC']);
    foreach ($sites as $site) {
        delete_blog_option((int) $site, $option);
    }
    $offset += count($sites);
} while (count($sites) === 100);
