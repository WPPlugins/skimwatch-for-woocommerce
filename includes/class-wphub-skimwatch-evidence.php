<?php
/**
 * Evidence exports: the script register (PCI DSS 6.4.3 inventory with authorisation and justification).
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Exports.
 */
final class WPHub_SkimWatch_Evidence {

	/**
	 * Script register as CSV.
	 *
	 * @param bool $include_removed Whether removed scripts are listed too.
	 * @return string
	 */
	public static function register_csv( $include_removed = false ) {
		$list = WPHub_SkimWatch_Store::scripts(
			array(
				'per_page'        => 100000,
				'orderby'         => 'first_seen',
				'order'           => 'asc',
				'include_removed' => $include_removed,
			)
		);
		// Every fputcsv() names its escape character: '' writes standard RFC 4180 CSV (quotes doubled, as Excel reads it), and PHP 8.4+
		// deprecates leaving it out.
		$out = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$generated = gmdate( 'Y-m-d H:i:s' ) . ' UTC';
		fputcsv( $out, array( 'SkimWatch script register', home_url( '/' ), 'Generated ' . $generated, 'Plugin version ' . WPHUB_SKIMWATCH_VERSION ), ',', '"', '' );
		fputcsv( $out, array( 'ID', 'Script', 'Kind', 'Printed', 'Pages', 'Added by', 'Source version', 'Attribution confidence', 'Integrity', 'Status', 'Justification', 'Decided by', 'Decided at (UTC)', 'Rule', 'First seen (UTC)', 'Last seen (UTC)', 'Removed (UTC)', 'Exact fingerprint', 'Shape fingerprint' ), ',', '"', '' );
		foreach ( $list['rows'] as $row ) {
			$user = $row->decided_by ? get_userdata( (int) $row->decided_by ) : null;
			$cells = array(
				$row->id,
				WPHub_SkimWatch_Approvals::item_label( (array) $row ),
				$row->kind,
				'wp' === $row->via ? 'through WordPress' : 'outside WordPress',
				$row->pages,
				$row->source_label,
				$row->source_version,
				$row->confidence,
				self::integrity_label( $row->integrity ),
				$row->status,
				(string) $row->reason,
				$user ? $user->user_login : ( $row->decision_rule && 'manual' !== $row->decision_rule ? 'automatic' : '' ),
				(string) $row->decided_at,
				$row->decision_rule,
				$row->first_seen,
				$row->last_seen,
				(string) $row->removed_at,
				$row->exact_hash,
				$row->shape_hash,
			);
			fputcsv( $out, array_map( array( __CLASS__, 'cell' ), $cells ), ',', '"', '' );
		}
		rewind( $out );
		$csv = stream_get_contents( $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return "\xEF\xBB\xBF" . $csv . 'SHA-256 of the lines above: ' . hash( 'sha256', $csv ) . "\n";
	}

	/**
	 * A CSV cell that a spreadsheet will not run as a formula.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function cell( $value ) {
		$value = (string) $value;
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			$value = "'" . $value;
		}
		return $value;
	}

	/**
	 * Words for the integrity method.
	 *
	 * @param string $integrity nonce | fingerprint | vendor | file | filehash | browser.
	 * @return string
	 */
	public static function integrity_label( $integrity ) {
		$labels = array(
			'nonce'       => __( 'Nonce (printed by WordPress)', 'skimwatch-for-woocommerce' ),
			'fingerprint' => __( 'Code fingerprint', 'skimwatch-for-woocommerce' ),
			'vendor'      => __( 'File on another site (cannot be pinned)', 'skimwatch-for-woocommerce' ),
			'file'        => __( 'File on this site', 'skimwatch-for-woocommerce' ),
			'filehash'    => __( 'File on this site, SHA-384 of its content', 'skimwatch-for-woocommerce' ),
			'browser'     => __( 'Found by shoppers\' browsers', 'skimwatch-for-woocommerce' ),
		);
		return isset( $labels[ $integrity ] ) ? $labels[ $integrity ] : (string) $integrity;
	}
}
