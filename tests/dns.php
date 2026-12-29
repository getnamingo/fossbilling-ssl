<?php
declare(strict_types=1);
// Test only. Run in its own PHP process, with worker Composer dependencies installed.
namespace Namingo\Cardo\DNS\Providers {
    require_once dirname(__DIR__).'/private/vendor/autoload.php';

    class Vultr implements DnsHostingProviderInterface
    {
        public static array $values = [];
        public function __construct($config){}
        public function createRRset($domainName,$rrsetData,&$createdRecordId=null){
            if ($rrsetData['type']!=='TXT' || $rrsetData['subname']!=='_acme-challenge') throw new \Exception('Wrong record');
            $createdRecordId = uniqid('rec');
            self::$values[$createdRecordId]=$rrsetData['records'][0];
            return true;
        }
        public function deleteRRset($domainName,$subname,$type,$value,$id=null){
            if (!$id || self::$values[$id]!==$value) throw new \Exception('Wrong record ID');
            unset(self::$values[$id]);
            return true;
        }
        public function retrieveSpecificRRset($d,$name,$type){return ['records'=>array_values(self::$values),'ttl'=>3600];}
        public function modifyRRset($d,$name,$type,$data){self::$values=$data['records'];return true;}
        public function createDomain($d){}
        public function listDomains(){}
        public function getDomain($d){}
        public function getResponsibleDomain($d){}
        public function exportDomainAsZonefile($d){}
        public function deleteDomain($d){}
        public function createBulkRRsets($d,$r){}
        public function retrieveAllRRsets($d){}
        public function sync($db,$d):int{return 0;}
        public function modifyBulkRRsets($d,$r){}
        public function deleteBulkRRsets($d,$r){}
        public function enableDNSSEC($d){}
        public function disableDNSSEC($d){}
        public function getDNSSECStatus($d){}
        public function getDSRecords($d){}
    }
    class Desec extends Vultr {}
}
namespace {
    use Namingo\Cardo\DNS\Providers\Vultr;
    require dirname(__DIR__).'/private/cardo-acme.php';
    $dir = sys_get_temp_dir().'/cardo-check-'.bin2hex(random_bytes(6));
    mkdir($dir,0700);
    foreach (['Vultr','Desec'] as $name) {
        Vultr::$values=['original'];
        $handler = (new CardoAcme('example.org',['provider'=>$name],$dir))->skipPropagationCheck()->propagationDelay(0);
        $handler->beginDeployBatch();
        foreach (['A','B'] as $v) $handler->deploy('example.org','',str_repeat($v,43));
        $handler->awaitDeployedRecords();
        if (count(Vultr::$values)!==3) throw new Exception('Sibling lost');
        $handler->cleanup('example.org','');
        if (array_values(Vultr::$values)!==['original'] || glob($dir.'/*.json')) throw new Exception('Bad cleanup');
        echo "$name mock passed\n";
    }
    rmdir($dir);
}
