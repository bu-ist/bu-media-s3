<?php
/**
 * Unit test bootstrap with stand-ins for the WordPress functions and AWS SDK classes the sizes record code uses.
 *
 * The stand-ins keep their state in $GLOBALS['bms3']. Each test resets it with bms3_reset().
 *
 * @package BU MediaS3
 */

// phpcs:disable

namespace Aws {
	class Result implements \ArrayAccess {
		private $data;
		public function __construct( array $data = array() ) {
			$this->data = $data;
		}
		#[\ReturnTypeWillChange]
		public function offsetExists( $offset ) {
			return isset( $this->data[ $offset ] );
		}
		#[\ReturnTypeWillChange]
		public function offsetGet( $offset ) {
			return $this->data[ $offset ];
		}
		#[\ReturnTypeWillChange]
		public function offsetSet( $offset, $value ) {
			$this->data[ $offset ] = $value;
		}
		#[\ReturnTypeWillChange]
		public function offsetUnset( $offset ) {
			unset( $this->data[ $offset ] );
		}
	}
}

namespace Aws\Exception {
	class AwsException extends \RuntimeException {}
}

namespace Aws\DynamoDb\Exception {
	class DynamoDbException extends \Aws\Exception\AwsException {}
}

namespace Aws\DynamoDb {
	/**
	 * Records constructor options and putItem calls. $GLOBALS['bms3']['dynamodb'] sets the outcome: 'ok'
	 * returns a Result, 'dynamodb-error' throws DynamoDbException, and 'constructor-error' throws from new.
	 */
	class DynamoDbClient {
		public function __construct( array $args ) {
			$GLOBALS['bms3']['client_args'][] = $args;
			if ( 'constructor-error' === $GLOBALS['bms3']['dynamodb'] ) {
				throw new \Error( 'Class "Aws\DynamoDb\DynamoDbClient" not found' );
			}
		}
		public function putItem( array $params ) {
			$GLOBALS['bms3']['put_calls'][] = $params;
			if ( 'dynamodb-error' === $GLOBALS['bms3']['dynamodb'] ) {
				throw new Exception\DynamoDbException( 'Connection timed out' );
			}
			return new \Aws\Result( array() );
		}
	}
}

namespace {
	define( 'ACCESS_RULES_TABLE', 'test-AccessControl' );
	define( 'S3_UPLOADS_KEY', 'test-key' );
	define( 'S3_UPLOADS_SECRET', 'test-secret' );
	define( 'MINUTE_IN_SECONDS', 60 );

	function bms3_reset() {
		$GLOBALS['bms3'] = array(
			'site_url'     => 'http://example.test/site',
			'sizes'        => array(
				'thumbnail'                => array( 'width' => 150, 'height' => 150, 'crop' => true ),
				'responsive_profile'       => array( 'width' => 300, 'height' => 400, 'crop' => array( 'center', 'top' ) ),
				'responsive_profile_large' => array( 'width' => 600, 'height' => 800, 'crop' => array( 'center', 'top' ) ),
			),
			'options'      => array(),
			'autoload'     => array(),
			'transients'   => array(),
			'blog_admin'   => true,
			'ajax'         => false,
			'customize'    => false,
			'can'          => true,
			'filters'      => array(),
			'dynamodb'     => 'ok',
			'client_args'  => array(),
			'put_calls'    => array(),
			'option_reads' => 0,
		);
	}
	bms3_reset();

	function get_site_url() {
		return $GLOBALS['bms3']['site_url'];
	}
	function wp_get_registered_image_subsizes() {
		return $GLOBALS['bms3']['sizes'];
	}
	function wp_json_encode( $data ) {
		return json_encode( $data );
	}
	function get_option( $name, $default = false ) {
		$GLOBALS['bms3']['option_reads']++;
		return array_key_exists( $name, $GLOBALS['bms3']['options'] ) ? $GLOBALS['bms3']['options'][ $name ] : $default;
	}
	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['bms3']['options'][ $name ] = $value;
		$GLOBALS['bms3']['autoload'][ $name ] = $autoload;
		return true;
	}
	function is_blog_admin() {
		return $GLOBALS['bms3']['blog_admin'];
	}
	function wp_doing_ajax() {
		return $GLOBALS['bms3']['ajax'];
	}
	function is_customize_preview() {
		return $GLOBALS['bms3']['customize'];
	}
	function get_transient( $name ) {
		return isset( $GLOBALS['bms3']['transients'][ $name ] ) ? $GLOBALS['bms3']['transients'][ $name ] : false;
	}
	function set_transient( $name, $value, $expiration = 0 ) {
		$GLOBALS['bms3']['transients'][ $name ] = $value;
		return true;
	}
	function current_user_can( $capability ) {
		return 'edit_posts' === $capability && $GLOBALS['bms3']['can'];
	}
	function apply_filters( $hook, $value ) {
		return array_key_exists( $hook, $GLOBALS['bms3']['filters'] ) ? $GLOBALS['bms3']['filters'][ $hook ] : $value;
	}

	require dirname( __DIR__ ) . '/src/dynamodb-crop.php';
}
