<?php
declare(strict_types=1);

use CoyoteCert\Challenge\Dns\AbstractDns01Handler;
use GuzzleHttp\Exception\RequestException;
use Namingo\Cardo\DNS\Providers\DnsHostingProviderInterface;

// In-process adaptation of cardo-acme. No shell, credential arguments or shared .env.
final class CardoAcme extends AbstractDns01Handler
{
    private DnsHostingProviderInterface $dns;
    private string $provider;
    private const HOST = '_acme-challenge';
    private const PROVIDERS = ['AnycastDNS','Bind','Bunny','Cloudflare','ClouDNS','Desec',
        'DNSimple','DigitalOcean','GandiLiveDNS','Hetzner','PowerDNS','Scaleway','Vultr'];

    public function __construct(private string $zone, array $config, private string $journal)
    {
        $this->provider = $p = $config['provider'] ?? '';
        if (!in_array($p, self::PROVIDERS, true)) throw new RuntimeException('Unsupported DNS provider.');
        $class = 'Namingo\\Cardo\\DNS\\Providers\\' . $p;
        $config['domain_name'] = $zone;
        $this->dns = in_array($p, ['DNSimple','Hetzner'], true)
            ? new $class($config, new PDO('sqlite::memory:')) : new $class($config);
    }

    private function rdata(string $value): string
    {
        return in_array($this->provider, ['PowerDNS','Desec'], true) ? '"'.$value.'"' : $value;
    }

    public function deploy(string $domain, string $token, string $keyAuthorization): void
    {
        $value = $keyAuthorization;
        if ($domain !== $this->zone || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $value)) {
            throw new RuntimeException('Unexpected DNS challenge.');
        }
        $ttl = match ($this->provider) { 'Desec'=>3600, 'GandiLiveDNS','Vultr','ClouDNS','Bunny'=>300, default=>60 };
        $data = ['subname'=>self::HOST, 'type'=>'TXT', 'ttl'=>$ttl, 'records'=>[$this->rdata($value)]];
        $id = null;
        if ($this->provider === 'Desec') {
            $this->desec($this->dns,'add',$domain,$data,$value);
        } else {
            if (in_array($this->provider, ['Cloudflare','Hetzner','Vultr'], true)) {
                $result = $this->dns->createRRset($domain, $data, $id);
            } else {
                $result = $this->dns->createRRset($domain, $data);
                if (is_int($result) || is_string($result)) $id = $result;
            }
            if ($result === false || (in_array($this->provider,['DNSimple','Vultr','Cloudflare'],true) && !$id)) {
                throw new RuntimeException('Missing record confirmation.');
            }
        }
        $file = $this->journal . '/' . hash('sha256',$value) . '.json';
        $json = json_encode([$domain,$this->provider,$value,$id], JSON_THROW_ON_ERROR);
        if (file_put_contents($file.'.tmp',$json,LOCK_EX) !== strlen($json) || !rename($file.'.tmp',$file)) {
            $this->remove($value,$id);
            throw new RuntimeException('Could not journal DNS change.');
        }
        $this->awaitPropagation($domain,$value);
    }

    // A separate file per value lets interrupted wildcard orders be cleaned on the next run.
    public function cleanup(string $domain, string $token): void
    {
        if ($domain !== $this->zone) throw new RuntimeException('Wrong DNS zone.');
        $failed = false;
        foreach (glob($this->journal.'/*.json') ?: [] as $file) {
            try {
                [$zone,$provider,$value,$id] = json_decode(file_get_contents($file),true,8,JSON_THROW_ON_ERROR);
                if ($zone !== $domain || $provider !== $this->provider || !preg_match('/^[A-Za-z0-9_-]{43}$/D',$value)) {
                    throw new RuntimeException('Journal mismatch.');
                }
                $this->remove($value,$id);
                if (!unlink($file)) throw new RuntimeException('Journal write failure.');
            } catch (Throwable) { $failed = true; }
        }
        if ($failed) throw new RuntimeException('Inspect pending DNS cleanup.');
    }

    private function remove(string $value, mixed $id): void
    {
        if ($this->provider === 'Desec') {
            $this->desec($this->dns,'del',$this->zone,['subname'=>self::HOST,'type'=>'TXT'],$value);
            return;
        }
        if (in_array($this->provider,['Vultr','DNSimple','Cloudflare'],true) && !$id) {
            throw new RuntimeException('Cannot delete without provider ID.');
        }
        $args = [$this->zone,self::HOST,'TXT',$this->rdata($value)];
        if ($id !== null && $id !== '') $args[] = $id;
        if ($this->dns->deleteRRset(...$args) === false) throw new RuntimeException('Cleanup failed.');
    }

    // Require visibility on every authoritative server, including when ACME reuses an authorization.
    public function confirm(array $values): void
    {
        $rows = $this->lookupTxt($this->zone);
        if (!$rows) throw new RuntimeException('No nameservers.');
        foreach ($rows as $row) {
            if (array_diff($values,$row['found'])) throw new RuntimeException('DNS has not propagated.');
        }
    }

    // deSEC stores TXT records as one RRset; its deleteRRset() deletes the ENTIRE set.
    private function desec(DnsHostingProviderInterface $dns, string $action, string $zone, array $data, string $value): void
    {
        $name = $data['subname'];
        try {
            $current = $dns->retrieveSpecificRRset($zone, $name, 'TXT');
        } catch (RequestException $e) {
            if ($e->getResponse()?->getStatusCode() !== 404) {
                throw $e;
            }
             $current = null;
        }
        if ($current === null) {
            if ($action === 'add') {
                $dns->createRRset($zone, $data);
            }
            return;
        }
        if (!isset($current['records'], $current['ttl']) || !is_array($current['records'])) {
            throw new RuntimeException('Unexpected deSEC RRset response.');
        }
        $values = $current['records'];
        $remaining = array_values(array_filter($values, static fn($v) => trim((string)$v, '"') !== $value));
        if ($action === 'add') {
            if (count($remaining) !== count($values)) {
                return;
            }
            $remaining[] = '"' . $value . '"';
        } elseif (count($remaining) === count($values)) {
            return;
        }
        if ($remaining === []) {
            if (!$dns->deleteRRset($zone, $name, 'TXT', $value)) throw new RuntimeException('Cleanup failed.');
        } else {
            $data['records'] = $remaining;
            $data['ttl'] = (int)$current['ttl'];
            $dns->modifyRRset($zone, $name, 'TXT', $data);
        }
    }
}
