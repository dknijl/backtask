<?php

namespace App\Backtask;

use App\WorkItems\AuthenticateApiKey;
use App\WorkItems\WorkItemWrite;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use ZBateson\MailMimeParser\Header\AddressHeader;
use ZBateson\MailMimeParser\MailMimeParser;

final class InboundIssueMail
{
    public const MAX_BYTES=8*1024*1024;

    public static function identity(string $sender, #[\SensitiveParameter] string $key): ?object
    {
        $identity=AuthenticateApiKey::token($key);
        return $identity && strcasecmp($identity->email,$sender)===0 ? $identity : null;
    }

    private static function mailbox(string $address)
    {
        return DB::table('backtask_mailboxes as b')->join('projects as p','p.id','=','b.project_id')
            ->join('workspaces as w','w.id','=','p.workspace_id')->whereNotIn('w.id',WorkspaceMode::optedOutWorkspaceIds())
            ->whereNull('p.deleted_at')->whereNull('p.archived_at')->whereNull('w.deleted_at')->whereNull('b.deleted_at')
            ->where('b.enabled',true)->where('b.address',strtolower($address))
            ->select('b.*','p.workspace_id','w.slug');
    }

    public static function exists(string $address): bool
    {
        return self::mailbox($address)->exists();
    }

    private static function log(object $box, string $actor, string $outcome, ?string $issue=null, ?string $key=null): string
    {
        DB::table('backtask_inbound_mail_logs')->insert(['id'=>(string)Str::uuid(),'mailbox_id'=>$box->id,'actor_id'=>$actor,
            'issue_id'=>$issue,'accepted_key'=>$key,'outcome'=>$outcome,'created_at'=>now()->utc()->format('Y-m-d H:i:s.u')]);
        return $outcome;
    }

    public function receive(string $sender, #[\SensitiveParameter] string $key, string $address, #[\SensitiveParameter] string $raw): string
    {
        if (strlen($raw)>self::MAX_BYTES) return 'message_too_large';
        $objects=[];
        try {
            return DB::transaction(function () use ($sender,$key,$address,$raw,&$objects) {
                $identity=self::identity($sender,$key);
                if (!$identity) return 'unauthenticated';
                $box=self::mailbox($address)->lockForUpdate()->first();
                if (!$box) return 'unknown_recipient';
                $actor=$identity->user_id;
                if (($identity->workspace_id && $identity->workspace_id!==$box->workspace_id)
                    || !in_array($actor,json_decode($box->senders,true),true)
                    || !ProjectMailboxes::writers($box->project_id)->where('u.id',$actor)->exists()) {
                    return self::log($box,$actor,'sender_denied');
                }
                $message=(new MailMimeParser())->parse($raw,false);
                $from=$message->getHeader('From');
                if (!$from instanceof AddressHeader || count($from->getAddresses())!==1 || count($message->getAllHeadersByName('From'))!==1
                    || strcasecmp((string)$from->getEmail(),$sender)!==0) return self::log($box,$actor,'sender_mismatch');
                $messageId=trim($message->getHeaderValue('Message-Id')??'');
                if (!$messageId || strlen($messageId)>998 || count($message->getAllHeadersByName('Message-ID'))!==1) return self::log($box,$actor,'message_id_required');
                $hash=hash('sha256',$actor."\0".$messageId);
                $previous=DB::table('backtask_inbound_mail_logs')->where('mailbox_id',$box->id)->where('accepted_key',$hash)->first();
                if ($previous) return self::log($box,$actor,'duplicate',$previous->issue_id);
                $name=trim($message->getSubject()??'');
                if ($name==='' || mb_strlen($name)>255) return self::log($box,$actor,'invalid_subject');
                $body=$message->getTextContent()??html_entity_decode(strip_tags($message->getHtmlContent()??''),ENT_QUOTES|ENT_HTML5,'UTF-8');
                if (strlen($body)>524288) return self::log($box,$actor,'body_too_large');
                $parts=$message->getAllAttachmentParts();
                if (count($parts)>16) return self::log($box,$actor,'attachment_limit');
                $attachments=[];
                foreach ($parts as $part) {
                    $filename=mb_strcut(preg_replace('/[\x00-\x1f\x7f]/u','',basename(str_replace('\\','/',$part->getFilename()??''))),0,220);
                    $bytes=(string)$part->getBinaryContentStream();
                    $type=strtolower($part->getContentType()??'application/octet-stream');
                    $actual=(new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
                    if ($filename==='' || $bytes==='' || strlen($bytes)>config('instance.file_size_limit') || !in_array($type,config('attachment_types'),true)
                        || (in_array($type,['image/gif','image/png','image/jpeg','image/webp','application/pdf'],true) && $actual!==$type)) {
                        return self::log($box,$actor,'invalid_attachment');
                    }
                    $attachments[]=['name'=>$filename,'type'=>$type,'actual'=>$actual,'bytes'=>$bytes];
                }
                $path=route('external.issues.create',['slug'=>$box->slug,'project'=>$box->project_id],false);
                $request=Request::create($path,'POST',['name'=>$name,'description_html'=>'<p>'.nl2br(e($body),false).'</p>']);
                $route=app('router')->getRoutes()->match($request);
                $request->setRouteResolver(fn()=>$route);
                $request->headers->set('X-Api-Key',$key);
                try {
                    $result=DB::transaction(function () use ($request,$attachments,&$objects,$box,$actor) {
                        return app(AuthenticateApiKey::class)->handle($request,function (Request $authorized) use ($attachments,&$objects,$box,$actor) {
                            $issue=app(WorkItemWrite::class)->save($authorized);
                            foreach ($attachments as $file) {
                                $id=(string)Str::uuid();
                                $object=$box->workspace_id.'/'.$id.'-'.$file['name'];
                                $objects[]=$object;
                                Storage::disk('assets')->put($object,$file['bytes']);
                                $size=strlen($file['bytes']);
                                DB::table('file_assets')->insert(['id'=>$id,'workspace_id'=>$box->workspace_id,'project_id'=>$box->project_id,
                                    'issue_id'=>$issue->id,'asset'=>$object,'created_by_id'=>$actor,'updated_by_id'=>$actor,'created_at'=>now(),'updated_at'=>now(),
                                    'entity_type'=>'ISSUE_ATTACHMENT','is_deleted'=>false,'is_uploaded'=>true,'is_archived'=>false,'size'=>$size,
                                    'attributes'=>json_encode(['name'=>$file['name'],'type'=>$file['type'],'size'=>$size],JSON_THROW_ON_ERROR),
                                    'storage_metadata'=>json_encode(['sha256'=>hash('sha256',$file['bytes']),'ContentType'=>$file['actual'],'ContentLength'=>$size],JSON_THROW_ON_ERROR)]);
                                \App\AttachmentSearch\IndexAttachment::enqueue('issue',$id);
                            }
                            return response()->json(['id'=>$issue->id]);
                        });
                    });
                } catch (HttpResponseException|HttpExceptionInterface $e) {
                    $code=$e instanceof HttpResponseException?$e->getResponse()->getStatusCode():$e->getStatusCode();
                    $data=$e instanceof HttpResponseException?json_decode($e->getResponse()->getContent(),true):null;
                    return self::log($box,$actor,($data['error']??'')==='required_custom_field'?'required_custom_field':($code===403?'sender_denied':'invalid_issue'));
                } catch (FilesystemException) {
                    Storage::disk('assets')->delete($objects);
                    $objects=[];
                    return self::log($box,$actor,'attachment_storage');
                }
                if ($result->getStatusCode()===429) return self::log($box,$actor,'throttled');
                return self::log($box,$actor,'accepted',$result->getData()->id,$hash);
            });
        } catch (\Throwable $e) {
            if ($objects) Storage::disk('assets')->delete($objects);
            throw $e;
        }
    }
}
