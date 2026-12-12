<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Read-only, isolated snapshot of actual registries and actual Twig resolution; never a disk block scan. */
final class ProjectCatalogueRuntime
{
    private array $roots;
    private array $owners = [];
    private int $files = 0;

    public function __construct()
    {
        $this->roots = ['wordpress'=>rtrim((string) realpath(ABSPATH), '/'), 'framework'=>rtrim((string) realpath(\Timberland\Framework\Framework::packagePath('')), '/')];
        $this->owners[] = ['path'=>$this->roots['framework'],'tier'=>'framework','id'=>'framework'];
        $this->owners[] = ['path'=>realpath(get_template_directory()),'tier'=>'parent','id'=>get_template()];
        if (get_stylesheet() !== get_template()) { $this->owners[] = ['path'=>realpath(get_stylesheet_directory()),'tier'=>'child','id'=>get_stylesheet()]; }
        $plugins = array_unique(array_merge((array) get_option('active_plugins', []), array_keys((array) get_site_option('active_sitewide_plugins', []))));
        foreach ($plugins as $file) {
            $path = realpath(WP_PLUGIN_DIR . '/' . $file);
            if ($path) { $this->owners[] = ['path'=>dirname($file)==='.' ? $path : dirname($path),'tier'=>'plugin','id'=>$file]; }
        }
        foreach (wp_get_mu_plugins() as $file) { $this->owners[] = ['path'=>realpath($file),'tier'=>'mu-plugin','id'=>basename($file)]; }
        usort($this->owners, static fn($a,$b)=>strlen((string) $b['path'])<=>strlen((string) $a['path']));
    }

    /** Provisioned source roots the snapshot's source references are relative to. */
    public function roots(): array
    {
        return $this->roots;
    }

    public function source(string $file): ?array
    {
        $real = realpath($file);
        if (!$real || !is_file($real)) { return null; }
        $owner = null;
        foreach ($this->owners as $candidate) {
            if ($candidate['path'] && ($real === $candidate['path'] || str_starts_with($real, $candidate['path'].'/'))) { $owner=$candidate; break; }
        }
        foreach ($this->roots as $role=>$root) {
            if (str_starts_with($real, $root.'/')) {
                $hash=hash_file('sha256',$real);
                if($hash===false)throw new \RuntimeException('Cannot hash catalogue source.');
                return ['root'=>$role,'path'=>substr($real,strlen($root)+1),'sha256'=>$hash,
                    'owner'=>$owner ? ['tier'=>$owner['tier'],'id'=>$owner['id']] : ['tier'=>'unattributed','id'=>null],
                    'component_path'=>$owner ? ltrim(substr($real,strlen($owner['path'])),'/') : null];
            }
        }
        throw new \RuntimeException('A catalogue source is outside the provisioned project roots.');
    }

    /** @return list<string> */
    private function twigFiles(string $path): array
    {
        if (!is_dir($path)) { return []; }
        $out=[];
        $iterator=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path,\FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (++$this->files>20000) { throw new \RuntimeException('Project template catalogue exceeds its traversal bound.'); }
            if ($file->isLink()) { throw new \RuntimeException('Template symlinks need an explicitly resolved loader root.'); }
            if ($file->isFile() && str_ends_with($file->getFilename(),'.twig')) { $out[]=$file->getPathname(); }
        }
        sort($out); return $out;
    }

    public function capture(int $postId=0): array
    {
        VerificationRun::require_isolation();
        if ($postId && !current_user_can('edit_post',$postId)) { throw new \RuntimeException('Cannot catalogue this editor context.'); }
        $manifest=Plugin::get_manifest_store()->get();
        $context=new \WP_Block_Editor_Context(['post'=>$postId ? get_post($postId) : null]);
        $allowed=get_allowed_block_types($context);
        $blocks=[];
        foreach (\WP_Block_Type_Registry::get_instance()->get_all_registered() as $name=>$type) {
            $definition=$manifest['blocks'][$name]??[];
            $descriptor=function_exists('acf_get_block_type') ? acf_get_block_type($name) : false;
            $source=$descriptor && !empty($descriptor['path']) ? $this->source($descriptor['path'].'/block.json') : null;
            $template=$descriptor && !empty($descriptor['path']) ? $this->source(\Timberland\Framework\Blocks::template_path($descriptor)) : null;
            $blocks[$name]=['id'=>'block:'.$name,'name'=>$name,'title'=>(string)$type->title,'description'=>(string)$type->description,
                'keywords'=>(array)$type->keywords,'allowed_in_context'=>$allowed===true || (is_array($allowed)&&in_array($name,$allowed,true)),
                'inserter'=>($type->supports['inserter']??true)!==false,'parent'=>(array)($type->parent??[]),'ancestor'=>(array)($type->ancestor??[]),
                'allowed_blocks'=>(array)($type->allowed_blocks??[]),'generation_supported'=>isset($manifest['blocks'][$name]),
                'guidance'=>$definition['usage_notes']??null,'configuration'=>$definition['configuration']??null,
                'field_count'=>$definition['field_count']??null,'source'=>$source,'template'=>$template];
        }
        ksort($blocks);
        $registered=[];
        $index=\Timberland\Framework\BlockPatternIndex::collect();
        foreach ($index['patterns'] as $pattern) {
            $raw=\WP_Block_Patterns_Registry::get_instance()->get_registered($pattern['name']);
            $pattern['inserter']=($raw['inserter']??true)!==false;
            $pattern['id']='registered-pattern:'.$pattern['name'];
            $pattern['content_sha256']=hash('sha256',(string)($raw['content']??''));
            $pattern['source_file']=!empty($raw['filePath']) ? $this->source($raw['filePath']) : null;
            $registered[]=$pattern;
        }
        $synced=[];$userPatterns=[];
        $posts=get_posts(['post_type'=>'wp_block','post_status'=>['publish','private'],'posts_per_page'=>501,'orderby'=>'ID','order'=>'ASC']);
        if(count($posts)>500)throw new \RuntimeException('Synced catalogue requires a narrower scope or pagination.');
        foreach($posts as $post) {
            if (!current_user_can('read_post',$post->ID)) { continue; }
            $unsynced=get_post_meta($post->ID,'wp_pattern_sync_status',true)==='unsynced';
            $entry=['id'=>($unsynced?'user-pattern:':'synced:').$post->ID,'post_id'=>$post->ID,'title'=>$post->post_title,'content_sha256'=>hash('sha256',$post->post_content),
                'blocks_used'=>StructureContract::markup_blocks($post->post_content),'guidance'=>get_post_meta($post->ID,'taipb_usage_notes',true)?:null,'sync_status'=>$unsynced?'unsynced':'synced'];
            if($unsynced)$userPatterns[]=$entry;else $synced[]=$entry;
        }
        $loader=(new \Timber\Loader())->get_twig()->getLoader();
        if(!$loader instanceof \Twig\Loader\FilesystemLoader)throw new \RuntimeException('A non-filesystem Twig loader needs an explicit project adapter.');
        $patterns=[];$consumers=[];
        foreach (['protons','atoms','molecules','organisms','templates','pages'] as $namespace) {
            if (!in_array($namespace,$loader->getNamespaces(),true)) { continue; }
            $names=[];
            foreach ($loader->getPaths($namespace) as $path) {
                foreach ($this->twigFiles($path) as $file) {
                    if(str_ends_with($file,'.tpl.twig')) { $names[substr($file,strlen(rtrim($path,'/'))+1)]=true; }
                }
            }
            ksort($names);
            foreach(array_keys($names) as $relative) {
                $virtual='@'.$namespace.'/'.$relative;
                $winner=$loader->getSourceContext($virtual)->getPath();
                $candidates=[];
                foreach($loader->getPaths($namespace) as $path) {
                    if(is_file($path.'/'.$relative)) { $candidates[]=$this->source($path.'/'.$relative); }
                }
                $patterns[]=['id'=>'twig:'.$virtual,'virtual'=>$virtual,'source'=>$this->source($winner),'candidates'=>$candidates];
            }
        }
        // Only genuine component template roots, never ABSPATH/uploads/vendor fallback roots.
        foreach($loader->getPaths() as $path) {
            if(!str_ends_with(rtrim($path,'/'),'/src/templates')) { continue; }
            foreach($this->twigFiles($path) as $file) {
                $relative=substr($file,strlen(rtrim($path,'/'))+1);
                if(isset($consumers[$relative])) { continue; }
                $winner=$loader->getSourceContext($relative)->getPath();
                $consumers[$relative]=['id'=>'template:'.$relative,'source'=>$this->source($winner)];
            }
        }
        // Block templates may be rendered by absolute path rather than by the Twig root chain.
        foreach($blocks as $name=>$block) {
            if($block['template']) { $consumers['block:'.$name]=['id'=>'block:'.$name,'source'=>$block['template']]; }
        }
        $guidance=[];
        foreach($this->owners as $owner) {
            if($owner['path']&&is_file($owner['path'].'/.claude/pattern-index.json')) { $guidance[]=$this->source($owner['path'].'/.claude/pattern-index.json'); }
        }
        $snapshot=['version'=>'1.0.0','project'=>['job_id'=>constant('TAIPB_DISPOSABLE_JOB'),'parent'=>get_template(),'child'=>get_stylesheet(),
            'post_id'=>$postId,'blog_id'=>get_current_blog_id(),'active_plugins'=>(array)get_option('active_plugins',[]),'network_plugins'=>array_keys((array)get_site_option('active_sitewide_plugins',[]))],
            'editor'=>['blocks'=>$blocks,'registered_patterns'=>$registered,'synced_patterns'=>$synced,'user_patterns'=>$userPatterns],
            'developer'=>['patterns'=>$patterns,'consumers'=>array_values($consumers),'guidance_sources'=>$guidance],
            'limitations'=>['Imperative registrations without source metadata remain unattributed.','Developer references are not editor-placeable blocks.']];
        return $snapshot;
    }
}
