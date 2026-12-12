<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Composite native adapters. Only the host-leased synthetic promotion route can reach writes. */
final class PromotionAdapters
{
    private static function mapKey(string $target): string {return '_taipb_promotion_target_'.hash('sha256',constant('TAIPB_DISPOSABLE_JOB').':'.$target);}
    public static function targetMapping(string $target): array {$v=get_option(self::mapKey($target),[]);return is_array($v)?$v:throw new \RuntimeException('Invalid target map.');}
    // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Bounded fresh lookup prevents duplicate logical identity; cached answers are unsafe here.
    public static function target(string $target,mixed $descriptor): int
    {
        if(is_int($descriptor)){if(!get_post($descriptor))throw new \RuntimeException('Provisioned target disappeared.');return $descriptor;}
        if(!is_array($descriptor)||array_diff(array_keys($descriptor),['post_type','logical_id','prototype'])||!in_array($descriptor['post_type']??null,['page','post'],true)||($descriptor['logical_id']??null)!==$target||!is_int($descriptor['prototype']??null))throw new \RuntimeException('Invalid provisioned new target.');
        $map=self::targetMapping($target);if(!$map){$existing=get_posts(['post_type'=>'any','post_status'=>get_post_stati(),'posts_per_page'=>1,'fields'=>'ids','meta_key'=>'_taipb_logical_page','meta_value'=>constant('TAIPB_DISPOSABLE_JOB').':'.$target]);if($existing)throw new \RuntimeException('Unmapped logical target already exists.');return 0;}$id=$map['post_id']??0;
        if(!is_int($id)||!get_post($id)||get_post_meta($id,'_taipb_promotion_owner',true)!==($map['package']??null)||get_post_meta($id,'_taipb_logical_page',true)!==constant('TAIPB_DISPOSABLE_JOB').':'.$target)throw new \RuntimeException('Logical target ownership conflict.');return $id;
    }
    // phpcs:enable WordPress.DB.SlowDBQuery
    public static function editPolicy(string $target,array $policy,int $id): array
    {
        $base=apply_filters('taipb/project/edit-policy',null);$map=self::targetMapping($target);$maps=$map['maps']??($policy['graph_refs']??[]);
        // Pending bindings intentionally observe their provisioner-owned prototypes until creation.
        $bindings=$base['graph_resources']??[];foreach($bindings as $resource=>$b){$bucket=$b['kind']==='widget'?'widgets':'menu_items';if(!isset($maps[$bucket][$b['ref']]))unset($base['graph_resources'][$resource]);}
        $base=PromotionGraph::policy($base,$maps,$id);$base['graph_resources']=$bindings;if(!$bindings)unset($base['graph_resources']);if(isset($map['media']))$base['media']=array_replace($base['media'],$map['media']);return $base;
    }
    public static function required(array $p,array $policy): bool {return $p['version']==='1.3.0'||is_array($policy['targets'][$p['target']]??null)||array_intersect(array_keys($p['operation']),['create','imports','graph'])!==[]||self::targetMapping($p['target'])!==[];}
    private static function validate(array $package,array $state,array $policy): void
    {
        if($package['version']!=='1.3.0')throw new \RuntimeException('Adapter protocol version 1.3.0 required.');$op=$package['operation'];if(!is_array($op)||array_diff(array_keys($op),['changes','content','links','create','imports','graph']))throw new \RuntimeException('Unsupported adapter operation.');
        $create=$op['create']??null;if($create!==null&&!in_array($create['post_type']??null,(apply_filters('taipb/project/edit-policy',null))['create_types']??[],true))throw new \RuntimeException('Post type exceeds the native creation allowlist.');if(!$state['post_id']){if(!isset($op['content'])||($op['content']['op']??null)!=='append-page')throw new \RuntimeException('A new target requires an explicit assembled page content operation.');if(!is_array($create)||(count($create)!==3||array_diff(array_keys($create),['post_type','title','logical_id']))||$create['post_type']!==$state['creation']['post_type']||$create['logical_id']!==$package['target']||!is_string($create['title'])||trim($create['title'])===''||sanitize_text_field($create['title'])!==$create['title']||strlen($create['title'])>500||!current_user_can(get_post_type_object($create['post_type'])->cap->create_posts))throw new \RuntimeException('Explicit granted draft creation required.');}elseif($create!==null)throw new \RuntimeException('Existing target cannot be created again.');
        PromotionMedia::validate($op['imports']??[],$policy);PromotionGraph::validate($op['graph']??[],$policy);
        $imports=array_column($op['imports']??[],null,'ref');foreach($package['media']as $ref=>$wanted){$found=$imports[$ref]??$state['media'][$ref]??null;if(!is_array($wanted)||array_keys($wanted)!==['sha256','mime']||!$found||$found['sha256']!==$wanted['sha256']||$found['mime']!==$wanted['mime'])throw new \RuntimeException('Unreviewed media dependency.');}
        foreach($imports as $ref=>$m)if(!isset($package['media'][$ref]))throw new \RuntimeException('Import lacks reviewed dependency.');
        $walk=static function($v)use(&$walk,$package):void{if(!is_array($v))return;if(isset($v['media_ref'])&&(!is_string($v['media_ref'])||!isset($package['media'][$v['media_ref']])))throw new \RuntimeException('Unreviewed media reference.');foreach($v as $x)$walk($x);};$walk($op);
        $changed=[];foreach($op['changes']??[]as $c){if(!is_array($c)||!isset($c['resource'])||!in_array($c['resource'],$package['resources'],true)||isset($changed[$c['resource']]))throw new \RuntimeException('Change outside reviewed resources.');$changed[$c['resource']]=true;}
    }
    public static function prepare(array $p,string $hash,array $state,string $key,array $policy): array
    {
        self::validate($p,$state,$policy);$record=['adapter'=>true,'plan_id'=>'deferred','status'=>'prepared','before'=>$state];if(!add_option('_transient_'.$key,$record,'',false))throw new \RuntimeException('Concurrent preparation refused.');
        return ['status'=>'prepared','package_sha256'=>$hash,'post_id'=>$state['post_id'],'creates_draft'=>!$state['post_id'],'proposed_markup'=>null,'native_validation'=>'deferred-until-identities-resolved-in-transaction','project_verified'=>false];
    }
    private static function row(array $p,int $id): array {return ['before'=>['post_id'=>$id],'changed'=>array_column($p['operation']['changes']??[],'resource'),'content_changed'=>isset($p['operation']['content'])];}
    private static function ownedPolicy(array $base,array $record): array
    {
        $owned=$record['owned']??[];$base['promotion_pending_resources']=[];foreach($base['graph_resources']??[]as $key=>$b)if(isset($owned[$b['kind']==='widget'?'widgets':'menu_items'][$b['ref']]))$base['promotion_pending_resources'][]=$key;$base['promotion_map_key']=self::mapKey($record['target']);$base['promotion_owned']=['posts'=>array_merge(array_values($owned['menu_items']??[]),array_values($record['media']??[]),empty($record['created'])?[]:[$record['post_id']]),'terms'=>array_merge(array_values($owned['terms']??[]),array_values($owned['menus']??[])),'widgets'=>array_values($owned['widgets']??[])];return $base;
    }
    private static function taxonomies(array $p,array $base,int $id): array
    {
        $names=['nav_menu'];$cfg=new ProjectConfiguration($base,$id?:($base['creation_prototype']??0));foreach($p['operation']['changes']??[]as $c){$d=$cfg->definition($c['resource']);if($d['resource']['kind']==='taxonomy')$names[]=$d['resource']['key'];}foreach($p['operation']['graph']??[]as $n)if($n['kind']==='term')$names[]=$n['taxonomy'];return array_values(array_unique($names));
    }
    private static function snapshot(array $r): array
    {
        $out=['graph'=>PromotionGraph::snapshot($r['owned']),'media'=>[]];foreach($r['media']as $ref=>$id)$out['media'][$ref]=['post'=>get_post($id,ARRAY_A),'meta'=>get_post_meta($id)];if($r['created'])$out['target']=['post'=>get_post($r['post_id'],ARRAY_A),'meta'=>get_post_meta($r['post_id'])];return $out;
    }
    private static function references(array $r): array {return PromotionReferences::capture($r);}
    public static function execute(string $action,array $p,string $hash,array $r,string $key,array $policy): array
    {
        if($r['status']==='recovered')return ['status'=>'recovered','post_id'=>$r['post_id'],'project_verified'=>false];
        $base=self::editPolicy($p['target'],$policy,(int)$r['before']['post_id']);
        if($r['status']==='applied'){
            $base=$r['resolved_policy'];
            return ProjectEditing::withPromotionPolicy($base,static function()use($action,$p,$r,$key,$base):array{
                $outcome=ProjectEditing::promotionOutcome($r['plan_id']);PromotionMedia::assertOwned($r['journal']);if(self::snapshot($r)!==$r['after']||self::references($r)!==$r['references'])throw new \RuntimeException('Owned resources or external references changed after promotion.');
                if($action!=='recover')return $outcome+['logical_target'=>$p['target'],'graph_mapping'=>$r['maps'],'media_mapping'=>$r['media']];
                $quarantine=[];try{$result=ProjectEditing::promotionTransaction(static function()use($r,$p,$key,$base,&$quarantine):array{
                    $guard=PromotionPreservation::capture($base,self::row($p,$r['before']['post_id']));ProjectEditing::recover(['plan_id'=>$r['plan_id']]);PromotionGraph::remove($r['owned']);
                    $quarantine=PromotionMedia::quarantine($r['journal']);foreach($r['media']as $id){$filter=static fn($file)=>false;add_filter('wp_delete_file',$filter,PHP_INT_MAX);try{if(!wp_delete_attachment($id,true))throw new \RuntimeException('Cannot delete owned attachment.');}finally{remove_filter('wp_delete_file',$filter,PHP_INT_MAX);}}
                    if($r['created']){if(!wp_delete_post($r['post_id'],true))throw new \RuntimeException('Cannot delete created target.');}delete_option(self::mapKey($p['target']));
                    PromotionGraph::counts($r['taxonomies']);if(!PromotionPreservation::same($guard,PromotionPreservation::capture($base,self::row($p,$r['before']['post_id']))))throw new \RuntimeException('Recovery changed unrelated destination data.');$next=$r;$next['status']='recovered';set_transient($key,$next,0);return ['status'=>'recovered','post_id'=>$r['post_id'],'project_verified'=>false];
                });}catch(\Throwable $e){PromotionMedia::restoreQuarantine($quarantine);throw $e;}PromotionMedia::finishQuarantine($quarantine,$r['journal']);return $result;
            });
        }
        if($action==='status')return ['status'=>'prepared','project_verified'=>false];if($action!=='apply')throw new \RuntimeException('Nothing applied to recover.');
        $journal=[];try{return ProjectEditing::promotionTransaction(static function()use($p,$hash,$r,$key,$policy,$base,&$journal):array{
            $now=ProjectPromotion::inspect(['target'=>$p['target'],'resources'=>$p['resources']]);if($now['before_sha256']!==$r['before']['before_sha256'])throw new \RuntimeException('Destination changed before adapter apply.');self::validate($p,$now,$policy);
            $next=$r;$next['target']=$p['target'];$next['created']=!$now['post_id'];$next['post_id']=$now['post_id'];$next['owned']=[];$next['media']=[];$next['maps']=$policy['graph_refs']??[];$taxonomies=self::taxonomies($p,$base,(int)$now['post_id']);$widgetOptions=[];foreach($p['operation']['graph']??[]as $node)if($node['kind']==='widget')$widgetOptions[]='widget_'.$node['id_base'];$guardPolicy=$base;$guardPolicy['promotion_widget_options']=$widgetOptions;$guardPolicy['promotion_map_key']=self::mapKey($p['target']);$guardPolicy['promotion_count_taxonomies']=$taxonomies;$guardPolicy['promotion_pending_resources']=[];foreach($base['graph_resources']??[]as $resource=>$b)if(!isset($next['maps'][$b['kind']==='widget'?'widgets':'menu_items'][$b['ref']]))$guardPolicy['promotion_pending_resources'][]=$resource;
            PromotionGraph::counts($taxonomies);$guard=PromotionPreservation::capture($guardPolicy,self::row($p,$now['post_id']));$debugBefore=PromotionPreservation::rows($guardPolicy,self::row($p,$now['post_id']));
            if($next['created']){$id=wp_insert_post(wp_slash(['post_type'=>$p['operation']['create']['post_type'],'post_title'=>$p['operation']['create']['title'],'post_status'=>PromotionGrant::current()->binding()['post_status']]),true);if(is_wp_error($id)||!$id)throw new \RuntimeException('Cannot create native target.');$next['post_id']=(int)$id;update_post_meta($id,'_taipb_promotion_owner',$hash);update_post_meta($id,'_taipb_logical_page',constant('TAIPB_DISPOSABLE_JOB').':'.$p['target']);}
            $next['media']=PromotionMedia::stage($p['operation']['imports']??[],$policy,$hash,$journal);$next['journal']=$journal;$posts=array_replace($policy['post_refs']??[],[$p['target']=>$next['post_id']]);$next['maps']=PromotionGraph::create($p['operation']['graph']??[],$policy,$next['maps'],$posts,$next['owned']);$resolvedBase=apply_filters('taipb/project/edit-policy',null);foreach($resolvedBase['graph_resources']??[]as $resource=>$binding){$bucket=$binding['kind']==='widget'?'widgets':'menu_items';if(!isset($next['maps'][$bucket][$binding['ref']])){if(in_array($resource,$p['resources'],true))throw new \RuntimeException('Selected graph resource lacks a real resolved identity.');unset($resolvedBase['graph_resources'][$resource]);}}$resolved=PromotionGraph::policy($resolvedBase,$next['maps'],$next['post_id']);$resolved['media']=array_replace($resolved['media'],$next['media']);$resolved=self::ownedPolicy($resolved,$next);$resolved['promotion_count_taxonomies']=$taxonomies;$resolved['promotion_widget_options']=$widgetOptions;
            $applied=ProjectEditing::withPromotionPolicy($resolved,static function()use($p,&$next,$resolved,$r):array{$ctx=ProjectEditing::context(['post_id'=>$next['post_id'],'resource_ids'=>$p['resources']]);foreach($r['before']['context']['resources']as $resource=>$old){if(in_array($resource,$r['before']['context']['unallocated_graph_resources']??[],true)||($next['created']&&$old['scope']==='post'))continue;$current=$ctx['resources'][$resource];if($old['present']!==$current['present']||$old['value']!==$current['value'])throw new \RuntimeException('Dependency creation changed a reviewed existing resource.');}if(!$next['created']&&VerificationRun::post_fingerprint($next['post_id'])!==$r['before']['binding']['post_fingerprint'])throw new \RuntimeException('Dependency creation changed the reviewed target.');$operation=PromotionGraph::operation($p['operation'],$resolved,$next['maps'],$next['post_id']);$plan=ProjectEditing::prepare(['context_id'=>$ctx['context_id']]+$operation);$next['plan_id']=$plan['plan_id'];return ProjectEditing::apply(['plan_id'=>$plan['plan_id']]);});
            if($next['created']&&trim(get_post_field('post_content',$next['post_id']))==='')throw new \RuntimeException('New target content must not be empty.');PromotionGraph::validateMenus($next['maps']);PromotionGraph::counts($taxonomies);$next['resolved_policy']=$resolved;$next['taxonomies']=$taxonomies;$next['status']='applied';$next['after']=self::snapshot($next);$next['references']=self::references($next);
            if(!PromotionPreservation::same($guard,PromotionPreservation::capture($resolved,self::row($p,$now['post_id'])))){ $debugAfter=PromotionPreservation::rows($resolved,self::row($p,$now['post_id']));$changed=[];foreach($debugAfter['tables']as $table=>$rows)if(($debugBefore['tables'][$table]??null)!==$rows){$labels=[];foreach(array_merge(array_diff($debugBefore['tables'][$table]??[],$rows),array_diff($rows,$debugBefore['tables'][$table]??[]))as $raw){$value=unserialize($raw,['allowed_classes'=>false]);$labels[]=$value['option_name']??implode(',',array_keys($value));}$changed[]=$table.':'.implode(',',array_unique($labels));}throw new \RuntimeException('Adapter hook changed unrelated destination data: '.esc_html(implode(';',$changed)));}
            if(!add_option(self::mapKey($p['target']),['package'=>$hash,'post_id'=>$next['post_id'],'maps'=>$next['maps'],'media'=>$next['media']],'',false))throw new \RuntimeException('Logical target concurrently assigned.');set_transient($key,$next,0);return $applied+['package_sha256'=>$hash,'logical_target'=>$p['target'],'graph_mapping'=>$next['maps'],'media_mapping'=>$next['media'],'project_verified'=>false];
        });}catch(\Throwable $e){PromotionMedia::discard($journal);throw $e;}
    }
}
