<?php
declare(strict_types=1);
use App\Mcp\DirectServer;
use App\Core\Config;

require __DIR__.'/app/bootstrap.php';
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

function mcp_reply(int $status, mixed $data = null): never {
    http_response_code($status);
    if ($data!==null) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}
function mcp_problem(int $status,int $code,string $message): never {
    mcp_reply($status,['jsonrpc'=>'2.0','id'=>null,'error'=>['code'=>$code,'message'=>$message]]);
}
// Validate against installation configuration, not the untrusted Host header.
$url=parse_url((string)Config::get('app.url',''));
$expected=is_array($url)&&($url['scheme']??'')==='https'&&isset($url['host'])
    ?'https://'.strtolower($url['host']).(isset($url['port'])&&$url['port']!==443?':'.$url['port']:''):'';
$origin=$_SERVER['HTTP_ORIGIN']??null;
if ($origin!==null && ($expected===''||!hash_equals($expected,$origin))) mcp_problem(403,-32000,'Origin not allowed');
if ($expected==='') mcp_problem(503,-32000,'Configure HTTPS app.url');
// The deployment must terminate HTTPS at the site; never trust a client supplied forwarded-proto.
if (empty($_SERVER['HTTPS']) || strtolower((string)$_SERVER['HTTPS'])==='off') mcp_problem(403,-32000,'HTTPS required');

if (($_SERVER['REQUEST_METHOD']??'')!=='POST') {header('Allow: POST');mcp_reply(405);}
if (!DirectServer::versionAllowed($_SERVER['HTTP_MCP_PROTOCOL_VERSION']??'')) mcp_problem(400,-32600,'Unsupported protocol version');
if (!preg_match('~^application/json(?:\s*;|$)~i',$_SERVER['CONTENT_TYPE']??'')) mcp_problem(415,-32600,'Use application/json');
try {
    if (!DirectServer::authorize()) {
        header('WWW-Authenticate: Bearer');
        mcp_problem(401,-32001,'Valid API Bearer token required');
    }
} catch (\Throwable) { mcp_problem(503,-32000,'Authentication unavailable'); }
if ((int)($_SERVER['CONTENT_LENGTH']??0)>DirectServer::MAX_REQUEST) mcp_problem(413,-32600,'Request too large');
$body=file_get_contents('php://input',false,null,0,DirectServer::MAX_REQUEST+1);
if ($body===false||strlen($body)>DirectServer::MAX_REQUEST) mcp_problem(413,-32600,'Request too large');
try { $message=json_decode($body,false,128,JSON_THROW_ON_ERROR); }
catch (\JsonException) { mcp_problem(400,-32700,'Parse error'); }
try {
    $out=DirectServer::rpc($message,defined('PPMC_MCP_LITE') && PPMC_MCP_LITE);
    if ($out===null) mcp_reply(202);
    mcp_reply(200,$out);
} catch (\Throwable) { mcp_problem(500,-32603,'Internal error'); }
