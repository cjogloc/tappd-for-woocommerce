<?php
/**
 * One-off import of existing customers into Tappd.
 *
 * Sends identify (no events) with order count, total spent and last order date
 * as profile attributes, so segments work from day one. Historical orders are
 * not replayed as events: the ingestion API stamps events with the time they
 * arrive, which would put years of revenue on today's date and trigger
 * purchase journeys.
 *
 * @package Tappd_WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Customer sync.
 */
class Tappd_WC_Customer_Sync {

	const JOB_HOOK     = 'tappd_wc_sync_customers';
	const STATE_OPTION = 'tappd_wc_sync_state';
	const BATCH        = 50;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( self::JOB_HOOK, array( __CLASS__, 'run_batch' ) );
	}

	/**
	 * Start (or restart) the sync.
	 *
	 * @return bool
	 */
	public static function start() {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return false;
		}
		as_unschedule_all_actions( self::JOB_HOOK, array(), Tappd_WC_Plugin::AS_GROUP );

		$counts = count_users();
		$total  = isset( $counts['avail_roles']['customer'] ) ? (int) $counts['avail_roles']['customer'] : 0;

		update_option(
			self::STATE_OPTION,
			array(
				'status'     => 'running',
				'processed'  => 0,
				'total'      => $total,
				'started_at' => time(),
			),
			false
		);
		as_enqueue_async_action( self::JOB_HOOK, array( 1 ), Tappd_WC_Plugin::AS_GROUP );
		return true;
	}

	/**
	 * Process one page of customers.
	 *
	 * @param int $page Page, from 1.
	 */
	public static function run_batch( $page ) {
		$page  = max( 1, (int) $page );
		$users = get_users(
			array(
				'role'    => 'customer',
				'number'  => self::BATCH,
				'paged'   => $page,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'fields'  => 'ID',
			)
		);

		$calls = array();
		foreach ( $users as $user_id ) {
			$identity = Tappd_WC_Identity::from_user( (int) $user_id );
			if ( Tappd_WC_Identity::has_identifier( $identity ) ) {
				$calls[] = array(
					'path' => '/identify',
					'body' => Tappd_WC_Identity::identify_body( $identity, Tappd_WC_Payloads::customer_traits( (int) $user_id ) ),
				);
			}
		}
		// One job per batch; the queue sends them in order and retries the remainder on failure.
		Tappd_WC_Queue::push( $calls );

		$state              = (array) get_option( self::STATE_OPTION, array() );
		$state['processed'] = ( isset( $state['processed'] ) ? (int) $state['processed'] : 0 ) + count( $users );

		if ( count( $users ) < self::BATCH ) {
			$state['status']      = 'done';
			$state['finished_at'] = time();
		} else {
			as_schedule_single_action( time() + 5, self::JOB_HOOK, array( $page + 1 ), Tappd_WC_Plugin::AS_GROUP );
		}
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Current state for the settings screen.
	 *
	 * @return array
	 */
	public static function state() {
		return (array) get_option( self::STATE_OPTION, array() );
	}
}
