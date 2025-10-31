<?php

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('price_visibility_options');
