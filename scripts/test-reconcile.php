<?php
/** php scripts/test-reconcile.php — quando um pedido pendente entra na reconciliação. */
require __DIR__ . '/bootstrap-test.php';

class WFMP_Pix_Expiry { public const HOOK = 'wfmp_pix_expiry'; }
require dirname( __DIR__ ) . '/includes/class-reconcile.php';

$now = 1800000000;
check( 'recém-criado espera o webhook', WFMP_Reconcile::is_due( $now - 120, 0, $now ), false );
check( 'depois de 10 min, nunca consultado', WFMP_Reconcile::is_due( $now - 700, 0, $now ), true );
check( 'consultado há 5 min não repete', WFMP_Reconcile::is_due( $now - 7200, $now - 300, $now ), false );
check( 'consultado há 40 min repete', WFMP_Reconcile::is_due( $now - 7200, $now - 2400, $now ), true );
check( 'pedido com 30 dias entra', WFMP_Reconcile::is_due( $now - 30 * 86400, 0, $now ), true );
check( 'pedido com 50 dias sai', WFMP_Reconcile::is_due( $now - 50 * 86400, 0, $now ), false );
check( 'sem data de criação sai', WFMP_Reconcile::is_due( 0, 0, $now ), false );

finish();
