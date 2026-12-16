<?php
namespace WPBisect\Tests;

use PHPUnit\Framework\TestCase;
use WPBisect\Inventory;

final class InventoryTest extends TestCase {

	/** @return array<string, array<string, string>> */
	private function headers() {
		return array(
			'woocommerce/woocommerce.php'             => array( 'Name' => 'WooCommerce', 'Version' => '9.0', 'WC' => '', 'Woo' => '' ),
			'wc-ext/wc-ext.php'                       => array( 'Name' => 'Ext', 'Version' => '1', 'WC' => '8.0' ),
			'woo-tagged/woo-tagged.php'               => array( 'Name' => 'Tagged', 'Woo' => '12345:abc' ),
			'addon/addon.php'                         => array( 'Name' => 'Addon', 'RequiresPlugins' => 'builder, missing-one, Not A Slug!' ),
			'builder/builder.php'                     => array( 'Name' => 'Builder' ),
			'hello.php'                               => array( 'Name' => 'Hello' ),
			'network-only/network-only.php'           => array( 'Name' => 'Net' ),
		);
	}

	public function test_slug_rules_match_wordpress() {
		$this->assertSame( 'woocommerce', Inventory::slug( 'woocommerce/woocommerce.php' ) );
		$this->assertSame( 'hello', Inventory::slug( 'hello.php' ) );
	}

	public function test_dependencies_from_headers() {
		$inv = Inventory::build( array_keys( $this->headers() ), array(), $this->headers() );
		$this->assertSame( array( 'woocommerce' ), $inv->deps['wc-ext'], 'WC requires at least implies WooCommerce' );
		$this->assertSame( array( 'woocommerce' ), $inv->deps['woo-tagged'], 'Woo header implies WooCommerce' );
		$this->assertSame( array(), $inv->deps['woocommerce'] );
		$this->assertSame( array( 'builder' ), $inv->deps['addon'] );
		$this->assertContains( 'addon requires missing-one, which is not active.', $inv->warnings );
	}

	public function test_network_plugins_are_candidates_and_flagged() {
		$h   = $this->headers();
		$inv = Inventory::build( array( 'hello.php', 'builder/builder.php' ), array( 'network-only/network-only.php', 'builder/builder.php' ), $h );
		$this->assertSame( array( 'network-only', 'builder', 'hello' ), $inv->ids() );
		$this->assertTrue( $inv->candidates['network-only']['network'] );
		$this->assertTrue( $inv->candidates['builder']['network'], 'active both ways: still one candidate' );
		$this->assertFalse( $inv->candidates['hello']['network'] );
	}

	public function test_keep_and_only() {
		$h   = $this->headers();
		$inv = Inventory::build( array_keys( $h ), array(), $h, array( 'woocommerce' ) );
		$this->assertNotContains( 'woocommerce', $inv->ids() );
		$this->assertSame( array( 'woocommerce' ), $inv->kept );
		$this->assertSame( array(), $inv->deps['wc-ext'], 'a kept requirement is always active, so it is not a candidate dependency' );

		$inv = Inventory::build( array_keys( $h ), array(), $h, array(), array( 'hello.php', 'addon', 'nope' ) );
		$this->assertSame( array( 'addon', 'hello' ), $inv->ids() );
		$this->assertContains( '--keep/--only: no active plugin matches "nope".', $inv->warnings );
	}

	public function test_missing_plugin_file_is_reported_not_bisected() {
		$inv = Inventory::build( array( 'gone/gone.php', 'hello.php' ), array(), $this->headers() );
		$this->assertSame( array( 'hello' ), $inv->ids() );
		$this->assertStringContainsString( 'gone/gone.php', $inv->warnings[0] );
	}

	public function test_skip_for_splits_plugins_and_theme() {
		$h   = $this->headers();
		$inv = Inventory::build( array( 'hello.php', 'builder/builder.php' ), array(), $h );
		$inv->add_theme( 'parent', 'child', 'Child', array( 'template' => 'twentytwentyfive', 'stylesheet' => 'twentytwentyfive' ) );
		$this->assertSame( 'theme:child', $inv->ids()[0] );
		$skip = $inv->skip_for( array( 'builder' ) );
		$this->assertSame( array( 'hello.php' ), $skip['plugins'] );
		$this->assertSame( array( 'hello' ), $skip['slugs'] );
		$this->assertTrue( $skip['theme'] );
		$this->assertFalse( $inv->skip_for( $inv->ids() )['theme'] );
	}
}
