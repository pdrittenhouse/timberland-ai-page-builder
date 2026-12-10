<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

use Timberland\Framework\FigmaClient;
use Timberland\Framework\FigmaUrl;

/** One bounded fetched resource shared by versioned consumer projections; never sent to a model wholesale. */
final class FigmaReading
{
    private static function key(FigmaUrl $ref): string
    {
        return 'taipb_figma_payload_v1_' . hash('sha256', $ref->file_key().'|'.$ref->node_id());
    }
    public static function read(FigmaUrl $ref, FigmaClient $client, bool $refresh=false): array|\WP_Error
    {
        $key=self::key($ref);
        if(!$refresh) {
            $cached=get_transient($key);
            if(is_array($cached))return $cached+['cached'=>true];
        }
        $payload=$client->fetch_node($ref);
        if(is_wp_error($payload))return $payload;
        $json=Verification\ProjectMeasurement::encode($payload);
        if(strlen($json)>8388608)return new \WP_Error('taipb_figma_payload_bound','Select a smaller Figma node; fetched resource exceeds 8 MiB.');
        $record=['file'=>$ref->file_key(),'node'=>$ref->node_id(),'payload'=>$payload,'sha256'=>hash('sha256',$json),'fetched_at'=>time()];
        if(!set_transient($key,$record,3600))return new \WP_Error('taipb_figma_cache_unavailable','Fetched design could not be retained in the shared reading cache. Resolve cache storage before retrying; generation was not started.');
        return $record+['cached'=>false];
    }
    public static function forget(FigmaUrl $ref): void { delete_transient(self::key($ref)); }
}
