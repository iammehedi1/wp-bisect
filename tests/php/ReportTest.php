<?php
namespace WPBisect\Tests;

use PHPUnit\Framework\TestCase;
use WPBisect\Report;

final class ReportTest extends TestCase {

	/** @return array<string, mixed> */
	private function result(): array {
		return array(
			'tool'        => 'wp-bisect',
			'version'     => 'test',
			'status'      => 'found',
			'exit_code'   => 0,
			'site'        => array( 'url' => 'https://example.test/', 'multisite' => false, 'wp' => '6.5', 'php' => '8.1' ),
			'mode'        => 'http',
			'target'      => 'https://example.test/',
			'checks'      => array( 'HTTP status below 500' ),
			'candidates'  => array(
				array(
					'id'      => 'a',
					'kind'    => 'plugin',
					'version' => '1.0.0',
					'network' => false,
				),
			),
			'kept'        => array(),
			'warnings'    => array(),
			'steps'       => array(
				array(
					'step'     => 1,
					'phase'    => 'all',
					'active'   => 1,
					'skipped'  => array(),
					'kept'     => array( 'a' ),
					'failed'   => false,
					'attempts' => 1,
					'evidence' => 'ok',
					'ms'       => 1,
				),
			),
			'causes'      => array(),
			'residual'    => false,
			'requests'    => 1,
			'duration_ms' => 1,
		);
	}

	public function test_markdown_cells_strip_crlf_and_escape_pipes() {
		$r                           = $this->result();
		$r['steps'][0]['evidence']   = "one\r\ntwo|three";
		$md                          = Report::markdown( $r );
		$this->assertStringNotContainsString( "\r", $md );
		$this->assertStringContainsString( 'one two\\|three', $md );
	}

	public function test_rows_truncate_without_splitting_utf8() {
		$r                         = $this->result();
		$r['steps'][0]['evidence'] = 'a' . str_repeat( '€', 100 );
		$rows                      = Report::rows( $r );
		$evidence                  = $rows[0]['evidence'];
		$this->assertSame( 1, preg_match( '//u', $evidence ) );
		$this->assertStringEndsWith( '...', $evidence );
		preg_match_all( '/./us', $evidence, $m );
		$this->assertLessThanOrEqual( 90, count( $m[0] ) );
	}

	public function test_rows_truncate_when_last_character_is_a_newline() {
		$r                         = $this->result();
		$r['steps'][0]['evidence'] = 'a' . str_repeat( '€', 88 ) . "a\n";
		$rows                      = Report::rows( $r );
		$evidence                  = $rows[0]['evidence'];
		$this->assertSame( 1, preg_match( '//u', $evidence ) );
		$this->assertStringEndsWith( '...', $evidence );
		$this->assertStringNotContainsString( "\n", $evidence );
	}
}
