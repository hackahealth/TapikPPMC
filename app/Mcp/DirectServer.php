<?php
declare(strict_types=1);
namespace App\Mcp;

use App\Controllers\ApiController;

/** Stateless JSON-response Streamable HTTP MCP. No Worker or self-HTTP dependency. */
final class DirectServer
{
    public const MAX_BINARY = 5 * 1024 * 1024;
    public const MAX_REQUEST = 36 * 1024 * 1024;
    private const VERSIONS = ['2025-11-25','2025-06-18','2025-03-26'];
    private const ADMIN = ['sms_status','sms_credit','sms_lines','sms_history','sms_delivery','sms_test','sms_test_otp','sms_send','sms_configure','list_backups','run_backup','list_activity','verify_activity','ai_models'];
    // name => [exact controller action, path argument (or null), query keys, body selection].
    // '*' forwards only validated tool arguments; '-' excludes the path ID; array selects named keys.
    private const MAP = [
        'whoami'=>['me',null,[],[]],
        'list_projects'=>['projects',null,['status','county','q'],[]],
        'get_project'=>['project_','id',[],[]],
        'get_progress'=>['progress','id',['date'],[]],
        'approve_field_progress'=>['approveFieldProgress','id',[],'-'],
        'approve_admin_progress'=>['approveAdminProgress','id',[],'-'],
        'get_field_progress_history'=>['fieldProgressHistory','id',['limit','after'],[]],
        'get_documents'=>['documents','id',[],[]],
        'get_visits'=>['visits','id',[],[]],
        'get_visit'=>['visit','id',['type','limit','after'],[]],
        'get_visit_minutes'=>['visitMinutes','id',[],[]],
        'download_visit_minutes_docx'=>['visitMinutesDocx','id',[],[]],
        'download_visit_minutes_pdf'=>['visitMinutesPdf','id',[],[]],
        'get_project_gallery'=>['gallery','id',['type','limit','after'],[]],
        'view_visit_media'=>['mediaFile','id',[],[]],
        'create_visit'=>['createVisit','project_id',[],'-'],
        'preview_visit'=>['mcpPreviewVisit','project_id',[],'-'],
        'reschedule_visit'=>['rescheduleVisit','id',[],'-'],
        'set_visit_checks'=>['setVisitChecks','id',[],'-'],
        'upload_visit_media'=>['addVisitMedia','visit_id',[],'-'],
        'audio_to_report'=>['transcribe','id',[],['apply']],
        'write_visit_report'=>['visitReport','id',[],'-'],
        'setup_bot'=>['botSetup',null,[],'*'],
        'list_warnings'=>['warnings',null,[],[]],
        'get_forecast'=>['forecast',null,['months'],[]],
        'get_queue'=>['queue',null,[],[]],
        'list_reports'=>['reports',null,[],[]],
        'get_report'=>['report','id',[],[]],
        'create_report'=>['createReport',null,[],'*'],
        'refresh_report'=>['refreshReport','id',[],['scope']],
        'write_report_sections'=>['reportSections','id',[],['sections']],
        'upsert_projects'=>['upsertProjects',null,[],['projects']],
        'set_project_wbs_dates'=>['projectWbs','id',[],['items']],
        'upsert_user'=>['upsertUser',null,[],'*'],
        'list_pending'=>['pending',null,[],[]],
        'get_progress_report'=>['progressReport','id',[],[]],
        'review_progress_report'=>['reviewProgressReport','id',[],'*'],
        'review_document'=>['reviewDocument','id',[],'*'],
        'review_schedule'=>['reviewSchedule','id',[],'*'],
        'review_visit'=>['reviewVisit','id',[],'*'],
        'list_users'=>['users',null,[],[]],
        'delete_user'=>['deleteUser','id',[],[]],
        'delete_project'=>['deleteProject','id',[],[]],
        'get_settings'=>['settings',null,[],[]],
        'update_settings'=>['updateSettings',null,[],['settings']],
        'check_update'=>['checkUpdate',null,[],[]],
        'apply_update'=>['applyUpdate',null,[],['version']],
        'reset_data'=>['resetData',null,[],['confirm']],
        'decide_quarantine_media'=>['decideMedia','id',[],'*'],
    ];

    private const LITE_READ = ['whoami','find_project','find_inspector','get_project','get_progress','get_visits','get_visit','get_visit_minutes','list_reports','get_report'];
    private const LITE_WRITE = ['preview_visit','create_visit','reschedule_visit','write_visit_report','set_visit_checks','create_report','write_report_sections'];
    private static function rawCatalog(): array {
        $items=json_decode((string)file_get_contents(__DIR__.'/catalog.json'), false, 128, JSON_THROW_ON_ERROR);
        $extra=json_decode(<<<'JSON'
[
 {"name":"get_tool_guide","description":"راهنمای داخلی ابزارها؛ بدون آرگومان شروع، topic برای فرایند یا tool برای schema و نمونه غیرقابل اجرا. خواندنی.","inputSchema":{"type":"object","properties":{"topic":{"type":"string","enum":["projects","progress","visits","reports","accounts","system","sms"]},"tool":{"type":"string","maxLength":80}},"additionalProperties":false}},
 {"name":"find_project","description":"جستجوی منعطف نام فارسی، کد و ظرفیت فقط در محدوده مجاز. نام/ظرفیت/ID واقعی را انتخاب کنید؛ هرگز حدس نزنید.","inputSchema":{"type":"object","properties":{"query":{"type":"string","minLength":1,"maxLength":200},"capacity_mw":{"type":"number","minimum":0}},"required":["query"],"additionalProperties":false}},
 {"name":"find_inspector","description":"جستجوی بازرس فعال با نام؛ مدیر/کنترلر فقط در حدود دسترسی. project_id از find_project، نه حدس. نتیجه صفر یا چندگانه نیازمند بررسی.","inputSchema":{"type":"object","properties":{"query":{"type":"string","minLength":1,"maxLength":200},"project_id":{"type":"integer","minimum":1}},"required":["query"],"additionalProperties":false}}
]
JSON, false, 128, JSON_THROW_ON_ERROR);
        return array_merge($items,$extra);
    }
    public static function catalog(bool $lite=false,?array $identity=null): array {
        $items=self::rawCatalog();
        $create=null;foreach($items as $item)if($item->name==='create_visit')$create=$item;
        if($create!==null){
            $preview=json_decode(json_encode($create,JSON_THROW_ON_ERROR),false,128,JSON_THROW_ON_ERROR);
            $preview->name='preview_visit';$preview->description='پیش‌نمایش فقط‌خواندنی بازدید، تطبیق پروژه و بازرس و تاریخ و بازدید تکراری؛ کد preview_hash جهت ثبت Lite. نیازمند write scope برای بررسی امکان ثبت؛ هیچ بازدیدی ساخته نمی‌شود.';
            $preview->inputSchema->required=array_values(array_unique(array_merge($preview->inputSchema->required??[],['inspector_id'])));
            $items[]=$preview;
        }
        if($lite){
            $allowed=array_merge(['get_tool_guide'],self::LITE_READ);
            $role=$identity['role']??'';$scopes=$identity['scopes']??[];
            if(!in_array($role,['admin','controller'],true))$allowed=array_diff($allowed,['find_inspector']);
            if(in_array('write',$scopes,true)&&in_array($role,['admin','controller','inspector'],true))$allowed=array_merge($allowed,self::LITE_WRITE);
            if(!in_array($role,['admin','controller'],true))$allowed=array_diff($allowed,['create_report','write_report_sections']);
            $items=array_values(array_filter($items,fn($t)=>in_array($t->name,$allowed,true)));
        }
        if($lite)foreach($items as $t)if($t->name==='create_visit'){
            $t->inputSchema->required=array_values(array_unique(array_merge($t->inputSchema->required??[],['inspector_id','preview_hash','confirm'])));
            $t->inputSchema->properties->preview_hash=(object)['type'=>'string','pattern'=>'^[a-f0-9]{64}$','description'=>'از preview_visit با همان ورودی‌ها'];
            $t->inputSchema->properties->confirm=(object)['type'=>'boolean','enum'=>[true],'description'=>'فقط پس از تأیید صریح کاربر'];
            $t->description.=' ابتدا preview_visit، سپس نام/تاریخ/بازرس را با کاربر تطبیق دهید و preview_hash و confirm=true را ارسال کنید.';
        }
        return array_map([Guide::class,'decorate'],$items);
    }
    private static function rpcError(mixed $id,int $code,string $message): array {
        return ['jsonrpc'=>'2.0','id'=>$id,'error'=>['code'=>$code,'message'=>$message]];
    }
    private static function result(mixed $id,mixed $data): array {
        return ['jsonrpc'=>'2.0','id'=>$id,'result'=>$data];
    }
    private static function toolError(string $message,string $code='invalid_arguments',?int $status=null): array {
        return ['content'=>[['type'=>'text','text'=>$message]],'structuredContent'=>['ok'=>false,'error'=>$code,'http_status'=>$status,'message'=>$message,'next'=>'get_tool_guide; correct the input or check permission; do not claim success.'],'isError'=>true];
    }
    private static function apiError(ApiResponse $r): array {
        $raw=is_array($r->data)?($r->data['error']??null):null;
        $code=is_string($raw)&&preg_match('/^[a-z][a-z0-9_]{0,62}$/D',$raw)?$raw:'api_rejected';
        return self::toolError('API rejected request (HTTP '.$r->status.'): '.$code,$code,$r->status);
    }

    /** Validate the schema's supported keywords and reject unknown top-level arguments. */
    private static function validate(mixed $v, object $s, bool $top = false, string $path = "arguments"): void
    {
        $types = (array)($s->type ?? []);
        $type = match(true) {is_object($v)=>'object',is_array($v)=>'array',is_string($v)=>'string',is_bool($v)=>'boolean',is_int($v)=>'integer',is_float($v)=>'number',$v===null=>'null',default=>'invalid'};
        if ($types && !in_array($type,$types,true) && !($type==='integer' && in_array('number',$types,true))) throw new \InvalidArgumentException('Invalid argument type at '.$path.'; expected '.implode('|',$types));
        if (isset($s->enum) && !in_array($v,$s->enum,true)) throw new \InvalidArgumentException('Invalid argument value at '.$path);
        if (is_object($v)) {
            foreach ($s->required ?? [] as $k) if (!property_exists($v,$k)) throw new \InvalidArgumentException('Missing required argument: '.$path.'.'.$k);
            foreach (get_object_vars($v) as $k=>$val) {
                if (isset($s->properties->{$k})) self::validate($val,$s->properties->{$k},false,$path.'.'.$k);
                elseif (is_object($s->additionalProperties ?? null)) self::validate($val,$s->additionalProperties,false,$path.'.<key>');
                elseif ($top || ($s->additionalProperties ?? true) === false) throw new \InvalidArgumentException('Unknown argument at '.$path);
            }
        }
        if (is_array($v)) {
            if (count($v)<($s->minItems??0) || count($v)>($s->maxItems??PHP_INT_MAX)) throw new \InvalidArgumentException('Invalid array size at '.$path);
            if (isset($s->items)) foreach ($v as $i=>$item) self::validate($item,$s->items,false,$path.'['.$i.']');
        }
        if (is_int($v)||is_float($v)) if (!is_finite((float)$v)||$v<($s->minimum??-INF)||$v>($s->maximum??INF)) throw new \InvalidArgumentException('Invalid numeric range at '.$path);
        if (is_string($v)) {
            $len=mb_strlen($v,'UTF-8');
            if ($len<($s->minLength??0)||$len>($s->maxLength??PHP_INT_MAX)) throw new \InvalidArgumentException('Invalid string length at '.$path);
            if (isset($s->pattern) && !preg_match('~'.str_replace('~','\\~',$s->pattern).'~uD',$v)) throw new \InvalidArgumentException('Invalid string format at '.$path);
        }
    }

    /** Capture exactly one authenticated existing API action. No dynamic method from client input. */
    private static function invoke(string $action, array $body, array $query = [], ?string $arg = null): ApiResponse
    {
        $previousGet=$_GET;
        $_GET=$query; // no URL token, GET inputs from the named allowlist only
        try {
            $controller=new ApiController($body);
            if ($arg===null) $controller->$action(); else $controller->$action($arg);
            throw new \RuntimeException('API action did not return');
        } catch (ApiResponse $response) { return $response; }
        finally { $_GET=$previousGet; }
    }

    public static function authorize(): bool
    {
        $h=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
        if ($h === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $key=>$value) if (strtolower($key)==='authorization') $h=$value;
        }
        if (!is_string($h)||!preg_match('/^Bearer\s+\S+$/iD',$h)) return false;
        // Exact token, scopes, account state and revocation as REST.
        $r=self::invoke('me',[]);
        return $r->status===200;
    }

    private static function runTool(string $name, object $args,bool $lite=false,?array $identity=null): array
    {
        $tool=null;
        foreach (self::catalog($lite,$identity) as $candidate) if ($candidate->name===$name) { $tool=$candidate; break; }
        if (!$tool) return self::toolError('Unknown or unavailable tool; use tools/list','tool_unavailable');
        try {
            self::validate($args,$tool->inputSchema,true);
            $a=json_decode(json_encode($args,JSON_THROW_ON_ERROR),true,128,JSON_THROW_ON_ERROR);
            if ($name==='get_tool_guide') {
                $data=Guide::get(self::catalog($lite,$identity),$a,$lite);
                return ['content'=>[['type'=>'text','text'=>json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]],'structuredContent'=>$data];
            }
            if ($name==='find_project'||$name==='find_inspector') {
                $source=self::invoke($name==='find_project'?'mcpProjectChoices':'users',[]);
                if($source->status!==200)return self::apiError($source);
                $data=$name==='find_project'?Resolver::projects($source->data['projects']??[],$a['query'],$a['capacity_mw']??null):Resolver::inspectors($source->data['users']??[],$a['query'],$a['project_id']??null);
                return ['content'=>[['type'=>'text','text'=>json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]],'structuredContent'=>$data];
            }
            
            if (in_array($name,self::ADMIN,true)) {
                $r=self::invoke('connectorAdmin',$a+['action'=>$name]);
            } else {
                if (!isset(self::MAP[$name])) throw new \RuntimeException('Unmapped tool');
                [$action,$idKey,$queryKeys,$bodyMode]=self::MAP[$name];
                if($lite&&$name==='create_visit')$action='mcpGuardedVisit';
                $id=$idKey===null?null:(string)$a[$idKey];
                if ($id!==null && ($id===''||strlen($id)>200||preg_match('~[\x00-\x1f/\\\\]~',$id))) throw new \InvalidArgumentException('Invalid identifier');
                $query=[];
                foreach ($queryKeys as $key) if (isset($a[$key])&&$a[$key]!=='') $query[$key]=(string)$a[$key];
                $body=match($bodyMode) {'*'=>$a,'-'=>array_diff_key($a,[$idKey=>true]),default=>array_intersect_key($a,array_flip($bodyMode))};
                if ($name==='audio_to_report') $body['apply']=$a['apply']??true;
                if ($name==='refresh_report') $body['scope']=$a['scope']??'media';
                if ($name==='upload_visit_media') {
                    $raw=$body['data_base64']??'';
                    if (str_starts_with($raw,'data:')) {
                        $pos=strpos($raw,','); if ($pos===false) throw new \InvalidArgumentException('Invalid data URL');
                        $raw=substr($raw,$pos+1);
                    }
                    $raw=preg_replace('/\s+/','',$raw);
                    if ($raw===''||strlen($raw)>34952536) throw new \InvalidArgumentException('Invalid or oversized base64');
                    $decoded=base64_decode($raw,true);
                    if ($decoded===false||strlen($decoded)>25*1024*1024) throw new \InvalidArgumentException('Invalid or oversized base64');
                    unset($decoded);
                    $body['data_base64']=$raw;
                }
                $r=self::invoke($action,$body,$query,$id);
            }
            if ($r->status<200||$r->status>=300) {
                if ($r->status===413 && in_array($name,['view_visit_media','download_visit_minutes_docx','download_visit_minutes_pdf'],true))
                    return self::toolError('File exceeds 5 MiB. Use the private API with the authorized Bearer.');
                // Do not leak exceptions, internal paths, passwords or database details.
                return self::apiError($r);
            }
            if ($r->mime!==null) {
                $bytes=$r->data;
                if (!is_string($bytes)||strlen($bytes)>self::MAX_BINARY) return self::toolError('File exceeds 5 MiB. Use the private API with the authorized Bearer.');
                $data=base64_encode($bytes);$mime=$r->mime;
                $uri=match($name){'download_visit_minutes_docx'=>'ppmc://minutes/'.rawurlencode($id).'.docx','download_visit_minutes_pdf'=>'ppmc://minutes/'.rawurlencode($id).'.pdf',default=>'ppmc://media/'.rawurlencode($id)};
                $content=preg_match('~^image/(jpeg|png|gif|webp)$~',$mime)?['type'=>'image','data'=>$data,'mimeType'=>$mime]:
                    (str_starts_with($mime,'audio/')?['type'=>'audio','data'=>$data,'mimeType'=>$mime]:['type'=>'resource','resource'=>['uri'=>$uri,'mimeType'=>$mime,'blob'=>$data]]);
                return ['content'=>[$content,['type'=>'text','text'=>'File received ('.strlen($bytes).' bytes)']]];
            }
            return ['content'=>[['type'=>'text','text'=>json_encode($r->data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]],'structuredContent'=>$r->data];
        } catch (\InvalidArgumentException $e) { return self::toolError($e->getMessage()); }
          catch (\Throwable) { return self::toolError('Internal tool failure'); }
    }

    /** Single-message request. Notifications cannot invoke a tool. */
    public static function rpc(mixed $m,bool $lite=false): ?array
    {
        if (!is_object($m)||($m->jsonrpc??null)!=='2.0'||!is_string($m->method??null)) return self::rpcError(null,-32600,'Invalid Request');
        if (!property_exists($m,'id')) return null;
        $id=$m->id;
        if (!is_int($id)&&!is_string($id)) return self::rpcError(null,-32600,'Invalid Request ID');
        $p=$m->params??(object)[];
        if (!is_object($p)) return self::rpcError($id,-32602,'Invalid params');
        $identity=null;
        if($lite){$me=self::invoke('me',[]);if($me->status!==200)return self::rpcError($id,-32001,'Authorization unavailable');$identity=$me->data;}
        return match($m->method) {
            'initialize'=>self::result($id,['protocolVersion'=>in_array($p->protocolVersion??null,self::VERSIONS,true)?$p->protocolVersion:self::VERSIONS[0],
                'capabilities'=>['tools'=>['listChanged'=>false]],'serverInfo'=>['name'=>$lite?'tapikppmc-lite':'tapikppmc-direct','version'=>APP_VERSION], 'instructions'=>Guide::instructions($lite)]),
            'ping'=>self::result($id,(object)[]),
            'tools/list'=>self::result($id,['tools'=>self::catalog($lite,$identity)]),
            'tools/call'=>is_string($p->name??null)&&is_object($p->arguments??(object)[])
                ?self::result($id,self::runTool($p->name,$p->arguments??(object)[],$lite,$identity)):self::rpcError($id,-32602,'Invalid tool call'),
            'resources/list'=>self::result($id,['resources'=>[]]),
            'prompts/list'=>self::result($id,['prompts'=>[]]),
            default=>self::rpcError($id,-32601,'Method not found'),
        };
    }

    public static function versionAllowed(string $version): bool { return $version===''||in_array($version,self::VERSIONS,true); }
}
