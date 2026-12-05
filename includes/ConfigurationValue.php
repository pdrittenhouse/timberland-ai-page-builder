<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Actual registered schemas and ACF conditions; no request-supplied type authority. */
final class ConfigurationValue
{
    public static function validate(mixed $value,array $schema): void
    {
        $validator=new \JsonSchema\Validator();
        $box=json_decode(Verification\ProjectMeasurement::encode(['value'=>$value]));
        $definition=json_decode(Verification\ProjectMeasurement::encode(['type'=>'object','properties'=>['value'=>$schema],'required'=>['value']]));
        $validator->validate($box,$definition);
        if(!$validator->isValid())throw new \RuntimeException('Configuration value violates its registered type, enum or bounds.');
    }

    public static function acfSchema(array $field): array
    {
        $schema=match($field['type']) {
            'text','textarea','wysiwyg','url','email','color_picker'=>['type'=>'string'],
            'true_false'=>['type'=>'boolean'],
            'number','range'=>['anyOf'=>[['type'=>'number'],['type'=>'string','enum'=>['']]]],
            'select','radio','button_group'=>($field['multiple']??false)?['type'=>'array','items'=>['type'=>'string','enum'=>array_map('strval',array_keys($field['choices']))],'uniqueItems'=>true]:['type'=>'string','enum'=>array_map('strval',array_keys($field['choices']))],
            'checkbox'=>['type'=>'array','items'=>['type'=>'string','enum'=>array_map('strval',array_keys($field['choices']))],'uniqueItems'=>true],
            'image','file','post_object'=>['type'=>'integer','minimum'=>1],
            'gallery','relationship','taxonomy'=>['type'=>'array','items'=>['type'=>'integer','minimum'=>1],'uniqueItems'=>true],
            default=>throw new \RuntimeException('This ACF field type needs a dedicated typed adapter.')
        };
        if(in_array($field['type'],['number','range'],true))foreach(['min'=>'minimum','max'=>'maximum']as $key=>$json)if(isset($field[$key])&&$field[$key]!=='')$schema['anyOf'][0][$json]=(float)$field[$key];
        return $schema;
    }


    /*
     * Conditional logic: a port of ACF 6.8.10 acf-input.min.js condition types (acf.Condition subclasses selected by
     * field type + operator, exactly as acf.getConditionTypes does). Expectations live in
     * tests/Fixture/acf-conditions.json and are produced by RUNNING the installed JS (tests/js/acf-condition-oracle.mjs).
     * A rule whose operator ACF has but whose field type has no condition type is false (ACF's base match()).
     * Operators ACF does not offer at all are refused; no visibility guess is made.
     */
    private const ACF_OPERATORS=['==','!=','!==','>','<','==empty','!=empty','==contains','!=contains'];
    private const TEXT_TYPES=['text','textarea','number','range','email','url','password'];
    private const SELECT_TYPES=['select','checkbox','radio','button_group'];
    private const RELATION_TYPES=['page_link','user','relationship','post_object','taxonomy'];
    private const HAS_VALUE_TYPES=['text','textarea','number','range','email','url','password','image','file','wysiwyg','oembed','select','checkbox','radio','button_group','link','google_map','date_picker','date_time_picker','time_picker','color_picker','icon_picker','page_link','user','relationship','post_object','taxonomy'];
    private const CONTAINS_TYPES=['text','textarea','number','email','url','password','wysiwyg','oembed','select'];
    private const SELECTION_TYPES=['checkbox','select','post_object','page_link','relationship','taxonomy','user'];

    /** Native value -> what jQuery .val() hands the ACF match(): strings, string arrays, 1/0 for true_false (ints for relationship). */
    private static function dom(string $type,mixed $v): string|int|array
    {
        if($type==='true_false')return($v&&$v!=='0')?1:0;
        $one=static fn($x)=>$type==='relationship'&&is_int($x)?$x:(is_bool($x)?($x?'1':'0'):(string)$x);
        if(is_array($v))return array_map($one,array_values($v));
        if($v===null)return($type==='checkbox')?[]:'';
        return is_bool($v)?($v?'1':'0'):(string)$v;
    }
    /** JS String(): arrays join with commas. */
    private static function jsString(mixed $v): string
    {
        if(is_array($v))return implode(',',array_map(static fn($x)=>self::jsString($x),$v));
        return (string)$v;
    }
    /** ACF `e`: falsy -> '' else ''+v. */
    private static function e(mixed $v): string
    {
        if($v===0||$v===''||$v===null||$v===false||$v==='')return '';
        return self::jsString($v);
    }
    /** JS parseFloat over String(v); null stands for NaN. */
    private static function parseFloat(mixed $v): ?float
    {
        $t=ltrim(self::jsString($v)," \t\n\r\v\f\u{A0}\u{FEFF}");
        if(!preg_match('/^[+-]?(?:\d+\.?\d*(?:[eE][+-]?\d+)?|\.\d+(?:[eE][+-]?\d+)?)/',$t,$m))return null;
        return (float)$m[0];
    }
    /** JS Number(string) is finite (isFinite coerces the whole string). */
    private static function finite(string $t): bool
    {
        $t=trim($t," \t\n\r\v\f\u{A0}\u{FEFF}");
        if($t==='')return true;
        return (bool)preg_match('/^(?:[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?|0[xX][0-9a-fA-F]+|0[bB][01]+|0[oO][0-7]+)$/',$t);
    }
    private static function isNumeric(string $t): bool
    {
        return self::parseFloat($t)!==null&&self::finite($t);
    }
    /** ACF numeric `a`: arrays compare only when single-element. */
    private static function numEq(string $rule,mixed $val): bool
    {
        if(is_array($val))return count($val)===1&&self::numEq($rule,$val[0]);
        $x=self::parseFloat($rule);$y=self::parseFloat($val);
        return $x!==null&&$y!==null&&$x===$y;
    }
    /** ACF `i`: case-insensitive string equality over `e`. */
    private static function strEq(string $rule,mixed $val): bool
    {
        $l=static fn($v)=>function_exists('mb_strtolower')?mb_strtolower(self::e($v),'UTF-8'):strtolower(self::e($v));
        return $l($rule)===$l($val);
    }
    private static function truthy(mixed $v): bool
    {
        if(is_array($v))return count($v)>0;
        return !($v===0||$v===''||$v===null||$v===false);
    }
    private static function equalTo(string $type,string $rule,mixed $val): ?bool
    {
        if(in_array($type,self::TEXT_TYPES,true)||$type==='true_false')return self::isNumeric($rule)?self::numEq($rule,$val):self::strEq($rule,$val);
        if(in_array($type,self::SELECT_TYPES,true))return is_array($val)?in_array($rule,array_map(static fn($x)=>self::e($x),$val),true):self::strEq($rule,$val);
        if($type==='page_link')return self::strEq($rule,$val);
        if(in_array($type,self::RELATION_TYPES,true))return self::numEq($rule,$val);
        return null;
    }
    private static function contains(string $type,string $rule,mixed $val,bool $negate): ?bool
    {
        if($type==='relationship'){
            $n=(int)self::parseFloat($rule);$has=is_array($val)&&in_array($n,$val,true);
            return $negate?(!is_array($val)||!$has):$has;
        }
        if($type==='taxonomy'){
            $has=is_array($val)&&in_array($rule,$val,true);
            return $negate?(!is_array($val)||!$has):$has;
        }
        if(in_array($type,['page_link','post_object'],true)){
            $has=is_array($val)?in_array($rule,$val,true):$val===$rule;
            return $negate?!$has:$has;
        }
        /* ACF 6.8.10 containsNotUser has no `return`: its match() is always undefined (false). Reproduced, not corrected. */
        if($type==='user')return $negate?false:(is_array($val)?in_array($rule,$val,true):$val===$rule);
        if(!$negate&&in_array($type,self::CONTAINS_TYPES,true))return strpos(self::e($val),self::e($rule))!==false;
        return null;
    }
    private static function condition(string $type,string $op,string $rule,mixed $val): bool
    {
        $notRel=in_array($type,self::RELATION_TYPES,true);
        switch($op){
            case '==':return self::equalTo($type,$rule,$val)??false;
            case '!=':return $notRel?false:(($r=self::equalTo($type,$rule,$val))===null?false:!$r);
            case '!==':return $notRel?!self::equalTo($type,$rule,$val):false;
            case '!=empty':return in_array($type,self::HAS_VALUE_TYPES,true)&&self::truthy(is_array($val)?count($val):$val);
            case '==empty':return in_array($type,self::HAS_VALUE_TYPES,true)&&!self::truthy(is_array($val)?count($val):$val);
            case '==contains':return self::contains($type,$rule,$val,false)??false;
            case '!=contains':return self::contains($type,$rule,$val,true)??false;
            case '>':case '<':
                if(!in_array($type,['number','range'],true)&&!in_array($type,self::SELECTION_TYPES,true))return false;
                $n=is_array($val)?count($val):$val;$x=self::parseFloat($n);$y=self::parseFloat($rule);
                return $op==='>'?($x!==null&&$y!==null&&$x>$y):($x!==null&&$y!==null&&$x<$y);
        }
        return false;
    }
    public static function visible(array $rules,array $values,array $fieldTypes=[]): bool
    {
        if(!$rules)return true;
        foreach($rules as $and){
            $match=true;
            foreach($and as $rule){
                $key=$rule['field'];
                if(!array_key_exists($key,$values))throw new \RuntimeException('Conditional dependencies require explicitly allowlisted context.');
                $a=$values[$key];$b=$rule['value']??'';if(!is_scalar($b))throw new \RuntimeException('Unsupported compound conditional rule.');
                if(!in_array($rule['operator'],self::ACF_OPERATORS,true))throw new \RuntimeException('Unsupported conditional operator; no visibility guess is allowed.');
                $type=$fieldTypes[$key]??(is_array($a)?'select':'text');
                $rv=is_bool($b)?($b?'1':'0'):(string)$b;
                $ok=self::condition($type,$rule['operator'],$rv,self::dom($type,$a));
                $match=$match&&$ok;
            }
            if($match)return true;
        }
        return false;
    }
}
