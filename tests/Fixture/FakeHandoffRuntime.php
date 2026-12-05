<?php
declare( strict_types=1 );

namespace TimberlandAIPageBuilder\Tests\Fixture;

use TimberlandAIPageBuilder\HandoffRuntime;
use TimberlandAIPageBuilder\ManifestStore;
use TimberlandAIPageBuilder\SchemaOracle;
use TimberlandAIPageBuilder\HandoffCatalogue;
use TimberlandAIPageBuilder\ProjectCatalogueBuilder;
use TimberlandAIPageBuilder\TrustedRecordStore;

/**
 * An in-memory WordPress for the handoff workflow: user options, post content, nonces, capability, trusted-record store and a
 * capture of the "current" registry snapshot. The workflow, gate, catalogue builder and verifier that run against it are the REAL ones.
 */
final class FakeHandoffRuntime extends HandoffRuntime {
	public array $state     = array();
	public array $abandoned = array();
	/** @var array<int,string> */
	public array $posts      = array( 42 => '<!-- wp:acf/card {"name":"acf/card","data":{"card_title":"Old"},"mode":"preview"} /-->', 43 => 'Other page' );
	public int $user         = 7;
	public int $blog         = 1;
	public int $clock        = 1000;
	public bool $editable    = true;
	public bool $isolated    = true;
	public string $key       = 'synthetic-trusted-key-synthetic-trusted-key';
	public ?string $recordFile = null;
	/** @var array{snapshot:array,roots:array} the registries "right now" */
	public array $capture;

	public function __construct( array $snapshot, array $roots ) {
		$this->capture = array( 'snapshot' => $snapshot, 'roots' => $roots );
	}

	public function user_id(): int { return $this->user; }
	public function blog_id(): int { return $this->blog; }
	public function now(): int { return $this->clock; }
	public function can_edit( int $postId ): bool { return $this->editable; }
	public function post_type( int $postId ): string { return $postId > 0 ? 'page' : ''; }
	public function post_content_sha256( int $postId ): ?string { return $postId > 0 ? hash( 'sha256', $this->posts[ $postId ] ?? '' ) : null; }

	public function effective( int $postId ): ?array {
		if ( ! $this->isolated ) {
			return null;
		}
		try {
			return HandoffCatalogue::effective( $postId, fn( int $p ): array => $this->capture );
		} catch ( \Throwable ) {
			return null;
		}
	}

	public function record_lookup(): callable {
		return $this->recordFile ? TrustedRecordStore::file_lookup( $this->recordFile ) : static fn( string $id ): ?array => null;
	}

	public function mac_key(): string { return $this->key; }
	public function pending_state( int $userId ): array { return $this->state[ $userId ] ?? array(); }
	public function save_pending_state( int $userId, array $state ): void { $this->state[ $userId ] = $state; }
	public function abandoned_log( int $userId ): array { return $this->abandoned[ $userId ] ?? array(); }
	public function save_abandoned_log( int $userId, array $log ): void { $this->abandoned[ $userId ] = $log; }
	public function nonce_create( string $action ): string { return 'nonce:' . $this->user . ':' . $action; }
	public function nonce_valid( string $nonce, string $action ): bool { return $nonce === 'nonce:' . $this->user . ':' . $action; }
	public function manifest_store(): ManifestStore { return new FakeManifestStore(); }
	public function schema_oracle(): SchemaOracle { return new SchemaOracle( dirname( __DIR__ ) . '/Fixture/manifests' ); }
}
