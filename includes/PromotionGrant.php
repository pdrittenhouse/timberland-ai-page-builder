<?php
declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** A verified, host-leased permit for the separately versioned isolated promotion protocol. */
final class PromotionGrant
{
    /** Option-name prefix of a consumed-nonce record: dedicated storage, never transient, ignored only by exact pattern in preservation. */
    public const NONCE_PREFIX='taipb_promotion_nonce_';
    public const NONCE_PATTERN='/^taipb_promotion_nonce_[a-f0-9]{64}$/D';
    private static ?self $active=null;
    private function __construct(private array $body) {}
    public static function current(): ?self {return self::$active;}
    public function binding(): array {return array_intersect_key($this->body,array_flip(['package_sha256','destination','post_status']));}
    public static function run(array $envelope,string $action,string $packageHash,callable $callback): array
    {
        VerificationRun::require_isolation();
        if(!current_user_can('manage_options')||!defined('TAIPB_ISOLATED_PROMOTION')||constant('TAIPB_ISOLATED_PROMOTION')!==true)throw new \RuntimeException('Isolated promotion is not provisioned.');
        $policy=apply_filters('taipb/project/promotion-policy',null);
        if(!is_array($policy)||($policy['synthetic_only']??false)!==true||!is_string($policy['public_key']??null)||!preg_match('/^[a-f0-9]{64}$/D',$policy['public_key'])||!defined('TAIPB_PROMOTION_LEASE'))throw new \RuntimeException('No trusted isolated promotion policy.');
        if(!defined('TAIPB_PROMOTION_PUBLIC_KEY')||!is_string(constant('TAIPB_PROMOTION_PUBLIC_KEY'))||!hash_equals(constant('TAIPB_PROMOTION_PUBLIC_KEY'),$policy['public_key']))throw new \RuntimeException('Promotion policy differs from the provisioned destination trust anchor.');
        if(array_keys($envelope)!==['payload','signature'])throw new \RuntimeException('Invalid promotion envelope.');
        $bytes=base64_decode($envelope['payload'],true);$signature=base64_decode($envelope['signature'],true);
        if(!is_string($bytes)||strlen($bytes)>16384||!is_string($signature)||strlen($signature)!==64||!sodium_crypto_sign_verify_detached($signature,$bytes,hex2bin($policy['public_key'])))throw new \RuntimeException('Promotion signature refused.');
        $body=json_decode($bytes,true,16,JSON_THROW_ON_ERROR);
        if(!is_readable(constant('TAIPB_PROMOTION_LEASE'))||is_link(constant('TAIPB_PROMOTION_LEASE')))throw new \RuntimeException('No readable host lease.');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the provisioner-mounted local lease; HTTP would cross the trust boundary.
        $lease=json_decode(file_get_contents(constant('TAIPB_PROMOTION_LEASE')),true,16,JSON_THROW_ON_ERROR);
        $keys=['version','purpose','action','package_sha256','destination','job','nonce','expires','post_status'];
        if(!is_array($body)||array_diff(array_keys($body),$keys)||array_diff($keys,array_keys($body))||$body['version']!=='1.0.0'||$body['purpose']!=='isolated-promotion'||$body['action']!==$action||$body['package_sha256']!==$packageHash||$body['destination']!==$policy['id']||$body['job']!==constant('TAIPB_DISPOSABLE_JOB')||!is_int($body['expires'])||$body['expires']<time()||$body['expires']>time()+300||!preg_match('/^[a-f0-9]{32}$/D',$body['nonce'])||!in_array($body['post_status'],['draft','publish','private'],true)||($lease['grant_sha256']??null)!==hash('sha256',$bytes)||($lease['active']??false)!==true)throw new \RuntimeException('Expired, wrong-job/destination/action or inactive promotion lease.');
        // Consumed nonces live in a dedicated, NON-transient option row (add_option is the uniqueness gate). A `_transient_` row
        // is purgeable cache: a bulk transient purge would silently reduce replay protection to the host lease alone.
        $nonceKey=self::NONCE_PREFIX.hash('sha256',$policy['public_key'].'|'.$body['job'].'|'.$body['nonce']);
        if(!add_option($nonceKey,['grant_sha256'=>hash('sha256',$bytes),'action'=>$action,'record'=>'1.0.0'], '',false))throw new \RuntimeException('Promotion grant nonce already consumed at the destination.');
        if(self::$active)throw new \RuntimeException('Nested promotion is refused.');self::$active=new self($body);
        try{return $callback(self::$active,$policy);}finally{self::$active=null;}
    }
}
