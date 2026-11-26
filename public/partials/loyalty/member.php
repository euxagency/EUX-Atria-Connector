<?php
/**
 * Loyalty member view: points balance, member card, points history and how the program works.
 * Logged-in members only.
 *
 * Override by copying to yourtheme/atria-connector/loyalty/member.php.
 *
 * @var array $args {
 *     @type string     $first_name         The member's first name.
 *     @type string     $barcode            The loyalty barcode.
 *     @type string     $barcode_image_url  The barcode image url.
 *     @type int|null   $balance            Points balance (allocation - redemption), or null when Atria can't be reached.
 *     @type int|null   $allocation_points  Points earned in Atria (lifetime), or null.
 *     @type int|null   $redemption_points  Points redeemed in Atria (lifetime), or null.
 *     @type array      $program            { earn_amount, earn_points, redeem_points, redeem_reward, whole_rewards_only }.
 *     @type bool       $has_earn           Whether the store has an earn ratio set.
 *     @type bool       $has_reward         Whether the store has a reward set.
 *     @type float|null $worth              What the balance is worth, or null.
 *     @type int|null   $points_to_next     Points still needed for the next reward, or null.
 *     @type float|null $redeemed_worth     What the lifetime redeemed points were worth, or null.
 *     @type int        $this_month         Points earned this month (from the points history).
 *     @type array      $activity           { tab, tabs, logs, page, total_pages, previous_url, next_url }.
 * }
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/public/partials
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$program  = $args['program'];
$activity = $args['activity'];

// An amount in the store currency, without decimals when it's whole (e.g. $10, $2.50).
$atria_connector_money = function ( $amount ) {
	$decimals = floor( $amount ) == $amount ? 0 : wc_get_price_decimals(); // phpcs:ignore Universal.Operators.StrictComparisons -- Float compared to its floor.
	return wc_price( $amount, array( 'decimals' => $decimals ) );
};
?>
<div class="atria-connector-loyalty atria-connector-loyalty--member">
	<?php wc_print_notices(); ?>

	<!-- Balance heading. -->
	<div class="atria-connector-loyalty__label"><?php esc_html_e( 'Your balance', 'atria-connector' ); ?></div>
	<h2 class="atria-connector-loyalty__heading">
		<?php
		if ( null === $args['points_to_next'] ) {
			esc_html_e( 'Your loyalty points', 'atria-connector' );
		} elseif ( $args['points_to_next'] > 0 ) {
			echo wp_kses(
				sprintf(
					/* translators: %s: points. */
					_n( 'You\'re %s point from your <em>next reward</em>.', 'You\'re %s points from your <em>next reward</em>.', $args['points_to_next'], 'atria-connector' ),
					esc_html( number_format_i18n( $args['points_to_next'] ) )
				),
				array( 'em' => array() )
			);
		} else {
			echo wp_kses( __( 'You\'ve got enough points to <em>redeem today</em>.', 'atria-connector' ), array( 'em' => array() ) );
		}
		?>
	</h2>
	<p class="atria-connector-loyalty__lead">
		<?php esc_html_e( 'Keep an eye on your points below. You can use them at checkout.', 'atria-connector' ); ?>
	</p>

	<div class="atria-connector-loyalty__row">

		<!-- Points balance and totals. -->
		<div class="atria-connector-loyalty__balance">
			<div>
				<div class="atria-connector-loyalty__label"><?php esc_html_e( 'Points balance', 'atria-connector' ); ?></div>
				<?php if ( null === $args['balance'] ) : ?>
					<p><?php esc_html_e( 'Your points balance isn\'t available right now. Please check back soon.', 'atria-connector' ); ?></p>
				<?php else : ?>
					<div class="atria-connector-loyalty__points">
						<?php echo esc_html( number_format_i18n( $args['balance'] ) ); ?>
						<span><?php echo esc_html( _n( 'point', 'points', $args['balance'], 'atria-connector' ) ); ?></span>
					</div>
					<?php if ( $args['has_reward'] ) : ?>
						<div class="atria-connector-loyalty__worth">
							<?php
							/* translators: %s: amount, e.g. $4.50. */
							echo wp_kses_post( sprintf( __( 'Worth <b>%s</b> off your next order.', 'atria-connector' ), wc_price( $args['worth'] ) ) );
							?>
						</div>
					<?php endif; ?>
				<?php endif; ?>
			</div>

			<div class="atria-connector-loyalty__totals">
				<?php if ( null !== $args['allocation_points'] ) : ?>
					<div>
						<div class="atria-connector-loyalty__total-label"><?php esc_html_e( 'Lifetime earned', 'atria-connector' ); ?></div>
						<div class="atria-connector-loyalty__total-value">
							<?php
							/* translators: %s: points. */
							echo esc_html( sprintf( __( '%s pts', 'atria-connector' ), number_format_i18n( $args['allocation_points'] ) ) );
							?>
						</div>
					</div>
				<?php endif; ?>

				<?php if ( null !== $args['redeemed_worth'] ) : ?>
					<div>
						<div class="atria-connector-loyalty__total-label"><?php esc_html_e( 'Lifetime redeemed', 'atria-connector' ); ?></div>
						<div class="atria-connector-loyalty__total-value"><?php echo wp_kses_post( wc_price( $args['redeemed_worth'] ) ); ?></div>
					</div>
				<?php endif; ?>

				<div>
					<div class="atria-connector-loyalty__total-label"><?php esc_html_e( 'This month', 'atria-connector' ); ?></div>
					<div class="atria-connector-loyalty__total-value">
						<?php
						/* translators: %s: points, e.g. +120. */
						echo esc_html( sprintf( __( '%s pts', 'atria-connector' ), ( $args['this_month'] > 0 ? '+' : '' ) . number_format_i18n( $args['this_month'] ) ) );
						?>
					</div>
				</div>
			</div>
		</div>

		<!-- Member card. -->
		<div class="atria-connector-loyalty__card">
			<div class="atria-connector-loyalty__label"><?php esc_html_e( 'Member card', 'atria-connector' ); ?></div>
			<?php if ( '' !== $args['first_name'] ) : ?>
				<p class="atria-connector-loyalty__name">
					<?php
					/* translators: %s: first name. */
					echo esc_html( sprintf( __( 'Hello, %s.', 'atria-connector' ), $args['first_name'] ) );
					?>
				</p>
			<?php endif; ?>
			<img
				class="atria-connector-loyalty__barcode"
				src="<?php echo esc_url( $args['barcode_image_url'] ); ?>"
				<?php /* translators: %s: barcode. */ ?>
				alt="<?php echo esc_attr( sprintf( __( 'Loyalty barcode %s', 'atria-connector' ), $args['barcode'] ) ); ?>"
			>
			<div class="atria-connector-loyalty__barcode-number"><?php echo esc_html( $args['barcode'] ); ?></div>
		</div>

	</div>

	<!-- Points history. -->
	<div class="atria-connector-loyalty__activity">
		<div class="atria-connector-loyalty__label"><?php esc_html_e( 'Recent activity', 'atria-connector' ); ?></div>
		<h3 class="atria-connector-loyalty__subheading"><?php echo wp_kses( __( 'Your points <em>history</em>', 'atria-connector' ), array( 'em' => array() ) ); ?></h3>

		<nav class="atria-connector-loyalty__tabs" aria-label="<?php esc_attr_e( 'Points history', 'atria-connector' ); ?>">
			<?php foreach ( $activity['tabs'] as $key => $tab ) : ?>
				<a
					href="<?php echo esc_url( $tab['url'] ); ?>"
					class="atria-connector-loyalty__tab<?php echo $key === $activity['tab'] ? ' is-active' : ''; ?>"
					<?php echo $key === $activity['tab'] ? 'aria-current="page"' : ''; ?>
				><?php echo esc_html( $tab['label'] ); ?></a>
			<?php endforeach; ?>
		</nav>

		<!-- The same table as the WooCommerce My Account orders. -->
		<table class="woocommerce-orders-table woocommerce-MyAccount-orders shop_table shop_table_responsive my_account_orders account-orders-table atria-connector-loyalty__table">
			<thead>
				<tr>
					<th scope="col" class="woocommerce-orders-table__header woocommerce-orders-table__header-date"><span class="nobr"><?php esc_html_e( 'Date', 'atria-connector' ); ?></span></th>
					<th scope="col" class="woocommerce-orders-table__header woocommerce-orders-table__header-activity"><span class="nobr"><?php esc_html_e( 'Activity', 'atria-connector' ); ?></span></th>
					<th scope="col" class="woocommerce-orders-table__header woocommerce-orders-table__header-earned"><span class="nobr"><?php esc_html_e( 'Earned', 'atria-connector' ); ?></span></th>
					<th scope="col" class="woocommerce-orders-table__header woocommerce-orders-table__header-redeemed"><span class="nobr"><?php esc_html_e( 'Redeemed', 'atria-connector' ); ?></span></th>
					<th scope="col" class="woocommerce-orders-table__header woocommerce-orders-table__header-balance"><span class="nobr"><?php esc_html_e( 'Balance', 'atria-connector' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $activity['logs'] ) ) : ?>
					<tr class="woocommerce-orders-table__row">
						<td class="woocommerce-orders-table__cell atria-connector-loyalty__empty" colspan="5"><?php esc_html_e( 'No activity yet.', 'atria-connector' ); ?></td>
					</tr>
				<?php else : ?>
					<?php foreach ( $activity['logs'] as $row ) : ?>
						<tr class="woocommerce-orders-table__row">
							<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-date" data-title="<?php esc_attr_e( 'Date', 'atria-connector' ); ?>">
								<?php echo esc_html( $row['date'] ); ?>
							</td>
							<th scope="row" class="woocommerce-orders-table__cell woocommerce-orders-table__cell-activity" data-title="<?php esc_attr_e( 'Activity', 'atria-connector' ); ?>">
								<?php if ( $row['url'] ) : ?>
									<a href="<?php echo esc_url( $row['url'] ); ?>"><?php echo esc_html( $row['activity'] ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $row['activity'] ); ?>
								<?php endif; ?>
								<?php if ( $row['note'] ) : ?>
									<small class="atria-connector-loyalty__note"><?php echo esc_html( $row['note'] ); ?></small>
								<?php endif; ?>
							</th>
							<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-earned" data-title="<?php esc_attr_e( 'Earned', 'atria-connector' ); ?>">
								<?php if ( $row['points_earned'] > 0 ) : ?>
									<span class="atria-connector-loyalty__plus">+<?php echo esc_html( number_format_i18n( $row['points_earned'] ) ); ?></span>
								<?php else : ?>
									<span aria-hidden="true">-</span>
								<?php endif; ?>
							</td>
							<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-redeemed" data-title="<?php esc_attr_e( 'Redeemed', 'atria-connector' ); ?>">
								<?php if ( $row['points_redeemed'] > 0 ) : ?>
									<span class="atria-connector-loyalty__minus">-<?php echo esc_html( number_format_i18n( $row['points_redeemed'] ) ); ?></span>
								<?php else : ?>
									<span aria-hidden="true">-</span>
								<?php endif; ?>
							</td>
							<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-balance atria-connector-loyalty__row-balance" data-title="<?php esc_attr_e( 'Balance', 'atria-connector' ); ?>">
								<?php echo null === $row['balance'] ? '<span aria-hidden="true">-</span>' : esc_html( number_format_i18n( $row['balance'] ) ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>

		<!-- Paging, as the WooCommerce orders table. -->
		<?php if ( $activity['previous_url'] || $activity['next_url'] ) : ?>
			<div class="woocommerce-pagination woocommerce-pagination--without-numbers woocommerce-Pagination">
				<?php if ( $activity['previous_url'] ) : ?>
					<a class="woocommerce-button woocommerce-button--previous woocommerce-Button woocommerce-Button--previous button<?php echo esc_attr( wc_wp_theme_get_element_class_name( 'button' ) ? ' ' . wc_wp_theme_get_element_class_name( 'button' ) : '' ); ?>" href="<?php echo esc_url( $activity['previous_url'] ); ?>"><?php esc_html_e( 'Previous', 'atria-connector' ); ?></a>
				<?php endif; ?>
				<?php if ( $activity['next_url'] ) : ?>
					<a class="woocommerce-button woocommerce-button--next woocommerce-Button woocommerce-Button--next button<?php echo esc_attr( wc_wp_theme_get_element_class_name( 'button' ) ? ' ' . wc_wp_theme_get_element_class_name( 'button' ) : '' ); ?>" href="<?php echo esc_url( $activity['next_url'] ); ?>"><?php esc_html_e( 'Next', 'atria-connector' ); ?></a>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	</div>

	<!-- How it works: the earn and reward ratio. -->
	<?php if ( $args['has_earn'] || $args['has_reward'] ) : ?>
		<div class="atria-connector-loyalty__explain">
			<div>
				<div class="atria-connector-loyalty__label"><?php esc_html_e( 'How it works', 'atria-connector' ); ?></div>
				<h4 class="atria-connector-loyalty__explain-heading"><?php echo wp_kses( __( 'Earn as you shop, <em>save as you go</em>.', 'atria-connector' ), array( 'em' => array() ) ); ?></h4>
				<p>
					<?php
					if ( $args['has_earn'] ) {
						echo wp_kses_post(
							sprintf(
								/* translators: 1: amount spent, e.g. $1, 2: points earned. */
								_n( 'For every %1$s you spend, you earn %2$s point.', 'For every %1$s you spend, you earn %2$s points.', $program['earn_points'], 'atria-connector' ),
								$atria_connector_money( $program['earn_amount'] ),
								number_format_i18n( $program['earn_points'] )
							)
						);
						echo ' ';
					}
					if ( $args['has_reward'] ) {
						echo wp_kses_post(
							sprintf(
								/* translators: 1: points, 2: reward amount, e.g. $10. */
								__( 'Every %1$s points gives you %2$s off a future order.', 'atria-connector' ),
								number_format_i18n( $program['redeem_points'] ),
								$atria_connector_money( $program['redeem_reward'] )
							)
						);
					}
					?>
				</p>
			</div>

			<!-- e.g. $1 spent = 1 point · 400 = $10 reward. -->
			<div class="atria-connector-loyalty__ratio">
				<?php if ( $args['has_earn'] ) : ?>
					<div class="atria-connector-loyalty__ratio-item">
						<div class="atria-connector-loyalty__ratio-number"><?php echo wp_kses_post( $atria_connector_money( $program['earn_amount'] ) ); ?></div>
						<div class="atria-connector-loyalty__ratio-label"><?php esc_html_e( 'Spent', 'atria-connector' ); ?></div>
					</div>
					<div class="atria-connector-loyalty__ratio-sign" aria-hidden="true">=</div>
					<div class="atria-connector-loyalty__ratio-item">
						<div class="atria-connector-loyalty__ratio-number"><?php echo esc_html( number_format_i18n( $program['earn_points'] ) ); ?></div>
						<div class="atria-connector-loyalty__ratio-label"><?php echo esc_html( _n( 'Point', 'Points', $program['earn_points'], 'atria-connector' ) ); ?></div>
					</div>
				<?php endif; ?>

				<?php if ( $args['has_earn'] && $args['has_reward'] ) : ?>
					<div class="atria-connector-loyalty__ratio-sign" aria-hidden="true">·</div>
				<?php endif; ?>

				<?php if ( $args['has_reward'] ) : ?>
					<div class="atria-connector-loyalty__ratio-item">
						<div class="atria-connector-loyalty__ratio-number"><?php echo esc_html( number_format_i18n( $program['redeem_points'] ) ); ?></div>
						<div class="atria-connector-loyalty__ratio-label">
							<?php
							/* translators: %s: reward amount, e.g. $10. */
							echo wp_kses_post( sprintf( __( '= %s reward', 'atria-connector' ), $atria_connector_money( $program['redeem_reward'] ) ) );
							?>
						</div>
					</div>
				<?php endif; ?>
			</div>
		</div>
	<?php endif; ?>
</div>
