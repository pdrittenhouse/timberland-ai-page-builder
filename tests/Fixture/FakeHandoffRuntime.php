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

	/** @var list<string> every lock/commit/rollback the guarded save asked for, in order */
	public array $lockLog      = array();
	public bool $lockHeld      = false;
	public bool $lockUnavailable = false;
	/** @var ?\Closure(int):void a concurrent writer acting just BEFORE the row is locked */
	public ?\Closure $beforeLock = null;

	/** The fake's "row lock": while held, a concurrent writer must wait (here: fail), exactly like a second InnoDB connection. */
	public function concurrentHumanWrite( int $postId, string $content ): void {
		if ( $this->lockHeld ) {
			throw new LockWaitTimeout( 'Lock wait timeout exceeded; try restarting transaction' );
		}
		$this->posts[ $postId ] = $content;
	}

	public function lock_post_for_write( int $postId, bool $outerTransaction ): array {
		if ( null !== $this->beforeLock ) {
			( $this->beforeLock )( $postId );
		}
		if ( $this->lockUnavailable ) {
			throw new \RuntimeException( 'The posts table is not InnoDB.' );
		}
		$this->lockHeld  = true;
		$this->lockLog[] = 'lock:' . $postId;
		if ( ! $outerTransaction ) {
			$this->txBaseline[ $postId ] = $this->posts[ $postId ] ?? '';
		}
		return array( 'content' => $this->posts[ $postId ] ?? '', 'owns_transaction' => ! $outerTransaction );
	}

	public function stored_post_content( int $postId ): ?string { return $this->posts[ $postId ] ?? null; }

	/** Fault injection for the transaction lifecycle (each is consumed by the next COMMIT/ROLLBACK). */
	public bool $commitReturnsFalse   = false; // wpdb->query('COMMIT') === false: the database refused; the (real) server state is still rolled back by the explicit ROLLBACK
	public bool $rollbackReturnsFalse = false; // ... and the ROLLBACK fails too, so the database may keep the write
	public bool $commitThrows         = false; // the adapter itself throws while ending the transaction
	public bool $commitSilentlyLost   = false; // COMMIT "succeeds" on a reconnected session: the write is gone although nothing reported an error
	public bool $commitAppliesButFalse = false; // COMMIT reached the server and applied, but the client saw false (an ambiguous connection loss)
	public int $reconciled            = 0;
	/** @var array<int,string> content each owned transaction began with (what ROLLBACK restores) */
	private array $txBaseline = array();

	public function release_write_lock( bool $commit, bool $ownsTransaction ): string {
		$this->lockHeld = false;
		if ( ! $ownsTransaction ) {
			$this->lockLog[] = 'joined';
			return self::TX_JOINED;
		}
		if ( $commit && $this->commitThrows ) {
			$this->commitThrows = false;
			$this->lockLog[]    = 'commit-threw';
			throw new \RuntimeException( 'adapter failure while ending the transaction' );
		}
		$restore = function (): void {
			foreach ( $this->txBaseline as $id => $content ) {
				$this->posts[ $id ] = $content;
			}
		};
		if ( $commit ) {
			if ( $this->commitAppliesButFalse ) {
				$this->commitAppliesButFalse = false;
				$this->txBaseline = array();
				$this->lockLog[] = 'commit-applied-but-false';
				if ( $this->rollbackReturnsFalse ) { $this->rollbackReturnsFalse = false; return self::TX_ROLLBACK_FAILED; }
				return self::TX_COMMIT_FAILED;
			}
			if ( $this->commitReturnsFalse ) {
				$this->commitReturnsFalse = false;
				if ( $this->rollbackReturnsFalse ) {
					$this->rollbackReturnsFalse = false;
					$this->lockLog[] = 'commit-failed,rollback-failed';
					return self::TX_ROLLBACK_FAILED;
				}
				$restore();
				$this->txBaseline = array();
				$this->lockLog[] = 'commit-failed,rollback';
				return self::TX_COMMIT_FAILED;
			}
			if ( $this->commitSilentlyLost ) {
				$this->commitSilentlyLost = false;
				$restore();
				$this->txBaseline = array();
				$this->lockLog[] = 'commit-lost';
				return self::TX_COMMITTED;
			}
			$this->txBaseline = array();
			$this->lockLog[]  = 'commit';
			return self::TX_COMMITTED;
		}
		if ( $this->rollbackReturnsFalse ) {
			$this->rollbackReturnsFalse = false;
			$this->lockLog[] = 'rollback-failed';
			return self::TX_ROLLBACK_FAILED;
		}
		$restore();
		$this->txBaseline = array();
		$this->lockLog[]  = 'rollback';
		return self::TX_ROLLED_BACK;
	}

	public function reconcile_caches( int $postId ): void {
		++$this->reconciled;
		$this->lockLog[] = 'reconcile';
	}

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
	/** @var array<int,true> users that do not exist (user_exists() is true for every other id) */
	public array $missingUsers = array();
	/** Called inside the ledger lock BEFORE the ledger is re-read: lets a test run another editor's operation in between. */
	public ?\Closure $beforeLedgerRead = null;
	public bool $ledgerLockUnavailable = false;
	/** Number of ledger locks that pass before $beforeLedgerRead fires (the hook then belongs to the Nth locked change). */
	public int $ledgerHookSkip = 0;
	public int $ledgerLocks = 0;
	public function user_exists( int $userId ): bool { return ! isset( $this->missingUsers[ $userId ] ); }
	public function forget_meta_cache( int $postId ): void {}
	public function with_ledger_lock( int $postId, callable $fn ): bool {
		if ( $this->ledgerLockUnavailable ) {
			return false;
		}
		++$this->ledgerLocks;
		if ( null !== $this->beforeLedgerRead && $this->ledgerHookSkip > 0 ) {
			--$this->ledgerHookSkip;
		} elseif ( null !== $this->beforeLedgerRead ) {
			$hook = $this->beforeLedgerRead;
			$this->beforeLedgerRead = null;
			$hook();
		}
		$fn();
		return true;
	}
	public bool $stateUnreadable = false;
	public function pending_state( int $userId ): array {
		if ( $this->stateUnreadable ) {
			throw new \RuntimeException( 'state unreadable' );
		}
		return $this->state[ $userId ] ?? array();
	}
	/** Raw stored values for the strict reader (a scalar/malformed option); when absent the structured $state is used. */
	public array $rawOption = array();
	public function pending_state_strict( int $userId ): ?array {
		if ( $this->stateUnreadable ) {
			throw new \RuntimeException( 'state unreadable' );
		}
		if ( array_key_exists( $userId, $this->rawOption ) ) {
			$raw = $this->rawOption[ $userId ];
			if ( false === $raw ) {
				return null;
			}
			if ( ! is_array( $raw ) ) {
				throw new \UnexpectedValueException( 'present but not an array' );
			}
			return $raw;
		}
		return array_key_exists( $userId, $this->state ) ? $this->state[ $userId ] : null;
	}
	public function save_pending_state( int $userId, array $state ): void { $this->state[ $userId ] = $state; }
	public function abandoned_log( int $userId ): array { return $this->abandoned[ $userId ] ?? array(); }
	public function save_abandoned_log( int $userId, array $log ): void { $this->abandoned[ $userId ] = $log; }
	public function nonce_create( string $action ): string { return 'nonce:' . $this->user . ':' . $action; }
	public function nonce_valid( string $nonce, string $action ): bool { return $nonce === 'nonce:' . $this->user . ':' . $action; }
	public function manifest_store(): ManifestStore { return new FakeManifestStore(); }
	public function schema_oracle(): SchemaOracle { return new SchemaOracle( dirname( __DIR__ ) . '/Fixture/manifests' ); }
}

/** A concurrent writer that could not take the row lock. */
final class LockWaitTimeout extends \RuntimeException {}
