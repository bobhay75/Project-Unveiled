<?php
declare(strict_types=1);
define('PU_MEMBERS_ENTRY',true);require __DIR__.'/../../members/core.php';
$n=0;function ok(bool $x,string $name):void{global $n;if(!$x)throw new RuntimeException('FAIL '.$name);echo 'PASS '.$name.PHP_EOL;$n++;}
function rejects(callable $fn,int $code,string $name):void{try{$fn();}catch(RuntimeException $e){ok($e->getCode()===$code,$name);return;}ok(false,$name);}
$now=time();$c=['plans'=>['reader'=>'P-123456789012','supporter'=>'P-223456789012','patron'=>'P-323456789012']];
$m=['id'=>'member-1','tier'=>'reader','subscription'=>'I-TEST1234','cancelled'=>0];
$sub=['id'=>$m['subscription'],'custom_id'=>$m['id'],'plan_id'=>$c['plans']['reader'],'status'=>'ACTIVE','quantity'=>'1','billing_info'=>['last_payment'=>['time'=>gmdate('c',$now-3600),'amount'=>['currency_code'=>'USD','value'=>'9.00']],'next_billing_time'=>gmdate('c',$now+28*86400)]];
$tx=['transactions'=>[['status'=>'COMPLETED','time'=>gmdate('c',$now-3600),'amount_with_breakdown'=>['gross_amount'=>['currency_code'=>'USD','value'=>'9.00']]]]];
ok(pu_verified($m,$sub,$tx,$c,$now),'verified current completed payment');
foreach(['APPROVAL_PENDING','SUSPENDED','CANCELLED','EXPIRED'] as $status){$s=$sub;$s['status']=$status;ok(!pu_verified($m,$s,$tx,$c,$now),'denied '.$status);}
foreach(['id'=>'I-OTHER123','custom_id'=>'other','plan_id'=>$c['plans']['patron'],'quantity'=>'2','plan_overridden'=>true] as $key=>$value){$s=$sub;$s[$key]=$value;ok(!pu_verified($m,$s,$tx,$c,$now),'denied mismatch '.$key);}
$s=$sub;$s['billing_info']['last_payment']['amount']['value']='0.00';ok(!pu_verified($m,$s,$tx,$c,$now),'zero payment denied');
$s=$sub;$s['billing_info']['last_payment']['time']=gmdate('c',$now-40*86400);ok(!pu_verified($m,$s,$tx,$c,$now),'stale payment denied');
$s=$sub;$s['billing_info']['next_billing_time']=gmdate('c',$now-1);ok(!pu_verified($m,$s,$tx,$c,$now),'expired billing period denied');
$t=$tx;$t['transactions'][0]['status']='REFUNDED';ok(!pu_verified($m,$sub,$t,$c,$now),'refunded transaction denied');
$t=$tx;$t['transactions'][0]['amount_with_breakdown']['gross_amount']['currency_code']='EUR';ok(!pu_verified($m,$sub,$t,$c,$now),'wrong currency denied');
ok(!pu_verified($m,$sub,[],$c,$now),'no transaction denied');
$cancel=$m;$cancel['cancelled']=1;ok(!pu_verified($cancel,$sub,$tx,$c,$now),'locally cancelled denied');
$plan=['id'=>$c['plans']['reader'],'status'=>'ACTIVE','billing_cycles'=>[['tenure_type'=>'REGULAR','total_cycles'=>0,'frequency'=>['interval_unit'=>'MONTH','interval_count'=>1],'pricing_scheme'=>['fixed_price'=>['currency_code'=>'USD','value'=>'9.00']]]]];
ok(pu_plan_valid($plan,$plan['id'],'9.00'),'valid unlimited monthly plan');
ok(!pu_plan_valid($plan,$plan['id'],'19.00'),'wrong price denied');
$trial=$plan;$trial['billing_cycles'][]=$trial['billing_cycles'][0];ok(!pu_plan_valid($trial,$plan['id'],'9.00'),'trial plan denied');
$setup=$plan;$setup['payment_preferences']['setup_fee']=['currency_code'=>'USD','value'=>'1.00'];ok(!pu_plan_valid($setup,$plan['id'],'9.00'),'setup charge denied');
$tax=$plan;$tax['taxes']['percentage']='10';ok(!pu_plan_valid($tax,$plan['id'],'9.00'),'unadvertised tax denied');
ok(pu_approval(['links'=>[['rel'=>'approve','href'=>'https://www.sandbox.paypal.com/approve']]],'sandbox')==='https://www.sandbox.paypal.com/approve','sandbox approval approved');
foreach(['https://evil.example/','https://www.paypal.com/approve','https://x@www.sandbox.paypal.com/approve','http://www.sandbox.paypal.com/approve'] as $url)rejects(fn()=>pu_approval(['links'=>[['rel'=>'approve','href'=>$url]]],'sandbox'),502,'hostile or foreign environment approval blocked');
rejects(fn()=>pu_name('abc<script>'),422,'invalid username');rejects(fn()=>pu_password('short'),422,'short password denied');
$dir=sys_get_temp_dir().'/pu-members-test-'.bin2hex(random_bytes(8));mkdir($dir,0700);try{
$d=pu_db(['private_dir'=>$dir]);$r=pu_register($d,'reader','test-long-password');$u=pu_account($d,$r['id']);ok(password_verify('test-long-password',$u['password']),'password hash works');ok(password_verify($r['recovery'],$u['recovery']),'recovery hash works');ok($u['password']!=='test-long-password','no plaintext password');rejects(fn()=>pu_register($d,'reader','test-long-password'),409,'duplicate user denied');
pu_limit($d,'daily-user',2,86400);pu_limit($d,'daily-user',2,86400);rejects(fn()=>pu_limit($d,'daily-user',2,86400),429,'AI quota fails closed');
}finally{unset($d);foreach(glob($dir.'/*') as $f)unlink($f);rmdir($dir);}
$source=['excerpt'=>'chapter text','url'=>'/book/read/chapter-01.html#start-reading','works'=>'/book/read/appendix-e.html'];$config=['ai_key'=>str_repeat('x',24)];
$out=pu_ai($config,'question',$source,function($url,$headers,$raw,$method){$p=json_decode($raw,true);ok($p['store']===false&&$p['max_output_tokens']===600,'AI bounded and store disabled');ok(str_contains($p['input'],'chapter text'),'grounded prompt');$part=['type'=>'output_text','text'=>'fixture answer']; $message=['content'=>[$part]]; return ['status'=>'completed','output'=>[$message]];});
ok($out==='fixture answer','AI fixture output');
rejects(fn()=>pu_ai($config,'question',$source,fn()=>['status'=>'incomplete']),502,'incomplete AI denied');
// Sandbox acceptance command: missing config and live mode must stop without provider calls.
$cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../../scripts/member-sandbox-acceptance.php');
$lines=[];$rc=0;exec("PU_MEMBERS_CONFIG='' ".$cmd.' 2>&1',$lines,$rc);
ok($rc===2&&str_contains(implode("\n",$lines),'BLOCKED: sandbox configuration'),'sandbox CLI missing configuration blocked');
$dir=sys_get_temp_dir().'/pu-sandbox-test-'.bin2hex(random_bytes(8));mkdir($dir,0700);
$privateConfig=$dir.'/fixture.php';
try{
    $cfg=['enabled'=>true,'mode'=>'live','live_approved'=>true,'origin'=>'https://bobsome1.com','private_dir'=>$dir,'client_id'=>str_repeat('x',24),'client_secret'=>str_repeat('y',24),'rate_secret'=>str_repeat('z',24),'plans'=>$c['plans']];
    file_put_contents($privateConfig,'<?php return '.var_export($cfg,true).';');chmod($privateConfig,0600);
    $lines=[];exec('PU_MEMBERS_CONFIG='.escapeshellarg($privateConfig).' '.$cmd.' 2>&1',$lines,$rc);
    ok($rc===2&&str_contains(implode("\n",$lines),'sandbox mode is required; no PayPal request sent'),'sandbox CLI refuses configured live mode');
    $lines=[];exec('PU_MEMBERS_CONFIG='.escapeshellarg($privateConfig).' '.$cmd.' --expect=paid 2>&1',$lines,$rc);
    ok($rc===2&&str_contains(implode("\n",$lines),'Usage:'),'sandbox CLI requires explicit test account and expected result');
}finally{unlink($privateConfig);rmdir($dir);}
echo "$n checks passed".PHP_EOL;
