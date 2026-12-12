<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

/** Captures the actual project/registry snapshot and produces the sealed, VERIFIED effective catalogue from it. */
final class HandoffCatalogue
{
    /**
     * @param callable(int):array{snapshot:array,roots:array} $capture
     * @return array{catalogue:array,snapshot:array,roots:array}
     */
    public static function effective(int $postId, callable $capture): array
    {
        $captured = $capture($postId);
        $snapshot = $captured['snapshot'];
        $roots = $captured['roots'];
        $catalogue = ProjectCatalogueBuilder::build($snapshot, $roots);
        // The same verifier that refuses forged or resealed catalogues: roots + the actual snapshot, both directions.
        CatalogueIntegrity::verify($catalogue, $roots, $snapshot);
        return ['catalogue' => $catalogue, 'snapshot' => $snapshot, 'roots' => $roots];
    }

    /**
     * A catalogue, snapshot and root map supplied from OUTSIDE the server (a harness or the trusted producer): re-verified in both
     * directions, so a forged or resealed catalogue is refused for the same reasons plan.php/design.php refuse it.
     */
    public static function verify_supplied(array $catalogue, array $snapshot, array $roots): void
    {
        CatalogueIntegrity::verify($catalogue, $roots, $snapshot);
    }
}
