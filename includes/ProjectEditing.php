<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Transactional prepare/apply/recover for explicitly provisioned disposable projects only. */
final class ProjectEditing
{
    private static ?array $promotionPolicy=null;
    private static int $transactionDepth=0;
    public const LINKS='_taipb_design_links';
    private const PREFIX='taipb_edit_';
    public static function register(): void {foreach(['post','page']as $type)register_post_meta($type,self::LINKS,['type'=>'object','single'=>true,'show_in_rest'=>false,'revisions_enabled'=>true,'auth_callback'=>static fn()=>current_user_can('manage_options')]);}
    /** Only an authenticated disposable preview receives observation markers; no persisted markup changes. */
    public static function mark_target(string $html,array $block): string
    {
        $id=$block['attrs']['metadata'][ScopedContent::ID]??null;
        if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||($proof=VerificationRun::marker_proof($id))===null||!class_exists('WP_HTML_Processor'))return $html;
        VerificationRun::require_isolation();$tags=\WP_HTML_Processor::create_fragment($html);if(!$tags)return $html;$roots=0;$stray=false;
        while($tags->next_token()){
            if($tags->get_token_type()==='#text'&&$tags->get_current_depth()===3&&trim($tags->get_modifiable_text())!=='')$stray=true;
            if($tags->get_token_type()==='#tag'&&!$tags->is_tag_closer()&&$tags->get_current_depth()===3){$roots++;$tags->set_attribute('data-taipb-target',$id);$tags->set_attribute('data-taipb-proof',$proof);}
        }
        return $roots===1&&!$stray&&$tags->get_last_error()===null?$tags->get_updated_html():$html;
    }
    /** Read-only current container/target and five-input binding for the isolated browser runner. */
    public static function binding(array $body): array
    {
        $p=self::policy();self::keys($body,['post_id']);$id=$body['post_id']??null;if(!is_int($id)||$id<1)throw new \RuntimeException('An existing explicit post is required.');self::allowed($id,$p);self::manifest($p);
        $state=self::state($id,[],$p);return self::boundState($id,$state,VerificationInputAdapter::inputs($id),$p);
    }
    private static function boundState(int $id,array $state,array $inputs,array $p): array
    {
        return ['post_id'=>$id,'identity_sha256'=>ScopedContent::hash(self::identity($p)),'post_fingerprint'=>$state['post_fingerprint'],'inputs'=>$inputs,'targets'=>ScopedContent::index(parse_blocks($state['post']['post_content'])),'media'=>MediaIdentity::expectations($id),'sources'=>ProjectSourceBindings::capture($p['review_sources']??[])];
    }
    /** Server-held context plus its authoritative measurement; never accepts caller-authored inputs. */
    public static function promotionCapture(array $body): array
    {
        if(!defined('TAIPB_ISOLATED_PROMOTION')||constant('TAIPB_ISOLATED_PROMOTION')!==true)throw new \RuntimeException('No synthetic promotion runtime.');
        $context=self::context($body);$p=self::policy();$row=self::token('context',$context['context_id'],$p);
        return ['context'=>$context,'binding'=>self::boundState($context['post_id'],$row['before'],$row['inputs'],$p)];
    }
    private static function policy(): array
    {
        VerificationRun::require_isolation();
        if(!current_user_can('manage_options')||wp_using_ext_object_cache())throw new \RuntimeException('Isolated editing requires an administrator and database-backed tickets.');
        $p=self::$promotionPolicy??apply_filters('taipb/project/edit-policy',null);
        if(!is_array($p)||!is_string($p['id']??null)||!is_array($p['resources']??null)||!is_array($p['posts']??null)||!is_array($p['media']??null))throw new \RuntimeException('No trusted provisioner edit policy.');
        return $p;
    }
    /** Internal server-side policy resolution; no REST operation accepts this object. */
    public static function withPromotionPolicy(array $policy,callable $operation): array
    {
        VerificationRun::require_isolation();
        if(!current_user_can('manage_options')||!defined('TAIPB_ISOLATED_PROMOTION')||constant('TAIPB_ISOLATED_PROMOTION')!==true)throw new \RuntimeException('No isolated promotion policy scope.');
        $prior=self::$promotionPolicy;self::$promotionPolicy=$policy;
        try{return $operation();}finally{self::$promotionPolicy=$prior;}
    }
    public static function promotionTransaction(callable $operation): array
    {
        if(PromotionGrant::current()===null)throw new \RuntimeException('A host-leased promotion transaction is required.');
        return self::transaction($operation);
    }
    private static function identity(array $p): array {return ['policy'=>ScopedContent::hash($p),'user'=>get_current_user_id(),'blog'=>get_current_blog_id(),'job'=>constant('TAIPB_DISPOSABLE_JOB'),'theme'=>[get_template(),get_stylesheet()]];}
    private static function allowed(int $id,array $p): void
    {
        if(!$id)return;
        if(!current_user_can('edit_post',$id)||(!in_array($id,$p['posts'],true)&&get_post_meta($id,'_taipb_edit_owner',true)!==self::identity($p)))throw new \RuntimeException('Post is outside provisioned scope.');
        if(!in_array(get_post_type($id),['post','page'],true))throw new \RuntimeException('This post type needs a dedicated content adapter.');
    }
    private static function keys(array $body,array $allowed): void {DesignSpecification::bounded($body);if(array_diff(array_keys($body),$allowed))throw new \RuntimeException('Unknown edit fields or self-supplied authority.');}
    private static function state(int $id,array $ids,array $p): array
    {
        self::allowed($id,$p);$cfg=new ProjectConfiguration($p,$id);$resources=[];
        if(!array_is_list($ids)||count($ids)>40||count(array_filter($ids,'is_string'))!==count($ids)||count(array_unique($ids))!==count($ids))throw new \RuntimeException('Select bounded unique resource IDs.');
        foreach($ids as $key){if(!is_string($key))throw new \RuntimeException('Invalid resource identity.');$resources[$key]=$cfg->read($key);}
        $post=$id?get_post($id):null;if($post)StructureContract::markup_blocks($post->post_content);
        return ['post_id'=>$id,'post_fingerprint'=>$id?VerificationRun::post_fingerprint($id):null,'semantic_post_fingerprint'=>$id?VerificationRun::post_fingerprint($id,true):null,'post'=>$post?['post_content'=>$post->post_content,'post_title'=>$post->post_title,'post_status'=>$post->post_status,'post_type'=>$post->post_type]:null,'links'=>$id?['present'=>metadata_exists('post',$id,self::LINKS),'value'=>get_post_meta($id,self::LINKS,true)]:null,'generation'=>$id?['present'=>metadata_exists('post',$id,GenerationReceipt::STATE),'value'=>get_post_meta($id,GenerationReceipt::STATE,true)]:null,'resources'=>$resources];
    }
    public static function context(array $body): array
    {
        $p=self::policy();self::keys($body,['post_id','resource_ids','logical_page']);$id=$body['post_id']??0;if(isset($body['logical_page'])){if(array_key_exists('post_id',$body)||!is_string($body['logical_page'])||!preg_match('/^[a-z][a-z0-9-]{0,63}$/D',$body['logical_page']))throw new \RuntimeException('Ambiguous or invalid logical page target.');$id=self::logicalPage($body['logical_page']);if(!$id)throw new \RuntimeException('Logical page is absent from this job.');}if(!is_int($id)||$id<0)throw new \RuntimeException('Explicit numeric post identity required.');
        self::manifest($p);$state=self::state($id,$body['resource_ids']??[],$p);$inputs=VerificationInputAdapter::inputs($id);$token=bin2hex(random_bytes(24));set_transient(self::PREFIX.'context_'.$token,['identity'=>self::identity($p),'before'=>$state,'inputs'=>$inputs],3600);
        return ['context_id'=>$token,'post_id'=>$id,'resources'=>$state['resources'],'targets'=>$id?ScopedContent::index(parse_blocks($state['post']['post_content'])):[],'design_links'=>($state['links']['present']??false)?$state['links']['value']:[],'last_edit'=>$state['generation']['value']['state']['operation']??null,'draft_default'=>true,'authorization'=>'isolated-only','expires_in'=>3600];
    }
    /** Persistent database-backed promotion tickets; ordinary edit TTLs remain unchanged. */
    /** Dedicated scoped provenance record for design references sent with a config-only edit (no post is saved). */
    public const CONFIG_RECEIPT_PREFIX='taipb_design_receipt_';
    public const CONFIG_RECEIPT_PATTERN='/^taipb_design_receipt_[a-f0-9]{64}$/D';
    private static function hasConfigOnlyReferences(array $row): bool
    {
        return empty($row['created'])&&empty($row['content_changed'])&&!empty($row['sent_links']);
    }
    /**
     * Config-only design references.
     *
     * Content/creation edits persist references in the post's LINKS meta and a generation receipt. A configuration-only edit must NOT save
     * the post, create a revision or rewrite unrelated post meta, so its references are recorded in a dedicated non-autoloaded option
     * `taipb_design_receipt_<sha256(plan id)>` written inside the apply transaction and verified by a fresh read.
     * Truthful recovery/audit behaviour: the record is provenance of what the reviewed edit was bound to, not state the edit owns. Recovery
     * restores the configuration but never deletes the record; it marks it `recovered` (with the live configuration no longer carrying that
     * edit) so the audit trail keeps both facts. It is excluded from the unrelated-data preservation comparison by exact name pattern only.
     */
    private static function recordConfigReferences(array $p,array $row,string $planId,int $postId): void
    {
        if(!self::hasConfigOnlyReferences($row))return;
        $name=self::CONFIG_RECEIPT_PREFIX.hash('sha256',$planId);
        $record=['record'=>'1.0.0','kind'=>'config-only-design-references','status'=>'applied','post_id'=>$postId,'identity'=>self::identity($p),'changed'=>$row['changed'],'links'=>$row['sent_links']];
        if(!add_option($name,$record,'',false))throw new \RuntimeException('Design-reference receipt already exists for this plan.');
        self::clearCaches();
        $stored=get_option($name,null);if(!is_array($stored)||ScopedContent::hash($stored)!==ScopedContent::hash($record))throw new \RuntimeException('Design-reference receipt was not stored as written.');
    }
    private static function settleConfigReferences(array $row,string $planId): void
    {
        if(!self::hasConfigOnlyReferences($row))return;
        $name=self::CONFIG_RECEIPT_PREFIX.hash('sha256',$planId);$record=get_option($name,null);
        if(!is_array($record)||($record['status']??null)!=='applied')throw new \RuntimeException('Design-reference receipt is missing; recovery cannot be audited.');
        $record['status']='recovered';update_option($name,$record,false);self::clearCaches();
        if((get_option($name,null)['status']??null)!=='recovered')throw new \RuntimeException('Design-reference receipt was not updated.');
    }
    private static function savePlan(string $id,array $row): void {set_transient(self::PREFIX.'plan_'.$id,$row,isset($row['promotion'])?0:DAY_IN_SECONDS);}
    private static function promotionWrite(array $p): void {if(!empty($p['promotion_only'])&&PromotionGrant::current()===null)throw new \RuntimeException('Destination writes require a host-leased promotion.');}
    public static function promotionOutcome(string $id): array
    {
        $p=self::policy();$row=self::token('plan',$id,$p);$current=null;
        if($row['status']==='applied'){$current=self::state($row['applied_post'],array_keys($row['states']),$p);$wanted=$row['after'];unset($current['post_fingerprint'],$wanted['post_fingerprint']);if(ScopedContent::hash($current)!==ScopedContent::hash($wanted))throw new \RuntimeException('Destination changed after promotion.');}
        if($row['status']==='recovered'&&!$row['created']){$current=self::state($row['applied_post'],array_keys($row['states']),$p);$wanted=$row['before'];unset($current['post_fingerprint'],$wanted['post_fingerprint']);if(ScopedContent::hash($current)!==ScopedContent::hash($wanted))throw new \RuntimeException('Destination changed after recovery.');}
        return ['status'=>$row['status'],'post_id'=>$row['applied_post']??$row['before']['post_id'],'package_sha256'=>$row['promotion']['package_sha256']??null,'post_status'=>$row['after']['post']['post_status']??null,'build_owed'=>true,'project_verified'=>false];
    }
    private static function token(string $kind,mixed $id,array $p): array
    {
        if(!is_string($id)||!preg_match('/^[a-f0-9]{48}$/D',$id))throw new \RuntimeException('Invalid edit ticket.');$row=get_transient(self::PREFIX.$kind.'_'.$id);
        if(is_array($row)&&isset($row['promotion'])&&($row['promotion']!==(PromotionGrant::current()?->binding())))throw new \RuntimeException('Promotion ticket requires its bound host lease.');
        if(!is_array($row)||($row['identity']??null)!==self::identity($p))throw new \RuntimeException('Expired, foreign-principal, different-site/job/theme or stale-policy ticket.');return $row;
    }
    private static function fresh(array $row,array $p): void
    {
        $b=$row['before'];if(ScopedContent::hash(self::state($b['post_id'],array_keys($b['resources']),$p))!==ScopedContent::hash($b))throw new \RuntimeException('Manual content, metadata or configuration changed since capture.');
        if(VerificationInputAdapter::inputs($b['post_id'])!==$row['inputs'])throw new \RuntimeException('Measured inputs changed; recapture context.');
    }
    public static function prepare(array $body): array
    {
        $p=self::policy();self::promotionWrite($p);self::keys($body,['context_id','changes','content','create','links','include_markup']);$context=self::token('context',$body['context_id']??null,$p);self::fresh($context,$p);$before=$context['before'];$id=$before['post_id'];$cfg=new ProjectConfiguration($p,$id);$states=$before['resources'];$changes=$body['changes']??[];$seen=[];
        if(!is_array($changes)||!array_is_list($changes)||count($changes)>40)throw new \RuntimeException('Changes must be a bounded list.');
        foreach($changes as $change){
            if(!is_array($change))throw new \RuntimeException('Invalid change.');self::keys($change,['resource','op','value']);$key=$change['resource']??'';
            if(!isset($states[$key])||isset($seen[$key])||!in_array($change['op']??'',['set','unset'],true)||(($change['op']==='set')!==array_key_exists('value',$change)))throw new \RuntimeException('Change exceeds captured allowlist or has ambiguous presence.');
            if($states[$key]['scope']==='site'&&empty($p['allow_site']))throw new \RuntimeException('Global change exceeds scope.');
            $seen[$key]=true;$states[$key]['present']=$change['op']==='set';$states[$key]['value']=$change['op']==='set'?$cfg->value($key,$change['value']):null;
        }
        $cfg->coalesceAliases($states,$seen);$cfg->conditions($states,$seen);self::sidebars($states,$p);
        $incoming=$body['links']??[];self::keys($incoming,['reference_sha256','plan_sha256','design_sha256','region_ids','artifact_ids']);
        $prior=($before['links']['present']??false)?$before['links']['value']:[];$links=array_replace($prior,$incoming);
        $artifactIds=$incoming['artifact_ids']??[];$sentArtifacts=[];if(!is_array($artifactIds)||!array_is_list($artifactIds)||count($artifactIds)>20)throw new \RuntimeException('Select bounded provisioned artifact IDs.');
        foreach($artifactIds as $artifactId){
            if(!is_string($artifactId)||!isset($p['artifacts'][$artifactId]))throw new \RuntimeException('Artifact is outside the provisioned catalogue.');$artifact=$p['artifacts'][$artifactId];
            if(array_diff(array_keys($artifact),['id','role','sha256'])||!is_string($artifact['id']??null)||!in_array($artifact['role']??'',['design','reference','plan'],true)||!preg_match('/^[a-f0-9]{64}$/D',$artifact['sha256']??''))throw new \RuntimeException('Invalid provisioned artifact identity.');
            $links['artifact_refs'][$artifactId]=$artifact;$sentArtifacts[$artifactId]=$artifact;
        }
        unset($links['artifact_ids']);$sent=array_diff_key(array_intersect_key($links,$incoming),['artifact_ids'=>1]);if($sentArtifacts)$sent['artifact_refs']=$sentArtifacts;

        foreach(['reference_sha256','plan_sha256','design_sha256']as $key)if(isset($links[$key])&&(!is_string($links[$key])||!preg_match('/^[a-f0-9]{64}$/D',$links[$key])))throw new \RuntimeException('Invalid durable design/reference binding.');
        if(isset($links['region_ids'])&&(!is_array($links['region_ids'])||!array_is_list($links['region_ids'])||count($links['region_ids'])>50))throw new \RuntimeException('Invalid region references.');
        foreach($links['region_ids']??[]as $region)if(!is_string($region)||!preg_match('/^[a-zA-Z0-9._:-]{1,120}$/D',$region))throw new \RuntimeException('Invalid durable design region ID.');
        if(isset($body['include_markup'])&&!is_bool($body['include_markup']))throw new \RuntimeException('Markup output flag must be boolean.');
        $create=$body['create']??null;$content=$body['content']??null;$markup=$before['post']['post_content']??'';
        if($create!==null){
            if($id||!is_array($create))throw new \RuntimeException('Creation requires an absent post target.');self::keys($create,['post_type','title','logical_id']);
            if(!in_array($create['post_type']??'', $p['create_types']??[],true)||!is_string($create['title']??null)||trim($create['title'])===''||strlen($create['title'])>500||!is_string($create['logical_id']??null)||!preg_match('/^[a-z][a-z0-9-]{0,63}$/D',$create['logical_id']))throw new \RuntimeException('Invalid scoped page creation.');
            if(self::logicalPage($create['logical_id']))throw new \RuntimeException('Logical page already exists; capture its actual ID instead of creating a duplicate.');
            $type=get_post_type_object($create['post_type']);if(!$type||!current_user_can($type->cap->create_posts))throw new \RuntimeException('Cannot create this post type.');
        }
        if($content!==null){
            if(!is_array($content)||!in_array($content['op']??'', $p['content_ops']??[],true))throw new \RuntimeException('Content operation exceeds scope.');
            if(($content['op']??'')==='replace-page'&&$id&&empty($p['allow_replace_page']))throw new \RuntimeException('Whole-page replacement exceeds scope.');
            $replacement=[];$handoffTree=null;
            if(($content['op']??'')!=='identify'){
                $tree=$content['block_tree']??[];$manifest=self::manifest($p);StructureContract::assert_tree($tree,$manifest);HandoffWorkflow::current()->assert_tree_approved((int)$id,HandoffWorkflow::tree_sha256($tree));$handoffTree=HandoffWorkflow::tree_sha256($tree);self::resolveMedia($tree,$p);$replacement=ScopedContent::generated((new MarkupAssembler($manifest))->assemble($tree,($content['op']??'')!=='update'));
            }
            $markup=ScopedContent::editMarkup($markup,$content,$replacement);StructureContract::markup_blocks($markup);
            $validation=(new MarkupValidator(self::manifest($p),Plugin::get_schema_oracle()))->validate($markup);
            if(!$validation['valid'])throw new \RuntimeException('Edited tree failed real placement/field/schema validation.');
            foreach($validation['warnings']as $warning)if(!preg_match('/^Block `(core\/[a-z-]+)` is not in the block catalogue\./',$warning,$match)||!in_array($match[1],$p['core_blocks']??[],true)||!\WP_Block_Type_Registry::get_instance()->is_registered($match[1]))throw new \RuntimeException('Unreviewed validation warning in edited output.');
        }
        if(!$content&&!$changes)throw new \RuntimeException('Empty edit.');
        if(!$id&&($create!==null||$content!==null)&&(!$create||!$content||trim($markup)===''))throw new \RuntimeException('New pages require nonempty assembled content and creation identity.');
        if(PromotionGrant::current()&&$content===null&&$before['post']['post_status']!==PromotionGrant::current()->binding()['post_status'])throw new \RuntimeException('A status transition requires an explicit reviewed content operation.');
        $postChanges=false;foreach(array_keys($seen)as $key)$postChanges=$postChanges||$states[$key]['scope']==='post';
        $preview=PromotionGrant::current()===null&&$id&&!in_array($before['post']['post_status'],['draft','auto-draft','pending'],true)&&($content!==null||$postChanges);
        $record=$context+['status'=>'prepared','states'=>$states,'changed'=>array_keys($seen),'markup'=>$markup,'content_changed'=>$content!==null,'handoff_tree_sha256'=>$handoffTree??null,'operation'=>$content?array_intersect_key($content,array_flip(['op','target_id','path','expected_tree_sha256'])):['op'=>'configuration'],'create'=>$create,'preview'=>(bool)$preview,'links'=>$links,'sent_links'=>$sent];$ticket=bin2hex(random_bytes(24));if(PromotionGrant::current())$record['promotion']=PromotionGrant::current()->binding();self::savePlan($ticket,$record);
        return ['plan_id'=>$ticket,'status'=>'prepared','post_id'=>$id,'creates_draft'=>$create!==null||(bool)$preview,'changes'=>array_intersect_key($states,$seen),'proposed_markup'=>($body['include_markup']??false)===true?$markup:null,'proposed_content_sha256'=>hash('sha256',$markup),'targets'=>$markup!==''?ScopedContent::index(parse_blocks($markup)):[],'links'=>$links,'media_mapping'=>$p['media'],'build_owed'=>true,'verification'=>'not-run','recovery_expires_in'=>DAY_IN_SECONDS,'authorization'=>'isolated-only','validation'=>$validation??null];
    }
    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Fresh bounded identity lookup prevents duplicate scoped draft creation; a cached result would be unsafe.
    private static function logicalPage(string $logical): int {$found=get_posts(['post_type'=>'any','post_status'=>get_post_stati(),'fields'=>'ids','posts_per_page'=>1,'meta_key'=>'_taipb_logical_page','meta_value'=>constant('TAIPB_DISPOSABLE_JOB').':'.$logical]);return $found?(int)$found[0]:0;}
    private static function manifest(array $p): array
    {
        $manifest=Plugin::get_manifest_store()->get();
        foreach(\WP_Block_Type_Registry::get_instance()->get_all_registered()as $name=>$type){
            if(!isset($manifest['blocks'][$name]))$manifest['blocks'][$name]=['parent'=>$type->parent,'ancestor'=>$type->ancestor,'allowed_blocks'=>$type->allowed_blocks,'field_key_map'=>[],'field_type_map'=>[]];
        }
        return $manifest;
    }
    private static function resolveMedia(array &$tree,array $p): void
    {
        $manifest=Plugin::get_manifest_store()->get();
        $walk=static function(array &$nodes)use(&$walk,$p,$manifest):void{
            foreach($nodes as &$node){
                if(!str_starts_with($node['block'],'core/')&&!isset($manifest['blocks'][$node['block']]))throw new \RuntimeException('This registered block is not supported by the actual generation manifest.');
                if(str_starts_with($node['block']??'','core/')&&(!in_array($node['block'],MarkupAssembler::CORE_STRUCTURE_TYPES,true)||!in_array($node['block'],$p['core_blocks']??[],true)))throw new \RuntimeException('Core structure is not explicitly supported and approved.');
                if(str_starts_with($node['block'],'core/')){
                    foreach(['content','text','url','alt']as $field)if(isset($node[$field])&&(!is_string($node[$field])||wp_kses_post($node[$field])!==$node[$field]))throw new \RuntimeException('Core input is not safe typed content.');
                    if(isset($node['level'])){ConfigurationValue::validate($node['level'],\WP_Block_Type_Registry::get_instance()->get_registered($node['block'])->attributes['level']);if($node['level']<1||$node['level']>6)throw new \RuntimeException('Invalid heading level.');}
                }
                if(isset($node['attributes'])&&(!is_array($node['attributes'])||(array_diff_key($node['attributes'],MarkupAssembler::ALIGNMENT_VALUES)&&!block_has_support(\WP_Block_Type_Registry::get_instance()->get_registered($node['block']),['customClassName'],true))))throw new \RuntimeException('Editor attributes are unsupported at this block.');
                foreach($node['data']??[]as $key=>$value)if(PromotionGrant::current()&&in_array($manifest['blocks'][$node['block']]['field_type_map'][$key]??'',['image','file'],true)&&$value&&(!is_array($value)||array_keys($value)!==['media_ref']))throw new \RuntimeException('Promotion media requires a logical mapping.');
                foreach($node['data']??[]as $key=>$value)if(is_array($value)&&array_keys($value)===['media_ref']){
                    if(!in_array($manifest['blocks'][$node['block']]['field_type_map'][$key]??'', ['image','file'],true)||!isset($p['media'][$value['media_ref']]))throw new \RuntimeException('Logical media does not match an actual image/file field.');
                    $id=$p['media'][$value['media_ref']];if(get_post_type($id)!=='attachment'||!current_user_can('edit_post',$id))throw new \RuntimeException('Mapped attachment unavailable.');$node['data'][$key]=$id;
                }
                foreach(['children','inner_blocks']as $key)if(isset($node[$key]))$walk($node[$key]);
            }
        };$walk($tree['blocks']);
    }
    private static function sidebars(array $states,array $p): void
    {
        global $wp_registered_widgets;$all=wp_get_sidebars_widgets();
        foreach($states as $id=>$state)if($state['kind']==='sidebar')$all[$p['resources'][$id]['key']]=$state['present']?$state['value']:[];
        $seen=[];foreach($all as $key=>$widgets){if($key==='array_version')continue;foreach($widgets as $widget){if(!isset($wp_registered_widgets[$widget])||isset($seen[$widget]))throw new \RuntimeException('Unknown/duplicated widget; include both source and destination sidebars for a move.');$seen[$widget]=true;}}
    }
    /** Counts may be masked as derived state only when actual native recomputation agrees. */
    private static function verifyCounts(array $p,array $row): void
    {
        $taxonomies=$p['promotion_count_taxonomies']??[];
        foreach($row['changed']as $id){$resource=$p['resources'][$id];if($resource['kind']==='taxonomy')$taxonomies[]=$resource['key'];elseif($resource['kind']==='menu_item')$taxonomies[]='nav_menu';}
        PromotionGraph::counts($taxonomies);
    }
    private static function clearCaches(): void {wp_cache_flush();if(function_exists('acf_get_store')){$store=acf_get_store('values');if($store)$store->reset();}}
    /** Serialize edits with transactional row/gap locks. A process crash rolls back its SQL writes. */
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/engine/row locks must query the isolated database directly; a cached result cannot lock anything.
    private static function transaction(callable $operation): array
    {
        if(self::$transactionDepth>0){if(PromotionGrant::current()===null)throw new \RuntimeException('Unleased nested transaction.');return $operation();}
        global $wpdb;$tables=[$wpdb->options=>'option_id',$wpdb->posts=>'ID',$wpdb->postmeta=>'meta_id',$wpdb->terms=>'term_id',$wpdb->term_taxonomy=>'term_taxonomy_id',$wpdb->term_relationships=>'object_id',$wpdb->termmeta=>'meta_id'];ksort($tables);
        {foreach($wpdb->get_col('SHOW TABLES')as $table){if(!str_starts_with($table,$wpdb->prefix))throw new \RuntimeException('Foreign disposable table.');$tables[$table]='*';}ksort($tables);}
        foreach($tables as $table=>$column){$status=$wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s',$table),ARRAY_A);if(($status['Engine']??'')!=='InnoDB')throw new \RuntimeException('InnoDB core tables required.');}
        if($wpdb->query('START TRANSACTION')===false)throw new \RuntimeException('Cannot start transaction.');self::$transactionDepth++;GuardedSave::enter_outer_transaction();
        try{foreach($tables as $table=>$column){if($column==='*')$locked=$wpdb->query($wpdb->prepare('SELECT * FROM %i FOR UPDATE',$table));else $locked=$wpdb->query($wpdb->prepare('SELECT %i FROM %i ORDER BY %i FOR UPDATE',$column,$table,$column));if($locked===false)throw new \RuntimeException('Cannot lock resources.');}self::clearCaches();$result=$operation();if($wpdb->query('COMMIT')===false)throw new \RuntimeException('Cannot commit edit.');return $result;}
        catch(\Throwable $e){$rolledBack=$wpdb->query('ROLLBACK')!==false;GuardedSave::outer_transaction_failed();self::clearCaches();throw $rolledBack?$e:new \RuntimeException($e->getMessage().' The ROLLBACK also failed, so the outcome of this edit is UNCERTAIN: reload the page and reconcile it before retrying; nothing was reported as saved.',0,$e);}finally{self::$transactionDepth--;GuardedSave::leave_outer_transaction();self::clearCaches();}
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    public static function apply(array $body): array
    {
        $p=self::policy();self::promotionWrite($p);self::keys($body,['plan_id']);return self::transaction(static function()use($body,$p):array{
            $row=self::token('plan',$body['plan_id']??null,$p);if($row['create']&&self::logicalPage($row['create']['logical_id']))throw new \RuntimeException('Logical page was concurrently created.');if($row['status']!=='prepared')throw new \RuntimeException('Edit ticket already consumed.');self::fresh($row,$p);self::verifyCounts($p,$row);$preserved=PromotionPreservation::capture($p,$row);$before=$row['before'];$id=$before['post_id'];$created=$row['create']!==null||$row['preview'];$guard=$id&&!$created?(new ProjectConfiguration($p,$id))->protected_state($row['changed'],$row['content_changed']):null;
            $preReceipt=null;$makeOffer=static function()use(&$id,$row,$p):array{return GenerationReceipt::offer($id,$row['markup'],'targeted-edit',['links'=>$row['links'],'logical_page'=>$row['create']['logical_id']??null,'media_mapping'=>$p['media'],'operation'=>$row['operation']]);};
            if($created){
                $id=wp_insert_post(wp_slash(['post_type'=>$row['create']['post_type']??$before['post']['post_type'],'post_status'=>$row['promotion']['post_status']??'draft','post_title'=>$row['create']['title']??$before['post']['post_title'],'post_content'=>$row['markup']]),true);
                if(is_wp_error($id)||!$id)throw new \RuntimeException('Cannot create draft.');update_post_meta($id,'_taipb_edit_owner',self::identity($p));update_post_meta($id,'_taipb_source_post',$before['post_id']);if($row['create'])update_post_meta($id,'_taipb_logical_page',constant('TAIPB_DISPOSABLE_JOB').':'.$row['create']['logical_id']);
            }elseif($row['content_changed']){
                // A pending development handoff: approve and enroll BEFORE the write, so GuardedSave recognises this save as the application of that receipt and checks the
                // stored content under the row lock before it is replaced. (Enrolling after the write could only ever see content the write had already changed.)
                if(is_string($row['handoff_tree_sha256']??null)&&trim($row['markup'])!==''){HandoffWorkflow::current()->assert_tree_approved((int)$before['post_id'],$row['handoff_tree_sha256']);$preReceipt=HandoffWorkflow::current()->with_markup_authorised($row['markup'],$makeOffer);}
                wp_save_post_revision($id);$result=wp_update_post(wp_slash(['ID'=>$id,'edit_date'=>true,'post_content'=>$row['markup'],'post_status'=>$row['promotion']['post_status']??$before['post']['post_status']]),true);if(is_wp_error($result)||!$result)throw new \RuntimeException('Cannot save draft.');
            }
            if($created){$row['created']=true;$row['applied_post']=$id;}
            if($id){$allowed=get_allowed_block_types(new \WP_Block_Editor_Context(['post'=>get_post($id)]));foreach(StructureContract::markup_blocks($row['markup'])as $name)if($allowed!==true&&(!is_array($allowed)||!in_array($name,$allowed,true)))throw new \RuntimeException('A block is unavailable in the actual candidate editor context.');}
            $cfg=new ProjectConfiguration($p,$id);$changed=array_fill_keys($row['changed'],true);
            foreach($row['states']as $key=>$state)if(isset($changed[$key])||($created&&$state['scope']==='post'))$cfg->write($key,$state);
            if($id&&($created||$row['content_changed'])){update_post_meta($id,self::LINKS,$row['links']);if(trim($row['markup'])!==''){if($preReceipt===null&&is_string($row['handoff_tree_sha256']??null))HandoffWorkflow::current()->assert_tree_approved((int)$before['post_id'],$row['handoff_tree_sha256']);$receipt=$preReceipt??(is_string($row['handoff_tree_sha256']??null)?HandoffWorkflow::current()->with_markup_authorised($row['markup'],$makeOffer):$makeOffer());if(!GenerationReceipt::apply($id,$receipt['id']))throw new \RuntimeException('Saved edit failed actual receipt enrollment.');}}
            self::recordConfigReferences($p,$row+['created'=>$created],$body['plan_id'],(int)$id);
            $after=self::state($id,array_keys($row['states']),$p);
            foreach($row['states']as $key=>$wanted){$a=$after['resources'][$key];if($a['present']!==$wanted['present']||($wanted['present']&&$a['value']!==$wanted['value']))throw new \RuntimeException('Native API did not preserve intended typed state for '.esc_html($key).'.');}
            if($id&&($created||$row['content_changed'])&&$after['post']['post_status']!==($row['promotion']['post_status']??($created?'draft':$before['post']['post_status'])))throw new \RuntimeException('A native hook changed the candidate status.');
            if($id&&$after['post']['post_content']!==$row['markup'])throw new \RuntimeException('Native save changed the proposed content.');
            if($guard!==null&&$guard!==(new ProjectConfiguration($p,$id))->protected_state($row['changed'],$row['content_changed']))throw new \RuntimeException('A native hook changed protected data outside the approved edit.');
            if($row['preview']&&VerificationRun::post_fingerprint($before['post_id'])!==$before['post_fingerprint'])throw new \RuntimeException('A native hook changed the preview source.');
            self::verifyCounts($p,$row);if(!PromotionPreservation::same($preserved,PromotionPreservation::capture($p,$row)))throw new \RuntimeException('Native hook changed unrelated destination data.');
            $row['status']='applied';$row['applied_post']=$id;$row['created']=$created;$row['after']=$after;self::savePlan($body['plan_id'],$row);
            return ['status'=>'applied','post_id'=>$id,'draft'=>$id?get_post_status($id)==='draft':null,'source_post_id'=>$before['post_id'],'created_preview'=>(bool)$row['preview'],'logical_page_mapping'=>$row['create']?[$row['create']['logical_id']=>$id]:[],'media_mapping'=>$p['media'],'recovery_id'=>$body['plan_id'],'build_owed'=>true,'verification'=>'pending'];
        });
    }
    public static function status(array $body): array {$p=self::policy();self::keys($body,['plan_id']);$row=self::token('plan',$body['plan_id']??null,$p);return ['status'=>$row['status'],'post_id'=>$row['applied_post']??$row['before']['post_id'],'recovery_id'=>$body['plan_id'],'build_owed'=>true,'verification'=>'pending'];}
    public static function recover(array $body): array
    {
        $p=self::policy();self::promotionWrite($p);self::keys($body,['plan_id']);return self::transaction(static function()use($p,$body):array{
            $row=self::token('plan',$body['plan_id']??null,$p);if($row['status']!=='applied')throw new \RuntimeException('Only an applied edit can be recovered.');
            self::verifyCounts($p,$row);$preserved=PromotionPreservation::capture($p,$row);$now=self::state($row['applied_post'],array_keys($row['states']),$p);$expected=$row['after'];unset($now['post_fingerprint'],$expected['post_fingerprint']);if(ScopedContent::hash($now)!==ScopedContent::hash($expected))throw new \RuntimeException('Later manual edits prevent recovery; prepare a new reviewed plan.');
            $cfg=new ProjectConfiguration($p,$row['applied_post']);$guard=$row['created']?null:$cfg->protected_state($row['changed'],$row['content_changed']);foreach($row['changed']as $key)if(!$row['created']||$row['before']['resources'][$key]['scope']==='site')$cfg->write($key,$row['before']['resources'][$key]);
            if($row['created']){if(!wp_delete_post($row['applied_post'],true))throw new \RuntimeException('Cannot remove created draft.');}
            elseif($row['before']['post']&&$row['content_changed']){
                $b=$row['before']['post'];$result=wp_update_post(wp_slash(['ID'=>$row['applied_post'],'edit_date'=>true,'post_content'=>$b['post_content'],'post_status'=>$b['post_status'],'post_title'=>$b['post_title']]),true);if(is_wp_error($result)||!$result)throw new \RuntimeException('Cannot recover draft.');$links=$row['before']['links'];if($links['present'])update_post_meta($row['applied_post'],self::LINKS,wp_slash($links['value']));else delete_post_meta($row['applied_post'],self::LINKS);$generation=$row['before']['generation'];if($generation['present'])update_post_meta($row['applied_post'],GenerationReceipt::STATE,wp_slash($generation['value']));else delete_post_meta($row['applied_post'],GenerationReceipt::STATE);CheckQueue::mark_generated($row['applied_post']);
            }
            if($guard!==null&&$guard!==(new ProjectConfiguration($p,$row['applied_post']))->protected_state($row['changed'],$row['content_changed']))throw new \RuntimeException('Recovery hook changed data outside its approved scope.');
            if(!$row['created']){$restored=self::state($row['applied_post'],array_keys($row['before']['resources']),$p);$wanted=$row['before'];unset($restored['post_fingerprint'],$wanted['post_fingerprint']);if(ScopedContent::hash($restored)!==ScopedContent::hash($wanted))throw new \RuntimeException('Native recovery did not restore the captured state.');}
            elseif(get_post($row['applied_post']))throw new \RuntimeException('Created draft remains after recovery.');
            self::verifyCounts($p,$row);if(!PromotionPreservation::same($preserved,PromotionPreservation::capture($p,$row)))throw new \RuntimeException('Recovery changed unrelated destination data.');
            self::settleConfigReferences($row,$body['plan_id']);
            $row['status']='recovered';self::savePlan($body['plan_id'],$row);return ['status'=>'recovered','build_owed'=>true,'verification'=>'pending'];
        });
    }
}
