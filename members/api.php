<?php
declare(strict_types=1);
define('PU_MEMBERS_ENTRY',true);require __DIR__.'/core.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');
function pu_reply(array $r,int $status=200): never {http_response_code($status);echo json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);exit;}
function pu_login(PDO $db,string $id): void {session_regenerate_id(true);$_SESSION=['id'=>$id,'auth_version'=>hash('sha256',pu_account($db,$id)['password']),'csrf'=>bin2hex(random_bytes(32)),'until'=>time()+7200];}
try{
    $method=$_SERVER['REQUEST_METHOD']??'';
    if(!in_array($method,['GET','POST'],true))pu_fail('Method not allowed.',405);
    $c=pu_config();$d=pu_db($c);
    $sessions=$c['private_dir'].'/sessions';if(!is_dir($sessions)&&!@mkdir($sessions,0700)&&!is_dir($sessions))pu_fail('Sessions unavailable.');
    if(is_link($sessions)||realpath($sessions)!==$sessions||(fileperms($sessions)&0777)!==0700)pu_fail('Sessions unavailable.');
    ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');ini_set('session.gc_maxlifetime','7200');
    session_save_path($sessions);session_name('PU_MEMBERS');session_set_cookie_params(['lifetime'=>0,'path'=>'/members/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);session_start();
    if(($_SESSION['until']??0)<time()){$_SESSION=[];session_regenerate_id(true);}
    $_SESSION['csrf']??=bin2hex(random_bytes(32));$_SESSION['until']??=time()+7200;
    $m=isset($_SESSION['id'])?pu_account($d,$_SESSION['id']):null;
    if($m && !hash_equals(hash('sha256',$m['password']),(string)($_SESSION['auth_version']??''))){$_SESSION=[];session_regenerate_id(true);pu_fail('Sign in again.',401);}
    if($method==='GET'){
        $view=['ok'=>true,'available'=>true,'csrf'=>$_SESSION['csrf'],'name'=>$m['name']??null,'tier'=>$m['tier']??null,'has_subscription'=>!empty($m['subscription']),'pending_start'=>!empty($m['request_id']),'cancelled'=>!empty($m['cancelled']),'ai_enabled'=>!empty($c['ai_key'])];
        pu_reply($view);
    }
    if(($_SERVER['HTTP_ORIGIN']??'')!==$c['origin']||($_SERVER['HTTP_SEC_FETCH_SITE']??'')==='cross-site'||!hash_equals($_SESSION['csrf'],(string)($_SERVER['HTTP_X_CSRF_TOKEN']??'')))pu_fail('Refresh the page and try again.',403);
    if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')pu_fail('JSON required.',415);
    $raw=file_get_contents('php://input',false,null,0,8193);if(!is_string($raw)||strlen($raw)>8192)pu_fail('Request too large.',413);
    try{$v=json_decode($raw,true,12,JSON_THROW_ON_ERROR);}catch(JsonException){pu_fail('Invalid request.',400);}
    if(!is_array($v))pu_fail('Invalid request.',400);$a=$v['action']??'';
    $peer=hash_hmac('sha256',$_SERVER['REMOTE_ADDR']??'unknown',$c['rate_secret']);
    if(in_array($a,['register','login','recover'],true)){
        pu_limit($d,'auth-global',160,900);pu_limit($d,'auth-'.$peer,8,900);$n=pu_name($v['name']??null);$p=pu_password($v['password']??null);
        if($a==='register'){$r=pu_register($d,$n,$p);pu_login($d,$r['id']);pu_reply(['ok'=>true,'recovery'=>$r['recovery']]);}
        $u=pu_row($d,'SELECT * FROM members WHERE name=?',[$n]);
        if($a==='login'){if(!$u||!password_verify($p,$u['password']))pu_fail('Sign-in not accepted.',401);pu_login($d,$u['id']);pu_reply(['ok'=>true]);}
        $code=pu_text($v['recovery']??null,48);
        if(!$u||!password_verify($code,$u['recovery']))pu_fail('Recovery not accepted.',401);
        $new=bin2hex(random_bytes(24));$hash=password_hash($new,PASSWORD_DEFAULT);
        $stmt=$d->prepare('UPDATE members SET password=?,recovery=? WHERE id=? AND recovery=?');$stmt->execute([password_hash($p,PASSWORD_DEFAULT),$hash,$u['id'],$u['recovery']]);if($stmt->rowCount()!==1)pu_fail('Recovery already used.',409);
        pu_login($d,$u['id']);pu_reply(['ok'=>true,'recovery'=>$new]);
    }
    if(!$m)pu_fail('Sign in first.',401);
    if($a==='logout'){$_SESSION=[];session_destroy();pu_reply(['ok'=>true]);}
    if($a==='subscribe'){
        pu_limit($d,'checkout-'.$m['id'],6,900);$tier=pu_text($v['tier']??null,16);if(!isset(PU_TIERS[$tier]))pu_fail('Choose a contribution.',422);
        if($m['cancelled'])pu_fail('Contact the owner to restart your cancelled membership.',409);
        if($m['subscription']){
            if($m['tier']!==$tier)pu_fail('A membership already exists; do not create a second payment.',409);
            $remote=pu_paypal($c,'GET','/v1/billing/subscriptions/'.$m['subscription']);
            if(($remote['status']??null)!=='APPROVAL_PENDING')pu_fail('A subscription already exists. Check membership status instead.',409);
            if(!is_string($m['approval']))pu_fail('Existing subscription requires owner review.',409);
            pu_reply(['ok'=>true,'approval'=>pu_approval(['links'=>[['rel'=>'approve','href'=>$m['approval']]]],$c['mode'])]);
        }
        $plan=pu_paypal($c,'GET','/v1/billing/plans/'.$c['plans'][$tier]);if(!pu_plan_valid($plan,$c['plans'][$tier],PU_TIERS[$tier]))pu_fail('PayPal plan price or terms did not match. No checkout opened.',409);
        $d->exec('BEGIN IMMEDIATE');try{
            $m=pu_account($d,$m['id']);
            if($m['cancelled']||$m['subscription']||($m['request_id']&&($m['tier']!==$tier||time()-(int)$m['started']>3600)))pu_fail('An existing checkout needs owner review.',409);
            if(!$m['request_id']){pu_run($d,'UPDATE members SET tier=?,request_id=?,started=? WHERE id=?',[$tier,bin2hex(random_bytes(16)),time(),$m['id']]);$m=pu_account($d,$m['id']);}
            $d->exec('COMMIT');
        }catch(Throwable $e){$d->exec('ROLLBACK');throw $e;}
        $r=pu_paypal($c,'POST','/v1/billing/subscriptions',['plan_id'=>$c['plans'][$tier],'custom_id'=>$m['id'],'quantity'=>'1','application_context'=>['brand_name'=>'Project Unveiled','user_action'=>'SUBSCRIBE_NOW','return_url'=>$c['origin'].'/members/','cancel_url'=>$c['origin'].'/members/']],$m['request_id']);
        if(!pu_sub_id($r['id']??null))pu_fail('Subscription creation needs owner review.',502);$url=pu_approval($r,$c['mode']);
        $st=$d->prepare('UPDATE members SET subscription=?,approval=? WHERE id=? AND request_id=? AND (subscription IS NULL OR subscription=?)');$st->execute([$r['id'],$url,$m['id'],$m['request_id'],$r['id']]);if($st->rowCount()!==1)pu_fail('Checkout state changed. Contact the owner.',409);
        pu_reply(['ok'=>true,'approval'=>$url]);
    }
    if($a==='cancel'){
        if(!pu_sub_id($m['subscription'])||$m['cancelled'])pu_fail('No cancellable subscription.',409);
        $remote=pu_paypal($c,'GET','/v1/billing/subscriptions/'.$m['subscription']);
        if(($remote['custom_id']??null)!==$m['id']||($remote['id']??null)!==$m['subscription'])pu_fail('Subscription ownership not verified.',409);
        if(!in_array($remote['status']??'',['CANCELLED','EXPIRED'],true))pu_paypal($c,'POST','/v1/billing/subscriptions/'.$m['subscription'].'/cancel',['reason'=>'Member requested cancellation']);
        pu_run($d,'UPDATE members SET cancelled=1 WHERE id=?',[$m['id']]);pu_reply(['ok'=>true]);
    }
    if(!in_array($a,['room','post','ask','remove_post'],true))pu_fail('Unknown action.',400);
    pu_limit($d,'check-'.$m['id'],30,900);
    if(!pu_paid($m,$c))pu_fail('No current verified paid membership. If you just approved PayPal, wait and try again.',402);
    if($a==='room'){
        $posts=$d->query("SELECT p.id,m.name,p.body,p.created FROM posts p JOIN members m ON m.id=p.member WHERE p.state='approved' ORDER BY p.id DESC LIMIT 50")->fetchAll();
        $q=$d->prepare("SELECT id,body,state,created FROM posts WHERE member=? AND state='pending' ORDER BY id DESC LIMIT 20");$q->execute([$m['id']]);
        pu_reply(['ok'=>true,'posts'=>$posts,'pending'=>$q->fetchAll()]);
    }
    if($a==='post'){
        $body=pu_text($v['body']??null,2000);if(strlen($body)<8||($v['consent']??false)!==true)pu_fail('Write at least 8 characters and confirm community consent.',422);
        pu_limit($d,'posts-'.$m['id'],5,86400);$d->exec('BEGIN IMMEDIATE');try{if((int)$d->query('SELECT COUNT(*) FROM posts')->fetchColumn()>=10000)pu_fail('Community capacity needs owner review.',429);pu_run($d,'INSERT INTO posts(member,body,created) VALUES(?,?,?)',[$m['id'],$body,time()]);$d->exec('COMMIT');}catch(Throwable $e){$d->exec('ROLLBACK');throw $e;}
        pu_reply(['ok'=>true,'message'=>'Submitted for owner moderation.']);
    }
    if($a==='remove_post'){if(!is_int($v['id']??null))pu_fail('Invalid post.',422);pu_run($d,'DELETE FROM posts WHERE id=? AND member=?',[$v['id'],$m['id']]);pu_reply(['ok'=>true]);}
    $question=pu_text($v['question']??null,1000);$chapter=pu_text($v['chapter']??null,2);
    if(strlen($question)<4||($v['consent']??false)!==true)pu_fail('Enter a question and consent to sending it to the AI provider.',422);
    if(empty($c['ai_key']))pu_fail('AI companion is not enabled yet.');
    $source=pu_sources($chapter);pu_limit($d,'ai-'.$m['id'],3,86400);pu_limit($d,'ai-global',max(1,min(100,(int)($c['daily_ai_limit']??20))),86400);
    $answer=pu_ai($c,$question,$source);pu_reply(['ok'=>true,'answer'=>$answer,'source'=>$source['url'],'works'=>$source['works']]);
}catch(Throwable $e){
    $s=$e instanceof RuntimeException&&in_array($e->getCode(),[400,401,402,403,405,409,413,415,422,429,502,503],true)?$e->getCode():503;
    pu_reply(['ok'=>false,'message'=>$s===503?'Membership service is not available yet.':$e->getMessage()],$s);
}
