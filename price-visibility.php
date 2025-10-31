<?php
/**
 * Plugin Name: Price Visibility Limitation by BERI
 * Description: Hide prices and 'Add to Cart' buttons for specific products and show them only to logged-in users with specific roles. Also handles products with a price of 0.
 * Version: 3.5
 * Author: Mehedi Hasan Shihab
 * Author URI: https://www.linkedin.com/in/mehedi-hasan-shihab-30a445b6/
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

// ===============================
// 0. SETTINGS PAGE
// ===============================

// Add a menu item to the WordPress admin menu
add_action('admin_menu', 'beri_price_visibility_add_admin_menu');
function beri_price_visibility_add_admin_menu() {
    add_options_page(
        'Price Visibility Settings',
        'Price Visibility',
        'manage_options',
        'price_visibility',
        'beri_price_visibility_options_page'
    );
}

// Register the settings
add_action('admin_init', 'beri_price_visibility_settings_init');
function beri_price_visibility_settings_init() {
    register_setting('priceVisibilityPage', 'beri_price_visibility_settings');

    add_settings_section(
        'beri_price_visibility_section',
        __('General Settings', 'wordpress'),
        'beri_price_visibility_settings_section_callback',
        'priceVisibilityPage'
    );

    add_settings_field(
        'contact_page',
        __('Contact Page', 'wordpress'),
        'beri_price_visibility_contact_page_render',
        'priceVisibilityPage',
        'beri_price_visibility_section'
    );

    add_settings_field(
        'public_product_ids',
        __('Public Product IDs', 'wordpress'),
        'beri_price_visibility_public_product_ids_render',
        'priceVisibilityPage',
        'beri_price_visibility_section'
    );
}

// Render the contact page dropdown
function beri_price_visibility_contact_page_render() {
    $options = get_option('beri_price_visibility_settings');
    ?>
    <select name='beri_price_visibility_settings[contact_page]'>
        <?php
        $pages = get_pages();
        foreach ($pages as $page) {
            $selected = ($options['contact_page'] == $page->ID) ? 'selected="selected"' : '';
            echo "<option value='{$page->ID}' {$selected}>{$page->post_title}</option>";
        }
        ?>
    </select>
    <?php
}


// Render the public product IDs textarea
function beri_price_visibility_public_product_ids_render() {
    $options = get_option('beri_price_visibility_settings');
    ?>
    <textarea cols='40' rows='5' name='beri_price_visibility_settings[public_product_ids]'><?php echo $options['public_product_ids']; ?></textarea>
    <p class="description">Enter a comma-separated list of product IDs that should be publicly visible.</p>
    <?php
}

// Section callback
function beri_price_visibility_settings_section_callback() {
    echo __('Configure the settings for the Price Visibility plugin.', 'wordpress');
}

// Render the options page
function beri_price_visibility_options_page() {
    ?>
    <form action='options.php' method='post'>
        <h2>Price Visibility Limitation by BERI</h2>
        <?php
        settings_fields('priceVisibilityPage');
        do_settings_sections('priceVisibilityPage');
        submit_button();
        ?>
    </form>
    <?php
}


// ===============================
// 1. MASTER LOGIC HOOKS
// ===============================

/**
 * Master filter for the price HTML.
 * This is the primary function that decides what price HTML to show.
 */
add_filter('woocommerce_get_price_html', 'hypex_master_price_html_logic', 100, 2);
function hypex_master_price_html_logic($price_html, $product) {

    // First, check for user visibility rules. If user isn't allowed to see prices, show a placeholder and stop.
    if (!is_user_approved_to_see_prices() && !is_product_publicly_visible($product)) {
        return hypex_get_login_or_contact_placeholder_link();
    }

    // If we get here, the user is approved to see the price.
    // NOW, we check if the price is zero.
    $options = get_option('beri_price_visibility_settings');
    $contact_page_id = isset($options['contact_page']) ? $options['contact_page'] : '';
    $contact_url = $contact_page_id ? get_permalink($contact_page_id) : site_url('/contact-us/');

    $contact_us_link = '<a href="' . esc_url($contact_url) . '" class="hypex-call-for-price-link">Contact us for price</a>';

    // Check for zero price in Simple Products
    if ($product->is_type('simple') && floatval($product->get_price()) == 0) {
        return $contact_us_link;
    }

    // Check for zero price in Variable Products
    if ($product->is_type('variable')) {
        $prices = $product->get_variation_prices(true)['price'] ?? [];
        $non_zero_prices = array_filter($prices, function($p) { return floatval($p) > 0; });

        // If all variations are 0, show the contact link
        if (empty($non_zero_prices)) {
            return $contact_us_link;
        }
        
        // If some are 0 but others are not, create a valid price range from the non-zero prices
        $min = min($non_zero_prices);
        $max = max($non_zero_prices);
        if ($min === $max) {
             return wc_price($min);
        } else {
             return wc_format_price_range($min, $max);
        }
    }

    // If user is approved AND price is not zero, return the original price HTML.
    return $price_html;
}


/**
 * Master filter for whether a product can be purchased.
 */
add_filter('woocommerce_is_purchasable', 'hypex_master_purchasable_logic', 100, 2);
function hypex_master_purchasable_logic($purchasable, $product) {

    // First, check visibility. If user isn't approved, product is not purchasable.
    if (!is_user_approved_to_see_prices() && !is_product_publicly_visible($product)) {
        return false;
    }

    // If user is approved, check if the price is zero. If so, not purchasable.
    if (floatval($product->get_price()) == 0) {
        return false;
    }

    // For variable products, if all variations are 0, not purchasable.
    if ($product->is_type('variable')) {
        $prices = $product->get_variation_prices(true)['price'] ?? [];
        $non_zero = array_filter($prices, function($p) { return floatval($p) > 0; });
        if (empty($non_zero)) {
            return false;
        }
    }

    // If user is approved AND price is not zero, return the default purchasable status.
    return $purchasable;
}

// ===============================
// 1.5. VISUALLY HIDE ADD-TO-CART WHEN PRICE IS HIDDEN
// ===============================

/**
 * On single product pages, completely remove the add-to-cart form if the user is not approved to see prices.
 */
add_action( 'woocommerce_single_product_summary', 'hypex_remove_add_to_cart_on_single_product', 1 );
function hypex_remove_add_to_cart_on_single_product() {
    global $product;

    // Check if the user is unapproved AND the product is not public
    $is_price_hidden = !is_user_approved_to_see_prices() && !is_product_publicly_visible($product);

    if ( $is_price_hidden ) {
        // This action is responsible for outputting the add-to-cart form for all product types.
        // Removing it is the cleanest way to hide the form, quantity, and button.
        remove_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_add_to_cart', 30 );
    }
}

/**
 * On shop/archive pages, filter the add-to-cart link to be empty if the product is not purchasable by the current user.
 */
add_filter( 'woocommerce_loop_add_to_cart_link', 'hypex_filter_loop_add_to_cart_link', 100, 2 );
function hypex_filter_loop_add_to_cart_link( $link, $product ) {
    
    // If the product is not purchasable for ANY reason (price hidden, zero price, etc.), return an empty string.
    if ( ! $product->is_purchasable() ) {
        return '';
    }

    return $link;
}


// ===============================
// 2. SHOP LOOP DISPLAY
// ===============================

// Remove the default price display on shop/archive pages
remove_action('woocommerce_after_shop_loop_item_title', 'woocommerce_template_loop_price', 10);

// Add our custom price display, which will respect all the logic in our master function.
add_action('woocommerce_after_shop_loop_item_title', 'woocommerce_template_loop_price', 10);


// ===============================
// 3. HELPER FUNCTIONS (FROM BOTH SNIPPETS)
// ===============================

/**
 * Generates the placeholder link for users who cannot see prices.
 * Shows "Login to see price" or "Contact us for price" based on login status.
 */
function hypex_get_login_or_contact_placeholder_link() {
    if (is_user_logged_in()) {
        $options = get_option('beri_price_visibility_settings');
        $contact_page_id = isset($options['contact_page']) ? $options['contact_page'] : '';
        $url = $contact_page_id ? get_permalink($contact_page_id) : site_url('/contact-us/');
        $text = 'Contact us for price';
    } else {
        $url  = site_url('/login-page/'); // Ensure this is your correct login page URL
        $text = 'Login to see price';
    }
    return '<span class="price hypex-price-placeholder"><a href="' . esc_url($url) . '">' . esc_html($text) . '</a></span>';
}

/**
 * Checks if the current user is logged in and has the correct status/role to see prices.
 */
function is_user_approved_to_see_prices() {
    if (!is_user_logged_in()) {
        return false;
    }
    // Admins and shop managers can always see prices.
    if (current_user_can('manage_options') || current_user_can('manage_woocommerce')) {
        return true;
    }
    
    $user = wp_get_current_user();
    $user_roles = (array) $user->roles;

    // Subscribers are explicitly blocked from seeing prices.
    if (in_array('subscriber', $user_roles)) {
        return false;
    }

    // --- REVISED APPROVAL LOGIC ---

    // Check #1: Grant access if the user has the 'customer' role.
    if (in_array('customer', $user_roles)) {
        return true;
    }
    
    $user_id = $user->ID;

    // Check #2: 'User Registration' plugin status. Key: 'ur_user_user_status', Value: '1'
    $ur_status = get_user_meta($user_id, 'ur_user_user_status', true);
    if ($ur_status === '1') {
        return true;
    }

    // Check #3: 'New User Approve' plugin status. Key: 'new_user_approve_status', Value: 'approved'
    $nua_status = get_user_meta($user_id, 'new_user_approve_status', true);
    if ($nua_status === 'approved') {
        return true;
    }
    
    // If no approval condition is met, deny access to prices.
    return false;
}

/**
 * Master function to check if a product's price should be publicly visible to everyone.
 */
function is_product_publicly_visible($product) {
    if (!$product || !is_a($product, 'WC_Product')) {
        return false;
    }
    // Check #1: Check for specific brand/category terms.
    $public_terms = ['techflex', 'techflex-sleeving-and-heatshrink']; // Add any other public terms here
    $product_id_to_check = $product->is_type('variation') ? $product->get_parent_id() : $product->get_id();
    if (has_term($public_terms, 'product_brand', $product_id_to_check) || has_term($public_terms, 'product_cat', $product_id_to_check)) {
        return true;
    }

    // Check #2: Check against a specific list of public product IDs from settings.
    $options = get_option('beri_price_visibility_settings');
    $public_product_ids_str = isset($options['public_product_ids']) ? $options['public_product_ids'] : '';
    $public_product_ids = array_map('trim', explode(',', $public_product_ids_str));

    if (in_array($product_id_to_check, $public_product_ids)) {
        return true;
    }

    return false;
}


// ===============================
// 4. STRUCTURED DATA & SEO
// ===============================

/**
 * Removes price from structured data (for SEO) if the price is zero.
 */
add_filter('woocommerce_structured_data_product_offer', function ($offer, $product) {
    if (floatval($product->get_price()) == 0) {
        unset($offer['priceSpecification']);
        unset($offer['price']);
    }
    if ($product->is_type('variable')) {
        $prices = $product->get_variation_prices(true)['price'] ?? [];
        $non_zero = array_filter($prices, function($p) { return floatval($p) > 0; });
        if (empty($non_zero)) {
            unset($offer['priceSpecification']);
            unset($offer['price']);
        }
    }
    return $offer;
}, 10, 2);


// ===============================
// 5. INLINE CSS & JS
// ===============================

/**
 * Adds all necessary CSS styles to the header.
 */
add_action('wp_enqueue_scripts', function () {
    $css = "
        /* Style for the 'Contact us for price' link (for zero-price items) */
        .hypex-call-for-price-link {
            font-weight: bold;
            color: #D0243C !important;
            text-decoration: none;
            line-height: 13px;
        }
        /* Style for the 'Login to see price' placeholder */
        .hypex-price-placeholder a {
            font-weight: bold;
            color: #D0243C !important;
            line-height: 13px;
        }
    ";
    wp_add_inline_style('woocommerce-inline', $css);
});


/**
 * Adds JavaScript to prevent duplicate price placeholders on variable product pages.
 */
add_action('wp_footer', 'hypex_add_deduplication_script');
function hypex_add_deduplication_script() {
    if (!is_product() && !is_shop() && !is_product_category() && !is_product_tag()) {
        return;
    }
    ?>
    <script type="text/javascript">
    (function($) {
        const runPriceDeduplication = function() {
            // Target price placeholders on the page
            $('.product .hypex-price-placeholder').each(function() {
                // Within each product card, if there's more than one placeholder, hide all but the first
                const productContainer = $(this).closest('.product');
                const placeholders = productContainer.find('.hypex-price-placeholder');
                if (placeholders.length > 1) {
                    placeholders.not(':first').hide();
                }
            });
        };
        $(document).ready(function() {
            runPriceDeduplication();
            // Re-run on variation change for single product pages
            $(document.body).on('show_variation', runPriceDeduplication);
        });
    })(jQuery);
    </script>
    <?php
}
