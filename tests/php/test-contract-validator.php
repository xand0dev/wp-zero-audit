<?php
/**
 * The contract fixtures validate in PHP too, so the helper itself is trustworthy.
 *
 * @package WPZeroAudit
 */

/**
 * Contract_Validator on contracts/fixtures.
 */
class Test_Contract_Validator extends WP_UnitTestCase {

	/**
	 * Reads a contract fixture.
	 *
	 * @param string $name File name.
	 */
	private function fixture( string $name ): array {
		return json_decode( Result_Factory::fixture( '../../../contracts/fixtures/' . $name ), true );
	}

	/**
	 * Valid fixtures pass.
	 */
	public function test_contract_fixtures_are_valid(): void {
		$this->assertSame( array(), Contract_Validator::errors( $this->fixture( 'sample-audit-response.json' ), Contract_Validator::AUDIT_RESULT ) );
		$this->assertSame( array(), Contract_Validator::errors( $this->fixture( 'sample-result.json' ), Contract_Validator::AUDIT_RESULT ) );
		$this->assertSame( array(), Contract_Validator::errors( $this->fixture( 'sample-pagespeed.json' ), Contract_Validator::PAGESPEED_RESULT ) );
		$this->assertSame( array(), Contract_Validator::errors( $this->fixture( 'sample-pagespeed-skipped.json' ), Contract_Validator::PAGESPEED_RESULT ) );
	}

	/**
	 * Broken data fails, including if/then rules.
	 */
	public function test_broken_data_is_rejected(): void {
		$data                                  = $this->fixture( 'sample-audit-response.json' );
		$data['checks'][2]['recommendation'] = null;
		$this->assertNotSame( array(), Contract_Validator::errors( $data, Contract_Validator::AUDIT_RESULT ) );

		$data                       = $this->fixture( 'sample-audit-response.json' );
		$data['requests']['target'] = 21;
		$this->assertNotSame( array(), Contract_Validator::errors( $data, Contract_Validator::AUDIT_RESULT ) );

		$data                                  = $this->fixture( 'sample-pagespeed.json' );
		$data['checks'][0]['metrics']['cls'] = -1;
		$this->assertNotSame( array(), Contract_Validator::errors( $data, Contract_Validator::PAGESPEED_RESULT ) );
	}
}
