<?php
if (PHP_SAPI !== "cli") { http_response_code(403); exit("CLI only"); }
// Isolated tests: no MODX or database required. Run php tests/graph-test.php.
define('MODX_CORE_PATH',dirname(__DIR__).'/');
class FakeStatement {private $row;function __construct($row){$this->row=$row;}function fetch($mode){return $this->row;}}
class modResource {public $data,$tv,$_output;function __construct($data,$tv=array()){$this->data=$data+array('deleted'=>0,'published'=>1,'privateweb'=>0,'parent'=>0,'template'=>7,'context_key'=>'web');$this->tv=$tv;}function get($key){return isset($this->data[$key])?$this->data[$key]:null;}function getTVValue($key){throw new RuntimeException('Unexpected rendered TV call');}function checkPolicy($name){return empty($this->data['deny']);}}
class FakeGlobalStatement {private $m,$sql,$row=false;function __construct($m,$sql){$this->m=$m;$this->sql=$sql;}function execute($a){if(strpos($this->sql,'SELECT enabled')===0){$this->row=$this->m->profiles[$a[0]]??false;return true;}if(strpos($this->sql,'INSERT INTO')===0){$this->m->profiles[$a[0]]=['enabled'=>$a[1],'config_json'=>$a[2]];return true;}return false;}function fetch($mode){return $this->row;}}
class GraphQueryDouble {public $criteria,$max=0;function __construct($c){$this->criteria=$c;}function sortby($a,$b){}function limit($n){$this->max=$n;}}
require_once __DIR__.'/modx-acl-mock.php';
class modX {use SchemaStudioAclMock;function newQuery($class,$criteria=[]){return new GraphQueryDouble($criteria);}public $resource,$user=null,$resources=array(),$stored=array(),$profiles=array(),$globalFailure=false,$settings=array();function getCacheManager(){return new class{function refresh($a){return isset($a['resource']);}};}function prepare($sql){$acl=$this->prepareAcl($sql);if($acl!==null)return $acl;if($this->globalFailure)return false;return new FakeGlobalStatement($this,$sql);}function getOption($k,$o=null,$default=null){if($k==='schemastudio.core_path')return dirname(__DIR__).'/schemastudio/';if($k==='site_url')return 'https://example.test/';if($k==='table_prefix')return 'modx_';return $default;}function getObject($class,$criteria){if($class==='modTemplateVar'){ $name=$criteria['name']; return new modResource(['id'=>abs(crc32($name)),'name'=>$name,'category'=>0,'default_text'=>'']); }if($class==='modTemplateVarTemplate')return new modResource(['id'=>1]);if($class==='modTemplateVarResource'){ foreach($this->resources as $res){if($res->get('id')!=$criteria['contentid'])continue;foreach($res->tv as $name=>$value)if(abs(crc32($name))==$criteria['tmplvarid'])return new modResource(['value'=>$value]);}return null;}if($class==='modContext')return in_array($criteria['key'],['web','other'],true)?new modResource(['key'=>$criteria['key']]):null;if($class==='modContextSetting'){ $v=$this->settings[$criteria['context_key']][$criteria['key']]??null;return $v!==null?new modResource(['value'=>$v]):null;}if($class==='modSystemSetting')return null;foreach($this->resources as $r){$ok=true;foreach($criteria as $k=>$v)if($r->get($k)!=$v)$ok=false;if($ok)return $r;}return null;}function getCollection($class,$criteria=[]){if($class==='modContext')return [new modResource(['key'=>'web']),new modResource(['key'=>'other']),new modResource(['key'=>'mgr'])];if($criteria instanceof GraphQueryDouble){$max=$criteria->max;$criteria=$criteria->criteria;}else $max=0;$rows=array_values(array_filter($this->resources,function($r)use($criteria){foreach($criteria as $k=>$v)if($r->get($k)!=$v)return false;return true;}));return $max?array_slice($rows,0,$max):$rows;}function makeUrl($id,$a='',$b='',$c=''){return 'https://example.test/'.$id.'/';}function query($sql){if(preg_match('/schemastudio_(resource|template)_configs WHERE (?:resource|template)_id\s*=\s*(\d+)/',$sql,$m)){return new FakeStatement(isset($this->stored[$m[1]][$m[2]])?$this->stored[$m[1]][$m[2]]:false);}throw new Exception('Unexpected SQL: '.$sql);}function fromJSON($s){return json_decode($s,true);}}
require dirname(__DIR__).'/schemastudio/model/schemastudio/schemastudio.class.php';
$m=new modX();$m->resources=array(new modResource(array('id'=>1,'pagetitle'=>'Главная')),new modResource(array('id'=>21,'parent'=>1,'pagetitle'=>'Монтаж','description'=>'Описание'),array('price'=>'0','image'=>'<img src="/image.jpg">','faqs'=>'[{"q":"Вопрос","a":"Ответ"},{"q":"Пустой","a":""}]')),new modResource(array('id'=>22,'parent'=>1,'pagetitle'=>'Ремонт'),array('price'=>'от 5000','faqs'=>'[]')),new modResource(array('id'=>23,'parent'=>21,'pagetitle'=>'Услуга 2')),new modResource(array('id'=>24,'parent'=>21,'pagetitle'=>'Скрытый','privateweb'=>1)),new modResource(array('id'=>25,'parent'=>21,'pagetitle'=>'Черновик','published'=>0)));
$m->resource=$m->resources[1];$studio=new SchemaStudio($m);$defs=SchemaStudioTemplateConfig::manifest();$config=array('version'=>'2.0','enabled'=>true,'blocks'=>array());foreach($defs as $k=>$d){$b=array('enabled'=>true,'properties'=>array());foreach($d['properties'] as $key=>$p)$b['properties'][$key]=$p['default'];if($d['list']===true)$b['list']=array('source'=>'children','value'=>'');$config['blocks'][$k]=$b;}
$config['blocks']['ServicePage']['properties']['offers.price']=array('enabled'=>true,'source'=>'tv','value'=>'price');$config['blocks']['ServicePage']['properties']['image']=array('enabled'=>true,'source'=>'tv','value'=>'image');$config['blocks']['FAQPage']['list']=array('source'=>'migx','value'=>'faqs','question'=>'q','answer'=>'a');
function check($ok,$msg){if(!$ok){fwrite(STDERR,'FAIL '.$msg.PHP_EOL);exit(1);}echo 'PASS '.$msg.PHP_EOL;}
function byType($result){$out=array();foreach($result['graph'] as $node)$out[$node['@type']]=$node;return $out;}
function stored($c){return array('enabled'=>$c['enabled']?1:0,'config_json'=>json_encode($c));}
$acl = clone $m;
$grant = ['principal_class'=>'modUserGroup','principal'=>0, 'authority'=>9999, 'data'=>'{"load":true,"view":true}'];
$acl->aclContextRows['web'] = [$grant];
$acl->aclResourceRows['web'][21] = [$grant];
check(count((new SchemaStudio($acl))->buildGraph(21,$config)['graph'])===6,'MODX2 anonymous ACL permits the graph');
$acl->aclContextRows['web'][0]['principal'] = 1;
check((new SchemaStudio($acl))->buildGraph(21,$config)['graph']===[],'MODX2 context ACL denies anonymous graph');
$acl->aclContextRows['web'] = [$grant];
$acl->aclReadFailed = true;
check((new SchemaStudio($acl))->buildGraph(21,$config)['graph']===[],'MODX2 ACL fetch error denies anonymous graph');
$m->stored['template'][7]=stored($config);$g=byType($studio->buildGraph(21));check(count($g)===6,'all six configured generators');check($g['Service']['offers']['price']==='0','zero price preserved');check($g['Service']['image']==='https://example.test/image.jpg','image HTML parsed');check(count($g['FAQPage']['mainEntity'])===1,'MIGX empty question skipped');check(count($g['OfferCatalog']['itemListElement'])===1&&$g['OfferCatalog']['itemListElement'][0]['@type']==='Offer','catalog offers, private and unpublished excluded');check($g['WebPage']['mainEntity']['@id']===$g['Service']['@id'],'graph linking');
$g=byType($studio->buildGraph(22));check(!isset($g['Service']['offers'],$g['Service']['image'],$g['FAQPage']),'missing fields and non-fixed price omitted');$cfg=$config;$cfg['blocks']['ServicePage']['properties']['name']['enabled']=false;$g=byType($studio->buildGraph(21,$cfg));check(!isset($g['Service'])&&!isset($g['WebPage']['mainEntity']),'missing required property skips entity and reference');$cfg=$config;$cfg['enabled']=false;$m->stored['resource'][21]=stored($cfg);check(count($studio->buildGraph(21)['graph'])===0,'resource override off has priority');unset($m->stored['resource'][21]);check(count($studio->buildGraph(21)['graph'])===6,'reset inherits template');$legacy=array('version'=>'1.0','enabled'=>true,'blocks'=>array('ServicePage'=>array('enabled'=>true,'nameField'=>'pagetitle')));$m->stored['resource'][21]=stored($legacy);check(count($studio->buildGraph(21)['graph'])===1,'legacy resource configuration retained');unset($m->stored['resource'][21]);check(count($studio->buildGraph(24)['graph'])===0,'private current resource omitted');$cfg=$config;$cfg['blocks']['ServicePage']['properties']['name']['source']='exec';try{SchemaStudioTemplateConfig::validate($cfg);check(false,'invalid source rejected');}catch(InvalidArgumentException $e){check(true,'invalid source rejected');}
$cfg=$config;$cfg['blocks']['WebPage']['properties']['description']=array('enabled'=>true,'source'=>'manual','value'=>'&lt;/script&gt;&lt;script&gt;alert(1)&lt;/script&gt;');$m->stored['template'][7]=stored($cfg);$html=$studio->render();check(substr_count($html,'</script>')===1&&strpos($html,'<script>alert')===false,'script-safe serialization');

// 0.2.1: validation for new configurations, tolerant runtime for existing rows.
function rejectsConfig($cfg,$message){try{SchemaStudioTemplateConfig::validate($cfg,true);check(false,$message);}catch(InvalidArgumentException $e){check(strpos($e->getMessage(),'обязательн')!==false||strpos($e->getMessage(),'валют')!==false,$message);}}
check(SchemaStudioTemplateConfig::validate($config,true)['enabled']===true,'valid config passes strict checks');
foreach(array('WebPage'=>'name','Breadcrumbs'=>'item','ServicePage'=>'name','RelatedServices'=>'name','CompanyServices'=>'name','FAQPage'=>'answer') as $block=>$field){$cfg=$config;$cfg['blocks'][$block]['properties'][$field]['enabled']=false;rejectsConfig($cfg,'required setting rejected: '.$block.'.'.$field);}
$cfg=$config;$cfg['blocks']['ServicePage']['properties']['offers.priceCurrency']['enabled']=false;check(SchemaStudioTemplateConfig::validate($cfg,true)['enabled'],'compound price may supply currency');$g=byType($studio->buildGraph(21,$cfg));check(isset($g['Service'])&&!isset($g['Service']['offers']),'old config without currency omits only Offer');
$cfg=$config;$cfg['blocks']['ServicePage']['properties']['offers.priceCurrency']['value']='';try{SchemaStudioTemplateConfig::validate($cfg,true);check(false,'blank enabled manual currency rejected');}catch(InvalidArgumentException $e){check(true,'blank enabled manual currency rejected');}
$cfg=$config;$cfg['blocks']['ServicePage']['properties']['name']['enabled']=false;$cfg['blocks']['ServicePage']['enabled']=false;check(SchemaStudioTemplateConfig::validate($cfg,true)['blocks']['ServicePage']['enabled']===false,'disabled block does not require active required property');
$cfg=SchemaStudioTemplateConfig::emptyConfig();$cfg['enabled']=true;$res=$studio->buildGraph(21,$cfg);check(!$res['graph']&&count($res['diagnostics'])===1&&strpos($res['diagnostics'][0]['message'],'Граф пуст')!==false,'empty enabled graph gives diagnostic, without stale messages');
$cfg['enabled']=false;$res=$studio->buildGraph(21,$cfg);check(!$res['graph']&&strpos($res['diagnostics'][0]['message'],'отключена')!==false,'disabled config gives diagnostic');
$cfg=$config;$cfg['blocks']['WebPage']['properties']['name']=array('enabled'=>true,'source'=>'tv','value'=>'empty');$res=$studio->buildGraph(21,$cfg);$g=byType($res);check(!isset($g['WebPage'])&&isset($g['Service'])&&count(array_filter($res['diagnostics'],function($d){return $d['block']==='WebPage'&&strpos($d['message'],'обязательное')!==false;}))===1,'missing required resource data skips just its block and explains why');

// 0.2.2 graph targeting, list diagnostics and value levels.
$cfg=$config;$cfg['mainEntity']='CompanyServices';$res=$studio->buildGraph(21,$cfg);$g=byType($res);check($g['WebPage']['mainEntity']['@id']===$g['OfferCatalog']['@id'],'explicit catalog as mainEntity');
$cfg['blocks']['CompanyServices']['enabled']=false;$res=$studio->buildGraph(21,$cfg);$g=byType($res);check(!isset($g['WebPage']['mainEntity'])&&count(array_filter($res['diagnostics'],function($d){return strpos($d['message'],'Основная сущность не сформирована')!==false;}))===1,'missing selected target omits reference and explains why');
$cfg=$config;$cfg['mainEntity']='none';$g=byType($studio->buildGraph(21,$cfg));check(!isset($g['WebPage']['mainEntity']),'explicit no mainEntity');
$cfg['mainEntity']='invalid';try{SchemaStudioTemplateConfig::validate($cfg);check(false,'invalid mainEntity rejected');}catch(InvalidArgumentException $e){check(true,'invalid mainEntity rejected');}
$m->user=new class {function get($key){return $key==='sudo';}function hasSessionContext($c){return $c==='mgr';}};
$previewStudio=new SchemaStudio($m,array('managerPreview'=>true));$cfg=$config;$cfg['blocks']['RelatedServices']['list']=array('source'=>'ids','value'=>'23,24,25,999,21');$res=$previewStudio->buildGraph(21,$cfg);$g=byType($res);$reasons=array();foreach($res['diagnostics'] as $d)if($d['block']==='RelatedServices'&&isset($d['context']['reason']))$reasons[$d['context']['resource_id']]=$d['context']['reason'];check(count($g['ItemList']['itemListElement'])===1&&isset($reasons[24],$reasons[25],$reasons[999],$reasons[21]),'manager list diagnostics identify excluded IDs');
$stats=array_values(array_filter($res['diagnostics'],function($d){return $d['block']==='RelatedServices'&&isset($d['context']['found']);}));check(count($stats)===1&&$stats[0]['context']['found']===5&&$stats[0]['context']['accepted']===1&&$stats[0]['context']['excluded']===4,'list source counters');
$res=$studio->buildGraph(21,$cfg);check(!count(array_filter($res['diagnostics'],function($d){return isset($d['context']['reason']);})),'excluded resource IDs not logged in public mode');
$res=$studio->buildGraph(22,$config);check(count(array_filter($res['diagnostics'],function($d){return $d['block']==='ServicePage'&&$d['level']==='warning'&&strpos($d['message'],'offers.price:')===0;}))===1,'invalid price differs from missing data');
check(count(array_filter($res['diagnostics'],function($d){return $d['block']==='FAQPage'&&$d['level']==='info'&&($d['context']['status']??'')==='skipped';}))===1,'empty JSON list skipped as information');
$old=$m->resources[1]->tv['faqs'];$m->resources[1]->tv['faqs']='{"q":"x","a":"y"}';$res=$studio->buildGraph(21,$config);check(!isset(byType($res)['FAQPage'])&&count(array_filter($res['diagnostics'],function($d){return $d['block']==='FAQPage'&&$d['level']==='warning'&&strpos($d['message'],'JSON-массив')!==false;}))===1,'malformed FAQ source warned');$m->resources[1]->tv['faqs']=$old;
$cfg=$config;$cfg['blocks']['ServicePage']['properties']['offers.price']['enabled']=false;$res=$studio->buildGraph(21,$cfg);check(!isset(byType($res)['Service']['offers'])&&!isset($res['values']['ServicePage']['offers.priceCurrency']),'currency inactive when price disabled');

// 0.2.5 integrated buildGraph with context-specific mock storage.
$m->stored['template'][7]=stored($config);$m->settings=['web'=>['site_url'=>'https://example.test/','site_name'=>'Demo','cultureKey'=>'ru'],'other'=>['site_url'=>'https://other.test/','site_name'=>'Other','cultureKey'=>'en']];$before=$studio->buildGraph(21)['graph'];
$p=SchemaStudioGlobalConfig::defaults();$p['enabled']=true;$p['organization']['enabled']=true;$p['organization']['name']='Demo company';$p['website']['enabled']=true;$p['links']['provider']='organization';$p['links']['isPartOf']=true;$m->user=new class {function get($key){return $key==='sudo'?true:1;}function hasSessionContext($c){return $c==='mgr';}};
SchemaStudioGlobalConfig::save($m,'web',$p);$result=$studio->buildGraph(21);$g=byType($result);check(count($g)===count($before)+2&&$g['Service']['provider']['@id']==='https://example.test/#organization','integrated global storage and graph enrichment');
$m->resources[]=new modResource(['id'=>30,'context_key'=>'other','pagetitle'=>'Other resource']);$g=byType($studio->buildGraph(30));check(!isset($g['Organization'],$g['WebSite']),'no web profile leakage into other context');$p['organization']['name']='Other company';SchemaStudioGlobalConfig::save($m,'other',$p);$g=byType($studio->buildGraph(30));check($g['Organization']['@id']==='https://other.test/#organization'&&$g['Organization']['name']==='Other company','different context, different global IDs');
$g=byType($studio->buildGraph(21));check($g['Organization']['name']==='Demo company','saving other context does not alter web profile');
$draft=$p;$draft['organization']['name']='Preview only';$g=byType($previewStudio->buildGraph(21,null,$draft));check($g['Organization']['name']==='Preview only'&&SchemaStudioGlobalConfig::load($m,'web')['organization']['name']==='Demo company','manager global preview without write');$g=byType($studio->buildGraph(21,null,$draft));check($g['Organization']['name']==='Demo company','public invocation cannot override global profile');
$m->globalFailure=true;$r=$studio->buildGraph(21);check($r['graph']===$before&&count(array_filter($r['diagnostics'],function($x){return $x['block']==='Global';}))===1,'unavailable global table leaves base graph and diagnostic');$m->globalFailure=false;
$m->stored['resource'][21]=stored(['version'=>'2.0','enabled'=>false,'blocks'=>[]]);check($studio->buildGraph(21)['graph']===[],'disabled resource does not get global-only graph');unset($m->stored['resource'][21]);
check($studio->buildGraph(24)['graph']===[]&&$studio->buildGraph(25)['graph']===[],'private and unpublished public resources do not get global graph');
$m->stored['resource'][21]=stored($legacy);$g=byType($studio->buildGraph(21));check(isset($g['Service'],$g['Organization'],$g['WebSite']),'legacy graph enriched');unset($m->stored['resource'][21]);
$p['enabled']=false;SchemaStudioGlobalConfig::save($m,'web',$p);check($studio->buildGraph(21)['graph']===$before,'disabled global profile restores exact base graph');

$cfg=$config;$cfg['blocks']['WebPage']['properties']['description']=['enabled'=>true,'source'=>'manual','value'=>'[[!example]]'];$m->stored['template'][7]=stored($cfg);$html=$studio->render();preg_match('~<script[^>]*>(.*?)</script>~s',$html,$matches);$decoded=json_decode($matches[1]??'',true);check(strpos($html,'[[!example]]')===false&&($decoded['@graph'][0]['description']??'')==='[[!example]]','MODX tag brackets escaped in rendered JSON, value roundtrip preserved');

// Keep the shared fixtures unchanged for suites that include this file.
$textModx = clone $m;
$textModx->resource = $textModx->resources[1] = clone $m->resources[1];
$textModx->stored['template'][7] = stored($config);
unset($textModx->stored['resource'][21]);
foreach ([
    '<p>Доставка</p><p>Монтаж<br>Гарантия</p>' => 'Доставка Монтаж Гарантия',
    '<ul><li>Замер</li><li>Монтаж</li></ul>' => 'Замер Монтаж',
    '<table><tr><th>Цена</th><td>1500</td></tr></table>' => 'Цена 1500',
    'One<BR/>Two<br />Three' => 'One Two Three',
    'A<div title="1 > 0">B</div>C' => 'A B C',
    'Сверх<strong>прочный</strong>' => 'Сверхпрочный',
    'A<br-icon>B</br-icon>C' => 'ABC',
    'Цена&nbsp;за метр' => 'Цена за метр',
    'A&lt;br&gt;B' => 'A<br>B',
] as $markup => $expectedText) {
    $textModx->resource->data['description'] = $markup;
    $output = (new SchemaStudio($textModx))->render();
    preg_match('~<script[^>]*>(.*?)</script>~s', $output, $script);
    $document = json_decode($script[1] ?? '', true);
    $nodes = byType(['graph' => $document['@graph'] ?? []]);
    foreach (['WebPage', 'Service'] as $nodeType) {
        check(($nodes[$nodeType]['description'] ?? null) === $expectedText,
            $nodeType . ' description from ' . $markup);
    }
}
