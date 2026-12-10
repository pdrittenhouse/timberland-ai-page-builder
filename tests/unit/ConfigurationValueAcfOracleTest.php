<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder\Tests;

use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\ConfigurationValue;

/**
 * Replays tests/Fixture/acf-conditions.json, whose expectations were produced by EXECUTING the installed ACF 6.8.10
 * acf-input.min.js (tests/js/acf-conditions.test.mjs regenerates it and fails if it drifts). Not derived from this PHP.
 */
final class ConfigurationValueAcfOracleTest extends TestCase
{
    public function test_every_vendor_evaluated_case_matches(): void
    {
        $f=json_decode((string)file_get_contents(__DIR__.'/../Fixture/acf-conditions.json'),true,512,JSON_THROW_ON_ERROR);
        self::assertSame('6.8.10',$f['acf_version']);
        self::assertGreaterThan(1000,count($f['cases']));
        $bad=[];$n=0;
        foreach($f['cases'] as $c){
            if(in_array($c['operator'],['>=','<=','==pattern'],true)){
                try{ConfigurationValue::visible([[['field'=>'x','operator'=>$c['operator'],'value'=>$c['rule']]]],['x'=>$c['native']],['x'=>$c['type']]);$bad[]=['must-refuse',$c];}catch(\RuntimeException){}
                continue;
            }
            $n++;
            $got=ConfigurationValue::visible([[['field'=>'x','operator'=>$c['operator'],'value'=>$c['rule']]]],['x'=>$c['native']],['x'=>$c['type']]);
            if($got!==$c['expected'])$bad[]=[json_encode($c),$got];
        }
        self::assertGreaterThan(1000,$n);
        self::assertSame([],array_slice($bad,0,15),count($bad).' divergences from the vendor evaluator');
    }

    public function test_the_reviewed_divergences_by_name(): void
    {
        $v=static fn($t,$op,$rule,$val)=>ConfigurationValue::visible([[['field'=>'x','operator'=>$op,'value'=>$rule]]],['x'=>$val],['x'=>$t]);
        self::assertTrue($v('select','<','5',['a','b']),'multi-value < uses length');
        self::assertTrue($v('select','>','1',['a','b']),'multi-value > uses length');
        self::assertTrue($v('select','<','5',[]),'empty selection < is length 0');
        self::assertFalse($v('number','<','5',''),'empty number < is NaN');
        self::assertFalse($v('number','>','5',''));
        self::assertTrue($v('text','==contains','b','abc'));self::assertFalse($v('text','==contains','B','abc'));
        self::assertFalse($v('checkbox','==contains','a',['a']),'ACF has no contains type for checkbox');
        $this->expectException(\RuntimeException::class);$v('number','>=','5','6');
    }
}
