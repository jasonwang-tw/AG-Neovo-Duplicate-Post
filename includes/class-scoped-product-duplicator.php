<?php
namespace AGNeovo\DuplicatePost;
defined( 'ABSPATH' ) || exit;

/** Limits only this native duplicator's reads; the original translation store is never changed. */
final class ScopedProductLanguageStore {
    private $store;
    private $languages;

    public function __construct( $store, array $languages ) {
        $this->store = $store;
        $this->languages = array_fill_keys( $languages, true );
    }

    public function get_translations( $id ): array {
        return array_intersect_key( $this->store->get_translations( $id ), $this->languages );
    }

    public function __call( $method, $arguments ) {
        return call_user_func_array( [ $this->store, $method ], $arguments );
    }
}

/** Reuses Polylang's native parent/variation/SKU logic without registering another set of hooks. */
final class ScopedProductDuplicator extends \PLLWC_Admin_Product_Duplicate {
    public function __construct( $store ) {
        $this->data_store = $store;
    }
}
