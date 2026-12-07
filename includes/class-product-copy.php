<?php
namespace AGNeovo\DuplicatePost;
defined( 'ABSPATH' ) || exit;

final class ProductCopy {
    const ACTION = 'agneovo_duplicate_product';
    const CHOOSE = 'agneovo_duplicate_product_choose';

    public static function boot() {
        add_filter( 'post_row_actions', [ __CLASS__, 'row_actions' ], 30, 2 );
        add_action( 'admin_action_' . self::CHOOSE, [ __CLASS__, 'choose' ] );
        add_action( 'admin_action_' . self::ACTION, [ __CLASS__, 'handle' ] );
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
    }

    private static function native_callback( $hook, $class, $method ) {
        $filter = $GLOBALS['wp_filter'][$hook] ?? null;
        if ( ! $filter ) { return null; }
        foreach ( $filter->callbacks as $priority => $callbacks ) {
            foreach ( $callbacks as $callback ) {
                $fn = $callback['function'];
                if ( is_array( $fn ) && is_object( $fn[0] ) && is_a( $fn[0], $class ) && $fn[1] === $method ) {
                    return [ 'function' => $fn, 'priority' => $priority, 'accepted_args' => $callback['accepted_args'] ];
                }
            }
        }
        return null;
    }

    /** Replace one callback while retaining the order of integrations sharing its priority. */
    private static function replace_translation_callback( $from, $to, $priority ) {
        $hook = 'woocommerce_product_duplicate';
        $callbacks = array_values( $GLOBALS['wp_filter'][$hook]->callbacks[$priority] ?? [] );
        foreach ( $callbacks as $callback ) { remove_action( $hook, $callback['function'], $priority ); }
        foreach ( $callbacks as $callback ) {
            add_action( $hook, $callback['function'] === $from ? $to : $callback['function'], $priority, $callback['accepted_args'] );
        }
    }

    public static function ready() {
        if ( ! function_exists( 'wc_get_product' ) || ! self::native_callback( 'admin_action_duplicate_product', 'WC_Admin_Duplicate_Product', 'duplicate_product_action' ) ) { return false; }
        return ! function_exists( 'pll_get_post_language' ) || ( class_exists( 'PLLWC_Data_Store' ) && (bool) self::native_callback( 'woocommerce_product_duplicate', 'PLLWC_Admin_Product_Duplicate', 'product_duplicate' ) );
    }

    public static function can_copy( $post ) {
        $post = get_post( $post );
        $type = get_post_type_object( 'product' );
        return self::ready() && $post && $post->post_type === 'product' && $type
            && ! in_array( $post->post_status, [ 'trash', 'auto-draft' ], true )
            && ! get_post_meta( $post->ID, '_dp_is_rewrite_republish_copy', true )
            && current_user_can( apply_filters( 'woocommerce_duplicate_product_capability', 'manage_woocommerce' ) )
            && current_user_can( 'read_post', $post->ID ) && current_user_can( 'edit_post', $post->ID )
            && current_user_can( $type->cap->create_posts );
    }

    public static function languages( $id ) {
        $map = function_exists( 'pll_get_post_translations' ) ? pll_get_post_translations( $id ) : [];
        $language = function_exists( 'pll_get_post_language' ) ? pll_get_post_language( $id ) : false;
        if ( ! $map ) { $map = [ $language ?: '_default' => (int) $id ]; }
        $result = [];
        foreach ( $map as $slug => $product_id ) {
            if ( get_post_type( $product_id ) !== 'product' ) { continue; }
            $name = function_exists( 'pll_get_post_language' ) ? pll_get_post_language( $product_id, 'name' ) : false;
            $result[$slug] = [ 'id' => (int) $product_id, 'name' => $name ?: __( 'Site language', 'agneovo-duplicate-post' ) ];
        }
        return $result;
    }

    /** Source-language category choices, cached only for rendering this request's rows. */
    public static function categories( $id, $refresh = false ) {
        static $cache = [];
        $language = function_exists( 'pll_get_post_language' ) ? pll_get_post_language( $id ) : false;
        $key = $language ?: '_default';
        if ( ! $refresh && isset( $cache[$key] ) ) { return $cache[$key]; }
        $args = [ 'taxonomy' => 'product_cat', 'hide_empty' => false, 'orderby' => 'name', 'order' => 'ASC' ];
        if ( $language ) { $args['lang'] = $language; }
        $terms = get_terms( $args ); $choices = [];
        if ( ! is_wp_error( $terms ) ) {
            foreach ( $terms as $term ) {
                $path = get_term_parents_list( $term->term_id, 'product_cat', [ 'separator' => ' › ', 'link' => false ] );
                $label = is_wp_error( $path ) ? $term->name : preg_replace( '/\s*›\s*$/u', '', $path );
                $choices[$term->term_id] = html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES, 'UTF-8' );
            }
        }
        $cache[$key] = $choices;
        return $choices;
    }

    /** Validate the full category translation map before any product is created. */
    public static function category_plan( $id, array $targets, $mode, $ids ) {
        if ( ! is_string( $mode ) || ! in_array( $mode, [ 'none', 'selected' ], true ) ) {
            return new \WP_Error( 'agneovo_product_categories', __( 'Choose a valid category option.', 'agneovo-duplicate-post' ) );
        }
        $plan = array_fill_keys( array_keys( $targets ), [] );
        if ( $mode === 'none' ) { return $plan; }
        $taxonomy = get_taxonomy( 'product_cat' );
        if ( ! $taxonomy || ! current_user_can( $taxonomy->cap->assign_terms ) ) {
            return new \WP_Error( 'agneovo_product_category_permission', __( 'You cannot assign product categories.', 'agneovo-duplicate-post' ) );
        }
        $available = self::categories( $id, true );
        if ( ! is_array( $ids ) || ! $ids || count( $ids ) > count( $available ) ) {
            return new \WP_Error( 'agneovo_product_categories', __( 'Select at least one valid product category.', 'agneovo-duplicate-post' ) );
        }
        foreach ( $ids as $category_id ) {
            if ( ( ! is_int( $category_id ) && ! is_string( $category_id ) ) || ! ctype_digit( (string) $category_id ) || ! isset( $available[(int) $category_id] ) ) {
                return new \WP_Error( 'agneovo_product_categories', __( 'Select at least one valid product category.', 'agneovo-duplicate-post' ) );
            }
            $category_id = (int) $category_id;
            $source_language = function_exists( 'pll_get_term_language' ) ? pll_get_term_language( $category_id ) : false;
            foreach ( $targets as $language => $entry ) {
                $mapped = $source_language && function_exists( 'pll_get_term' ) ? pll_get_term( $category_id, $language ) : $category_id;
                $term = $mapped ? get_term( $mapped, 'product_cat' ) : null;
                $mapped_language = $mapped && function_exists( 'pll_get_term_language' ) ? pll_get_term_language( $mapped ) : false;
                if ( ! $term || is_wp_error( $term ) || ( $source_language && $mapped_language !== $language ) ) {
                    return new \WP_Error( 'agneovo_product_category_translation', sprintf( __( 'Category "%1$s" has no translation for "%2$s". Choose another category or no categories.', 'agneovo-duplicate-post' ), $available[$category_id], $entry['name'] ) );
                }
                $plan[$language][] = (int) $mapped;
            }
        }
        foreach ( $plan as &$selected ) { $selected = array_values( array_unique( $selected ) ); sort( $selected ); }
        unset( $selected );
        return $plan;
    }

    public static function data( $post ) {
        $languages = self::languages( $post->ID );
        $current = '';
        foreach ( $languages as $slug => $entry ) { if ( $entry['id'] === $post->ID ) { $current = $slug; break; } }
        return [ 'id' => $post->ID, 'title' => get_the_title( $post ), 'nonce' => wp_create_nonce( self::ACTION . '_' . $post->ID ), 'current' => $current, 'languages' => $languages, 'categories' => self::categories( $post->ID ) ];
    }

    public static function row_actions( $actions, $post ) {
        if ( ! self::can_copy( $post ) ) { return $actions; }
        $url = wp_nonce_url( add_query_arg( [ 'action' => self::CHOOSE, 'post' => $post->ID ], admin_url( 'admin.php' ) ), self::ACTION . '_' . $post->ID );
        $actions['duplicate'] = '<a class="agneovo-duplicate-product" href="' . esc_url( $url ) . '" data-agneovo-copy="' . esc_attr( wp_json_encode( self::data( $post ) ) ) . '" aria-haspopup="dialog">' . esc_html__( 'Clone', 'agneovo-duplicate-post' ) . '</a>';
        return $actions;
    }

    public static function enqueue() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || $screen->id !== 'edit-product' || ! self::ready() ) { return; }
        $base = plugin_dir_url( dirname( __DIR__ ) . '/agneovo-duplicate-post.php' );
        wp_enqueue_style( 'agneovo-duplicate-products', $base . 'assets/products.css', [], '1.3.0' );
        wp_enqueue_script( 'agneovo-duplicate-products', $base . 'assets/products.js', [], '1.3.0', true );
        add_action( 'admin_footer', [ __CLASS__, 'dialog' ] );
    }

    public static function dialog() {
        echo '<dialog id="agneovo-duplicate-product-dialog" class="agneovo-duplicate-product-dialog" aria-labelledby="agneovo-product-copy-title">';
        self::form();
        echo '</dialog>';
    }

    public static function form( $post = null ) {
        $data = $post ? self::data( $post ) : [ 'id' => '', 'title' => '', 'nonce' => '', 'languages' => [], 'current' => '', 'categories' => [] ];
        ?>
        <form class="agneovo-product-copy-form" method="post" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
            <h2 id="agneovo-product-copy-title"><?php esc_html_e( 'Copy product', 'agneovo-duplicate-post' ); ?></h2>
            <p class="agneovo-product-copy-name"><?php echo esc_html( $data['title'] ); ?></p>
            <p><?php esc_html_e( 'Copies are drafts. Multiple language copies form a new linked group; the original products stay unchanged.', 'agneovo-duplicate-post' ); ?></p>
            <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
            <input type="hidden" name="post" value="<?php echo esc_attr( $data['id'] ); ?>">
            <input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $data['nonce'] ); ?>">
            <fieldset class="agneovo-product-copy-modes"><legend class="screen-reader-text"><?php esc_html_e( 'Copy scope', 'agneovo-duplicate-post' ); ?></legend>
            <?php foreach ( [ 'current' => 'Copy current language', 'all' => 'Copy all languages', 'selected' => 'Copy selected languages' ] as $mode => $label ) : ?>
                <p><label><input type="radio" name="scope" value="<?php echo esc_attr( $mode ); ?>" <?php checked( $mode, 'current' ); ?>> <?php echo esc_html( __( $label, 'agneovo-duplicate-post' ) ); ?></label></p>
            <?php endforeach; ?>
            </fieldset>
            <fieldset class="agneovo-product-copy-languages"><legend><?php esc_html_e( 'Existing product languages', 'agneovo-duplicate-post' ); ?></legend>
                <div class="agneovo-product-copy-language-list"><?php foreach ( $data['languages'] as $slug => $entry ) : ?>
                    <label><input type="checkbox" name="languages[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( $slug, $data['current'] ); ?>> <?php echo esc_html( $entry['name'] . ' (' . $slug . ')' ); ?></label>
                <?php endforeach; ?></div>
            </fieldset>
            <fieldset class="agneovo-product-copy-category-modes"><legend><?php esc_html_e( 'Product categories', 'agneovo-duplicate-post' ); ?></legend>
                <p><label><input type="radio" name="category_mode" value="none" checked> <?php esc_html_e( 'No categories', 'agneovo-duplicate-post' ); ?></label></p>
                <p><label><input type="radio" name="category_mode" value="selected"> <?php esc_html_e( 'Choose categories', 'agneovo-duplicate-post' ); ?></label></p>
            </fieldset>
            <fieldset class="agneovo-product-copy-categories"><legend class="screen-reader-text"><?php esc_html_e( 'Available product categories', 'agneovo-duplicate-post' ); ?></legend>
                <div class="agneovo-product-copy-category-list"><?php foreach ( $data['categories'] as $category_id => $label ) : ?>
                    <label><input type="checkbox" name="categories[]" value="<?php echo esc_attr( $category_id ); ?>"> <?php echo esc_html( $label ); ?></label>
                <?php endforeach; ?></div>
                <p class="description"><?php esc_html_e( 'Categories are selected in the source language and mapped to each copied language. Missing translations must be resolved before copying.', 'agneovo-duplicate-post' ); ?></p>
            </fieldset>
            <p class="agneovo-product-copy-category-validation" role="status" hidden><?php esc_html_e( 'Select at least one category.', 'agneovo-duplicate-post' ); ?></p>
            <p class="description"><?php esc_html_e( 'Creation time is the time of this copy operation, including translated copies and variations.', 'agneovo-duplicate-post' ); ?></p>
            <p class="agneovo-product-copy-validation" role="status" hidden><?php esc_html_e( 'Select at least one language.', 'agneovo-duplicate-post' ); ?></p>
            <p class="agneovo-product-copy-buttons"><button type="submit" class="button button-primary"><?php esc_html_e( 'Create drafts', 'agneovo-duplicate-post' ); ?></button>
                <?php if ( $post ) : ?><a class="button" href="<?php echo esc_url( admin_url( 'edit.php?post_type=product' ) ); ?>"><?php esc_html_e( 'Cancel', 'agneovo-duplicate-post' ); ?></a>
                <?php else : ?><button type="button" class="button agneovo-product-copy-cancel"><?php esc_html_e( 'Cancel', 'agneovo-duplicate-post' ); ?></button><?php endif; ?>
            </p>
        </form>
        <?php
    }

    public static function choose() {
        $id = isset( $_GET['post'] ) && is_scalar( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
        if ( ! $id || ! self::can_copy( $id ) ) { wp_die( esc_html__( 'You cannot copy this item.', 'agneovo-duplicate-post' ), '', [ 'response' => 403 ] ); }
        check_admin_referer( self::ACTION . '_' . $id );
        $GLOBALS['title'] = __( 'Copy product', 'agneovo-duplicate-post' );
        require ABSPATH . 'wp-admin/admin-header.php';
        echo '<div class="wrap" id="agneovo-product-copy-page">';
        self::form( get_post( $id ) );
        echo '</div>';
        require ABSPATH . 'wp-admin/admin-footer.php';
        exit;
    }

    public static function handle() {
        $id = isset( $_POST['post'] ) && is_scalar( $_POST['post'] ) ? absint( $_POST['post'] ) : 0;
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' || ! $id || ! self::can_copy( $id ) ) {
            wp_die( esc_html__( 'You cannot copy this item.', 'agneovo-duplicate-post' ), '', [ 'response' => 403 ] );
        }
        check_admin_referer( self::ACTION . '_' . $id );
        $result = self::copy( $id, $_POST['scope'] ?? '', $_POST['languages'] ?? [], $_POST['category_mode'] ?? 'none', $_POST['categories'] ?? [] );
        if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ), '', [ 'response' => 400 ] ); }
        wp_safe_redirect( get_edit_post_link( $result['id'], 'raw' ) );
        exit;
    }

    /** All authorization happens before the first write. Request handlers additionally check POST and nonce. */
    public static function targets( $id, $scope, $selected = [] ) {
        if ( ! is_numeric( $id ) || (int) $id < 1 || ! self::can_copy( $id ) ) { return new \WP_Error( 'agneovo_product_forbidden', __( 'You cannot copy this item.', 'agneovo-duplicate-post' ) ); }
        if ( ! is_string( $scope ) || ! in_array( $scope, [ 'current', 'all', 'selected' ], true ) ) {
            return new \WP_Error( 'agneovo_product_scope', __( 'Choose a valid copy scope.', 'agneovo-duplicate-post' ) );
        }
        $available = self::languages( $id );
        if ( $scope === 'current' ) { $targets = array_filter( $available, static function ( $entry ) use ( $id ) { return $entry['id'] === (int) $id; } ); }
        elseif ( $scope === 'all' ) { $targets = $available; }
        else {
            if ( ! is_array( $selected ) || ! $selected || count( $selected ) > count( $available ) ) {
                return new \WP_Error( 'agneovo_product_languages', __( 'Select at least one valid product language.', 'agneovo-duplicate-post' ) );
            }
            foreach ( $selected as $slug ) {
                if ( ! is_string( $slug ) || ! isset( $available[$slug] ) ) { return new \WP_Error( 'agneovo_product_languages', __( 'Select at least one valid product language.', 'agneovo-duplicate-post' ) ); }
            }
            $targets = array_intersect_key( $available, array_fill_keys( $selected, true ) );
        }
        if ( ! $targets ) { return new \WP_Error( 'agneovo_product_languages', __( 'Select at least one valid product language.', 'agneovo-duplicate-post' ) ); }
        foreach ( $targets as $entry ) { if ( ! self::can_copy( $entry['id'] ) ) { return new \WP_Error( 'agneovo_product_forbidden', __( 'You cannot copy this item.', 'agneovo-duplicate-post' ) ); } }
        return $targets;
    }

    public static function copy( $id, $scope, $selected = [], $category_mode = 'none', $category_ids = [] ) {
        $targets = self::targets( $id, $scope, $selected );
        if ( is_wp_error( $targets ) ) { return $targets; }
        $category_plan = self::category_plan( $id, $targets, $category_mode, $category_ids );
        if ( is_wp_error( $category_plan ) ) { return $category_plan; }
        $root = (int) reset( $targets )['id'];
        foreach ( $targets as $entry ) { if ( $entry['id'] === (int) $id ) { $root = (int) $id; break; } }
        $source = wc_get_product( $root );
        if ( ! $source ) { return new \WP_Error( 'agneovo_product_missing', __( 'The draft could not be created.', 'agneovo-duplicate-post' ) ); }
        $native = self::native_callback( 'admin_action_duplicate_product', 'WC_Admin_Duplicate_Product', 'duplicate_product_action' );
        $pll = self::native_callback( 'woocommerce_product_duplicate', 'PLLWC_Admin_Product_Duplicate', 'product_duplicate' );
        $checker = function_exists( 'PLL' ) ? [ PLL()->posts, 'set_object_terms' ] : null;
        $checker_priority = $checker ? has_action( 'set_object_terms', $checker ) : false;
        $batch = wp_generate_uuid4(); $created = []; $swapped = false; $created_at = time();
        $source_ids = array_column( $targets, 'id' );
        $mark = static function ( $duplicate, $original ) use ( $source_ids, $batch, $category_plan, $created_at ) {
            if ( ! in_array( $original->get_id(), $source_ids, true ) && ! in_array( $original->get_parent_id(), $source_ids, true ) ) { throw new \RuntimeException( 'Unexpected product source.' ); }
            $duplicate->set_date_created( $created_at );
            if ( ! $original->is_type( 'variation' ) ) {
                $language = function_exists( 'pll_get_post_language' ) ? pll_get_post_language( $original->get_id() ) : '_default';
                $duplicate->set_category_ids( $category_plan[$language ?: '_default'] ?? [] );
            }
            $duplicate->update_meta_data( '_agneovo_duplicate_source', $original->get_id() );
            $duplicate->update_meta_data( '_agneovo_duplicate_batch', $batch );
        };
        $track = static function ( $new_id, $product = null ) use ( &$created, $batch ) {
            if ( $product instanceof \WC_Product && $product->get_meta( '_agneovo_duplicate_batch' ) === $batch ) { $created[(int) $new_id] = (int) $new_id; }
        };
        add_action( 'woocommerce_product_duplicate_before_save', $mark, 1, 2 );
        add_action( 'woocommerce_new_product', $track, 0, 2 );
        add_action( 'woocommerce_new_product_variation', $track, 0, 2 );
        try {
            if ( $pll ) {
                require_once __DIR__ . '/class-scoped-product-duplicator.php';
                $store = new ScopedProductLanguageStore( \PLLWC_Data_Store::load( 'product_language' ), array_keys( $targets ) );
                $scoped = new ScopedProductDuplicator( $store );
                self::replace_translation_callback( $pll['function'], [ $scoped, 'product_duplicate' ], $pll['priority'] );
                $swapped = true;
                $pll['function'][0]->duplicate_product_action();
            }
            $duplicate = $native['function'][0]->product_duplicate( $source );
            do_action( 'woocommerce_product_duplicate', $duplicate, $source );
            wc_do_deprecated_action( 'woocommerce_duplicate_product', [ $duplicate->get_id(), get_post( $root ) ], '3.0', 'Use woocommerce_product_duplicate action instead.' );
            $translations = function_exists( 'pll_get_post_translations' ) ? pll_get_post_translations( $duplicate->get_id() ) : [ '_default' => $duplicate->get_id() ];
            if ( array_diff_key( $targets, $translations ) || array_diff_key( $translations, $targets ) || array_intersect( array_values( $translations ), $source_ids ) ) { throw new \RuntimeException( 'Unexpected translation group.' ); }
            foreach ( $translations as $new_id ) { if ( ! isset( $created[$new_id] ) || get_post_status( $new_id ) !== 'draft' ) { throw new \RuntimeException( 'Invalid product draft.' ); } }
            // WooCommerce adds its default category when saving an empty category list.
            // Finish the requested exact assignments after all native saves, without changing site defaults.
            foreach ( $translations as $language => $new_id ) {
                if ( $category_plan[$language] ) {
                    $assigned = wp_set_object_terms( $new_id, $category_plan[$language], 'product_cat', false );
                } else {
                    $current = wp_get_object_terms( $new_id, 'product_cat', [ 'fields' => 'ids' ] );
                    if ( is_wp_error( $current ) ) { throw new \RuntimeException( 'Category lookup failed.' ); }
                    // Removing these new-object relationships avoids WC_Post_Data::force_default_term,
                    // which intentionally re-adds the site default when set_object_terms receives [].
                    $assigned = $current ? wp_remove_object_terms( $new_id, array_map( 'intval', $current ), 'product_cat' ) : true;
                }
                if ( is_wp_error( $assigned ) || $assigned === false ) { throw new \RuntimeException( 'Category assignment failed.' ); }
                clean_post_cache( $new_id );
                wc_delete_product_transients( $new_id );
            }
            foreach ( $translations as $language => $new_id ) {
                $actual = wp_get_object_terms( $new_id, 'product_cat', [ 'fields' => 'ids' ] );
                if ( is_wp_error( $actual ) ) { throw new \RuntimeException( 'Category verification failed.' ); }
                $actual = array_map( 'intval', $actual ); sort( $actual );
                if ( $actual !== $category_plan[$language] ) { throw new \RuntimeException( 'Unexpected category assignment.' ); }
            }
            foreach ( $created as $new_id ) {
                if ( get_post_field( 'post_date_gmt', $new_id ) !== gmdate( 'Y-m-d H:i:s', $created_at ) ) { throw new \RuntimeException( 'Unexpected creation time.' ); }
            }
            return [ 'id' => $duplicate->get_id(), 'translations' => $translations, 'created' => array_values( $created ), 'created_at' => $created_at ];
        } catch ( \Throwable $error ) {
            // Only this call's tagged new products/variations can be removed.
            foreach ( array_reverse( $created ) as $new_id ) {
                $product = wc_get_product( $new_id );
                if ( ! $product || $product->get_meta( '_agneovo_duplicate_batch' ) !== $batch ) { continue; }
                $group = function_exists( 'pll_get_post_translations' ) ? pll_get_post_translations( $new_id ) : [];
                if ( array_diff( array_values( $group ), array_values( $created ) ) ) { continue; }
                $product->delete( true );
            }
            error_log( '[AG Neovo Duplicate Post] Product copy failed: ' . get_class( $error ) );
            return new \WP_Error( 'agneovo_product_copy', __( 'The draft could not be created.', 'agneovo-duplicate-post' ) );
        } finally {
            remove_action( 'woocommerce_product_duplicate_before_save', $mark, 1 );
            remove_action( 'woocommerce_new_product', $track, 0 );
            remove_action( 'woocommerce_new_product_variation', $track, 0 );
            if ( $swapped ) {
                self::replace_translation_callback( [ $scoped, 'product_duplicate' ], $pll['function'], $pll['priority'] );
            }
            if ( $checker_priority !== false && has_action( 'set_object_terms', $checker ) === false ) { add_action( 'set_object_terms', $checker, $checker_priority, 4 ); }
        }
    }
}
