<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

use Timberland\Framework\FigmaClient;
use Timberland\Framework\FigmaUrl;

/** Isolated, administrator-only adapter. No generic Figma integration and no destination writes. */
final class DesignIntakeRuntime
{
    public static function handle(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        try {
            VerificationRun::require_isolation();
            $body=$request->get_json_params();
            if(!is_array($body)||array_diff(array_keys($body),['design','attachments','url','refresh']))throw new \RuntimeException('Unsupported intake/control fields.');
            if(!is_array($body['design']??null)||!is_array($body['attachments']??[])||!array_is_list($body['attachments']??[])||count($body['attachments']??[])>100||!is_bool($body['refresh']??false))throw new \RuntimeException('Invalid bounded design/attachment input.');
            $refs=[];$uploads=realpath(wp_upload_dir()['basedir']);
            foreach($body['attachments']??[]as $row) {
                if(!is_array($row)||array_diff(array_keys($row),['id','attachment_id']))throw new \RuntimeException('Invalid reference attachment.');
                $id=$row['attachment_id']??0;
                if(!is_int($id)||!current_user_can('edit_post',$id)||get_post_type($id)!=='attachment')throw new \RuntimeException('Reference attachment is not permitted.');
                $path=realpath((string)get_attached_file($id));
                if(!$uploads||!$path||!str_starts_with($path,$uploads.'/')||filesize($path)>16777216)throw new \RuntimeException('Reference is outside the provisioned uploads.');
                $refs=array_merge($refs,DesignSpecification::references([['id'=>$row['id']??null,'path'=>basename($path),'sha256'=>hash_file('sha256',$path)]],dirname($path)));
            }
            if(count(array_unique(array_column($refs,'id')))!==count($refs))throw new \RuntimeException('Duplicate reference identity.');
            $reading=null;$design=$body['design']??[];
            if(($design['source']??'')==='figma') {
                if(!FigmaSupport::available())return FigmaSupport::unavailable_error();
                $ref=FigmaUrl::parse((string)($body['url']??''));
                if(is_wp_error($ref))return $ref;
                $reading=FigmaReading::read($ref,new FigmaClient(FigmaCredentials::get()),($body['refresh']??false)===true);
                if(is_wp_error($reading))return $reading;
            } elseif(isset($body['url']))throw new \RuntimeException('A screenshot cannot supply Figma provenance.');
            $result=DesignSpecification::normalize($design,$refs,$reading,true);
            $response=new \WP_REST_Response($result,200);$response->header('Cache-Control','private, no-store');return $response;
        }catch(\Throwable $error){return new \WP_Error('taipb_design_intake',$error->getMessage(),['status'=>409]);}
    }
}
