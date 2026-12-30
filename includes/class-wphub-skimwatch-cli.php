<?php
/**
 * WP-CLI commands: wp wphub-skimwatch <command>.
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manage SkimWatch from the command line (also the way back in if the checkout breaks).
 */
final class WPHub_SkimWatch_Cli {

	/**
	 * Registers the command.
	 */
	public static function register() {
		if ( class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'wphub-skimwatch', __CLASS__ );
		}
	}

	/**
	 * Shows the current state.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wphub-skimwatch status
	 *
	 * @param array $args       Arguments.
	 * @param array $assoc_args Options.
	 */
	public function status( $args, $assoc_args ) {
		unset( $args, $assoc_args );
		$counts = WPHub_SkimWatch_Store::status_counts();
		$last   = get_option( 'wphub_skimwatch_last_check' );
		WP_CLI::line( 'Payment pages policy: ' . WPHub_SkimWatch_Pages::mode_for( 'checkout' ) );
		WP_CLI::line( 'Scripts: ' . $counts['approved'] . ' approved, ' . $counts['review'] . ' need review, ' . $counts['rejected'] . ' rejected' );
		WP_CLI::line( 'First review done: ' . ( get_option( 'wphub_skimwatch_baseline_done' ) ? 'yes' : 'no' ) );
		WP_CLI::line( 'Last check: ' . ( is_array( $last ) ? gmdate( 'Y-m-d H:i', (int) $last['time'] ) . ' UTC, ' . $last['status'] . ' - ' . $last['summary'] : 'never' ) );
	}

	/**
	 * Runs the check now.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wphub-skimwatch check
	 *
	 * @param array $args       Arguments.
	 * @param array $assoc_args Options.
	 */
	public function check( $args, $assoc_args ) {
		unset( $args, $assoc_args );
		$result = WPHub_SkimWatch_Checks::run( 'cli' );
		foreach ( (array) $result['pages'] as $key => $page ) {
			WP_CLI::line( sprintf( '%-10s %s%s', $key, isset( $page['scripts'] ) ? $page['scripts'] . ' scripts' : '-', isset( $page['error'] ) ? '  ERROR: ' . $page['error'] : '' ) );
		}
		if ( 'failed' === $result['status'] || 'busy' === $result['status'] ) {
			WP_CLI::error( $result['summary'] );
		}
		WP_CLI::success( $result['summary'] );
	}

	/**
	 * Sets the policy mode of the payment pages.
	 *
	 * ## OPTIONS
	 *
	 * <mode>
	 * : off or report-only.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wphub-skimwatch mode report-only
	 *
	 * @param array $args       Arguments.
	 * @param array $assoc_args Options.
	 */
	public function mode( $args, $assoc_args ) {
		unset( $assoc_args );
		$mode  = 'report-only' === $args[0] ? 'report' : $args[0];
		$modes = WPHub_SkimWatch_Settings::modes();
		if ( ! isset( $modes[ $mode ] ) ) {
			WP_CLI::error( 'Unknown or unavailable mode. Available: ' . implode( ', ', array_keys( $modes ) ) );
		}
		WPHub_SkimWatch_Settings::update( array( 'mode' => $mode ) );
		WP_CLI::success( 'Payment pages policy: ' . WPHub_SkimWatch_Settings::get( 'mode' ) );
	}

	/**
	 * Lists scripts.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : review, approved or rejected.
	 *
	 * [--format=<format>]
	 * : table, csv or json. Default table.
	 *
	 * @param array $args       Arguments.
	 * @param array $assoc_args Options.
	 */
	public function scripts( $args, $assoc_args ) {
		unset( $args );
		$list = WPHub_SkimWatch_Store::scripts(
			array(
				'status'   => isset( $assoc_args['status'] ) ? $assoc_args['status'] : '',
				'per_page' => 1000,
				'orderby'  => 'source',
				'order'    => 'asc',
			)
		);
		$rows = array();
		foreach ( $list['rows'] as $r ) {
			$rows[] = array(
				'id'       => $r->id,
				'status'   => $r->status,
				'kind'     => $r->kind,
				'via'      => $r->via,
				'pages'    => $r->pages,
				'script'   => WPHub_SkimWatch_Approvals::item_label( (array) $r ),
				'added_by' => $r->source_label,
			);
		}
		WP_CLI\Utils\format_items( isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table', $rows, array( 'id', 'status', 'kind', 'via', 'pages', 'script', 'added_by' ) );
	}

	/**
	 * Approves scripts.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Script ids.
	 *
	 * --reason=<reason>
	 * : Why the script is needed (kept as evidence).
	 *
	 * @param array $args       Arguments.
	 * @param array $assoc_args Options.
	 */
	public function approve( $args, $assoc_args ) {
		$done = WPHub_SkimWatch_Approvals::approve( $args, isset( $assoc_args['reason'] ) ? $assoc_args['reason'] : '' );
		if ( is_wp_error( $done ) ) {
			WP_CLI::error( $done->get_error_message() );
		}
		WP_CLI::success( $done . ' approved.' );
	}

	/**
	 * Rejects scripts.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Script ids.
	 *
	 * --reason=<reason>
	 * : Why (kept as evidence).
	 *
	 * @param array $args       Arguments.
	 * @param array $assoc_args Options.
	 */
	public function reject( $args, $assoc_args ) {
		$done = WPHub_SkimWatch_Approvals::reject( $args, isset( $assoc_args['reason'] ) ? $assoc_args['reason'] : '' );
		if ( is_wp_error( $done ) ) {
			WP_CLI::error( $done->get_error_message() );
		}
		WP_CLI::success( $done . ' rejected.' );
	}

	/**
	 * First review: approves every script that can be approved in one go and starts the email alerts.
	 *
	 * ## OPTIONS
	 *
	 * --reason=<reason>
	 * : Reason kept as evidence.
	 *
	 * @param array $args       Arguments.
	 * @param array $assoc_args Options.
	 */
	public function baseline( $args, $assoc_args ) {
		unset( $args );
		$done = WPHub_SkimWatch_Approvals::baseline( isset( $assoc_args['reason'] ) ? $assoc_args['reason'] : '' );
		if ( is_wp_error( $done ) ) {
			WP_CLI::error( $done->get_error_message() );
		}
		$left = WPHub_SkimWatch_Approvals::baseline_split();
		WP_CLI::success( $done . ' approved; ' . count( $left['individual'] ) . ' need a look one by one.' );
	}

	/**
	 * Writes the script register as CSV.
	 *
	 * ## OPTIONS
	 *
	 * [--file=<path>]
	 * : Output file. Default: standard output.
	 *
	 * @param array $args       Arguments.
	 * @param array $assoc_args Options.
	 */
	public function export( $args, $assoc_args ) {
		unset( $args );
		$csv = WPHub_SkimWatch_Evidence::register_csv();
		if ( empty( $assoc_args['file'] ) ) {
			echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV to the terminal.
			return;
		}
		file_put_contents( $assoc_args['file'], $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		WP_CLI::success( 'Written to ' . $assoc_args['file'] );
	}
}
