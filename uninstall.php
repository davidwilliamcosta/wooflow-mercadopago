<?php
/**
 * Limpeza na desinstalação. Sem Freemius, o uninstall.php é o caminho certo.
 * Só toca no que é deste plugin: options `dw_mercadopago*` e metas `_mercadopago_*`
 * (o plugin oficial usa `_mp_*`/`mp_*` e as options `woo-mercado-pago-*`; nada disso é apagado aqui).
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'woocommerce_dw_mercadopago_settings' );
delete_option( 'woocommerce_dw_mercadopago_pix_settings' );
delete_option( 'woocommerce_dw_mercadopago_boleto_settings' );

global $wpdb;

$meta_like = $wpdb->esc_like( '_mercadopago_' ) . '%';
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $meta_like ) );

$orders_meta = $wpdb->prefix . 'wc_orders_meta';
$found       = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $orders_meta ) );
if ( $found === $orders_meta ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$orders_meta} WHERE meta_key LIKE %s", $meta_like ) );
}
