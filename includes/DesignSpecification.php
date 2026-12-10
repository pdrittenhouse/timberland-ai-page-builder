<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

use Timberland\Framework\FigmaStructure;

/** Versioned, bounded facts shared by site/page/section/component/edit work; never executable instructions. */
final class DesignSpecification
{
    public const VERSION='1.0.0';
    public const JSON_DEPTH=FigmaStructure::DESIGN_JSON_DEPTH;
    public const RECEIPT_VERSION='1.0.0';
    private static ?string $processKey=null;
    /** Site-local secret that only the runtime reader path can use to mint a measured-provenance receipt. */
    /** Operator-supplied site key for a process without WordPress (the offline design CLI). It must be the site's own secret, read by the operator from the site. */
    public static function provideReaderKey(string $hex): void
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$hex))throw new \RuntimeException('The reader key must be 64 hexadecimal characters.');
        self::$processKey=$hex;
    }
    private static function receiptKey(): string
    {
        if(function_exists('get_option')) {
            $stored=get_option('taipb_design_reader_key',false);
            if(!(is_string($stored)&&preg_match('/^[a-f0-9]{64}$/D',$stored))&&function_exists('add_option')) {
                add_option('taipb_design_reader_key',bin2hex(random_bytes(32)),'',false);$stored=get_option('taipb_design_reader_key',false);
            }
            if(is_string($stored)&&preg_match('/^[a-f0-9]{64}$/D',$stored))return $stored;
        }
        return self::$processKey??=bin2hex(random_bytes(32));
    }
    private static function canon(mixed $value): mixed
    {
        // A client may round-trip 80.0 as 80; an integral float and its integer are the same measured number.
        if(is_float($value)&&is_finite($value)&&floor($value)===$value&&abs($value)<1e15)return (int)$value;
        if(!is_array($value))return $value;
        $value=array_map(self::canon(...),$value);
        if(!array_is_list($value))ksort($value);
        return $value;
    }
    /** MAC over exactly the facts and identity that make a specification "measured". */
    private static function receiptMac(array $spec): string
    {
        $source=array_intersect_key($spec['source'],array_flip(['kind','evidence','file','node','payload_sha256','revision','last_modified','projection']));
        $regions=array_map(static fn(mixed $r):array=>!is_array($r)?['invalid'=>true]:['id'=>$r['id']??null,'source_node'=>$r['source_node']??null,'reference_id'=>$r['reference_id']??null,'facts_evidence'=>$r['facts_evidence']??null,'facts'=>$r['facts']??null],$spec['regions']);
        return hash_hmac('sha256',json_encode(self::canon(['receipt'=>self::RECEIPT_VERSION,'source'=>$source,'regions'=>$regions]),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION,self::JSON_DEPTH+8),self::receiptKey());
    }
    private static function verifyReceipt(array $spec,bool $measured): void
    {
        $receipt=$spec['reader_receipt']??null;
        if(!$measured) {
            if($receipt!==null)throw new \RuntimeException('Only a project-reader specification may carry a reader receipt.');
            return;
        }
        if(!is_array($receipt)||array_diff(array_keys($receipt),['version','mac'])||($receipt['version']??'')!==self::RECEIPT_VERSION||!is_string($receipt['mac']??null)||!hash_equals(self::receiptMac($spec),$receipt['mac']))
            throw new \RuntimeException('Measured design provenance has no valid project-reader receipt; a saved specification cannot claim measurement (outside WordPress the operator must supply the site reader key).');
    }
    public static function bounded(array $value): void
    {
        try { $json=Verification\ProjectMeasurement::encode($value);json_decode($json,true,self::JSON_DEPTH,JSON_THROW_ON_ERROR); }
        catch(\JsonException $e){throw new \RuntimeException('Design data exceeds the supported JSON depth or contains invalid values.',0,$e);}
        if(strlen($json)>262144)throw new \RuntimeException('Design specification exceeds 256 KiB. Select fewer regions; nothing was truncated.');
    }
    private static function keys(array $value,array $allowed): void
    {
        if(array_diff(array_keys($value),$allowed))throw new \RuntimeException('Unknown design fields or self-supplied control/provenance.');
    }
    private static function id(mixed $value): string
    {
        if(!is_string($value)||!preg_match('/^[a-zA-Z0-9._:-]{1,120}$/D',$value))throw new \RuntimeException('Invalid design identity.');
        return $value;
    }
    /** Structural checks on persisted normalized input. A `project-reader` (measured) claim must carry the runtime reader's receipt; supplied-reading claims stay labelled unverified. */
    public static function validate(array $spec): void
    {
        self::bounded($spec);
        self::keys($spec,['version','scope','source','regions','references','annotations','accepted_deviations','unknowns','authorization','reader_receipt']);
        if(($spec['version']??'')!==self::VERSION||($spec['authorization']??'')!=='none'||($spec['accepted_deviations']??null)!==[]||!in_array($spec['scope']??'',['site','page','section','component','targeted-edit'],true))throw new \RuntimeException('Unsupported or self-approved design specification.');
        $source=$spec['source']??[];$image=($source['kind']??'')==='screenshot';
        if(!in_array($source['kind']??'',['figma','screenshot'],true)||!is_array($spec['regions']??null)||!array_is_list($spec['regions'])||!$spec['regions']||count($spec['regions'])>50)throw new \RuntimeException('Invalid persisted design source/regions.');
        if($image) {
            foreach(['file','node','revision','last_modified','payload_sha256','fetched_at']as $key)if(($source[$key]??null)!==null)throw new \RuntimeException('Screenshot specification invents Figma provenance.');
            if(($source['evidence']??'')!=='pixels-inferred')throw new \RuntimeException('Screenshot observations cannot become measured design facts.');
        } elseif(!preg_match('/^[a-f0-9]{64}$/D',(string)($source['payload_sha256']??''))||empty($source['file'])||empty($source['node']))throw new \RuntimeException('Figma specification lacks its reading identity.');
        if(!$image&&!in_array($source['evidence']??'', ['project-reader','supplied-reading-unverified'],true))throw new \RuntimeException('Unknown Figma reading evidence.');
        self::verifyReceipt($spec,!$image&&($source['evidence']??'')==='project-reader');
        $factsEvidence=$image?'inferred-from-pixels':(($source['evidence']??'')==='project-reader'?'measured-figma':'supplied-figma-unverified');
        $ids=[];
        foreach($spec['regions']as $region) {
            self::keys($region,['id','source_node','reference_id','facts','facts_evidence']);$id=self::id($region['id']??null);
            if(isset($ids[$id])||!is_array($region['facts']??null)||($region['facts_evidence']??'')!==$factsEvidence)throw new \RuntimeException('Invalid persisted region facts/provenance.');$ids[$id]=true;
            if($image&&($region['source_node']??null)!==null)throw new \RuntimeException('Pixels cannot identify a Figma node.');
            if(!$image&&($region['facts']['id']??null)!==($region['source_node']??null))throw new \RuntimeException('Region and measured node differ.');
        }
        if(!is_array($spec['annotations']??null)||!is_array($spec['references']??null))throw new \RuntimeException('Missing design annotations/references.');
        self::keys($spec['annotations'],['responsive','inferences','uncertainties','missing_assets','deviations','states']);self::annotations($spec['annotations'],$ids);
        $refs=[];
        foreach($spec['references']as $ref){
            self::keys($ref,['id','sha256','mime','width','height','evidence']);$rid=self::id($ref['id']??null);
            if(isset($refs[$rid])||!preg_match('/^[a-f0-9]{64}$/D',(string)($ref['sha256']??''))||!is_int($ref['width']??null)||!is_int($ref['height']??null)||$ref['width']<1||$ref['height']<1||($ref['evidence']??'')!=='measured-file')throw new \RuntimeException('Invalid persisted visual reference.');$refs[$rid]=true;
        }
        foreach($spec['regions']as $region)if(($image||$region['reference_id']!==null)&&!isset($refs[$region['reference_id']??'']))throw new \RuntimeException('Region reference is missing.');
    }
    private static function annotations(array $request,array $seen): array
    {
        $notes=[];
        foreach(['responsive','inferences','uncertainties','missing_assets','deviations','states']as $key) {
            $rows=$request[$key]??[];
            if(!is_array($rows)||!array_is_list($rows)||count($rows)>100)throw new \RuntimeException('Design annotations must be bounded lists.');
            foreach($rows as $row) {
                if(!is_array($row))throw new \RuntimeException('Design annotation must be an object.');
                self::keys($row,['id','region_id','description','reason','related_region_id']);self::id($row['id']??null);
                if(!isset($seen[$row['region_id']??''])||!is_string($row['description']??null)||trim($row['description'])===''||!is_string($row['reason']??null)||trim($row['reason'])==='')throw new \RuntimeException('Annotations need a real region, description and reasoning.');
                if(isset($row['related_region_id'])&&!isset($seen[$row['related_region_id']]))throw new \RuntimeException('Responsive/state relation names an unknown region.');
            }
            if(count(array_unique(array_column($rows,'id')))!==count($rows))throw new \RuntimeException('Duplicate annotation identity.');
            $notes[$key]=$rows;
        }
        return $notes;
    }
    /** Verify reference bytes in an explicitly mapped private directory; never download an arbitrary URL. */
    public static function references(array $claims,string $root): array
    {
        if(!array_is_list($claims)||count($claims)>100)throw new \RuntimeException('Reference claims must be a bounded list.');
        $out=[];$base=realpath($root);
        if(!$base||!is_dir($base))throw new \RuntimeException('A provisioned reference directory is required.');
        foreach($claims as $claim) {
            if(!is_array($claim))throw new \RuntimeException('Invalid reference.');
            self::keys($claim,['id','path','sha256']);$id=self::id($claim['id']??null);$relative=$claim['path']??null;
            if(isset($out[$id])||!is_string($relative)||str_contains($relative,'\\')||preg_match('~(^/|(^|/)\.\.?(/|$))~',$relative))throw new \RuntimeException('Invalid or duplicate reference path/identity.');
            $path=realpath($base.'/'.$relative);
            if(!$path||!str_starts_with($path,$base.'/')||!is_file($path)||filesize($path)>16777216)throw new \RuntimeException('Reference escaped its root, is missing or exceeds 16 MiB.');
            $hash=hash_file('sha256',$path);
            if(!is_string($claim['sha256']??null)||$hash!==$claim['sha256'])throw new \RuntimeException('Reference bytes changed.');
            if(!in_array((new \finfo(FILEINFO_MIME_TYPE))->file($path),['image/png','image/jpeg','image/webp'],true))throw new \RuntimeException('Unsupported visual reference format.');
            set_error_handler(static function():never{throw new \RuntimeException('Malformed visual reference header.');});
            try{$image=getimagesize($path);}finally{restore_error_handler();}
            if(!$image||!in_array($image['mime'],['image/png','image/jpeg','image/webp'],true))throw new \RuntimeException('Visual reference must decode as PNG, JPEG or WebP.');
            $out[$id]=['id'=>$id,'sha256'=>$hash,'mime'=>$image['mime'],'width'=>$image[0],'height'=>$image[1],'evidence'=>'measured-file'];
        }
        return array_values($out);
    }
    /** $reading is the shared metered FigmaReading resource; screenshot input never receives it. */
    public static function normalize(array $request,array $references,?array $reading=null,bool $projectReader=false): array
    {
        self::bounded($request);
        self::keys($request,['scope','source','regions','responsive','inferences','uncertainties','missing_assets','deviations','states']);
        if(!in_array($request['scope']??'', ['site','page','section','component','targeted-edit'],true)||!in_array($request['source']??'',['figma','screenshot'],true))throw new \RuntimeException('An explicit scope and supported source are required.');
        $source=$request['source'];
        if($source==='screenshot'&&$reading!==null)throw new \RuntimeException('Pixels cannot claim a Figma reading.');
        if($reading!==null&&(!isset($reading['payload'],$reading['sha256'])||!is_array($reading['payload'])))throw new \RuntimeException('Invalid project reading.');
        if($reading!==null&&hash('sha256',Verification\ProjectMeasurement::encode($reading['payload']))!==$reading['sha256'])throw new \RuntimeException('Figma resource identity mismatch.');$refs=array_column($references,null,'id');$regions=[];$seen=[];
        if(!is_array($request['regions']??null)||!array_is_list($request['regions'])||!$request['regions']||count($request['regions'])>50)throw new \RuntimeException('Select 1–50 explicit design regions.');
        if($source==='figma'&&$reading===null)throw new \RuntimeException('Figma normalization requires the project reader resource.');
        foreach($request['regions']as $region) {
            if(!is_array($region))throw new \RuntimeException('Invalid design region.');
            self::keys($region,['id','node','reference_id','observations']);$id=self::id($region['id']??null);
            if(isset($seen[$id]))throw new \RuntimeException('Duplicate design region.');$seen[$id]=true;
            $reference=$region['reference_id']??null;
            if($reference!==null&&!isset($refs[$reference]))throw new \RuntimeException('Unknown visual reference.');
            if($source==='figma') {
                if(isset($region['observations']))throw new \RuntimeException('Figma measurements must come from the reader, not supplied observations.');
                $node=self::id($region['node']??null);$facts=FigmaStructure::design_node($reading['payload'],$node);
                $regions[]=['id'=>$id,'source_node'=>$node,'reference_id'=>$reference,'facts'=>$facts,'facts_evidence'=>$projectReader?'measured-figma':'supplied-figma-unverified'];
            } else {
                if(isset($region['node'])||!isset($refs[$reference??'']))throw new \RuntimeException('Screenshots require a verified reference and cannot claim a Figma node.');
                if(!is_array($region['observations']??null))throw new \RuntimeException('Screenshot observations must be explicit.');
                $regions[]=['id'=>$id,'source_node'=>null,'reference_id'=>$reference,'facts'=>$region['observations'],'facts_evidence'=>'inferred-from-pixels'];
            }
        }
        $notes=self::annotations($request,$seen);
        $payload=$reading['payload']??[];
        $result=['version'=>self::VERSION,'scope'=>$request['scope'],'source'=>['kind'=>$source,'evidence'=>$source==='figma'?($projectReader?'project-reader':'supplied-reading-unverified'):'pixels-inferred',
            'file'=>$source==='figma'?($reading['file']??null):null,'node'=>$source==='figma'?($reading['node']??null):null,
            'payload_sha256'=>$reading['sha256']??null,'revision'=>$source==='figma'?($payload['version']??null):null,'last_modified'=>$source==='figma'?($payload['lastModified']??null):null,
            'fetched_at'=>$reading['fetched_at']??null,'cached'=>$reading['cached']??false,'projection'=>$source==='figma'?'figma-design-'.FigmaStructure::DESIGN_VERSION:'screenshot-annotations-1'],
            'regions'=>$regions,'references'=>$references,'annotations'=>$notes,'accepted_deviations'=>[],
            'unknowns'=>['Absent properties are unknown; zero and false are preserved.','Behaviour and responsive/state relationships require review; a static frame is not proof of interaction.'],
            'authorization'=>'none'];
        if($source==='figma'&&$projectReader)$result['reader_receipt']=['version'=>self::RECEIPT_VERSION,'mac'=>self::receiptMac($result)];
        self::validate($result);return $result;
    }
}
