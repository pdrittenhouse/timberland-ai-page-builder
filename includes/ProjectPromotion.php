<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Separately provisioned synthetic-destination protocol. Never enabled by a request. */
final class ProjectPromotion
{
    private const PREFIX='taipb_promotion_';
    private static function policy(): array
    {
        VerificationRun::require_isolation();
        $p=apply_filters('taipb/project/promotion-policy',null);
        if(!current_user_can('manage_options')||!defined('TAIPB_ISOLATED_PROMOTION')||constant('TAIPB_ISOLATED_PROMOTION')!==true||!is_array($p)||($p['synthetic_only']??false)!==true||!is_string($p['id']??null)||!is_array($p['targets']??null)||!is_array($p['files']??null)||!is_array($p['packages']??null)||!is_array($p['code_roots']??null))throw new \RuntimeException('No provisioned synthetic destination.');
        return $p;
    }
    private static function keys(array $v,array $keys): void {if(array_diff(array_keys($v),$keys)||array_diff($keys,array_keys($v)))throw new \RuntimeException('Unexpected or missing promotion fields.');}
    public static function inspect(array $body): array {return self::capture($body)['state'];}
    private static function capture(array $body): array
    {
        self::keys($body,['target','resources']);$p=self::policy();$target=$body['target'];
        if(!is_string($target)||!isset($p['targets'][$target])||!is_array($body['resources'])||!array_is_list($body['resources']))throw new \RuntimeException('Unknown logical destination target.');
        $descriptor=$p['targets'][$target];$id=PromotionAdapters::target($target,$descriptor);$edit=PromotionAdapters::editPolicy($target,$p,$id);
        $probe=$id?:($descriptor['prototype']??0);$captured=ProjectEditing::withPromotionPolicy($edit,static fn()=>ProjectEditing::promotionCapture(['post_id'=>$probe,'resource_ids'=>$body['resources']]));$context=$captured['context'];$contextId=$context['context_id'];
        unset($context['context_id'],$context['expires_in']);if(!$id){$context['post_id']=0;$context['targets']=[];$context['design_links']=[];$context['last_edit']=null;foreach($context['resources']as &$resource)if($resource['scope']==='post'){$resource['present']=false;$resource['value']=null;}unset($resource);$captured['binding']['post_id']=0;$captured['binding']['post_fingerprint']=null;$captured['binding']['targets']=[];$captured['binding']['media']=[];}
        $pending=[];foreach($edit['graph_resources']??[]as $resource=>$binding){$bucket=$binding['kind']==='widget'?'widgets':'menu_items';if(!isset((PromotionAdapters::targetMapping($target)['maps']??($p['graph_refs']??[]))[$bucket][$binding['ref']])&&isset($context['resources'][$resource])){$context['resources'][$resource]['present']=false;$context['resources'][$resource]['value']=null;$pending[]=$resource;}}if($pending)$context['unallocated_graph_resources']=$pending;
        // Destination code must already equal the separately provisioned reviewed identity BEFORE its inspect can seed any package; no trust-on-first-use.
        $measured=InstalledCode::measure($p['code_roots']);InstalledCode::requireTrusted($p['expected_code']??null,$measured,$p['id'],constant('TAIPB_DISPOSABLE_JOB'));
        $files=[];foreach($p['files']as $key=>$file){if(!is_string($file)||!is_file($file)||is_link($file))throw new \RuntimeException('Installed candidate file unavailable.');$files[$key]=hash_file('sha256',$file);}ksort($files);
        $media=[];$uploads=wp_upload_dir();$base=realpath($uploads['basedir']);
        foreach($edit['media']as $logical=>$attachment){$file=get_attached_file($attachment);$real=is_string($file)?realpath($file):false;if(!$real||!$base||!str_starts_with($real,$base.DIRECTORY_SEPARATOR)||!is_file($real))throw new \RuntimeException('Mapped attachment outside destination uploads.');$media[$logical]=['sha256'=>hash_file('sha256',$real),'mime'=>get_post_mime_type($attachment),'attachment_id'=>$attachment];}ksort($media);
        $state=['version'=>'1.0.0','scope'=>'synthetic-only','destination'=>$p['id'],'job'=>constant('TAIPB_DISPOSABLE_JOB'),'blog'=>get_current_blog_id(),'themes'=>[get_template(),get_stylesheet()],'policy_sha256'=>ScopedContent::hash($p),'target'=>$target,'post_id'=>$id,'context'=>$context,'binding'=>$captured['binding'],'installed'=>['files'=>$files,'packages'=>$p['packages'],'repositories'=>$measured],'media'=>$media,'creation'=>$id?null:$descriptor];if($id)unset($state['creation']);
        return ['state'=>$state+['before_sha256'=>hash('sha256',wp_json_encode($state,JSON_UNESCAPED_SLASHES))],'context_id'=>$contextId];
    }
    public static function execute(string $action,array $body): array
    {
        self::keys($body,['package','grant']);if(!in_array($action,['prepare','apply','status','recover'],true)||!is_string($body['package'])||strlen($body['package'])>1048576||!is_array($body['grant']))throw new \RuntimeException('Invalid bounded promotion request.');
        $hash=hash('sha256',$body['package']);$package=json_decode($body['package'],true,64,JSON_THROW_ON_ERROR);
        return PromotionGrant::run($body['grant'],$action,$hash,static function($grant,$policy)use($action,$package,$hash):array{
            self::policy();if(!is_array($package))throw new \RuntimeException('Invalid package.');self::keys($package,['version','scope','destination','job','target','resources','before_sha256','installed','media','operation','evidence','recovery','code']);
            if(!in_array($package['version'],['1.2.0','1.3.0'],true)||$package['scope']!=='synthetic-only'||$package['destination']!==$policy['id']||$package['job']!==constant('TAIPB_DISPOSABLE_JOB'))throw new \RuntimeException('Wrong package destination or scope.');
            $measuredCode=InstalledCode::measure($policy['code_roots']);$trusted=InstalledCode::requireTrusted($policy['expected_code']??null,$measuredCode,$policy['id'],constant('TAIPB_DISPOSABLE_JOB'));
            InstalledCode::requireReferences($package['code'],$measuredCode);InstalledCode::requireReferencesMatchTrusted($package['code'],$trusted);
            $key=self::PREFIX.$hash;$record=get_transient($key);
            if($action==='prepare'){
                if($record!==false)throw new \RuntimeException('Package already prepared; inspect existing outcome.');
                $captured=self::capture(['target'=>$package['target'],'resources'=>$package['resources']]);$actual=$captured['state'];InstalledCode::requireReferences($package['code'],$actual['installed']['repositories']);
                if($actual['before_sha256']!==$package['before_sha256']||$actual['installed']!==$package['installed'])throw new \RuntimeException('Destination conflict or required release/build not installed.');
                if(PromotionAdapters::required($package,$policy))return PromotionAdapters::prepare($package,$hash,$actual,$key,$policy);
                $walk=static function($v)use(&$walk,$package):void{if(!is_array($v))return;if(array_key_exists('media_ref',$v)&&(!is_string($v['media_ref'])||!array_key_exists($v['media_ref'],$package['media'])))throw new \RuntimeException('Media reference lacks a reviewed dependency.');foreach($v as $child)$walk($child);};$walk($package['operation']);
                foreach($package['media']as $logical=>$wanted){$found=$actual['media'][$logical]??null;if(!$found||array_keys($wanted)!==['sha256','mime']||$wanted['sha256']!==$found['sha256']||$wanted['mime']!==$found['mime'])throw new \RuntimeException('Media bytes/type differ from the reviewed dependency.');}
                if(!is_array($package['operation'])||array_diff(array_keys($package['operation']),['changes','content','links']))throw new \RuntimeException('Unsupported promotion operation.');
                $plan=ProjectEditing::prepare(['context_id'=>$captured['context_id']]+$package['operation']);
                // No-expiry DB-backed transient: durable across ordinary ticket TTLs and excluded from measured project data.
                if(!add_option('_transient_'.$key,['plan_id'=>$plan['plan_id']], '',false))throw new \RuntimeException('Concurrent preparation refused.');
                return $plan+['package_sha256'=>$hash,'project_verified'=>false];
            }
            if(!is_array($record)||!is_string($record['plan_id']??null))throw new \RuntimeException('Missing durable promotion outcome; refuse uncertain retry.');
            if(!empty($record['adapter']))return PromotionAdapters::execute($action,$package,$hash,$record,$key,$policy);
            $id=$record['plan_id'];$outcome=ProjectEditing::promotionOutcome($id);
            if($action==='status')return $outcome;
            if($action==='apply'&&$outcome['status']==='applied')return $outcome+['retry'=>true];
            if($action==='recover'&&$outcome['status']==='recovered')return $outcome+['retry'=>true];
            return ($action==='apply'?ProjectEditing::apply(['plan_id'=>$id]):ProjectEditing::recover(['plan_id'=>$id]))+['package_sha256'=>$hash,'project_verified'=>false];
        });
    }
}
