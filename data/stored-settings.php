<?php
/**
 * Places where shops and plugins keep code that is printed on pages, and who owns them.
 * Used to say "this script is stored in setting X of plugin Y". Extend through the
 * wphub_skimwatch_stored_settings filter.
 *
 * Option patterns: "*" matches anything. Post types: code kept in post_content.
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

return array(
	'options'    => array(
		'widget_block'             => 'Widgets (block widget)',
		'widget_custom_html'       => 'Widgets (Custom HTML widget)',
		'widget_text'              => 'Widgets (Text widget)',
		'theme_mods_*'             => 'Theme Customizer settings',
		'ihaf_insert_header'       => 'WPCode / Insert Headers and Footers (header)',
		'ihaf_insert_body'         => 'WPCode / Insert Headers and Footers (body)',
		'ihaf_insert_footer'       => 'WPCode / Insert Headers and Footers (footer)',
		'wpcode_*'                 => 'WPCode',
		'insert_headers_footers_*' => 'Insert Headers and Footers',
		'hfcm_*'                   => 'Header Footer Code Manager',
		'wfacp_*'                  => 'FunnelKit Checkout',
		'bwf_*'                    => 'FunnelKit',
		'wffn_*'                   => 'FunnelKit Funnel Builder',
		'_wfacp_*'                 => 'FunnelKit Checkout',
		'cartflows_*'              => 'CartFlows',
		'wcf_*'                    => 'CartFlows',
		'et_divi'                  => 'Divi theme options (Integration)',
		'et_*'                     => 'Elegant Themes (Divi / Extra)',
		'astra-settings'           => 'Astra theme settings',
		'generate_settings'        => 'GeneratePress settings',
		'flatsome_*'               => 'Flatsome theme',
		'avada_*'                  => 'Avada theme',
		'fusion_options'           => 'Avada theme options',
		'elementor_*'              => 'Elementor',
		'gtm4wp-options'           => 'GTM4WP (Google Tag Manager for WordPress)',
		'woocommerce_*'            => 'WooCommerce settings',
		'wpb_js_*'                 => 'WPBakery Page Builder',
		'oxygen_*'                 => 'Oxygen Builder',
		'ct_*'                     => 'Oxygen Builder',
		'bricks_*'                 => 'Bricks Builder',
		'custom-css-js*'           => 'Simple Custom CSS and JS',
		'wp_head_footer_*'         => 'Head and footer scripts',
		'shfs_*'                   => 'Header and Footer Scripts',
		'sitekit_*'                => 'Site Kit by Google',
		'googlesitekit_*'          => 'Site Kit by Google',
		'pys_*'                    => 'PixelYourSite',
		'facebook_for_woocommerce_*' => 'Facebook for WooCommerce',
		'wc_facebook_*'            => 'Facebook for WooCommerce',
		'klaviyo_*'                => 'Klaviyo',
		'rank_math_*'              => 'Rank Math',
		'wpseo_*'                  => 'Yoast SEO',
	),
	'post_types' => array(
		'page'              => 'Page content',
		'post'              => 'Post content',
		'wp_block'          => 'Synced pattern (reusable block)',
		'wp_template'       => 'Site Editor template',
		'wp_template_part'  => 'Site Editor template part',
		'wp_navigation'     => 'Navigation menu (block)',
		'wpcode'            => 'WPCode snippet',
		'elementor_snippet' => 'Elementor custom code',
		'elementor_library' => 'Elementor template',
		'custom-css-js'     => 'Simple Custom CSS and JS',
		'et_pb_layout'      => 'Divi library',
		'wfacp_checkout'    => 'FunnelKit Checkout page',
		'cartflows_step'    => 'CartFlows step',
		'oxy_user_library'  => 'Oxygen library',
	),
	'tables'     => array(
		// table (without prefix) => array( column, label ).
		'snippets'     => array( 'code', 'Code Snippets' ),
		'hfcm_scripts' => array( 'snippet', 'Header Footer Code Manager' ),
	),
);
