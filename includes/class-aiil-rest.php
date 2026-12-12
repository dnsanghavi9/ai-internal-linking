<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST API for managing the plugin from outside WordPress — built for running a fleet of sites
 * from one place (check health, install the API key, start an index) instead of logging into each
 * wp-admin.
 *
 * Authentication
 * --------------
 * Every route requires the `manage_options` capability, so the caller must authenticate as an
 * administrator. Use a WordPress **Application Password** (Users -> Profile -> Application
 * Passwords) sent as HTTP Basic auth:
 *
 *     curl -u "admin:xxxx xxxx xxxx xxxx xxxx xxxx" https://site.com/wp-json/aiil/v1/health
 *
 * Application Passwords are deliberately used instead of a plugin-specific token: they are
 * per-site, individually revocable, never reuse the account password, and are enforced by
 * WordPress itself over HTTPS. Adding a bespoke shared secret would mean one more credential to
 * leak with none of those properties.
 *
 * Namespace: aiil/v1
 *   GET  /health          index + queue + cron state (the "is this site OK?" call)
 *   GET  /settings        current settings; the API key is NEVER returned
 *   POST /settings        update settings (partial); accepts api_key write-only
 *   POST /index           start indexing: mode=index_only (default) or full
 *   POST /queue/run       process one queue batch now, for driving a site without cron
 */
class AIIL_REST {

	const NAMESPACE_V1 = 'aiil/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Only administrators. Returning a WP_Error (rather than false) gives the caller a clear
	 * reason instead of a bare 401.
	 */
	public static function check_permission() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'aiil_forbidden',
				__( 'This endpoint requires an administrator. Authenticate with a WordPress Application Password over HTTPS.', 'ai-internal-linking' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}
		return true;
	}

	public static function register_routes() {
		$auth = array( __CLASS__, 'check_permission' );

		register_rest_route(
			self::NAMESPACE_V1,
			'/health',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_health' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_settings' ),
					'permission_callback' => $auth,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'update_settings' ),
					'permission_callback' => $auth,
					'args'                => array(
						'api_key' => array(
							'type'        => 'string',
							'description' => 'Gemini API key. Write-only; never returned by this API.',
						),
						'verify'  => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => 'Make one tiny embedding call to confirm the key works before saving it.',
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/index',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'start_index' ),
				'permission_callback' => $auth,
				'args'                => array(
					'mode' => array(
						'type'        => 'string',
						'default'     => 'index_only',
						'enum'        => array( 'index_only', 'full' ),
						'description' => 'index_only builds embeddings without proposing links for existing posts; full runs the whole pipeline.',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/queue/retry-failed',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'retry_failed' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/queue/run',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'run_queue' ),
				'permission_callback' => $auth,
				'args'                => array(
					'limit' => array(
						'type'              => 'integer',
						'default'           => 20,
						'minimum'           => 1,
						'maximum'           => 100,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Everything needed to judge a site at a glance. `ok` is true only when the index is
	 * genuinely complete and usable — it verifies passages exist rather than trusting the
	 * "indexed" marker, because a post can be marked indexed with nothing stored behind it and
	 * then silently fail every link it takes part in.
	 */
	public static function get_health( $request ) {
		$health = AIIL_Indexer::health();
		$queue  = AIIL_Queue::counts();
		$next   = wp_next_scheduled( 'aiil_process_queue' );

		$issues = array();
		if ( ! AIIL_Settings::has_api_key() ) {
			$issues[] = 'no_api_key';
		}
		if ( $health['missing'] > 0 ) {
			$issues[] = 'posts_not_indexed';
		}
		if ( $health['no_passages'] > 0 ) {
			$issues[] = 'indexed_without_passages';
		}
		if ( $health['failed_jobs'] > 0 ) {
			$issues[] = 'failed_jobs';
		}
		if ( AIIL_Queue::is_backing_off() ) {
			$issues[] = 'rate_limited';
		}
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$issues[] = 'wp_cron_disabled';
		}

		return rest_ensure_response(
			array(
				'ok'          => empty( $issues ),
				'issues'      => $issues,
				'site'        => home_url(),
				'version'     => AIIL_VERSION,
				'api_key_set' => AIIL_Settings::has_api_key(),
				'index'       => $health,
				'queue'       => $queue,
				'cron'        => array(
					'next_run'     => $next ? gmdate( 'c', $next ) : null,
					'next_run_ts'  => $next ? (int) $next : null,
					'wp_cron_off'  => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
					'rate_limited' => AIIL_Queue::is_backing_off(),
				),
			)
		);
	}

	/** Current settings. The API key is replaced by a set-flag and its last 4 characters. */
	public static function get_settings( $request ) {
		$settings = AIIL_Settings::all();
		$key      = (string) ( $settings['api_key'] ?? '' );
		unset( $settings['api_key'] );

		$settings['api_key_set']   = '' !== trim( $key );
		$settings['api_key_last4'] = '' !== trim( $key ) ? substr( $key, -4 ) : '';

		return rest_ensure_response( $settings );
	}

	/**
	 * Partial update — only the keys you send change; everything else keeps its value.
	 * Unknown keys are dropped by AIIL_Settings::sanitize().
	 */
	public static function update_settings( $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_body_params();
		}
		$params = is_array( $params ) ? $params : array();

		$verify = ! empty( $params['verify'] );
		unset( $params['verify'] ); // a control flag, not a setting

		if ( empty( $params ) ) {
			return new WP_Error( 'aiil_no_fields', __( 'No settings were provided.', 'ai-internal-linking' ), array( 'status' => 400 ) );
		}

		// Confirm a new key actually works BEFORE storing it, so a rollout across many sites
		// cannot quietly install a dead key and look fine until the first indexing run fails.
		if ( $verify && isset( $params['api_key'] ) && '' !== trim( (string) $params['api_key'] ) ) {
			$check = self::verify_api_key( (string) $params['api_key'] );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
		}

		$saved = AIIL_Settings::update( $params );
		$key   = (string) ( $saved['api_key'] ?? '' );
		unset( $saved['api_key'] );

		$saved['api_key_set']   = '' !== trim( $key );
		$saved['api_key_last4'] = '' !== trim( $key ) ? substr( $key, -4 ) : '';
		$saved['verified']      = (bool) $verify;

		AIIL_Logger::info(
			'Settings updated over REST',
			array( 'fields' => array_values( array_diff( array_keys( $params ), array( 'api_key' ) ) ), 'api_key_changed' => isset( $params['api_key'] ) )
		);

		return rest_ensure_response( $saved );
	}

	/** One minimal embedding call to prove a key is usable. Never stores the key. */
	protected static function verify_api_key( $api_key ) {
		try {
			$provider = new AIIL_Gemini_Provider( $api_key );
			$vectors  = $provider->embed_batch( array( 'internal linking api key check' ) );
			if ( empty( $vectors ) || empty( $vectors[0] ) ) {
				return new WP_Error( 'aiil_key_invalid', __( 'The key was accepted by the API but returned no embedding.', 'ai-internal-linking' ), array( 'status' => 400 ) );
			}
		} catch ( Exception $e ) {
			return new WP_Error(
				'aiil_key_invalid',
				sprintf( __( 'The API key was rejected: %s', 'ai-internal-linking' ), $e->getMessage() ),
				array( 'status' => 400 )
			);
		}
		return true;
	}

	/**
	 * Queue indexing for every published post.
	 *
	 * index_only (default) embeds the existing library without proposing links for it — the posts
	 * stay matchable so newly published posts can link to and from them, but no suggestions and
	 * no AI verification spend are generated for old content.
	 */
	public static function start_index( $request ) {
		if ( ! AIIL_Settings::has_api_key() ) {
			return new WP_Error( 'aiil_no_api_key', __( 'Set the API key before indexing.', 'ai-internal-linking' ), array( 'status' => 400 ) );
		}

		$index_only = 'full' !== $request->get_param( 'mode' );
		$queued     = AIIL_Indexer::enqueue_all( $index_only );

		return rest_ensure_response(
			array(
				'queued'     => (int) $queued,
				'mode'       => $index_only ? 'index_only' : 'full',
				'queue'      => AIIL_Queue::counts(),
				// Posts whose content has not changed are skipped by the worker, so `queued` is
				// how many were enqueued, not how many will be re-embedded.
				'note'       => 'Unchanged posts are skipped when the worker reaches them. Drive the queue with POST /queue/run, or let WP-Cron work through it.',
			)
		);
	}

	/**
	 * Put failed jobs back in the queue with a fresh attempt budget — the REST equivalent of the
	 * Dashboard's "Retry failed jobs" button.
	 *
	 * A job that failed three times (typically while the API key was throttled) is otherwise
	 * abandoned permanently, and an unindexed post can neither give nor receive links. Also
	 * clears any rate-limit pause so the worker can start again immediately.
	 */
	public static function retry_failed( $request ) {
		$requeued = AIIL_Queue::retry_failed();
		$counts   = AIIL_Queue::counts();

		return rest_ensure_response(
			array(
				'requeued' => (int) $requeued,
				'queue'    => $counts,
				'note'     => 'Requeued jobs are pending. Drive them with POST /queue/run, or let WP-Cron work through them.',
			)
		);
	}

	/**
	 * Process one batch now. Lets an external scheduler drive a site directly, which matters
	 * because WP-Cron only fires on page visits — a low-traffic site can otherwise sit on a full
	 * queue indefinitely.
	 */
	public static function run_queue( $request ) {
		$processed = AIIL_Queue::process_tick( (int) $request->get_param( 'limit' ) );
		$counts    = AIIL_Queue::counts();
		$remaining = (int) $counts[ AIIL_Queue::STATUS_PENDING ] + (int) $counts[ AIIL_Queue::STATUS_PROCESSING ];

		return rest_ensure_response(
			array(
				'processed'    => (int) $processed,
				'remaining'    => $remaining,
				'queue'        => $counts,
				'rate_limited' => AIIL_Queue::is_backing_off(),
				'done'         => 0 === $remaining,
			)
		);
	}
}
