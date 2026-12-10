<?php
declare( strict_types=1 );

namespace TimberlandAIPageBuilder\Tests\Fixture;

use TimberlandAIPageBuilder\CatalogueIntegrity;
use TimberlandAIPageBuilder\ProjectCatalogueBuilder;

/**
 * A synthetic project on disk: a copy of the real-catalogue fixture roots plus helpers that "develop" a new component the way a
 * developer would (write a template under the owning tier, recapture the registry snapshot). Everything lives under one temp dir
 * this object created and removes; nothing outside it is touched.
 */
final class HandoffWorld {
	public string $dir;
	public array $roots;

	private function __construct() {}

	public static function create(): self {
		$w        = new self();
		$w->dir   = sys_get_temp_dir() . '/taipb-world-' . bin2hex( random_bytes( 5 ) );
		mkdir( $w->dir, 0700 );
		$fixture  = dirname( __DIR__ ) . '/fixtures/catalogue';
		foreach ( array( 'wordpress', 'framework' ) as $root ) {
			self::copy( $fixture . '/' . $root, $w->dir . '/' . $root );
		}
		$w->roots = array( 'wordpress' => $w->dir . '/wordpress', 'framework' => $w->dir . '/framework' );
		return $w;
	}

	private static function copy( string $from, string $to ): void {
		mkdir( $to, 0700, true );
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $from, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST ) as $item ) {
			$target = $to . '/' . substr( $item->getPathname(), strlen( $from ) + 1 );
			if ( $item->isDir() ) {
				is_dir( $target ) || mkdir( $target, 0700, true );
			} else {
				copy( $item->getPathname(), $target );
			}
		}
	}

	public function remove(): void {
		if ( ! str_starts_with( $this->dir, sys_get_temp_dir() . '/taipb-world-' ) || ! is_dir( $this->dir ) ) {
			return;
		}
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST ) as $item ) {
			$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $this->dir );
	}

	public function snapshot(): array {
		return json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/catalogue/snapshot.json' ), true );
	}

	/** Write a framework-tier template and return the snapshot that now lists it (what a recapture would produce). */
	public function develop( array $snapshot, string $name ): array {
		$relative = 'src/design-system/patterns/01-atoms/' . $name . '/_' . $name . '.tpl.twig';
		$file     = $this->roots['framework'] . '/' . $relative;
		mkdir( dirname( $file ), 0700, true );
		file_put_contents( $file, '{# * - title [string] - Title. #}<div class="' . $name . '"></div>' );
		$ref = array( 'root' => 'framework', 'path' => $relative, 'component_path' => $relative, 'owner' => array( 'tier' => 'framework', 'id' => 'framework' ), 'sha256' => hash_file( 'sha256', $file ) );
		$snapshot['developer']['patterns'][] = array( 'id' => 'twig:@atoms/' . $name . '/_' . $name . '.tpl.twig', 'virtual' => '@atoms/' . $name . '/_' . $name . '.tpl.twig', 'source' => $ref, 'candidates' => array( $ref ) );
		return $snapshot;
	}

	public function catalogue( array $snapshot ): array {
		return ProjectCatalogueBuilder::build( $snapshot, $this->roots );
	}

    public function write( string $relative, string $content ): string {
        $path = $this->dir . '/' . $relative;
        is_dir( dirname( $path ) ) || mkdir( dirname( $path ), 0700, true );
        file_put_contents( $path, $content );
        return $path;
    }

    public function writeJson( string $relative, array $value ): string {
        return $this->write( $relative, json_encode( $value, JSON_UNESCAPED_SLASHES ) );
    }

    public function rewrite( string $path, callable $change ): void {
        $value = json_decode( (string) file_get_contents( $path ), true );
        file_put_contents( $path, json_encode( $change( $value ), JSON_UNESCAPED_SLASHES ) );
    }

    /**
     * What a trusted build + check run leaves on disk for the producer: a build tree with real files, a build result that hashes them,
     * a log, one check result per required kind each with real evidence files, and the fresh catalogue/snapshot/roots files.
     * Returns the producer's file-path inputs. Tests then corrupt individual files to prove each failure mode.
     *
     * @param array<int,string> $candidates developer/editor artifact ids the build produced
     */
    public function artifacts( array $analysis, array $tree, array $catalogue, array $snapshot, array $candidates, string $recordId = 'build-1', array $kinds = array( 'render', 'accessibility', 'visual', 'performance' ) ): array {
        $entries = \TimberlandAIPageBuilder\MatchingPlan::entries( $catalogue );
        sort( $candidates, SORT_STRING );
        $this->write( 'art/dist/app.css', 'body{color:#123}' );
        $this->write( 'art/dist/app.js', 'console.log(1)' );
        $log = $this->write( 'art/build.log', "build ok\n" );
        $buildSha = hash( 'sha256', 'build-of-' . $analysis['analysis_sha256'] . $catalogue['fingerprint'] );
        $build = $this->writeJson( 'art/build-result.json', array( 'version' => '1.0.0', 'authorization' => 'none', 'kind' => 'production-build-result', 'exit_code' => 0, 'build_sha256' => $buildSha,
            'outputs' => array( array( 'file' => 'dist/app.css', 'sha256' => hash( 'sha256', 'body{color:#123}' ) ), array( 'file' => 'dist/app.js', 'sha256' => hash( 'sha256', 'console.log(1)' ) ) ),
            'log_sha256' => hash( 'sha256', "build ok\n" ), 'subject' => array( 'analysis_sha256' => $analysis['analysis_sha256'], 'fresh_catalogue_fingerprint' => $catalogue['fingerprint'] ),
            'candidates' => array_map( static fn( $id ) => array( 'id' => $id, 'source_sha256' => $entries[ $id ]['source']['sha256'] ), $candidates ) ) );
        $checks = array();
        foreach ( $kinds as $kind ) {
            $this->write( 'evidence/' . $kind . '.txt', 'evidence for ' . $kind );
            $checks[] = $this->writeJson( 'art/check-' . $kind . '.json', array( 'version' => 'taipb-check-result/1', 'kind' => $kind, 'status' => 'passed',
                'subject' => array( 'build_sha256' => $buildSha, 'tree_sha256' => \TimberlandAIPageBuilder\HandoffWorkflow::tree_sha256( $tree ), 'scope_sha256' => $analysis['content_fingerprint'],
                    'analysis_sha256' => $analysis['analysis_sha256'], 'catalogue_fingerprint' => $catalogue['fingerprint'], 'target_post_id' => (int) $analysis['bindings']['target']['post_id'], 'candidates' => $candidates ),
                'evidence' => array( array( 'file' => $kind . '.txt', 'sha256' => hash( 'sha256', 'evidence for ' . $kind ) ) ) ) );
        }
        $key = $this->write( 'key/trusted.key', 'synthetic-trusted-key-synthetic-trusted-key' );
        chmod( $key, 0600 );
        return array( 'analysis' => $this->writeJson( 'art/analysis.json', $analysis ), 'tree' => $this->writeJson( 'art/tree.json', $tree ), 'build_result' => $build, 'artifact_root' => $this->dir . '/art',
            'build_log' => $log, 'checks' => $checks, 'evidence_root' => $this->dir . '/evidence', 'catalogue' => $this->writeJson( 'art/catalogue.json', $catalogue ),
            'snapshot' => $this->writeJson( 'art/snapshot.json', $snapshot ), 'roots' => $this->writeJson( 'art/roots.json', $this->roots ), 'record_id' => $recordId, 'key_file' => $key );
    }
}
