<?php
declare(strict_types=1);

use CoyoteCert\Api;
use CoyoteCert\Enums\AuthorizationChallengeEnum;
use CoyoteCert\Exceptions\AccountNotFoundException;
use CoyoteCert\Provider\LetsEncrypt;
use CoyoteCert\Provider\LetsEncryptStaging;
use CoyoteCert\Storage\FilesystemStorage;
use phpseclib3\File\X509;

final class Issuer
{
    public string $stage = 'access';

    public static function checkRequest(string $csr, array $names): string
    {
        $key = openssl_csr_get_public_key($csr);
        $info = $key ? openssl_pkey_get_details($key) : false;
        if (!$info || !(($info['type'] === OPENSSL_KEYTYPE_RSA && in_array($info['bits'],[2048,3072,4096],true))
            || ($info['type'] === OPENSSL_KEYTYPE_EC && in_array($info['ec']['curve_name'] ?? '',['prime256v1','secp384r1'],true)))) {
            throw new RuntimeException('Unsupported key.');
        }
        $x = new X509();
        $decoded = $x->loadCSR($csr);
        if (!$decoded || !$x->validateSignature()) throw new RuntimeException('Invalid signature.');
        $cn = $x->getDNProp('id-at-commonName') ?: [];
        if (count($cn)>1 || ($cn && !in_array(strtolower($cn[0]),$names,true))) throw new RuntimeException('Wrong CN.');
        $san = $x->getExtension('id-ce-subjectAltName');
        if (!is_array($san) || count($san) !== count($names)) throw new RuntimeException('SAN required.');
        $got = [];
        foreach ($san as $entry) {
            if (array_keys($entry) !== ['dNSName']) throw new RuntimeException('Only DNS names are allowed.');
            $got[] = strtolower($entry['dNSName']);
        }
        sort($got);
        sort($names);
        if ($got !== $names) throw new RuntimeException('Wrong names.');
        return $info['key'];
    }

    public static function checkCertificate(string $pem, string $publicKey, array $names): int
    {
        $leaf = openssl_x509_parse($pem);
        if (!$leaf || openssl_pkey_get_details(openssl_pkey_get_public($pem))['key'] !== $publicKey) {
            throw new RuntimeException('Wrong key.');
        }
        $actual = array_map('trim',explode(',',strtolower($leaf['extensions']['subjectAltName'] ?? '')));
        $expected = array_map(static fn($v)=>'dns:'.$v,$names);
        sort($actual);
        sort($expected);
        if ($actual !== $expected || ($leaf['validTo_time_t'] ?? 0) <= time()) throw new RuntimeException('Wrong certificate.');
        return $leaf['validTo_time_t'];
    }

    public function issue(array $job, array $settings, callable $authorize): array
    {
        $zone = $job['domain_name'];
        $names = $job['wildcard'] ? [$zone,'*.'.$zone] : [$zone];
        $csr = $job['csr'];
        $this->stage = 'csr';
        $public = self::checkRequest($csr,$names);
        $this->stage = 'access';
        $config = $authorize();
        $folder = $settings['state'].'/dns-'.(int)$job['dns_id'].'-'.(int)$job['client_id'];
        if (!is_dir($folder) && !mkdir($folder,0700)) throw new RuntimeException('State unavailable.');
        $this->stage = 'dns';
        $handler = (new CardoAcme($zone,$config,$folder))->propagationTimeout(180)->propagationDelay(60);
        $handler->cleanup($zone,'');
        $this->stage = 'acme';
        $provider = $settings['staging'] ? new LetsEncryptStaging() : new LetsEncrypt();
        $api = new Api($provider,new FilesystemStorage($folder.'/accounts'));
        $accounts = $api->account();
        try {
            $account = $accounts->exists() ? $accounts->get() : $accounts->create($settings['email']);
        } catch (AccountNotFoundException) {
            $account = $accounts->create($settings['email']);
        }
        $orders = $api->order();
        $order = $orders->new($account,$names);
        $validation = $api->domainValidation();
        $type = AuthorizationChallengeEnum::DNS;
        $pending = array_filter($validation->status($order),static fn($a)=>!$a->isValid());
        $items = $validation->getValidationData($pending,$type);
        if (count($items)!==count($pending)) throw new RuntimeException('No DNS challenge.');
        $this->stage = 'dns';
        $values = [];
        try {
            $handler->beginDeployBatch();
            foreach ($items as $item) {
                if ($item->identifier !== $zone) throw new RuntimeException('Unexpected identifier.');
                $handler->deploy($zone,$item->name,$item->value);
                $values[] = $item->value;
            }
            // Never rely solely on a cached CA authorization for a previously hosted zone.
            if (!$values) {
                $values[] = rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');
                $handler->deploy($zone,'',$values[0]);
            }
            $handler->awaitDeployedRecords();
            $handler->confirm($values);
            $this->stage = 'access';
            $authorize();
            $this->stage = 'acme';
            foreach ($pending as $auth) $validation->start($account,$auth,$type);
            if ($pending && !$validation->allChallengesPassed($order,20,$type)) throw new RuntimeException('Validation failed.');
        } finally {
            try { $handler->cleanup($zone,''); }
            catch (Throwable) { $this->stage = 'cleanup'; throw new RuntimeException('Cleanup failed.'); }
        }
        $order = $orders->refresh($order);
        for ($i=0; $i<5 && $order->isPending(); ++$i) {
            sleep(2);
            $order = $orders->refresh($order);
        }
        $this->stage = 'access';
        $authorize();
        $this->stage = 'acme';
        $orders->finalize($order,$csr);
        $bundle = $api->certificate()->getBundle($orders->waitUntilValid($order));
        $expires = self::checkCertificate($bundle->certificate,$public,$names);
        return [$bundle->certificate."\n",$bundle->fullchain,$bundle->caBundle,$expires];
    }
}
