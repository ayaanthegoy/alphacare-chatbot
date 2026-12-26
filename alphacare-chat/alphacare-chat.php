<?php
/**
 * Plugin Name:       Alpha Care Chat Assistant
 * Description:       AI chat assistant for the Alpha Care website, powered by Claude (Anthropic API). Settings are under Settings > Alpha Care Chat.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Alpha Care Computers
 * License:           GPL-2.0-or-later
 * Text Domain:       alphacare-chat
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ACCHAT_VERSION', '1.0.0' );
define( 'ACCHAT_URL', plugin_dir_url( __FILE__ ) );
define( 'ACCHAT_OPTION', 'acchat_settings' );
define( 'ACCHAT_STATS', 'acchat_stats' );

require_once __DIR__ . '/includes/knowledge.php';

// Limits on what a visitor can send (same as the Health1st chat).
const ACCHAT_MAX_USER_CHARS      = 1000;
const ACCHAT_MAX_ASSISTANT_CHARS = 4000;
const ACCHAT_MAX_TURNS           = 12;
const ACCHAT_MAX_BODY_BYTES      = 65536;
const ACCHAT_RATE_WINDOW         = 600; // seconds (10 minutes)

const ACCHAT_FALLBACK = "Sorry, I can't answer right now. Please message us on WhatsApp at +971 58 551 3329 or use the Contact us page, and the team will help you.";
const ACCHAT_REFUSAL  = "I can't help with that. I can answer questions about Alpha Care's printers, photocopiers, rentals, IT services and digital services.";

// The models offered in the settings, with their prices per million tokens (input, output, cache read, cache write).
const ACCHAT_MODELS = array(
	'claude-haiku-5-5'  => array( 'Claude Haiku 5.5 (recommended, lowest cost)', 0.10, 0.50, 0.01, 0.125 ),
	'claude-sonnet-5-5' => array( 'Claude Sonnet 5.5', 2.00, 10.00, 0.20, 2.50 ),
	'claude-opus-5-5'   => array( 'Claude Opus 5.5', 4.00, 20.00, 0.20, 5.00 ),
);

/* ---------- Settings ---------- */

function acchat_defaults() {
	return array(
		'api_key'    => '',
		'model'      => 'claude-haiku-5-5',
		'enabled'    => 1,
		'mock'       => 0,
		'rate_limit' => 20,
		'daily_cap'  => 500,
		'whatsapp'   => '971585513329',
		'contact'    => '/contact-us/',
		'position'   => 'right',
	);
}

function acchat_settings() {
	$saved = get_option( ACCHAT_OPTION, array() );
	return array_merge( acchat_defaults(), is_array( $saved ) ? $saved : array() );
}

// The API key: a constant in wp-config.php wins over the one saved in the settings.
function acchat_api_key() {
	if ( defined( 'ACCHAT_API_KEY' ) && ACCHAT_API_KEY ) {
		return trim( (string) ACCHAT_API_KEY );
	}
	$s = acchat_settings();
	return trim( (string) $s['api_key'] );
}

/* ---------- Front end: the chat window ---------- */

add_action( 'wp_enqueue_scripts', 'acchat_enqueue' );
function acchat_enqueue() {
	$s = acchat_settings();
	if ( empty( $s['enabled'] ) || is_admin() ) {
		return;
	}
	wp_enqueue_style( 'acchat', ACCHAT_URL . 'assets/chat.css', array(), ACCHAT_VERSION );
	wp_enqueue_script( 'acchat', ACCHAT_URL . 'assets/chat.js', array(), ACCHAT_VERSION, true );
	wp_localize_script(
		'acchat',
		'ACCHAT_CONFIG',
		array(
			'endpoint' => esc_url_raw( rest_url( 'alphacare-chat/v1/chat' ) ),
			'whatsapp' => preg_replace( '/\D+/', '', (string) $s['whatsapp'] ),
			'contact'  => esc_url_raw( home_url( (string) $s['contact'] ) ),
			'position' => 'left' === $s['position'] ? 'left' : 'right',
		)
	);
}

/* ---------- REST endpoint: POST /wp-json/alphacare-chat/v1/chat ---------- */

add_action( 'rest_api_init', 'acchat_register_route' );
function acchat_register_route() {
	register_rest_route(
		'alphacare-chat/v1',
		'/chat',
		array(
			'methods'             => 'POST',
			'callback'            => 'acchat_handle_chat',
			// Public: visitors are not logged in. Abuse is limited by the origin check and rate limits below.
			'permission_callback' => '__return_true',
		)
	);
}

function acchat_reply( $status, $reply, $extra = array() ) {
	$response = new WP_REST_Response( array_merge( array( 'reply' => $reply ), $extra ), $status );
	$response->header( 'Cache-Control', 'no-store' );
	$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
	return $response;
}

// Browsers send an Origin header on POST; only accept requests from this site itself.
function acchat_origin_allowed( WP_REST_Request $request ) {
	$origin = $request->get_header( 'origin' );
	if ( ! $origin ) {
		return true;
	}
	$origin_host = wp_parse_url( $origin, PHP_URL_HOST );
	$site_host   = wp_parse_url( home_url(), PHP_URL_HOST );
	$strip       = function ( $h ) {
		return preg_replace( '/^www\./i', '', strtolower( (string) $h ) );
	};
	return $origin_host && $strip( $origin_host ) === $strip( $site_host );
}

// Known roles only, length caps, last few turns, starting and ending with a visitor message.
function acchat_clean_messages( $raw ) {
	if ( ! is_array( $raw ) ) {
		return array();
	}
	$clean = array();
	foreach ( $raw as $item ) {
		if ( ! is_array( $item ) || ! isset( $item['role'], $item['content'] ) || ! is_string( $item['content'] ) ) {
			continue;
		}
		$role = $item['role'];
		if ( 'user' !== $role && 'assistant' !== $role ) {
			continue;
		}
		$limit = 'user' === $role ? ACCHAT_MAX_USER_CHARS : ACCHAT_MAX_ASSISTANT_CHARS;
		$text  = trim( wp_check_invalid_utf8( $item['content'], true ) );
		$text  = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit, 'UTF-8' ) : substr( $text, 0, $limit );
		if ( '' === $text ) {
			continue;
		}
		$last = count( $clean ) - 1;
		if ( $last >= 0 && $clean[ $last ]['role'] === $role ) {
			$clean[ $last ]['content'] .= "\n\n" . $text;
		} else {
			$clean[] = array(
				'role'    => $role,
				'content' => $text,
			);
		}
	}
	$clean = array_slice( $clean, -ACCHAT_MAX_TURNS );
	while ( $clean && 'user' !== $clean[0]['role'] ) {
		array_shift( $clean );
	}
	if ( ! $clean || 'user' !== $clean[ count( $clean ) - 1 ]['role'] ) {
		return array();
	}
	return $clean;
}

// Returns '' when allowed, otherwise 'visitor' or 'daily'.
function acchat_check_limits( $ip ) {
	$s     = acchat_settings();
	$today = gmdate( 'Y-m-d' );

	$day_key = 'acchat_day_' . $today;
	$day     = (int) get_transient( $day_key );
	if ( $day >= max( 1, (int) $s['daily_cap'] ) ) {
		return 'daily';
	}

	$visitor_key = 'acchat_ip_' . md5( $ip . wp_salt( 'nonce' ) );
	$bucket      = get_transient( $visitor_key );
	if ( ! is_array( $bucket ) ) {
		$bucket = array(
			'start' => time(),
			'count' => 0,
		);
	}
	if ( $bucket['count'] >= max( 1, (int) $s['rate_limit'] ) ) {
		return 'visitor';
	}
	$bucket['count']++;
	$left = max( 1, ACCHAT_RATE_WINDOW - ( time() - (int) $bucket['start'] ) );
	set_transient( $visitor_key, $bucket, $left );
	set_transient( $day_key, $day + 1, 2 * DAY_IN_SECONDS );
	return '';
}

// Keeps a running total for today, shown on the settings page.
function acchat_record_usage( $model, $usage ) {
	$today = gmdate( 'Y-m-d' );
	$stats = get_option( ACCHAT_STATS, array() );
	if ( ! is_array( $stats ) || ( $stats['date'] ?? '' ) !== $today ) {
		$stats = array(
			'date'     => $today,
			'messages' => 0,
			'cost'     => 0.0,
		);
	}
	$models = ACCHAT_MODELS;
	$price  = array_key_exists( $model, $models ) ? $models[ $model ] : $models['claude-haiku-5-5'];
	$cost  = ( (int) ( $usage['input_tokens'] ?? 0 ) * $price[1]
		+ (int) ( $usage['output_tokens'] ?? 0 ) * $price[2]
		+ (int) ( $usage['cache_read_input_tokens'] ?? 0 ) * $price[3]
		+ (int) ( $usage['cache_creation_input_tokens'] ?? 0 ) * $price[4] ) / 1000000;
	$stats['messages']++;
	$stats['cost'] += $cost;
	update_option( ACCHAT_STATS, $stats, false );
}

// Sends the conversation to Claude. Returns the reply text, or a WP_Error.
function acchat_ask_claude( $messages ) {
	$s     = acchat_settings();
	$model = array_key_exists( (string) $s['model'], ACCHAT_MODELS ) ? $s['model'] : 'claude-haiku-5-5';

	$body    = array(
		'model'         => $model,
		'max_tokens'    => 16000,
		// Short chat replies need little reasoning.
		'output_config' => array( 'effort' => 'low' ),
		// The system prompt never changes between requests, so it is cached.
		'system'        => array(
			array(
				'type'          => 'text',
				'text'          => acchat_system_prompt(),
				'cache_control' => array( 'type' => 'ephemeral' ),
			),
		),
		'messages'      => $messages,
	);
	$headers = array(
		'x-api-key'         => acchat_api_key(),
		'anthropic-version' => '2026-10-21',
		'content-type'      => 'application/json',
	);
	// Sonnet 5.5 and Opus 5.5: if a safety classifier declines, the API retries on a fallback model.
	// Haiku 5.5 has no server-side fallback.
	if ( 'claude-haiku-5-5' !== $model ) {
		$body['fallbacks']        = 'default';
		$headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
	}

	$response = wp_remote_post(
		'https://api.anthropic.com/v1/messages',
		array(
			'timeout' => 45,
			'headers' => $headers,
			'body'    => wp_json_encode( $body ),
		)
	);
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'acchat_network', 'request failed: ' . $response->get_error_message() );
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( 200 !== $code || ! is_array( $data ) ) {
		$message = is_array( $data ) && isset( $data['error']['message'] ) ? $data['error']['message'] : 'no details';
		if ( 401 === $code ) {
			$message = 'the API key was rejected. Check it under Settings > Alpha Care Chat';
		}
		return new WP_Error( 'acchat_api', "API error {$code}: {$message}" );
	}

	if ( isset( $data['usage'] ) && is_array( $data['usage'] ) ) {
		acchat_record_usage( $model, $data['usage'] );
	}
	if ( ( $data['stop_reason'] ?? '' ) === 'refusal' ) {
		return ACCHAT_REFUSAL;
	}
	$text = '';
	foreach ( (array) ( $data['content'] ?? array() ) as $block ) {
		if ( is_array( $block ) && ( $block['type'] ?? '' ) === 'text' && isset( $block['text'] ) ) {
			$text .= $block['text'];
		}
	}
	$text = trim( $text );
	if ( '' === $text ) {
		return new WP_Error( 'acchat_empty', 'empty reply (stop_reason=' . ( $data['stop_reason'] ?? '?' ) . ')' );
	}
	return $text;
}

// Canned replies for testing the chat window without calling the API (test mode).
function acchat_mock_reply( $messages ) {
	$last = $messages[ count( $messages ) - 1 ]['content'];
	if ( false !== strpos( $last, '[mock:error]' ) ) {
		return new WP_Error( 'acchat_mock', 'mock error' );
	}
	return 'Test mode reply, no AI call was made (turns=' . count( $messages ) . ").\n- Printers\n- Photocopiers\nMore at https://alphacareit.com/products/";
}

function acchat_handle_chat( WP_REST_Request $request ) {
	$s = acchat_settings();
	if ( empty( $s['enabled'] ) ) {
		return acchat_reply( 503, ACCHAT_FALLBACK );
	}
	if ( ! acchat_origin_allowed( $request ) ) {
		return acchat_reply( 403, 'This chat can only be used on the website.' );
	}
	if ( strlen( (string) $request->get_body() ) > ACCHAT_MAX_BODY_BYTES ) {
		return acchat_reply( 413, 'Please send a shorter message.' );
	}

	$body     = json_decode( (string) $request->get_body(), true );
	$messages = acchat_clean_messages( is_array( $body ) && isset( $body['messages'] ) ? $body['messages'] : null );
	if ( ! $messages ) {
		return acchat_reply( 400, 'Please type a question and try again.' );
	}

	$mock = ! empty( $s['mock'] );
	if ( ! $mock && '' === acchat_api_key() ) {
		error_log( 'Alpha Care Chat: no API key set (Settings > Alpha Care Chat).' );
		return acchat_reply( 503, ACCHAT_FALLBACK );
	}

	$ip      = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
	$limited = acchat_check_limits( $ip );
	if ( 'visitor' === $limited ) {
		return acchat_reply( 429, "You've sent a lot of messages in a short time. Please wait a few minutes, or message us on WhatsApp at +971 58 551 3329.", array( 'limited' => true ) );
	}
	if ( 'daily' === $limited ) {
		return acchat_reply( 429, ACCHAT_FALLBACK, array( 'limited' => true ) );
	}

	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
	$result = $mock ? acchat_mock_reply( $messages ) : acchat_ask_claude( $messages );
	if ( is_wp_error( $result ) ) {
		error_log( 'Alpha Care Chat: ' . $result->get_error_message() );
		return acchat_reply( 502, ACCHAT_FALLBACK );
	}
	return acchat_reply( 200, $result );
}

/* ---------- Admin: Settings > Alpha Care Chat ---------- */

add_action( 'admin_menu', 'acchat_admin_menu' );
function acchat_admin_menu() {
	add_options_page( 'Alpha Care Chat', 'Alpha Care Chat', 'manage_options', 'alphacare-chat', 'acchat_settings_page' );
}

add_action( 'admin_init', 'acchat_register_settings' );
function acchat_register_settings() {
	register_setting(
		'acchat',
		ACCHAT_OPTION,
		array(
			'type'              => 'array',
			'sanitize_callback' => 'acchat_sanitize',
			'default'           => acchat_defaults(),
		)
	);
}

function acchat_sanitize( $input ) {
	$old = acchat_settings();
	$in  = is_array( $input ) ? $input : array();
	$out = acchat_defaults();

	// A blank key field keeps the saved key; "Remove key" clears it.
	$new_key        = isset( $in['api_key'] ) ? trim( sanitize_text_field( $in['api_key'] ) ) : '';
	$out['api_key'] = ! empty( $in['remove_key'] ) ? '' : ( '' !== $new_key ? $new_key : $old['api_key'] );

	$out['model']      = isset( $in['model'] ) && array_key_exists( (string) $in['model'], ACCHAT_MODELS ) ? $in['model'] : 'claude-haiku-5-5';
	$out['enabled']    = empty( $in['enabled'] ) ? 0 : 1;
	$out['mock']       = empty( $in['mock'] ) ? 0 : 1;
	$out['rate_limit'] = min( 200, max( 1, absint( $in['rate_limit'] ?? 20 ) ) );
	$out['daily_cap']  = min( 100000, max( 1, absint( $in['daily_cap'] ?? 500 ) ) );
	$out['whatsapp']   = preg_replace( '/\D+/', '', (string) ( $in['whatsapp'] ?? '' ) );
	$out['contact']    = sanitize_text_field( $in['contact'] ?? '/contact-us/' );
	$out['position']   = ( $in['position'] ?? '' ) === 'left' ? 'left' : 'right';
	return $out;
}

function acchat_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$s         = acchat_settings();
	$opt       = ACCHAT_OPTION;
	$has_key   = '' !== acchat_api_key();
	$key_const = defined( 'ACCHAT_API_KEY' ) && ACCHAT_API_KEY;
	$stats     = get_option( ACCHAT_STATS, array() );
	$today     = is_array( $stats ) && ( $stats['date'] ?? '' ) === gmdate( 'Y-m-d' ) ? $stats : array(
		'messages' => 0,
		'cost'     => 0,
	);
	?>
	<div class="wrap">
		<h1>Alpha Care Chat</h1>
		<p>The AI chat assistant shown on every page of the website. Visitors' questions are answered by Claude using the company information in <code>includes/knowledge.php</code>.</p>
		<p><strong>Today (UTC):</strong> <?php echo (int) $today['messages']; ?> messages answered, estimated cost $<?php echo esc_html( number_format( (float) $today['cost'], 4 ) ); ?>.
			Exact billing is at <a href="https://platform.claude.com/" target="_blank" rel="noopener noreferrer">platform.claude.com</a>.</p>
		<form method="post" action="options.php">
			<?php settings_fields( 'acchat' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Show the chat</th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[enabled]" value="1" <?php checked( $s['enabled'] ); ?>> Show the chat window on the website</label></td>
				</tr>
				<tr>
					<th scope="row"><label for="acchat-key">Anthropic API key</label></th>
					<td>
						<?php if ( $key_const ) : ?>
							<p>Set in <code>wp-config.php</code> (ACCHAT_API_KEY).</p>
						<?php else : ?>
							<input type="password" id="acchat-key" class="regular-text" name="<?php echo esc_attr( $opt ); ?>[api_key]" value="" autocomplete="off" placeholder="<?php echo $has_key ? esc_attr( 'Saved. Leave blank to keep it.' ) : esc_attr( 'sk-ant-...' ); ?>">
							<?php if ( $has_key ) : ?>
								<label style="margin-left:8px"><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[remove_key]" value="1"> Remove key</label>
							<?php endif; ?>
							<p class="description">Stored on this server only and never sent to visitors' browsers. Status: <strong><?php echo $has_key ? 'key saved' : 'no key yet'; ?></strong></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="acchat-model">AI model</label></th>
					<td>
						<select id="acchat-model" name="<?php echo esc_attr( $opt ); ?>[model]">
							<?php foreach ( ACCHAT_MODELS as $id => $m ) : ?>
								<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $s['model'], $id ); ?>><?php echo esc_html( $m[0] ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">Roughly: Haiku 5.5 about 4,000 messages per $1 (measured), Sonnet 5.5 about 125-200, Opus 5.5 about 65-100.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="acchat-rate">Messages per visitor</label></th>
					<td><input type="number" id="acchat-rate" min="1" max="200" name="<?php echo esc_attr( $opt ); ?>[rate_limit]" value="<?php echo (int) $s['rate_limit']; ?>"> per 10 minutes</td>
				</tr>
				<tr>
					<th scope="row"><label for="acchat-cap">Daily limit</label></th>
					<td><input type="number" id="acchat-cap" min="1" max="100000" name="<?php echo esc_attr( $opt ); ?>[daily_cap]" value="<?php echo (int) $s['daily_cap']; ?>"> messages per day for all visitors together (caps spending)</td>
				</tr>
				<tr>
					<th scope="row"><label for="acchat-wa">WhatsApp number</label></th>
					<td><input type="text" id="acchat-wa" class="regular-text" name="<?php echo esc_attr( $opt ); ?>[whatsapp]" value="<?php echo esc_attr( $s['whatsapp'] ); ?>"><p class="description">Country code and number, digits only, for the WhatsApp button in the chat.</p></td>
				</tr>
				<tr>
					<th scope="row"><label for="acchat-contact">Contact page</label></th>
					<td><input type="text" id="acchat-contact" class="regular-text" name="<?php echo esc_attr( $opt ); ?>[contact]" value="<?php echo esc_attr( $s['contact'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row">Position</th>
					<td>
						<label><input type="radio" name="<?php echo esc_attr( $opt ); ?>[position]" value="right" <?php checked( $s['position'], 'right' ); ?>> Bottom right, above the WhatsApp button</label><br>
						<label><input type="radio" name="<?php echo esc_attr( $opt ); ?>[position]" value="left" <?php checked( $s['position'], 'left' ); ?>> Bottom left</label>
					</td>
				</tr>
				<tr>
					<th scope="row">Test mode</th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[mock]" value="1" <?php checked( $s['mock'] ); ?>> Answer with canned test replies, no AI and no cost</label></td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
		<p>After saving, purge the LiteSpeed cache (LiteSpeed Cache &gt; Purge All) so visitors see the change.</p>
	</div>
	<?php
}

add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'acchat_action_links' );
function acchat_action_links( $links ) {
	array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=alphacare-chat' ) ) . '">Settings</a>' );
	return $links;
}
