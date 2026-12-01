<?php
/**
 * Limpeza na desinstalação. Sem Freemius, o uninstall.php é o caminho certo.
 * Só toca no que é deste plugin: options `dw_mercadopago*` e metas `_mercadopago_*`
 * (o plugin oficial usa `_mp_*`/`mp_*` e as options `woo-mercado-pago-*`; nada disso é apagado aqui).
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

wp_clear_scheduled_hook( 'wfmp_reconcile' );
if ( function_exists( 'wp_unschedule_hook' ) ) {
	wp_unschedule_hook( 'wfmp_pix_expiry' );
}

delete_option( 'woocommerce_dw_mercadopago_settings' );
delete_option( 'woocommerce_dw_mercadopago_pix_settings' );
delete_option( 'woocommerce_dw_mercadopago_boleto_settings' );

global $wpdb;

// Freios da consulta de pagamento pela página de obrigado.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_wfmp_' ) . '%', $wpdb->esc_like( '_transient_timeout_wfmp_' ) . '%' ) );

$meta_like = $wpdb->esc_like( '_mercadopago_' ) . '%';
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $meta_like ) );

$orders_meta = $wpdb->prefix . 'wc_orders_meta';
$found       = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $orders_meta ) );
if ( $found === $orders_meta ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$orders_meta} WHERE meta_key LIKE %s", $meta_like ) );
}
