<?php
/** php scripts/test-logger.php — redação de segredos no log. */
require __DIR__ . '/bootstrap-test.php';
require dirname( __DIR__ ) . '/includes/class-logger.php';

echo "WFMP_Logger::redact\n";
$r = static fn( string $s ): string => WFMP_Logger::redact( $s );

check( 'Bearer', $r( 'Authorization: Bearer APP_USR-1234567890-abcdef-xyz' ), 'Authorization: Bearer [redacted]' );
check( 'token solto APP_USR', str_contains( $r( 'erro com APP_USR-123456789012-111111-abcdef' ), 'APP_USR' ), false );
check( 'token solto TEST', str_contains( $r( 'usando TEST-123456789012-111111-abcdef' ), 'TEST-1' ), false );
check( 'access_token em JSON', $r( '{"access_token":"segredo123"}' ), '{"access_token":"[redacted]"}' );
check( 'cvv', $r( '"security_code":"123"' ), '"security_code":"[redacted]"' );
check( 'cpf com máscara', $r( 'cpf 123.456.789-09 ok' ), 'cpf [redacted_cpf] ok' );
check( 'cpf sem máscara', $r( 'cpf 12345678909 ok' ), 'cpf [redacted_cpf] ok' );
check( 'cnpj', $r( '12.345.678/0001-95' ), '[redacted_cnpj]' );
check( 'cnpj sem máscara', $r( 'doc 12345678000195 ok' ), 'doc [redacted_cnpj] ok' );
check( 'cnpj alfanumérico com máscara', $r( 'doc 12.ABC.345/01DE-35 ok' ), 'doc [redacted_cnpj] ok' );
check( 'cnpj alfanumérico minúsculo com máscara', $r( 'doc 12.abc.345/01de-35 ok' ), 'doc [redacted_cnpj] ok' );
check( 'cnpj alfanumérico sem máscara', $r( '{"number":"12ABC34501DE35"}' ), '{"number":"[redacted_cnpj]"}' );
check( 'id ORD real intacto', $r( 'GET /v1/orders/ORDTST01M8RK1BEJQAV01NA1ZTPJKGYP -> 200' ), 'GET /v1/orders/ORDTST01M8RK1BEJQAV01NA1ZTPJKGYP -> 200' );
check( 'id ORD com 14 chars intacto', $r( 'order ORD01234567890 ok' ), 'order ORD01234567890 ok' );
check( 'id PAY com 14 chars intacto', $r( 'pay PAY01234567890 ok' ), 'pay PAY01234567890 ok' );
check( 'id PAY alfanumérico 14 chars intacto', $r( 'pay PAY01M8RK1BE90 ok' ), 'pay PAY01M8RK1BE90 ok' );
check( 'id REF com 14 chars intacto', $r( 'ref REF01234567890 ok' ), 'ref REF01234567890 ok' );
check( 'e-mail', $r( 'fulano@example.com' ), '[redacted_email]' );
check( 'cartão', $r( 'pan 5480 8328 0103 3311 fim' ), 'pan [redacted_pan] fim' );
check( 'texto neutro intacto', $r( 'POST /v1/orders -> 201' ), 'POST /v1/orders -> 201' );

finish();
