<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
umask(0077);
ini_set('display_errors','0');
ini_set('log_errors','0');
ini_set('zend.exception_ignore_args','1');
require __DIR__.'/vendor/autoload.php';
require __DIR__.'/cardo-acme.php';
require __DIR__.'/Issuer.php';

require __DIR__.'/Jobs.php';

$step = 'settings';
try {
    $settings = require __DIR__.'/config.php';
    $root = realpath($settings['fossbilling']);
    $state = realpath($settings['state']);
    if (!$root || !$state || !is_dir($state) || !is_writable($state) || (fileperms($state)&0077) ||
        str_starts_with($state.'/',$root.'/') || str_starts_with(__DIR__.'/',$root.'/') ||
        !is_bool($settings['staging'] ?? null) || !filter_var($settings['email'],FILTER_VALIDATE_EMAIL)
        || str_ends_with($settings['email'],'@example.com') || $settings['accept_terms'] !== true) {
        throw new RuntimeException('Invalid settings.');
    }
    $settings['state'] = $state;
    $lock = fopen($state.'/worker.lock','c');
    if (!$lock) throw new RuntimeException('Cannot open lock.');
    if (!flock($lock,LOCK_EX|LOCK_NB)) exit(0);
    $step = 'FOSSBilling version';
    require_once $root.'/library/FOSSBilling/Version.php';
    if (\FOSSBilling\Version::VERSION !== '0.8.9') throw new RuntimeException('Unsupported version.');
    $step = 'database connection';
    $fb = require $root.'/config.php';
    date_default_timezone_set($fb['i18n']['timezone'] ?? 'UTC');
    $config = $fb['db'];
    unset($fb);
    if (($config['driver'] ?? 'pdo_mysql') !== 'pdo_mysql') throw new RuntimeException('Expected MySQL.');
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',$config['host'],$config['port'] ?? 3306,$config['name']);
    $db = new PDO($dsn,$config['user'],$config['password'],[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
    $db->exec("SET time_zone = " . $db->quote(date('P')));
    unset($config);
    $step = 'module and queue checks';
    if ((int)$db->query("SELECT COUNT(DISTINCT name) FROM extension WHERE type='mod' AND status='installed'
        AND name IN ('servicedns','servicessl')")->fetchColumn() !== 2) throw new RuntimeException('Extensions inactive.');
    if (!class_exists(\phpseclib3\File\X509::class) || !class_exists(\CoyoteCert\Api::class)
        || !interface_exists(\Namingo\Cardo\DNS\Providers\DnsHostingProviderInterface::class)) {
        throw new RuntimeException('Dependencies unavailable.');
    }
    $db->query('SELECT s.id,d.config FROM service_ssl s JOIN service_dns d ON d.id=s.dns_id LIMIT 0');
    if (($argv[1] ?? '') === '--check') {
        echo 'Worker configuration and tables OK. Mode: '.($settings['staging']?'staging':'production').". No DNS changes made.\n";
        exit(0);
    }
    if (count($argv) !== 1) throw new RuntimeException('Unknown option.');
    // One worker host and a single private state directory per installation.
    $db->exec("UPDATE service_ssl SET phase='failed',csr=NULL,message='Request interrupted or expired. Submit a new CSR.',updated_at=NOW()
        WHERE phase='working' OR (phase='queued' AND requested < UNIX_TIMESTAMP()-86400)");
    $step = 'issuance queue';
    $ok = true;
    for ($i=0; $i<5; ++$i) {
        $job = $db->query("SELECT id,client_id,dns_id,domain_name,wildcard,requested,csr
            FROM service_ssl WHERE phase='queued' ORDER BY requested,id LIMIT 1")->fetch();
        if (!$job) break;
        if (!processJob($db,$settings,$job)) $ok = false;
        unset($job);
    }
    exit($ok ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR,"Worker stopped during $step (".get_class($e).', code '.(int)$e->getCode()."). See README.md.\n");
    exit(1);
}
