<?php
/**
 * Native WordPress settings and delivery log.
 *
 * @package WebhookHub
 */

namespace WebhookHub;

final class Admin {
	private const PAGE = 'wh-hub';
	private const MESSAGES = array(
		'saved'            => 'Endpoint saved.',
		'replayed'         => 'Delivery requeued.',
		'test'             => 'Test delivery queued.',
		'failed'           => 'The operation could not be completed.',
		'endpoint_missing' => 'Endpoint not found.',
		'endpoint_invalid' => 'Provide a name, an allowed public HTTPS URL, and at least one event.',
		'endpoint_secret'  => 'Signing secrets must contain 32–256 letters, numbers, hyphens, or underscores.',
		'endpoint_write'   => 'Endpoint settings could not be saved.',
	);

	public function __construct( private Endpoints $endpoints, private DeliveryLog $log, private Queue $queue ) {}

	public function menu(): void {
		add_options_page( 'Webhook Integration Hub', 'Webhook Hub', 'manage_options', self::PAGE, array( $this, 'render' ) );
	}

	private function authorize( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) || 'post' !== sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			wp_die( 'Access denied.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	private function redirect( string $result ): void {
		wp_safe_redirect( $this->url( array( 'result' => $result ) ) );
		exit;
	}

	private function url( array $args = array() ): string {
		return add_query_arg( array( 'page' => self::PAGE ) + $args, admin_url( 'options-general.php' ) );
	}

	public function save(): void {
		$this->authorize( 'wh_hub_save' );

		// authorize() verifies the form nonce before reading fields.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$id = sanitize_key( wp_unslash( $_POST['endpoint_id'] ?? '' ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- This comparison only detects an empty field; the URL is separately sanitized.
		$keep_url = '' === ( $_POST['url'] ?? '' );
		$raw_url = is_string( $_POST['url'] ?? null ) ? esc_url_raw( wp_unslash( $_POST['url'] ), array( 'https' ) ) : '';
		$raw_secret = is_string( $_POST['secret'] ?? null ) ? wp_unslash( $_POST['secret'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Endpoints validates the exact secret format before storage.
		$events = array_map( 'sanitize_text_field', wp_unslash( (array) ( $_POST['events'] ?? array() ) ) );
		$result = $this->endpoints->save(
			$id,
			array(
				'name'      => Event::text( sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ) ),
				'url'       => $keep_url ? ( $this->endpoints->all()[ $id ]['url'] ?? '' ) : $raw_url,
				'secret'    => $raw_secret,
				'connector' => sanitize_key( wp_unslash( $_POST['connector'] ?? '' ) ),
				'events'    => array_values( array_intersect( Event::TYPES, $events ) ),
				'enabled'   => isset( $_POST['enabled'] ),
			)
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$this->redirect( is_wp_error( $result ) ? $result->get_error_code() : 'saved' );
	}

	public function test(): void {
		$this->authorize( 'wh_hub_test' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by authorize().
		$id = sanitize_key( wp_unslash( $_POST['endpoint_id'] ?? '' ) );
		$this->redirect( $this->queue->test( $id ) ? 'test' : 'failed' );
	}

	public function replay(): void {
		$this->authorize( 'wh_hub_replay' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by authorize().
		$id = absint( $_POST['delivery_id'] ?? 0 );
		$this->redirect( $this->log->replay( $id ) ? 'replayed' : 'failed' );
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// These query parameters only change the view.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$id     = sanitize_key( wp_unslash( $_GET['endpoint'] ?? '' ) );
		$result = sanitize_key( wp_unslash( $_GET['result'] ?? '' ) );
		$page   = min( 100000, max( 1, absint( $_GET['paged'] ?? 1 ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$endpoints = $this->endpoints->all();
		$rows      = $this->log->recent( ( $page - 1 ) * 25 );
		?>
		<div class="wrap">
			<h1>Webhook Integration Hub</h1>
			<?php if ( isset( self::MESSAGES[ $result ] ) ) : ?>
				<div class="notice <?php echo in_array( $result, array( 'saved', 'replayed', 'test' ), true ) ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html( self::MESSAGES[ $result ] ); ?></p></div>
			<?php endif; ?>
			<h2 id="wh-hub-endpoints">Endpoints</h2>
			<div role="region" aria-labelledby="wh-hub-endpoints" tabindex="0" style="overflow-x:auto">
				<table class="widefat striped" style="min-width:640px">
					<thead><tr><th scope="col">Name</th><th scope="col">Connector</th><th scope="col">Events</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
					<tbody>
					<?php if ( ! $endpoints ) : ?>
						<tr><td colspan="5">No endpoints configured.</td></tr>
					<?php endif; ?>
					<?php foreach ( $endpoints as $endpoint_id => $endpoint ) : ?>
						<tr>
							<td><strong><?php echo esc_html( $endpoint['name'] ); ?></strong><br><code><?php echo esc_html( $endpoint_id ); ?></code></td>
							<td><?php echo esc_html( Endpoints::LABELS[ $endpoint['connector'] ] ); ?></td>
							<td><?php echo esc_html( implode( ', ', $endpoint['events'] ) ); ?></td>
							<td><?php echo $endpoint['enabled'] ? 'Enabled' : 'Disabled'; ?></td>
							<td>
								<a href="<?php echo esc_url( $this->url( array( 'endpoint' => $endpoint_id ) ) . '#wh-hub-endpoint' ); ?>">Edit</a>
								<?php if ( $endpoint['enabled'] ) : ?>
									<?php $this->button( 'test', 'endpoint_id', $endpoint_id, 'Queue test' ); ?>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php $this->form( isset( $endpoints[ $id ] ) ? $id : '', $endpoints[ $id ] ?? array() ); ?>
			<h2 id="wh-hub-deliveries">Delivery log</h2>
			<div role="region" aria-labelledby="wh-hub-deliveries" tabindex="0" style="overflow-x:auto">
				<table class="widefat striped" style="min-width:840px">
					<thead><tr><th scope="col">Delivery</th><th scope="col">Endpoint</th><th scope="col">Status</th><th scope="col">HTTP</th><th scope="col">Latency</th><th scope="col">Attempts</th><th scope="col">Payload</th><th scope="col">Action</th></tr></thead>
					<tbody>
					<?php if ( ! $rows ) : ?>
						<tr><td colspan="8">No deliveries on this page.</td></tr>
					<?php endif; ?>
					<?php foreach ( array_slice( $rows, 0, 25 ) as $row ) : ?>
						<tr>
							<td>#<?php echo esc_html( $row['id'] ); ?><br><?php echo esc_html( wp_date( 'Y-m-d H:i:s T', (int) $row['updated_at'] ) ); ?></td>
							<td><?php echo esc_html( $endpoints[ $row['endpoint_id'] ]['name'] ?? $row['endpoint_id'] ); ?></td>
							<td><?php echo esc_html( ucfirst( $row['status'] ) ); ?><br><?php echo esc_html( $row['detail'] ); ?></td>
							<td><?php echo esc_html( (int) $row['http_code'] ? $row['http_code'] : '—' ); ?></td>
							<td><?php echo esc_html( (int) $row['attempts'] ? $row['latency_ms'] . ' ms' : '—' ); ?></td>
							<td><?php echo esc_html( $row['attempts'] ); ?></td>
							<td><details><summary>View payload</summary><p><code style="white-space:pre-wrap;overflow-wrap:anywhere"><?php echo esc_html( $row['payload'] ); ?></code></p></details></td>
							<td><?php if ( 'failed' === $row['status'] ) : ?>
								<?php $this->button( 'replay', 'delivery_id', $row['id'], 'Replay' ); ?>
							<?php endif; ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<p>
				<?php if ( $page > 1 ) : ?>
					<a class="button" href="<?php echo esc_url( $this->url( array( 'paged' => $page - 1 ) ) ); ?>">Previous</a>
				<?php endif; ?>
				<?php if ( count( $rows ) > 25 ) : ?>
					<a class="button" href="<?php echo esc_url( $this->url( array( 'paged' => $page + 1 ) ) ); ?>">Next</a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	private function form( string $id, array $endpoint ): void {
		?>
		<h2 id="wh-hub-endpoint"><?php echo '' === $id ? 'Add endpoint' : 'Edit endpoint'; ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'wh_hub_save' ); ?>
			<input type="hidden" name="action" value="wh_hub_save">
			<input type="hidden" name="endpoint_id" value="<?php echo esc_attr( $id ); ?>">
			<table class="form-table" role="presentation">
				<tr><th scope="row"><label for="wh-hub-name">Name</label></th><td><input class="regular-text" type="text" id="wh-hub-name" name="name" required maxlength="250" value="<?php echo esc_attr( $endpoint['name'] ?? '' ); ?>"></td></tr>
				<tr><th scope="row"><label for="wh-hub-url">Webhook URL</label></th><td>
					<input class="regular-text" type="url" id="wh-hub-url" name="url" autocomplete="off" <?php echo '' === $id ? 'required' : ''; ?>>
					<?php
					if ( '' !== $id ) :
						?>
						<p class="description">Leave blank to keep the saved URL.</p><?php endif; ?>
				</td></tr>
				<tr><th scope="row"><label for="wh-hub-connector">Connector</label></th><td>
					<select name="connector" id="wh-hub-connector">
						<?php foreach ( Endpoints::LABELS as $type => $label ) : ?>
							<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $endpoint['connector'] ?? 'generic', $type ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</td></tr>
				<tr><th scope="row"><label for="wh-hub-secret">Signing secret</label></th><td>
					<input class="regular-text" type="password" id="wh-hub-secret" name="secret" minlength="32" maxlength="256" pattern="[A-Za-z0-9_\-]{32,256}" autocomplete="new-password">
					<p class="description"><?php echo '' === $id ? 'Enter a shared secret of 32–256 letters, numbers, hyphens, or underscores. Leave blank to generate one.' : 'Leave blank to keep the current secret.'; ?></p>
				</td></tr>
				<tr><th scope="row">Events</th><td><fieldset>
					<legend class="screen-reader-text">Events</legend>
					<?php foreach ( Event::TYPES as $event ) : ?>
						<label><input type="checkbox" name="events[]" value="<?php echo esc_attr( $event ); ?>" <?php checked( in_array( $event, $endpoint['events'] ?? array(), true ) ); ?>> <?php echo esc_html( $event ); ?></label><br>
					<?php endforeach; ?>
				</fieldset></td></tr>
				<tr><th scope="row">Delivery</th><td><label><input type="checkbox" name="enabled" value="1" <?php checked( $endpoint['enabled'] ?? true ); ?>> Enabled</label></td></tr>
			</table>
			<?php submit_button( '' === $id ? 'Add endpoint' : 'Save endpoint' ); ?>
			<?php
			if ( '' !== $id ) :
				?>
				<p><a href="<?php echo esc_url( $this->url() . '#wh-hub-endpoint' ); ?>">Add another endpoint</a></p><?php endif; ?>
		</form>
		<?php
	}

	private function button( string $action, string $name, string $value, string $label ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'wh_hub_' . $action ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( 'wh_hub_' . $action ); ?>">
			<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
			<button class="button button-small" type="submit"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}
}
