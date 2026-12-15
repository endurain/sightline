<?php
/**
 * AI assistant endpoint: a Model Context Protocol (MCP) server at
 * /wp-json/vantage/v1/mcp, so a site owner's assistant (Claude, ChatGPT,
 * Cursor, automation tools) can ask Vantage questions without wp-admin.
 *
 * Transport: MCP "Streamable HTTP", stateless. Each POST carries one JSON-RPC
 * message (or a batch) and gets a JSON reply; no server-sent event stream (GET
 * answers 405, which the spec allows). Supports protocol versions 2025-03-26,
 * 2025-06-18 and 2025-11-25.
 *
 * Rules (see docs/BUILD_LOG.md "AI assistant endpoint"):
 * - Auth: an API key from Vantage > Settings, sent as "Authorization: Bearer"
 *   (or "X-Vantage-Key" where a server strips Authorization). Never in a URL.
 * - Read-only tools over the existing reports. Aggregates only, except
 *   list_conversions (one row per conversion with its channel path), which a
 *   key gets only when the site owner allows per-conversion paths for it
 *   (#81). Never emails, hashes, form contents, IPs, internal visitor ids or
 *   full URLs.
 * - HTTPS only (except local / development sites), 60 messages per key per
 *   minute (each message in a batch counts; at most 10 per batch), and a log
 *   of the last 200 calls (key, tool, arguments).
 *
 * @package Vantage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vantage_MCP {

	const VERSIONS        = array( '2025-11-25', '2025-06-18', '2025-03-26' );
	const RATE_PER_MINUTE = 60;
	const MAX_BATCH       = 10; // messages per request; each counts toward the rate limit (#75)
	const LOG_OPTION      = 'vantage_mcp_log';
	const LOG_SIZE        = 200;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
	}

	public static function register() {
		register_rest_route(
			Vantage_REST::NAMESPACE,
			'/mcp',
			array(
				'methods'             => array( 'GET', 'POST', 'DELETE' ),
				'callback'            => array( __CLASS__, 'handle' ),
				// Auth is the API key, checked in handle() so failures can carry
				// the WWW-Authenticate header MCP clients look for.
				'permission_callback' => '__return_true',
			)
		);
	}

	/** Public URL of the endpoint (shown in Settings). */
	public static function url() {
		return rest_url( Vantage_REST::NAMESPACE . '/mcp' );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function handle( $request ) {
		// Some hosts set serialize_precision = 17, which makes json_encode print
		// 2.08 as 2.0800000000000001. -1 (PHP's default) prints the shortest
		// exact form. Only this request is affected.
		ini_set( 'serialize_precision', '-1' ); // phpcs:ignore WordPress.PHP.IniSet
		/**
		 * Filter whether the endpoint may be used over plain http. Default: only
		 * on sites whose environment type is local or development.
		 *
		 * @param bool $allow
		 */
		$allow_http = (bool) apply_filters( 'vantage_mcp_allow_http', in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) );
		if ( ! is_ssl() && ! $allow_http ) {
			return self::http_error( 403, 'HTTPS is required.' );
		}

		$key = self::authenticate( $request );
		if ( ! $key ) {
			$r = self::http_error( 401, 'A valid Vantage API key is required (Authorization: Bearer <key>). Create one in Vantage > Settings.' );
			$r->header( 'WWW-Authenticate', 'Bearer realm="vantage"' );
			return $r;
		}

		if ( 'POST' !== $request->get_method() ) {
			$r = self::http_error( 405, 'Use POST. This server does not open event streams.' );
			$r->header( 'Allow', 'POST' );
			return $r;
		}

		$body = json_decode( (string) $request->get_body(), true );
		// A batch (protocol 2025-03-26) is a JSON array of messages. Each message
		// counts toward the rate limit, so a batch can't get round it (#75).
		$is_batch = is_array( $body ) && count( $body ) > 0 && array_keys( $body ) === range( 0, count( $body ) - 1 );
		$cost     = $is_batch ? min( count( $body ), self::MAX_BATCH + 1 ) : 1;

		$rl = 'vt_mcp_rl_' . $key['id'];
		$n  = (int) get_transient( $rl );
		if ( $n + $cost > self::RATE_PER_MINUTE ) {
			$r = self::http_error( 429, 'Too many requests for this key; try again in a minute.' );
			$r->header( 'Retry-After', '60' );
			return $r;
		}
		set_transient( $rl, $n + $cost, MINUTE_IN_SECONDS );
		Vantage_API_Keys::touch( $key['id'] );

		if ( ! is_array( $body ) ) {
			return self::json( self::rpc_error( null, -32700, 'Parse error: body must be JSON-RPC.' ), 400 );
		}
		if ( $is_batch && count( $body ) > self::MAX_BATCH ) {
			return self::json( self::rpc_error( null, -32600, 'Batch too large: at most ' . self::MAX_BATCH . ' messages per request.' ), 400 );
		}
		$messages = $is_batch ? $body : array( $body );
		$replies  = array();
		foreach ( $messages as $msg ) {
			$reply = is_array( $msg ) ? self::dispatch( $msg, $key ) : self::rpc_error( null, -32600, 'Invalid request.' );
			if ( null !== $reply ) {
				$replies[] = $reply;
			}
		}

		if ( ! $replies ) {
			// Only notifications / responses: accepted, nothing to say.
			$r = new WP_REST_Response( null, 202 );
			$r->header( 'Cache-Control', 'no-store' );
			return $r;
		}
		return self::json( $is_batch ? $replies : $replies[0], 200 );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return array|null Key record.
	 */
	private static function authenticate( $request ) {
		$auth = (string) $request->get_header( 'authorization' );
		if ( '' === $auth && isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$auth = sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) );
		}
		$presented = '';
		if ( preg_match( '/^\s*Bearer\s+(\S+)\s*$/i', $auth, $m ) ) {
			$presented = $m[1];
		} elseif ( $request->get_header( 'x_vantage_key' ) ) {
			$presented = (string) $request->get_header( 'x_vantage_key' );
		}
		return '' === $presented ? null : Vantage_API_Keys::verify( $presented );
	}

	/**
	 * Handle one JSON-RPC message.
	 *
	 * @param array $msg Message.
	 * @param array $key Key record.
	 * @return array|null Reply, or null for notifications and responses.
	 */
	private static function dispatch( array $msg, array $key ) {
		$has_id = array_key_exists( 'id', $msg );
		$id     = $has_id ? $msg['id'] : null;
		if ( ! isset( $msg['method'] ) || ! is_string( $msg['method'] ) ) {
			// A response from the client (we never send requests) or junk.
			return ( isset( $msg['result'] ) || isset( $msg['error'] ) ) ? null : self::rpc_error( $id, -32600, 'Invalid request.' );
		}
		if ( ! $has_id ) {
			return null; // Notification (e.g. notifications/initialized).
		}
		$params = isset( $msg['params'] ) && is_array( $msg['params'] ) ? $msg['params'] : array();

		switch ( $msg['method'] ) {
			case 'initialize':
				$asked = isset( $params['protocolVersion'] ) ? (string) $params['protocolVersion'] : '';
				return self::rpc_result(
					$id,
					array(
						'protocolVersion' => in_array( $asked, self::VERSIONS, true ) ? $asked : self::VERSIONS[0],
						'capabilities'    => array( 'tools' => array( 'listChanged' => false ) ),
						'serverInfo'      => array(
							'name'    => 'vantage',
							'title'   => 'Vantage attribution (' . wp_parse_url( home_url(), PHP_URL_HOST ) . ')',
							'version' => VANTAGE_VERSION,
						),
						'instructions'    => 'Read-only marketing attribution for ' . home_url() . '. Call describe_data first to learn how channels, touches and models are defined. Dates are YYYY-MM-DD in the site timezone; the default range is the last 90 days.',
					)
				);
			case 'ping':
				return self::rpc_result( $id, new stdClass() );
			case 'tools/list':
				return self::rpc_result( $id, array( 'tools' => self::tool_list( $key ) ) );
			case 'tools/call':
				return self::call_tool( $id, $params, $key );
			default:
				return self::rpc_error( $id, -32601, 'Method not found: ' . $msg['method'] );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Tools                                                                */
	/* ------------------------------------------------------------------ */

	/** @return array JSON Schema properties shared by the report tools. */
	private static function common_props() {
		return array(
			'start'    => array( 'type' => 'string', 'description' => 'First day, YYYY-MM-DD (site timezone). Default: 89 days before end.' ),
			'end'      => array( 'type' => 'string', 'description' => 'Last day, YYYY-MM-DD. Default: today.' ),
			'campaign' => array( 'type' => 'string', 'description' => 'Only people with a touch in this exact utm_campaign (see list_filters).' ),
			'channel'  => array( 'type' => 'string', 'description' => 'Only people with a touch in this exact channel, e.g. "google / cpc" (see list_filters).' ),
			'group_by' => array( 'type' => 'string', 'enum' => array( 'source', 'campaign' ), 'description' => '"source" labels channels "source / medium"; "campaign" adds the campaign.' ),
		);
	}

	/** @return array[] Tool definitions. */
	private static function tools() {
		$common = self::common_props();
		return array(
			'describe_data'  => array(
				'title'       => 'How Vantage data works',
				'description' => 'Definitions: what a touch, channel, conversion and each attribution model mean, and the limits of the data. Read this before interpreting numbers.',
				'props'       => array(),
				'run'         => array( __CLASS__, 'describe' ),
			),
			'get_summary'    => array(
				'title'       => 'Summary',
				'description' => 'Headline numbers for a date range: people, touches, conversions, conversion rate, touches and days to convert, top first/last-touch channel, top paths.',
				'props'       => $common,
				'run'         => array( 'Vantage_Reports', 'summary' ),
			),
			'get_attribution' => array(
				'title'       => 'Conversions credited per channel',
				'description' => 'Conversions credited to each channel under four models side by side: first touch, last touch, linear and position-based (40/20/40).',
				'props'       => $common,
				'run'         => array( 'Vantage_Reports', 'attribution' ),
			),
			'list_conversions' => array(
				'title'       => 'Conversions with their paths',
				'description' => 'Each conversion in range, newest first, with every touch that led to it (channel, campaign, time), touch count and days to convert. Paged. Only offered to keys the site owner allowed per-conversion paths for.',
				'props'       => $common + array(
					'page'     => array( 'type' => 'integer', 'minimum' => 1 ),
					'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Default 20.' ),
				),
				'run'         => array( __CLASS__, 'conversions' ),
				'rows'        => true, // Per-conversion data: only for keys allowed it.
			),
			'get_paths'      => array(
				'title'       => 'Path flows (Sankey data)',
				'description' => 'Aggregated flows between touch steps for converting people (step 1 = first touch, up to max_steps). Nodes are "step|channel"; links carry people counts.',
				'props'       => $common + array(
					'max_steps'             => array( 'type' => 'integer', 'minimum' => 2, 'maximum' => 8, 'description' => 'Default 5; longer paths fold into the last step.' ),
					'include_nonconverters' => array( 'type' => 'boolean', 'description' => 'Also show people who never converted.' ),
				),
				'run'         => array( 'Vantage_Reports', 'sankey' ),
			),
			'get_traffic'    => array(
				'title'       => 'Traffic by channel',
				'description' => 'Per channel: people, touches, first-touch people, converters, conversion rate, average touches and active days. Includes people who never converted.',
				'props'       => $common,
				'run'         => array( 'Vantage_Reports', 'traffic' ),
			),
			'get_visits'     => array(
				'title'       => 'Visits by channel (all visitors)',
				'description' => 'Site entries per channel counted without cookies, so including visitors who did not consent to tracking: visits, with and without consent, and the consent rate. Counts only: no people, conversions or paths.',
				'props'       => $common,
				'run'         => array( 'Vantage_Reports', 'visits' ),
			),
			'get_top_pages'  => array(
				'title'       => 'Top converting pages',
				'description' => 'Pages ranked by the conversions sent from them (the page the form was on, path only): conversions, share, people, forms and the most common last-touch channel. Top 100.',
				'props'       => $common,
				'run'         => array( 'Vantage_Reports', 'pages' ),
			),
			'get_dropoff'    => array(
				'title'       => 'Drop-off',
				'description' => 'People who have not converted: still active vs gone quiet (no touch for quiet_days), by touch count and by last channel.',
				'props'       => $common + array(
					'quiet_days' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 365, 'description' => 'Default 14.' ),
				),
				'run'         => array( 'Vantage_Reports', 'dropoff' ),
			),
			'list_filters'   => array(
				'title'       => 'Campaigns and channels',
				'description' => 'The campaigns and channels seen in the date range, with people counts: the valid values for the campaign and channel arguments.',
				'props'       => array( 'start' => $common['start'], 'end' => $common['end'], 'group_by' => $common['group_by'] ),
				'run'         => array( 'Vantage_Reports', 'filters' ),
			),
		);
	}

	/**
	 * Tools this key may use: per-conversion tools only when allowed for it.
	 *
	 * @param array $key Key record.
	 * @return array[]
	 */
	private static function tools_for( array $key ) {
		$allow = Vantage_API_Keys::allows_rows( $key );
		return array_filter(
			self::tools(),
			function ( $t ) use ( $allow ) {
				return $allow || empty( $t['rows'] );
			}
		);
	}

	/**
	 * @param array $key Key record.
	 * @return array[] MCP tool list.
	 */
	private static function tool_list( array $key ) {
		$out = array();
		foreach ( self::tools_for( $key ) as $name => $t ) {
			$out[] = array(
				'name'        => $name,
				'title'       => $t['title'],
				'description' => $t['description'],
				'inputSchema' => array(
					'type'                 => 'object',
					'properties'           => $t['props'] ? $t['props'] : new stdClass(),
					'additionalProperties' => false,
				),
				'annotations' => array( 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ),
			);
		}
		return $out;
	}

	/**
	 * @param mixed $id     Request id.
	 * @param array $params tools/call params.
	 * @param array $key    Key record.
	 * @return array
	 */
	private static function call_tool( $id, array $params, array $key ) {
		$all   = self::tools();
		$tools = self::tools_for( $key );
		$name  = isset( $params['name'] ) ? (string) $params['name'] : '';
		if ( isset( $all[ $name ] ) && ! isset( $tools[ $name ] ) ) {
			// Known, but this key isn't allowed it: say how to turn it on.
			return self::tool_error( $id, $name . ' returns one row per conversion, which is off for this key. A site admin can allow per-conversion paths for the key in Vantage > Settings > AI assistant access. Every other tool works without it.' );
		}
		if ( ! isset( $tools[ $name ] ) ) {
			return self::rpc_error( $id, -32602, 'Unknown tool: ' . $name );
		}
		$in   = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();
		$args = array();
		foreach ( $tools[ $name ]['props'] as $prop => $schema ) {
			if ( ! array_key_exists( $prop, $in ) ) {
				continue;
			}
			$v = $in[ $prop ];
			if ( ( 'start' === $prop || 'end' === $prop ) && ! ( is_string( $v ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ) ) {
				return self::tool_error( $id, $prop . ' must be a date as YYYY-MM-DD.' );
			}
			if ( isset( $schema['enum'] ) && ! in_array( $v, $schema['enum'], true ) ) {
				return self::tool_error( $id, $prop . ' must be one of: ' . implode( ', ', $schema['enum'] ) . '.' );
			}
			if ( 'integer' === $schema['type'] && ! is_numeric( $v ) ) {
				return self::tool_error( $id, $prop . ' must be a number.' );
			}
			$args[ $prop ] = is_scalar( $v ) ? $v : '';
		}

		self::log( $key, $name, $args );

		try {
			$data = call_user_func( $tools[ $name ]['run'], $args );
		} catch ( Throwable $e ) {
			return self::tool_error( $id, 'The report failed to run.' );
		}

		return self::rpc_result(
			$id,
			array(
				'content'           => array( array( 'type' => 'text', 'text' => wp_json_encode( $data ) ) ),
				'structuredContent' => $data,
				'isError'           => false,
			)
		);
	}

	/**
	 * Conversions for assistants: no internal visitor id, and the page as a
	 * path (no host or query).
	 *
	 * @param array $args Args.
	 * @return array
	 */
	public static function conversions( array $args ) {
		$args['per_page'] = isset( $args['per_page'] ) ? max( 1, min( 50, (int) $args['per_page'] ) ) : 20;
		$data             = Vantage_Reports::conversions( $args );
		foreach ( $data['rows'] as &$row ) {
			unset( $row['visitor_id'] );
			$row['page_path'] = empty( $row['page_url'] ) ? null : (string) wp_parse_url( $row['page_url'], PHP_URL_PATH );
			unset( $row['page_url'] );
		}
		unset( $row );
		return $data;
	}

	/** @return array Data definitions for the assistant. */
	public static function describe() {
		return array(
			'site'        => home_url(),
			'timezone'    => wp_timezone_string(),
			'definitions' => array(
				'person'     => 'One browser (first-party id), merged across browsers when the same email is submitted on both. Pseudonymous: Vantage stores no names or emails.',
				'touch'      => 'A visit that names a source: a campaign link (UTMs or an ad click id), the first-ever visit, or a return visit from another site (search, social, referral). Internal navigation and direct returns are not touches.',
				'channel'    => '"source / medium" from UTMs. Without UTMs: ad click ids (gclid = google / cpc, msclkid = bing / cpc, fbclid = facebook / social), else the referring site (google / organic, linkedin / social, chatgpt / ai, example.com / referral), else (direct). Medium "ai" = a click from an AI chat or answer engine (ChatGPT, Perplexity, Claude, Gemini, Copilot...), by referrer or the utm_source ChatGPT adds.',
				'conversion' => 'A form submission accepted by the site\'s form plugin.',
				'consent'    => 'Where a consent banner is used, people, touches and paths cover only visitors who consented. A conversion from a visitor without consent is credited to the campaign of the page the form was on (one touch, no history), when the site allows it; summary.conversions_without_consent counts them. get_visits counts entries from everyone, with and without consent.',
				'models'     => array(
					'first_touch'    => '100% credit to the first touch.',
					'last_touch'     => '100% to the last touch before converting.',
					'linear'         => 'Split evenly across every touch.',
					'position_based' => '40% first, 40% last, 20% split across the middle.',
				),
			),
			'limits'      => array(
				'Ad blockers, private browsing and cleared storage hide or split some journeys.',
				'(direct) includes visits whose source the browser hid (some apps and email clients).',
				'Facebook adds fbclid to organic and paid clicks alike; only UTMs separate paid Meta traffic.',
				'Logged-in site staff and known bots are not counted.',
				'Numbers are people and conversions, not revenue; combine with ad-spend tools for cost per lead.',
			),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * @param array  $key  Key record.
	 * @param string $tool Tool name.
	 * @param array  $args Arguments.
	 */
	private static function log( array $key, $tool, array $args ) {
		$log = get_option( self::LOG_OPTION, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift(
			$log,
			array(
				'time' => gmdate( 'c' ),
				'key'  => $key['id'],
				'name' => $key['name'],
				'tool' => $tool,
				'args' => $args,
			)
		);
		update_option( self::LOG_OPTION, array_slice( $log, 0, self::LOG_SIZE ), false );
	}

	/** @return array Recent calls, newest first. */
	public static function recent_calls() {
		$log = get_option( self::LOG_OPTION, array() );
		return is_array( $log ) ? $log : array();
	}

	private static function rpc_result( $id, $result ) {
		return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => $result );
	}

	private static function rpc_error( $id, $code, $message ) {
		return array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => array( 'code' => $code, 'message' => $message ) );
	}

	/** A tool-level error the assistant can read and correct. */
	private static function tool_error( $id, $message ) {
		return self::rpc_result(
			$id,
			array(
				'content' => array( array( 'type' => 'text', 'text' => $message ) ),
				'isError' => true,
			)
		);
	}

	private static function json( $data, $status ) {
		$r = new WP_REST_Response( $data, $status );
		$r->header( 'Cache-Control', 'no-store' );
		return $r;
	}

	private static function http_error( $status, $message ) {
		return self::json( array( 'error' => $message ), $status );
	}
}
