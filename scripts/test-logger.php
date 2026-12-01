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
check( 'e-mail', $r( 'fulano@example.com' ), '[redacted_email]' );
check( 'cartão', $r( 'pan 5480 8328 0103 3311 fim' ), 'pan [redacted_pan] fim' );
check( 'texto neutro intacto', $r( 'POST /v1/orders -> 201' ), 'POST /v1/orders -> 201' );

finish();
