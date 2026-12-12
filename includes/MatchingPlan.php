<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Advisory, catalogue-bound region decisions. Does not assemble content, edit files, or authorize writes. */
final class MatchingPlan
{
    public static function entries(array $catalogue): array
    {
        CatalogueIntegrity::verify($catalogue);$out=[];
        foreach($catalogue['developer']['patterns'] as $entry) {
            if(isset($out[$entry['id']]))throw new \RuntimeException('Duplicate catalogue identity.');
            $out[$entry['id']]=$entry+['surface'=>'developer','title'=>$entry['name'],'description'=>$entry['guidance']['text']??'', 'keywords'=>[]];
        }
        foreach($catalogue['editor']['blocks'] as $entry) { if(isset($out[$entry['id']]))throw new \RuntimeException('Duplicate catalogue identity.');$out[$entry['id']]=$entry+['surface'=>'editor']; }
        foreach(['registered_patterns','synced_patterns','user_patterns'] as $kind) {
            foreach($catalogue['editor'][$kind]??[] as $entry) { if(isset($out[$entry['id']]))throw new \RuntimeException('Duplicate catalogue identity.');$out[$entry['id']]=$entry+['surface'=>'editor','name'=>$entry['id'],'keywords'=>(array)($entry['categories']??[])]; }
        }
        return $out;
    }

    public static function eligible(array $entry,array $catalogue): bool
    {
        if(($entry['allowed_in_context']??true)===false||($entry['inserter']??true)===false)return false;
        foreach($entry['blocks_used']??[]as $block)if(!isset($catalogue['editor']['blocks'][$block])||($catalogue['editor']['blocks'][$block]['allowed_in_context']??false)!==true)return false;
        return true;
    }
    /** Scores do not establish equivalence or absence; zero hits always means review. */
    public static function candidates(array $catalogue, string $query, string $surface='editor', int $offset=0, int $limit=12): array
    {
        if(!in_array($surface,['developer','editor'],true) || strlen($query)>4000 || $limit<1 || $limit>24 || $offset<0) { throw new \RuntimeException('Invalid bounded catalogue query.'); }
        $eligible=array_filter(self::entries($catalogue),static fn($e)=>$e['surface']===$surface && self::eligible($e,$catalogue));
        $ranked=trim($query)==='' ? array_map(static fn($id)=>['id'=>$id,'score'=>0],array_keys($eligible)) : BlockRelevance::rank_candidates(array_values($eligible),$query);
        $rows=[];
        foreach(array_slice($ranked,$offset,$limit) as $rank) {
            $entry=$eligible[$rank['id']];
            $rows[]=$rank+['title'=>$entry['title'],'surface'=>$surface,'source'=>$entry['source']??null,'generation_supported'=>$entry['generation_supported']??null];
        }
        return ['matches'=>$rows,'total'=>count($ranked),'offset'=>$offset,'next_offset'=>$offset+count($rows)<count($ranked)?$offset+count($rows):null,
            'status'=>'needs-review','absence_established'=>false,'note'=>'Scores are lexical retrieval hints. Browse the catalogue, guidance, composition and source before declaring a gap.'];
    }

    public static function create(array $catalogue, string $documentHash, array $request, array $allowedTiers=['child']): array
    {
        if(($catalogue['version']??'')!=='1.0.0' || !preg_match('/^[a-f0-9]{64}$/D',$documentHash)
            || ($request['catalogue_sha256']??'')!==$documentHash) { throw new \RuntimeException('Stale or unbound catalogue document.'); }
        if(array_diff(array_keys($request),['catalogue_sha256','scope','regions'])) { throw new \RuntimeException('The plan record cannot supply authority or extra control fields.'); }
        if(!in_array($request['scope']??'',['site','page','section','component','targeted-edit'],true)
            || !is_array($request['regions']??null) || !array_is_list($request['regions']) || count($request['regions'])<1 || count($request['regions'])>50) { throw new \RuntimeException('Invalid matching scope or regions.'); }
        $entries=self::entries($catalogue);$seen=[];$regions=[];$development=false;
        foreach($request['regions'] as $region) {
            if(!is_array($region)||array_diff(array_keys($region),['id','surface','intent','strategy','rationale','considered','selected','assets','interactions','acceptance_checks','development_tier','gap','block_tree','configuration','design_region_ref'])) { throw new \RuntimeException('Unknown region or self-supplied verification/control fields.'); }
            $id=$region['id']??null;$surface=$region['surface']??'editor';$strategy=$region['strategy']??'';
            if(!is_string($id)||!preg_match('/^[a-zA-Z0-9._:-]{1,100}$/D',$id)||isset($seen[$id])||!in_array($surface,['editor','developer'],true)
                ||!in_array($strategy,['use-unchanged','configure','extend','compose','create-new'],true)) { throw new \RuntimeException('Invalid or duplicate region identity, surface or decision.'); }
            $seen[$id]=true;
            foreach(['intent','rationale'] as $key) { if(!is_string($region[$key]??null)||trim($region[$key])==='') { throw new \RuntimeException('Region intent and decision rationale are required.'); } }
            foreach(['considered','selected','assets','interactions','acceptance_checks'] as $key) {
                if(!is_array($region[$key]??null)||!array_is_list($region[$key])||count($region[$key])>100) { throw new \RuntimeException('Region evidence and requirements must be bounded lists.'); }
            }
            if(!$region['considered'] || !$region['acceptance_checks']) { throw new \RuntimeException('Candidate review and acceptance checks cannot be empty.'); }
            $considered=[];
            foreach($region['considered'] as $review) {
                if(!is_array($review)||array_diff(array_keys($review),['id','reason'])||!is_string($review['id']??null)||!isset($entries[$review['id']])||!is_string($review['reason']??null)||trim($review['reason'])==='') { throw new \RuntimeException('Each reviewed candidate needs a valid identity and reason.'); }
                $considered[]=$review['id'];
            }
            foreach($region['selected'] as $selected) {
                if(!is_string($selected)||!isset($entries[$selected])||!in_array($selected,$considered,true)) { throw new \RuntimeException('Selected candidates must have been reviewed.'); }
                $entry=$entries[$selected];
                foreach($entry['blocks_used']??[] as $used) { if(!isset($catalogue['editor']['blocks'][$used])||!$catalogue['editor']['blocks'][$used]['allowed_in_context'])throw new \RuntimeException('Pattern contains unavailable blocks.'); }
                if($surface==='editor'&&$entry['surface']==='developer'&&in_array($strategy,['use-unchanged','configure'],true)) { throw new \RuntimeException('A Twig primitive cannot be placed directly in the editor.'); }
                if(!self::eligible($entry,$catalogue)) { throw new \RuntimeException('A selected block is unavailable in this editor context.'); }
            }
            if($strategy!=='create-new'&&!$region['selected']) { throw new \RuntimeException('This decision needs existing selected components.'); }
            if($strategy==='compose'&&count(array_unique($region['selected']))<2) { throw new \RuntimeException('Composition needs at least two selected components.'); }
            $needsCode=in_array($strategy,['extend','create-new'],true)||($strategy==='compose'&&count(array_filter($region['selected'],static fn($v)=>str_starts_with($v,'twig:')))>0);
            if($needsCode) {
                if(!in_array($region['development_tier']??'', $allowedTiers,true) || !is_string($region['gap']??null)||trim($region['gap'])==='') { throw new \RuntimeException('Development needs an allowed tier and precise reviewed gap.'); }
                $development=true;
            }
            foreach($region['acceptance_checks'] as $check) {
                if(!is_array($check)||array_diff(array_keys($check),['kind','description'])||!in_array($check['kind']??'',['render','functional','accessibility','performance','visual','contract'],true)||!is_string($check['description']??null)||trim($check['description'])==='') { throw new \RuntimeException('Acceptance checks need a recognised kind and concrete description.'); }
            }
            $kinds=array_column($region['acceptance_checks'],'kind');
            $required=['render','visual','accessibility','performance'];if($region['interactions'])$required[]='functional';if($needsCode)$required[]='contract';
            if(array_diff($required,$kinds))throw new \RuntimeException('Required render, visual, accessibility, performance, interaction or development checks are missing.');
            if($strategy==='compose'&&$surface==='editor'&&!$needsCode&&!isset($region['block_tree']))throw new \RuntimeException('Editor block composition needs an explicit placement tree.');
            foreach(['assets','interactions'] as $key)foreach($region[$key] as $requirement) { if(!is_string($requirement)||trim($requirement)==='') { throw new \RuntimeException('Asset and interaction needs must be explicit strings.'); } }
            if(isset($region['block_tree'])) {
                $count=0;$selectedBlocks=$region['selected'];
                $visit=static function(array $nodes,array $stack=[])use(&$visit,&$count,$catalogue,$selectedBlocks):void{
                    if(count($stack)>24||!array_is_list($nodes))throw new \RuntimeException('Invalid placement tree.');
                    foreach($nodes as $node){if(++$count>400||!is_array($node))throw new \RuntimeException('Matching composition exceeds bounds.');$name=$node['block']??'';if(!isset($catalogue['editor']['blocks'][$name]))throw new \RuntimeException('Unknown block in matching composition.');
                        if(!in_array('block:'.$name,$selectedBlocks,true)||!$catalogue['editor']['blocks'][$name]['allowed_in_context'])throw new \RuntimeException('Composition contains an unreviewed or disabled block.');
                        if(BlockPlacement::violations($name,$stack?end($stack):'',$stack,$catalogue['editor']['blocks']))throw new \RuntimeException('Matching composition violates registered nesting rules.');
                        $visit($node['children']??[],[...$stack,$name]);}
                };
                $visit($region['block_tree']);
            }
            $prerequisites=[];foreach($region['selected'] as $selected)if($entries[$selected]['surface']==='editor'&&!($entries[$selected]['generation_supported']??false))$prerequisites[]=$selected;
            $regions[]=array_merge($region,['requires_development'=>$needsCode,'verification'=>'not-run','field_validation'=>'not-run','nesting_validation'=>isset($region['block_tree'])?'passed-structure-only':'not-run','assembly_prerequisites'=>$prerequisites]);
        }
        return ['version'=>'1.0.0','catalogue_sha256'=>$documentHash,'catalogue_fingerprint'=>$catalogue['fingerprint'],'project'=>$catalogue['project'],
            'scope'=>$request['scope'],'regions'=>$regions,'requires_development'=>$development,'status'=>'advisory-matching-plan',
            'authorization'=>'none','implementation_required_before_assembly'=>$development,'allowed_development_tiers'=>$allowedTiers,
            'next_steps'=>['Review all decisions and unknowns.','Implement approved gaps through the owning-tier generators and checks.','Build, regenerate the runtime manifest, recapture and rebuild/check this catalogue before assembly.','Run actual rendering, accessibility, functional and content-specific performance checks; this plan is not evidence that they passed.']];
    }
}
