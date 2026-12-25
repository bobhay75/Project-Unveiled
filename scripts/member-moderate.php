<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
define('PU_MEMBERS_ENTRY',true);require __DIR__.'/../members/core.php';
try {
$c=pu_config();$d=pu_db($c);$op=$argv[1]??'list';
if($op==='list'){echo json_encode($d->query("SELECT p.id,m.name,p.body,p.created FROM posts p JOIN members m ON m.id=p.member WHERE p.state='pending' ORDER BY p.id LIMIT 100")->fetchAll(),JSON_PRETTY_PRINT|JSON_INVALID_UTF8_SUBSTITUTE).PHP_EOL;exit;}
if(!in_array($op,['approve','reject','remove'],true)||!ctype_digit($argv[2]??''))exit("Usage: member-moderate.php list|approve ID|reject ID|remove ID\n");
if($op==='approve')pu_run($d,"UPDATE posts SET state='approved' WHERE id=? AND state='pending'",[(int)$argv[2]]);
else pu_run($d,'DELETE FROM posts WHERE id=?',[(int)$argv[2]]);
echo "Moderation action completed.\n";
}catch(Throwable){fwrite(STDERR,"Moderation unavailable. Check private setup.\n");exit(1);}
