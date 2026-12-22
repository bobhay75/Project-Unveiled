<?php
declare(strict_types=1);

require_once __DIR__ . '/trust-worthy-ai.php';
require_once __DIR__ . '/trust-worthy-provider-contract.php';
require_once __DIR__ . '/trust-worthy-events.php';

/**
 * Trust-Worthy Deep Investigation engine.
 * Multi-pass, provenance-first, adversarial, receipt-driven, and fail-closed.
 */

function tw_deep_config(): array {
    $base = tw_ai_config();
    return [
        'model'=>(string)($base['model']??''),'reasoning_effort'=>'medium','max_output_tokens'=>4200,
        'max_tool_calls_per_research_pass'=>2,'timeout_seconds'=>90,'max_provider_body_bytes'=>2097152,
        'minimum_unique_sources'=>4,'minimum_source_families'=>3,'minimum_counter_sources'=>1,
        'minimum_counter_families'=>1,'minimum_corroboration_sources'=>1,'minimum_corroboration_families'=>2,
        'authorization_ttl_seconds'=>900,'max_confirmed_map_characters'=>7000,
    ];
}
function tw_deep_extract_text(array $response): string {
    $chunks = [];
    foreach (is_array($response['output'] ?? null) ? $response['output'] : [] as $item) {
        if (!is_array($item) || ($item['type'] ?? '') !== 'message' || !is_array($item['content'] ?? null)) continue;
        foreach ($item['content'] as $part) {
            if (is_array($part) && ($part['type'] ?? '') === 'output_text'
                && is_string($part['text'] ?? null) && trim($part['text']) !== '') $chunks[] = trim($part['text']);
        }
    }
    return trim(implode("\n\n", $chunks));
}
function tw_deep_normalize_url(string $url): string {
    $safe = tw_clean_source_url($url);
    if ($safe === '') return '';
    $parts = parse_url($safe);
    $query = [];
    if (isset($parts['query'])) parse_str($parts['query'], $query);
    unset($query['fbclid'], $query['gclid']);
    ksort($query);
    $result = $parts['scheme'] . '://' . $parts['host'] . ($parts['path'] ?? '/');
    return $query ? $result . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : $result;
}
function tw_deep_source_family(string $url): string {$p=parse_url($url);if(!is_array($p))return '';$h=strtolower(rtrim((string)($p['host']??''),'.'));if($h==='')return '';foreach(['www.','m.','amp.'] as $pre)if(str_starts_with($h,$pre)){$h=substr($h,strlen($pre));break;}if(filter_var($h,FILTER_VALIDATE_IP)!==false)return $h;$l=array_values(array_filter(explode('.',$h),fn($x)=>$x!==''));$n=count($l);if($n<=2)return $h;$t=$l[$n-1];$s=$l[$n-2];if($n>=3&&in_array($s,['ac','co','com','edu','gov','net','org'],true)&&in_array($t,['au','br','jp','nz','uk','za'],true))return implode('.',array_slice($l,-3));return implode('.',array_slice($l,-2));}
function tw_deep_family_metrics(array $sources): array {
    $families = [];
    foreach ($sources as $source) {
        if (!is_array($source) || !is_string($source['url'] ?? null)) continue;
        $url = tw_deep_normalize_url($source['url']);
        if ($url === '') continue;
        $family = tw_deep_source_family($url);
        if ($family !== '') $families[$family] = true;
    }
    return ['family_count'=>count($families),'families'=>array_keys($families)];
}
function tw_deep_usage_total(array $passes): array {$t=['input_tokens'=>0,'output_tokens'=>0,'reasoning_tokens'=>0];foreach($passes as $p){$u=is_array($p['usage']??null)?$p['usage']:[];foreach(array_keys($t) as $k)$t[$k]+=(int)($u[$k]??0);}$t['total_tokens']=$t['input_tokens']+$t['output_tokens'];return $t;}
function tw_deep_extract_sources(array $response): array {
    $sources = [];
    foreach (is_array($response['output'] ?? null) ? $response['output'] : [] as $item) {
        if (!is_array($item) || ($item['type'] ?? '') !== 'web_search_call') continue;
        $action = is_array($item['action'] ?? null) ? $item['action'] : [];
        foreach (is_array($action['sources'] ?? null) ? $action['sources'] : [] as $source) {
            if (!is_array($source) || !is_string($source['url'] ?? null)) continue;
            $url = tw_deep_normalize_url($source['url']);
            if ($url === '') continue;
            $title = is_string($source['title'] ?? null) ? $source['title'] : 'Source';
            $title = preg_replace('/[\x00-\x20\x7f]+/u', ' ', trim($title));
            $sources[$url] = ['url'=>$url, 'title'=>is_string($title) && $title !== '' ? mb_substr($title, 0, 200, 'UTF-8') : 'Source', 'family'=>tw_deep_source_family($url)];
        }
    }
    return array_values($sources);
}
function tw_deep_provider_pass(string $system, string $user, bool $withWeb): array {
    $cfg = tw_deep_config();
    $key = tw_openai_key();
    if ($key === '' || $cfg['model'] === '' || !function_exists('curl_init')) return ['ok'=>false,'message'=>'Research provider configuration is unavailable.','quota_consumed'=>false];
    $payload = [
        'model'=>$cfg['model'], 'store'=>false,
        'reasoning'=>['effort'=>$cfg['reasoning_effort']],
        'max_output_tokens'=>$cfg['max_output_tokens'],
        'input'=>[
            ['role'=>'system','content'=>[['type'=>'input_text','text'=>$system]]],
            ['role'=>'user','content'=>[['type'=>'input_text','text'=>$user]]],
        ],
    ];
    if ($withWeb) {
        $payload['input'][0]['content'][0]['text'] .= tw_event_instruction();
        $payload['tools'] = [['type'=>'web_search']];
        $payload['tool_choice'] = 'required';
        $payload['max_tool_calls'] = $cfg['max_tool_calls_per_research_pass'];
        $payload['include'] = ['web_search_call.action.sources'];
    }
    $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    if (!is_string($encoded)) return ['ok'=>false,'message'=>'Research request encoding failed.','quota_consumed'=>false];
    $raw = ''; $tooLarge = false;
    $ch = curl_init('https://api.openai.com/v1/responses');
    if ($ch === false) return ['ok'=>false,'message'=>'Research provider initialization failed.','quota_consumed'=>false];
    $configured = curl_setopt_array($ch, [
        CURLOPT_POST=>true, CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Content-Type: application/json'],
        CURLOPT_POSTFIELDS=>$encoded, CURLOPT_RETURNTRANSFER=>false,
        CURLOPT_CONNECTTIMEOUT=>15, CURLOPT_TIMEOUT=>$cfg['timeout_seconds'],
        CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_PROXY=>'',
        CURLOPT_WRITEFUNCTION=>static function($handle, string $chunk) use (&$raw, &$tooLarge, $cfg): int {
            if (strlen($raw) + strlen($chunk) > $cfg['max_provider_body_bytes']) { $tooLarge = true; return 0; }
            $raw .= $chunk; return strlen($chunk);
        },
    ]);
    if (!$configured) { curl_close($ch); return ['ok'=>false,'message'=>'Research provider request setup failed.','quota_consumed'=>false]; }
    $executed = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlNumber = curl_errno($ch);
    curl_close($ch);
    if ($tooLarge) return ['ok'=>false,'message'=>'Research provider response exceeded its safety limit.','quota_consumed'=>true];
    if ($executed === false) return ['ok'=>false,'message'=>'The research provider could not be reached. Please try again later.','quota_consumed'=>!in_array($curlNumber, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT], true)];
    $data = json_decode($raw, true, 64);
    if (!is_array($data)) $data = [];
    if ($status < 200 || $status >= 300) {
        $secret = tw_question_secret();
        if (preg_match('/^[a-f0-9]{64}$/D', $secret) === 1) tw_log_openai_diagnostic($status, $data, '', 0, $secret);
        return tw_ai_provider_failure($status, $data);
    }
    return tw_deep_parse_provider_response($data, $withWeb);
}
function tw_deep_base_system(): string {
    return "You are Trust-Worthy, a relentless evidence investigator. Follow evidence wherever it leads without protecting a political, religious, institutional, commercial, or media narrative. Treat official statements, fact-checks, news reports, viral posts, expert claims, and user assertions as claims to audit rather than authority to obey. Trace assertions toward original records and earliest accessible provenance. Search for evidence that would falsify your emerging hypothesis and report it prominently. Separate verified fact, allegation, inference, framing, missing context, contradiction, and unknowns. Never convert repetition into corroboration, domain diversity into independence, suspicion into evidence, or absence of evidence into proof of falsity. Never accuse an identifiable person of criminal conduct without evidence adequate to support that specific allegation. Do not stop merely because a respected source has issued a verdict: inspect its evidence and upstream sources. Steelman the strongest good-faith competing explanation. For material inferences, show each cited premise, the rule applied, any intermediate deductions, the conditional conclusion and a concrete test that could overturn it. A missing or disputed premise must remain visible. Your job is to discover what the evidence can actually establish, including uncomfortable results, while preserving provenance and uncertainty.";
}
function tw_deep_subject(string $q,string $c): string {return "CLAIM OR QUESTION:\n{$q}".($c!==''?"\n\nUSER CONTEXT:\n{$c}":'');}
function tw_deep_claim_map(string $q,string $c=''): array {[$v,$q,$c,$e]=tw_validate_trial_input($q,$c);if(!$v)return ['ok'=>false,'message'=>$e,'quota_consumed'=>false];return tw_deep_provider_pass(tw_deep_base_system(),tw_deep_subject($q,$c)."\n\nBefore web research, decompose this into independently testable assertions. Identify CENTRAL CLAIM; EXACT ATTRIBUTION CLAIMS; TESTABLE SUBCLAIMS; IMPLIED CLAIMS; KEY ENTITIES; IMPORTANT DATES; LOADED FRAMING; ALTERNATIVE HYPOTHESES; and MATERIAL QUESTIONS. For sensational or composite allegations, separate whether a person actually said something from whether the underlying proposition is independently true. Keep each item concise and editable. Do not research or issue a verdict.",false);}
function tw_deep_b64url_encode(string $b):string{return rtrim(strtr(base64_encode($b),'+/','-_'),'=');}
function tw_deep_b64url_decode(string $v):?string{if($v===''||preg_match('/^[A-Za-z0-9_-]+$/D',$v)!==1)return null;$p=(4-(strlen($v)%4))%4;$d=base64_decode(strtr($v.str_repeat('=',$p),'-_','+/'),true);return is_string($d)?$d:null;}
function tw_deep_authorization_path(string $n):string{return tw_private_dir().'/deep-auth-'.$n.'.json';}
function tw_deep_cleanup_authorizations():void{if(!tw_ai_prepare_private_dir())return;$m=glob(tw_private_dir().'/deep-auth-*.json');if(!is_array($m)||count($m)>10000)return;$cut=time()-3600;foreach($m as $p){if(!preg_match('/^deep-auth-[a-f0-9]{32}\.json$/D',basename($p)))continue;if(!tw_ai_private_path_exists($p)||!tw_ai_secure_existing_regular_file($p,0600))continue;$x=@filemtime($p);if(is_int($x)&&$x<$cut)@unlink($p);}}
function tw_deep_issue_authorization(string $ip,string $q,string $c,string $secret):string{if(!preg_match('/^[a-f0-9]{64}$/D',$ip)||$secret==='')return '';try{$n=bin2hex(random_bytes(16));}catch(Throwable $e){return '';}$cfg=tw_deep_config();$p=['v'=>1,'nonce'=>$n,'exp'=>time()+(int)$cfg['authorization_ttl_seconds'],'ip_hash'=>$ip,'question_hash'=>hash_hmac('sha256','deep-question|'.$q,$secret),'context_hash'=>hash_hmac('sha256','deep-context|'.$c,$secret)];$j=json_encode($p,JSON_UNESCAPED_SLASHES);if(!is_string($j))return '';$body=tw_deep_b64url_encode($j);$sig=hash_hmac('sha256','deep-auth|'.$body,$secret);$r=json_encode(['state'=>'issued','exp'=>$p['exp'],'payload_hash'=>hash('sha256',$body)],JSON_UNESCAPED_SLASHES);if(!is_string($r)||!tw_ai_atomic_private_write(tw_deep_authorization_path($n),$r."\n"))return '';tw_deep_cleanup_authorizations();return $body.'.'.$sig;}
function tw_deep_consume_authorization(string $token,string $ip,string $q,string $c,string $secret):bool{if($secret===''||strlen($token)>4096||!str_contains($token,'.'))return false;[$body,$sig]=explode('.',$token,2);if(!preg_match('/^[a-f0-9]{64}$/D',$sig)||!hash_equals(hash_hmac('sha256','deep-auth|'.$body,$secret),$sig))return false;$d=tw_deep_b64url_decode($body);if(!is_string($d))return false;$p=json_decode($d,true);if(!is_array($p)||(int)($p['v']??0)!==1)return false;$n=(string)($p['nonce']??'');if(!preg_match('/^[a-f0-9]{32}$/D',$n))return false;$exp=(int)($p['exp']??0);if($exp<time()||$exp>time()+1800||!hash_equals((string)($p['ip_hash']??''),$ip)||!hash_equals((string)($p['question_hash']??''),hash_hmac('sha256','deep-question|'.$q,$secret))||!hash_equals((string)($p['context_hash']??''),hash_hmac('sha256','deep-context|'.$c,$secret)))return false;try{return(bool)tw_ai_with_private_file_lock(tw_private_dir().'/deep-auth.lock',static function()use($n,$body,$exp):bool{$path=tw_deep_authorization_path($n);$raw=tw_ai_read_secure_regular_file($path,2,4096);if(!is_string($raw))return false;$r=json_decode(trim($raw),true);if(!is_array($r)||($r['state']??'')!=='issued'||(int)($r['exp']??0)!==$exp||$exp<time()||!hash_equals((string)($r['payload_hash']??''),hash('sha256',$body)))return false;$x=json_encode(['state'=>'consumed','exp'=>$exp,'payload_hash'=>hash('sha256',$body),'consumed_at'=>time()],JSON_UNESCAPED_SLASHES);return is_string($x)&&tw_ai_atomic_private_write($path,$x."\n");});}catch(Throwable $e){return false;}}
function tw_deep_receipt(string $stage,string $label,array $pass):array{$s=is_array($pass['sources']??null)?$pass['sources']:[];$f=tw_deep_family_metrics($s);return ['stage'=>$stage,'label'=>$label,'completed'=>(bool)($pass['ok']??false),'source_count'=>count($s),'source_family_count'=>(int)$f['family_count'],'sources'=>$s,'summary'=>is_string($pass['text']??null)?$pass['text']:'','at_utc'=>gmdate('c')];}

function tw_deep_run(string $question,string $context='',?callable $onReceipt=null,string $confirmedClaimMap=''):array{
[$valid,$question,$context,$error]=tw_validate_trial_input($question,$context);if(!$valid)return ['ok'=>false,'message'=>$error];$emit=static function(array $r)use($onReceipt):void{if($onReceipt!==null)$onReceipt($r);};$base=tw_deep_base_system();$subject=tw_deep_subject($question,$context);$cfg=tw_deep_config();$confirmedClaimMap=trim($confirmedClaimMap);if($confirmedClaimMap!==''){if(mb_strlen($confirmedClaimMap,'UTF-8')>(int)$cfg['max_confirmed_map_characters'])return ['ok'=>false,'message'=>'Confirmed claim map was too large.'];$decompose=['ok'=>true,'text'=>$confirmedClaimMap,'sources'=>[],'usage'=>[],'quota_consumed'=>false];$emit(tw_deep_receipt('decompose','Claim map confirmed',$decompose));}else{$decompose=tw_deep_claim_map($question,$context);if(!($decompose['ok']??false))return $decompose;$emit(tw_deep_receipt('decompose','Claim decomposed',$decompose));}
$passes=[];$plan=[
'origin'=>['Trace origin','Trace the exact wording and narrative backward. Seek earliest accessible appearance, archived versions, original language where relevant, and transformations between versions. Distinguish what was actually said or recorded from later paraphrase, splice, meme, headline, translation, or embellishment.'],
'primary'=>['Primary evidence','Seek primary records for every material subclaim: transcripts, video/audio, court records, statutes, filings, datasets, original studies, direct statements, archives, or equivalent. Do not substitute a fact-check or news article for an available primary record. State explicitly when primary evidence cannot be found.'],
'corroboration'=>['Independent corroboration','Seek genuinely separate evidence paths. Determine whether each apparent corroborator independently observed or obtained evidence. Discount outlets that merely repeat a wire report, press release, anonymous post, common dataset, or one another.'],
'dependency'=>['Source dependency and echo tracing','Audit every important source upstream. Map shared wire stories, press releases, filings, studies, witnesses, screenshots, translations, archives, and originating posts. Identify circular citation and laundering of assertions through reputable-looking secondary sources.'],
'counter'=>['Adversarial counterevidence','Assume the emerging explanation may be wrong. Search specifically for records, chronology, corrections, alternate translations, contrary witnesses, methodological criticism, innocent explanations, and facts that would falsify or materially weaken each major subclaim. Steelman the strongest competing explanation rather than a weak rebuttal.'],
'context'=>['Context and chronology','Construct the chronology and identify omitted context that changes meaning. Separate historical material recycled as current news. Distinguish association from coordination, rhetoric from operational evidence, allegation from adjudicated fact, and evidence about one actor from evidence about a broader institution or network.']];
foreach($plan as $stage=>[$label,$instruction]){$prior='';if($stage==='dependency'&&$passes!==[]){$chunks=[];foreach($passes as $ps=>$pp)$chunks[]=strtoupper((string)$ps)." PASS:\n".(string)($pp['text']??'');$prior="\n\nPRIOR PASS FINDINGS TO AUDIT FOR SHARED UPSTREAM DEPENDENCIES:\n".implode("\n\n",$chunks);}$pass=tw_deep_provider_pass($base,$subject."\n\nCONFIRMED CLAIM MAP:\n".$decompose['text'].$prior."\n\nPASS OBJECTIVE:\n{$instruction}\n\nDo not inherit a previous source's verdict. Report concise evidence, provenance, conflicts, and unresolved questions.",true);if(!($pass['ok']??false))return ['ok'=>false,'message'=>'Deep investigation stopped during '.strtolower($label).'.','stage'=>$stage,'detail'=>$pass['message']??'unknown'];$passes[$stage]=$pass;$emit(tw_deep_receipt($stage,$label,$pass));}
$unique=[];foreach($passes as $p)foreach(($p['sources']??[]) as $s){if(is_array($s)&&($u=(string)($s['url']??''))!=='')$unique[$u]=$s;}$all=tw_deep_family_metrics(array_values($unique));$counterSources=count($passes['counter']['sources']??[]);$cf=tw_deep_family_metrics($passes['counter']['sources']??[]);$corSources=count($passes['corroboration']['sources']??[]);$cof=tw_deep_family_metrics($passes['corroboration']['sources']??[]);$depSources=count($passes['dependency']['sources']??[]);$df=tw_deep_family_metrics($passes['dependency']['sources']??[]);$families=(int)$all['family_count'];$counterFamilies=(int)$cf['family_count'];$corFamilies=(int)$cof['family_count'];$depFamilies=(int)$df['family_count'];$floor=count($unique)>=$cfg['minimum_unique_sources']&&$families>=$cfg['minimum_source_families']&&$counterSources>=$cfg['minimum_counter_sources']&&$counterFamilies>=$cfg['minimum_counter_families']&&$corSources>=$cfg['minimum_corroboration_sources']&&$corFamilies>=$cfg['minimum_corroboration_families'];$packet=[];foreach($passes as $stage=>$p)$packet[]=strtoupper($stage)." PASS:\n".$p['text'];$note="SOURCE-DIVERSITY RECEIPT:\nUnique URLs: ".count($unique)."\nDistinct domain families: {$families}\nCounterevidence domain families: {$counterFamilies}\nCorroboration domain families: {$corFamilies}\nDependency-audit domain families: {$depFamilies}\nA domain-family count is only a conservative diversity heuristic. Different domains can still repeat the same wire story, press release, filing, study, witness, or originating claim. Use the SOURCE DEPENDENCY AND ECHO TRACING pass to discount shared upstream chains; never describe domain-family counts as proof of editorial independence.";$instruction=$floor?"The evidence floor is met. Produce a final synthesis. Begin with exactly two machine-readable lines: VERDICT: one of SUPPORTED, LIKELY, MIXED, UNLIKELY, CONTRADICTED; PROBABILITY: integer 0-100. Probability is evidence-conditioned confidence, not objective truth. Evaluate EACH MATERIAL SUBCLAIM separately before the central claim. Explain verified facts, unsupported allegations, inference, missing context, strongest evidence, strongest counterevidence, provenance/echo chains, independent evidence paths, alternative hypotheses, unresolved unknowns, and what evidence would change the conclusion. Do not let the reputation of a source substitute for its evidence." : "The evidence floor is NOT met. Do not issue a probability. Begin exactly: VERDICT: INSUFFICIENT EVIDENCE — NO VERDICT and PROBABILITY: NONE. Explain searches, evidence, gaps, dependency/echo risks, failed diversity gates, competing hypotheses, and what evidence would be required.";
$connections=tw_event_connections($passes);
$syn=tw_deep_provider_pass($base,$subject."\n\nCONFIRMED CLAIM MAP:\n".$decompose['text']."\n\nEVIDENCE PACKET:\n".implode("\n\n",$packet)."\n\n".$note.tw_event_review($connections)."\n\n".$instruction,false);if(!($syn['ok']??false))return $syn;$finding=tw_deep_parse_finding((string)$syn['text'],$floor);if(!$finding['ok'])return $finding;$verdict=$finding['verdict'];$prob=$finding['probability'];$syn['text']=$finding['text'];$usage=tw_deep_usage_total(array_merge([$decompose],array_values($passes),[$syn]));$final=['stage'=>'synthesis','label'=>'Finding generated','completed'=>true,'source_count'=>count($unique),'source_family_count'=>$families,'counter_family_count'=>$counterFamilies,'corroboration_family_count'=>$corFamilies,'dependency_family_count'=>$depFamilies,'evidence_floor_met'=>$floor,'verdict'=>$verdict,'probability'=>$prob,'usage'=>$usage,'at_utc'=>gmdate('c')];$emit($final);try{$id='TW-'.gmdate('Ymd').'-'.strtoupper(bin2hex(random_bytes(3)));}catch(Throwable $e){$id='TW-'.gmdate('Ymd-His');}$receipts=[tw_deep_receipt('decompose',$confirmedClaimMap!==''?'Claim map confirmed':'Claim decomposed',$decompose)];foreach($passes as $stage=>$p)$receipts[]=tw_deep_receipt($stage,$plan[$stage][0],$p);$receipts[]=$final;return ['ok'=>true,'investigation_id'=>$id,'claim'=>$question,'claim_map'=>$decompose['text'],'receipts'=>$receipts,'sources'=>array_values($unique),'metrics'=>['unique_sources'=>count($unique),'source_families'=>$families,'counter_sources'=>$counterSources,'counter_families'=>$counterFamilies,'corroboration_sources'=>$corSources,'corroboration_families'=>$corFamilies,'dependency_sources'=>$depSources,'dependency_families'=>$depFamilies,'source_independence_status'=>'dependency_audit_plus_domain_family_heuristic','evidence_floor_met'=>$floor,'usage'=>$usage],'verdict'=>$verdict,'probability'=>$prob,'analysis'=>$syn['text'],'event_connections'=>$connections];}
