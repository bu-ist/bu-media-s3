<?php
/**
 * Tests for the dry-run report's crop comparison.
 *
 * @package BU MediaS3
 */

use PHPUnit\Framework\TestCase;
use function BU\Plugins\MediaS3\get_lambda_crop_changes;
use function BU\Plugins\MediaS3\get_lambda_crop_positions;

class LambdaCropChangesTest extends TestCase {

	public function test_absent_record_to_top_crop_reports_center_to_top() {
		$after = array(
			'thumbnail'          => array( 'width' => 150, 'height' => 150, 'crop' => true ),
			'responsive_profile' => array( 'width' => 300, 'height' => 400, 'crop' => array( 'center', 'top' ) ),
		);

		$this->assertSame(
			array(
				array(
					'size-key' => '300x400',
					'names'    => 'responsive_profile',
					'before'   => 'center',
					'after'    => 'top',
				),
			),
			get_lambda_crop_changes( array(), $after )
		);
	}

	public function test_center_array_and_boolean_crops_are_both_center() {
		$positions = get_lambda_crop_positions(
			array(
				'a' => array( 'width' => 10, 'height' => 10, 'crop' => array( 'center', 'center' ) ),
				'b' => array( 'width' => 20, 'height' => 20, 'crop' => true ),
				'c' => array( 'width' => 30, 'height' => 0, 'crop' => false ),
			)
		);

		$this->assertSame( array( 'center', 'center', 'center' ), array_column( $positions, 'position' ) );
	}

	public function test_first_size_with_a_width_and_height_wins_as_in_the_lambda() {
		$positions = get_lambda_crop_positions(
			array(
				'first'  => array( 'width' => 300, 'height' => 400, 'crop' => true ),
				'second' => array( 'width' => 300, 'height' => 400, 'crop' => array( 'left', 'top' ) ),
			)
		);

		$this->assertSame( 'center', $positions['300x400']['position'] );
		$this->assertSame( 'first, second', $positions['300x400']['names'] );
	}

	public function test_size_removed_from_the_theme_goes_back_to_center() {
		$before = array( 'old' => array( 'width' => 50, 'height' => 60, 'crop' => array( 'right', 'bottom' ) ) );

		$changes = get_lambda_crop_changes( $before, array() );

		$this->assertSame( 'right,bottom', $changes[0]['before'] );
		$this->assertSame( 'center', $changes[0]['after'] );
	}

	public function test_identical_sets_report_no_changes() {
		$sizes = array( 'responsive_profile' => array( 'width' => 300, 'height' => 400, 'crop' => array( 'center', 'top' ) ) );

		$this->assertSame( array(), get_lambda_crop_changes( $sizes, $sizes ) );
	}
}
