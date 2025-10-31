<?php

class Price_Visibility {

    public function __construct() {
        add_action('wp_enqueue_scripts', array($this, 'enqueue_scripts'));
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_filter('woocommerce_get_price_html', array($this, 'custom_price_html'), 99, 2);
        add_filter('woocommerce_is_purchasable', array($this, 'custom_purchasable_logic'), 10, 2);
        add_action('woocommerce_after_shop_loop_item_title', array($this, 'custom_loop_price'), 10);
        remove_action('woocommerce_after_shop_loop_item_title', 'woocommerce_template_loop_price', 10);
        add_action('wp_footer', array($this, 'add_deduplication_script'));
    }

    public function enqueue_scripts() {
        wp_enqueue_style('price-visibility-css', PRICE_VISIBILITY_URL . 'assets/css/main.css');
        wp_enqueue_script('price-visibility-js', PRICE_VISIBILITY_URL . 'assets/js/main.js', array('jquery'), '1.0', true);
    }

    public function add_admin_menu() {
        add_options_page(
            'Price Visibility',
            'Price Visibility',
            'manage_options',
            'price-visibility',
            array($this, 'settings_page')
        );
    }

    public function register_settings() {
        register_setting('price_visibility_options', 'price_visibility_options', array($this, 'sanitize_options'));
    }

    public function settings_page() {
        ?>
        <div class="wrap">
            <h1>Price Visibility Settings</h1>
            <form method="post" action="options.php">
                <?php
                settings_fields('price_visibility_options');
                $options = get_option('price_visibility_options');
                $contact_us_url = isset($options['contact_us_url']) ? $options['contact_us_url'] : '';
                $public_product_ids = isset($options['public_product_ids']) ? $options['public_product_ids'] : '';
                ?>
                <table class="form-table">
                    <tr valign="top">
                        <th scope="row">"Contact us for price" URL</th>
                        <td>
                            <input type="text" name="price_visibility_options[contact_us_url]" value="<?php echo esc_attr($contact_us_url); ?>"
                                   class="regular-text"/>
                            <p class="description">The URL to use for the "Contact us for price" link.</p>
                        </td>
                    </tr>
                    <tr valign="top">
                        <th scope="row">Public Product IDs</th>
                        <td>
                            <textarea name="price_visibility_options[public_product_ids]" rows="5" cols="50"
                                      class="large-text"><?php echo esc_textarea($public_product_ids); ?></textarea>
                            <p class="description">Enter a comma-separated list of non-Techflex product IDs to make publicly
                                visible.</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }

    public function sanitize_options($input) {
        $new_input = array();
        if (isset($input['contact_us_url'])) {
            $new_input['contact_us_url'] = esc_url_raw($input['contact_us_url']);
        }
        if (isset($input['public_product_ids'])) {
            $new_input['public_product_ids'] = sanitize_text_field($input['public_product_ids']);
        }
        return $new_input;
    }

    public function custom_price_html($price_html, $product) {
        if ($this->is_user_approved_to_see_prices() || $this->is_product_publicly_visible($product)) {
            return $price_html;
        }
        return $this->get_price_placeholder_link();
    }

    public function custom_purchasable_logic($purchasable, $product) {
        if ($this->is_user_approved_to_see_prices() || $this->is_product_publicly_visible($product)) {
            return $purchasable;
        }
        return false;
    }

    public function custom_loop_price() {
        global $product;
        if ($this->is_user_approved_to_see_prices() || $this->is_product_publicly_visible($product)) {
            woocommerce_template_loop_price();
        } else {
            echo $this->get_price_placeholder_link();
        }
    }

    private function get_price_placeholder_link() {
        $options = get_option('price_visibility_options');
        $default_contact_url = site_url('/contact-us/');
        $contact_us_url = !empty($options['contact_us_url']) ? esc_url($options['contact_us_url']) : $default_contact_url;

        if (is_user_logged_in()) {
            $url = $contact_us_url;
            $text = 'Contact us for price';
        } else {
            $url = site_url('/login-page/');
            $text = 'Login to see price';
        }
        return '<span class="price hypex-price-placeholder"><a href="' . esc_url($url) . '">' . esc_html($text) . '</a></span>';
    }

    private function is_user_approved_to_see_prices() {
        if (!is_user_logged_in()) {
            return false;
        }
        if (current_user_can('manage_options') || current_user_can('manage_woocommerce')) {
            return true;
        }
        $user = wp_get_current_user();
        if (in_array('subscriber', (array)$user->roles)) {
            return false;
        }
        $approval_status = get_user_meta($user->ID, 'pw_user_status', true);
        return ($approval_status === 'approved');
    }

    private function is_product_publicly_visible($product) {
        if ($this->is_definitely_techflex($product)) {
            return true;
        }

        $options = get_option('price_visibility_options');
        $public_product_ids_str = isset($options['public_product_ids']) ? $options['public_product_ids'] : '';
        $public_product_ids = array_map('trim', explode(',', $public_product_ids_str));

        if (empty($public_product_ids)) {
            return false;
        }

        $product_id_to_check = $product->is_type('variation') ? $product->get_parent_id() : $product->get_id();

        return in_array($product_id_to_check, $public_product_ids);
    }

    private function is_definitely_techflex($product) {
        if (!$product || !is_a($product, 'WC_Product')) {
            return false;
        }
        $product_id_to_check = $product->is_type('variation') ? $product->get_parent_id() : $product->get_id();
        $techflex_terms = ['techflex', 'techflex-sleeving-and-heatshrink'];
        return has_term($techflex_terms, 'product_brand', $product_id_to_check) || has_term($techflex_terms, 'product_cat', $product_id_to_check);
    }

    public function add_deduplication_script() {
        if (!is_product()) {
            return;
        }
        ?>
        <script type="text/javascript">
            (function ($) {
                const runPriceDeduplication = function () {
                    const pricePlaceholders = $('.product .hypex-price-placeholder');
                    if (pricePlaceholders.length > 1) {
                        pricePlaceholders.show();
                        pricePlaceholders.not(':first').hide();
                    }
                };
                $(document).ready(function () {
                    runPriceDeduplication();
                });
                $(document.body).on('show_variation', function () {
                    setTimeout(runPriceDeduplication, 100);
                });
            })(jQuery);
        </script>
        <?php
    }
}
