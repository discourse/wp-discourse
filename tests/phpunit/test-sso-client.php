<?php
/**
 * Class SSOClientTest
 *
 * @package WPDiscourse
 */

namespace WPDiscourse\Test;

use WPDiscourse\SSOClient\Client;
use WPDiscourse\SSOClient\Nonce;
use WPDiscourse\Test\UnitTest;

/**
 * SSOClient test case.
 */
class SSOClientTest extends UnitTest {

    /**
     * Discourse user id
     *
     * @access protected
     * @var int
     */
    protected $discourse_user_id;

    /**
     * User id
     *
     * @access protected
     * @var int
     */
    protected $user_id;

    /**
     * Secret
     *
     * @access protected
     * @var string
     */
    protected $secret;

    /**
     * Nonce
     *
     * @access protected
     * @var string
     */
    protected $nonce;

    /**
     * Query args
     *
     * @access protected
     * @var array
     */
    protected $query_args;

    /**
     * Client
     *
     * @access protected
     * @var \WPDiscourse\SSOClient\Client
     */
    protected $sso_client;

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

    public static function setUpBeforeClass(): void {
		parent::initialize_shared_variables();
		wp_logout();

		if ( version_compare( get_bloginfo( 'version' ), '5.3', '<' ) ) {
			// See https://core.trac.wordpress.org/ticket/35488
			wp_set_current_user( 0 );
			}
    }

    public function setUp(): void {
		parent::setUp();

		$this->discourse_user_id = 5;
		$this->user_id           = self::factory()->user->create();
		$this->secret            = 'secret';
		$this->nonce             = 'abcd';
		$this->query_args        = array(
			'admin'          => true,
			'moderator'      => false,
			'avatar_url'     => 'http://localhost:3000/uploads/default/original/1X/62dda77e6e54c07af7475f57efd151c9689cbd05.png',
			'email'          => 'angus@test.com',
			'external_id'    => "$this->discourse_user_id",
			'groups'         => 'trust_level_0,admins,staff,trust_level_1',
			'name'           => 'Angus McLeod',
			'username'       => 'angus',
			'nonce'          => Nonce::get_instance()->create( '_discourse_sso' ),
			'return_sso_url' => utf8_uri_encode( 'http://localhost:8888/' ),
		);
		$this->payload           = base64_encode( http_build_query( $this->query_args ) );
		$this->signature         = hash_hmac( 'sha256', $this->payload, $this->secret );

		self::$plugin_options['sso-secret']         = $this->secret;
		self::$plugin_options['sso-client-enabled'] = true;

		$this->sso_client = \Mockery::mock( Client::class )->makePartial();
		$this->sso_client->shouldReceive( 'redirect_to' )->andReturnArg( 0 );
		$this->sso_client->setup_options( self::$plugin_options );
		$this->sso_client->setup_logger();

		$_GET['sso'] = $this->payload;
		$_GET['sig'] = rawurlencode( $this->signature );
    }

    public function tearDown(): void {
		parent::tearDown();

		$_GET['sso'] = null;
		$_GET['sig'] = null;
		delete_metadata( 'user', null, 'discourse_username', null, true );
		delete_metadata( 'user', null, 'discourse_sso_user_id', null, true );
		wp_logout();

		if ( version_compare( get_bloginfo( 'version' ), '5.3', '<' ) ) {
			// See https://core.trac.wordpress.org/ticket/35488
			wp_set_current_user( 0 );
			}
    }

    /**
     * parse_request authenticates a user and updates their metadata correctly.
     */
    public function test_parse_request() {
		add_user_meta( $this->user_id, 'discourse_sso_user_id', $this->discourse_user_id );

		$parse_result = $this->sso_client->parse_request();

		$user = wp_get_current_user();
		$this->assertEquals( $user->ID, $this->user_id );
		$this->assertEquals( get_user_meta( $user->ID, 'discourse_username', true ), $this->query_args['username'] );
		$this->assertEquals( get_user_meta( $user->ID, 'discourse_sso_user_id', true ), $this->query_args['external_id'] );
		$this->assertEquals( $parse_result, $this->query_args['return_sso_url'] );
    }

    /**
     * parse_request handles invalid signatures correctly.
     */
    public function test_parse_request_invalid_signature() {
		$_GET['sig']  = rawurlencode( hash_hmac( 'sha256', $this->payload, 'wrong-secret' ) );
		$parse_result = $this->sso_client->parse_request();

		$user = wp_get_current_user();
		$this->assertNotEquals( $user->ID, $this->user_id );

		$log = $this->get_last_log();
		$this->assertMatchesRegularExpression( '/sso_client.ERROR: parse_request.invalid_signature/', $log );
    }

    /**
     * parse_request handles failure to get_user_id correctly
     */
    public function test_parse_request_get_user_failed() {
		$this->query_args['username'] = '';
		$this->payload                = base64_encode( http_build_query( $this->query_args ) );
		$_GET['sso']                  = $this->payload;
		$_GET['sig']                  = rawurlencode( hash_hmac( 'sha256', $this->payload, $this->secret ) );

		$parse_result = $this->sso_client->parse_request();

		$user = wp_get_current_user();
		$this->assertNotEquals( $user->ID, $this->user_id );

		$log = $this->get_last_log();
		$this->assertMatchesRegularExpression( '/sso_client.ERROR: parse_request.get_user_id/', $log );
    }

    /**
     * parse_request handles failure to update_user correctly
     */
    public function test_parse_request_update_user_failed() {
		add_filter( 'wpdc_sso_client_updated_user', array( $this, 'invalid_update_user_filter' ), 10, 2 );

		$parse_result = $this->sso_client->parse_request();

		$user = wp_get_current_user();
		$this->assertNotEquals( $user->ID, $this->user_id );

		$log = $this->get_last_log();
		$this->assertMatchesRegularExpression( '/sso_client.ERROR: parse_request.update_user/', $log );

		remove_filter( 'wpdc_sso_client_updated_user', array( $this, 'invalid_update_user_filter' ), 10 );
    }

    /**
     * parse_request does not create new users if user creation is disabled.
     */
    public function test_parse_request_disable_create_user() {
		self::$plugin_options['sso-client-disable-create-user'] = 1;
		$this->sso_client->setup_options( self::$plugin_options );

		$parse_result = $this->sso_client->parse_request();

		$log = $this->get_last_log();
		$this->assertMatchesRegularExpression( '/sso_client.ERROR: parse_request.get_user_id/', $log );
		$this->assertMatchesRegularExpression( '/"code":"no_matching_user"/', $log );
    }

    /**
     * parse_request does not match an existing user to an email that only matches after a second decode.
     */
    public function test_parse_request_sync_by_email_double_encoded_email() {
		$this->setup_sync_by_email();
		$victim_id = self::factory()->user->create( array( 'user_email' => 'victim-a@example.test' ) );
		$this->set_payload(
			array(
				'email'       => "victim-a%40example.test%3Ca'%3E@attacker.example",
				'external_id' => '101',
				'username'    => 'attacker_a',
			)
		);

		$this->sso_client->parse_request();

		$this->assertTrue( is_user_logged_in() );
		$this->assertNotEquals( $victim_id, get_current_user_id() );
		$this->assertEmpty( get_user_meta( $victim_id, 'discourse_sso_user_id', true ) );
    }

    /**
     * parse_request does not link a logged in user to an email that only matches after a second decode.
     */
    public function test_parse_request_logged_in_double_encoded_email() {
		$victim_id = self::factory()->user->create( array( 'user_email' => 'victim-b@example.test' ) );
		wp_set_current_user( $victim_id );
		$this->set_payload(
			array(
				'email'       => "victim-b%40example.test%3Ca'%3E@attacker.example",
				'external_id' => '102',
			)
		);

		$this->sso_client->parse_request();

		$this->assertEmpty( get_user_meta( $victim_id, 'discourse_sso_user_id', true ) );
		$this->assertEquals( 1, get_user_meta( $victim_id, 'discourse_mismatched_emails', true ) );
    }

    /**
     * parse_request does not match an existing user to an email that only matches after removing percent-encoded octets.
     */
    public function test_parse_request_sync_by_email_percent_encoded_octet() {
		$this->setup_sync_by_email();
		$victim_id = self::factory()->user->create( array( 'user_email' => 'victim-c@example.test' ) );
		$this->set_payload(
			array(
				'email'       => 'victim-c%2541@example.test',
				'external_id' => '103',
				'username'    => 'attacker_c',
			)
		);

		$this->sso_client->parse_request();

		$this->assertTrue( is_user_logged_in() );
		$this->assertNotEquals( $victim_id, get_current_user_id() );
		$this->assertEquals( 'victim-c%2541@example.test', wp_get_current_user()->user_email );
    }

    /**
     * parse_request does not link a logged in user to an email that only matches after removing percent-encoded octets.
     */
    public function test_parse_request_logged_in_percent_encoded_octet() {
		$victim_id = self::factory()->user->create( array( 'user_email' => 'victim-d@example.test' ) );
		wp_set_current_user( $victim_id );
		$this->set_payload(
			array(
				'email'       => 'victim-d%2541@example.test',
				'external_id' => '107',
			)
		);

		$this->sso_client->parse_request();

		$this->assertEmpty( get_user_meta( $victim_id, 'discourse_sso_user_id', true ) );
		$this->assertEquals( 1, get_user_meta( $victim_id, 'discourse_mismatched_emails', true ) );
    }

    /**
     * parse_request links a logged in user with a matching email.
     *
     * @dataProvider linkable_emails
     */
    public function test_parse_request_logged_in_matching_email( $email, $external_id ) {
		$user_id = self::factory()->user->create( array( 'user_email' => $email ) );
		wp_set_current_user( $user_id );
		$this->set_payload(
			array(
				'email'       => $email,
				'external_id' => $external_id,
			)
		);

		$this->sso_client->parse_request();

		$this->assertEquals( $external_id, get_user_meta( $user_id, 'discourse_sso_user_id', true ) );
		$this->assertEquals( 1, get_user_meta( $user_id, 'discourse_sso_client_synced', true ) );
    }

    public function linkable_emails() {
		return array(
			array( 'linked@example.test', '110' ),
			array( 'first+linked@example.test', '111' ),
			array( "o'linked@example.test", '112' ),
		);
    }

    /**
     * parse_request does not link a logged in user without a valid nonce.
     */
    public function test_parse_request_logged_in_invalid_nonce() {
		$user_id = self::factory()->user->create( array( 'user_email' => 'linking@example.test' ) );
		wp_set_current_user( $user_id );
		$this->set_payload(
			array(
				'email'       => 'linking@example.test',
				'external_id' => '108',
				'nonce'       => 'invalid',
			)
		);

		$this->sso_client->parse_request();

		$this->assertEmpty( get_user_meta( $user_id, 'discourse_sso_user_id', true ) );

		$log = $this->get_last_log();
		$this->assertMatchesRegularExpression( '/"code":"expired_nonce"/', $log );
    }

    /**
     * parse_request authenticates a linked user when the response has no email.
     */
    public function test_parse_request_missing_email_linked_user() {
		$this->allow_missing_email();
		add_user_meta( $this->user_id, 'discourse_sso_user_id', '109' );
		unset( $this->query_args['email'] );
		$this->set_payload( array( 'external_id' => '109' ) );

		$this->sso_client->parse_request();

		$this->assertEquals( $this->user_id, get_current_user_id() );
    }

    /**
     * parse_request does not pass an email to hooks when the response has no email.
     */
    public function test_parse_request_missing_email_hooks() {
		$this->allow_missing_email();
		add_user_meta( $this->user_id, 'discourse_sso_user_id', '117' );
		unset( $this->query_args['email'] );
		$this->set_payload( array( 'external_id' => '117' ) );
		$hook_query = null;
		$filter     = function ( $updated_user, $query ) use ( &$hook_query ) {
			$hook_query = $query;
			return $updated_user;
		};
		add_filter( 'wpdc_sso_client_updated_user', $filter, 10, 2 );

		$this->sso_client->parse_request();

		remove_filter( 'wpdc_sso_client_updated_user', $filter, 10 );
		$this->assertEquals( $this->user_id, get_current_user_id() );
		$this->assertArrayNotHasKey( 'email', $hook_query );
    }

    /**
     * parse_request rejects a linked user when the response has an invalid email.
     */
    public function test_parse_request_invalid_email_linked_user() {
		add_user_meta( $this->user_id, 'discourse_sso_user_id', '116' );
		$this->set_payload(
			array(
				'email'       => 'not-an-email',
				'external_id' => '116',
			)
		);

		$this->sso_client->parse_request();

		$this->assertFalse( is_user_logged_in() );

		$log = $this->get_last_log();
		$this->assertMatchesRegularExpression( '/sso_client.ERROR: parse_request.invalid_response/', $log );
    }

    /**
     * parse_request rejects a linked user when the response has an invalid email and missing emails are allowed.
     */
    public function test_parse_request_invalid_email_linked_user_missing_email_allowed() {
		$this->allow_missing_email();
		add_user_meta( $this->user_id, 'discourse_sso_user_id', '119' );
		$this->set_payload(
			array(
				'email'       => 'not-an-email',
				'external_id' => '119',
			)
		);

		$this->sso_client->parse_request();

		$this->assertFalse( is_user_logged_in() );

		$log = $this->get_last_log();
		$this->assertMatchesRegularExpression( '/sso_client.ERROR: parse_request.invalid_response/', $log );
    }

    /**
     * parse_request does not create a user when the response has no email.
     */
    public function test_parse_request_missing_email_new_user() {
		$this->allow_missing_email();
		unset( $this->query_args['email'] );
		$this->set_payload(
			array(
				'external_id' => '113',
				'username'    => 'missing_email',
			)
		);

		$this->sso_client->parse_request();

		$this->assertFalse( is_user_logged_in() );
		$this->assertFalse( get_user_by( 'login', 'missing_email' ) );

		$log = $this->get_last_log();
		$this->assertMatchesRegularExpression( '/sso_client.ERROR: parse_request.get_user_id/', $log );
		$this->assertMatchesRegularExpression( '/"code":"missing_email"/', $log );
    }

    /**
     * parse_request skips sync by email when the response has no email.
     */
    public function test_parse_request_sync_by_email_skipped_without_email() {
		$this->allow_missing_email( array( 'sso-client-sync-by-email' => 1 ) );
		unset( $this->query_args['email'] );
		$this->set_payload(
			array(
				'external_id' => '114',
				'username'    => 'missing_email_sync',
			)
		);

		$this->sso_client->parse_request();

		$this->assertFalse( is_user_logged_in() );

		$log = $this->get_last_log();
		$this->assertMatchesRegularExpression( '/"code":"missing_email"/', $log );
    }

    /**
     * parse_request does not link a logged in user with a blank email when the response has no email.
     */
    public function test_parse_request_logged_in_missing_email() {
		$this->allow_missing_email();
		$blank_id = self::factory()->user->create( array( 'user_email' => '' ) );
		$this->assertSame( '', get_userdata( $blank_id )->user_email );
		wp_set_current_user( $blank_id );
		unset( $this->query_args['email'] );
		$this->set_payload( array( 'external_id' => '115' ) );

		$this->sso_client->parse_request();

		$this->assertEmpty( get_user_meta( $blank_id, 'discourse_sso_user_id', true ) );
		$this->assertEmpty( get_user_meta( $blank_id, 'discourse_mismatched_emails', true ) );
		$this->assertEquals( 1, get_user_meta( $blank_id, 'discourse_missing_email', true ) );
    }

    /**
     * parse_request rejects a response without an email when missing emails are not allowed.
     */
    public function test_parse_request_missing_email_not_allowed() {
		add_user_meta( $this->user_id, 'discourse_sso_user_id', '118' );
		unset( $this->query_args['email'] );
		$this->set_payload( array( 'external_id' => '118' ) );

		$this->sso_client->parse_request();

		$this->assertFalse( is_user_logged_in() );

		$log = $this->get_last_log();
		$this->assertMatchesRegularExpression( '/sso_client.ERROR: parse_request.missing_email/', $log );
		$this->assertMatchesRegularExpression( '/"code":"missing_email"/', $log );
    }

    /**
     * set_user_notice shows a notice when Discourse did not supply an email for linking.
     */
    public function test_set_user_notice_missing_email() {
		global $pagenow;
		$previous_pagenow = $pagenow;
		$pagenow          = 'profile.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		wp_set_current_user( $this->user_id );
		update_user_meta( $this->user_id, 'discourse_missing_email', 1 );

		ob_start();
		$this->sso_client->set_user_notice();
		$notice  = ob_get_clean();
		$pagenow = $previous_pagenow; // phpcs:ignore WordPress.WP.GlobalVariablesOverride

		$this->assertStringContainsString( 'Discourse did not supply an email address', $notice );
		$this->assertEmpty( get_user_meta( $this->user_id, 'discourse_missing_email', true ) );
    }

    /**
     * parse_request rejects a response with an invalid email.
     */
    public function test_parse_request_invalid_email() {
		$this->setup_sync_by_email();
		$this->set_payload(
			array(
				'email'       => 'not-an-email',
				'external_id' => '104',
				'username'    => 'invalid_email',
			)
		);

		$this->sso_client->parse_request();

		$this->assertFalse( is_user_logged_in() );
		$this->assertFalse( get_user_by( 'login', 'invalid_email' ) );

		$log = $this->get_last_log();
		$this->assertMatchesRegularExpression( '/sso_client.ERROR: parse_request.invalid_response/', $log );
    }

    /**
     * parse_request matches an existing user whose email contains a plus sign.
     */
    public function test_parse_request_sync_by_email_plus_sign() {
		$this->setup_sync_by_email();
		$user_id = self::factory()->user->create( array( 'user_email' => 'first+second@example.test' ) );
		$this->set_payload(
			array(
				'email'       => 'first+second@example.test',
				'external_id' => '105',
			)
		);

		$this->sso_client->parse_request();

		$this->assertEquals( $user_id, get_current_user_id() );
    }

    /**
     * parse_request redirects to a return url with non-latin characters.
     */
    public function test_parse_request_non_latin_return_url() {
		add_user_meta( $this->user_id, 'discourse_sso_user_id', '106' );
		$this->set_payload(
			array(
				'external_id'    => '106',
				'return_sso_url' => utf8_uri_encode( 'http://localhost:8888/привет-мир/' ),
			)
		);

		$parse_result = $this->sso_client->parse_request();

		$this->assertEquals( 'http://localhost:8888/привет-мир/', $parse_result );
    }

    /**
     * parse_request does not authenticate a response when the secret is empty.
     */
    public function test_parse_request_empty_secret() {
		$options               = self::$plugin_options;
		$options['sso-secret'] = '';
		$this->sso_client->setup_options( $options );
		add_user_meta( $this->user_id, 'discourse_sso_user_id', '113' );
		$this->secret = '';
		$this->set_payload( array( 'external_id' => '113' ) );

		$this->sso_client->parse_request();

		$this->assertNotEquals( $this->user_id, get_current_user_id() );
		$this->assertFalse( is_user_logged_in() );

		$log = $this->get_last_log();
		$this->assertMatchesRegularExpression( '/sso_client.ERROR: parse_request.invalid_signature/', $log );
    }

    protected function setup_sync_by_email() {
		$options                                   = self::$plugin_options;
		$options['sso-client-sync-by-email']       = 1;
		$options['sso-client-disable-create-user'] = 0;
		$this->sso_client->setup_options( $options );
    }

    protected function allow_missing_email( $extra_options = array() ) {
		$options                                   = array_merge( self::$plugin_options, $extra_options );
		$options['sso-client-allow-missing-email'] = 1;
		$options['sso-client-disable-create-user'] = 0;
		$this->sso_client->setup_options( $options );
    }

    protected function set_payload( $args ) {
		$this->query_args = array_merge( $this->query_args, $args );
		$this->payload    = base64_encode( http_build_query( $this->query_args ) );
		$_GET['sso']      = $this->payload;
		$_GET['sig']      = rawurlencode( hash_hmac( 'sha256', $this->payload, $this->secret ) );
    }

    public function invalid_update_user_filter( $updated_user, $query ) {
		$updated_user['ID'] = 23;
		return $updated_user;
    }
}
