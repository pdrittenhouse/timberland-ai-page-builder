<?php
declare( strict_types=1 );

/**
 * The few members of WP_REST_Request / WP_REST_Response the handoff handlers read. Global, like the real classes; the bootstrap
 * asserts WordPress is absent, so these cannot shadow real ones. Deliberately small: no routing, no schema validation.
 */
if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		/** @param array<string,mixed> $params */
		public function __construct( private array $params = array() ) {}

		public function get_param( string $key ) {
			return $this->params[ $key ] ?? null;
		}

		public function get_json_params(): array {
			return $this->params;
		}
	}
}
if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		public function __construct( public mixed $data = null, public int $status = 200, public array $headers = array() ) {}

		public function get_data(): mixed {
			return $this->data;
		}

		public function get_status(): int {
			return $this->status;
		}
	}
}
