<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Bind design, catalogue, candidate review and work into a non-executable development packet. */
final class DevelopmentHandoff
{
    /**
     * Port of lodash kebabCase for printable ASCII (the generator's normaliser); parity with the real
     * generator is proven by tests/fixtures/template-slug-contract.json, produced by RUNNING templategen.
     */
    private static function kebab(string $text): string
    {
        if(preg_match('/[^\x20-\x7e]/',$text))throw new \RuntimeException('Use an ASCII template name or slug for this handoff.');
        $text=str_replace("'",'',$text);preg_match_all('/[A-Z]?[a-z]+|[A-Z]+(?![a-z])|[0-9]*(?:1ST|2ND|3RD|(?![123])[0-9]TH)(?=\b|[a-z_])|[0-9]*(?:1st|2nd|3rd|(?![123])[0-9]th)(?=\b|[A-Z_])|[0-9]+/',$text,$words);
        return strtolower(implode('-',$words[0]));
    }
    /** templategen: kebabCase(pageTemplateName.trim().toLowerCase()) -> page-template-{slug}.php. */
    public static function templateSlug(string $display): string
    {
        return self::kebab(strtolower(trim($display)));
    }
    /** templategen pageSlug filter: kebabCase(s.trim()) -> page-{slug}.php. */
    public static function pageSlug(string $raw): string
    {
        return self::kebab(trim($raw));
    }
    /** templategen cptSlug filter: trim, lowercase, whitespace to dashes; then must match [a-z0-9-]+. */
    public static function cptSlug(string $raw): string
    {
        if(preg_match('/[^\x20-\x7e]/',$raw))throw new \RuntimeException('Use an ASCII template name or slug for this handoff.');
        $slug=preg_replace('/\s+/','-',strtolower(trim($raw)));
        return preg_match('/^[a-z0-9-]+$/D',$slug)?$slug:'';
    }
    public static function create(array $spec,string $specHash,array $catalogue,string $catalogueHash,array $matching,string $matchingHash,array $work,array $review,string $workHash,array $allowedTiers=['child']): array
    {
        DesignSpecification::validate($spec);DesignSpecification::bounded($work);
        if(array_diff($allowedTiers,['child','parent','plugin','framework']))throw new \RuntimeException('Unknown externally allowed development tier.');
        if(($spec['version']??'')!==DesignSpecification::VERSION||($spec['authorization']??'')!=='none'||!isset($spec['regions'],$spec['source']['kind']))throw new \RuntimeException('Unsupported design specification.');
        foreach([$specHash,$catalogueHash,$matchingHash,$workHash]as $hash)if(!preg_match('/^[a-f0-9]{64}$/D',$hash))throw new \RuntimeException('Invalid input document binding.');
        if(array_diff(array_keys($review),['design_sha256','catalogue_sha256','matching_sha256','work_sha256','accepted_deviation_ids','reviewed_region_ids'])||($review['design_sha256']??'')!==$specHash||($review['catalogue_sha256']??'')!==$catalogueHash||($review['matching_sha256']??'')!==$matchingHash||($review['work_sha256']??'')!==$workHash)throw new \RuntimeException('External review does not bind the exact input documents.');
        $plan=MatchingPlan::create($catalogue,$catalogueHash,$matching,$allowedTiers);
        if($plan['scope']!==$spec['scope'])throw new \RuntimeException('Design and matching scopes differ.');
        $regions=array_column($spec['regions'],null,'id');$decisions=array_column($plan['regions'],null,'id');
        if(array_diff(array_keys($decisions),array_keys($regions))||array_diff(array_keys($regions),array_keys($decisions)))throw new \RuntimeException('Matching decisions name an unknown design region.');
        $reviewed=$review['reviewed_region_ids']??[];
        if(!is_array($reviewed)||!array_is_list($reviewed)||array_diff(array_keys($decisions),$reviewed)||array_diff($reviewed,array_keys($regions)))throw new \RuntimeException('Every matched region needs an external review entry.');
        $accepted=$review['accepted_deviation_ids']??[];$deviations=array_column($spec['annotations']['deviations']??[],null,'id');
        if(!is_array($accepted)||!array_is_list($accepted)||array_diff($accepted,array_keys($deviations)))throw new \RuntimeException('Unknown accepted deviation.');
        if(array_diff(array_keys($work),['items'])||!is_array($work['items']??null)||!array_is_list($work['items'])||count($work['items'])>100)throw new \RuntimeException('Work must be a bounded item list; it cannot contain commands or authority.');
        $entries=MatchingPlan::entries($catalogue);$items=[];$covered=[];$names=[];
        foreach($work['items']as $item) {
            if(!is_array($item)||array_diff(array_keys($item),['region_id','kind','name','tier','level','composes','requirements','consumer_id','additional_region_ids','extends_id','depends_on','template_options','owner_id']))throw new \RuntimeException('Unknown development work fields.');
            $region=$item['region_id']??'';$kind=$item['kind']??'';$name=$item['name']??'';$tier=$item['tier']??'';
            if(!isset($decisions[$region])||!$decisions[$region]['requires_development']||!in_array($kind,['block','pattern','template'],true)||!is_string($name)||!preg_match('/^[a-z][a-z0-9-]{0,63}$/D',$name)||!in_array($tier,$allowedTiers,true)||$tier!==$decisions[$region]['development_tier'])throw new \RuntimeException('Work exceeds the reviewed development region, kind or owning tier.');
            if($tier==='child'&&($catalogue['project']['child']??null)===($catalogue['project']['parent']??null))throw new \RuntimeException('Child development requires an active child theme.');
            $owner=match($tier){'child'=>$catalogue['project']['child']??null,'parent'=>$catalogue['project']['parent']??null,'framework'=>'framework','plugin'=>$item['owner_id']??null,default=>throw new \RuntimeException('Unknown owning tier.')};
            if(!is_string($owner)||$owner===''||(isset($item['owner_id'])&&$item['owner_id']!==$owner))throw new \RuntimeException('Work lacks the actual owning component identity.');
            if($tier==='plugin'&&!in_array($owner,array_merge($catalogue['project']['active_plugins']??[],$catalogue['project']['network_plugins']??[]),true))throw new \RuntimeException('Plugin owner is not active in this project.');
            $identity=$tier.':'.$kind.':'.$name;if(isset($names[$identity]))throw new \RuntimeException('Duplicate development artifact.');$dependencies=$item['depends_on']??[];
            if(!is_array($dependencies)||!array_is_list($dependencies))throw new \RuntimeException('Work dependencies must be an explicit list.');
            foreach($dependencies as $dependency)if(!is_string($dependency)||!isset($names[$dependency]))throw new \RuntimeException('Work dependencies must precede their consumers; unknown/cyclic dependencies are refused.');
            $names[$identity]=true;
            if(!is_array($item['composes']??null)||!array_is_list($item['composes'])||!is_array($item['requirements']??null)||!array_is_list($item['requirements'])||!$item['requirements'])throw new \RuntimeException('Work needs composition and concrete requirements.');
            foreach($item['composes']as $id)if(!is_string($id)||!isset($entries[$id])||$entries[$id]['surface']!=='developer'||!in_array($id,array_column($decisions[$region]['considered'],'id'),true))throw new \RuntimeException('Composition must name real developer patterns.');
            foreach($item['requirements']as $text)if(!is_string($text)||trim($text)==='')throw new \RuntimeException('Empty development requirement.');
            $inherit=[];
            if(isset($item['extends_id'])) {
                $extends=$item['extends_id'];
                if(!is_string($extends)||!isset($entries[$extends])||$entries[$extends]['surface']!=='developer'||!in_array($extends,array_column($decisions[$region]['considered'],'id'),true))throw new \RuntimeException('An override must identify its reviewed upstream pattern.');
                $inherit=$entries[$extends]['behaviour']['source_assets']??[];
            }
            $args=['--non-interactive','--name='.$name];
            if($kind==='template') {
                $options=$item['template_options']??[];
                $keys=['mode','pageType','baseTemplate','pageSlug','pageTemplateName','pageScss','cptSlug','cptSingle','cptArchive','cptScss','overrideType','overrideSubdir','overrideFile'];
                if(!is_array($options)||array_diff(array_keys($options),$keys)||!in_array($options['mode']??'',['page','cpt','override'],true))throw new \RuntimeException('Template work needs explicit supported generator answers.');
                $required=match($options['mode']){'page'=>array_merge(['pageType'],match($options['pageType']??''){'base'=>['baseTemplate'],'page-template'=>['pageTemplateName'],'page-slug'=>['pageSlug'],default=>throw new \RuntimeException('Unsupported page template mode.')}),'cpt'=>['cptSlug'],'override'=>array_merge(['overrideType','overrideFile'],($options['overrideType']??'')==='partial'?['overrideSubdir']:[])};
                foreach($required as $key)if(!isset($options[$key])||$options[$key]==='')throw new \RuntimeException('Incomplete template generator answers.');
                if(($options['pageType']??'')==='page-template'&&self::templateSlug((string)($options['pageTemplateName']??''))!==$name)throw new \RuntimeException('Page template display name differs from the work artifact name.');
                $targets=['baseTemplate'=>static fn($v)=>$v,'pageSlug'=>[self::class,'pageSlug'],'cptSlug'=>[self::class,'cptSlug']];
                foreach($targets as $key=>$normalise)if(isset($options[$key])&&(!is_string($options[$key])||$normalise($options[$key])!==$name))throw new \RuntimeException('Template generator target differs from the work artifact name.');
                if(isset($options['overrideFile'])&&pathinfo($options['overrideFile'],PATHINFO_FILENAME)!==$name)throw new \RuntimeException('Template override target differs from the work artifact name.');
                $args=['--non-interactive'];
                foreach($options as $key=>$value){
                    if(!is_bool($value)&&(!is_string($value)||strlen($value)>120||str_contains($value,"\0")||str_contains($value,'\\')||str_starts_with($value,'/')||in_array('..',explode('/',$value),true)))throw new \RuntimeException('Invalid template generator value.');
                    $args[]='--'.$key.'='.(is_bool($value)?($value?'true':'false'):$value);
                }
            }
            if($kind==='pattern') {
                if(!in_array($item['level']??'',['01-atoms','02-molecules','03-organisms'],true))throw new \RuntimeException('An explicit component pattern level is required.');
                $args[]='--pattern-type='.$item['level'];$args[]='--pattern-sub-type=./';
            }
            if($kind==='template'&&!isset($item['consumer_id']))throw new \RuntimeException('Template work must name its actual catalogue consumer/dispatch context.');
            if(isset($item['consumer_id'])&&!in_array($item['consumer_id'],array_column($catalogue['developer']['consumers'],'id'),true))throw new \RuntimeException('Unknown template consumer.');
            $gates=['artifact:check','schema-and-contract','production-build-in-owning-tier','consuming-parent-assembly-build','actual-registration-and-field-contract','actual-consumer-render','functional-and-states','accessibility','content-specific-performance','visual-reference-comparison','fresh-catalogue-and-rematch'];
            $items[]=$item+['owner_id'=>$owner,'generator'=>['script'=>'new:'.$kind,'argv'=>$args,'cwd'=>'provisioner-mapped-owning-tier','tier_selection'=>'Resolve actual ancestry with the existing generator; do not use the framework package script for project output.'],
                'acf_group_title_prefixes'=>FieldKeyMap::group_title_prefixes(),'upstream_entry_assets_to_preserve'=>$inherit,'planned_dependencies'=>$dependencies,'required_artifacts'=>$kind==='block'?['twig','acf-fields','block-registration','documentation','schema','scss','asset-entry-or-explicit-inheritance','fixture']:($kind==='pattern'?['twig','documentation','schema','scss','asset-entry-preserving-inherited-behaviour','storybook-story']:['php-dispatch','twig','documentation','schema-or-explicit-not-applicable','assets-or-explicit-inheritance']),
                'required_gates'=>$gates,'verification'=>'not-run'];$covered[$region]=true;
            if(isset($item['additional_region_ids'])&&(!is_array($item['additional_region_ids'])||!array_is_list($item['additional_region_ids'])))throw new \RuntimeException('Additional region coverage must be a list.');
            foreach($item['additional_region_ids']??[]as $related){
                if(!is_string($related)||!isset($decisions[$related])||!$decisions[$related]['requires_development']||$decisions[$related]['development_tier']!==$tier)throw new \RuntimeException('Additional work coverage must name a reviewed region in the same tier.');$covered[$related]=true;
            }
        }
        foreach($decisions as $id=>$decision)if($decision['requires_development']&&!isset($covered[$id]))throw new \RuntimeException('A development gap has no work item.');
        return ['version'=>'1.0.0','design_sha256'=>$specHash,'catalogue_sha256'=>$catalogueHash,'matching_sha256'=>$matchingHash,'work_sha256'=>$workHash,'input_documents'=>['design'=>$specHash,'catalogue'=>$catalogueHash,'matching'=>$matchingHash,'work'=>$workHash],'region_requirements'=>$plan['regions'],'project'=>$catalogue['project'],'scope'=>$spec['scope'],
            'design_evidence'=>['source'=>$spec['source']['evidence'],'regions'=>array_column($spec['regions'],'facts_evidence','id')],'review_provenance'=>'externally supplied review record; not a signed grant','accepted_deviations'=>array_values(array_intersect_key($deviations,array_flip($accepted))),
            'unresolved'=>['uncertainties'=>$spec['annotations']['uncertainties']??[],'missing_assets'=>$spec['annotations']['missing_assets']??[],'inferences'=>$spec['annotations']['inferences']??[]],
            'items'=>$items,'authorization'=>'none','status'=>'development-handoff','execution'=>'requires a separately verified workspace grant; this packet executes nothing',
            'after_development'=>['Build all new dynamic classes and content/configuration selections.','Capture the actual registered field/template/artifact provenance.','Recapture the runtime catalogue and rematch before assembly; this packet cannot certify its own output.','Run actual reference, keyboard/state, asset/font/icon and performance checks; do not manufacture a baseline or relax a budget.']];
    }
}
