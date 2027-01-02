<?php
declare(strict_types=1);
require __DIR__.'/../app/Mcp/Guide.php';require __DIR__.'/../app/Mcp/Resolver.php';require __DIR__.'/../app/Mcp/DirectServer.php';
use App\Mcp\Guide; use App\Mcp\Resolver; use App\Mcp\DirectServer;
function yes(bool $v,string $why):void {if(!$v)throw new RuntimeException($why);}
$all=DirectServer::catalog();$names=array_column(array_map(fn($x)=>(array)$x,$all),'name');
$grouped=array_merge(...array_values(Guide::GROUPS));yes(count($grouped)===65&&count(array_unique($grouped))===65,'guide coverage and duplicates');
yes(!array_diff(array_diff($names,['get_tool_guide']),$grouped)&&!array_diff($grouped,$names),'all tools covered');
$r=[['id'=>5,'name'=>'نیروگاه راستین مهر آرمان نوین','capacity_mw'=>10,'code'=>'LAB-5'],['id'=>8,'name'=>'راستین مهر آرمان نوین','capacity_mw'=>15,'code'=>'LAB-8']];
$a=Resolver::projects($r,'نیروگاه ۱۰م راستين مهر آرمان نوين');yes($a['count']===1&&$a['matches'][0]['id']===5,'Arabic/Persian digits and capacity');
$a=Resolver::projects($r,'راستین مهر');yes($a['count']===2&&$a['selection_required'],'ambiguity not silently resolved');
$a=Resolver::projects($r,'راستین مهر',8);yes($a['count']===0,'no guessed result');
$i=[['id'=>6,'full_name'=>'محسن مغازه‌ای','role'=>'inspector','project_ids'=>[5],'is_active'=>1],['id'=>7,'full_name'=>'محسن مغازه ای','role'=>'inspector','project_ids'=>[8],'is_active'=>1]];
$a=Resolver::inspectors($i,'مهندس محسن مغازه ای',5);yes($a['count']===1&&$a['matches'][0]['id']===6,'inspector membership');
 $validate=new ReflectionMethod(DirectServer::class,"validate");
foreach($all as $t){$g=Guide::get($all,['tool'=>$t->name],false);yes($g['inputSchema']===$t->inputSchema&&isset($g['next'] )===false&&isset($g['after']),'schema/next '.$t->name);$validate->invoke(null,$g['example_only'],$t->inputSchema,true);}
$admin=DirectServer::catalog(true,['role'=>'admin','scopes'=>['read','write']]);$read=DirectServer::catalog(true,['role'=>'inspector','scopes'=>['read']]);
yes(count($admin)<20&&count($read)<count($admin),'compact scopes');yes(!in_array('delete_project',array_map(fn($x)=>$x->name,$admin),true),'destructive tools excluded');
echo "Lite catalog coverage (62 + 4), Persian lookup, exact scope, all guide schemas, compact roles passed\n";
