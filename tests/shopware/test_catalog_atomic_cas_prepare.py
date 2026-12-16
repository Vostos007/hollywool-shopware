from pathlib import Path
import os
import subprocess


ROOT = Path(__file__).resolve().parents[2]


HARNESS = r'''<?php declare(strict_types=1);
namespace Doctrine\DBAL {
    class ParameterType { public const BINARY = 'binary'; }
    class Connection {
        public function transactional(\Closure $callback): mixed { return $callback(); }
        public function fetchAssociative(string $sql, array $params = [], array $types = []): array|false { return false; }
        public function fetchAllAssociative(string $sql, array $params = [], array $types = []): array { return []; }
        public function fetchOne(string $sql, array $params = [], array $types = []): mixed { return false; }
    }
}
namespace Shopware\Core {
    class Defaults { public const LIVE_VERSION = 'f0000000000000000000000000000000'; public const LANGUAGE_SYSTEM = '80000000000000000000000000000000'; public const CURRENCY = '60000000000000000000000000000000'; }
    class PlatformRequest { public const ATTRIBUTE_ROUTE_SCOPE = '_scope'; public const ATTRIBUTE_ACL = '_acl'; }
}
namespace Shopware\Core\Content\Media { class MediaService {} }
namespace Shopware\Core\Framework\Api\Context { class AdminApiSource {} }
namespace Shopware\Core\Framework {
    class Context {
        public function __construct(private object $source, private string $versionId, private string $languageId = \Shopware\Core\Defaults::LANGUAGE_SYSTEM) {}
        public function getSource(): object { return $this->source; }
        public function getVersionId(): string { return $this->versionId; }
        public function getLanguageId(): string { return $this->languageId; }
    }
}
namespace Shopware\Core\Framework\DataAbstractionLayer { class EntityRepository { public function create(array $writes, object $context): void {} public function update(array $writes, object $context): void {} } }
namespace Shopware\Core\Framework\Routing { class ApiRouteScope { public const ID = 'api'; } }
namespace Shopware\Core\Framework\Uuid { class Uuid { public static function isValid(string $value): bool { return (bool) preg_match('/^[a-f0-9]{32}$/i', str_replace('-', '', $value)); } public static function fromHexToBytes(string $value): string { return strtolower(str_replace('-', '', $value)); } public static function randomHex(): string { return str_repeat('d', 32); } } }
namespace Symfony\Bundle\FrameworkBundle\Controller { class AbstractController {} }
namespace Symfony\Component\HttpFoundation { class Request { public function __construct(private string $content) {} public function getContent(): string { return $this->content; } } class JsonResponse { public function __construct(private mixed $data, private int $status) {} public function getStatusCode(): int { return $this->status; } public function getData(bool $assoc = false): mixed { return $this->data; } } }
namespace Symfony\Component\Routing\Attribute { #[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)] class Route { public function __construct(...$args) {} } }
namespace {
require getenv('CATALOG_CAS_ROOT') . '/shopware/custom/plugins/HollywoolPerf/src/Api/CatalogAtomicCasApiException.php';
require getenv('CATALOG_CAS_ROOT') . '/shopware/custom/plugins/HollywoolPerf/src/Api/CatalogAtomicCasApiController.php';
use Doctrine\DBAL\Connection;
use Hollywool\Perf\Api\CatalogAtomicCasApiController;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Symfony\Component\HttpFoundation\Request;
const PARENT = '10000000000000000000000000000000';
const READY = '20000000000000000000000000000000';
const HOLD = '30000000000000000000000000000000';
const MEDIA = '40000000000000000000000000000000';
const EVIDENCE = '41000000000000000000000000000000';
const CATEGORY = '50000000000000000000000000000000';
const OPTION = '70000000000000000000000000000000';
const L2 = '90000000000000000000000000000000';
const L3 = 'a0000000000000000000000000000000';
const L4 = 'b0000000000000000000000000000000';
const L5 = 'c0000000000000000000000000000000';
function hashValue(mixed $value): string { $canon=function(mixed $v) use (&$canon): mixed { if(!is_array($v)) return $v; if(array_keys($v)===range(0,count($v)-1)) return array_map($canon,$v); $r=[]; foreach($v as $k=>$i) $r[(string)$k]=$canon($i); ksort($r,SORT_STRING); return $r; }; return hash('sha256',json_encode($canon($value),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR)); }
final class FakeConnection extends Connection {
    public array $products = [];
    public array $mediaMeta = [MEDIA=>true];
    public array $mediaEvidence = [MEDIA=>['operationId'=>EVIDENCE,'sha256'=>'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa','mediaRevisionFingerprint'=>'c709e5d906d5364e8d2a3d24e1106fff4d0ef7ccf51c453e0dc59714eea5eab3']];
    public int $writes = 0;
    public array $refs = ['media'=>[MEDIA=>true], 'category'=>[CATEGORY=>true], 'property_group_option'=>[OPTION=>true], 'currency'=>[Defaults::CURRENCY=>true], 'tax'=>['70000000000000000000000000000000'=>true]];
    public function __construct(array $seed = []) { foreach($seed as $id=>$product) $this->products[$id]=$product; }
    public function transactional(\Closure $callback): mixed { $snapshot=$this->products; $writes=$this->writes; try{return $callback();}catch(\Throwable $e){$this->products=$snapshot;$this->writes=$writes;throw $e;} }
    public function fetchAssociative(string $sql,array $params=[],array $types=[]): array|false {
        if(str_contains($sql,'hollywool_catalog_media_evidence')) { $mediaId=(string)($params['mediaId']??''); $operationId=(string)($params['operationId']??''); $e=$this->mediaEvidence[$mediaId]??null; return $e!==null&&$e['operationId']===$operationId ? ['operationId'=>$operationId,'mediaId'=>$mediaId,'sha256'=>$e['sha256'],'mediaRevisionFingerprint'=>$e['mediaRevisionFingerprint']] : false; }
        if(str_contains($sql,'FROM media')) { $id=(string)($params['mediaId']??$params['id']??''); return isset($this->mediaMeta[$id]) ? (str_contains($sql,'file_name') ? ['id'=>$id,'fileName'=>'fixture','fileExtension'=>'png','mimeType'=>'image/png','fileSize'=>4,'path'=>'fixture.png','private'=>1,'updatedAt'=>null] : ['id'=>$id]) : false; }
        if(str_contains($sql,'product_number') && array_key_exists('productNumber',$params)) { foreach($this->products as $productId=>$product) if($product['productNumber']===($params['productNumber']??null)) return $this->row($product,(string)$productId); return false; }
        $id=(string)($params['id']??''); return isset($this->products[$id])?$this->row($this->products[$id],$id):false;
    }
    public function fetchAllAssociative(string $sql,array $params=[],array $types=[]): array {
        if(str_contains($sql,'FROM language')) return [['id'=>Defaults::LANGUAGE_SYSTEM,'code'=>'en-GB'],['id'=>L2,'code'=>'de-DE'],['id'=>L3,'code'=>'fr-FR'],['id'=>L4,'code'=>'ru-RU']];
        if(str_contains($sql,'FROM product WHERE')) { $rows=[]; foreach($params as $key=>$id) if(str_starts_with((string)$key,'id') && isset($this->products[$id])) $rows[]=['id'=>$id]; return $rows; }
        if(!preg_match('/FROM `([^`]+)`/',$sql,$match)) return [];
        $id=(string)($params['id']??''); if(!isset($this->products[$id])) return []; $p=$this->products[$id];
        return match($match[1]) {
            'product_translation'=>array_map(static fn($lang,$t)=>['id'=>$lang,'name'=>$t['name']??null,'description'=>$t['description']??null,'custom_fields'=>json_encode($t['customFields']??[],JSON_THROW_ON_ERROR)],array_keys($p['translations']),$p['translations']),
            'product_media'=>array_map(static fn($m)=>['id'=>$m['mediaId'],'position'=>$m['position']??null],$p['media']),
            'product_category'=>array_map(static fn($x)=>['id'=>$x['id']],$p['categories']),
            'product_option'=>array_map(static fn($x)=>['id'=>$x['id']],$p['options']),
            'product_configurator_setting'=>array_map(static fn($x)=>['id'=>$x['id']],$p['configurator']),
            default=>[],
        };
    }
    public function fetchOne(string $sql,array $params=[],array $types=[]): mixed {
        if(str_contains($sql,'SELECT 1 FROM')) { if(preg_match('/FROM `([^`]+)`/',$sql,$m)) return isset($this->refs[$m[1]][$params['id']??''])||($m[1]==='product'&&isset($this->products[$params['id']??'']))?1:false; return false; }
        $id=(string)($params['id']??''); $p=$this->products[$id]??null; if(!$p)return false;
        if(str_contains($sql,'SELECT name FROM')) return $p['translations'][Defaults::LANGUAGE_SYSTEM]['name']??false;
        if(str_contains($sql,'SELECT description FROM')) return $p['translations'][Defaults::LANGUAGE_SYSTEM]['description']??false;
        return false;
    }
    public function createProduct(array $write): void { $p=['productNumber'=>$write['productNumber'],'name'=>$write['name'],'active'=>(bool)$write['active'],'stock'=>(int)$write['stock'],'minPurchase'=>$write['minPurchase']??null,'ean'=>$write['ean']??null,'taxId'=>$write['taxId']??null,'manufacturerId'=>$write['manufacturerId']??null,'parentId'=>$write['parentId']??null,'price'=>$write['price'],'purchasePrices'=>$write['purchasePrices'],'translations'=>$write['translations'],'media'=>$write['media']??[],'categories'=>$write['categories']??[],'options'=>$write['options']??[],'configurator'=>$write['configuratorSettings']??[],'customFields'=>$write['customFields']??[]]; $p['translations'][Defaults::LANGUAGE_SYSTEM]['customFields'] = $write['customFields'] ?? [];
        $this->products[$write['id']]=$p; ++$this->writes; }
    private function row(array $p,?string $id=null): array { return ['id'=>$id,'productNumber'=>$p['productNumber'],'active'=>$p['active']?1:0,'stock'=>$p['stock'],'minPurchase'=>$p['minPurchase'],'ean'=>$p['ean'],'parentId'=>$p['parentId'],'taxId'=>$p['taxId'],'manufacturerId'=>$p['manufacturerId'],'price'=>json_encode($p['price'],JSON_THROW_ON_ERROR),'purchase_prices'=>json_encode($p['purchasePrices'],JSON_THROW_ON_ERROR)]; }
}
final class FakeRepository extends EntityRepository {
    public function __construct(private FakeConnection $db) {}
    public function create(array $writes,object $context): void { foreach($writes as $write) $this->db->createProduct($write); }
    public function update(array $writes,object $context): void { foreach($writes as $write){$id=$write['id']; if(!isset($this->db->products[$id]))throw new \RuntimeException('missing update'); ++$this->db->writes; foreach(['active','stock','minPurchase','ean','taxId','manufacturerId','parentId','productNumber','name','description','price','purchasePrices','translations','media','categories','options','configuratorSettings','customFields'] as $field) if(array_key_exists($field,$write)){ $target=$field==='configuratorSettings'?'configurator':($field==='purchasePrices'?'purchasePrices':$field); $this->db->products[$id][$target]=$write[$field]; if($field==='customFields') $this->db->products[$id]['translations'][Defaults::LANGUAGE_SYSTEM]['customFields']=$write[$field]; } } }
}
function request(FakeConnection $db,array $payload,?Context $context=null): array { $controller=new CatalogAtomicCasApiController($db,new FakeRepository($db)); $context??=new Context(new AdminApiSource(),Defaults::LIVE_VERSION); $response=$controller->mutate(new Request(json_encode($payload,JSON_THROW_ON_ERROR)),$context); return [$response->getStatusCode(),$response->getData(true),$controller]; }
function translations(): array { return [Defaults::LANGUAGE_SYSTEM=>['name'=>'Parent EN','description'=>'Description EN'],L2=>['name'=>'Parent DE','description'=>'Beschreibung'],L3=>['name'=>'Parent FR','description'=>'Description FR'],L4=>['name'=>'Parent RU','description'=>'Описание']]; }
function makePatch(string $role,string $id,string $number,bool $withMedia): array { $t=translations(); if($role==='variant'){foreach($t as $k=>&$v)$v['name']='Variant '.$number;unset($v);} return ['productNumber'=>$number,'name'=>$role==='parent'?'Parent':$number,'description'=>'description','translations'=>$t,'price'=>[['currencyId'=>Defaults::CURRENCY,'gross'=>10.0,'net'=>10.0,'linked'=>false]],'purchasePrices'=>[['currencyId'=>Defaults::CURRENCY,'gross'=>4.0,'net'=>4.0,'linked'=>false]],'taxId'=>'70000000000000000000000000000000','stock'=>0,'minPurchase'=>1,'categories'=>[['id'=>CATEGORY]],'options'=>$role==='variant'?[['id'=>OPTION]]:[],'configurator'=>$role==='parent'?[['id'=>OPTION]]:[],'media'=>$withMedia?[['id'=>MEDIA,'position'=>1,'evidenceOperationId'=>EVIDENCE]]:[],'customFields'=>[],'active'=>false,'parentId'=>$role==='parent'?null:PARENT]; }
$hashMethod=(new ReflectionClass(CatalogAtomicCasApiController::class))->getMethod('hashValue'); $hashMethod->setAccessible(true); $familyFingerprintMethod=(new ReflectionClass(CatalogAtomicCasApiController::class))->getMethod('familyFingerprint'); $familyFingerprintMethod->setAccessible(true); $previewDb=new FakeConnection(); $preview=new CatalogAtomicCasApiController($previewDb,new FakeRepository($previewDb)); $dalCreate=(new ReflectionClass($preview))->getMethod('dalCreate'); $dalCreate->setAccessible(true); $read=(new ReflectionClass($preview))->getMethod('readState'); $read->setAccessible(true);
$entries=[['id'=>PARENT,'productNumber'=>'CAS-PARENT','role'=>'parent','patch'=>makePatch('parent',PARENT,'CAS-PARENT',true)],['id'=>READY,'productNumber'=>'CAS-READY','role'=>'variant','patch'=>makePatch('variant',READY,'CAS-READY',true)],['id'=>HOLD,'productNumber'=>'CAS-HOLD','role'=>'variant','patch'=>makePatch('variant',HOLD,'CAS-HOLD',false)]]; $previewDb->createProduct($dalCreate->invoke($preview,PARENT,$entries[0]['patch'])); $previewDb->createProduct($dalCreate->invoke($preview,READY,$entries[1]['patch'])); $previewDb->createProduct($dalCreate->invoke($preview,HOLD,$entries[2]['patch'])); $expectedStates=[]; foreach([PARENT,READY,HOLD] as $id) $expectedStates[$id]=$read->invoke($preview,$id)['state']; $expectedFingerprint=$familyFingerprintMethod->invoke(null,$expectedStates,[MEDIA=>['mediaId'=>MEDIA,'evidenceOperationId'=>EVIDENCE,'sha256'=>str_repeat('a',64),'mediaRevisionFingerprint'=>'c709e5d906d5364e8d2a3d24e1106fff4d0ef7ccf51c453e0dc59714eea5eab3']]);
$op='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'; $payload=['operationId'=>$op,'action'=>'prepare','parentId'=>PARENT,'expectedResultFingerprint'=>$expectedFingerprint,'family'=>['parent'=>['id'=>PARENT,'productNumber'=>'CAS-PARENT','expected'=>['absent'=>true],'patch'=>$entries[0]['patch']],'variants'=>[['id'=>READY,'productNumber'=>'CAS-READY','expected'=>['absent'=>true],'patch'=>$entries[1]['patch']],['id'=>HOLD,'productNumber'=>'CAS-HOLD','expected'=>['absent'=>true],'patch'=>$entries[2]['patch']]]]];
$db=new FakeConnection(); $beforeLanguage=$db->writes; [$languageStatus,$languageBody]=request($db,$payload,new Context(new AdminApiSource(),Defaults::LIVE_VERSION,L2)); if($languageStatus!==400||($languageBody['error']??null)!=='catalog_cas_wrong_language'||$db->writes!==$beforeLanguage) throw new \RuntimeException('non-system language was not rejected without writes'); [$status,$receipt,$controller]=request($db,$payload); if($status!==200||$receipt['status']!=='prepared'||$receipt['holdProductIds']!==[HOLD]||$receipt['readyProductIds']!==[READY]) throw new \RuntimeException('prepare did not produce ready/hold receipt '.json_encode([$status,$receipt])); $writes=$db->writes; [$replayStatus,$replay]=request($db,$payload); if($replayStatus!==200||$replay!==$receipt||$db->writes!==$writes) throw new \RuntimeException('prepare replay wrote or changed receipt'); $changed=$payload; $changed['family']['variants'][0]['patch']['name']='different'; [$reuseStatus]=request($db,$changed); if($reuseStatus!==409) throw new \RuntimeException('same operation different payload was accepted'); $applyFamily=$payload; $applyFamily['operationId']='12121212121212121212121212121212'; $applyFamily['action']='apply'; $applyFamily['products']=[['id'=>PARENT,'expected'=>['active'=>['hash'=>hashValue(false)]],'patch'=>['active'=>false]]]; $applyFamily['expectedResultFingerprint']=str_repeat('0',64); $beforeIgnored=$db->writes; [$ignoredStatus]=request($db,$applyFamily); if($ignoredStatus!==400||$db->writes!==$beforeIgnored) throw new \RuntimeException('apply accepted ignored family fields'); $applyParentId=$applyFamily; unset($applyParentId['family']); $beforeParentId=$db->writes; [$parentIdStatus]=request($db,$applyParentId); if($parentIdStatus!==400||$db->writes!==$beforeParentId) throw new \RuntimeException('apply accepted ignored parentId');
$receiptRead=['operationId'=>$op,'action'=>'receipt','parentId'=>PARENT]; [$readStatus,$readBody]=request($db,$receiptRead); if($readStatus!==200||$readBody['status']!=='prepared'||$readBody['actualResultFingerprint']!==$receipt['resultFingerprint']) throw new \RuntimeException('receipt read failed '.json_encode([$readStatus,$readBody]));
$activeStates=[]; foreach([PARENT,READY,HOLD] as $id){$activeStates[$id]=$read->invoke($controller,$id)['state'];} $activeStates[PARENT]['active']=true; $activeStates[READY]['active']=true; $activeFingerprint=$familyFingerprintMethod->invoke(null,$activeStates,[MEDIA=>['mediaId'=>MEDIA,'evidenceOperationId'=>EVIDENCE,'sha256'=>str_repeat('a',64),'mediaRevisionFingerprint'=>'c709e5d906d5364e8d2a3d24e1106fff4d0ef7ccf51c453e0dc59714eea5eab3']]); $activation=['operationId'=>'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb','action'=>'activate','parentId'=>PARENT,'sourceOperationId'=>$op,'sourceResultFingerprint'=>$receipt['resultFingerprint'],'expectedResultFingerprint'=>$activeFingerprint]; [$activeStatus,$activeReceipt]=request($db,$activation); if($activeStatus!==200||$activeReceipt['status']!=='activated'||$db->products[HOLD]['active']!==false||$db->products[READY]['active']!==true||$db->products[PARENT]['active']!==true) throw new \RuntimeException('subset activation failed '.json_encode([$activeStatus,$activeReceipt,$db->products])); $activeWrites=$db->writes; [$activeReplayStatus,$activeReplay]=request($db,$activation); if($activeReplayStatus!==200||$activeReplay!==$activeReceipt||$db->writes!==$activeWrites) throw new \RuntimeException('activation replay wrote or changed receipt'); $prepareAfterActivationWrites=$db->writes; [$prepareAfterActivationStatus,$prepareAfterActivation]=request($db,$payload); if($prepareAfterActivationStatus!==200||$prepareAfterActivation!==$receipt||$db->writes!==$prepareAfterActivationWrites) throw new \RuntimeException('prepare replay after activation wrote or changed receipt');
$rollbackStates=[]; foreach([PARENT,READY,HOLD] as $id)$rollbackStates[$id]=$read->invoke($controller,$id)['state']; $rollbackStates[PARENT]['active']=false; $rollbackStates[READY]['active']=false; $rollbackFingerprint=$familyFingerprintMethod->invoke(null,$rollbackStates,[MEDIA=>['mediaId'=>MEDIA,'evidenceOperationId'=>EVIDENCE,'sha256'=>str_repeat('a',64),'mediaRevisionFingerprint'=>'c709e5d906d5364e8d2a3d24e1106fff4d0ef7ccf51c453e0dc59714eea5eab3']]); $rollback=['operationId'=>'cccccccccccccccccccccccccccccccc','action'=>'rollback','parentId'=>PARENT,'sourceOperationId'=>$activation['operationId'],'sourceResultFingerprint'=>$activeReceipt['resultFingerprint'],'expectedResultFingerprint'=>$rollbackFingerprint]; [$rollbackStatus]=request($db,$rollback); if($rollbackStatus!==200||$db->products[PARENT]['active']||$db->products[READY]['active']) throw new \RuntimeException('rollback failed');
$ownerDb=new FakeConnection(); [$ownerStatus,$ownerReceipt,$ownerController]=request($ownerDb,$payload); if($ownerStatus!==200)throw new \RuntimeException('owner setup failed'); $ownerDb->products[PARENT]['customFields']['owner']='edit'; $ownerDb->products[PARENT]['translations'][Defaults::LANGUAGE_SYSTEM]['customFields']['owner']='edit'; $ownerStates=[]; foreach([PARENT,READY,HOLD] as $id)$ownerStates[$id]=(new ReflectionClass($ownerController))->getMethod('readState'); $ownerRead=(new ReflectionClass($ownerController))->getMethod('readState');$ownerRead->setAccessible(true);$ownerPost=[];foreach([PARENT,READY,HOLD] as $id)$ownerPost[$id]=$ownerRead->invoke($ownerController,$id)['state'];$ownerPost[PARENT]['active']=true;$ownerPost[READY]['active']=true;$ownerFp=$familyFingerprintMethod->invoke(null,$ownerPost,[MEDIA=>['mediaId'=>MEDIA,'evidenceOperationId'=>EVIDENCE,'sha256'=>str_repeat('a',64),'mediaRevisionFingerprint'=>'c709e5d906d5364e8d2a3d24e1106fff4d0ef7ccf51c453e0dc59714eea5eab3']]); $beforeOwner=$ownerDb->writes; [$ownerActivateStatus,$ownerActivateBody]=request($ownerDb,['operationId'=>'dddddddddddddddddddddddddddddddd','action'=>'activate','parentId'=>PARENT,'sourceOperationId'=>$op,'sourceResultFingerprint'=>$ownerReceipt['resultFingerprint'],'expectedResultFingerprint'=>$ownerFp]); if($ownerActivateStatus!==409||$ownerDb->writes!==$beforeOwner||$ownerDb->products[PARENT]['active'])throw new \RuntimeException('owner edit was not held without writes');
$conflictDb=new FakeConnection([PARENT=>['productNumber'=>'existing','name'=>'x','active'=>false,'stock'=>0,'minPurchase'=>1,'ean'=>null,'taxId'=>null,'manufacturerId'=>null,'parentId'=>null,'price'=>[],'purchasePrices'=>[],'translations'=>[Defaults::LANGUAGE_SYSTEM=>['name'=>'x','description'=>null,'customFields'=>[]]],'media'=>[],'categories'=>[],'options'=>[],'configurator'=>[],'customFields'=>[]]]); [$conflictStatus,$conflictBody]=request($conflictDb,$payload); if($conflictStatus!==409||$conflictDb->writes!==0||($conflictBody['status']??null)!=='HOLD')throw new \RuntimeException('identity conflict was not held');
$bad=$payload;$bad['operationId']='eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';$bad['family']['variants'][1]['patch']['stock']=1;[$badStatus]=request(new FakeConnection(),$bad);if($badStatus!==422)throw new \RuntimeException('nonzero stock was accepted'); $badResult=$payload;$badResult['operationId']='eeeeeeeeeeeeeeeeeeeeeeeeeeeeeee1';$badResult['expectedResultFingerprint']=str_repeat('0',64);$zeroDb=new FakeConnection();$beforeZero=$zeroDb->writes;[$badResultStatus,$badResultBody]=request($zeroDb,$badResult);if($badResultStatus!==409||($badResultBody['status']??null)!=='HOLD'||$zeroDb->writes!==$beforeZero)throw new \RuntimeException('result mismatch was not a zero-write HOLD');
$receiptConflict=$receiptRead;$receiptConflict['operationId']='ffffffffffffffffffffffffffffffff';[$notFoundStatus,$notFoundBody]=request($db,$receiptConflict);if($notFoundStatus!==404||$notFoundBody['status']!=='not_found')throw new \RuntimeException('receipt not_found failed');
$legacy=$payload;unset($legacy['family']);$legacy['parent']=$payload['family']['parent'];$legacy['variants']=$payload['family']['variants'];$legacy['operationId']='11111111111111111111111111111111';[$legacyStatus]=request(new FakeConnection(),$legacy);if($legacyStatus!==400)throw new \RuntimeException('legacy parent/variants shape was accepted'); $localeCases=[]; $missingSystem=$payload; $missingSystem['operationId']='12121212121212121212121212121213'; unset($missingSystem['family']['parent']['patch']['translations'][Defaults::LANGUAGE_SYSTEM]); $localeCases[]=$missingSystem; $unknownLocale=$payload; $unknownLocale['operationId']='12121212121212121212121212121214'; unset($unknownLocale['family']['parent']['patch']['translations'][L4]); $unknownLocale['family']['parent']['patch']['translations']['d0000000000000000000000000000000']=['name'=>'Unknown','description'=>'Unknown']; $localeCases[]=$unknownLocale; $duplicateLocale=$payload; $duplicateLocale['operationId']='12121212121212121212121212121215'; unset($duplicateLocale['family']['parent']['patch']['translations'][L4]); $duplicateLocale['family']['parent']['patch']['translations'][strtoupper(L3)]=$duplicateLocale['family']['parent']['patch']['translations'][L3]; $localeCases[]=$duplicateLocale; $fifthLocale=$payload; $fifthLocale['operationId']='12121212121212121212121212121216'; $fifthLocale['family']['parent']['patch']['translations'][L5]=['name'=>'Fifth','description'=>'Fifth']; $localeCases[]=$fifthLocale; foreach($localeCases as $localeIndex=>$localeCase){$localeDb=new FakeConnection();$beforeLocale=$localeDb->writes;[$localeStatus]=request($localeDb,$localeCase);if($localeStatus!==400||$localeDb->writes!==$beforeLocale)throw new \RuntimeException('invalid live locale set was accepted '.$localeIndex.' status='.$localeStatus);}
$applyLifecycle=['operationId'=>'22222222222222222222222222222222','action'=>'apply','parentId'=>PARENT,'sourceOperationId'=>$op,'sourceResultFingerprint'=>$receipt['resultFingerprint'],'expectedResultFingerprint'=>str_repeat('0',64)];$beforeLifecycle=$db->writes;[$applyLifecycleStatus]=request($db,$applyLifecycle);if($applyLifecycleStatus!==400||$db->writes!==$beforeLifecycle)throw new \RuntimeException('apply lifecycle shape was accepted');
$badRelation=$payload;$badRelation['operationId']='33333333333333333333333333333333';$badRelation['family']['parent']['patch']['configurator']=[];[$badRelationStatus]=request(new FakeConnection(),$badRelation);if($badRelationStatus!==400)throw new \RuntimeException('parent without configurator was accepted');$badVariantRelation=$payload;$badVariantRelation['operationId']='55555555555555555555555555555555';$badVariantRelation['family']['variants'][0]['patch']['configurator']=[['id'=>OPTION]];[$badVariantStatus]=request(new FakeConnection(),$badVariantRelation);if($badVariantStatus!==400)throw new \RuntimeException('variant configurator relation was accepted');
$badHash=$payload;$badHash['operationId']='44444444444444444444444444444444';$badHash['family']['variants'][0]['patch']['media'][0]['evidenceOperationId']='99000000000000000000000000000000';$hashDb=new FakeConnection();$beforeHash=$hashDb->writes;[$badHashStatus,$badHashBody]=request($hashDb,$badHash);if($badHashStatus!==409||($badHashBody['status']??null)!=='HOLD'||$hashDb->writes!==$beforeHash)throw new \RuntimeException('untrusted media hash was not held');
$staleDb=new FakeConnection();$staleDb->mediaEvidence[MEDIA]['mediaRevisionFingerprint']=str_repeat('c',64);$stalePayload=$payload;$stalePayload['operationId']='45454545454545454545454545454545';$beforeStale=$staleDb->writes;[$staleStatus,$staleBody]=request($staleDb,$stalePayload);if($staleStatus!==409||($staleBody['status']??null)!=='HOLD'||($staleBody['error']??null)!=='catalog_cas_media_evidence_conflict'||$staleDb->writes!==$beforeStale)throw new \RuntimeException('stale media evidence was not an exact zero-write HOLD');
$assertExistingStateHold = static function (string $field, string $operationId) use ($payload): void {
    $stateDb = new FakeConnection();
    [$setupStatus] = request($stateDb, $payload);
    if ($setupStatus !== 200) throw new \RuntimeException('invalid-state fixture setup failed');
    if ($field === 'translations') unset($stateDb->products[PARENT]['translations'][L4]);
    if ($field === 'stock') $stateDb->products[PARENT]['stock'] = 1;
    if ($field === 'minPurchase') $stateDb->products[PARENT]['minPurchase'] = 0;
    if ($field === 'name') $stateDb->products[PARENT]['translations'][Defaults::LANGUAGE_SYSTEM]['name'] = '';
    $stateController = new CatalogAtomicCasApiController($stateDb, new FakeRepository($stateDb));
    $stateRead = (new ReflectionClass($stateController))->getMethod('readState');
    $stateRead->setAccessible(true);
    $statePayload = $payload;
    $statePayload['operationId'] = $operationId;
    $familyRefs = [['parent', 0, PARENT], ['variant', 0, READY], ['variant', 1, HOLD]];
    foreach ($familyRefs as [$kind, $index, $id]) {
        $entry = $kind === 'parent' ? $statePayload['family']['parent'] : $statePayload['family']['variants'][$index];
        $state = $stateRead->invoke($stateController, $id)['state'];
        $patch = $entry['patch'];
        unset($patch['productNumber']);
        $expected = [];
        foreach (array_keys($patch) as $patchField) $expected[$patchField] = ['hash' => hashValue($state[$patchField]), 'value' => $state[$patchField]];
        $replacementEntry = ['id' => $id, 'productNumber' => $entry['productNumber'], 'expected' => $expected, 'patch' => $patch];
        if ($kind === 'parent') $statePayload['family']['parent'] = $replacementEntry;
        else $statePayload['family']['variants'][$index] = $replacementEntry;
    }
    $before = $stateDb->writes;
    [$status, $body] = request($stateDb, $statePayload);
    if ($status !== 409 || ($body['status'] ?? null) !== 'HOLD' || $stateDb->writes !== $before) throw new \RuntimeException('invalid existing ' . $field . ' state was not held without writes: ' . json_encode([$status, $body]));
};
foreach (['translations' => '66666666666666666666666666666666', 'stock' => '77777777777777777777777777777777', 'minPurchase' => '88888888888888888888888888888888', 'name' => '99999999999999999999999999999999'] as $invalidField => $invalidOperation) $assertExistingStateHold($invalidField, $invalidOperation);
echo "prepare-runtime-ok\n";
}


'''


def test_prepare_family_runtime_contract() -> None:
    env = os.environ.copy()
    env['CATALOG_CAS_ROOT'] = str(ROOT)
    completed = subprocess.run(['php'], input=HARNESS, text=True, capture_output=True, env=env, check=False)
    assert completed.returncode == 0, completed.stdout + completed.stderr
    assert completed.stdout.strip() == 'prepare-runtime-ok'
