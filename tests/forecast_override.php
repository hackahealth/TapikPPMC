<?php
declare(strict_types=1);
function latin_digits(string $s):string {return $s;}
require __DIR__.'/../app/Core/Jalali.php';
require __DIR__.'/../app/Services/ForecastService.php';
use App\Services\ForecastService as F;
$p=['operating_mw'=>0,'forecast_override_date'=>'2027-01-10','connection_permit_validity'=>'1405/07/30'];
$s=['actual'=>92]; $leaf=['3.1.1'=>100,'3.1.3'=>100];
$resolve=fn($p,$s,$leaf,$a='2027-01-29')=>F::resolve($p,$s,$leaf,$a,'2026-12-29','2027-06-29');
$check=function($result,$date,$category){if ($result[0]!==$date||$result[1]!==$category) throw new RuntimeException(json_encode($result,JSON_UNESCAPED_UNICODE));};
$r=$resolve($p,$s,$leaf); $check($r,'2027-01-10','likely');
if(count($r[2])!==3)throw new RuntimeException('risk notes missing');
$check($resolve(array_replace($p,['forecast_override_date'=>null]),$s,$leaf),'2027-01-29','likely');
$check($resolve(array_replace($p,['connection_permit_validity'=>'2027-12-31']),$s,$leaf,'2027-01-10'),'2027-01-10','certain');
$check($resolve(array_replace($p,['connection_permit_validity'=>'صادر نشده']),$s,$leaf),'2027-01-10','unlikely');
$check($resolve(array_replace($p,['forecast_override_date'=>'2026-12-20']),$s,$leaf),'2026-12-20','unlikely');
$check($resolve($p,['actual'=>12],$leaf),'2027-01-10','unlikely');
echo "forecast override tests passed\n";
