<?php
/**
 * Class SyncDiscourseUserTest
 *
 * @package WPDiscourse
 */

namespace WPDiscourse\Test;

use WPDiscourse\SyncDiscourseUser\SyncDiscourseUser;
use WPDiscourse\Test\UnitTest;

/**
 * SyncDiscourseUser test case.
 */
class SyncDiscourseUserTest extends UnitTest {

    /**
     * Instance of SyncDiscourseUser.
     *
     * @access protected
     * @var \WPDiscourse\SyncDiscourseUser\SyncDiscourseUser
     */
    protected $sync_user;

    /**
     * Request
     *
     * @access protected
     * @var WP_REST_Request
     */
    protected $request;

    /**
     * Signaure
     *
     * @access protected
     * @var string
     */
    protected $signature;

    /**
     * Payload
     *
     * @access protected
     * @var array
     */
    protected $payload;

    /**
     * Setup each test.
     */
    public function setUp(): void {
        parent::setUp();

        self::$plugin_options['webhook-secret']             = '1234567891011';
        self::$plugin_options['use-discourse-user-webhook'] = 1;
        self::$plugin_options['enable-sso']                 = 1;

        $this->sync_user = new SyncDiscourseUser();
        $this->sync_user->setup_options( self::$plugin_options );
        $this->sync_user->setup_logger();

        $this->payload   = $this->response_body_file( 'webhook_user' );
        $this->signature = hash_hmac( 'sha256', $this->payload, self::$plugin_options['webhook-secret'] );

        $this->request = new \WP_REST_Request();
        $this->request->set_header( 'Content-Type', 'application/json' );
        $this->request->set_header( 'X-Discourse-Event-Signature', "sha256={$this->signature}" );
        $this->request->set_header( 'X-Discourse-Event-Type', 'user' );
        $this->request->set_header( 'X-Discourse-Event', 'user_updated' );
        $this->request->set_body( $this->payload );
  	}

    public function tearDown(): void {
        parent::tearDown();

        $payload = json_decode( $this->payload );
        delete_metadata( 'user', null, 'discourse_username', null, true );
        delete_metadata( 'user', null, 'discourse_sso_user_id', null, true );
    }

    /**
     * update_user handles webhook results correctly.
     */
    public function test_update_user() {
        // Setup the user
        $payload        = json_decode( $this->payload );
        $discourse_user = $payload->user;
        $user           = wp_set_current_user( $discourse_user->external_id );

        // Perform update
        $result = $this->sync_user->update_user( $this->request );

        // Ensure the post meta is updated correctly.
        $this->assertEquals( get_user_meta( $user->ID, 'discourse_username', true ), $discourse_user->username );
        $this->assertEquals( get_user_meta( $user->ID, 'discourse_sso_user_id', true ), $discourse_user->id );
    }

    /**
     * update_user handles webhook results correctly when using discourse_sso_user_id.
     */
    public function test_update_user_using_discourse_sso_user_id() {
        // Setup request
        $this->payload              = $this->response_body_file( 'webhook_user' );
        $payload                    = json_decode( $this->payload );
        $payload->user->external_id = null;
        $this->payload              = json_encode( $payload );
        $this->signature            = hash_hmac( 'sha256', $this->payload, self::$plugin_options['webhook-secret'] );
        $this->request->set_header( 'X-Discourse-Event-Signature', "sha256={$this->signature}" );
        $this->request->set_body( $this->payload );

        // Setup the user
        $user_id        = self::factory()->user->create();
        $discourse_user = $payload->user;
        $user           = wp_set_current_user( $user_id );
        add_user_meta( $user->ID, 'discourse_sso_user_id', $discourse_user->id, true );

        // Perform update
        $result = $this->sync_user->update_user( $this->request );

        // Ensure the post meta is updated correctly.
        $this->assertEquals( get_user_meta( $user->ID, 'discourse_username', true ), $discourse_user->username );

        // Destroy the user
        if ( version_compare( get_bloginfo( 'version' ), '5.3', '<' ) ) {
			wp_set_current_user( 0 );
        }
        wp_delete_user( $user_id );
    }

    /**
     * update_user matches by email when the user confirms their email.
     */
    public function test_update_user_using_email() {
        // Setup options
        self::$plugin_options['webhook-match-user-email'] = 1;
        $this->sync_user->setup_options( self::$plugin_options );

        // Setup request
        $this->payload              = $this->response_body_file( 'webhook_user' );
        $payload                    = json_decode( $this->payload );
        $payload->user->external_id = null;
        $this->payload              = json_encode( $payload );
        $this->signature            = hash_hmac( 'sha256', $this->payload, self::$plugin_options['webhook-secret'] );
        $this->request->set_header( 'X-Discourse-Event-Signature', "sha256={$this->signature}" );
        $this->request->set_header( 'X-Discourse-Event', 'user_confirmed_email' );
        $this->request->set_body( $this->payload );

        // Setup the user
        $user_id        = self::factory()->user->create( array( 'user_email' => $payload->user->email ) );
        $discourse_user = $payload->user;
        $user           = wp_set_current_user( $user_id );

        // Perform update
        $result = $this->sync_user->update_user( $this->request );

        // Ensure the post meta is updated correctly.
        $this->assertEquals( get_user_meta( $user->ID, 'discourse_username', true ), $discourse_user->username );
        $this->assertEquals( get_user_meta( $user->ID, 'discourse_sso_user_id', true ), $discourse_user->id );

        // Destroy the user
        if ( version_compare( get_bloginfo( 'version' ), '5.3', '<' ) ) {
			wp_set_current_user( 0 );
        }
        wp_delete_user( $user_id );
    }

    /**
     * update_user matches by email when the user confirms their email without DiscourseConnect.
     */
    public function test_update_user_using_email_without_discourse_connect() {
        // Setup options
        self::$plugin_options['enable-sso']               = 0;
        self::$plugin_options['webhook-match-user-email'] = 1;
        $this->sync_user->setup_options( self::$plugin_options );

        // Setup request
        $this->payload              = $this->response_body_file( 'webhook_user' );
        $payload                    = json_decode( $this->payload );
        $payload->user->external_id = null;
        $this->payload              = json_encode( $payload );
        $this->signature            = hash_hmac( 'sha256', $this->payload, self::$plugin_options['webhook-secret'] );
        $this->request->set_header( 'X-Discourse-Event-Signature', "sha256={$this->signature}" );
        $this->request->set_header( 'X-Discourse-Event', 'user_confirmed_email' );
        $this->request->set_body( $this->payload );

        // Setup the user
        $user_id        = self::factory()->user->create( array( 'user_email' => $payload->user->email ) );
        $discourse_user = $payload->user;
        $user           = wp_set_current_user( $user_id );

        // Perform update
        $result = $this->sync_user->update_user( $this->request );

        // Ensure the post meta is updated correctly.
        $this->assertEquals( get_user_meta( $user->ID, 'discourse_username', true ), $discourse_user->username );
        $this->assertEquals( get_user_meta( $user->ID, 'discourse_sso_user_id', true ), $discourse_user->id );

        // Destroy the user
        if ( version_compare( get_bloginfo( 'version' ), '5.3', '<' ) ) {
			wp_set_current_user( 0 );
        }
        wp_delete_user( $user_id );
    }

    /**
     * update_user does not match by email when a user is created without DiscourseConnect.
     */
    public function test_update_user_created_does_not_match_by_email() {
		$linked_id = $this->update_user_by_email(
			'user_created',
			array(
				'enable-sso'               => 0,
				'webhook-match-user-email' => 1,
			)
		);

		$this->assertEmpty( $linked_id );
		$this->assertMatchesRegularExpression( '/webhook_user.WARNING: update_user.user_not_found/', $this->get_last_log() );
    }

    /**
     * update_user matches by email when a user is created with DiscourseConnect.
     */
    public function test_update_user_created_matches_by_email_with_discourse_connect() {
		$linked_id = $this->update_user_by_email( 'user_created', array( 'enable-sso' => 1 ) );

		$this->assertNotEmpty( $linked_id );
    }

    /**
     * update_user does not match by email when a user is created with DiscourseConnect and the DiscourseConnect Client.
     */
    public function test_update_user_created_does_not_match_by_email_with_sso_client() {
		$linked_id = $this->update_user_by_email(
			'user_created',
			array(
				'enable-sso'         => 1,
				'sso-client-enabled' => 1,
			)
		);

		$this->assertEmpty( $linked_id );
		$this->assertMatchesRegularExpression( '/webhook_user.WARNING: update_user.user_not_found/', $this->get_last_log() );
    }

    /**
     * update_user does not match by email when a user is updated.
     */
    public function test_update_user_updated_does_not_match_by_email() {
		$linked_id = $this->update_user_by_email( 'user_updated', array( 'webhook-match-user-email' => 1 ) );

		$this->assertEmpty( $linked_id );
		$this->assertMatchesRegularExpression( '/webhook_user.WARNING: update_user.user_not_found/', $this->get_last_log() );
    }

    /**
     * update_user does not match by email when a user confirms their email and matching by email is disabled.
     */
    public function test_update_user_confirmed_email_match_by_email_disabled() {
		$linked_id = $this->update_user_by_email( 'user_confirmed_email', array( 'webhook-match-user-email' => 0 ) );

		$this->assertEmpty( $linked_id );
		$this->assertMatchesRegularExpression( '/webhook_user.WARNING: update_user.user_not_found/', $this->get_last_log() );
    }

    /**
     * update_user matches by email when a user confirms their email and the DiscourseConnect Client is enabled.
     */
    public function test_update_user_confirmed_email_match_by_email_with_sso_client() {
		$linked_id = $this->update_user_by_email(
			'user_confirmed_email',
			array(
				'enable-sso'               => 0,
				'sso-client-enabled'       => 1,
				'webhook-match-user-email' => 1,
			)
		);

		$this->assertNotEmpty( $linked_id );
    }

    /**
     * update_user does not fire the user updated action when a user confirms their email.
     */
    public function test_update_user_confirmed_email_does_not_fire_user_updated_action() {
		$fired = did_action( 'wpdc_webhook_user_updated' );

		$this->update_user_by_email( 'user_confirmed_email', array( 'webhook-match-user-email' => 1 ) );

		$this->assertSame( $fired, did_action( 'wpdc_webhook_user_updated' ) );
    }

    /**
     * update_user creates the right logs if unable to find user.
     */
    public function test_update_user_unable_to_find_user() {
        // Setup request
        $this->payload              = $this->response_body_file( 'webhook_user' );
        $payload                    = json_decode( $this->payload );
        $payload->user->external_id = 999999;
        $this->payload              = json_encode( $payload );
        $this->signature            = hash_hmac( 'sha256', $this->payload, self::$plugin_options['webhook-secret'] );
        $this->request->set_header( 'X-Discourse-Event-Signature', "sha256={$this->signature}" );
        $this->request->set_body( $this->payload );

        // Setup the user
        $user_id        = self::factory()->user->create();
        $discourse_user = $payload->user;
        $user           = wp_set_current_user( $user_id );

        // Perform update
        $result = $this->sync_user->update_user( $this->request );

        // Ensure the right log is created.
        $log = $this->get_last_log();
        $this->assertMatchesRegularExpression( '/webhook_user.WARNING: update_user.user_not_found/', $log );
    }

    protected function update_user_by_email( $event, $options ) {
		$this->sync_user->setup_options( array_merge( self::$plugin_options, $options ) );
		$payload                    = json_decode( $this->response_body_file( 'webhook_user' ) );
		$payload->user->external_id = null;
		$payload->user->email       = uniqid( 'webhook-' ) . '@example.test';
		$this->payload              = wp_json_encode( $payload );
		$this->signature            = hash_hmac( 'sha256', $this->payload, self::$plugin_options['webhook-secret'] );
		$this->request->set_header( 'X-Discourse-Event-Signature', "sha256={$this->signature}" );
		$this->request->set_header( 'X-Discourse-Event', $event );
		$this->request->set_body( $this->payload );
		$user_id = self::factory()->user->create( array( 'user_email' => $payload->user->email ) );

		$this->sync_user->update_user( $this->request );

		$linked_id = get_user_meta( $user_id, 'discourse_sso_user_id', true );
		wp_delete_user( $user_id );

		return $linked_id;
    }
}
