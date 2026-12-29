<?php
// Isolated SQLite exercise of the access and queue logic. No live FOSSBilling connection.
declare(strict_types=1);
namespace FOSSBilling {
    interface InjectionAwareInterface {}
    class InformationException extends \Exception {}
    class Version { public const VERSION='0.8.9'; }
}
namespace Pimple { class Container extends \ArrayObject {} }
namespace {
    use FOSSBilling\InformationException;
    require dirname(__DIR__).'/Servicessl/Service.php';
    require dirname(__DIR__).'/private/Jobs.php';
    function check($ok): void { if (!$ok) throw new Exception('Check failed'); }
    function blocked(callable $fn): void {
        try {$fn();} catch (InformationException | RuntimeException $e) {
            if ($e instanceof PDOException) throw $e;
            return;
        }
        throw new Exception('Expected rejection');
    }
    class Database extends PDO {
        public function prepare(string $sql, array $options=[]): PDOStatement|false
        {
            return parent::prepare(str_replace(' FOR UPDATE','',$sql),$options);
        }
    }
    $db = new Database('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
    $db->sqliteCreateFunction('NOW',fn()=>time(),0);
    $db->sqliteCreateFunction('JSON_UNQUOTE',fn($v)=>$v===1?'true':'false',1);
    $db->exec(<<<'SQL'
CREATE TABLE client(id INTEGER,status TEXT);
INSERT INTO client VALUES(7,'active'),(8,'active');
CREATE TABLE extension(name TEXT,type TEXT,status TEXT);
INSERT INTO extension VALUES('servicedns','mod','installed'),('servicessl','mod','installed');
CREATE TABLE service_dns(id INTEGER,client_id INTEGER,domain_name TEXT,config TEXT);
INSERT INTO service_dns VALUES(10,7,'example.org','{"domain_name":"example.org","_provisioned":true,"provider":"Bind","apikey":"dummy"}'),
(11,8,'other.org','{"domain_name":"other.org","_provisioned":true}'),(12,7,'pending.org','{"_provisioned":false}');
CREATE TABLE client_order(id INTEGER,service_type TEXT,client_id INTEGER,service_id INTEGER,status TEXT);
INSERT INTO client_order VALUES(1,'dns',7,10,'active'),(2,'dns',8,11,'active'),(3,'ssl',7,20,'active'),(4,'dns',7,12,'active');
ALTER TABLE client_order ADD COLUMN expires_at INTEGER;
CREATE TABLE service_ssl(id INTEGER,client_id INTEGER,dns_id INTEGER,domain_name TEXT,wildcard INTEGER,phase TEXT,csr TEXT,
 requested INTEGER,certificate TEXT,message TEXT,updated_at INTEGER);
INSERT INTO service_ssl VALUES(20,7,10,'example.org',0,'idle',NULL,0,'CERT',NULL,0);
SQL);
    $ext = new class {public bool $active=false; public function isExtensionActive($type,$id){return $this->active;}};
    $di = new Pimple\Container(['pdo'=>$db,'mod_service'=>fn($mod)=>$ext,'session'=>new class{public function get($key){return 7;}}]);
    $s = new Box\Mod\Servicessl\Service();
    $s->setDi($di);
    blocked(fn()=>$s->install());
    $ext->active=true;
    check(array_column($s->zones(7),'domain_name')===['example.org']);
    $s->validateOrderData(['domain_name'=>'EXAMPLE.org.']);
    blocked(fn()=>$s->validateOrderData(['domain_name'=>'other.org']));
    blocked(fn()=>$s->validateOrderData(['domain_name'=>'pending.org']));
    check(!isset($s->attachOrderConfig(null,['domain_name'=>'example.org','apikey'=>'x'])['apikey']));
    blocked(fn()=>$s->download(8,3,'certificate'));
    blocked(fn()=>$s->download(7,3,'csr'));
    check($s->download(7,3,'certificate')['pem']==='CERT');
    blocked(fn()=>$s->enqueue(7,3,'bad request'));
    $csr = file_get_contents($argv[1] ?? __DIR__.'/single.csr');
    blocked(fn()=>$s->enqueue(8,3,$csr));
    check($s->enqueue(7,3,$csr));
    blocked(fn()=>$s->enqueue(7,3,$csr));
    $db->exec("UPDATE service_ssl SET phase='working',csr=NULL");
    $job = $db->query("SELECT * FROM service_ssl")->fetch();
    check(authorized($db,$job)['provider']==='Bind');
    $db->exec("UPDATE client_order SET status='suspended' WHERE id=1");
    blocked(fn()=>authorized($db,$job));
    blocked(fn()=>$s->validateOrderData(['domain_name'=>'example.org']));
    $db->exec("UPDATE client_order SET status='active' WHERE id=1");
    $db->exec("UPDATE client_order SET expires_at=1 WHERE id=1");
    blocked(fn()=>authorized($db,$job));
    blocked(fn()=>$s->validateOrderData(['domain_name'=>'example.org']));
    $db->exec("UPDATE client_order SET expires_at=NULL WHERE id=1");
    $db->exec("UPDATE client_order SET status='canceled' WHERE id=3");
    blocked(fn()=>authorized($db,$job));
    blocked(fn()=>$s->download(7,3,'certificate'));
    echo "Access and queue checks passed\n";
}
