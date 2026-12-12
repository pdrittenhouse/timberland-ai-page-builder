<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Block-tree edits with container-bound durable identities and untouched-sibling preservation. */
final class ScopedContent
{
    public const ID = 'taipbId';
    /** Exception code of every refusal caused by a human lock. No override exists; a human removes the lock in the editor. */
    public const LOCK_REFUSED = 4101;
    /** templateLock values that forbid inserting and removing children. */
    private const INSERT_LOCKS = ['all', 'insert', 'contentOnly'];

    public static function hash(array $value): string { return hash('sha256', serialize($value)); }

    public static function index(array $blocks): array
    {
        $rows=[];$seen=[];
        $visit=static function(array $nodes,array $path=[])use(&$visit,&$rows,&$seen):void {
            foreach($nodes as $i=>$block) {
                $at=[...$path,$i];$id=$block['attrs']['metadata'][self::ID]??null;
                if($id!==null) {
                    if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||isset($seen[$id]))throw new \RuntimeException('Invalid or duplicated durable block identity.');
                    $seen[$id]=true;
                }
                if($block['blockName'])$rows[]=['id'=>$id,'path'=>$at,'block'=>$block['blockName'],'tree_sha256'=>self::hash($block),'identity'=>$id?'durable':'requires-explicit-adoption'];
                $visit($block['innerBlocks']??[],$at);
            }
        };
        $visit($blocks);return $rows;
    }

    /** Only for newly assembled markup, never silently stamp an existing page. */
    public static function generated(string $markup): array
    {
        StructureContract::markup_blocks($markup);$blocks=parse_blocks($markup);
        $walk=static function(array &$nodes)use(&$walk):void {
            foreach($nodes as &$node){if($node['blockName'])$node['attrs']['metadata'][self::ID]=bin2hex(random_bytes(16));$walk($node['innerBlocks']);}
        };
        $walk($blocks);return $blocks;
    }

    public static function edit(array $blocks,array $operation,array $replacement=[]): array
    {
        if(array_diff(array_keys($operation),['op','target_id','expected_tree_sha256','path','block_tree']))throw new \RuntimeException('Unknown scoped content operation fields.');
        $op=$operation['op']??'';
        if(!in_array($op,['identify','replace','update','append','insert-before','insert-after','replace-page','append-page'],true))throw new \RuntimeException('Unsupported content operation.');
        $index=self::index($blocks);
        if($op==='replace-page'){self::assertNoRemoveLocks($blocks,'The page contains a block locked against removal; replacing the page would remove it.');return $replacement;}
        if($op==='append-page')return array_merge($blocks,$replacement);
        $path=null;
        foreach($index as $row) {
            if(($op==='identify'&&($operation['path']??null)===$row['path'])||($op!=='identify'&&$row['id']!==null&&$row['id']===($operation['target_id']??null))) {
                if(($operation['expected_tree_sha256']??'')!==$row['tree_sha256'])throw new \RuntimeException('Selected block tree changed.');
                $path=$row['path'];break;
            }
        }
        if($path===null)throw new \RuntimeException('Missing durable target in this post. Legacy blocks require explicit adoption.');
        self::assertLocksAllow($blocks,$path,$op,$replacement);
        $mutate=static function(array &$nodes,array $at)use(&$mutate,$op,$replacement):void {
            $i=array_shift($at);
            if($at){
                $parent=&$nodes[$i];$before=count($parent['innerBlocks']);$mutate($parent['innerBlocks'],$at);
                $delta=count($parent['innerBlocks'])-$before;
                if($delta)self::slots($parent,(int)$at[0],$delta,$op);
                return;
            }
            $target=&$nodes[$i];
            if($op==='identify') {
                if(isset($target['attrs']['metadata'][self::ID]))throw new \RuntimeException('Target already has an identity.');
                $target['attrs']['metadata'][self::ID]=bin2hex(random_bytes(16));return;
            }
            if(!$replacement)throw new \RuntimeException('Content operations require nonempty assembled blocks.');
            if($op==='append') {
                $old=count($target['innerBlocks']);
                if(!$old&&trim(implode('',array_filter($target['innerContent'],'is_string')))!=='')throw new \RuntimeException('Cannot infer insertion inside static HTML. Use an existing child anchor.');
                array_push($target['innerBlocks'],...$replacement);
                $slot=count($target['innerContent']);
                if($old){$positions=array_keys($target['innerContent'],null,true);$slot=end($positions)+1;}
                array_splice($target['innerContent'],$slot,0,array_fill(0,count($replacement),null));return;
            }
            $insert=$replacement;
            if(in_array($op,['replace','update'],true)) {
                if($op==='update'&&(count($insert)!==1||$insert[0]['blockName']!==$target['blockName']))throw new \RuntimeException('An update preserves the selected block type; use replace for a structural change.');
                if($op==='update'&&!empty($target['innerBlocks'])){
                    if(!empty($insert[0]['innerBlocks']))throw new \RuntimeException('Use replace for explicit child structural changes.');
                    foreach(['innerBlocks','innerContent','innerHTML']as $key)$insert[0][$key]=$target[$key];
                }
                if($op==='update') {
                    // Omitted attributes are human settings, not a request to erase them.
                    $old=$target['attrs']??[];$new=$insert[0]['attrs']??[];
                    $new['metadata']=array_replace($old['metadata']??[],$new['metadata']??[]);
                    if(array_key_exists('mode',$old))$new['mode']=$old['mode'];
                    $insert[0]['attrs']=array_replace($old,$new);
                }
                $insert[0]['attrs']['metadata'][self::ID]=$target['attrs']['metadata'][self::ID];
                array_splice($nodes,$i,1,$insert);
            } else array_splice($nodes,$i+($op==='insert-after'?1:0),0,$insert);
        };
        $mutate($blocks,$path);self::index($blocks);return $blocks;
    }


    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- lockRefusal() takes only fixed internal reason strings and escapes them itself.
    private static function lockRefusal(string $why): \RuntimeException
    {
        return new \RuntimeException('Human block lock: '.esc_html($why),self::LOCK_REFUSED);
    }

    /** @var (callable(string):mixed)|null Test seam: resolves a block type's declared InnerBlocks lock without WordPress. */
    private static $declaredLockResolver=null;

    public static function useDeclaredLockResolver(?callable $resolver): void { self::$declaredLockResolver=$resolver; }

    /**
     * The InnerBlocks lock a block TYPE declares in its canonical machine-readable definition
     * (block.json supports.timberlandInnerBlocks.templateLock, read from the registered block type).
     * Only a value that forbids inserting/removing counts. Saved block markup can never loosen it.
     */
    public static function declaredLock(?string $blockName): ?string
    {
        if(!is_string($blockName)||$blockName==='')return null;
        if(self::$declaredLockResolver!==null)$value=(self::$declaredLockResolver)($blockName);
        elseif(class_exists('\\WP_Block_Type_Registry')){
            $registry=\WP_Block_Type_Registry::get_instance();
            $type=method_exists($registry,'get_registered')?$registry->get_registered($blockName):null;
            $supports=is_object($type)?($type->supports??null):null;$value=is_array($supports)?($supports['timberlandInnerBlocks']['templateLock']??null):null;
        } else $value=null;
        return is_string($value)&&in_array($value,self::INSERT_LOCKS,true)?$value:null;
    }

    /** The templateLock a block's children are under: the type's declared lock, else its own saved setting, else the nearest ancestor's. */
    private static function childLock(array $block,mixed $inherited): mixed
    {
        $declared=self::declaredLock($block['blockName']??null);
        if($declared!==null)return $declared;
        $own=$block['attrs']['templateLock']??null;
        return $own!==null?$own:$inherited;
    }

    private static function locksInserts(mixed $lock): bool
    {
        return is_string($lock)&&in_array($lock,self::INSERT_LOCKS,true);
    }

    /** Explicit lock.remove, else removal is forbidden by the inherited templateLock. */
    private static function removeLocked(array $block,mixed $inherited): bool
    {
        $lock=$block['attrs']['lock']??null;
        if(is_array($lock)&&array_key_exists('remove',$lock))return $lock['remove']===true;
        return self::locksInserts($inherited);
    }

    /** Any block in the subtrees that a destructive operation would drop together with its wrapper. */
    private static function assertNoRemoveLocks(array $nodes,string $why): void
    {
        foreach($nodes as $node){
            $lock=$node['attrs']['lock']??null;
            if(is_array($lock)&&($lock['remove']??false)===true)throw self::lockRefusal($why);
            self::assertNoRemoveLocks($node['innerBlocks']??[],$why);
        }
    }

    /** Child blocks that count structurally (whitespace freeform nodes carry no block name). */
    private static function structuralChildren(array $block): array
    {
        return array_values(array_filter($block['innerBlocks']??[],static fn($n)=>!empty($n['blockName'])));
    }

    /**
     * A same-type replacement may change content and attributes anywhere, but it must not add, remove or (where the lock forbids moving) reorder children of ANY container
     * whose lock applies, at every depth of the replaced subtree. The OLD tree decides which lock applies: a declared type lock first (a saved attribute cannot loosen it),
     * else the container's own saved templateLock (false unlocks it and its descendants), else the inherited one. The replaced block's own SAVED lock is not applied here
     * (a replace of that block is governed by its parent, as before); a nested saved lock is.
     * 'all' and 'contentOnly' forbid insertion, removal and reordering; 'insert' forbids insertion and removal but allows moving.
     */
    private static function assertReplacementStructure(array $old,array $new,mixed $inherited,bool $isTarget): void
    {
        $declared=self::declaredLock($old['blockName']??null);
        $own=$old['attrs']['templateLock']??null;
        $lock=$declared!==null?$declared:($isTarget?$inherited:($own!==null?$own:$inherited));
        $oldKids=self::structuralChildren($old);$newKids=self::structuralChildren($new);
        $names=static fn(array $nodes):array=>array_map(static fn($n)=>$n['blockName'],$nodes);
        if(self::locksInserts($lock)){
            $a=$names($oldKids);$b=$names($newKids);
            if($lock==='insert'){sort($a);sort($b);}
            if($a!==$b)throw self::lockRefusal(sprintf('the container %s is under the %s template lock (%s), so its child blocks cannot be added, removed%s.',(string)($old['blockName']??''),(string)$lock,$declared!==null?'declared by the block type':'saved on the block',$lock==='insert'?'':' or reordered'));
        }
        // pair children: by index while the order is fixed or the container is free, by k-th occurrence of the name when moving is allowed
        $seen=[];$pool=[];
        foreach($newKids as $k=>$n)$pool[$n['blockName']][]=$k;
        foreach($oldKids as $k=>$child){
            $name=$child['blockName'];
            if($lock==='insert'){$seen[$name]=($seen[$name]??-1)+1;$match=$pool[$name][$seen[$name]]??null;}
            else $match=(isset($newKids[$k])&&$newKids[$k]['blockName']===$name)?$k:null;
            if($match===null)continue;
            self::assertReplacementStructure($child,$newKids[$match],$lock,false);
        }
    }

    /** Runs before any mutation: a locked structure is refused, never rewritten. */
    private static function assertLocksAllow(array $blocks,array $path,string $op,array $replacement=[]): void
    {
        if($op==='identify'||$op==='update')return;
        $inherited=null;$nodes=$blocks;$parentLock=null;$target=null;
        foreach($path as $depth=>$i){
            $target=$nodes[$i];$parentLock=$inherited;
            if($depth<count($path)-1){$inherited=self::childLock($target,$inherited);$nodes=$target['innerBlocks']??[];}
        }
        $ownLock=self::childLock($target,$parentLock);
        if($op==='append'){
            if(self::locksInserts($ownLock))throw self::lockRefusal('the target block has a template lock that forbids inserting blocks.');
            return;
        }
        if(self::locksInserts($parentLock))throw self::lockRefusal('the containing block has a template lock that forbids inserting or removing blocks.');
        if($op==='replace'){
            if(self::removeLocked($target,$parentLock))throw self::lockRefusal('the selected block is locked against removal.');
            self::assertNoRemoveLocks($target['innerBlocks']??[],'the replaced subtree contains a block locked against removal.');
            if(count($replacement)===1&&($replacement[0]['blockName']??null)===($target['blockName']??null))self::assertReplacementStructure($target,$replacement[0],null,true);
        }
    }

    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

    /** Patch only the selected byte span. WordPress's own tokenizer supplies offsets. */
    public static function editMarkup(string $markup,array $operation,array $replacement=[]): string
    {
        $blocks=parse_blocks($markup);$out=self::edit($blocks,$operation,$replacement);$op=$operation['op'];
        $finish=static function(string $result)use($out):string{if(self::hash(parse_blocks($result))!==self::hash($out))throw new \RuntimeException('Surgical source edit differs from the reviewed parsed operation.');return $result;};
        if($op==='replace-page')return serialize_blocks($out);
        if($op==='append-page')return $markup.serialize_blocks($replacement);
        $selected=null;foreach(self::index($blocks)as $row)if(($op==='identify'&&$row['path']===($operation['path']??null))||($op!=='identify'&&$row['id']===($operation['target_id']??null))){$selected=$row;break;}
        if(!$selected)throw new \RuntimeException('Missing source span target.');
        $spans=self::sourceSpans($markup,$blocks);$key=implode('.',$selected['path']);$span=$spans[$key]??null;
        if(!$span)throw new \RuntimeException('Selected source span is ambiguous.');
        $begin=$span['start'];$end=$span['end'];
        if($op==='insert-before')return $finish(substr($markup,0,$begin).serialize_blocks($replacement).substr($markup,$begin));
        if($op==='insert-after')return $finish(substr($markup,0,$end).serialize_blocks($replacement).substr($markup,$end));
        if($op==='append'){
            $target=$blocks;foreach($selected['path']as $at){$node=$target[$at];$target=$node['innerBlocks'];}
            $position=$span['open_end'];
            if($node['innerBlocks']){$last=[...$selected['path'],count($node['innerBlocks'])-1];$position=$spans[implode('.',$last)]['end'];}
            return $finish(substr($markup,0,$position).serialize_blocks($replacement).substr($markup,$position));
        }
        if($op==='replace'){$parent=$out;$path=$selected['path'];$index=array_pop($path);foreach($path as $at)$parent=$parent[$at]['innerBlocks'];$replacementText=serialize_blocks(array_slice($parent,$index,count($replacement)));}
        else {
            $nodes=$out;foreach($selected['path']as $at){$node=$nodes[$at];$nodes=$node['innerBlocks'];}
            $replacementText=serialize_block($node);
            if($node['innerBlocks']){
                $parser=new \WP_Block_Parser();$parser->document=$replacementText;$parser->offset=0;$token=$parser->next_token();
                if($token[0]!=='block-opener')throw new \RuntimeException('Updated wrapper has no unambiguous opener.');
                // Ancestor/child delimiters and escaped strings retain their original bytes.
                $replacementText=substr($replacementText,0,$token[3]+$token[4]).substr($markup,$span['open_end'],$end-$span['open_end']);
            }
        }
        $result=substr($markup,0,$begin).$replacementText.substr($markup,$end);
        if(self::hash(parse_blocks($result))!==self::hash($out))throw new \RuntimeException('Surgical source edit differs from the reviewed parsed operation.');
        return $result;
    }

    private static function sourceSpans(string $markup,array $blocks): array
    {
        $parser=new \WP_Block_Parser();$parser->document=$markup;$parser->offset=0;$stack=[];$spans=[];$top=0;$last=0;
        while(true){[$type,$name,,$start,$length]=$parser->next_token();if($type==='no-more-tokens')break;$parser->offset=$start+$length;
            if($type==='block-closer'){
                if(!$stack)throw new \RuntimeException('Unbalanced source block delimiter.');$frame=array_pop($stack);
                if($frame['name']!==$name)throw new \RuntimeException('Mismatched source block delimiter.');
                $spans[implode('.',$frame['path'])]=['start'=>$frame['start'],'open_end'=>$frame['open_end'],'end'=>$start+$length,'name'=>$name];
                if(!$stack)$last=$start+$length;continue;
            }
            if(!$stack){if($start>$last)$top++;$path=[$top++];}
            else {$index=count($stack)-1;$path=[...$stack[$index]['path'],$stack[$index]['children']++];}
            if($type==='void-block'){$spans[implode('.',$path)]=['start'=>$start,'open_end'=>$start+$length,'end'=>$start+$length,'name'=>$name];if(!$stack)$last=$start+$length;}
            elseif($type==='block-opener')$stack[]=['path'=>$path,'name'=>$name,'start'=>$start,'open_end'=>$start+$length,'children'=>0];
            else throw new \RuntimeException('Unsupported source token.');
        }
        if($stack)throw new \RuntimeException('Unclosed source block delimiter.');
        $named=0;$walk=static function(array $nodes,array $path=[])use(&$walk,&$named,$spans):void{foreach($nodes as $i=>$node){$at=[...$path,$i];if($node['blockName']){$span=$spans[implode('.',$at)]??null;if(!$span||$span['name']!==$node['blockName'])throw new \RuntimeException('Source/tokenized block paths disagree.');$named++;}$walk($node['innerBlocks']??[],$at);}};$walk($blocks);
        if($named!==count($spans))throw new \RuntimeException('Source span coverage differs from parsed blocks.');return $spans;
    }

    /** Keep wrappers and freeform strings byte-identical while adjusting child placeholders. */
    private static function slots(array &$parent,int $child,int $delta,string $op): void
    {
        $positions=array_keys($parent['innerContent'],null,true);
        if(!isset($positions[$child]))throw new \RuntimeException('Parent child slots do not match the parsed tree.');
        $position=$positions[$child]+($op==='insert-after'?1:0);
        if($delta<0)throw new \RuntimeException('Unexpected shrinking edit.');
        array_splice($parent['innerContent'],$position,0,array_fill(0,$delta,null));
    }
}
