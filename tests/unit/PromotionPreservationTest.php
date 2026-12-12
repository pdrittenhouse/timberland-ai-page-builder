<?php
namespace TimberlandAIPageBuilder\Tests\Unit;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\PromotionPreservation;
final class PromotionPreservationTest extends TestCase
{
    public function test_only_monotone_derived_generations_are_allowed_and_protected_data_remains_exact(): void
    {
        $before=['tables'=>['p2_options'=>'original'],'cache_versions'=>['timberland_cache_ver_timberland_blocks'=>2]];
        $this->assertTrue(PromotionPreservation::same(null,null));
        $this->assertFalse(PromotionPreservation::same(null,$before));
        $this->assertTrue(PromotionPreservation::same($before,$before));
        $after=$before;$after['cache_versions']['timberland_cache_ver_timberland_blocks']=3;$this->assertTrue(PromotionPreservation::same($before,$after));
        $after['tables']['p2_options']='changed secret';$this->assertFalse(PromotionPreservation::same($before,$after));
        $after=$before;$after['cache_versions']=[];$this->assertFalse(PromotionPreservation::same($before,$after));
        $after=$before;$after['cache_versions']['timberland_cache_ver_timberland_blocks']=1;$this->assertFalse(PromotionPreservation::same($before,$after));
        $after=$before;$after['cache_versions']['timberland_cache_ver_timberland_blocks']='3';$this->assertFalse(PromotionPreservation::same($before,$after));
    }
}
