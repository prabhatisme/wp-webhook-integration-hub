<?php

use PHPUnit\Framework\TestCase;
use WebhookHub\Signature;

final class SignatureTest extends TestCase {
	public function test_signature_covers_exact_body_and_timestamp(): void {
		$body = '{"event":"saved"}';
		$signature = Signature::sign( 'test-secret', 1700000000, $body );
		self::assertSame( 'sha256=dee5eebfa7899d8e93a6172455c9664dfc0dec9205ac29f950c14fdc2ced7184', $signature );
		self::assertTrue( Signature::verify( 'test-secret', '1700000000', $body, $signature, 1700000300 ) );
		self::assertFalse( Signature::verify( 'test-secret', '1700000000', $body, $signature, 1700000301 ) );
		self::assertFalse( Signature::verify( 'test-secret', '1700000000', $body, $signature, 1699999699 ) );
		self::assertFalse( Signature::verify( 'test-secret', '1700000000', $body . ' ', $signature, 1700000000 ) );
		self::assertFalse( Signature::verify( 'test-secret', '1700000001', $body, $signature, 1700000000 ) );
		self::assertFalse( Signature::verify( 'other-secret', '1700000000', $body, $signature, 1700000000 ) );
		self::assertFalse( Signature::verify( '', '1700000000', $body, $signature, 1700000000 ) );
	}
}
